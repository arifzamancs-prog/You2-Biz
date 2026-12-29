<?php
// Sales → Create Invoice(DO): on the left a DO sale to a customer (pick one or more DOs: their
// products come in fixed, the sale price can be changed, the purchase price is behind the eye);
// on the right a DO purchase from a vendor with its own DO No.; the last 10 DOs below (More: all).
// The sale is saved by sales/save_invoice.php and the purchase by purchases/save_purchase.php, so
// stock, dues and wallets work as usual. includes/do_sales_helper.php
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/do_sales_helper.php';
require_once '../includes/stock_module_helper.php';
require_once '../includes/product_category_helper.php';

$user_id = (int)$_SESSION['user_id'];
if (is_super_admin_user() || is_agent_user() || !do_sales_enabled($conn, $user_id)) {
    header('Location: ' . app_path('dashboard.php?error=Permission denied'));
    exit;
}
do_sales_schema($conn);
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$vendor_word = function_exists('supplier_display_text') ? supplier_display_text('Supplier') : 'Vendor';
$error = (string)($_SESSION['do_error'] ?? '');
unset($_SESSION['do_error']);
$purchased = !empty($_GET['purchased']) ? (int)$_GET['purchased'] : 0;
$sold = !empty($_GET['sold']) ? (int)$_GET['sold'] : 0;

