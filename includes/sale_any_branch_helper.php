<?php
/*
 * Sale with Any Branch (Admin → Invoice Settings), admin only, Inactive by default.
 * Active: on Create / Edit Invoice the admin picks, for each product line, the branch the stock
 * comes from (each branch that has it, with how many). A line from another branch first moves
 * that stock to the invoice's branch as a received Product Send (a record at both branches),
 * then it is sold as usual. Editing the invoice brings more or sends back what is no longer
 * sold, each time with a new record; deleting it sends everything back.
 * Sell at Zero Stock on (Super Admin): a branch with 0 or below-zero stock can be chosen too. A
 * line that branch cannot fill is sold straight from it (invoice_items.source_direct = 1): its
 * stock goes out there (below zero for what it does not have), with no Product Send.
 */

require_once __DIR__ . '/fifo_inventory_helper.php';

function sale_any_branch_schema($conn)
{
    if (!schema_once('sale_any_branch_columns')) return;
    $result = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'sale_any_branch'");
    if ($result && mysqli_num_rows($result) === 0) {
        mysqli_query($conn, "ALTER TABLE users ADD COLUMN sale_any_branch TINYINT(1) NOT NULL DEFAULT 0");
    }
    // The branch a line's stock was brought from (0: the invoice's own branch).
    $result = mysqli_query($conn, "SHOW COLUMNS FROM invoice_items LIKE 'source_branch_id'");
    if ($result && mysqli_num_rows($result) === 0) {
        mysqli_query($conn, "ALTER TABLE invoice_items ADD COLUMN source_branch_id INT NOT NULL DEFAULT 0");
    }
    // 1: the line is sold straight from source_branch_id (Sell at Zero Stock), nothing was moved.
    $result = mysqli_query($conn, "SHOW COLUMNS FROM invoice_items LIKE 'source_direct'");
    if ($result && mysqli_num_rows($result) === 0) {
        mysqli_query($conn, "ALTER TABLE invoice_items ADD COLUMN source_direct TINYINT(1) NOT NULL DEFAULT 0");
    }
}

// The company's saved choice.
function sale_any_branch_saved($conn, $user_id)
{
    sale_any_branch_schema($conn);
    $row = mysqli_fetch_row(mysqli_query($conn, 'SELECT sale_any_branch FROM users WHERE id=' . (int)$user_id . ' LIMIT 1'));
    return (int)($row[0] ?? 0) === 1;
}

// In use now: the option is Active, Multi Branch is on and the user is the admin.
function sale_any_branch_enabled($conn, $user_id)
{
    return is_admin_user() && company_multi_branch_enabled($conn, (int)$user_id) && sale_any_branch_saved($conn, $user_id);
}

function sale_any_branch_save($conn, $user_id, $on)
{
    sale_any_branch_schema($conn);
    $value = $on ? 1 : 0;
    $user_id = (int)$user_id;
    $stmt = mysqli_prepare($conn, 'UPDATE users SET sale_any_branch=? WHERE id=?');
    mysqli_stmt_bind_param($stmt, 'ii', $value, $user_id);
    return mysqli_stmt_execute($stmt);
}

// Moves stock between two branches as a Product Send that is received at once. Inside the
// caller's transaction. Returns the transfer id.
function sale_any_branch_move($conn, $user_id, $from_branch, $to_branch, $product_id, $variant_name, $quantity, $note)
{
    $quantity = (float)$quantity;
    if ($quantity <= 0) return 0;
    $request_key = bin2hex(random_bytes(24));
    $distribution_id = fifo_inventory_distribute($conn, (int)$user_id, (int)$to_branch, (int)$product_id, $quantity, $request_key, $note, (int)$from_branch, (string)$variant_name, null, false);
    fifo_inventory_receive_distribution($conn, (int)$user_id, $distribution_id, 0, (int)$to_branch, null, false);
    return $distribution_id;
}

// [source branch|product|variant => qty] of the lines brought from another branch.
function sale_any_branch_line_map(array $product_ids, array $qtys, array $variant_names, array $sources, $own_branch)
{
    $map = [];
    foreach ($product_ids as $key => $product_id) {
        $product_id = (int)$product_id;
        $source = (int)($sources[$key] ?? 0);
        $qty = (float)($qtys[$key] ?? 0);
        if ($product_id <= 0 || $source <= 0 || $source === (int)$own_branch || $qty <= 0) continue;
        $map_key = $source . '|' . $product_id . '|' . trim((string)($variant_names[$key] ?? ''));
        $map[$map_key] = ($map[$map_key] ?? 0) + $qty;
    }
    return $map;
}

