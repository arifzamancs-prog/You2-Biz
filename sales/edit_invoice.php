<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/wallet_helper.php';
require_once '../includes/wallet_split_helper.php';
require_once '../includes/invoice_charge_helper.php';
require_once '../includes/customer_due_allocation_helper.php';
require_once '../includes/invoice_posting_helper.php';
require_once '../includes/pending_invoice_stock_helper.php';
require_once '../includes/staff_helper.php';
require_once '../includes/restaurant_table_helper.php';
require_once '../includes/invoice_reference_helper.php';
require_once '../includes/branch_context_helper.php';
require_once '../includes/product_category_helper.php';
require_once '../includes/service_warranty_helper.php';
require_once '../includes/sales_document_helper.php';
require_once '../includes/sale_by_model_helper.php';
invoice_warranty_prepare($conn);

$user_id = $_SESSION['user_id'];
ensure_invoice_charge_columns($conn);
ensure_staff_table($conn);
ensure_restaurant_tables_table($conn);
ensure_invoice_reference_columns($conn);
$table_system_is_enabled = table_system_enabled($conn, $user_id);
$restaurant_catalog_is_enabled = restaurant_catalog_enabled($conn, $user_id);
$restaurant_invoice_reference_enabled = $table_system_is_enabled && restaurant_invoice_reference_enabled($conn, $user_id);
$restaurant_invoice_reference_type = $table_system_is_enabled ? restaurant_invoice_reference_type($conn, $user_id) : 'staff';

$invoice_id = isset($_GET['id'])
    ? (int)$_GET['id']
    : 0;
require_branch_record_access($conn, 'invoices', $invoice_id, 'invoice_list.php');
// Route Sales: a settled sheet's invoices stay as settled.
require_once '../includes/route_sales_helper.php';
if(($route_lock = route_sales_invoice_lock_message($conn, (int)$_SESSION['user_id'], $invoice_id)) !== ''){ header('Location: invoice_list.php?error=' . urlencode($route_lock)); exit; }

/* Invoice */

$sql = "SELECT *
        FROM invoices
        WHERE id=?
        AND user_id=?";

$stmt = mysqli_prepare(
    $conn,
    $sql
);

mysqli_stmt_bind_param(
    $stmt,
    "ii",
    $invoice_id,
    $user_id
);

mysqli_stmt_execute($stmt);

$result =
    mysqli_stmt_get_result($stmt);

$invoice =
    mysqli_fetch_assoc($result);

if(!$invoice){

    die("Invoice Not Found");

}

$show_invoice_reference = $restaurant_invoice_reference_enabled
    && ((int)($invoice['staff_id'] ?? 0) > 0 || (int)($invoice['restaurant_table_id'] ?? 0) > 0);

$reference_staff = mysqli_query($conn, "SELECT id, staff_code, name FROM staff WHERE user_id={$user_id} AND (status='active' OR id=" . (int)($invoice['staff_id'] ?? 0) . ") ORDER BY name");
$reference_tables = mysqli_query($conn, "SELECT id, staff_id, table_name FROM restaurant_tables WHERE user_id={$user_id} AND status='active' ORDER BY table_name");

if(!can_modify_customer_invoice(
    $conn,
    $user_id,
    $invoice_id,
    (int)$invoice['customer_id']
)){
    die(customer_invoice_modify_lock_message());
}

$customer_balance_before_invoice = customer_signed_balance_total(
    $conn,
    $user_id,
    (int)$invoice['customer_id'],
    $invoice_id
);

if((int)$invoice['customer_id'] > 0){
    $customer_balance_before_invoice += customer_source_invoice_all_payment_total(
        $conn,
        $user_id,
        (int)$invoice['customer_id'],
        $invoice_id,
        $invoice['invoice_no']
    );
}

$previous_due_total = $customer_balance_before_invoice > 0
    ? $customer_balance_before_invoice
    : 0;
$outstanding_amount_total = $customer_balance_before_invoice < 0
    ? abs($customer_balance_before_invoice)
    : 0;
$display_paid_amount = (float)$invoice['paid_amount'];
// Partner Shop: only the money taken with this invoice itself; what a later invoice or a receipt
// paid on it stays the partner's payment when saved.
if(!invoice_is_pending($invoice) && customer_invoice_unhook_foreign_payments($conn, $user_id, (int)$invoice['customer_id'])){
    $display_paid_amount = max(0, round($display_paid_amount - customer_invoice_foreign_payment_total($conn, $user_id, $invoice_id), 2));
}
// An invoice made on Create Invoice (Cash Box) is edited with Receive / Return as well.
$invoice_cash_box_mode = isset($invoice['cash_received']) && $invoice['cash_received'] !== null && (float)$invoice['cash_received'] > 0;
$returnable_balance_summary = customer_returnable_balance_summary_text(
    $conn,
    $user_id,
    (int)$invoice['customer_id'],
    $invoice_id
);