// Sale side: customers, the DOs not sold yet (with their lines) and this branch's wallets.
$customers = mysqli_fetch_all(mysqli_query($conn, "SELECT id, customer_name, customer_code, phone FROM customers WHERE user_id={$user_id} ORDER BY customer_name ASC"), MYSQLI_ASSOC);
$available = do_sales_list($conn, $user_id, ['status' => 'available']);
$available_lines = do_sales_lines($conn, $user_id, array_column($available, 'id'), true);
$sale_branch = (int)selected_branch_id($conn, true);
// The Cheque Payment wallet (is_system 2) holds cheques received: listed on the sale side only
// (money in), as on Create Invoice; a purchase is not paid from it.
$wallet_rows = static function ($branch, $with_cheque = false) use ($conn, $user_id) {
    return mysqli_fetch_all(mysqli_query($conn, "SELECT id, wallet_name, balance FROM wallets WHERE user_id={$user_id} AND branch_id=" . (int)$branch . " AND status='active'" . ($with_cheque ? '' : ' AND is_system<>2') . " ORDER BY (is_system=1) DESC, is_system DESC, wallet_name"), MYSQLI_ASSOC);
};
require_once '../includes/cheque_helper.php';
ensure_cheque_tables($conn);
ensure_cheque_wallet($conn, $user_id, $sale_branch);
$sale_wallets = $wallet_rows($sale_branch, true);
// Purchase side: vendors, products (with variants) and the Head Office wallets (a purchase is paid from there).
$suppliers = mysqli_fetch_all(mysqli_query($conn, "SELECT id, supplier_name, supplier_code, phone FROM suppliers WHERE user_id={$user_id} AND status='active' ORDER BY supplier_name"), MYSQLI_ASSOC);
$products = mysqli_fetch_all(mysqli_query($conn, "SELECT p.id, p.product_name, p.sku, p.purchase_price, p.sale_price FROM products p INNER JOIN product_categories c ON c.id=p.category_id
    WHERE p.user_id={$user_id} AND p.status='active' AND c.category_type='stock_product' ORDER BY p.product_name"), MYSQLI_ASSOC);
$variant_map = product_variant_names_by_product($conn, $user_id);
$purchase_wallets = $wallet_rows(stock_head_office_id($conn, $user_id));
$recent = do_sales_list($conn, $user_id, [], 10);

$product_js = [];
foreach ($products as $p) {
    $product_js[(int)$p['id']] = ['name' => $p['product_name'], 'sku' => (string)$p['sku'], 'cost' => (float)$p['purchase_price'], 'price' => (float)$p['sale_price'], 'variants' => array_values($variant_map[(int)$p['id']] ?? [])];
}
$do_js = [];
foreach ($available as $do) {
    if (empty($available_lines[(int)$do['id']]['lines'])) continue;
    $do_js[(int)$do['id']] = ['no' => $do['do_no'], 'vendor' => (string)$do['supplier_name'], 'lines' => $available_lines[(int)$do['id']]['lines']];
}

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<style>
.do-form .form-group{margin-bottom:.6rem}.do-form label{margin-bottom:.15rem;font-size:.88rem}
.do-card{border-top:3px solid #dc3545}.do-card.do-buy{border-top-color:#28a745}
.do-card .card-header{padding:.55rem 1rem}.do-card .card-title{font-size:1.05rem;font-weight:600}
.do-no{display:inline-block;font-weight:700;background:#fff3cd;color:#856404;border:1px solid #ffe08a;border-radius:4px;padding:1px 7px;white-space:nowrap}
#do-sale-lines td,#do-sale-lines th,#do-buy-lines td,#do-buy-lines th{vertical-align:middle}
.do-cv{display:none}.do-show-cost .do-cv{display:inline}.do-show-cost .do-mask{display:none}.do-mask{letter-spacing:2px}
.do-eye{cursor:pointer;color:#6c757d;margin-left:4px}.do-eye:hover{color:#007bff}
.do-sum{font-size:1.1rem;font-weight:700}
.do-vqty{display:flex;flex-wrap:wrap;gap:4px;margin-top:4px}.do-vqty label{display:flex;align-items:center;gap:3px;font-size:.78rem;margin:0}.do-vqty input{width:70px}
.do-badge-sold{background:#e7f6ec;color:#1e7e34;font-weight:700;font-size:11px;padding:2px 7px;border-radius:10px}
.do-badge-open{background:#fff4e5;color:#b45309;font-weight:700;font-size:11px;padding:2px 7px;border-radius:10px}
</style>
<section class="content"><div class="container-fluid">

<?php if ($error !== '') { ?><div class="alert alert-danger do-flash"><?= $h($error); ?></div><?php } ?>
<?php if ($purchased) { ?><div class="alert alert-success do-flash d-flex align-items-center flex-wrap"><span><i class="fas fa-check-circle mr-1"></i>DO purchase saved.</span>
    <a href="../purchases/print_purchase.php?id=<?= $purchased; ?>" target="_blank" class="btn btn-sm btn-light ml-auto"><i class="fas fa-print mr-1"></i>Print Purchase</a></div><?php } ?>
<?php if ($sold) { ?><div class="alert alert-success do-flash d-flex align-items-center flex-wrap"><span><i class="fas fa-check-circle mr-1"></i>DO sale saved.</span>
    <a href="../sales/print_invoice.php?id=<?= $sold; ?>" target="_blank" class="btn btn-sm btn-light ml-auto"><i class="fas fa-print mr-1"></i>Print Invoice</a></div><?php } ?>
<div class="alert alert-danger" id="do-sale-error" style="display:none"></div>

<div class="d-flex align-items-center mb-2">
    <h4 class="mb-0"><i class="fas fa-truck-loading mr-2"></i>Create Invoice(DO)</h4>
    <small class="text-muted ml-3">Delivery Order: buy with a DO No., then sell the DO whole to a customer.</small>
</div>

<div class="row">
    <?php // Left: DO sale. ?>
    <div class="col-xl-6 d-flex">
        <div class="card do-card flex-fill">
            <div class="card-header"><h3 class="card-title"><i class="fas fa-file-invoice text-danger mr-2"></i>DO Sale <small class="text-muted">(to a customer)</small></h3></div>
            <div class="card-body do-form">
                <form id="do-sale-form" autocomplete="off">
                    <input type="hidden" name="stock_csrf" value="<?= $h(stock_csrf_token()); ?>">
                    <input type="hidden" name="ajax" value="1">
                    <input type="hidden" name="action" value="print">
                    <input type="hidden" name="do_purchase_ids" id="do-ids">
                    <input type="hidden" name="grand_total" id="do-grand">
                    <input type="hidden" name="due_amount" id="do-due">
                    <input type="hidden" name="payment_status" id="do-status" value="due">
                    <div class="row">
                        <div class="col-md-12 form-group">
                            <label>Customer <span class="text-danger">*</span></label>
                            <select name="customer_id" id="do-customer" class="form-control">
                                <option value=""></option>
                                <option value="__new__">+ New customer</option>
                                <?php foreach ($customers as $c) { ?><option value="<?= (int)$c['id']; ?>"><?= $h($c['customer_name'] . (trim((string)$c['customer_code']) !== '' ? ' [' . $c['customer_code'] . ']' : '') . (trim((string)$c['phone']) !== '' ? ' [Phone: ' . $c['phone'] . ']' : '')); ?></option><?php } ?>
                            </select>
                        </div>
                        <div class="col-12" id="do-new-customer" style="display:none"><div class="row">
                            <div class="col-md-4 form-group"><label>Name</label><input type="text" name="customer_name" class="form-control" maxlength="150"></div>
                            <div class="col-md-4 form-group"><label>Phone <span class="text-danger">*</span></label><input type="text" name="customer_phone" class="form-control" maxlength="40"></div>
                            <div class="col-md-4 form-group"><label>Address</label><input type="text" name="customer_address" class="form-control" maxlength="255"></div>
                        </div></div>
                        <div class="col-md-12 form-group">
                            <label>DO No. <span class="text-danger">*</span> <small class="text-muted">(one or more)</small></label>
                            <select id="do-pick" class="form-control" multiple>
                                <?php foreach ($do_js as $id => $do) { ?><option value="<?= (int)$id; ?>"><?= $h($do['no'] . ' — ' . $do['vendor'] . ' (' . count($do['lines']) . ' item' . (count($do['lines']) === 1 ? '' : 's') . ')'); ?></option><?php } ?>
                            </select>
                            <?php if (!$do_js) { ?><small class="text-muted">No DO waiting to be sold. Buy one on the right.</small><?php } ?>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-bordered table-sm mb-2 do-show-cost" id="do-sale-lines">
                            <thead class="thead-light"><tr><th>DO No.</th><th>Product</th><th class="text-right" style="width:70px">Qty</th><th class="text-right do-cost" style="width:130px">Purchase Price <i class="fas fa-eye-slash do-eye" id="do-eye" title="Show / hide the purchase price"></i></th><th style="width:130px">Sale Price</th><th class="text-right" style="width:120px">Total</th></tr></thead>
                            <tbody><tr class="do-empty"><td colspan="6" class="text-center text-muted">Pick a DO No.</td></tr></tbody>
                            <tfoot><tr><td colspan="3" class="text-right font-weight-bold">Grand Total</td><td class="do-cost text-right text-muted" id="do-cost-total"></td><td></td><td class="text-right do-sum" id="do-total">0.00</td></tr></tfoot>
                        </table>
                    </div>
                    <div class="row">
                        <div class="col-md-4 form-group"><label>Receive Amount</label><input type="number" step="0.01" min="0" name="paid_amount" id="do-paid" class="form-control" value="0"></div>
                        <div class="col-md-4 form-group"><label>Receive To Wallet</label>
                            <select name="receive_wallet_id" class="form-control"><?php foreach ($sale_wallets as $w) { ?><option value="<?= (int)$w['id']; ?>"><?= $h($w['wallet_name'] . ' (' . number_format((float)$w['balance'], 2) . ')'); ?></option><?php } ?></select></div>
                        <div class="col-md-4 form-group"><label>Due</label><input type="text" class="form-control" id="do-due-show" value="0.00" readonly></div>
                        <?php // Cheque Payment chosen: cheque no., date and bank (required, as on Create Invoice). ?>
                        <div class="col-12"><?= cheque_fields_html($conn, $user_id, 'receive_wallet_id'); ?></div>
                        <div class="col-md-8 form-group mb-md-0"><label>Notes</label><input type="text" name="notes" class="form-control" maxlength="500" placeholder="Optional"></div>
                        <div class="col-md-4 form-group mb-0 d-flex align-items-end"><button type="submit" class="btn btn-danger btn-block" id="do-sale-btn"><i class="fas fa-print mr-1"></i>Save &amp; Print</button></div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php // Right: DO purchase. ?>
    <div class="col-xl-6 d-flex">
        <div class="card do-card do-buy flex-fill">
            <div class="card-header"><h3 class="card-title"><i class="fas fa-truck text-success mr-2"></i>DO Purchase <small class="text-muted">(from a <?= $h(strtolower($vendor_word)); ?>)</small></h3></div>
            <div class="card-body do-form">
                <form method="post" action="../purchases/save_purchase.php" id="do-buy-form" autocomplete="off">
                    <input type="hidden" name="stock_csrf" value="<?= $h(stock_csrf_token()); ?>">
                    <div class="row">
                        <div class="col-md-8 form-group">
                            <label><?= $h($vendor_word); ?> <span class="text-danger">*</span></label>
                            <select name="supplier_id" id="do-supplier" class="form-control" required>
                                <option value=""></option>
                                <option value="__new__">+ New <?= $h(strtolower($vendor_word)); ?></option>
                                <?php foreach ($suppliers as $s) { ?><option value="<?= (int)$s['id']; ?>"><?= $h($s['supplier_name'] . (trim((string)$s['supplier_code']) !== '' ? ' [' . $s['supplier_code'] . ']' : '') . (trim((string)$s['phone']) !== '' ? ' (Ph. ' . $s['phone'] . ')' : '')); ?></option><?php } ?>
                            </select>
                        </div>
                        <div class="col-md-4 form-group"><label>DO No. <span class="text-danger">*</span></label><input type="text" name="do_no" class="form-control font-weight-bold" maxlength="60" required placeholder="e.g. 4521"></div>
                        <div class="col-12" id="do-new-supplier" style="display:none"><div class="row">
                            <div class="col-md-4 form-group"><label>Name <span class="text-danger">*</span></label><input type="text" name="new_supplier_name" class="form-control" maxlength="150"></div>
                            <div class="col-md-4 form-group"><label>Phone</label><input type="text" name="new_supplier_phone" class="form-control" maxlength="40"></div>
                            <div class="col-md-4 form-group"><label>Address</label><input type="text" name="new_supplier_address" class="form-control" maxlength="255"></div>
                        </div></div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-bordered table-sm mb-2" id="do-buy-lines">
                            <thead class="thead-light"><tr><th style="width:50%">Product</th><th style="width:20%">Qty</th><th style="width:26%">Purchase Price</th><th style="width:40px"></th></tr></thead>
                            <tbody></tbody>
                        </table>
                    </div>
                    <div class="row">
                        <div class="col-md-4 form-group"><label>Paid Amount</label><input type="number" step="0.01" min="0" name="paid_amount" id="do-buy-paid" class="form-control" value="0"></div>
                        <div class="col-md-4 form-group"><label>Pay From Wallet</label>
                            <select name="payment_wallet_id" class="form-control"><?php foreach ($purchase_wallets as $w) { ?><option value="<?= (int)$w['id']; ?>"><?= $h($w['wallet_name'] . ' (' . number_format((float)$w['balance'], 2) . ')'); ?></option><?php } ?></select></div>
                        <div class="col-md-4 form-group"><label>Notes</label><input type="text" name="notes" class="form-control" maxlength="500" placeholder="Optional"></div>
                        <div class="col-md-4 offset-md-8 form-group mb-0"><button type="submit" class="btn btn-success btn-block"><i class="fas fa-save mr-1"></i>Save DO Purchase</button></div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-history mr-2"></i>Last 10 DOs</h3>
        <div class="card-tools"><a href="list.php" class="btn btn-primary btn-sm"><i class="fas fa-list mr-1"></i>More</a></div></div>
    <div class="card-body">
        <?php require __DIR__ . '/do_table.php'; do_sales_table($recent, $h, $vendor_word, 'do-recent'); ?>
    </div>
</div>

</div></section>
<?php
$page_script = ($page_script ?? '') . '<script>
(function ($) {
    var dos = ' . json_encode((object)$do_js, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';
    var products = ' . json_encode((object)$product_js, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';
    var money = function (v) { return (Math.round(v * 100) / 100).toLocaleString("en-US", {minimumFractionDigits: 2, maximumFractionDigits: 2}); };
    var esc = function (v) { return $("<div>").text(v).html(); };
    // Purchase Price: shown; the eye hides it (••••).
    var costHtml = function (v) { return "<span class=\"do-cv\">" + money(v) + "</span><span class=\"do-mask\">••••</span>"; };
    if (/[?&](purchased|sold|sell)=/.test(location.search) && history.replaceState) history.replaceState(null, "", location.pathname);
    if ($.fn.select2) {
        $("#do-customer").select2({theme: "bootstrap4", width: "100%", placeholder: "Select customer"});
        $("#do-supplier").select2({theme: "bootstrap4", width: "100%", placeholder: "Select ' . $h(strtolower($vendor_word)) . '"});
        $("#do-pick").select2({theme: "bootstrap4", width: "100%", placeholder: "Select DO No."});
    }
    $("#do-customer").on("change", function () { $("#do-new-customer").toggle(this.value === "__new__"); });
    $("#do-supplier").on("change", function () { $("#do-new-supplier").toggle(this.value === "__new__"); });

    /* ---- DO Sale ---- */
    var saleBody = $("#do-sale-lines tbody");
    function saleTotals() {
        var sum = 0, cost = 0;
        saleBody.find("tr.do-line").each(function () {
            var row = $(this), qty = parseFloat(row.data("qty")) || 0, price = parseFloat(row.find(".do-price").val()) || 0;
            row.find(".do-line-total").text(money(qty * price));
            sum += qty * price; cost += qty * (parseFloat(row.data("cost")) || 0);
        });
        var paid = Math.min(parseFloat($("#do-paid").val()) || 0, sum), due = Math.max(sum - paid, 0);
        $("#do-total").text(money(sum)); $("#do-cost-total").html(costHtml(cost));
        $("#do-grand").val(sum.toFixed(2)); $("#do-due").val(due.toFixed(2)); $("#do-due-show").val(money(due));
        $("#do-status").val(paid <= 0 ? "due" : (due > 0.004 ? "partial" : "paid"));
        saleBody.find(".do-empty").toggle(!saleBody.find("tr.do-line").length);
    }
    // DOs picked: their products and quantities come in fixed; the sale price can be changed.
    $("#do-pick").on("change", function () {
        var ids = $(this).val() || [], keep = {};
        saleBody.find("tr.do-line").each(function () { keep[this.dataset.key] = $(this).find(".do-price").val(); this.remove(); });
        ids.forEach(function (id) {
            var d = dos[id];
            if (!d) return;
            d.lines.forEach(function (l, i) {
                var key = id + "-" + i, price = keep[key] !== undefined ? keep[key] : "0";
                var row = $("<tr class=\"do-line\">").attr({"data-key": key, "data-qty": l.qty, "data-cost": l.cost});
                row.append($("<td>").html("<span class=\"do-no\">" + esc(d.no) + "</span>"));
                row.append($("<td>").html(esc(l.name) + (l.sku ? " <small class=\"text-muted\">[" + esc(l.sku) + "]</small>" : ""))
                    .append($("<input type=\"hidden\" name=\"product_id[]\">").val(l.product_id))
                    .append($("<input type=\"hidden\" name=\"variant_name[]\">").val(l.variant_name))
                    .append($("<input type=\"hidden\" name=\"qty[]\">").val(l.qty)));
                row.append($("<td class=\"text-right\">").text(l.qty));
                row.append($("<td class=\"text-right do-cost text-muted\">").html(costHtml(l.cost)));
                // Sale Price: typed here (0 to start; a DO picked again keeps what was typed).
                row.append($("<td>").append($("<input type=\"number\" step=\"0.01\" min=\"0\" name=\"price[]\" class=\"form-control form-control-sm do-price\" required>").val(price)));
                row.append($("<td class=\"text-right do-line-total\">"));
                saleBody.append(row);
            });
        });
        $("#do-ids").val(ids.join(","));
        saleTotals();
    });
    saleBody.on("input", ".do-price", saleTotals);
    $("#do-paid").on("input", saleTotals);
    // The purchase price stays hidden; the eye shows it.
    $("#do-eye").on("click", function () { $("#do-sale-lines").toggleClass("do-show-cost"); $(this).toggleClass("fa-eye fa-eye-slash"); });
    $("#do-sale-form").on("submit", function (e) {
        e.preventDefault();
        var err = $("#do-sale-error").hide(), cust = $("#do-customer").val();
        if (!cust) { err.text("Select the customer (or + New customer).").show(); return; }
        if (!saleBody.find("tr.do-line").length) { err.text("Pick at least one DO No.").show(); return; }
        var noPrice = saleBody.find(".do-price").filter(function () { return !(parseFloat(this.value) > 0); });
        if (noPrice.length) { err.text("Enter the Sale Price of every product.").show(); noPrice.first().focus(); return; }
        var data = new FormData(this);
        if (cust === "__new__") data.set("customer_id", "");
        var btn = $("#do-sale-btn").prop("disabled", true);
        $.ajax({url: "../sales/save_invoice.php", method: "POST", data: data, processData: false, contentType: false, dataType: "json"})
            .done(function (res) {
                if (!res || !res.ok) { err.text((res && res.message) || "Could not save.").show(); return; }
                if (res.print_url) window.open("../sales/" + res.print_url, "_blank");
                location.href = "index.php?sold=" + encodeURIComponent(res.invoice_id);
            })
            .fail(function (x) { var m = x.responseJSON && x.responseJSON.message; err.text(m || "Could not save. Try again.").show(); $("html,body").animate({scrollTop: 0}, 150); })
            .always(function () { btn.prop("disabled", false); });
    });

    /* ---- DO Purchase ---- */
    var buyBody = $("#do-buy-lines tbody"), rowSeq = 0;
    var productOptions = "<option value=\"\"></option>" + Object.keys(products).map(function (id) {
        var p = products[id];
        return "<option value=\"" + id + "\">" + esc(p.name + (p.sku ? " [" + p.sku + "]" : "")) + "</option>";
    }).join("");
    function buyTotals() {
        var sum = 0;
        buyBody.find("tr").each(function () {
            var row = $(this), qty = parseFloat(row.find(".do-bqty").val()) || 0, cost = parseFloat(row.find(".do-bcost").val()) || 0;
            row.find(".do-btotal").text(money(qty * cost)).end().find(".do-bline").val((qty * cost).toFixed(2));
            sum += qty * cost;
        });
        $("#do-buy-total").text(money(sum));
    }
    function addBuyRow() {
        var k = rowSeq++;
        var row = $("<tr>").attr("data-k", k);
        var sel = $("<select class=\"form-control form-control-sm do-bproduct\" required>").attr("name", "product_id[" + k + "]").html(productOptions);
        row.append($("<td>").append(sel).append("<div class=\"do-vqty\"></div>"));
        row.append($("<td>").append($("<input type=\"number\" step=\"1\" min=\"1\" class=\"form-control form-control-sm do-bqty\" required>").attr("name", "qty[" + k + "]").val(1)));
        row.append($("<td>").append($("<input type=\"number\" step=\"0.01\" min=\"0\" class=\"form-control form-control-sm do-bcost\" required>").attr("name", "cost_price[" + k + "]")));
        // No Sale Price / Total here (the price is set when the DO is sold): the product sale
        // price is sent unchanged, so saving the purchase keeps it.
        row.find("td:first").append($("<input type=\"hidden\" class=\"do-bsale\">").attr("name", "sale_price[" + k + "]"))
            .append($("<input type=\"hidden\" class=\"do-bline\">").attr("name", "line_total[" + k + "]"));
        row.append($("<td class=\"text-center\"><button type=\"button\" class=\"btn btn-sm btn-outline-danger do-bremove\">&times;</button></td>"));
        buyBody.append(row);
        if ($.fn.select2) sel.select2({theme: "bootstrap4", width: "100%", placeholder: "Select product"});
    }
    // A product picked: its purchase and sale price fill in; a product with variants gets a box for each.
    buyBody.on("change", ".do-bproduct", function () {
        var row = $(this).closest("tr"), k = row.data("k"), p = products[this.value], box = row.find(".do-vqty").empty();
        if (!p) return;
        row.find(".do-bcost").val(p.cost > 0 ? p.cost.toFixed(2) : "");
        row.find(".do-bsale").val(p.price > 0 ? p.price.toFixed(2) : "");
        (p.variants || []).forEach(function (v) {
            box.append($("<label>").text(v).append($("<input type=\"number\" min=\"0\" step=\"1\" class=\"form-control form-control-sm do-bvar\" value=\"0\">").attr("name", "variant_quantity[" + k + "][" + v + "]")));
        });
        row.find(".do-bqty").prop("readonly", (p.variants || []).length > 0);
        buyTotals();
    });
    // Variant quantities add up to the line quantity.
    buyBody.on("input", ".do-bvar", function () {
        var row = $(this).closest("tr"), sum = 0;
        row.find(".do-bvar").each(function () { sum += parseInt(this.value, 10) || 0; });
        row.find(".do-bqty").val(sum);
        buyTotals();
    });
    buyBody.on("input", ".do-bqty, .do-bcost", buyTotals);
    buyBody.on("click", ".do-bremove", function () { if (buyBody.find("tr").length > 1) { $(this).closest("tr").remove(); buyTotals(); } });
    addBuyRow();
    // Sell (from the DO table): that DO comes picked.
    var sellId = ' . (int)($_GET['sell'] ?? 0) . ';
    if (sellId && dos[sellId]) { $("#do-pick").val([String(sellId)]).trigger("change"); $("#do-customer").select2 ? $("#do-customer").select2("open") : null; }
})(jQuery);
</script>';
require_once '../includes/footer.php';
