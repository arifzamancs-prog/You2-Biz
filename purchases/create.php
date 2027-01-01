<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/wallet_helper.php';
require_once '../includes/wallet_split_helper.php';
require_once '../includes/product_category_helper.php';
require_once '../includes/supplier_helper.php';

$user_id = $_SESSION['user_id'];
// Each supplier is listed with its Vendor/Supplier ID.
$purchase_vendor_codes = supplier_uses_auto_code($conn, $user_id);
if($purchase_vendor_codes){
    ensure_supplier_code_column($conn);
    supplier_code_fill_missing($conn, (int)$user_id);
}
$housing_purchase = ($_SESSION['company_type'] ?? '') === 'Housing';
// Inventory & Sales: warranty and product serials can be given while receiving.
require_once '../includes/service_warranty_helper.php';
$purchase_serial_enabled = product_serial_schema($conn);
if($purchase_serial_enabled) product_warranty_schema($conn);
$hide_purchase_product_add = in_array(
    normalize_company_type($_SESSION['company_type'] ?? ''),
    ['Stock Product', 'Fashion house'],
    true
);
$hide_new_product_option = in_array(
    normalize_company_type($_SESSION['company_type'] ?? ''),
    ['Stock Product', 'Fashion house', 'Restaurant & Cafe'],
    true
);
$cafe_product_filter = ($_SESSION['company_type'] ?? '') === 'Restaurant & Cafe' ? " AND c.category_type='stock_product'" : '';
if(!$housing_purchase) ensure_fifo_only_product_categories($conn, $user_id);

$suppliers = mysqli_query(
    $conn,
    "SELECT id, supplier_name, phone" . ($purchase_vendor_codes ? ', supplier_code' : '') . "
     FROM suppliers
     WHERE user_id='$user_id'" . restaurant_catalog_scope_sql($conn, '', true) . "
     AND status='active'
     ORDER BY supplier_name"
);

// Route Sales: products carry a package size (pieces per carton); a purchase can be given in Ctn + Pcs.
require_once '../includes/route_sales_helper.php';
$purchase_ctn_pcs = route_sales_enabled($conn, (int)$user_id);
$products = mysqli_query(
    $conn,
    "SELECT p.id, p.product_name, p.sku, p.sub_category, c.category_name" . ($purchase_ctn_pcs ? ", COALESCE(p.package_size,0) AS package_size" : "") . "
     FROM products p
     INNER JOIN product_categories c ON c.id=p.category_id
     WHERE p.user_id='$user_id'" . restaurant_catalog_scope_sql($conn, 'p', true) . "
     AND p.status='active'
     {$cafe_product_filter}
     ORDER BY product_name"
);

// Purchase History leaves out Partner Shop purchases (they are on the Partner Ledger).
require_once __DIR__ . '/../includes/partner_shop_flag_helper.php';
$purchase_history = mysqli_query(
    $conn,
    "SELECT
        pu.id,
        pu.purchase_no,
        pu.purchase_date,
        pu.total_amount,
        pu.paid_amount,
        pu.due_amount,
        pu.payment_status,
        s.supplier_name,
        GROUP_CONCAT(
            CONCAT(
                p.product_name,
                CASE
                    WHEN COALESCE(pi.variant_name, '') <> '' THEN CONCAT(' (', pi.variant_name, ')')
                    ELSE ''
                END,
                ' x ', pi.quantity
            )
            ORDER BY p.product_name, pi.variant_name
            SEPARATOR ' || '
        ) AS products
     FROM purchases pu
     LEFT JOIN suppliers s ON s.id=pu.supplier_id
     LEFT JOIN purchase_items pi ON pi.purchase_id=pu.id
     LEFT JOIN products p ON p.id=pi.product_id
     WHERE pu.user_id='$user_id'" . restaurant_catalog_scope_sql($conn, 'pu') . partner_shop_exclude_sql($conn, (int)$user_id, 'pu.supplier_id', 'supplier') . "
     GROUP BY pu.id, pu.purchase_no, pu.purchase_date, pu.total_amount, pu.paid_amount, pu.due_amount, pu.payment_status, s.supplier_name
     ORDER BY pu.purchase_date DESC, pu.id DESC
     LIMIT 100"
);

$wallets = active_wallets_result($conn, $user_id);