// Customer can be changed (existing customers only): to a customer whose invoices are all older
// than this one, so this stays their last invoice and the due order is kept. Not for Partner Shops.
$customer_change_options = [];
if((int)$invoice['customer_id'] > 0 && !customer_invoice_is_partner_customer($conn, $user_id, (int)$invoice['customer_id'])){
    $change_result = mysqli_query($conn, "SELECT c.id, c.customer_name, c.phone,
            (SELECT MAX(i.id) FROM invoices i WHERE i.user_id=c.user_id AND i.customer_id=c.id) AS latest_invoice_id
        FROM customers c
        WHERE c.user_id=" . (int)$user_id . " AND (c.status='active' OR c.id=" . (int)$invoice['customer_id'] . ")
        ORDER BY c.customer_name");
    while($change_result && ($change_row = mysqli_fetch_assoc($change_result))){
        $change_id = (int)$change_row['id'];
        $is_current = $change_id === (int)$invoice['customer_id'];
        if(!$is_current && (int)$change_row['latest_invoice_id'] > (int)$invoice_id) continue;
        if(!$is_current && customer_invoice_is_partner_customer($conn, $user_id, $change_id)) continue;
        $change_row['balance'] = $is_current ? $customer_balance_before_invoice : customer_signed_balance_total($conn, $user_id, $change_id);
        $customer_change_options[] = $change_row;
    }
}

/* Invoice Items */

// Sale with Any Branch: each line keeps the branch its stock came from.
require_once '../includes/sale_any_branch_helper.php';
sale_any_branch_schema($conn);
$sale_any_branch_on = sale_any_branch_enabled($conn, (int)$user_id);

$sql = "SELECT *
        FROM invoice_items
        WHERE invoice_id=?";

$stmt = mysqli_prepare(
    $conn,
    $sql
);

mysqli_stmt_bind_param(
    $stmt,
    "i",
    $invoice_id
);

mysqli_stmt_execute($stmt);

$items =
    mysqli_stmt_get_result($stmt);

/* Product charges: current ones plus any already saved on this invoice. */
$product_charges = invoice_product_charge_types($conn, $user_id, $invoice_id);
$item_charge_inputs = invoice_item_charge_inputs($conn, $user_id, $invoice_id);

/* Charges */

$sql = "SELECT
            ic.*,
            ict.charge_name,
            ict.charge_type,
            ict.charge_value_type
        FROM invoice_charges ic
        LEFT JOIN invoice_charge_types ict
        ON ict.id = ic.charge_type_id
        WHERE ic.invoice_id=?
        ORDER BY ic.id ASC";

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param(
    $stmt,
    "i",
    $invoice_id
);

mysqli_stmt_execute($stmt);

$charges =
    mysqli_stmt_get_result($stmt);
$charge_rows = $charges ? mysqli_fetch_all($charges, MYSQLI_ASSOC) : [];

/* Active, shown invoice charges not yet on this invoice (e.g. Discount) also get a box,
   starting at 0, so they can be added while editing. A box left at 0 is not saved. */
$saved_charge_ids = array_map('intval', array_column($charge_rows, 'charge_type_id'));
$open_charges = mysqli_query(
    $conn,
    "SELECT id, charge_name, charge_type, charge_value_type
     FROM invoice_charge_types
     WHERE user_id=" . (int)$user_id . "
     AND status='active'
     AND show_on_invoice=1" . invoice_level_charge_sql() . "
     ORDER BY charge_name"
);
while ($open_charges && ($open_charge = mysqli_fetch_assoc($open_charges))) {
    if (in_array((int)$open_charge['id'], $saved_charge_ids, true)) continue;
    $charge_rows[] = [
        'charge_type_id' => (int)$open_charge['id'],
        'amount' => '0',
        'charge_name' => $open_charge['charge_name'],
        'charge_type' => $open_charge['charge_type'],
        // Edit takes every charge as an amount, so a % charge is entered as its amount here.
        'charge_value_type' => 'fixed',
    ];
}

/* Products */

$products = mysqli_query(
    $conn,
    "SELECT
        p.id,
        p.product_name,
        p.sku,
        p.sale_price,
        p.current_stock,
        p.sub_category,
        c.category_type
     FROM products p
     LEFT JOIN product_categories c ON c.id=p.category_id
     WHERE p.user_id={$user_id}
     AND p.status='active'" . restaurant_catalog_scope_sql($conn, 'p', true) . "
     ORDER BY product_name"
);

/* Wallets */

// Money comes in here, so the Cheque Payment wallet is offered.
$GLOBALS['wallet_list_include_cheque'] = true;
$wallets = active_wallets_result($conn, $user_id);
// Multi-wallet invoice: its saved split fills the wallet amount boxes.
$invoice_wallet_splits = wallet_splits_get($conn, $user_id, 'invoice', $invoice_id);

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

?>

<style>
    /* Same compact layout as Create Invoice. */
    .cashbox-compact > .card-header{padding:.45rem 1rem}
    .cashbox-compact > .card-body{padding:.6rem 1rem}
    .cashbox-compact label{margin-bottom:.15rem;font-size:.92rem}
    .cashbox-compact hr{margin:.55rem 0}
    .cashbox-compact h5{margin-bottom:.35rem;font-size:1.05rem}
    .cashbox-compact .alert{padding:.4rem .75rem;margin-bottom:.5rem}
    /* A long product name does not widen its column: the picked name is cut with "…". */
    #edit-invoice-items td:has(> select.product){max-width:0}
    #edit-invoice-items td:has(> select.product) .select2-container{width:100%!important;max-width:100%}
    .cashbox-compact #edit-invoice-items{margin-bottom:.4rem}
    .cashbox-compact #edit-invoice-items th,.cashbox-compact #edit-invoice-items td{padding:.35rem .5rem;vertical-align:middle}
    .cashbox-compact .form-group{margin-bottom:.5rem}
    .cashbox-compact textarea[name="notes"]{height:calc(3.4rem + 2px);min-height:calc(2.25rem + 2px);resize:vertical}
    /* Invoice charges: each label beside its box. */
    .cashbox-compact .cashbox-charges > div{margin-bottom:.35rem;display:flex;align-items:center;gap:8px}
    .cashbox-compact .cashbox-charges > div > label{margin:0;white-space:nowrap}
    .cashbox-compact .cashbox-charges .charge{height:calc(1.95rem + 2px);padding:.25rem .65rem;flex:1 1 auto;min-width:0}
    /* Summary: labels on the left, boxes on the right; warnings and wallet panels full width. */
    .cashbox-summary{display:grid;grid-template-columns:160px minmax(0,1fr);column-gap:12px;row-gap:6px;align-items:center}
    .cashbox-summary label{margin:0 !important}
    .cashbox-summary .form-control{height:calc(1.95rem + 2px);padding:.25rem .65rem}
    .cashbox-summary > div,.cashbox-summary .cashbox-wallet > div{grid-column:1 / -1}
    .cashbox-summary .cashbox-wallet{display:contents}
    .cashbox-due-hidden{display:none !important}
    .cashbox-side{margin-top:.75rem}
    /* Update & Print / Update: one line each, normal height, sharing the column. */
    .update-invoice-buttons .btn{padding:.45rem .6rem;font-size:1rem}
    @media (max-width:575.98px){.cashbox-summary{grid-template-columns:120px minmax(0,1fr)}}
    /* Summary in the middle; Notes and the button to its right. */
    @media (min-width:992px){
        .cashbox-compact .cashbox-bottom{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,2fr) minmax(0,1fr);column-gap:24px;align-items:start}
        .cashbox-compact .cashbox-summary{grid-column:2}
        .cashbox-compact .cashbox-side{grid-column:3;margin-top:0}
    }
