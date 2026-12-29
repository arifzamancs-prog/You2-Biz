<?php
// Products → Re-brand: turn a quantity of one product into another product in a chosen branch
// (the first one's stock goes down, the other's goes up). History below: 10 at a time with
// "Load more", instant search, column show / hide and widths (table tools).
// includes/product_rebrand_helper.php
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/product_rebrand_helper.php';

product_rebrand_require_access($conn);
product_rebrand_tables($conn);

$user_id = (int)$_SESSION['user_id'];
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$qty_text = static fn($v) => rtrim(rtrim(number_format((float)$v, 4, '.', ''), '0'), '.');
$branches = product_rebrand_branches($conn, $user_id);

// A product picked: its variants with the stock of each in the branch.
if (isset($_GET['variants'])) {
    header('Content-Type: application/json');
    $branch_id = (int)($_GET['branch'] ?? 0);
    $pid = (int)$_GET['variants'];
    $ok = isset($branches[$branch_id]) && mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM products WHERE id={$pid} AND user_id={$user_id} LIMIT 1"));
    echo json_encode($ok ? ['ok' => true, 'variants' => product_rebrand_variants($conn, $user_id, $branch_id, $pid)] : ['ok' => false]);
    exit;
}

// One history row (the page and "Load more" / search use the same).
$row_html = static function (array $r) use ($h, $qty_text) {
    $product = static function ($name, $sku, $variant) use ($h) {
        return '<strong>' . $h($name ?? 'Deleted product') . '</strong>'
            . ($variant !== '' ? ' <span class="badge badge-light border">' . $h($variant) . '</span>' : '')
            . (trim((string)$sku) !== '' ? '<br><span class="rb-meta">[' . $h($sku) . ']</span>' : '');
    };
    return '<tr>'
        . '<td class="text-nowrap">' . $h($r['rebrand_no']) . '</td>'
        . '<td class="text-nowrap">' . $h(app_date($r['rebrand_date'])) . '</td>'
        . '<td>' . $h($r['branch_name'] ?? '') . '</td>'
        . '<td>' . $product($r['from_name'], $r['from_sku'], (string)$r['from_variant']) . '</td>'
        . '<td class="text-center text-muted"><i class="fas fa-long-arrow-alt-right"></i></td>'
        . '<td>' . $product($r['to_name'], $r['to_sku'], (string)$r['to_variant']) . '</td>'
        . '<td class="text-right font-weight-bold">' . $h($qty_text($r['quantity'])) . '</td>'
        . '<td class="text-right">' . number_format((float)$r['unit_cost'], 2) . '</td>'
        . '<td class="text-right">' . number_format((float)$r['total_cost'], 2) . '</td>'
        . '<td>' . $h($r['note']) . '</td>'
        . '<td>' . $h($r['created_by_name']) . '<br><span class="rb-meta">' . $h(app_datetime($r['created_at'])) . '</span></td>'
        . '</tr>';
};