$history_items_stmt = mysqli_prepare($conn, "SELECT pi.product_id, p.product_name, pi.variant_name, SUM(pi.quantity) AS quantity
    FROM purchase_items pi
    INNER JOIN purchases pu ON pu.id=pi.purchase_id AND pu.user_id=?
    LEFT JOIN products p ON p.id=pi.product_id AND p.user_id=pu.user_id
    WHERE pi.purchase_id=?
    GROUP BY pi.product_id,p.product_name,pi.variant_name ORDER BY pi.product_id");

$supplier_options_html = '';
// A Partner Shop's vendor record: marked, and its purchases go to the Partner Ledger.
require_once __DIR__ . '/../includes/partner_shop_flag_helper.php';
$purchase_partner_map = partner_shop_contact_map($conn, (int)$user_id, 'supplier');
while($supplier = mysqli_fetch_assoc($suppliers)){
    $label = supplier_name_with_code($supplier['supplier_name'], $supplier['supplier_code'] ?? '');
    if(!empty($supplier['phone'])){
        $label .= ' (Ph. ' . $supplier['phone'] . ')';
    }

    $option_partner = $purchase_partner_map[(int)$supplier['id']] ?? null;
    if($option_partner){
        $label .= ' (Partner)';
    }
    $supplier_options_html .= '<option value="' . (int)$supplier['id'] . '"'
        . ($option_partner ? ' data-partner-name="' . htmlspecialchars($option_partner['name']) . '" data-partner-url="' . htmlspecialchars($option_partner['url']) . '"' : '')
        . '>' . htmlspecialchars($label) . '</option>';
}

$product_options_html = '';
while($product = mysqli_fetch_assoc($products)){
    $label = product_option_label($product['product_name'], $product['sku'] ?? '', !$housing_purchase);
    if(!$hide_purchase_product_add && !empty($product['category_name'])){
        $label .= ' — ' . $product['category_name'];
        if(!empty($product['sub_category'])){ $label .= ' / ' . $product['sub_category']; }
    }
    $product_options_html .= '<option value="' . (int)$product['id'] . '"' . (!empty($product['package_size']) ? ' data-pack="' . (int)$product['package_size'] . '"' : '') . '>' . htmlspecialchars($label) . '</option>';
}

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

?>

<section class="content">
<div class="container-fluid">
<style>
    /* Compact page (as Create Invoice), so a whole purchase fits on the screen. */
    .purchase-compact > .card-header{padding:.45rem 1rem}
    .purchase-compact > .card-body{padding:.6rem 1rem}
    .purchase-compact label{margin-bottom:.15rem;font-size:.92rem}
    .purchase-compact hr{margin:.55rem 0}
    .purchase-compact .alert{padding:.4rem .75rem;margin-bottom:.5rem}
    .purchase-compact #purchaseTable{margin-bottom:.4rem}
    .purchase-compact #purchaseTable th,.purchase-compact #purchaseTable td{padding:.35rem .5rem;vertical-align:middle}
    /* Vendor / new vendor: no labels, the boxes say what goes in them. */
    .purchase-compact .pc-vendor-row label,.purchase-compact #new_supplier_box label{display:none}
    .purchase-compact #new_supplier_box{padding:.5rem !important;margin-top:.5rem !important}
    /* Summary: labels on the left, boxes on the right; the Multi-wallet panel uses the full width. */
    .pc-summary{display:grid;grid-template-columns:160px minmax(0,1fr);column-gap:12px;row-gap:6px;align-items:center}
    .pc-summary label{margin:0 !important}
    .pc-summary > div{grid-column:1 / -1}
    .pc-summary > #payment_wallet_balance_group{grid-column:2}
    .pc-summary .form-control{height:calc(1.95rem + 2px);padding:.25rem .65rem}
    .pc-due-hidden{display:none !important}
    .purchase-compact textarea[name="notes"]{height:calc(2.25rem + 2px);min-height:calc(2.25rem + 2px);resize:vertical}
    .purchase-compact .form-group{margin-bottom:.5rem}
    @media (max-width:575.98px){.pc-summary{grid-template-columns:120px minmax(0,1fr)}}
    /* Summary in the middle; Notes and the save button to its right. */
    @media (min-width:992px){
        .purchase-compact .pc-bottom{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,2fr) minmax(0,1fr);column-gap:24px;align-items:start}
        .purchase-compact .pc-bottom > .row{grid-column:2;grid-row:1 / span 2;margin:0}
        .purchase-compact .pc-bottom > .row > .pc-summary{flex:0 0 100%;max-width:100%;padding:0}
        .purchase-compact .pc-bottom > .form-group{grid-column:3;grid-row:1}
        .purchase-compact .pc-bottom > .pc-actions{grid-column:3;grid-row:2}
        .purchase-compact .pc-bottom > .pc-actions .btn{flex:1 1 auto;padding:.45rem .5rem;font-size:1.05rem;white-space:nowrap}
        .purchase-compact .pc-bottom textarea[name="notes"]{height:calc(3.4rem + 2px)}
    }
</style>
<div class="card purchase-compact">
<div class="card-header">
<h3 class="card-title">Create Purchase</h3>
</div>
<div class="card-body">

<?php if(isset($_SESSION['error'])){ ?>
    <div class="alert alert-danger">
        <?= htmlspecialchars($_SESSION['error']); ?>
    </div>
    <?php unset($_SESSION['error']); ?>
<?php } ?>