</style>

<div class="card cashbox-compact">

    <div class="card-header">

        <h3 class="card-title">

            <i class="fas fa-file-invoice mr-2"></i>Edit Invoice

        </h3>

    </div>

<div class="card-body">

        <?php // Edit Any Invoice: saving undoes this invoice's returns (they are removed).
        if(invoice_edit_any_enabled($conn, (int)$user_id) && ($edit_any_returns = invoice_edit_any_return_numbers($conn, (int)$user_id, $invoice_id))){ ?>
            <div class="alert alert-warning py-2"><i class="fas fa-exclamation-triangle mr-1"></i>This invoice has returns (<?= htmlspecialchars(implode(', ', $edit_any_returns)); ?>). Saving will undo and remove them: the stock and refunded money go back as before the return.</div>
        <?php } ?>
        <?php if(!empty($_SESSION['error'])){ ?>
            <div class="alert alert-danger">
                <?= htmlspecialchars($_SESSION['error']); ?>
            </div>
            <?php unset($_SESSION['error']); ?>
        <?php } ?>

        <?php
        require_once '../includes/invoice_edit_return_helper.php';
        // Where Update goes back to: the page this invoice was opened from.
        $invoice_return_to = invoice_edit_return_path($_GET['return'] ?? ($_SERVER['HTTP_REFERER'] ?? ''));
        ?>
        <form
            method="post"
            action="update_invoice.php">

            <input type="hidden" name="return_to" value="<?= htmlspecialchars($invoice_return_to); ?>">

            <input
                type="hidden"
                name="invoice_id"
                value="<?php echo $invoice_id; ?>">

            <div class="row">

                <div class="col-md-4">

                    <label>
                        Customer
                    </label>

                    <?php if(count($customer_change_options) > 1){ ?>
                    <select name="customer_id" id="edit-customer" class="form-control">
                        <?php foreach($customer_change_options as $change_row){ ?>
                        <option value="<?= (int)$change_row['id']; ?>" data-balance="<?= number_format((float)$change_row['balance'], 2, '.', ''); ?>" <?= (int)$change_row['id'] === (int)$invoice['customer_id'] ? 'selected' : ''; ?>><?= htmlspecialchars($change_row['customer_name'] . (trim((string)$change_row['phone']) !== '' ? ' (' . $change_row['phone'] . ')' : '')); ?></option>
                        <?php } ?>
                    </select>
                    <?php }else{ ?>
                    <input
                        type="text"
                        class="form-control"
                        value="<?php echo htmlspecialchars($invoice['customer_name']); ?>"
                        readonly>
                    <input
                        type="hidden"
                        name="customer_id"
                        value="<?= $invoice['customer_id']; ?>">
                    <?php } ?>
                    <input
                        type="hidden"
                        id="is_instant_customer"
                        value="<?= (int)$invoice['customer_id'] === 0 ? '1' : '0'; ?>">

                </div>

                <?php if($previous_due_total > 0 || $outstanding_amount_total > 0){ ?>
                <div class="col-md-4">

                    <label id="customer_balance_label">
                        <?= $outstanding_amount_total > 0 ? 'Advance Amount' : 'Previous Due'; ?>
                    </label>

                    <input
                        type="text"
                        class="form-control"
                        value="BDT <?= number_format($outstanding_amount_total > 0 ? $outstanding_amount_total : $previous_due_total, 2); ?>"
                        readonly>

                </div>
                <?php } ?>

                <div class="col-md-4">

                    <label>
                        Invoice Date
                    </label>

                    <input
                        type="date"
                        name="invoice_date"
                        class="form-control"
                        value="<?= htmlspecialchars((string)$invoice['invoice_date']); ?>"
                        max="<?= date('Y-m-d'); ?>"
                        required>

                </div>

            </div>

            <hr>

            <?php // Made from a challan: its no (Ref) and details, which stay on the invoice print after this edit. ?>
            <?php $edit_challan = sales_document_invoice_challan($conn, $user_id, $invoice_id); if($edit_challan){ $edit_challan_lines = sales_document_challan_extra_lines($edit_challan); ?>
            <div class="alert alert-info py-2 mb-2">
                From <?= ($edit_challan['doc_type'] ?? '') === 'quotation' ? 'quotation' : 'challan'; ?> <strong><?= htmlspecialchars((string)$edit_challan['doc_no']); ?></strong> (Ref)<?php if($edit_challan_lines){ ?>
                <div class="small mt-1"><?= htmlspecialchars(implode('  ·  ', array_map(fn($label, $value) => $label . ': ' . $value, array_keys($edit_challan_lines), $edit_challan_lines))); ?>  (printed on the invoice)</div><?php } ?>
            </div>
            <?php } ?>

            <?php // PO No. (optional); printed under Phone when filled. ?>
            <?php require_once '../includes/invoice_po_helper.php'; ?>
            <div class="d-flex flex-wrap align-items-center mb-2"><?= invoice_po_name_input_html(invoice_po_name_get($conn, $user_id, $invoice_id)) . invoice_po_input_html(invoice_po_get($conn, $user_id, $invoice_id)); ?></div>

            <div class="table-responsive">
            <table id="edit-invoice-items"
                class="table table-bordered">

                <thead>

                <tr>

                    <?php // Sale by Model (Invoice Settings): a Model box left of Product, as on Create Invoice. ?>
                    <?php $sale_by_model_on = sale_by_model_enabled($conn, (int)$user_id); $sale_by_model_map = $sale_by_model_on ? sale_by_model_map($conn, (int)$user_id) : []; ?>
                    <?= $sale_by_model_on ? sale_by_model_th() : ''; ?>
                    <th width="35%">Product</th>
                    <th class="variant-column d-none">Variant</th>
                    <th width="15%" class="stock-column">Stock</th>
                    <th width="12%">Qty</th>
                    <th width="15%">Price</th>
                    <?php foreach($product_charges as $product_charge){ ?>
                    <th class="product-charge-column">
                        <?= htmlspecialchars($product_charge['charge_name']); ?>
                        <small class="text-muted">(<?= $product_charge['charge_type'] === 'less' ? '-' : '+'; ?><?= $product_charge['charge_value_type'] === 'percent' ? '%' : ''; ?>)</small>
                    </th>
                    <?php } ?>
                    <th width="15%">Total</th>

                </tr>

                </thead>

                <tbody>

                <?php
                while(
                    $item =
                    mysqli_fetch_assoc($items)
                ){
                    $saved_item_charges = $item_charge_inputs[(int)$item['id']] ?? null;
                    $edit_base_price = $saved_item_charges !== null
                        ? (float)$saved_item_charges['base_price']
                        : (float)$item['unit_price'];
                ?>

                <tr data-source-branch="<?= (int)($item['source_branch_id'] ?? 0) ?: ''; ?>">

                    <?= $sale_by_model_on ? sale_by_model_td($sale_by_model_map) : ''; ?>

                    <td>

                        <select
                            name="product_id[]"
                            class="form-control product">

                        <?php
                        mysqli_data_seek($products,0);

                        while($p=mysqli_fetch_assoc($products)){
                        ?>

                        <option
                        value="<?= $p['id']; ?>"
                        <?= ($p['id']==$item['product_id']) ? 'selected' : ''; ?>>

                        <?= htmlspecialchars(product_option_label($p['product_name'], $p['sku'] ?? '', true, $p['sub_category'] ?? '')); ?>

                        </option>

                        <?php } ?>

                        </select>
                        <?= invoice_warranty_fields_html($item['warranty_months'] ?? null, $item['serial_no'] ?? ''); ?>

                        </td>

                        <td class="variant-column d-none">
                            <input type="hidden" name="variant_name[]" class="product-variant" value="<?= htmlspecialchars($item['variant_name'] ?? ''); ?>">
                            <div class="variant-choice-list"></div>
                        </td>

                        <td class="stock-column">

                        <input
                        type="text"
                        class="form-control stock"
                        readonly>

                        </td>
                    <td>

                        <input
                        type="number"
                        step="1"
                        name="qty[]"
                        value="<?php echo $item['quantity']; ?>"
                        class="form-control qty"
                        required>
                            
                    </td>

                    <td>

                        <input
                        type="number"
                        step="0.01"
                        name="price[]"
                        value="<?php echo htmlspecialchars(number_format($edit_base_price, 2, '.', '')); ?>"
                        class="form-control price"
                        required>
                    
                    </td>

                    <?php foreach($product_charges as $product_charge_id => $product_charge){ ?>
                    <td class="product-charge-column">
                        <input
                            type="number"
                            step="0.01"
                            min="0"
                            <?= $product_charge['charge_value_type'] === 'percent' ? 'max="100"' : ''; ?>
                            name="item_charge[<?= (int)$product_charge_id; ?>][]"
                            value="<?= htmlspecialchars(number_format((float)($saved_item_charges['inputs'][$product_charge_id] ?? 0), 2, '.', '')); ?>"
                            data-charge-type="<?= htmlspecialchars($product_charge['charge_type']); ?>"
                            data-value-type="<?= htmlspecialchars($product_charge['charge_value_type']); ?>"
                            class="form-control item-charge">
                    </td>
                    <?php } ?>

                    <td>

                        <input type="number"
                            name="line_total[]"
                            value="<?php echo $item['total_price']; ?>"
                            class="form-control line_total"
                            readonly>

                    </td>

                </tr>

                <?php } ?>

                </tbody>

            </table>
            </div>

            <button type="button" id="edit-add-product" class="btn btn-success btn-sm mb-2"><i class="fas fa-plus mr-1"></i>Add Product</button>

            <template id="edit-invoice-row-template">
                <tr class="edit-new-row">
                    <?= $sale_by_model_on ? sale_by_model_td($sale_by_model_map) : ''; ?>
                    <td>
                        <select name="product_id[]" class="form-control product">
                            <option value="">Select Product</option>
                            <?php mysqli_data_seek($products, 0); while($p = mysqli_fetch_assoc($products)){ ?>
                            <option value="<?= (int)$p['id']; ?>"><?= htmlspecialchars(product_option_label($p['product_name'], $p['sku'] ?? '', true, $p['sub_category'] ?? '')); ?></option>
                            <?php } ?>
                        </select>
                        <?= invoice_warranty_fields_html(); ?>
                    </td>
                    <td class="variant-column d-none">
                        <input type="hidden" name="variant_name[]" class="product-variant" value="">
                        <div class="variant-choice-list"></div>
                    </td>
                    <td class="stock-column"><input type="text" class="form-control stock" readonly></td>
                    <td><input type="number" step="1" name="qty[]" value="1" class="form-control qty" required></td>
                    <td><input type="number" step="0.01" name="price[]" value="" class="form-control price" required></td>
                    <?php foreach($product_charges as $product_charge_id => $product_charge){ ?>
                    <td class="product-charge-column">
                        <input type="number" step="0.01" min="0" <?= $product_charge['charge_value_type'] === 'percent' ? 'max="100"' : ''; ?>
                            name="item_charge[<?= (int)$product_charge_id; ?>][]"
                            value="<?= htmlspecialchars(number_format((float)($product_charge['default_value'] ?? 0), 2, '.', '')); ?>"
                            data-charge-type="<?= htmlspecialchars($product_charge['charge_type']); ?>"
                            data-value-type="<?= htmlspecialchars($product_charge['charge_value_type']); ?>"
                            class="form-control item-charge">
                    </td>
                    <?php } ?>
                    <td>
                        <div class="d-flex align-items-center">
                            <input type="number" name="line_total[]" value="" class="form-control line_total" readonly>
                            <button type="button" class="btn btn-outline-danger btn-sm ml-1 edit-remove-row" title="Remove this product">&times;</button>
                        </div>
                    </td>
                </tr>
            </template>
            <hr>

            <?php if($charge_rows){ ?><h5>Charges</h5>

            <div class="row cashbox-charges">

            <?php foreach($charge_rows as $charge){ ?>

            <div class="col-md-3">

            <label>
            <?= htmlspecialchars($charge['charge_name'] ?? 'Invoice Charge'); ?>
            <small class="text-muted">(<?= ($charge['charge_value_type'] ?? 'fixed') === 'percent' ? 'saved amount' : 'amount'; ?>)</small>
            </label>

<input
    type="hidden"
    name="charge_id[]"
    value="<?= $charge['charge_type_id']; ?>">

<input
    type="hidden"
    class="charge_type"
    value="<?= $charge['charge_type']; ?>">

<input
    type="number"
    step="0.01"
    min="0"
    name="charge_amount[]"
    value="<?= $charge['amount']; ?>"
    class="form-control charge">

            </div>

            <?php } ?>

            </div>
            <hr><?php } ?>

