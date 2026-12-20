<?php
/*
 * Sale by Model (Admin → Invoice Settings): products carry a Model in their Purchase Details
 * (products/index.php → Add / Edit Product). With this option Active, Create Invoice and Vendor
 * Purchase get a Model column left of Product: pick a model (searchable drop-down) and only that
 * model's products are listed in the row's Product box. "All models" lists every product again.
 * It only narrows the list: what is saved, stock and the ledger stay as they are.
 * Inventory & Sales only (Purchase Details, and so Model, exist only there). Off by default.
 */

require_once __DIR__ . '/product_purchase_details_helper.php';

function sale_by_model_schema($conn)
{
    if (!schema_once('sale_by_model_column')) return;
    $result = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'sale_by_model'");
    if ($result && mysqli_num_rows($result) === 0) {
        mysqli_query($conn, "ALTER TABLE users ADD COLUMN sale_by_model TINYINT(1) NOT NULL DEFAULT 0");
    }
}

// The company's saved choice (whatever its type).
function sale_by_model_saved($conn, $user_id)
{
    sale_by_model_schema($conn);
    $row = mysqli_fetch_row(mysqli_query($conn, 'SELECT sale_by_model FROM users WHERE id=' . (int)$user_id . ' LIMIT 1'));
    return (int)($row[0] ?? 0) === 1;
}

// Is the Model column shown (option Active, and an Inventory & Sales company)?
function sale_by_model_enabled($conn, $user_id)
{
    return product_purchase_details_enabled() && sale_by_model_saved($conn, $user_id);
}

function sale_by_model_save($conn, $user_id, $on)
{
    sale_by_model_schema($conn);
    $value = $on ? 1 : 0;
    $stmt = mysqli_prepare($conn, 'UPDATE users SET sale_by_model=? WHERE id=?');
    $user_id = (int)$user_id;
    mysqli_stmt_bind_param($stmt, 'ii', $value, $user_id);
    return mysqli_stmt_execute($stmt);
}

// [product_id => model] of the company's products that have a Model written.
function sale_by_model_map($conn, $user_id)
{
    product_purchase_details_schema($conn);
    $map = [];
    $result = mysqli_query($conn, "SELECT product_id, model FROM product_purchase_details WHERE user_id=" . (int)$user_id . " AND model IS NOT NULL AND model<>''");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $map[(int)$row['product_id']] = trim((string)$row['model']);
    }
    return $map;
}

function sale_by_model_th($width = '13%')
{
    return '<th class="sbm-model-column" style="width:' . htmlspecialchars($width) . ';min-width:130px">Model</th>';
}

// The row's Model box (not posted: it only narrows the Product list).
function sale_by_model_td(array $map)
{
    $models = array_values(array_unique(array_values($map)));
    natcasesort($models);
    $html = '<td class="sbm-model-column"><select class="form-control sbm-model" aria-label="Model"><option value="">All models</option>';
    foreach ($models as $model) {
        $html .= '<option value="' . htmlspecialchars($model, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($model) . '</option>';
    }
    return $html . '</select></td>';
}

/*
 * The script: $table is the products table (#productTable, #purchaseTable). Every row's Model box
 * gets a searchable drop-down; picking a model rebuilds the row's Product box with that model's
 * products only (the blank and "+ Add New Product" choices stay). New rows start with all products.
 */
function sale_by_model_script($table, array $map)
{
    $config = json_encode(['table' => (string)$table, 'map' => (object)$map], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    return '<script>
(function(){
    var c = ' . $config . ', $ = window.jQuery;
    if(!$ || !$.fn.select2) return;
    var table = $(c.table), allOptions = null;
    function cleanOptions(select){
        var copy = select.clone();
        copy.find("option").removeAttr("data-select2-id").prop("selected", false);
        return copy.html();
    }
    function productSelect2(select){
        select.select2({theme: "bootstrap4", width: "100%", placeholder: "Select Product", allowClear: true});
    }
    function initModel(row){
        var model = row.find(".sbm-model");
        if(!model.length || model.hasClass("select2-hidden-accessible")) return;
        model.select2({theme: "bootstrap4", width: "100%", placeholder: "All models"});
    }
    // A row\'s Product box with the products of this model (all products for "").
    function filterRow(row, model){
        var product = row.find(".product");
        if(!product.length || allOptions === null) return;
        var current = product.val();
        var list = $("<select>").html(allOptions);
        if(model !== ""){
            list.find("option").each(function(){
                var value = this.value;
                if(value === "" || value === "__new__") return;
                if((c.map[value] || "") !== model) $(this).remove();
            });
        }
        if(product.hasClass("select2-hidden-accessible")) product.select2("destroy");
        product.html(list.html());
        var keep = current && product.find("option").filter(function(){ return this.value === current; }).length;
        product.val(keep ? current : "");
        productSelect2(product);
        if(!keep && current) product.trigger("change");
    }
    $(function(){
        var first = table.find("tbody tr:first .product");
        if(!first.length) return;
        allOptions = cleanOptions(first);
        var allCount = $("<select>").html(allOptions).find("option").length;
        // A line that already has a product (Edit Invoice): its model is picked and the list narrowed.
        table.find("tbody tr").each(function(){
            var row = $(this), pid = row.find(".product").val(), model = pid ? (c.map[pid] || "") : "";
            initModel(row);
            if(model !== ""){
                row.find(".sbm-model").val(model).trigger("change.select2");
                filterRow(row, model);
            }
        });
        $(document).on("change", c.table + " .sbm-model", function(){ filterRow($(this).closest("tr"), $(this).val() || ""); });
        // The form cleared after a save: every row back to all models.
        table.closest("form").on("reset", function(){
            setTimeout(function(){
                table.find("tbody tr").each(function(){
                    $(this).find(".sbm-model").val("").trigger("change.select2");
                    filterRow($(this), "");
                });
            }, 0);
        });
        // A new row (a copy of the first one) starts with every product and no model.
        new MutationObserver(function(changes){
            changes.forEach(function(change){
                Array.prototype.forEach.call(change.addedNodes, function(node){
                    if(node.nodeType !== 1 || node.tagName !== "TR") return;
                    var row = $(node);
                    setTimeout(function(){
                        // The Product drop-down the page opened for the new line (Edit Invoice) opens again
                        // after the Model box is set up (setting it up closes open drop-downs).
                        var product = row.find(".product"), wasOpen = !!(product.data("select2") && product.data("select2").isOpen && product.data("select2").isOpen());
                        row.find(".sbm-model").next(".select2-container").remove();
                        row.find(".sbm-model").removeClass("select2-hidden-accessible").removeAttr("data-select2-id tabindex aria-hidden").val("");
                        initModel(row);
                        // Already the full list (a fresh line): left as it is.
                        if(row.find(".product option").length !== allCount) filterRow(row, "");
                        if(wasOpen && row.find(".product").hasClass("select2-hidden-accessible")) row.find(".product").select2("open");
                    }, 0);
                });
            });
        }).observe(table.find("tbody")[0], {childList: true});
    });
})();
</script>';
}