<?php if(isset($_SESSION['success'])){ ?>
    <div class="alert alert-success">
        <?= htmlspecialchars($_SESSION['success']); ?>
        <?php if(!empty($_SESSION['purchase_print_id'])){ $purchase_print_id = (int)$_SESSION['purchase_print_id']; unset($_SESSION['purchase_print_id']); ?>
            <a href="print_purchase.php?id=<?= $purchase_print_id; ?>" target="_blank" class="btn btn-sm btn-light text-success font-weight-bold ml-2" style="color:#28a745 !important"><i class="fas fa-print mr-1"></i>Print</a>
            <script>window.open('print_purchase.php?id=<?= $purchase_print_id; ?>', '_blank');</script>
        <?php } ?>
        <?php // Bought from a Partner Shop: the purchase is on its Partner Ledger (not in the Purchase List). ?>
        <?php if(!empty($_SESSION['purchase_partner'])){ $purchase_partner = $_SESSION['purchase_partner']; unset($_SESSION['purchase_partner']); ?>
            <span class="ml-2">Added to the Partner Ledger of <?= htmlspecialchars($purchase_partner['name']); ?>.</span>
            <a href="<?= htmlspecialchars($purchase_partner['url']); ?>" class="btn btn-sm btn-light text-success font-weight-bold ml-1" style="color:#28a745 !important"><i class="fas fa-book mr-1"></i>Open Ledger</a>
        <?php } ?>
    </div>
    <?php unset($_SESSION['success']); ?>
<?php } ?>

<form method="post" action="save_purchase.php" enctype="multipart/form-data">

<?php require_once __DIR__ . '/../includes/quick_add_helper.php'; $purchase_quick_vendor = quick_add_contact_button_html('vendor'); ?>
<div class="row pc-vendor-row">
    <div class="col-md-7 col-lg-6">
        <label><?= supplier_display_text('Supplier'); ?></label>
        <?php // "+ Add New Vendor" right of the list (a popup); the list itself has no Add New entry. ?>
        <div class="d-flex align-items-start"><div style="flex:1 1 0;min-width:0">
        <select name="supplier_id" class="form-control supplier-select" required>
            <option value="">Select <?= supplier_display_text('Supplier'); ?></option>
            <?= $supplier_options_html; ?>
        </select>
        </div><?= $purchase_quick_vendor; ?></div>
        <?= partner_shop_choice_note_html('partner_vendor_note'); ?>
        <?= partner_shop_choice_note_script('select.supplier-select', 'partner_vendor_note', 'purchase'); ?>
    </div>
</div>

<div id="new_supplier_box" class="border rounded p-3 mt-3" style="display:none; background:#f8fbff;">
    <div class="row">
        <div class="col-md-4">
            <label><?= supplier_display_text('Supplier'); ?> Name</label>
            <input type="text" name="new_supplier_name" class="form-control" placeholder="Enter supplier name">
        </div>
        <div class="col-md-4">
            <label>Mobile</label>
            <input type="text" name="new_supplier_phone" class="form-control" placeholder="Enter mobile number">
        </div>
        <div class="col-md-4">
            <label>Address</label>
            <input type="text" name="new_supplier_address" class="form-control" placeholder="Enter address">
        </div>
    </div>
</div>

<hr>

<?php // Inventory & Sales / Fashion Retail: "+ Add New" beside Product adds a product in a popup, without leaving the purchase. ?>
<?php if($hide_new_product_option) require_once __DIR__ . '/../includes/barcode_helper.php'; ?>

<table class="table table-bordered" id="purchaseTable">
<style>
    #purchaseTable .purchase-product-column{width:18%}
    #purchaseTable .purchase-total-column{width:19%;min-width:150px}