<?php // Same layout as Create Invoice: the summary in the middle (each label left of its box),
      // Notes and Update Invoice to its right. ?>
<div class="cashbox-bottom">

<div class="cashbox-summary">

        <label for="grand_total">Grand Total</label>

        <?php // step="any": a saved total such as 320.01 must not block a new total such as 320.00. ?>
        <input type="number"
            id="grand_total"
            name="grand_total"
            step="any"
            class="form-control"
            value="<?php echo $invoice['total_amount']; ?>">

        <input
            type="hidden"
            name="payment_status"
            value="<?= $invoice['payment_status']; ?>">
        <input
            type="hidden"
            id="customer_balance_amount"
            value="<?= number_format($customer_balance_before_invoice, 2, '.', ''); ?>">

        <?php if($invoice_cash_box_mode){ ?>
        <label for="cash_received">Receive Amount</label>

        <input
            type="number"
            step="0.01"
            min="0"
            name="cash_received"
            id="cash_received"
            value="<?= number_format((float)$invoice['cash_received'], 2, '.', ''); ?>"
            class="form-control">

        <div id="cash_received_warning" class="text-danger small" style="display:none;">
            Receive Amount is less than the Grand Total.
        </div>

        <input type="hidden" name="paid_amount" id="paid_amount" value="<?= number_format($display_paid_amount, 2, '.', ''); ?>">

        <label for="cash_return">Return Amount</label>
        <input type="number" step="0.01" id="cash_return" class="form-control" readonly>

        <input type="hidden" name="due_amount" id="due_amount" value="<?= $invoice['due_amount']; ?>">
        <span id="due_amount_label" class="d-none"></span>
        <?php }else{ ?>
        <label for="paid_amount">Paid Amount</label>

        <input
            type="number"
            step="0.01"
            min="0"
            name="paid_amount"
            id="paid_amount"
            value="<?= number_format($display_paid_amount, 2, '.', ''); ?>"
            class="form-control">

        <?php if($restaurant_catalog_is_enabled){ ?><input type="hidden" name="due_amount" id="due_amount" value="<?= $invoice['due_amount']; ?>">
        <?php }else{ ?>
        <label for="due_amount"><span id="due_amount_label">Due Amount</span></label>

        <input
            type="number"
            step="0.01"
            name="due_amount"
            id="due_amount"
            value="<?= $invoice['due_amount']; ?>"
            class="form-control"
            readonly>
        <?php } ?>
        <?php } ?>

        <div
            id="paid_amount_warning"
            class="text-danger small"
            style="display:none;">
            For instant customers, the Paid Amount must be equal to the Grand Total.
        </div>

    <div class="cashbox-wallet">