// The same map from an invoice's saved lines.
function sale_any_branch_saved_map($conn, $invoice_id)
{
    sale_any_branch_schema($conn);
    $map = [];
    $result = mysqli_query($conn, 'SELECT product_id, variant_name, quantity, source_branch_id FROM invoice_items WHERE invoice_id=' . (int)$invoice_id . ' AND source_branch_id>0 AND quantity>0 AND source_direct=0');
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $map_key = (int)$row['source_branch_id'] . '|' . (int)$row['product_id'] . '|' . trim((string)($row['variant_name'] ?? ''));
        $map[$map_key] = ($map[$map_key] ?? 0) + (float)$row['quantity'];
    }
    return $map;
}

// Sell at Zero Stock: the lines (map keys) their branch cannot fill (with what this invoice
// brought from it before, $old_map) are taken out of $map, to be sold straight from that branch.
function sale_any_branch_split_direct($conn, $user_id, array &$map, array $old_map = [])
{
    require_once __DIR__ . '/negative_stock_helper.php';
    $direct = [];
    foreach ($map as $map_key => $qty) {
        [$source, $product_id, $variant] = explode('|', $map_key, 3);
        if (!negative_stock_product_allowed($conn, (int)$user_id, (int)$product_id)) continue;
        $available = 0.0;
        foreach (sale_any_branch_stock($conn, $user_id, (int)$product_id, $variant) as $branch) {
            if ($branch['id'] === (int)$source) $available = (float)$branch['stock'];
        }
        if ($available + (float)($old_map[$map_key] ?? 0) + 0.0001 < (float)$qty) {
            $direct[] = $map_key;
            unset($map[$map_key]);
        }
    }
    return $direct;
}

// Brings / sends back the difference between the old and the new lines (old: what is at the
// invoice's branch now from other branches). Inside the caller's transaction.
function sale_any_branch_apply($conn, $user_id, $invoice_branch, array $old_map, array $new_map, $invoice_no)
{
    foreach (array_unique(array_merge(array_keys($old_map), array_keys($new_map))) as $map_key) {
        [$source, $product_id, $variant] = explode('|', $map_key, 3);
        $difference = round(($new_map[$map_key] ?? 0) - ($old_map[$map_key] ?? 0), 4);
        if ($difference > 0) {
            sale_any_branch_move($conn, $user_id, (int)$source, (int)$invoice_branch, (int)$product_id, $variant, $difference, 'Sale from any Branch: brought for ' . $invoice_no);
        } elseif ($difference < 0) {
            sale_any_branch_move($conn, $user_id, (int)$invoice_branch, (int)$source, (int)$product_id, $variant, -$difference, 'Sale from any Branch: sent back from ' . $invoice_no);
        }
    }
}

// Saves each line's source branch (lines are in the order they were inserted).
// $direct_keys: the lines sold straight from their branch (sale_any_branch_split_direct).
function sale_any_branch_mark_item($conn, $invoice_item_id, $source_branch, $own_branch, array $direct_keys = [], $product_id = 0, $variant_name = '')
{
    $source_branch = (int)$source_branch;
    if ($source_branch <= 0 || $source_branch === (int)$own_branch) return;
    $direct = in_array($source_branch . '|' . (int)$product_id . '|' . trim((string)$variant_name), $direct_keys, true) ? 1 : 0;
    mysqli_query($conn, 'UPDATE invoice_items SET source_branch_id=' . $source_branch . ', source_direct=' . $direct . ' WHERE id=' . (int)$invoice_item_id);
}