</style>
<thead>
<tr>
<?php // Sale by Model (Invoice Settings): a Model box left of Product narrows the Product list. ?>
<?php require_once __DIR__ . '/../includes/sale_by_model_helper.php'; $sale_by_model_on = sale_by_model_enabled($conn, (int)$user_id); $sale_by_model_map = $sale_by_model_on ? sale_by_model_map($conn, (int)$user_id) : []; ?>
<?= $sale_by_model_on ? sale_by_model_th() : ''; ?>
<th class="purchase-product-column text-nowrap">Product<?= $hide_new_product_option ? quick_add_product_button_html() : ''; ?></th>
<th width="13%" class="variant-column">Variant</th>
<?php if(!$housing_purchase){ ?><th width="12%">Stock</th><?php } ?>
<th width="17%"><?= $housing_purchase ? 'Price' : 'Purchase Price'; ?></th>
<?php if(!$housing_purchase){ ?><th width="17%">Sale Price</th><?php } ?>
<th width="11%">Qty</th>
<th class="purchase-total-column">Total</th>
<th width="6%">Action</th>
</tr>
</thead>
<tbody>
<tr data-line-index="0">
<?= $sale_by_model_on ? sale_by_model_td($sale_by_model_map) : ''; ?>
<td>
    <select name="product_id[]" class="form-control product">
        <option value="">Select Product</option>
        <?= $product_options_html; ?>
        <?php if(!$hide_new_product_option){ ?><option value="__new__">+ Add New Product</option><?php } ?>
    </select>

    <?php if(!$hide_new_product_option){ ?><div class="new-product-box mt-2" style="display:none;">
        <input type="text" name="new_product_name[]" class="form-control new-product-name" placeholder="Enter product name">
    </div><?php } ?>
    <?php if($purchase_serial_enabled){ ?><div class="pw-box mt-1" style="display:none">
        <div>
        <div class="input-group input-group-sm" style="max-width:230px">
            <div class="input-group-prepend"><span class="input-group-text" title="Warranty"><i class="fas fa-shield-alt text-success mr-1"></i>Warranty</span></div>
            <input type="number" min="0" max="600" step="1" name="line_warranty[]" class="form-control pw-months" title="Warranty (months)">
            <div class="input-group-append"><span class="input-group-text">mo</span></div>
        </div>
        <input type="hidden" name="line_serials[]" class="pw-serial-json">
        <div class="pw-serials mt-1"></div>
        </div>
    </div><?php } ?>
</td>
<td class="variant-column"><div class="product-variant-quantities text-muted small">No variant</div></td>
<?php if(!$housing_purchase){ ?><td>
    <input type="text" class="form-control product_stock" readonly>
</td><?php } ?>
<td>
    <input type="number" step="0.01" min="0.01" name="cost_price[]" class="form-control cost_price" required title="Purchase price is required">
</td>
<?php if(!$housing_purchase){ ?><td>
    <input type="number" step="0.01" min="0" name="sale_price[]" class="form-control sale_price" value="0" required>
</td><?php } ?>
<td>
    <input type="number" step="1" min="1" name="qty[]" class="form-control qty" value="1" required>
    <?php if($purchase_ctn_pcs){ // Ctn + Pcs (shown for a product with a package size); they fill Qty in pieces. ?>
    <div class="input-group input-group-sm mt-1 ctn-pcs-box" style="display:none"><input type="number" min="0" step="1" class="form-control ctn-in" placeholder="Ctn" title="Cartons"><input type="number" min="0" step="1" class="form-control pcs-in" placeholder="Pcs" title="Loose pieces"></div>
    <small class="text-muted ctn-pcs-hint"></small>
    <?php } ?>
</td>
<td>
    <input type="text" name="line_total[]" class="form-control line_total" readonly>
</td>
<td>
    <button type="button" class="btn btn-danger removeRow">
        <i class="fas fa-times"></i>
    </button>
</td>
</tr>
</tbody>
</table>

<?php // Every company can buy several products in one purchase (like Create Invoice). ?>
<button type="button" id="addRow" class="btn btn-success">
    <i class="fas fa-plus"></i>
    Add Product
</button>

<hr>

<?php // Summary in a centred column (each label left of its box); Notes and the save button to its right. ?>
<div class="pc-bottom">
<div class="row justify-content-center">
    <div class="col-md-8 col-lg-6 pc-summary">
        <label for="grand_total">Grand Total</label>
        <input type="text" id="grand_total" name="grand_total" class="form-control" readonly>

        <label for="paid_amount">Paid Amount</label>
        <input type="number" step="0.01" id="paid_amount" name="paid_amount" class="form-control" value="0">
        <input type="hidden" id="payment_status" name="payment_status">

        <label for="due_amount">Due Amount</label>
        <input type="text" id="due_amount" name="due_amount" class="form-control" readonly>

        <label for="payment_wallet_id">Pay From Wallet</label>
        <select name="payment_wallet_id" id="payment_wallet_id" class="form-control">
                <?php
                mysqli_data_seek($wallets, 0);
                while($wallet = mysqli_fetch_assoc($wallets)){
                ?>
                <option
                    value="<?= $wallet['id']; ?>"
                    data-balance="<?= number_format((float)$wallet['balance'], 2, '.', ''); ?>"
                    <?= $wallet['is_system'] == 1 ? 'selected' : ''; ?>>
                    <?= htmlspecialchars($wallet['wallet_name']); ?>
                </option>
                <?php } ?>
                <?= multi_wallet_option_html($conn, $user_id); ?>
            </select>
            <?= multi_wallet_panel_html($conn, $user_id, 'payment_wallet_id', '#paid_amount', true); ?>

        <div id="payment_wallet_balance_group" style="display:none;">
            <div id="payment_wallet_balance" class="small font-weight-bold text-muted">
                BDT 0.00
            </div>
        </div>
    </div>
</div>

<div class="form-group">
    <label>Notes</label>
    <textarea name="notes" class="form-control" rows="3"></textarea>
</div>