<label for="receive_wallet_id">Receive To Wallet</label>

<select
    name="receive_wallet_id"
    id="receive_wallet_id"
    class="form-control">

<?php

mysqli_data_seek($wallets,0);

while($wallet=mysqli_fetch_assoc($wallets)){

?>

<option
value="<?= $wallet['id']; ?>"

<?= !$invoice_wallet_splits && $wallet['id']==$invoice['receive_wallet_id'] ? 'selected' : ''; ?>>

<?= htmlspecialchars($wallet['wallet_name']); ?>

</option>

<?php } ?>

<?= multi_wallet_option_html($conn, $user_id, (bool)$invoice_wallet_splits); ?>

</select>

<?= multi_wallet_panel_html($conn, $user_id, 'receive_wallet_id', '#paid_amount', false, $invoice_wallet_splits); ?>
<?php // Cheque Payment: cheque number, date and bank (shown when that wallet is chosen). ?>
<?= cheque_fields_html($conn, $user_id, 'receive_wallet_id', cheque_details_for_document($conn, $user_id, 'invoice', $invoice_id)); ?>

    </div>

</div>

            <div class="cashbox-side">
            <?php if($show_invoice_reference){ ?><div class="form-group">
                <label>Ref.</label>
                <?php if($restaurant_invoice_reference_type === 'table'){ ?><input type="hidden" name="staff_id" id="reference_staff_id" value="<?= (int)($invoice['staff_id'] ?? 0) ?>"><select name="restaurant_table_id" id="reference_table_id" class="form-control"><option value="">Search ref.</option><?php while($table=mysqli_fetch_assoc($reference_tables)){ ?><option value="<?=$table['id']?>" data-staff-id="<?=$table['staff_id']?>" <?=((int)($invoice['restaurant_table_id'] ?? 0)===(int)$table['id'])?'selected':''?> <?= (int)$table['staff_id'] <= 0 ? 'disabled' : '' ?>><?=htmlspecialchars($table['table_name'])?></option><?php } ?></select><?php }else{ ?><select name="staff_id" id="reference_staff_id" class="form-control"><option value="">Search ref.</option><?php while($staff=mysqli_fetch_assoc($reference_staff)){ ?><option value="<?=$staff['id']?>" <?=((int)($invoice['staff_id'] ?? 0)===(int)$staff['id'])?'selected':''?>><?=htmlspecialchars($staff['name'])?><?= $staff['staff_code'] ? ' (' . htmlspecialchars($staff['staff_code']) . ')' : '' ?></option><?php } ?></select><?php } ?>
            </div><?php } ?>

            <div class="form-group"><label>Notes</label><textarea name="notes" class="form-control"><?= htmlspecialchars($invoice['notes']); ?></textarea></div>

            <?php // Update: save and go back to the page it came from. Update & Print: save and print. ?>
            <?php // As on Create Invoice: Update & Print (green) on the left, Update (blue) on the right. ?>
            <div class="d-flex flex-column flex-sm-row update-invoice-buttons">
                <button type="submit" name="after" value="print" class="btn btn-success flex-fill text-nowrap mb-2 mb-sm-0 update-invoice-submit" <?= $show_invoice_reference ? 'disabled' : '' ?>>
                    <i class="fas fa-print"></i> Update &amp; Print
                </button>
                <button type="submit" name="after" value="back" class="btn btn-primary flex-fill text-nowrap ml-sm-2 update-invoice-submit" id="update-invoice-button" <?= $show_invoice_reference ? 'disabled' : '' ?>>
                    <i class="fas fa-save"></i> Update
                </button>
            </div>
            </div>