// The branches and how many of the product (variant) each can sell now.
function sale_any_branch_stock($conn, $user_id, $product_id, $variant_name = '')
{
    $user_id = (int)$user_id;
    $product_id = (int)$product_id;
    $variant_sql = mysqli_real_escape_string($conn, trim((string)$variant_name));
    $variant_filter = trim((string)$variant_name) !== '' ? " AND variant_name='{$variant_sql}'" : '';
    $item_filter = trim((string)$variant_name) !== '' ? " AND COALESCE(ii.variant_name,'')='{$variant_sql}'" : '';
    require_once __DIR__ . '/negative_stock_helper.php';
    $negative_ok = negative_stock_product_allowed($conn, $user_id, $product_id);
    $rows = [];
    $result = mysqli_query($conn, "SELECT b.id, b.branch_name, b.branch_code, b.is_head_office,
            (SELECT COALESCE(SUM(remaining_quantity),0) FROM stock_batches WHERE user_id={$user_id} AND branch_id=b.id AND product_id={$product_id}{$variant_filter}) AS on_hand,
            (SELECT COALESCE(SUM(ii.quantity),0) FROM invoice_items ii INNER JOIN invoices i ON i.id=ii.invoice_id
               WHERE i.user_id={$user_id} AND i.branch_id=b.id AND i.accounting_status='pending' AND ii.product_id={$product_id} AND ii.quantity>0{$item_filter}) AS reserved
        FROM branches b WHERE b.user_id={$user_id} AND b.status='active'
        ORDER BY b.is_head_office DESC, b.branch_name");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $rows[] = [
            'id' => (int)$row['id'],
            'name' => ((int)$row['is_head_office'] === 1 ? 'Head Office' : (string)$row['branch_name']) . (trim((string)$row['branch_code']) !== '' ? ' [' . $row['branch_code'] . ']' : ''),
            'available' => max(0, (float)$row['on_hand'] - (float)$row['reserved']),
            // The stock there now, as it is (0 or below zero too): shown to an admin.
            'stock' => round((float)$row['on_hand'] - (float)$row['reserved'], 4),
            // Sell at Zero Stock for this product: it can be sold from here at 0 / below zero too.
            'negative_ok' => $negative_ok,
        ];
    }
    return $rows;
}