<div class="d-flex pc-actions">
<button type="submit" class="btn btn-primary"><i class="fas fa-print mr-1"></i>Purchase &amp; Print</button>
</div>
</div>

<script>
// Due Amount shows only when there is a due. The page fills it without events, so its value is
// checked a few times a second.
(function () {
    var box = document.querySelector('.pc-summary #due_amount');
    if (!box) return;
    var label = document.querySelector('.pc-summary label[for="due_amount"]');
    var shown = null;
    function sync() {
        var show = Math.abs(parseFloat(box.value) || 0) > 0.004;
        if (show === shown) return;
        shown = show;
        box.classList.toggle('pc-due-hidden', !show);
        if (label) label.classList.toggle('pc-due-hidden', !show);
    }
    sync();
    window.setInterval(sync, 250);
})();
</script>

</form>

</div>
</div>
</div>
</section>

<section class="content">
<div class="container-fluid">
<div class="card">
    <div class="card-header">
        <h3 class="card-title">Purchase History</h3>
    </div>
    <div class="card-body">
        <div class="table-responsive">
        <table data-datatable class="table table-bordered table-striped mb-0">
            <thead>
                <tr>
                    <th>Purchase No.</th>
                    <th>Date</th>
                    <th>Supplier</th>
                    <th>Products</th>
                    <th>Total</th>
                    <th>Paid</th>
                    <th>Due</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
            <?php if($purchase_history && mysqli_num_rows($purchase_history) > 0){ ?>
                <?php while($purchase = mysqli_fetch_assoc($purchase_history)){ ?>
                    <tr>
                        <td><?= htmlspecialchars($purchase['purchase_no']); ?></td>
                        <td><?= htmlspecialchars(date('d-m-Y', strtotime($purchase['purchase_date']))); ?></td>
                        <td><?= htmlspecialchars($purchase['supplier_name'] ?: '-'); ?></td>
                        <td>
                        <?php
                        mysqli_stmt_bind_param($history_items_stmt, 'ii', $user_id, $purchase['id']);
                        mysqli_stmt_execute($history_items_stmt);
                        $history_items = mysqli_stmt_get_result($history_items_stmt);
                        $history_products = [];
                        while($item = mysqli_fetch_assoc($history_items)){
                            $history_products[$item['product_id']]['name'] = $item['product_name'] ?? 'Missing Product';
                            $history_products[$item['product_id']]['quantities'][$item['variant_name']] = $item['quantity'];
                        }
                        foreach($history_products as $product_id => $history_product){
                            $quantities = $history_product['quantities'];
                            $order = array_unique(array_merge(product_variant_names($conn, (int)$product_id, $user_id), array_keys($quantities)));
                            $parts = [];
                            foreach($order as $variant_name){
                                if($variant_name !== '' && array_key_exists($variant_name, $quantities)){
                                    $parts[] = $variant_name . ': ' . number_format($quantities[$variant_name], 0);
                                }
                            }
                            ?>
                            <div><?= htmlspecialchars($history_product['name']); ?><?= isset($quantities['']) ? ' x ' . number_format($quantities[''], 0) : ''; ?>
                                <?php if($parts){ ?><small class="d-block text-muted"><?= htmlspecialchars(implode(' || ', $parts)); ?></small><?php } ?>
                            </div>
                        <?php } ?>
                        </td>
                        <td>BDT <?= number_format((float)$purchase['total_amount'], 2); ?></td>
                        <td>BDT <?= number_format((float)$purchase['paid_amount'], 2); ?></td>
                        <td>BDT <?= number_format((float)$purchase['due_amount'], 2); ?></td>
                        <td><span class="badge badge-<?= $purchase['payment_status'] === 'paid' ? 'success' : ($purchase['payment_status'] === 'partial' ? 'warning' : 'danger'); ?>"><?= htmlspecialchars(ucfirst($purchase['payment_status'])); ?></span></td>
                    </tr>
                <?php } ?>
            <?php }else{ ?>
                <tr><td colspan="8" class="text-center text-muted">No purchase history found.</td></tr>
            <?php } ?>
            </tbody>
        </table>
        </div>
        <small class="text-muted d-block mt-2">Latest 100 purchase records.</small>
    </div>
</div>
</div>
</section>

<?php

$supplier_display_label = supplier_display_text('Supplier'); $page_script = <<<SCRIPT
<script>
let paidAmountManuallyChanged = false;