</div>

<script>
// As on Create Invoice: the Due Amount row shows only when there is a due (or an advance).
(function () {
    var box = document.querySelector('.cashbox-summary #due_amount');
    if (!box || box.type === 'hidden') return;
    var label = document.querySelector('.cashbox-summary label[for="due_amount"]');
    var shown = null;
    function sync() {
        var show = Math.abs(parseFloat(box.value) || 0) > 0.004;
        if (show === shown) return;
        shown = show;
        box.classList.toggle('cashbox-due-hidden', !show);
        if (label) label.classList.toggle('cashbox-due-hidden', !show);
    }
    sync();
    window.setInterval(sync, 250);
})();
</script>

        </form>

    </div>

</div>
<script>
// Add Product: a new blank line on this invoice; only newly added lines can be removed here.
// jQuery loads in the footer, so wait until the page is ready.
document.addEventListener('DOMContentLoaded', function(){
    var $ = window.jQuery;
    $('#edit-add-product').on('click', function(){
        var template = document.getElementById('edit-invoice-row-template');
        var row = $(document.importNode(template.content, true).querySelector('tr'));
        $('#edit-invoice-items > tbody').append(row);
        initProductSelect(row);
        row.find('.product').select2('open');
    });
    $(document).on('click', '.edit-remove-row', function(){
        $(this).closest('tr').remove();
        updateEditVariantColumn();
        calculateInvoice();
    });
});
</script>
<?= invoice_warranty_script($conn, (int)$user_id, (int)$invoice_id); ?>
<?php if(!empty($sale_by_model_on)){ $page_script = ($page_script ?? '') . sale_by_model_script('#edit-invoice-items', $sale_by_model_map); } ?>
<?php if(!empty($sale_any_branch_on)){ $page_script = ($page_script ?? '') . sale_any_branch_script('#edit-invoice-items', (int)$invoice['branch_id']); } ?>
<?php // Mouse on a line's Price: the product's last 3 sales.
require_once '../includes/product_price_history_helper.php';
echo product_price_history_script();
// Keyboard: the page opens on the Customer box (the first product when the customer cannot change); Tab goes on, Esc goes back (assets/js/form_key_nav.js).
$page_script = ($page_script ?? '') . '<script src="' . htmlspecialchars(app_path('assets/js/form_key_nav.js') . '?v=' . (int)@filemtime(dirname(__DIR__) . '/assets/js/form_key_nav.js')) . '"></script><script>FormKeyNav(' . json_encode('#edit-customer, #edit-invoice-items select.product') . ');</script>';
require_once '../includes/footer.php'; ?>
<script>

let paidAmountManuallyChanged = true;
let allowAutoPaidSync = false;

// Customer changed: the due / outstanding of the new customer is used.
$(function(){
    const select = $('#edit-customer');
    if(!select.length) return;
    if($.fn.select2) select.select2({theme: 'bootstrap4', width: '100%'});
    select.on('change', function(){
        const balance = parseFloat($(this).find('option:selected').data('balance')) || 0;
        $('#customer_balance_amount').val(balance.toFixed(2));
        const label = $('#customer_balance_label');
        if(label.length){
            label.text(balance < 0 ? 'Advance Amount' : 'Previous Due');
            label.closest('.col-md-4').find('input.form-control').val('BDT ' + Math.abs(balance).toFixed(2));
        }
        // Changing the customer does not change the Paid Amount.
        const keepPaid = paidAmountManuallyChanged;
        paidAmountManuallyChanged = true;
        calculateInvoice();
        paidAmountManuallyChanged = keepPaid;
    });
});

function autoPaidAmountForCurrentSelection(grandTotal){

    grandTotal = parseFloat(grandTotal) || 0;

    let isInstantCustomer =
        $('#is_instant_customer').val() === '1';

    if(isInstantCustomer){
        return grandTotal;
    }

    let customerBalance =
        parseFloat(
            $('#customer_balance_amount').val()
        ) || 0;

    let previousDueTotal = Math.max(customerBalance, 0);
    let outstandingAmountTotal = Math.abs(Math.min(customerBalance, 0));

    if(outstandingAmountTotal > 0){
        return Math.max(grandTotal - outstandingAmountTotal, 0);
    }

    if(previousDueTotal > 0){
        return grandTotal + previousDueTotal;
    }

    return grandTotal;

}