// Create / Edit Invoice: a branch choice under each product (like the variants), sent as
// source_branch_id[] in the order of the lines.
function sale_any_branch_script($table_selector, $own_branch_id)
{
    $table = json_encode((string)$table_selector);
    $own = (int)$own_branch_id;
    // An admin sees every branch with its stock now, also at 0 or below zero (those it cannot
    // bring from are shown, not chosen); others see the branches that have some.
    $show_all = function_exists('is_admin_user') && is_admin_user() ? 'true' : 'false';
    return <<<HTML
<style>
.any-branch-list{display:flex;flex-wrap:wrap;gap:4px;margin-top:4px}
.any-branch-choice{display:inline-flex;align-items:center;gap:5px;margin:0;padding:2px 7px;border:1px solid #ced4da;border-radius:4px;background:#fff;cursor:pointer;font-weight:400;font-size:.82rem}
.any-branch-choice.is-empty{opacity:.55}
.any-branch-choice.is-negative span{color:#dc3545}
.any-branch-choice.is-locked{cursor:default}
.any-branch-list.is-picked .any-branch-choice:not(.is-picked){display:none}
.any-branch-more{display:none;align-self:center;font-size:.78rem;cursor:pointer;color:#0d6efd;text-decoration:underline;margin-left:2px}
.any-branch-list.is-picked .any-branch-more{display:inline}
.any-branch-choice input{margin:0;accent-color:#0d6efd}
.any-branch-choice input:checked+span{font-weight:700;color:#0d6efd}
</style>
<script>
(function(){
    const tableSelector = {$table};
    const ownBranch = {$own};
    const showAll = {$show_all};
    let sequence = 0;
    function sourceInput(row){
        let input = row.find("input.any-branch-source");
        if(!input.length){
            input = $("<input>", {type: "hidden", name: "source_branch_id[]", "class": "any-branch-source"});
            input.val(String(row.data("source-branch") || ""));
            row.find("select.product").first().after(input);
        }
        return input;
    }
    function listBox(row){
        let box = row.find(".any-branch-list");
        if(!box.length){
            box = $("<div>").addClass("any-branch-list");
            row.find("select.product").first().closest("td").append(box);
        }
        return box;
    }
    function load(row){
        const productId = row.find("select.product").val();
        const input = sourceInput(row);
        const box = listBox(row);
        if(!productId){ box.empty(); input.val(""); return; }
        const variant = row.find(".product-variant").val() || "";
        $.post("any_branch_stock.php", {product_id: productId, variant_name: variant}, function(list){
            if(String(row.find("select.product").val() || "") !== String(productId)) return;
            box.empty();
            const chosen = parseInt(input.val(), 10) || ownBranch;
            const group = "any_branch_" + (++sequence);
            (Array.isArray(list) ? list : []).forEach(function(branch){
                if(!showAll && branch.id !== ownBranch && branch.id !== chosen && branch.available <= 0) return;
                const shown = showAll && typeof branch.stock === "number" ? branch.stock : branch.available;
                // Admin: a branch with nothing to bring is shown only (its radio cannot be ticked).
                const locked = showAll && branch.id !== ownBranch && branch.id !== chosen && branch.available <= 0 && !branch.negative_ok;
                const label = $("<label>").addClass("any-branch-choice").toggleClass("is-empty", shown <= 0).toggleClass("is-negative", shown < 0).toggleClass("is-locked", locked)
                    .attr("title", branch.id === ownBranch ? "This invoice's branch" : (locked ? "No stock to bring from this branch" : (branch.available <= 0 ? "Sold from this branch at zero stock (its stock goes below zero)" : "Brought from this branch (a Product Send record is made)")));
                const radio = $("<input>", {type: "radio", name: group, value: branch.id}).prop("checked", branch.id === chosen).prop("disabled", locked);
                radio.on("change", function(){
                    input.val(branch.id === ownBranch ? "" : String(branch.id));
                    row.find(".stock").val(shown);
                    // One branch picked: the others are hidden (Change branch shows them again).
                    box.find(".any-branch-choice").removeClass("is-picked");
                    label.addClass("is-picked");
                    box.addClass("is-picked");
                });
                label.append(radio).append($("<span>").text(branch.name + " [" + shown + "]"));
                box.append(label);
                if(branch.id === chosen && chosen !== ownBranch) row.find(".stock").val(shown);
            });
            $("<span>").addClass("any-branch-more").text("Change branch").on("click", function(){ box.removeClass("is-picked"); }).appendTo(box);
        }, "json");
    }
    $(document).on("change", tableSelector + " select.product", function(){
        const row = $(this).closest("tr");
        sourceInput(row).val("");
        row.removeData("source-branch");
        load(row);
    });
    $(document).on("change", tableSelector + " .product-variant", function(){ load($(this).closest("tr")); });
    // A new line is a copy of an earlier one: its copied branch radios share the earlier line's
    // radio group, and the copied checked one took the tick away from the earlier line. The copy
    // starts empty, and every line's tick is put back from what it sends (source_branch_id).
    function restoreTicks(){
        $(tableSelector + " tbody tr").each(function(){
            const row = $(this);
            if(!row.find("select.product").val()){ row.find(".any-branch-list").empty(); row.find("input.any-branch-source").val(""); return; }
            const chosen = String(parseInt(row.find("input.any-branch-source").val(), 10) || ownBranch);
            row.find(".any-branch-list input[type=radio]").each(function(){ this.checked = String(this.value) === chosen; });
        });
    }
    function freshCopy(node){
        const row = $(node);
        row.find(".any-branch-list").remove();
        row.find("input.any-branch-source").val("");
        row.removeData("source-branch");
    }
    $(document).on("click", "#addRow, #add-edit-row, .add-row", function(){ setTimeout(restoreTicks, 50); });
    $(function(){
        const body = $(tableSelector + " tbody")[0];
        if(body && window.MutationObserver) new MutationObserver(function(changes){
            let added = false;
            changes.forEach(function(change){
                Array.prototype.forEach.call(change.addedNodes, function(node){
                    if(node.nodeType === 1 && node.tagName === "TR"){ added = true; if(!$(node).find("select.product").val()) freshCopy(node); }
                });
            });
            if(added) restoreTicks();
        }).observe(body, {childList: true});
    });
    $(function(){
        $(tableSelector + " tbody tr").each(function(){
            const row = $(this);
            sourceInput(row);
            if(row.find("select.product").val()) load(row);
        });
        // Every line sends its source (empty: this branch), so the lists stay in line order.
        const form = $(tableSelector).closest("form")[0];
        if(form) form.addEventListener("submit", function(){
            $(tableSelector + " tbody tr").each(function(){ sourceInput($(this)); });
        }, true);
    });
})();
</script>
HTML;
}