$(function(){
    initProductSelect($("#purchaseTable"));
    initCustomerSupplierSelect($(document));
    bindSupplierMode();
    calculateGrandTotal();
    updateVariantColumnVisibility();

    function updatePaymentWalletBalance(){
        let selected = $("#payment_wallet_id option:selected");
        let walletId = selected.val();
        let balance = parseFloat(selected.data("balance")) || 0;

        // Multi-wallet shows the balance of each wallet in its own panel.
        if(walletId && walletId !== "multi"){
            $("#payment_wallet_balance").text("Present Balance: BDT " + balance.toFixed(2));
            $("#payment_wallet_balance_group").show();
        }else{
            $("#payment_wallet_balance").text("BDT 0.00");
            $("#payment_wallet_balance_group").hide();
        }
    }

    $("#payment_wallet_id").on("change", updatePaymentWalletBalance);
    updatePaymentWalletBalance();

    $('form[action="save_purchase.php"]').on("submit", function(e){
        let paidAmount = parseFloat($("#paid_amount").val()) || 0;
        let walletBalance = parseFloat($("#payment_wallet_id option:selected").data("balance")) || 0;

        if($("#payment_wallet_id").val() !== "multi" && paidAmount > walletBalance){
            alert("Paid amount exceeds wallet balance.");
            e.preventDefault();
            return false;
        }

        return true;
    });

    $(document).on("change", ".supplier-select", function(){
        bindSupplierMode();
    });

    $(document).on("change", ".product", function(){
        let row = $(this).closest("tr");
        let id = $(this).val();
        let newBox = row.find(".new-product-box");
        let nameInput = row.find(".new-product-name");

        if(id === "__new__"){
            newBox.show();
            nameInput.prop("required", true);
            row.find(".cost_price").val("");
            row.find(".sale_price").val("0");
            row.find(".product_stock").val(0);
            row.find(".product-variant-quantities").text("No variant");
            row.find(".qty").prop("readonly", false).val(1);
            row.data("has-variants", false); updateVariantColumnVisibility();
            calculateRow(row);
            return;
        }

        newBox.hide();
        nameInput.prop("required", false).val("");

        if(id === ""){
            row.find(".cost_price").val("");
            row.find(".sale_price").val("");
            row.find(".product_stock").val("");
            row.find(".product-variant-quantities").text("No variant");
            row.find(".qty").prop("readonly", false).val(1);
            row.data("has-variants", false); updateVariantColumnVisibility();
            row.find(".line_total").val("");
            calculateGrandTotal();
            return;
        }

        $.ajax({
            url: "get_product.php",
            type: "POST",
            data: {product_id: id},
            dataType: "json",
            success: function(res){
                row.find(".cost_price").val(parseFloat(res.cost_price) > 0 ? res.cost_price : "");
                row.find(".sale_price").val(res.sale_price);
                row.find(".product_stock").val(res.stock);
                let variant = row.find(".product-variant-quantities");
                variant.empty();
                if((res.variants || []).length){
                    row.data("has-variants", true);
                    row.find(".qty").val(0).prop("readonly", true);
                    const lineIndex=row.data("line-index");
                    res.variants.forEach(function(name){
                        const group=$("<div>").addClass("input-group input-group-sm mb-1");
                        group.append($("<div>").addClass("input-group-prepend").append($("<span>").addClass("input-group-text").text(name)));
                        const input=$("<input>",{type:"number",min:0,step:1,value:0}).addClass("form-control variant-qty").attr("name","variant_quantity["+lineIndex+"]["+name+"]");
                        group.append(input); variant.append(group);
                    });
                }else{
                    variant.text("No variant"); row.find(".qty").val(1).prop("readonly", false); row.data("has-variants", false);
                }
                updateVariantColumnVisibility();
                calculateRow(row);
            },
            error: function(xhr){
                console.log(xhr.responseText);
            }
        });
    });

    $(document).on("keyup change", ".qty,.cost_price", function(){
        calculateRow($(this).closest("tr"));
    });

    $(document).on("input change", ".variant-qty", function(){
        let row=$(this).closest("tr"), total=0;
        row.find(".variant-qty").each(function(){ total+=Math.max(0,parseInt($(this).val(),10)||0); });
        row.find(".qty").val(total);
        calculateRow(row);
    });

    $("#paid_amount").on("keyup change", function(){
        paidAmountManuallyChanged = true;
        calculateDue();
    });

    $("#addRow").click(function(){
        let row = $("#purchaseTable tbody tr:first").clone();
        row.data("line-index", $("#purchaseTable tbody tr").length);

        row.find(".select2-container").remove();
        row.find("select").val("");
        row.find("select")
            .removeClass("select2-hidden-accessible")
            .removeAttr("data-select2-id tabindex aria-hidden");
        row.find("option").removeAttr("data-select2-id");

        row.find(".new-product-box").hide();
        row.find(".new-product-name").prop("required", false).val("");
        row.find(".cost_price").val("");
        row.find(".sale_price").val("");
        row.find(".product_stock").val("");
        row.find(".product-variant-quantities").text("No variant");
        row.data("has-variants", false);
        row.find(".qty").val(1).prop("readonly", false);
        row.find(".line_total").val("");

        $("#purchaseTable tbody").append(row);
        initProductSelect(row);
    });

    $(document).on("click", ".removeRow", function(){
        if($("#purchaseTable tbody tr").length > 1){
            $(this).closest("tr").remove();
            // Variant quantity names carry the row number; keep them in step with product_id[].
            $("#purchaseTable tbody tr").each(function(index){
                $(this).data("line-index", index).attr("data-line-index", index);
                $(this).find(".variant-qty").each(function(){
                    this.name = this.name.replace(/^variant_quantity\[\d+\]/, "variant_quantity[" + index + "]");
                });
            });
        }
        calculateGrandTotal();
        updateVariantColumnVisibility();
    });
});