function calculateInvoice(){

    let grandTotal = 0;

    $('table tbody tr').each(function(){

        let qty = parseFloat(
            $(this)
            .find('input[name="qty[]"]')
            .val()
        ) || 0;

        let price = parseFloat(
            $(this)
            .find('input[name="price[]"]')
            .val()
        ) || 0;

        // Product charges change the unit price (same rounding as update_invoice.php).
        let unit = price;
        $(this).find('.item-charge').each(function(){
            let value = parseFloat($(this).val()) || 0;
            if(value <= 0){
                return;
            }
            let perUnit = $(this).data('value-type') === 'percent'
                ? Math.round(price * value) / 100
                : value;
            perUnit = Math.round(perUnit * 100) / 100;
            unit += $(this).data('charge-type') === 'less' ? -perUnit : perUnit;
        });
        unit = Math.round(unit * 100) / 100;

        let total = qty * unit;

        $(this)
        .find('input[name="line_total[]"]')
        .val(total.toFixed(2));

        grandTotal += total;

    });


    $('.charge').each(function(){

    let amount = parseFloat($(this).val()) || 0;

   let type = $(this)
            .prev(".charge_type")
            .val();

    if(type == "less"){

        grandTotal -= amount;

    }else{

        grandTotal += amount;

    }

});
    $('#grand_total')
        .val(grandTotal.toFixed(2));

    let isInstantCustomer =
        $('#is_instant_customer').val() === '1';

    if(allowAutoPaidSync && !paidAmountManuallyChanged){
        $('#paid_amount').val(
            autoPaidAmountForCurrentSelection(grandTotal).toFixed(2)
        );
    }

    let paid =
        parseFloat(
            $('#paid_amount').val()
        ) || 0;

    if(isInstantCustomer && Math.abs(paid - grandTotal) > 0.01){
        $('#paid_amount').addClass('is-invalid');
    }else{
        $('#paid_amount').removeClass('is-invalid');
    }

    let customerBalance =
        parseFloat(
            $('#customer_balance_amount').val()
        ) || 0;

    let previousDueTotal =
        !isInstantCustomer
            ? Math.max(customerBalance, 0)
            : 0;
    let outstandingAmountTotal =
        !isInstantCustomer
            ? Math.abs(Math.min(customerBalance, 0))
            : 0;
    let currentInvoiceCashPayment =
        Math.min(paid, grandTotal);
    let appliedOutstandingAmount = !isInstantCustomer && outstandingAmountTotal > 0
        ? Math.min(
            outstandingAmountTotal,
            Math.max(grandTotal - currentInvoiceCashPayment, 0)
        )
        : 0;
    let finalCustomerBalance = customerBalance + grandTotal - paid;
    let outstandingPayable = !isInstantCustomer && finalCustomerBalance < -0.01
        ? Math.abs(finalCustomerBalance)
        : 0;
    let totalDue = isInstantCustomer
        ? Math.max(grandTotal - paid, 0)
        : Math.max(finalCustomerBalance, 0);

    if(isInstantCustomer){
        $('#due_amount_label').text('Due Amount');
        $('#due_amount').val((grandTotal - paid).toFixed(2));
    }else if(outstandingPayable > 0.01){
        $('#due_amount_label').text('Advance Amount');
        $('#due_amount').val(outstandingPayable.toFixed(2));
    }else{
        $('#due_amount_label').text('Due Amount');
        $('#due_amount').val(totalDue.toFixed(2));
    }

    if(isInstantCustomer && Math.abs(paid - grandTotal) > 0.01){
        $('#paid_amount_warning').show();
    }else{
        $('#paid_amount_warning').hide();
    }

    let status = 'due';

    if(isInstantCustomer){
        if(Math.abs(grandTotal - paid) <= 0.01){
            status = 'paid';
        }else if(paid > 0){
            status = 'partial';
        }
    }else if(outstandingPayable > 0.01 || totalDue <= 0.01){

        status = 'paid';

    }else if(paid > 0 || appliedOutstandingAmount > 0){

        status = 'partial';

    }

    $('input[name="payment_status"]')
        .val(status);
            if(paid > 0){



    $("#receive_wallet_id")

        .prop("required", true);



}else{



    $("#receive_wallet_id")

        .prop("required", false);



}

}

$(document).on(
    'keyup change',
    'input[name="qty[]"], input[name="price[]"], .item-charge, .charge',
    function(){

        calculateInvoice();

    }
);

$(document).on(
    'keyup change',
    '#paid_amount',
    function(){

        paidAmountManuallyChanged = true;
        calculateInvoice();

    }
);

$('form[action="update_invoice.php"]').on('submit', function(e){

    let grandTotal = parseFloat($('#grand_total').val()) || 0;
    let paid = parseFloat($('#paid_amount').val()) || 0;
    let isInstantCustomer = $('#is_instant_customer').val() === '1';

    if(paid < 0){
        alert('Paid Amount cannot be negative.');
        e.preventDefault();
        return false;
    }

    // A pending invoice may keep less than the total (even 0) until Pay & Print.
    if(isInstantCustomer && <?= invoice_is_pending($invoice) ? 'false' : 'true'; ?> && Math.abs(paid - grandTotal) > 0.01){
        alert('For instant customers, the Paid Amount must be equal to the Grand Total.');
        e.preventDefault();
        return false;
    }

    return true;

});

$(document).on(

    "change",

    ".product",

    function(){

        let row = $(this).closest("tr");
        row.find('.product-variant').val('');
        row.find('.variant-choice-list').empty();
        loadProduct(row);

    }

);

$(document).ready(function(){

    initProductSelect($(document));

    // Opening the page keeps each line's invoiced price; only the stock and variants are loaded.
    $("table tbody tr").each(function(){

        loadProduct($(this), true);

    });

    calculateInvoice();
    // The saved Paid Amount stays as it is (it is not refilled with the total when the lines load
    // or change); the user changes it by hand.

});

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

// The Variant column shows only while a line has a product with variants (as on Create Invoice).
function updateEditVariantColumn(){
    var show = $("#edit-invoice-items tbody tr").toArray().some(function(row){ return $(row).find(".product").val() && $(row).data("has-variants") === true; });
    $("#edit-invoice-items .variant-column").toggleClass("d-none", !show);
}

let editInvoiceVariantSequence = 0;
function renderEditVariantChoices(row, variants, selected, variantStock){
    const list=row.find('.variant-choice-list').empty();
    const hidden=row.find('.product-variant');
    const group='edit_invoice_variant_'+(++editInvoiceVariantSequence);
    variantStock=variantStock || {};
    variants.forEach(function(name){
        // A variant with no stock is not offered, except the one already on this line (or with Sell at Zero Stock on).
        if(name!==selected && !row.data('negative-ok') && Object.prototype.hasOwnProperty.call(variantStock,name) && (parseFloat(variantStock[name]) || 0) <= 0) return;
        const id=group+'_'+name.replace(/[^a-z0-9]/gi,'_');
        const label=$('<label>').addClass('variant-choice mb-1').attr('for',id);
        const input=$('<input>',{type:'checkbox',id:id,value:name}).addClass('variant-choice-input').prop('checked',name===selected);
        input.on('change',function(){
            if(this.checked) list.find('.variant-choice-input').not(this).prop('checked',false);
            hidden.val(this.checked ? this.value : '');
            loadProduct(row);
        });
        label.append(input).append($('<span>').text(name));
        // Each variant shows its own stock next to its tick box.
        if(Object.prototype.hasOwnProperty.call(variantStock,name)){
            label.append($('<small>').addClass('text-muted ml-auto').text(parseFloat(variantStock[name]) || 0));
        }
        list.append(label);
    });
    // Only one variant in stock (offered) and none chosen yet: it is ticked at once.
    const offered=list.find('.variant-choice-input');
    if(offered.length===1 && !selected) offered.prop('checked',true).trigger('change');
}