// History part: search and paging without reloading the page.
if (isset($_GET['list'])) {
    header('Content-Type: application/json');
    $limit = in_array((int)($_GET['limit'] ?? 10), [10, 25, 50, 100], true) ? (int)$_GET['limit'] : 10;
    $part = product_rebrand_rows($conn, $user_id, (string)($_GET['q'] ?? ''), (int)($_GET['offset'] ?? 0), $limit);
    echo json_encode(['ok' => true, 'html' => implode('', array_map($row_html, $part['rows'])), 'count' => count($part['rows']), 'more' => $part['more']]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    stock_verify_csrf();
    try {
        $id = product_rebrand_save($conn, $user_id, $_POST);
        header('Location: rebrand.php?saved=' . $id);
    } catch (RuntimeException $e) {
        $_SESSION['rebrand_error'] = $e->getMessage();
        $_SESSION['rebrand_old'] = array_intersect_key($_POST, array_flip(['branch_id', 'from_product_id', 'from_variant', 'to_product_id', 'to_variant', 'quantity', 'rebrand_date', 'note']));
        header('Location: rebrand.php');
    } catch (Throwable $e) {
        error_log('Re-brand: ' . $e->getMessage());
        $_SESSION['rebrand_error'] = 'The re-brand could not be saved. Nothing was changed. Please try again.';
        header('Location: rebrand.php');
    }
    exit;
}

$error = (string)($_SESSION['rebrand_error'] ?? '');
$old = (array)($_SESSION['rebrand_old'] ?? []);
unset($_SESSION['rebrand_error'], $_SESSION['rebrand_old']);
$saved = null;
if (!empty($_GET['saved'])) {
    $saved = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT r.rebrand_no, r.quantity, fp.product_name AS from_name, tp.product_name AS to_name FROM product_rebrands r LEFT JOIN products fp ON fp.id=r.from_product_id LEFT JOIN products tp ON tp.id=r.to_product_id WHERE r.id=' . (int)$_GET['saved'] . ' AND r.user_id=' . $user_id . ' LIMIT 1'));
}
$products = product_rebrand_products($conn, $user_id);
$default_branch = (int)($old['branch_id'] ?? selected_branch_id($conn, false));
if (!isset($branches[$default_branch])) $default_branch = (int)(array_key_first($branches) ?? 0);
$first = product_rebrand_rows($conn, $user_id, '', 0, 10);

// Products with a Model (Purchase Details): a Model box above each product box narrows its list.
require_once '../includes/product_display_helper.php';
require_once '../includes/sale_by_model_helper.php';
$model_map = sale_by_model_map($conn, $user_id);
$models = array_values(array_unique(array_values($model_map)));
natcasesort($models);
$model_select = static function ($side) use ($models, $h) {
    if (!$models) return '';
    $html = '<select id="rb-' . $side . '-model" class="form-control rb-model mb-2" data-side="' . $side . '" aria-label="Model"><option value="">All models</option>';
    foreach ($models as $m) $html .= '<option value="' . $h($m) . '">' . $h($m) . '</option>';
    return $html . '</select>';
};
// "Name [Code: ...] [Brand: ...]" (Brand: the product's sub category, when it has one).
$product_options = static function ($selected) use ($products, $model_map, $h) {
    $html = '<option value=""></option>';
    foreach ($products as $p) {
        $model = $model_map[(int)$p['id']] ?? '';
        $html .= '<option value="' . (int)$p['id'] . '"' . ($model !== '' ? ' data-model="' . $h($model) . '"' : '') . ((int)$selected === (int)$p['id'] ? ' selected' : '') . '>'
            . $h(product_option_label($p['product_name'], $p['sku'], true, $p['brand'])) . '</option>';
    }
    return $html;
};

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<style>
.rb-meta{color:#6c757d;font-size:.82em}
.rb-side{border:1px solid #e5e7eb;border-radius:8px;padding:12px 14px;height:100%}
.rb-side.from{background:#fff7f7;border-color:#f5c2c7}
.rb-side.to{background:#f3fbf5;border-color:#badbcc}
.rb-side-head{font-weight:700;margin-bottom:8px}
.rb-side.from .rb-side-head{color:#b02a37}
.rb-side.to .rb-side-head{color:#146c43}
.rb-arrow{display:flex;align-items:center;justify-content:center;font-size:28px;color:#6c757d}
.rb-stock{font-size:.9em;margin-top:6px;min-height:1.4em}
#rb-history-card > .card-header{display:flex;align-items:center}
#rb-history-card > .card-header > .tt-filter{margin-left:auto}
#rb-history td,#rb-history th{vertical-align:middle}
@media (max-width:767px){.rb-arrow{transform:rotate(90deg);padding:6px 0}}
</style>
<section class="content"><div class="container-fluid">

<?php if ($error !== '') { ?><div class="alert alert-danger"><?= $h($error); ?></div><?php } ?>
<?php if ($saved) { ?><div class="alert alert-success"><i class="fas fa-check-circle mr-1"></i><?= $h($saved['rebrand_no']); ?>: <?= $h($qty_text($saved['quantity'])); ?> × <?= $h($saved['from_name']); ?> re-branded as <?= $h($saved['to_name']); ?>.</div><?php } ?>

<div class="card card-outline card-primary">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-random mr-2"></i>Re-brand <small class="text-muted">(turn a product's stock into another product)</small></h3></div>
    <div class="card-body">
        <?php if (!$branches) { ?>
            <div class="alert alert-light border mb-0">No active branch is available for this login.</div>
        <?php } elseif (count($products) < 2) { ?>
            <div class="alert alert-light border mb-0">Add at least two stock products first.</div>
        <?php } else { ?>
        <form method="post" id="rb-form" autocomplete="off">
            <input type="hidden" name="stock_csrf" value="<?= $h(stock_csrf_token()); ?>">
            <input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(24)); ?>">
            <div class="form-row">
                <div class="col-md-3 mb-3"><label class="mb-1">Branch <span class="text-danger">*</span></label>
                    <select name="branch_id" id="rb-branch" class="form-control" required>
                        <?php foreach ($branches as $b) { ?><option value="<?= (int)$b['id']; ?>" <?= (int)$b['id'] === $default_branch ? 'selected' : ''; ?>><?= $h($b['branch_name'] . (!empty($b['is_head_office']) ? ' (Head Office)' : '')); ?></option><?php } ?>
                    </select>
                    <small class="rb-meta">Stock goes down and up in this branch.</small></div>
                <div class="col-md-2 mb-3"><label class="mb-1">Date <span class="text-danger">*</span></label>
                    <input type="date" name="rebrand_date" class="form-control" value="<?= $h($old['rebrand_date'] ?? date('Y-m-d')); ?>" required></div>
            </div>
            <div class="form-row align-items-stretch">
                <div class="col-md-5 mb-3"><div class="rb-side from">
                    <div class="rb-side-head"><i class="fas fa-minus-circle mr-1"></i>From product (stock goes down)</div>
                    <?= $model_select('from'); ?>
                    <select name="from_product_id" id="rb-from" class="form-control rb-product" required><?= $product_options($old['from_product_id'] ?? 0); ?></select>
                    <select name="from_variant" id="rb-from-variant" class="form-control mt-2 d-none"></select>
                    <div class="rb-stock" id="rb-from-stock"></div>
                </div></div>
                <div class="col-md-2 mb-3 rb-arrow"><i class="fas fa-arrow-right"></i></div>
                <div class="col-md-5 mb-3"><div class="rb-side to">
                    <div class="rb-side-head"><i class="fas fa-plus-circle mr-1"></i>To product (stock goes up)</div>
                    <?= $model_select('to'); ?>
                    <select name="to_product_id" id="rb-to" class="form-control rb-product" required><?= $product_options($old['to_product_id'] ?? 0); ?></select>
                    <select name="to_variant" id="rb-to-variant" class="form-control mt-2 d-none"></select>
                    <div class="rb-stock" id="rb-to-stock"></div>
                </div></div>
            </div>
            <div class="form-row align-items-end">
                <div class="col-md-2 mb-2"><label class="mb-1">Quantity <span class="text-danger">*</span></label>
                    <input type="number" name="quantity" id="rb-qty" class="form-control" min="1" step="1" value="<?= $h($old['quantity'] ?? ''); ?>" required></div>
                <div class="col-md-7 mb-2"><label class="mb-1">Note</label>
                    <input type="text" name="note" class="form-control" maxlength="500" placeholder="Optional" value="<?= $h($old['note'] ?? ''); ?>"></div>
                <div class="col-md-3 mb-2"><button type="submit" class="btn btn-primary btn-block" id="rb-save"><i class="fas fa-random mr-1"></i>Re-brand</button></div>
            </div>
            <small class="text-muted">The stock keeps its purchase cost: the new product gets the same cost, so the stock value and the wallets do not change.</small>
        </form>
        <?php } ?>
    </div>
</div>

<div class="card card-outline card-secondary" id="rb-history-card">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-history mr-2"></i>History</h3><span id="rb-history-tools"></span></div>
    <div class="card-body">
        <div class="d-flex flex-wrap align-items-center justify-content-between mb-2" style="gap:8px">
            <label class="mb-0 font-weight-normal">Show
                <select id="rb-limit" class="custom-select custom-select-sm d-inline-block w-auto mx-1"><option>10</option><option>25</option><option>50</option><option>100</option></select> entries</label>
            <label class="mb-0 font-weight-normal">Search: <input type="search" id="rb-search" class="form-control form-control-sm d-inline-block ml-1" style="width:240px" placeholder="No, product, code, branch, note"></label>
        </div>
        <div class="table-responsive">
        <table class="table table-bordered table-striped table-sm mb-0" id="rb-history" data-table-tools="#rb-history-tools">
            <thead class="thead-light"><tr>
                <th>Re-brand No</th><th>Date</th><th>Branch</th><th>From Product</th><th style="width:34px"></th><th>To Product</th>
                <th class="text-right">Qty</th><th class="text-right">Unit Cost</th><th class="text-right">Total Cost</th><th>Note</th><th>By</th>
            </tr></thead>
            <tbody id="rb-rows"><?= implode('', array_map($row_html, $first['rows'])); ?></tbody>
        </table>
        </div>
        <div class="text-center text-muted py-3<?= $first['rows'] ? ' d-none' : ''; ?>" id="rb-empty">No re-brand yet.</div>
        <div class="text-center mt-3"><button type="button" class="btn btn-outline-secondary btn-sm<?= $first['more'] ? '' : ' d-none'; ?>" id="rb-more"><i class="fas fa-angle-double-down mr-1"></i>Load more</button></div>
    </div>
</div>

</div></section>
<?php
$page_script = ($page_script ?? '') . '<script>
(function ($) {
    var oldVariants = ' . json_encode(['from' => (string)($old['from_variant'] ?? ''), 'to' => (string)($old['to_variant'] ?? '')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';
    var num = function (v) { return (Math.round(v * 10000) / 10000).toLocaleString("en-US"); };
    var productSelect2 = function (el) { if ($.fn.select2) el.select2({theme: "bootstrap4", width: "100%", placeholder: "Type to search a product"}); };
    var allProducts = {};
    ["from", "to"].forEach(function (side) {
        var el = $("#rb-" + side), copy = el.clone();
        copy.find("option").prop("selected", false);
        allProducts[side] = copy.html();
        // A product already chosen (after an error): its model is picked.
        var model = el.find("option:selected").attr("data-model") || "";
        if (model) $("#rb-" + side + "-model").val(model);
    });
    productSelect2($(".rb-product"));
    if ($.fn.select2) $(".rb-model").select2({theme: "bootstrap4", width: "100%", placeholder: "All models"});
    // A model picked: only that model\'s products in the box ("All models": every product).
    function filterByModel(side) {
        var el = $("#rb-" + side), model = $("#rb-" + side + "-model").val() || "", current = el.val();
        var list = $("<select>").html(allProducts[side]);
        if (model) list.find("option").each(function () { if (this.value !== "" && ($(this).attr("data-model") || "") !== model) $(this).remove(); });
        if (el.hasClass("select2-hidden-accessible")) el.select2("destroy");
        el.html(list.html());
        var keep = current && el.find("option").filter(function () { return this.value === current; }).length;
        el.val(keep ? current : "");
        productSelect2(el);
        if (!keep && current) el.trigger("change");
    }
    $(".rb-model").on("change", function () { filterByModel($(this).attr("data-side")); });
    ["from", "to"].forEach(function (side) { if ($("#rb-" + side + "-model").val()) filterByModel(side); });
    // A product (or the branch) picked: its variants and the stock of each in the branch.
    function load(side) {
        var product = $("#rb-" + side).val(), branch = $("#rb-branch").val(), box = $("#rb-" + side + "-variant"), info = $("#rb-" + side + "-stock");
        box.empty().addClass("d-none"); info.text("");
        if (!product || !branch) { check(); return; }
        info.html("<span class=\"text-muted\">Loading stock…</span>");
        $.getJSON("rebrand.php", {variants: product, branch: branch}).done(function (r) {
            if (!r || !r.ok) { info.text(""); return; }
            var named = r.variants.length > 1 || r.variants[0].name !== "";
            r.variants.forEach(function (v) {
                $("<option>").val(v.name).text((v.name || "Stock") + " (in stock: " + num(v.stock) + ")").attr("data-stock", v.stock).appendTo(box);
            });
            if (oldVariants[side] && box.find("option").filter(function () { return this.value === oldVariants[side]; }).length) box.val(oldVariants[side]);
            oldVariants[side] = "";
            box.toggleClass("d-none", !named);
            showStock(side);
        }).fail(function () { info.html("<span class=\"text-danger\">Stock could not be loaded.</span>"); });
    }
    function showStock(side) {
        var opt = $("#rb-" + side + "-variant option:selected"), stock = parseFloat(opt.attr("data-stock"));
        if (isNaN(stock)) { $("#rb-" + side + "-stock").text(""); check(); return; }
        $("#rb-" + side + "-stock").html("In stock in this branch: <b>" + num(stock) + "</b>");
        check();
    }
    // Quantity: no more than the From product has in the branch.
    function check() {
        var stock = parseFloat($("#rb-from-variant option:selected").attr("data-stock")), qty = $("#rb-qty");
        if (isNaN(stock)) { qty.removeAttr("max"); return; }
        qty.attr("max", Math.floor(stock));
        $("#rb-from-stock").toggleClass("text-danger", (parseFloat(qty.val()) || 0) > stock);
    }
    $("#rb-from").on("change", function () { load("from"); });
    $("#rb-to").on("change", function () { load("to"); });
    $("#rb-branch").on("change", function () { load("from"); load("to"); });
    $("#rb-from-variant").on("change", function () { showStock("from"); });
    $("#rb-to-variant").on("change", function () { showStock("to"); });
    $("#rb-qty").on("input", check);
    if ($("#rb-from").val()) load("from");
    if ($("#rb-to").val()) load("to");
    $("#rb-form").on("submit", function (e) {
        if ($("#rb-from").val() === $("#rb-to").val() && $("#rb-from-variant").val() === $("#rb-to-variant").val()) { e.preventDefault(); alert("Select two different products."); return; }
        $("#rb-save").prop("disabled", true);
    });

    // History: 10 (Show entries) at a time, "Load more" for the next; the search asks the server
    // as you type, so it finds every re-brand, not only those loaded.
    var rows = $("#rb-rows"), more = $("#rb-more"), offset = rows.children("tr").length, busy = null, timer = 0;
    function fetchRows(reset) {
        if (busy) busy.abort();
        var limit = parseInt($("#rb-limit").val(), 10) || 10;
        if (reset) offset = 0;
        more.prop("disabled", true);
        busy = $.getJSON("rebrand.php", {list: 1, q: $("#rb-search").val(), offset: offset, limit: limit}).done(function (r) {
            if (!r || !r.ok) return;
            if (reset) rows.html(r.html); else rows.append(r.html);
            offset += r.count;
            more.toggleClass("d-none", !r.more);
            $("#rb-empty").toggleClass("d-none", rows.children("tr").length > 0).text($("#rb-search").val() ? "Nothing found." : "No re-brand yet.");
            $("#rb-history").trigger("draw.dt");
        }).always(function () { busy = null; more.prop("disabled", false); });
    }
    more.on("click", function () { fetchRows(false); });
    $("#rb-limit").on("change", function () { fetchRows(true); });
    $("#rb-search").on("input", function () { clearTimeout(timer); timer = setTimeout(function () { fetchRows(true); }, 250); })
        .on("keydown", function (e) { if (e.key === "Enter") e.preventDefault(); });
})(jQuery);
</script>';
require_once '../includes/footer.php';