function bindSupplierMode(){
    let isNewSupplier = $(".supplier-select").val() === "__new__";

    $("#new_supplier_box").toggle(isNewSupplier);
    $("input[name='new_supplier_name']").prop("required", isNewSupplier);
    $("input[name='new_supplier_phone']").prop("required", isNewSupplier);
}

function initProductSelect(context){
    context.find(".product").each(function(){
        if($(this).hasClass("select2-hidden-accessible")){
            return;
        }

        $(this).select2({
            theme: "bootstrap4",
            width: "100%",
            placeholder: "Select Product",
            allowClear: true
        });
    });
}

function updateVariantColumnVisibility(){
    let visible=false;
    $("#purchaseTable tbody tr").each(function(){ if($(this).data("has-variants")){ visible=true; } });
    $("#purchaseTable .variant-column").toggle(visible);
}

function initCustomerSupplierSelect(context){
    context.find(".supplier-select").each(function(){
        if($(this).hasClass("select2-hidden-accessible")){
            return;
        }

        $(this).select2({
            theme: "bootstrap4",
            width: "100%",
            placeholder: "Select {$supplier_display_label}",
            allowClear: true
        });
    });
}

function calculateRow(row){
    let price = parseFloat(row.find(".cost_price").val()) || 0;
    let qty = parseFloat(row.find(".qty").val()) || 0;
    let total = price * qty;

    row.find(".line_total").val(total.toFixed(2));
    calculateGrandTotal();
}

function calculateGrandTotal(){
    let grand = 0;

    $(".line_total").each(function(){
        grand += parseFloat($(this).val()) || 0;
    });

    $("#grand_total").val(grand.toFixed(2));

    // Paid Amount is not filled in from the total: it stays 0 (all due) until it is typed.

    calculateDue();
}

function calculateDue(){
    let grand = parseFloat($("#grand_total").val()) || 0;
    let paid = parseFloat($("#paid_amount").val()) || 0;
    let due = grand - paid;

    $("#due_amount").val(due.toFixed(2));

    let status = "due";
    if(due <= 0){
        status = "paid";
    }else if(paid > 0){
        status = "partial";
    }

    $("#payment_status").val(status);

    if(paid > 0){
        $("#payment_wallet_id").prop("required", true);
    }else{
        $("#payment_wallet_id").prop("required", false);
    }
}
</script>
SCRIPT;
// E-shop active: a photo for each variant received (shown only on the e-shop).
require_once '../includes/eshop_variant_image_helper.php';
if(eshop_variant_images_enabled($conn, (int)$user_id)) $page_script .= eshop_variant_photo_script('.variant-qty', ['^variant_quantity', 'variant_photo']);
if($purchase_serial_enabled){
    $pw_map = [];
    $pw_rows = mysqli_query($conn, 'SELECT id, warranty_months, serial_enabled FROM products WHERE user_id=' . (int)$user_id . ' AND (warranty_months > 0 OR serial_enabled = 1)');
    while($pw_rows && ($pw_row = mysqli_fetch_assoc($pw_rows))) $pw_map[(int)$pw_row['id']] = [(int)$pw_row['warranty_months'], (int)$pw_row['serial_enabled']];
    $page_script .= product_serial_taken_script($conn, (int)$user_id) . product_serial_box_script() . '<script>
// Purchase receive: warranty (months) of the product and one serial for each piece received.
$(function(){
    var info = ' . json_encode((object)$pw_map) . ';
    function refresh(row){
        var box = row.find(".pw-box"); if(!box.length) return;
        var pid = String(row.find(".product").val() || "");
        var known = /^\d+$/.test(pid);
        var meta = info[pid] || [0, 0];
        // Only a product with Product Serial on has warranty and serials here.
        box.toggle(known && !!meta[1]);
        if(row.data("pw-pid") !== pid){
            row.data("pw-pid", pid);
            box.find(".pw-months").val(meta[1] && meta[0] > 0 ? meta[0] : "");
            box.find(".pw-serials").empty();
        }
        var holder = box.find(".pw-serials");
        if(!known || !meta[1]){ holder.empty(); collect(row); return; }
        var targets = [];
        var variants = row.find(".variant-qty");
        if(variants.length){
            variants.each(function(){ var m = this.name.match(/\]\[(.*)\]$/); targets.push({key: m ? m[1] : "", label: m ? m[1] : "", qty: Math.max(0, parseInt(this.value, 10) || 0), variant: true}); });
        }else if(!row.data("has-variants")){
            targets.push({key: "__none__", label: "", qty: Math.max(0, parseInt(row.find(".qty").val(), 10) || 0), variant: false});
        }
        var keep = {}; targets.forEach(function(t){ keep[t.key] = 1; });
        holder.children().each(function(){ if(!keep[$(this).attr("data-key")]) $(this).remove(); });
        targets.forEach(function(t){
            var item = holder.children().filter(function(){ return $(this).attr("data-key") === t.key; });
            if(!item.length){
                item = $("<div>").addClass("mb-1").attr("data-key", t.key);
                if(t.label) item.append($("<div>").addClass("small text-muted").text(t.label + " serials"));
                item.append($("<div>").addClass("ps-box"));
                holder.append(item); window.psBoxInit(item[0]);
            }
            item.toggle(!(t.variant && t.qty === 0 && !item.find(".ps-tag").length));
            window.psBoxSetNeed(item.find(".ps-box")[0], t.qty);
        });
        collect(row);
    }
    // The serials of a line travel as JSON {variant: "A1\nA2"} in line_serials[].
    function collect(row){
        var data = {};
        row.find(".pw-serials").children().each(function(){
            var values = $(this).find(".ps-tag").map(function(){ return this.dataset.serial; }).get();
            if(values.length) data[$(this).attr("data-key")] = values.join("\n");
        });
        row.find(".pw-serial-json").val(JSON.stringify(data));
    }
    function refreshAll(){ $("#purchaseTable tbody tr").each(function(){ refresh($(this)); }); }
    $(document).on("change input", "#purchaseTable .product, #purchaseTable .qty, #purchaseTable .variant-qty", function(){ refresh($(this).closest("tr")); });
    $(document).ajaxComplete(function(){ setTimeout(refreshAll, 0); });
    document.addEventListener("ps:change", function(e){ var row = $(e.target).closest("tr"); if(row.length) collect(row); });
    $("#addRow").on("click", function(){ var row = $("#purchaseTable tbody tr:last"); row.removeData("pw-pid"); row.find(".pw-serials").empty(); row.find(".pw-months").val(""); row.find(".pw-serial-json").val(""); refresh(row); });
    $(document).on("click", ".removeRow", function(){ setTimeout(refreshAll, 0); });
    $("form").on("submit", function(){ refreshAll(); });
    refreshAll();
});
</script>';
}