function loadProduct(row, keepPrice){

    let product_id = row.find(".product").val();
    let variant_name = row.find('.product-variant').val() || '';

    if(!product_id){

        // A cleared product empties the line; calculateInvoice() updates every total.
        row.find(".stock").val("");
        row.find(".price").val("");
        row.find(".qty").val(1);
        row.data("has-variants", false);
        updateEditVariantColumn();

        calculateInvoice();

        return;
    }

    $.ajax({

        url:"get_product.php",

        type:"POST",

        data:{
            product_id:product_id,
            variant_name:variant_name,
            exclude_invoice_id:<?= (int)$invoice_id; ?>
        },

        dataType:"json",

        success:function(res){

            // Ignore a late answer for a product (or variant) that is no longer on this line (e.g. cleared with the x).
            if(res.success && String(row.find(".product").val() || "") === String(product_id) && (row.find('.product-variant').val() || '') === variant_name){

                row.find(".stock")
                   .val(res.product.is_stock_product ? res.product.available_stock : "Unlimited")
                   // Mouse on Stock: the Purchase Price of the product.
                   .attr("title", "Purchase Price: BDT " + (parseFloat(res.product.purchase_price) || 0).toFixed(2));

                const variants=res.product.variants || [];
                row.data("has-variants", variants.length > 0);
                updateEditVariantColumn();
                if(variants.length){
                    row.data('negative-ok', !!res.product.negative_stock_allowed);
                    renderEditVariantChoices(row,variants,variant_name,res.product.variant_stock);
                    // Until a variant is ticked, the Stock box shows the stock of all variants.
                    if(!variant_name){
                        let total=0;
                        Object.keys(res.product.variant_stock || {}).forEach(function(name){ total+=parseFloat(res.product.variant_stock[name]) || 0; });
                        row.find('.stock').val(res.product.is_stock_product ? total : 'Unlimited');
                    }
                }else{
                    row.find('.variant-choice-list').empty();
                    row.find('.product-variant').val('');
                }

                if(!keepPrice || row.find(".price").val() === ""){
                    row.find(".price")
                       .val(res.product.sale_price);
                }

                calculateInvoice();

            }

        }

    });

}

</script>

<style>
/* Columns keep a usable width however many invoice charge columns there are;
   when they do not fit, the table scrolls sideways instead of squeezing them. */
#edit-invoice-items th:first-child{min-width:240px}
#edit-invoice-items .product-charge-column{min-width:120px}
#edit-invoice-items .form-control.stock,
#edit-invoice-items .form-control.price,
#edit-invoice-items .form-control.item-charge,
#edit-invoice-items .form-control.qty,
#edit-invoice-items .form-control.line_total{min-width:100px}
.variant-choice-list{min-width:150px}.variant-choice{display:flex;align-items:center;gap:7px;padding:6px 8px;border:1px solid #ced4da;border-radius:4px;background:#fff;cursor:pointer;font-weight:400}.variant-choice:hover{border-color:#78a8f8;background:#f4f8ff}.variant-choice-input{width:15px;height:15px;margin:0;accent-color:#0d6efd}.variant-choice-input:checked+span{font-weight:700;color:#0d6efd}
</style>

<script>
document.addEventListener('DOMContentLoaded', function(){
    const staff=document.getElementById('reference_staff_id'), table=document.getElementById('reference_table_id');
    const update=document.getElementById('update-invoice-button');
    const reference=table || staff;
    if(!reference) return;
    function syncReference(){
        if(table && staff){ const selected=table.options[table.selectedIndex]; staff.value=selected&&selected.dataset.staffId?selected.dataset.staffId:''; }
        document.querySelectorAll('.update-invoice-submit').forEach(function(button){ button.disabled=!reference.value; });
    }
    reference.addEventListener('change',syncReference); syncReference();
    if(window.jQuery && jQuery.fn.select2){ jQuery(reference).select2({theme:'bootstrap4',width:'100%',placeholder:'Search ref.',allowClear:true}).on('change',syncReference); }
});
</script>

<?php if($invoice_cash_box_mode){ ?>
<script>
// Cash Box invoice: the cash received must cover the Grand Total. Paid = the cash received, up to
// what is payable now (with any previous due); Return = the change left over.
(function(){
    if(typeof calculateInvoice !== "function" || typeof autoPaidAmountForCurrentSelection !== "function") return;
    function cashBoxShort(){
        const raw = $.trim($("#cash_received").val());
        const grand = parseFloat($("#grand_total").val()) || 0;
        return raw === "" || (parseFloat(raw) || 0) < grand - 0.009;
    }
    function cashBoxSync(){
        const grand = parseFloat($("#grand_total").val()) || 0;
        const payable = autoPaidAmountForCurrentSelection(grand);
        const received = Math.max(parseFloat($("#cash_received").val()) || 0, 0);
        $("#paid_amount").val(Math.min(Math.max(received, grand), payable).toFixed(2));
        $("#cash_return").val(Math.max(received - payable, 0).toFixed(2));
    }
    const baseCalculateInvoice = calculateInvoice;
    calculateInvoice = function(){
        paidAmountManuallyChanged = true;
        baseCalculateInvoice();
        cashBoxSync();
        baseCalculateInvoice();
        $("#cash_received_warning").toggle(cashBoxShort());
    };
    $(document).on("input change", "#cash_received", function(){ calculateInvoice(); });
    $(function(){
        calculateInvoice();
        const form = document.querySelector('form[action="update_invoice.php"]');
        if(form) form.addEventListener("submit", function(e){
            if(!cashBoxShort()) return;
            e.preventDefault();
            e.stopImmediatePropagation();
            alert("Receive Amount is less than the Grand Total.");
            $("#cash_received").trigger("focus");
        }, true);
    });
})();
</script>
<?php } ?>