if(!empty($sale_by_model_on)) $page_script .= sale_by_model_script('#purchaseTable', $sale_by_model_map);
if($purchase_ctn_pcs) $page_script = ($page_script ?? '') . '<script>jQuery(function($){
    // Route Sales: Ctn + Pcs fill Qty (pieces); the hint shows Qty back as Ctn + Pcs.
    function pack(row){ return parseInt(row.find(".product option:selected").data("pack"), 10) || 0; }
    function hint(row){ var p = pack(row), q = parseInt(row.find(".qty").val(), 10) || 0; row.find(".ctn-pcs-box").toggle(p > 1); row.find(".ctn-pcs-hint").text(p > 1 && q > 0 ? Math.floor(q / p) + " Ctn " + (q % p) + " Pcs (" + p + "/ctn)" : ""); }
    $(document).on("change", "#purchaseTable .product", function(){ var row = $(this).closest("tr"); row.find(".ctn-in,.pcs-in").val(""); hint(row); });
    $(document).on("input", "#purchaseTable .ctn-in, #purchaseTable .pcs-in", function(){ var row = $(this).closest("tr"), p = pack(row); var q = (parseInt(row.find(".ctn-in").val(), 10) || 0) * p + (parseInt(row.find(".pcs-in").val(), 10) || 0); row.find(".qty").val(q > 0 ? q : 1).trigger("input").trigger("change"); hint(row); });
    $(document).on("input change", "#purchaseTable .qty", function(){ hint($(this).closest("tr")); });
    $("#purchaseTable tbody tr").each(function(){ hint($(this)); });
});</script>';
if($hide_new_product_option) $page_script = ($page_script ?? '') . quick_add_product_script('#purchaseTable');
if($purchase_quick_vendor !== '') $page_script = ($page_script ?? '') . quick_add_contact_script('vendor', 'select.supplier-select');
// Keyboard: the page opens on the Vendor box; Tab goes on, Esc goes back (assets/js/form_key_nav.js).
$page_script = ($page_script ?? '') . '<script src="' . htmlspecialchars(app_path('assets/js/form_key_nav.js') . '?v=' . (int)@filemtime(dirname(__DIR__) . '/assets/js/form_key_nav.js')) . '"></script><script>FormKeyNav(' . json_encode('.supplier-select') . ');</script>';
require_once "../includes/footer.php";

?>
