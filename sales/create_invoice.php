<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/wallet_helper.php';
require_once '../includes/wallet_split_helper.php';
require_once '../includes/invoice_charge_helper.php';
require_once '../includes/sale_by_model_helper.php';
require_once '../includes/invoice_posting_helper.php';
require_once '../includes/customer_due_allocation_helper.php';
require_once '../includes/pending_invoice_stock_helper.php';
require_once '../includes/input_validation_helper.php';
require_once '../includes/staff_helper.php';
require_once '../includes/restaurant_table_helper.php';
require_once '../includes/invoice_reference_helper.php';
require_once '../includes/branch_context_helper.php';
require_once '../includes/product_category_helper.php';
require_once '../includes/project_package_helper.php';
require_once '../includes/service_warranty_helper.php';
require_once '../includes/partner_shop_helper.php';
invoice_warranty_prepare($conn);
// Create Invoice (Cash Box) loads this page with Receive / Return in place of Paid / Due.
$invoice_cash_box_mode = !empty($invoice_cash_box_mode);
// Create Invoice(CB) is there only while Super Admin has it active for the company.
require_once '../includes/invoice_cash_box_helper.php';
if ($invoice_cash_box_mode && !invoice_cash_box_menu_enabled($conn, (int)$_SESSION['user_id'])) {
    header('Location: create_invoice.php');
    exit;
}

$user_id = $_SESSION['user_id'];
$restaurant_catalog_enabled = restaurant_catalog_enabled($conn, $user_id);
ensure_invoice_posting_columns($conn);
ensure_invoice_charge_columns($conn);
ensure_staff_table($conn);
ensure_restaurant_tables_table($conn);
ensure_invoice_reference_columns($conn);
$table_system_is_enabled = table_system_enabled($conn, $user_id);
$restaurant_invoice_reference_type = $table_system_is_enabled ? restaurant_invoice_reference_type($conn, $user_id) : 'staff';
$restaurant_invoice_reference_enabled = $table_system_is_enabled && restaurant_invoice_reference_enabled($conn, $user_id);

// Route Sales: "Add Invoice" on a route sheet (?route_sheet=ID): the invoice is for that open sheet.
require_once '../includes/route_sales_helper.php';
$invoice_route_sheet = null;
if((int)($_GET['route_sheet'] ?? 0) > 0 && route_sales_enabled($conn, (int)$_SESSION['user_id'])){
    $invoice_route_sheet = route_sheet_get($conn, (int)$_SESSION['user_id'], (int)$_GET['route_sheet']);
    if(!$invoice_route_sheet || $invoice_route_sheet['status'] !== 'open' || (int)$invoice_route_sheet['branch_id'] !== (int)selected_branch_id($conn, true)) $invoice_route_sheet = null;
    if($invoice_route_sheet) $GLOBALS['route_sheet_current'] = (int)$invoice_route_sheet['id'];
}
$pay_customer_id = isset($_GET['pay_customer_id'])
    ? (int)$_GET['pay_customer_id']
    : 0;
$existing_customer_phones = [];

/* Exchange: products from an earlier invoice come back and pay for this one. */
$exchange_invoice = null;
$exchange_lines = [];
$exchange_error = '';
$exchange_id = !is_agent_user() ? (int)($_GET['exchange'] ?? 0) : 0;

if($exchange_id > 0){
    require_once '../includes/sales_return_helper.php';

    if(!sales_return_enabled($conn, (int)$user_id)){
        header('Location: create_invoice.php');
        exit;
    }

    sales_return_schema($conn);
    // An invoice of any branch can be exchanged here (the return comes into this branch).
    $exchange_invoice = sales_return_fetch_invoice($conn, (int)$user_id, $exchange_id);
    $exchange_error = sales_return_block_reason($exchange_invoice);

    if($exchange_error === ''){
        $exchange_lines = sales_return_lines($conn, $exchange_invoice);

        if(array_sum(array_column($exchange_lines, 'returnable_qty')) <= 0){
            $exchange_error = 'Everything on this invoice has already been returned.';
        }
    }

    if($exchange_error !== ''){
        $exchange_invoice = null;
    }elseif((int)$exchange_invoice['customer_id'] > 0){
        $pay_customer_id = (int)$exchange_invoice['customer_id'];
    }
}

/* Customers */

$customers = mysqli_query(
    $conn,
    "SELECT c.id,
            c.customer_name,
            c.phone
     FROM customers c
     WHERE c.user_id={$user_id}
     AND c.status='active'
     ORDER BY c.customer_name"
);

/* Products */

$products = mysqli_query(
    $conn,
    "SELECT p.id,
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
     ORDER BY p.product_name"
);

/* Partner Shop (Inventory & Sales): bring a product that is out of stock from a neighbouring shop. */

$partner_shop_on = partner_shop_enabled($conn, $user_id) && empty($exchange_invoice);
if($partner_shop_on) ensure_partner_shop_schema($conn, $user_id);

/* Barcode scanner (Inventory & Sales, Fashion Retail): label barcodes and product Codes lead to the product (and variant). */

$barcode_scan_enabled = in_array(project_package_company_type($conn, $user_id), ['Stock Product', 'Fashion house'], true);
$barcode_lookup = [];
if($barcode_scan_enabled){
    require_once '../includes/barcode_helper.php';
    $barcode_lookup = product_barcode_lookup_map($conn, $user_id, mysqli_fetch_all($products, MYSQLI_ASSOC), product_variant_names_by_product($conn, $user_id));
}

/* Wallets */

// Money comes in here, so the Cheque Payment wallet is offered (not for an exchange refund).
$GLOBALS['wallet_list_include_cheque'] = !$exchange_invoice;
$wallets = active_wallets_result($conn, $user_id);

$reference_staff = mysqli_query($conn, "SELECT id, staff_code, name FROM staff WHERE user_id={$user_id} AND status='active' ORDER BY name");
$reference_tables = mysqli_query($conn, "SELECT id, staff_id, table_name FROM restaurant_tables WHERE user_id={$user_id} AND status='active' ORDER BY table_name");


/* Charge Types */

$charges = mysqli_query(
    $conn,
    "SELECT *
     FROM invoice_charge_types
     WHERE user_id={$user_id}
     AND status='active'
     AND show_on_invoice=1" . invoice_level_charge_sql() . "
     ORDER BY charge_name"
);

/* Product charges: one column per charge between Price and Qty. */
$product_charges = invoice_product_charge_types($conn, $user_id);

/* Recent invoices: same branch/user scope as Invoice List. */
$recent_branch_scope = branch_scope_sql($conn, 'invoices');
// Sales Return credit notes (REF-...) stay on the Sales Return page.
if (in_array(project_package_company_type($conn, $user_id), ['Stock Product', 'Fashion house'], true)) {
    $recent_branch_scope .= " AND COALESCE(created_by_type,'')<>'sales_refund'";
}
// Partner Shop invoices (Given) are on the Partner Ledger, not among the recent invoices.
$recent_branch_scope .= partner_shop_exclude_sql($conn, (int)$user_id, 'customer_id', 'customer');
$recent_agent_user_id = (int)($_SESSION['login_user_id'] ?? 0);
if (is_agent_user()) {
    $recent_sql = "SELECT *, (SELECT cu.phone FROM customers cu WHERE cu.id=invoices.customer_id AND cu.user_id=invoices.user_id LIMIT 1) AS recent_customer_phone FROM invoices WHERE user_id=? {$recent_branch_scope} AND created_by_user_id=? ORDER BY id DESC LIMIT 5";
    $recent_stmt = mysqli_prepare($conn, $recent_sql);
    mysqli_stmt_bind_param($recent_stmt, 'ii', $user_id, $recent_agent_user_id);
} else {
    $recent_sql = "SELECT *, (SELECT cu.phone FROM customers cu WHERE cu.id=invoices.customer_id AND cu.user_id=invoices.user_id LIMIT 1) AS recent_customer_phone FROM invoices WHERE user_id=? {$recent_branch_scope} ORDER BY id DESC LIMIT 5";
    $recent_stmt = mysqli_prepare($conn, $recent_sql);
    mysqli_stmt_bind_param($recent_stmt, 'i', $user_id);
}
mysqli_stmt_execute($recent_stmt);
$recent_invoices = mysqli_stmt_get_result($recent_stmt);
// Customer Type starts as on the last invoice made here (Existing or Instant Customer).
$default_customer_type = 'instant';
if($recent_invoices && ($last_recent_invoice = mysqli_fetch_assoc($recent_invoices))){
    $default_customer_type = (int)($last_recent_invoice['customer_id'] ?? 0) > 0 ? 'existing' : 'instant';
    mysqli_data_seek($recent_invoices, 0);
}
// Recent invoices: Edit (as on the Invoice List) for those who may change invoices; an invoice that
// may not be edited (an older one of an existing customer, or one tied to a return) keeps View.
$recent_can_edit = manager_can_modify() && !is_agent_user();
require_once '../includes/sales_refund_helper.php';
// Why an invoice cannot be edited / deleted ('' = it can): shown on the inactive Delete button.
$recent_lock_reason = function ($invoice) use ($conn, $user_id, $recent_can_edit) {
    if (!$recent_can_edit) return 'You do not have permission to edit or delete invoices.';
    if (!can_modify_customer_invoice($conn, $user_id, (int)$invoice['id'], (int)$invoice['customer_id'])) return customer_invoice_modify_lock_message();
    try {
        sales_refund_protect_invoice($conn, (int)$user_id, (int)$invoice['id']);
    } catch (Throwable $e) {
        return 'This invoice has a sales return / refund (or an exchange), so it cannot be edited or deleted.';
    }
    return '';
};
$recent_editable = function ($invoice) use ($recent_lock_reason) {
    return $recent_lock_reason($invoice) === '';
};
// Inventory & Sales and Fashion Retail do not need the Due column in Recent Invoices.
$recent_show_due = !in_array(project_package_company_type($conn, $user_id), ['Stock Product', 'Fashion house'], true);
$recent_widths = $recent_show_due
    ? ['18%', '11%', '18%', '10%', '10%', '9%', '8%', '16%']   // Action: Edit / Print / Delete on one line
    : ['20%', '12%', '20%', '11%', '11%', '0', '8%', '18%'];
// Bill No. as Invoice No. (Super Admin): a Bill No column in Recent 5 Invoices.
require_once '../includes/custom_doc_no_helper.php';
$recent_bill_col = custom_doc_no_enabled($conn, (int)$user_id);

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

// Create Invoice and Create Invoice (Cash Box) share the compact layout; Exchange keeps the
// full one (it has the returned products table as well).
$compact_invoice_layout = $invoice_cash_box_mode || !$exchange_invoice;
?>

<?php if($compact_invoice_layout){ ?>
<style>
    /* Compact page, so a whole sale (customer, products, payment) fits on the screen
       without scrolling. Customer Type, Name, Phone and Address share one row. */
    .cashbox-compact > .card-header{padding:.45rem 1rem}
    .cashbox-compact > .card-body{padding:.6rem 1rem}
    .cashbox-compact label{margin-bottom:.15rem;font-size:.92rem}
    .cashbox-compact hr{margin:.55rem 0}
    .cashbox-compact h5{margin-bottom:.35rem;font-size:1.05rem}
    .cashbox-compact .alert{padding:.4rem .75rem;margin-bottom:.5rem}
    .cashbox-compact #productTable{margin-bottom:.4rem}
    .cashbox-compact #productTable th,.cashbox-compact #productTable td{padding:.35rem .5rem;vertical-align:middle}
    .cashbox-compact #instant_address_div{margin-top:0 !important}
    .cashbox-compact #instant_address_div textarea{height:calc(2.25rem + 2px);min-height:calc(2.25rem + 2px);resize:vertical}
    .cashbox-compact textarea[name="notes"]{height:calc(2.25rem + 2px);min-height:calc(2.25rem + 2px);resize:vertical}
    .cashbox-compact .form-group{margin-bottom:.5rem}
    /* Customer row: no labels, each box says what goes in it. Previous Due keeps its name
       inside its box (left), the amount on the right. */
    .cashbox-compact .cashbox-customer-row > div > label{display:none}
    .cashbox-compact .cashbox-customer-row > #previous_due_div{position:relative}
    .cashbox-compact .cashbox-customer-row > #previous_due_div > label{display:block;position:absolute;left:calc(7.5px + .75rem);top:50%;transform:translateY(-50%);margin:0 !important;font-size:.8rem;font-weight:600;color:#6c757d;pointer-events:none;z-index:1}
    .cashbox-compact .cashbox-customer-row > #previous_due_div > input{text-align:right}
    /* Pay & Print first (left), Save Invoice after it (right). */
    .cashbox-compact .cashbox-bottom > .d-flex .btn-success{order:-1}
    .cashbox-compact .cashbox-due-hidden{display:none !important}
    /* Invoice charges (Discount, ...): each label beside its box, less space. */
    .cashbox-compact .col-md-3.mb-3{margin-bottom:.35rem !important;display:flex;align-items:center;gap:8px}
    .cashbox-compact .col-md-3.mb-3 > label{margin:0;white-space:nowrap}
    .cashbox-compact .col-md-3.mb-3 > .charge{height:calc(1.95rem + 2px);padding:.25rem .65rem;flex:1 1 auto;min-width:0}
    .cashbox-compact .cashbox-summary{row-gap:6px}
    .cashbox-compact .cashbox-summary .form-control{height:calc(1.95rem + 2px);padding:.25rem .65rem}
    /* "Products" and the barcode box on one line. */
    .cashbox-compact .cashbox-products-head{display:flex;flex-wrap:wrap;align-items:center;column-gap:16px}
    .cashbox-compact .cashbox-products-head h5{margin:0 0 .4rem}
    .cashbox-compact .cashbox-products-head > .d-flex{margin-bottom:.4rem !important}
    .cashbox-compact .cashbox-products-head .input-group{width:420px;max-width:100%}
    @media (min-width:768px){
        .cashbox-compact .cashbox-customer-row > [class*="col-md-"]{flex:0 0 25%;max-width:25%}
        /* Existing customer: the list and its "+ Add New Customer" button take two columns. */
        .cashbox-compact .cashbox-customer-row > #existing_customer_div{flex:0 0 33.333%;max-width:33.333%}
    }
    /* Summary in the middle; Notes and the buttons to its right. */
    @media (min-width:992px){
        .cashbox-compact .cashbox-bottom{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,2fr) minmax(0,1fr);column-gap:24px;align-items:start}
        .cashbox-compact .cashbox-bottom > .row{grid-column:2;grid-row:1 / span 2;margin:0}
        .cashbox-compact .cashbox-bottom > .row > .cashbox-summary{flex:0 0 100%;max-width:100%;padding:0}
        .cashbox-compact .cashbox-bottom > br{display:none}
        .cashbox-compact .cashbox-bottom > .form-group{grid-column:3;grid-row:1}
        .cashbox-compact .cashbox-bottom > .d-flex{grid-column:3;grid-row:2;flex-direction:row !important;flex-wrap:wrap;gap:8px}
        .cashbox-compact .cashbox-bottom > .d-flex .btn{margin:0 !important;flex:1 1 0;padding:.45rem .5rem;font-size:1.05rem;white-space:nowrap}
        .cashbox-compact .cashbox-bottom > .row.mt-3{grid-column:1 / -1;grid-row:auto}
        .cashbox-compact .cashbox-bottom textarea[name="notes"]{height:calc(3.4rem + 2px)}
    }
</style>
<?php } ?>

<div class="card<?= $compact_invoice_layout ? ' cashbox-compact' : '' ?>">

    <div class="card-header">

        <h3 class="card-title">

            <i class="fas fa-<?= $exchange_invoice ? 'exchange-alt' : 'file-invoice'; ?> mr-2"></i>

            <?= $exchange_invoice ? 'Exchange' : ($invoice_cash_box_mode ? 'Create Invoice(CB)' : 'Create Invoice'); ?>

        </h3>

    </div>

    <div class="card-body">

        <?php if(isset($_GET['success'])){ ?>
            <div class="alert alert-success" id="invoiceSuccessAlert">
                Sales voucher saved successfully.
            </div>
            <?php unset($_SESSION['error']); ?>
            <script>
                document.addEventListener('DOMContentLoaded', function(){
                    const url = new URL(window.location.href);
                    url.searchParams.delete('success');
                    window.history.replaceState({}, document.title, url.pathname + url.search + url.hash);

                    window.setTimeout(function(){
                        const alert = document.getElementById('invoiceSuccessAlert');
                        if(!alert){
                            return;
                        }

                        alert.style.transition = 'opacity 0.3s ease';
                        alert.style.opacity = '0';
                        window.setTimeout(function(){ alert.remove(); }, 300);
                    }, 3000);
                });
            </script>
        <?php } ?>

        <?php if(!empty($_SESSION['error'])){ ?>
            <div class="alert alert-danger">
                <?= htmlspecialchars($_SESSION['error']); ?>
            </div>
            <?php unset($_SESSION['error']); ?>
        <?php } ?>

        <?php if($exchange_error !== ''){ ?>
            <div class="alert alert-danger">
                <?= htmlspecialchars($exchange_error); ?>
            </div>
        <?php } ?>

        <?php if($invoice_route_sheet){ ?>
        <div class="alert alert-info d-flex flex-wrap align-items-center py-2" style="gap:.5rem">
            <span><i class="fas fa-truck mr-1"></i>Invoice for Distribution Sheet <strong><?= htmlspecialchars($invoice_route_sheet['sheet_no']); ?></strong> — SR: <?= htmlspecialchars((string)$invoice_route_sheet['sr_name']); ?><?= trim((string)$invoice_route_sheet['route_name']) !== '' ? ' — Route: ' . htmlspecialchars($invoice_route_sheet['route_name']) : ''; ?>. A line at price 0 is a free item.</span>
            <a class="btn btn-sm btn-light ml-auto" href="route_sheet.php?id=<?= (int)$invoice_route_sheet['id']; ?>"><i class="fas fa-arrow-left mr-1"></i>Back to sheet</a>
        </div>
        <?php } ?>
        <form
            method="post"
            action="save_invoice.php">
            <?php if($invoice_route_sheet){ ?><input type="hidden" name="route_sheet_id" value="<?= (int)$invoice_route_sheet['id']; ?>"><?php } ?>

            <!-- Customer Section -->

            <div class="row<?= $compact_invoice_layout ? ' cashbox-customer-row' : '' ?>">

                <div class="col-md-<?= $table_system_is_enabled ? '6' : '4' ?>">

                    <label>

                        Customer Type

                    </label>

                    <select
                        id="customer_type"
                        class="form-control">

                        <option value="existing" <?= $default_customer_type === 'existing' ? 'selected' : '' ?>>

                            Existing Customer

                        </option>

                        <option value="instant" <?= $default_customer_type === 'instant' ? 'selected' : '' ?>>

                            Instant Customer

                        </option>

                    </select>

                </div>

                <div
                    class="col-md-4"
                    id="existing_customer_div"
                    style="display:none;">

                    <label>

                        Customer

                    </label>

                    <?php // "+ Add New Customer" right of the list: the new customer is added and chosen here. ?>
                    <?php require_once '../includes/quick_add_helper.php'; $invoice_quick_customer = empty($exchange_invoice) ? quick_add_contact_button_html('customer') : ''; ?>
                    <div class="d-flex align-items-start"><div style="flex:1 1 0;min-width:0">
                    <select
                        name="customer_id"
                        class="form-control customer-select">

                        <option value="">

                            Select Customer

                        </option>

                        <?php $invoice_partner_map = partner_shop_contact_map($conn, (int)$user_id, 'customer'); ?>
                        <?php while($c=mysqli_fetch_assoc($customers)){ ?>
                            <?php
                            $customer_option_label = $c['customer_name'];
                            $normalized_customer_phone = preg_replace('/[^0-9]/', '', (string)($c['phone'] ?? ''));
                            if(str_starts_with($normalized_customer_phone, '8801')){
                                $normalized_customer_phone = '0' . substr($normalized_customer_phone, 3);
                            }
                            if($normalized_customer_phone !== ''){
                                $existing_customer_phones[] = $normalized_customer_phone;
                            }
                            if(!empty($c['phone'])){
                                $customer_option_label .= ' (Ph. ' . $c['phone'] . ')';
                            }
                            // A Partner Shop's customer record: marked, and its sales go to the Partner Ledger.
                            $option_partner = $invoice_partner_map[(int)$c['id']] ?? null;
                            if($option_partner){
                                $customer_option_label .= ' (Partner)';
                            }
                            ?>

                            <option
                                value="<?= $c['id']; ?>"
                                <?php if($option_partner){ ?>data-partner-name="<?= htmlspecialchars($option_partner['name']); ?>" data-partner-url="<?= htmlspecialchars($option_partner['url']); ?>"<?php } ?>
                                <?= $pay_customer_id === (int)$c['id'] ? 'selected' : ''; ?>
                                data-customer-balance="<?= number_format(customer_signed_balance_total($conn, $user_id, (int)$c['id']), 2, '.', ''); ?>"
                                data-customer-previous-due="<?= number_format(customer_previous_due_total($conn, $user_id, (int)$c['id']), 2, '.', ''); ?>">

                                <?= htmlspecialchars($customer_option_label); ?>

                            </option>

                        <?php } ?>

                    </select>
                    </div><?= $invoice_quick_customer; ?></div>
                    <?= partner_shop_choice_note_html('partner_customer_note'); ?>
                    <?= partner_shop_choice_note_script('select.customer-select', 'partner_customer_note', 'sale'); ?>

                </div>

                <div
                    class="col-md-4"
                    id="previous_due_div"
                    style="display:none;">

                    <label id="customer_balance_label">

                        Previous Due

                    </label>

                    <input
                        type="text"
                        id="previous_due_display"
                        class="form-control"
                        value="BDT 0.00"
                        readonly>

                </div>

<div
    class="col-md-4"
    id="instant_customer_div">

    <label>
        Instant Customer Name
    </label>

    <input
        type="text"
        name="customer_name"
        class="form-control"
        placeholder="Instant Customer Name"
        minlength="2"
        pattern=".*[A-Za-z].*">

</div>

<div
    class="col-md-4"
    id="instant_phone_div">

    <label>
        Phone Number
    </label>

    <input
        type="text"
        name="customer_phone"
        class="form-control"
        placeholder="Phone Number"
        inputmode="numeric">

</div>

<?php if(!$restaurant_catalog_enabled){ ?><div
    class="col-md-4 mt-3"
    id="instant_address_div">

    <label>
        Address
    </label>

    <textarea
        name="customer_address"
        class="form-control"
        placeholder="Address"
        rows="2"></textarea>

</div><?php } ?>

            </div>

            <hr>

            <?php if($exchange_invoice){ ?>

            <!-- Exchange: products coming back -->

            <input type="hidden" name="exchange_invoice_id" value="<?= (int)$exchange_invoice['id']; ?>">

            <h5>
                Return from <?= htmlspecialchars($exchange_invoice['invoice_no']); ?>
                <small class="text-muted">(<?= htmlspecialchars(app_date($exchange_invoice['invoice_date'])); ?>,
                <?= htmlspecialchars($exchange_invoice['customer_name'] ?: 'Instant Customer'); ?><?= !empty($exchange_invoice['customer_code']) ? ' (ID: ' . htmlspecialchars($exchange_invoice['customer_code']) . ')' : ''; ?>)</small>
            </h5>

            <div class="table-responsive">
            <table class="table table-bordered" id="exchangeReturnTable">
                <thead>
                <tr>
                    <th>Product</th>
                    <th class="text-right">Sold</th>
                    <th class="text-right">Returned</th>
                    <th class="text-right">Refund / Unit</th>
                    <th style="width:120px">Return Qty</th>
                    <th style="width:170px">Condition</th>
                    <th class="text-right" style="width:130px">Total</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach($exchange_lines as $line){ ?>
                    <tr class="exchange-line" data-price="<?= htmlspecialchars(number_format($line['refund_unit_price'], 2, '.', '')); ?>">
                        <td><?= htmlspecialchars(sales_return_line_label($line)); ?></td>
                        <td class="text-right"><?= (int)$line['sold_qty']; ?></td>
                        <td class="text-right"><?= (int)$line['returned_qty']; ?></td>
                        <td class="text-right"><?= number_format($line['refund_unit_price'], 2); ?></td>
                        <td>
                            <input type="number" name="ex_return_qty[<?= (int)$line['id']; ?>]" class="form-control exchange-qty"
                                   min="0" max="<?= (int)$line['returnable_qty']; ?>" step="1" value="0"
                                   <?= (int)$line['returnable_qty'] <= 0 ? 'readonly' : ''; ?>>
                            <small class="text-muted">Max <?= (int)$line['returnable_qty']; ?></small>
                        </td>
                        <td>
                            <select name="ex_item_condition[<?= (int)$line['id']; ?>]" class="form-control">
                                <option value="restock">Back to stock</option>
                                <option value="damaged">Damaged</option>
                            </select>
                        </td>
                        <td class="text-right exchange-line-total">0.00</td>
                    </tr>
                <?php } ?>
                </tbody>
                <tfoot>
                <tr>
                    <th colspan="6" class="text-right">Exchange Credit</th>
                    <th class="text-right" id="exchange_credit_display">0.00</th>
                </tr>
                </tfoot>
            </table>
            </div>

            <div class="row">
                <?php if((int)$exchange_invoice['customer_id'] > 0){ ?>
                <div class="col-md-4">
                    <label>If the new products cost less</label>
                    <select name="exchange_leftover" id="exchange_leftover" class="form-control">
                        <option value="cash">Refund the rest in cash</option>
                        <option value="account">Keep on account (due first, then advance)</option>
                    </select>
                </div>
                <?php } ?>
                <div class="col-md-8">
                    <label>Note / Reason</label>
                    <input type="text" name="ex_note" class="form-control" maxlength="500">
                </div>
            </div>

            <hr>

            <?php } ?>

            <!-- Product Table -->

            <?php if($compact_invoice_layout){ ?><div class="cashbox-products-head"><?php }else{ // Compact layout: no "Products" heading, the barcode box starts the section. ?>
            <h5>

                <?= $exchange_invoice ? 'New Products' : 'Products'; ?>

            </h5><?php } ?>

            <style>
                /* Columns keep a usable width however many invoice charge columns there are;
                   when they do not fit, the table scrolls sideways instead of squeezing them. */
                #productTable th:first-child{min-width:240px}
                /* A long product name does not widen its column: the picked name is cut with "…". */
                #productTable td:has(> select.product){max-width:0}
                #productTable td:has(> select.product) .select2-container{width:100%!important;max-width:100%}
                #productTable .product-charge-column{min-width:120px}
                #productTable .form-control.stock,
                #productTable .form-control.price,
                #productTable .form-control.item-charge,
                #productTable .form-control.qty,
                #productTable .form-control.line_total{min-width:100px}
                .variant-choice-list{min-width:150px}
                .variant-choice{display:flex;align-items:center;gap:7px;margin:0;padding:6px 8px;border:1px solid #ced4da;border-radius:4px;background:#fff;cursor:pointer;font-weight:400}
                .variant-choice:hover{border-color:#78a8f8;background:#f4f8ff}
                .variant-choice-input{width:15px;height:15px;margin:0;accent-color:#0d6efd}
                .variant-choice-input:checked+span{font-weight:700;color:#0d6efd}
            </style>

            <?php // PO No. (optional) right of Scan barcode; printed under Phone when filled. ?>
            <?php require_once '../includes/invoice_po_helper.php'; ?>
            <?php
            // PO No. (and, with "Use customized Bill No." Active, Bill No.) right of Scan barcode, on its line.
            require_once '../includes/custom_doc_no_helper.php';
            $invoice_no_boxes = invoice_po_name_input_html() . invoice_po_input_html() . (custom_doc_no_enabled($conn, (int)$user_id) ? custom_doc_no_input_html('Bill No.', 'bill_no', custom_doc_no_auto_bill($conn, (int)$user_id), 45) : '');
            ?>
            <?= $barcode_scan_enabled ? barcode_scan_input_html($invoice_no_boxes) : '<div class="d-flex flex-wrap align-items-center mb-2">' . $invoice_no_boxes . '</div>'; ?>
            <?php if($compact_invoice_layout){ ?></div><?php } ?>

            <div class="table-responsive">

            <table
                class="table table-bordered"
                id="productTable">

                <thead>

                <tr>

                    <?php // Sale by Model (Invoice Settings): a Model box left of Product narrows the Product list. ?>
                    <?php $sale_by_model_on = sale_by_model_enabled($conn, (int)$user_id); $sale_by_model_map = $sale_by_model_on ? sale_by_model_map($conn, (int)$user_id) : []; ?>
                    <?= $sale_by_model_on ? sale_by_model_th() : ''; ?>

                    <th width="30%">

                        Product<?= $barcode_scan_enabled ? quick_add_product_button_html() : ''; ?>

                    </th>

                    <th class="variant-column d-none">Variant</th>

                    <th class="stock-column">

                        Stock

                    </th>

                    <th>

                        Price

                    </th>

                    <?php foreach($product_charges as $product_charge){ ?>
                    <th class="product-charge-column">
                        <?= htmlspecialchars($product_charge['charge_name']); ?>
                        <small class="text-muted">(<?= $product_charge['charge_type'] === 'less' ? '-' : '+'; ?><?= $product_charge['charge_value_type'] === 'percent' ? '%' : ''; ?>)</small>
                    </th>
                    <?php } ?>

                    <th>

                        Qty

                    </th>

                    <th>

                        Total

                    </th>

                    <th>

                        Action

                    </th>

                </tr>

                </thead>

                <tbody>

                <tr>

                    <?= $sale_by_model_on ? sale_by_model_td($sale_by_model_map) : ''; ?>

                    <td>

                        <select
                            name="product_id[]"
                            class="form-control product">

                            <option value="">

                                Select Product

                            </option>

                            <?php
                            mysqli_data_seek($products,0);

                            while($p=mysqli_fetch_assoc($products)){
                            ?>

                            <option
                                value="<?= $p['id']; ?>">

                                <?= htmlspecialchars(product_option_label($p['product_name'], $p['sku'] ?? '', true, $p['sub_category'] ?? '')); ?>

                            </option>

                            <?php } ?>

                        </select>
                        <?= invoice_warranty_fields_html(); ?>

                    </td>

                    <td class="variant-column d-none">
                        <select name="variant_name[]" class="product-variant d-none"><option value="">No variant</option></select>
                        <div class="variant-choice-list"></div>
                    </td>

                    <td class="stock-column">

                        <?php // The "Bring from Partner Shop" button beside Stock was removed (user, 2027-01-01):
                        // products are brought on the Partner Ledger (Bring Product). ?>
                        <input
                            type="text"
                            class="form-control stock"
                            readonly>

                    </td>

                    <td>

                        <input
                            type="number"
                            step="0.01"
                            name="price[]"
                            class="form-control price">

                    </td>

                    <?php foreach($product_charges as $product_charge_id => $product_charge){ ?>
                    <td class="product-charge-column">
                        <input
                            type="number"
                            step="0.01"
                            min="0"
                            <?= $product_charge['charge_value_type'] === 'percent' ? 'max="100"' : ''; ?>
                            name="item_charge[<?= (int)$product_charge_id; ?>][]"
                            value="<?= htmlspecialchars(number_format((float)$product_charge['default_value'], 2, '.', '')); ?>"
                            data-default="<?= htmlspecialchars(number_format((float)$product_charge['default_value'], 2, '.', '')); ?>"
                            data-charge-type="<?= htmlspecialchars($product_charge['charge_type']); ?>"
                            data-value-type="<?= htmlspecialchars($product_charge['charge_value_type']); ?>"
                            class="form-control item-charge"
                            placeholder="<?= $product_charge['charge_value_type'] === 'percent' ? '%' : 'Amount'; ?>">
                    </td>
                    <?php } ?>

                    <td>

                        <input
                            type="number"
                            step="1"
                            name="qty[]"
                            value="1"
                            class="form-control qty">

                    </td>

                    <td>

                        <input
                            type="number"
                            step="0.01"
                            name="line_total[]"
                            class="form-control line_total"
                            readonly>

                    </td>

                    <td>

                        <button
                            type="button"
                            class="btn btn-danger removeRow">

                            X

                        </button>

                    </td>

                </tr>

                </tbody>

            </table>

            </div>

            <button
                type="button"
                id="addRow"
                class="btn btn-success">

                <i class="fas fa-plus"></i>

                Add Product

            </button>

            <hr>

            <!-- Charges -->

            <div class="row">

                <?php while($charge=mysqli_fetch_assoc($charges)){ ?>

                    <div class="col-md-3 mb-3">

                        <label>

                            <?= htmlspecialchars($charge['charge_name']); ?>

                        </label>

                        <input
                            type="hidden"
                            name="charge_id[]"
                            value="<?= $charge['id']; ?>">

                        <input
                            type="hidden"
                            class="charge_type"
                            value="<?= $charge['charge_type']; ?>">

                        <input
                            type="hidden"
                            class="charge_value_type"
                            value="<?= htmlspecialchars($charge['charge_value_type'] ?? 'fixed'); ?>">

                        <input
                            type="number"
                            step="0.01"
                            value="<?= ($charge['charge_value_type'] ?? 'fixed') === 'percent' ? number_format((float)($charge['default_value'] ?? 0), 2, '.', '') : '0'; ?>"
                            name="charge_amount[]"
                            class="form-control charge"
                            placeholder="<?= ($charge['charge_value_type'] ?? 'fixed') === 'percent' ? '%' : 'Amount'; ?>">

                    </div>

                <?php } ?>

            </div>

            <hr>

            <!-- Summary -->
            <?php
            // Compact layout: Grand Total, Paid / Receive Amount, Due / Return Amount and Receive To
            // Wallet one under another in a single centred column, each label to the left of its box.
            $cash_box_row = $compact_invoice_layout && !$table_system_is_enabled;
            $summary_col = $table_system_is_enabled ? '6' : '4';
            ?>
            <?php if($cash_box_row){ ?>
            <style>
                /* Two columns: labels on the left, boxes on the right. Warnings, the Multi-wallet
                   panel and the cheque details use the full width under them. */
                .cashbox-summary{display:grid;grid-template-columns:160px minmax(0,1fr);column-gap:12px;row-gap:10px;align-items:center}
                .cashbox-summary label{margin:0 !important}
                .cashbox-summary > div,.cashbox-summary .cashbox-wallet > div{grid-column:1 / -1}
                .cashbox-summary .cashbox-wallet{display:contents}
                @media (max-width:575.98px){.cashbox-summary{grid-template-columns:120px minmax(0,1fr)}}
            </style>
            <?php } ?>

            <?php // Compact layout: Notes and the Save / Pay & Print buttons sit to the right of the summary. ?>
            <?php if($cash_box_row){ ?><div class="cashbox-bottom"><?php } ?>

            <div class="row<?= $cash_box_row ? ' justify-content-center' : '' ?>">

                <div class="<?= $cash_box_row ? 'col-md-8 col-lg-6 cashbox-summary' : 'col-md-' . $summary_col ?>">

                    <label>

                        Grand Total

                    </label>

                    <input
                        type="number"
                        step="0.01"
                        id="grand_total"
                        name="grand_total"
                        class="form-control"
                        readonly>

                <?php if(!$cash_box_row){ ?>
                </div>

                <div class="col-md-<?= $summary_col ?>">
                <?php } ?>

    <?php if($invoice_cash_box_mode){ ?>
    <?php // Cash Box: the cash handed over; Paid is worked out from it and sent hidden. ?>
    <label for="cash_received"<?= $cash_box_row ? ' class="mt-2"' : '' ?>>
        Receive Amount
    </label>

    <input
        type="number"
        step="0.01"
        min="0"
        name="cash_received"
        id="cash_received"
        class="form-control"
        placeholder="Cash received">

    <div id="cash_received_warning" class="text-danger small mt-1" style="display:none;">
        Receive Amount is less than the Grand Total.
    </div>

    <input type="hidden" name="paid_amount" id="paid_amount">

    <?php if($table_system_is_enabled){ ?>
    <label for="cash_return" class="mt-2">Return Amount</label>
    <input type="number" step="0.01" id="cash_return" class="form-control" readonly>
    <?php } ?>
    <?php }else{ ?>
    <label>
        Paid Amount
    </label>

    <input
        type="number"
        step="0.01"
        min="0"
        name="paid_amount"
        id="paid_amount"
        value="0.00"
        class="form-control">
    <?php } ?>

    <input
        type="hidden"
        name="payment_status"
        id="payment_status">

    <div
        id="paid_amount_warning"
        class="text-danger small mt-2"
        style="display:none;">
        <?= $invoice_cash_box_mode ? 'For instant customers, the Receive Amount must cover the Grand Total.' : 'For instant customers, the Paid Amount must be equal to the Grand Total.'; ?>
    </div>

    <?php if($cash_box_row && $invoice_cash_box_mode){ ?>
    <label for="cash_return" class="mt-2">Return Amount</label>

    <input
        type="number"
        step="0.01"
        id="cash_return"
        class="form-control"
        readonly>

    <input type="hidden" id="due_amount" name="due_amount">
    <span id="due_amount_label" class="d-none"></span>
    <?php }elseif($cash_box_row){ ?>
    <label for="due_amount"><span id="due_amount_label">Due Amount</span></label>

    <input
        type="number"
        step="0.01"
        id="due_amount"
        name="due_amount"
        class="form-control"
        readonly>
    <?php } ?>

    <?php if(!$restaurant_invoice_reference_enabled){ ?><div class="<?= $cash_box_row ? 'cashbox-wallet' : 'mt-2' ?>">

        <label>

            Receive To Wallet

        </label>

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
                <?= $wallet['is_system']==1 ? 'selected' : ''; ?>>

                <?= htmlspecialchars($wallet['wallet_name']); ?>

            </option>

            <?php } ?>

            <?php // Exchange refunds come from one wallet, so the split is not offered there. ?>
            <?= !$exchange_invoice ? multi_wallet_option_html($conn, $user_id) : ''; ?>

        </select>

        <?= !$exchange_invoice ? multi_wallet_panel_html($conn, $user_id, 'receive_wallet_id', '#paid_amount') : ''; ?>
        <?php // Cheque Payment: cheque number, date and bank (shown when that wallet is chosen). ?>
        <?= !$exchange_invoice ? cheque_fields_html($conn, $user_id, 'receive_wallet_id') : ''; ?>

    </div><?php } ?>

</div>

                <?php if($cash_box_row){ ?><?php // Due / Return Amount is already in the column above. ?><?php }elseif(!$table_system_is_enabled){ ?><div class="col-md-4">

                    <label>

                        <span id="due_amount_label">Due Amount</span>

                    </label>

                    <input
                        type="number"
                        step="0.01"
                        id="due_amount"
                        name="due_amount"
                        class="form-control"
                        readonly>

                </div><?php }else{ ?><input type="hidden" id="due_amount" name="due_amount"><?php } ?>

            </div>

            <?php if($restaurant_invoice_reference_enabled){ ?><div class="row mt-3">
                <div class="col-md-6">
                    <label>Receive To Wallet</label>
                    <select name="receive_wallet_id" id="receive_wallet_id" class="form-control">
                        <?php mysqli_data_seek($wallets, 0); while($wallet=mysqli_fetch_assoc($wallets)){ ?>
                            <option value="<?= $wallet['id']; ?>" <?= $wallet['is_system']==1 ? 'selected' : ''; ?>><?= htmlspecialchars($wallet['wallet_name']); ?></option>
                        <?php } ?>
                        <?= !$exchange_invoice ? multi_wallet_option_html($conn, $user_id) : ''; ?>
                    </select>
                    <?= !$exchange_invoice ? multi_wallet_panel_html($conn, $user_id, 'receive_wallet_id', '#paid_amount') : ''; ?>
                    <?php // Cheque Payment: cheque number, date and bank (shown when that wallet is chosen). ?>
                    <?= !$exchange_invoice ? cheque_fields_html($conn, $user_id, 'receive_wallet_id') : ''; ?>
                </div>
                <div class="col-md-6">
                    <label>Ref.</label>
                    <?php if($restaurant_invoice_reference_type === 'table'){ ?><input type="hidden" name="staff_id" id="reference_staff_id" value=""><select name="restaurant_table_id" id="reference_table_id" class="form-control"><option value="">Search ref.</option><?php while($table=mysqli_fetch_assoc($reference_tables)){ ?><option value="<?=$table['id']?>" data-staff-id="<?=$table['staff_id']?>" <?= (int)$table['staff_id'] <= 0 ? 'disabled' : '' ?>><?=htmlspecialchars($table['table_name'])?></option><?php } ?></select><?php }else{ ?><select name="staff_id" id="reference_staff_id" class="form-control"><option value="">Search ref.</option><?php while($staff=mysqli_fetch_assoc($reference_staff)){ ?><option value="<?=$staff['id']?>"><?=htmlspecialchars($staff['name'])?><?= $staff['staff_code'] ? ' (' . htmlspecialchars($staff['staff_code']) . ')' : '' ?></option><?php } ?></select><?php } ?>
                </div>
            </div><?php } ?>

            <br>

            <div class="form-group">
                <label>Notes</label>
                <textarea name="notes" class="form-control"></textarea>
            </div>

<input
    type="hidden"
    id="action"
    value="<?= $exchange_invoice ? 'print' : 'save'; ?>">
            

<div class="d-flex flex-column flex-sm-row">

<?php if(!$exchange_invoice){ ?>
<button
    type="submit"
    name="action"
    value="save"
    class="btn btn-primary btn-lg mb-2 mb-sm-0" id="save-invoice-button" <?= $restaurant_invoice_reference_enabled ? 'disabled' : '' ?>
    onclick="$('#action').val('save');">

    <i class="fas fa-eye"></i>

    <?php // Preview first (assets/js/invoice_preview.js): Enter saves, Esc goes back to the form. ?>
    Preview &amp; Save

</button>
<?php } ?>

<?php if(!is_agent_user()){ ?>

<button
    type="submit"
    name="action"
    value="print"
    class="btn btn-success btn-lg <?= $exchange_invoice ? '' : 'ml-sm-2'; ?>" id="print-invoice-button" <?= $restaurant_invoice_reference_enabled ? 'disabled' : '' ?>
    onclick="$('#action').val('print');">

    <i class="fas fa-print"></i>

    Pay & Print

</button>
<?php } ?>

</div>

<?php if($cash_box_row){ ?></div><?php } ?>

<script>
// Compact layout: the Due Amount row shows only when there is a due (or an advance) to show.
// The page's own code fills #due_amount without events, so its value is checked a few times a second.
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

<div class="card" id="recent-invoices-card">
    <div class="card-header d-flex align-items-center">
        <h3 class="card-title"><i class="fas fa-history mr-2"></i>Recent 5 Invoices</h3><span id="recent-invoices-tools"></span><style>#recent-invoices-card > .card-header > .tt-filter{margin-left:auto}</style>
    </div>
    <div class="card-body table-responsive p-0">
        <?php // Column width (drag a heading's edge) and show / hide columns (icon above): assets/js/table_tools.js. ?>
        <table class="table table-bordered table-striped mb-0" id="recent-invoices-table" data-table-tools="#recent-invoices-tools">
            <thead>
                <tr><?php if ($recent_bill_col) { ?><th style="width:10%">Bill No</th><?php } ?><th style="width:<?= $recent_widths[0] ?>">Invoice No</th><th style="width:<?= $recent_widths[1] ?>">Date</th><th style="width:<?= $recent_widths[2] ?>">Customer</th><th style="width:<?= $recent_widths[3] ?>">Total</th><th style="width:<?= $recent_widths[4] ?>">Paid</th><?php if ($recent_show_due) { ?><th style="width:<?= $recent_widths[5] ?>">Due</th><?php } ?><th style="width:<?= $recent_widths[6] ?>">Status</th><th style="width:<?= $recent_widths[7] ?>">Action</th></tr>
            </thead>
            <tbody id="recent-invoices-body">
            <?php while ($recent = mysqli_fetch_assoc($recent_invoices)) {
                $recent_pending = ($recent['accounting_status'] ?? 'posted') === 'pending';
                $recent_status = $recent_pending ? 'Pending' : (($recent['payment_status'] ?? '') === 'paid' ? 'Paid' : (($recent['payment_status'] ?? '') === 'partial' ? 'Partial' : 'Due'));
                $recent_badge = $recent_pending ? 'secondary' : (($recent['payment_status'] ?? '') === 'paid' ? 'success' : (($recent['payment_status'] ?? '') === 'partial' ? 'warning' : 'danger'));
            ?>
                <tr data-invoice-id="<?= (int)$recent['id']; ?>">
                    <?php if ($recent_bill_col) { $recent_bill = custom_doc_no_bill_of($recent); ?><td><?= $recent_bill !== '' ? htmlspecialchars($recent_bill) : '<span class="text-muted">-</span>'; ?></td><?php } ?>
                    <td><?= htmlspecialchars($recent['invoice_no']); ?></td>
                    <td><?= htmlspecialchars(app_date($recent['invoice_date'])); ?></td>
                    <td><?= htmlspecialchars($recent['customer_name']); ?><?php if ((int)($recent['customer_id'] ?? 0) > 0 && trim((string)($recent['recent_customer_phone'] ?? '')) !== '') { ?><div class="small text-muted"><i class="fas fa-phone-alt mr-1"></i><?= htmlspecialchars(trim((string)$recent['recent_customer_phone'])); ?></div><?php } ?></td>
                    <td><?= number_format((float)$recent['total_amount'], 2); ?></td>
                    <td><?= number_format((float)$recent['paid_amount'], 2); ?></td>
                    <?php if ($recent_show_due) { ?><td><?= number_format((float)$recent['due_amount'], 2); ?></td><?php } ?>
                    <td><span class="badge badge-<?= $recent_badge; ?>"><?= $recent_status; ?></span></td>
                    <td class="text-nowrap">
                        <?php if ($recent_editable($recent)) { ?>
                        <a href="edit_invoice.php?id=<?= (int)$recent['id']; ?>" class="btn btn-warning btn-sm">Edit</a>
                        <?php } else { ?>
                        <a href="view_invoice.php?id=<?= (int)$recent['id']; ?>" class="btn btn-info btn-sm">View</a>
                        <?php } ?>
                        <?php if ($recent_pending && !is_agent_user()) { ?>
                            <a href="post_invoice.php?id=<?= (int)$recent['id']; ?>&reload_parent=create" target="invoicePrintWindow" class="btn btn-success btn-sm">Pay &amp; Print</a>
                        <?php } elseif (!$recent_pending) { ?>
                            <a href="print_invoice.php?id=<?= (int)$recent['id']; ?>" target="_blank" class="btn btn-success btn-sm">Print</a>
                        <?php } ?>
                        <?php $recent_lock = $recent_lock_reason($recent); if ($recent_lock === '') { // Delete (same rule as Edit); comes back here after. ?>
                            <a href="delete_invoice.php?id=<?= (int)$recent['id']; ?>&return=create" class="btn btn-danger btn-sm" onclick="return confirm('Are you sure you want to delete this invoice?');">Delete</a>
                        <?php } else { // Inactive: the reason shows when the pointer is on it. ?>
                            <span class="d-inline-block" tabindex="0" title="<?= htmlspecialchars($recent_lock); ?>" data-toggle="tooltip" style="cursor:not-allowed"><button type="button" class="btn btn-danger btn-sm" disabled style="pointer-events:none">Delete</button></span>
                        <?php } ?>
                    </td>
                </tr>
            <?php } ?>
            <?php if (mysqli_num_rows($recent_invoices) === 0) { ?><tr id="recent-invoices-empty"><td colspan="<?= ($recent_show_due ? 8 : 7) + ($recent_bill_col ? 1 : 0) ?>" class="text-center text-muted">No invoices created yet.</td></tr><?php } ?>
            </tbody>
        </table>
    </div>
</div>

<?php

$page_script = '

<script>

let paidAmountManuallyChanged = false;
// Paid Amount starts at 0.00 and stays as typed (it is not filled with the Grand Total);
// Cash Box works out Paid from the cash received.
const paidAmountAutoFill = ' . ($invoice_cash_box_mode ? 'true' : 'false') . ';
const existingCustomerPhones = ' . json_encode(array_values(array_unique($existing_customer_phones))) . ';

function normalizePhoneForCompare(phone){
    let normalized = String(phone || "").replace(/[^0-9]/g, "");

    if(normalized.startsWith("8801")){
        normalized = "0" + normalized.slice(3);
    }

    return normalized;
}

function hasValidHumanName(name){
    const value = $.trim(String(name || ""));

    if(value.length < 2){
        return false;
    }

    if(!/[A-Za-z]/.test(value)){
        return false;
    }

    if(/^\d+$/.test(value)){
        return false;
    }

    return /^[A-Za-z0-9 .,&()\'-]+$/.test(value);
}

function hasValidPhone(phone){
    const digits = String(phone || "").replace(/[^0-9]/g, "");
    return digits.length >= 11 && digits.length <= 14;
}

function hasValidEmail(email){
    const value = $.trim(String(email || ""));

    if(value === ""){
        return true;
    }

    return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);
}


$(document).ready(function(){

    initProductSelect($("#productTable"));
    initCustomerSupplierSelect($(document));
    $("select#reference_staff_id, select#reference_table_id").each(function(){
        $(this).select2({
            theme: "bootstrap4",
            width: "100%",
            placeholder: this.id === "reference_table_id" ? "Search table" : "Search staff",
            allowClear: true
        });
    });
    updateVariantColumnVisibility();

    /* Customer Type */

    $("#customer_type").change(function(){

paidAmountManuallyChanged = false;

if($(this).val()=="instant"){

    $("#existing_customer_div").hide();

    $(".customer-select").val("").trigger("change");

    $("#previous_due_div").hide();
    $("#customer_balance_label").text("Previous Due");
    $("#previous_due_display").val("BDT 0.00");
    $("#returnable_balance_display").text("");

    $("#instant_customer_div").show();

    $("#instant_phone_div").show();

    $("#instant_address_div").show();

}else{

    $("#existing_customer_div").show();

    updatePreviousDueDisplay();

    $("#instant_customer_div").hide();

    $("#instant_phone_div").hide();

    $("#instant_address_div").hide();

    $("input[name=\"customer_name\"]").val("");
    $("input[name=\"customer_phone\"]").val("");
    $("textarea[name=\"customer_address\"]").val("");

}

    });
    // Customer Type starts as on the last invoice: show its fields.
    if($("#customer_type").val() === "existing") $("#customer_type").trigger("change");

    $(document).on("change", ".customer-select", function(){
        paidAmountManuallyChanged = false;
        updatePreviousDueDisplay();
    });

    $("form[action=\"save_invoice.php\"]").on("submit", function(e){
        const currentAction = $("#action").val() || "save";
        // In an exchange the customer only pays what is left after the exchange credit.
        const grandTotal = Math.max(exchangePayableTotal(parseFloat($("#grand_total").val()) || 0), 0);
        let paidTotal = parseFloat($("#paid_amount").val()) || 0;
        const isInstantCustomer = $("#customer_type").val() === "instant";
        // Instant Customer pays in full on Pay & Print: Paid left at 0.00 is taken as the Grand Total.
        // Save Invoice (pending) keeps what was entered, even 0; Pay & Print on it later takes the full amount.
        if(isInstantCustomer && currentAction === "print" && !paidAmountAutoFill && !exchangeMode && paidTotal <= 0.009 && grandTotal > 0){
            paidTotal = grandTotal;
            $("#paid_amount").val(grandTotal.toFixed(2));
            calculateDue();
        }

        if(exchangeMode && exchangeCreditAmount() <= 0){
            alert("Enter the quantities to return.");
            e.preventDefault();
            return false;
        }

        if(paidTotal < 0){
            alert("Paid Amount cannot be negative.");
            e.preventDefault();
            return false;
        }

        if(isInstantCustomer && currentAction === "print" && Math.abs(paidTotal - grandTotal) > 0.01){
            alert("For instant customers, the Paid Amount must be equal to the Grand Total.");
            e.preventDefault();
            return false;
        }
        if(isInstantCustomer && currentAction !== "print" && paidTotal > grandTotal + 0.01){
            alert("Paid Amount cannot exceed the Grand Total.");
            e.preventDefault();
            return false;
        }

        if($("#customer_type").val() !== "instant"){
            return true;
        }

        const customerName = $.trim($("input[name=\"customer_name\"]").val());
        const customerPhone = $.trim($("input[name=\"customer_phone\"]").val());
        const customerAddress = $.trim($("textarea[name=\"customer_address\"]").val());
        const hasAnyCustomerData = customerName !== "" || customerPhone !== "" || customerAddress !== "";
        const normalizedPhone = normalizePhoneForCompare(customerPhone);

        if(!hasAnyCustomerData){
            return true;
        }

        // Member entry: the phone number alone is enough (an existing phone is that member).
        if(customerPhone === ""){
            alert("Member entry-r jonno Phone Number dite hobe. Na hole sob field blank rakhun.");
            e.preventDefault();
            return false;
        }

        if(customerName !== "" && !hasValidHumanName(customerName)){
            alert("Customer Name valid dite hobe. Only number diye name hobe na.");
            e.preventDefault();
            return false;
        }

        if(!hasValidPhone(customerPhone)){
            alert("Phone Number valid dite hobe. Minimum 11 digits lagbe.");
            e.preventDefault();
            return false;
        }

        const instantEmail = "";

        if(!hasValidEmail(instantEmail)){
            alert("Invalid email address.");
            e.preventDefault();
            return false;
        }

        return true;
    });

    function showInvoiceAjaxMessage(message, success){
        let alertBox = $("#invoiceAjaxMessage");
        if(!alertBox.length){
            alertBox = $("<div id=\"invoiceAjaxMessage\" role=\"alert\"></div>");
            $("form[action=\"save_invoice.php\"]").before(alertBox);
        }
        alertBox
            .removeClass("alert-success alert-danger")
            .addClass("alert " + (success ? "alert-success" : "alert-danger"))
            .text(message)
            .stop(true, true)
            .show();
        if(success){
            window.setTimeout(function(){ alertBox.fadeOut(250); }, 3500);
        }else if(alertBox[0].scrollIntoView){
            // The message sits above the form; bring it into view so a failed save is not silent.
            alertBox[0].scrollIntoView({behavior: "smooth", block: "center"});
        }
    }

    function resetInvoiceFormAfterAjax(){
        const form = $("form[action=\"save_invoice.php\"]");
        form[0].reset();
        $("#productTable tbody tr").slice(1).remove();
        const firstRow = $("#productTable tbody tr:first");
        firstRow.removeData("is-stock-product").removeData("has-variants");
        firstRow.find(".product").val("").trigger("change");
        firstRow.find(".product-variant")
            .html("<option value=\"\">No variant</option>")
            .val("")
            .prop("required", false)
            .removeClass("select2-hidden-accessible")
            .addClass("d-none");
        firstRow.find(".variant-choice-list").empty();
        firstRow.find(".stock,.price,.line_total").val("");
        firstRow.find(".qty").val(1);
        resetItemCharges(firstRow);
        $(".charge").val(0);
        $(".customer-select").val("").trigger("change");
        $("#customer_type").trigger("change");
        $("#reference_staff_id,#reference_table_id").val("").trigger("change");
        paidAmountManuallyChanged = false;
        $("#action").val("save");
        updateStockColumnVisibility();
        updateVariantColumnVisibility();
        calculateGrandTotal();
    }

    function prependRecentInvoice(invoice){
        if(!invoice) return;
        const body = $("#recent-invoices-body");
        body.find("#recent-invoices-empty").remove();
        const row = $("<tr>").attr("data-invoice-id", invoice.id);
        if (' . ($recent_bill_col ? 'true' : 'false') . ') $("<td>").text(invoice.bill_no || "-").appendTo(row);
        $("<td>").text(invoice.invoice_no).appendTo(row);
        $("<td>").text(invoice.invoice_date).appendTo(row);
        const customerCell = $("<td>").text(invoice.customer_name).appendTo(row);
        if (invoice.customer_phone) $("<div>").addClass("small text-muted").append($("<i>").addClass("fas fa-phone-alt mr-1")).append(document.createTextNode(invoice.customer_phone)).appendTo(customerCell);
        $("<td>").text(invoice.total_amount).appendTo(row);
        $("<td>").text(invoice.paid_amount).appendTo(row);
        if (' . ($recent_show_due ? 'true' : 'false') . ') $("<td>").text(invoice.due_amount).appendTo(row);
        $("<td>").append($("<span>").addClass("badge badge-" + invoice.badge).text(invoice.status)).appendTo(row);
        const actions = $("<td>").addClass("text-nowrap");
        // A new invoice is its customer\'s latest, so it can be edited by those who may change invoices.
        if (' . ($recent_can_edit ? 'true' : 'false') . ') $("<a>").attr("href", "edit_invoice.php?id=" + invoice.id).addClass("btn btn-warning btn-sm").text("Edit").appendTo(actions);
        else $("<a>").attr("href", "view_invoice.php?id=" + invoice.id).addClass("btn btn-info btn-sm").text("View").appendTo(actions);
        if(invoice.print_url){
            $("<a>").attr({href: invoice.print_url, target: "_blank"}).addClass("btn btn-success btn-sm ml-1").text(invoice.status === "Pending" ? "Pay & Print" : "Print").appendTo(actions);
        }
        if (' . ($recent_can_edit ? 'true' : 'false') . ') $("<a>").attr("href", "delete_invoice.php?id=" + invoice.id + "&return=create").addClass("btn btn-danger btn-sm ml-1").text("Delete").on("click", function(){ return confirm("Are you sure you want to delete this invoice?"); }).appendTo(actions);
        actions.appendTo(row);
        body.prepend(row);
        body.children("tr").slice(5).remove();
    }

    // Create Invoice(CB): Pay & Print opens no new tab; the invoice is printed from a hidden frame on
    // this page (the print dialog opens here) and the page is ready for the next sale.
    const inPagePrint = ' . json_encode($invoice_cash_box_mode) . ';
    function printInPage(url){
        let frame = document.getElementById("invoicePrintFrame");
        if(frame) frame.remove();
        frame = document.createElement("iframe");
        frame.id = "invoicePrintFrame";
        frame.setAttribute("aria-hidden", "true");
        frame.style.cssText = "position:fixed;right:0;bottom:0;width:1px;height:1px;border:0;opacity:0;pointer-events:none";
        frame.onload = function(){
            try{
                const w = frame.contentWindow;
                if(typeof w.preparePosPrintPage === "function") w.preparePosPrintPage();
                window.setTimeout(function(){ w.focus(); w.print(); }, 300);
            }catch(printError){
                window.open(url, "_blank");
            }
        };
        frame.src = url;
        document.body.appendChild(frame);
    }
    $("form[action=\"save_invoice.php\"]").on("submit.invoiceAjax", async function(e){
        if(e.isDefaultPrevented()) return;
        e.preventDefault();

        const form = this;
        const submitter = e.originalEvent && e.originalEvent.submitter ? e.originalEvent.submitter : null;
        const currentAction = submitter && submitter.value ? submitter.value : ($("#action").val() || "save");
        $("#action").val(currentAction);
        const buttons = $(form).find("button[type=\"submit\"]");
        const originalPhone = $.trim($(form).find("input[name=\"customer_phone\"]").val());
        let printWindow = null;

        if(currentAction === "print" && !inPagePrint){
            printWindow = window.open("about:blank", "invoicePrintWindow");
            if(printWindow){
                printWindow.document.write("<!doctype html><title>Preparing invoice...</title><p style=\"font-family:Arial;padding:24px\">Preparing invoice...</p>");
                printWindow.document.close();
            }
        }

        buttons.prop("disabled", true);
        const formData = new FormData(form);
        formData.set("action", currentAction);
        formData.set("ajax", "1");

        try{
            const response = await fetch("save_invoice.php", {
                method: "POST",
                body: formData,
                headers: {"X-Requested-With": "XMLHttpRequest"}
            });
            const raw = await response.text();
            let result;
            try{ result = JSON.parse(raw); }catch(parseError){ throw new Error("Invalid server response. Please try again."); }
            if(!response.ok || !result.ok) throw new Error(result.message || "Invoice could not be saved.");

            // Exchange: the slip opens for printing and this page moves to the new invoice.
            if(exchangeMode){
                if(result.print_url){
                    if(printWindow && !printWindow.closed){
                        printWindow.location.replace(result.print_url);
                    }else{
                        window.open(result.print_url, "_blank");
                    }
                }
                window.location.href = "view_invoice.php?id=" + result.invoice_id;
                return;
            }

            const normalizedPhone = normalizePhoneForCompare(originalPhone);
            if(normalizedPhone && !existingCustomerPhones.includes(normalizedPhone)) existingCustomerPhones.push(normalizedPhone);
            prependRecentInvoice(result.invoice);
            resetInvoiceFormAfterAjax();
            // The Bill No. box shows the next Bill No. (the one just used is taken).
            if(typeof result.next_bill_no === "string") $("input[name=\"bill_no\"]").val(result.next_bill_no).prop("defaultValue", result.next_bill_no);
            showInvoiceAjaxMessage(result.message + " Invoice: " + result.invoice_no, true);
            // Sold to a Partner Shop: the invoice is on its Partner Ledger (not in the Invoice List).
            if(result.partner){
                const partnerBox = $("#invoiceAjaxMessage");
                partnerBox.stop(true, true).show().append(
                    $("<span>").text(" Added to the Partner Ledger of " + result.partner.name + ". "),
                    $("<a class=\"btn btn-sm btn-light text-success font-weight-bold ml-1\" target=\"_blank\">").attr("href", result.partner.url).html("<i class=\"fas fa-book mr-1\"></i>Open Ledger")
                );
                window.setTimeout(function(){ partnerBox.fadeOut(250); }, 9000);
            }

            if(currentAction === "print" && result.print_url && inPagePrint){
                printInPage(result.print_url);
            }else if(currentAction === "print" && result.print_url){
                if(printWindow && !printWindow.closed){
                    printWindow.location.replace(result.print_url);
                }else{
                    window.open(result.print_url, "_blank");
                }
            }
        }catch(error){
            if(printWindow && !printWindow.closed) printWindow.close();
            showInvoiceAjaxMessage(error.message || "Invoice could not be saved.", false);
        }finally{
            const reference = document.getElementById("reference_table_id") || document.getElementById("reference_staff_id");
            buttons.prop("disabled", reference ? !reference.value : false);
        }
    });

    let invoiceVariantSequence = 0;
    function renderVariantChoices(row, variants, variantStock){
        const list = row.find(".variant-choice-list").empty();
        const select = row.find(".product-variant");
        const group = "invoice_variant_" + (++invoiceVariantSequence);
        variantStock = variantStock || {};
        row.data("variant-stock", variantStock);
        variants.forEach(function(name){
            // A variant with no stock is not offered for sale (unless Sell at Zero Stock is on).
            if(!row.data("negative-ok") && Object.prototype.hasOwnProperty.call(variantStock, name) && (parseFloat(variantStock[name]) || 0) <= 0) return;
            const id = group + "_" + invoiceVariantSequence + "_" + name.replace(/[^a-z0-9]/gi, "_");
            const label = $("<label>").addClass("variant-choice mb-1").attr("for", id);
            const input = $("<input>", {type:"checkbox", id:id, value:name}).addClass("variant-choice-input");
            input.on("change", function(){
                if(this.checked) list.find(".variant-choice-input").not(this).prop("checked", false);
                // A ticked variant hides the other variants of the line; unticking shows them all again.
                list.find(".variant-choice").removeClass("d-none");
                if(this.checked) list.find(".variant-choice").not(label).addClass("d-none");
                select.val(this.checked ? this.value : "").trigger("change");
            });
            label.append(input).append($("<span>").text(name));
            // Each variant shows its own stock next to its tick box.
            if(Object.prototype.hasOwnProperty.call(variantStock, name)){
                label.append($("<small>").addClass("text-muted ml-auto").text(parseFloat(variantStock[name]) || 0));
            }
            list.append(label);
        });
        // Only one variant in stock (offered): it is ticked at once.
        const offered = list.find(".variant-choice-input");
        if(offered.length === 1 && !select.val()) offered.prop("checked", true).trigger("change");
    }

    // Stock box of a line with variants and none ticked: the stock of all its variants.
    function variantLineTotalStock(row){
        if(row.data("is-stock-product") === false){
            return "Unlimited";
        }
        const variantStock = row.data("variant-stock") || {};
        let total = 0;
        Object.keys(variantStock).forEach(function(name){ total += parseFloat(variantStock[name]) || 0; });
        return total;
    }

    /* Product Change */

    $(document).on("change",".product",function(){

        let row = $(this).closest("tr");

        let product_id = $(this).val();

        // Clearing the product (the x in the box) empties the whole line and updates every total.
        if(!product_id){
            row.find(".product-variant")
                .html("<option value=\"\">No variant</option>")
                .prop("disabled", false)
                .prop("required", false)
                .addClass("d-none");
            row.find(".variant-choice-list").empty();
            row.removeData("has-variants");
            row.removeData("is-stock-product");
            row.find(".stock").val("").removeAttr("title");
            row.find(".price").val("");
            row.find(".qty").val(1);
            row.find(".line_total").val("");
            resetItemCharges(row);
            updateStockColumnVisibility();
            updateVariantColumnVisibility();
            calculateRow(row);
            return;
        }

        $.ajax({

    url: "get_product.php",

    type: "POST",

    data: {
        product_id: product_id
    },

    dataType: "json",

    success: function(res){

        // Ignore a late answer for a product that is no longer on this line (e.g. cleared with the x).
        if(res.success && String(row.find(".product").val() || "") === String(product_id)){

            row.find(".stock")
                .val(res.product.is_stock_product ? res.product.available_stock : "Unlimited")
                // Mouse on Stock: the Purchase Price of the product.
                .attr("title", "Purchase Price: BDT " + (parseFloat(res.product.purchase_price) || 0).toFixed(2));

            let variant = row.find(".product-variant");
            variant.html("");
            if((res.product.variants || []).length){
                variant.append("<option value=\"\">Select variant</option>");
                res.product.variants.forEach(function(name){ variant.append($("<option>").val(name).text(name)); });
                row.data("is-stock-product", !!res.product.is_stock_product);
                row.data("negative-ok", !!res.product.negative_stock_allowed);
                renderVariantChoices(row, res.product.variants, res.product.variant_stock);
                variant.prop("disabled", false).prop("required", false).addClass("d-none");
                // Until a variant is ticked, the Stock box shows the stock of all variants.
                row.find(".stock").val(variantLineTotalStock(row));
                row.data("has-variants", true);
            }else{
                variant.append("<option value=\"\">No variant</option>")
                    .prop("disabled", false)
                    .prop("required", false)
                    .addClass("d-none");
                row.find(".variant-choice-list").empty();
                row.data("has-variants", false);
            }

            row.data("is-stock-product", !!res.product.is_stock_product);
            updateStockColumnVisibility();
            updateVariantColumnVisibility();

            row.find(".price")
                .val(res.product.sale_price);

            calculateRow(row);

        }

    }

});

    });

    // The ticked variant shows its own stock; with none ticked, the stock of all variants.
    $(document).on("change", ".product-variant", function(){
        let row=$(this).closest("tr"), productId=row.find(".product").val(), variantName=$(this).val();
        if(!productId){ row.find(".stock").val(""); return; }
        if(!variantName){ row.find(".stock").val(row.data("has-variants") ? variantLineTotalStock(row) : "Select variant"); return; }
        $.ajax({url:"get_product.php",type:"POST",data:{product_id:productId,variant_name:variantName},dataType:"json",success:function(res){
            // Ignore a late answer when another variant (or none) is ticked by now.
            if(res.success && row.find(".product-variant").val() === variantName){ row.find(".stock").val(res.product.is_stock_product ? res.product.available_stock : "Unlimited"); }
        }});
    });

    /* Qty / Price Change */

    $(document).on(

        "keyup change",

        ".qty,.price,.item-charge",

        function(){

            let row = $(this).closest("tr");

            calculateRow(row);

        }

    );

    /* Charge Change */

    $(document).on(

        "keyup change",

        ".charge",
        

        function(){

            calculateGrandTotal();

        }

    );

    /* Paid Amount Change */

$(document).on(

    "keyup change",

    "#paid_amount",

    function(){

        paidAmountManuallyChanged = true;

        calculateDue();

    }

);


    /* Add Row */

    $("#addRow").click(function(){

        let row = $("#productTable tbody tr:first")
                    .clone();

        row.find(".select2-container").remove();

        row.find("input").val("");

        row.find(".qty").val(1);
        resetItemCharges(row);
        row.find(".product-variant")
            .html("<option value=\"\">No variant</option>")
            .prop("disabled", false)
            .prop("required", false)
            .addClass("d-none");
        row.find(".variant-choice-list").empty();
        row.removeData("is-stock-product");
        row.removeData("has-variants");

        row.find("select")
            .val("")
            .removeClass("select2-hidden-accessible")
            .removeAttr("data-select2-id tabindex aria-hidden");

        row.find("option").removeAttr("data-select2-id");

        $("#productTable tbody").append(row);

        initProductSelect(row);
        updateVariantColumnVisibility();

    });

    /* Remove Row */

    $(document).on(

        "click",

        ".removeRow",

        function(){

            if($("#productTable tbody tr").length > 1){

                $(this).closest("tr").remove();

                updateStockColumnVisibility();
                updateVariantColumnVisibility();
                calculateGrandTotal();

            }

        }

    );

    const payCustomerId = ' . (int)$pay_customer_id . ';

    if(payCustomerId > 0){
        $("#customer_type").val("existing").trigger("change");
        $(".customer-select").val(String(payCustomerId)).trigger("change");

        calculateGrandTotal();
        calculateDue();
    }

    // Exchange: the customer is the one on the returned invoice and cannot be changed here.
    if(exchangeMode){
        $("#customer_type").prop("disabled", true);
        $(".customer-select").prop("disabled", true);

        if(payCustomerId <= 0){
            $("#instant_customer_div, #instant_phone_div, #instant_address_div").hide();
        }

        $(document).on("input change", ".exchange-qty", function(){
            calculateGrandTotal();
        });

        $(document).on("change", "#exchange_leftover", function(){
            calculateGrandTotal();
        });

        calculateGrandTotal();
    }

});

const exchangeMode = ' . ($exchange_invoice ? 'true' : 'false') . ';

// Value of the products coming back in an exchange (0 outside an exchange).
function exchangeCreditAmount(){

    if(!exchangeMode){
        return 0;
    }

    let sum = 0;

    $(".exchange-line").each(function(){
        let input = $(this).find(".exchange-qty");
        let max = parseInt(input.attr("max"), 10) || 0;
        let qty = Math.max(0, Math.min(max, parseInt(input.val(), 10) || 0));
        let line = qty * (parseFloat($(this).data("price")) || 0);
        $(this).find(".exchange-line-total").text(line.toFixed(2));
        sum += line;
    });

    sum = Math.round(sum * 100) / 100;
    $("#exchange_credit_display").text(sum.toFixed(2));

    return sum;

}

// Credit left after this invoice that is paid back in cash.
function exchangeRefundAmount(grand){

    let left = Math.max(exchangeCreditAmount() - grand, 0);

    if(left <= 0 || $("#exchange_leftover").val() === "account"){
        return 0;
    }

    return Math.round(left * 100) / 100;

}

// What the customer still has to pay after the exchange credit (negative when credit stays on account).
function exchangePayableTotal(grand){

    if(!exchangeMode){
        return grand;
    }

    return grand - (exchangeCreditAmount() - exchangeRefundAmount(grand));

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

function updateStockColumnVisibility(){
    var selectedRows = $("#productTable tbody tr").filter(function(){
        return $(this).find(".product").val() !== "";
    });
    var hasStockProduct = selectedRows.toArray().some(function(row){
        return $(row).data("is-stock-product") === true;
    });

    // When every selected product is Non Stock, stock is not relevant to the sale.
    $("#productTable .stock-column").toggle(hasStockProduct || selectedRows.length === 0);
}

function updateVariantColumnVisibility(){
    var hasVariantProduct = $("#productTable tbody tr").toArray().some(function(row){
        return $(row).find(".product").val() !== "" && $(row).data("has-variants") === true;
    });

    $("#productTable .variant-column").toggleClass("d-none", !hasVariantProduct);
}

function initCustomerSupplierSelect(context){

    context.find(".customer-select").each(function(){

        if($(this).hasClass("select2-hidden-accessible")){
            return;
        }

        $(this).select2({
            theme: "bootstrap4",
            width: "100%",
            placeholder: "Select Customer",
            allowClear: true
        });

    });

}

function updatePreviousDueDisplay(){

    if($("#customer_type").val() !== "existing"){
        $("#previous_due_div").hide();
        $("#customer_balance_label").text("Previous Due");
        $("#previous_due_display").val("BDT 0.00");
        if(!paidAmountManuallyChanged && paidAmountAutoFill){
            $("#paid_amount").val((parseFloat($("#grand_total").val()) || 0).toFixed(2));
        }
        calculateDue();
        return;
    }

    let selectedOption = $(".customer-select option:selected");
    let customerBalance = parseFloat(selectedOption.data("customer-balance")) || 0;
    let outstandingAmount = customerBalance < 0 ? Math.abs(customerBalance) : 0;
    let previousDue = parseFloat(selectedOption.data("customer-previous-due")) || 0;

    if(customerBalance < 0){
        $("#customer_balance_label").text("Advance Amount"); // the customer paid over: Advance
        $("#previous_due_display").val("BDT " + outstandingAmount.toFixed(2));
        $("#previous_due_div").show();
    }else if(previousDue > 0){
        $("#customer_balance_label").text("Previous Due");
        $("#previous_due_display").val("BDT " + previousDue.toFixed(2));
        $("#previous_due_div").show();
    }else{
        $("#customer_balance_label").text("Previous Due");
        $("#previous_due_display").val("BDT 0.00");
        $("#previous_due_div").hide();
    }

    if(!paidAmountManuallyChanged && paidAmountAutoFill){
        let grand = parseFloat($("#grand_total").val()) || 0;
        $("#paid_amount").val(autoPaidAmountForCurrentSelection(grand).toFixed(2));
    }

    calculateDue();

}

function selectedCustomerBalanceAmount(){

    if($("#customer_type").val() !== "existing"){
        return 0;
    }

    let selectedOption = $(".customer-select option:selected");
    return parseFloat(selectedOption.data("customer-balance")) || 0;

}

function selectedCustomerPreviousDueAmount(){

    if($("#customer_type").val() !== "existing"){
        return 0;
    }

    let selectedOption = $(".customer-select option:selected");
    return parseFloat(selectedOption.data("customer-previous-due")) || 0;

}

function autoPaidAmountForCurrentSelection(grand){

    grand = parseFloat(grand) || 0;
    grand = Math.max(exchangePayableTotal(grand), 0);

    if($("#customer_type").val() !== "existing"){
        return grand;
    }

    let customerBalance = selectedCustomerBalanceAmount();
    let previousDue = selectedCustomerPreviousDueAmount();
    let outstandingAmount = customerBalance < 0 ? Math.abs(customerBalance) : 0;

    if(outstandingAmount > 0){
        return Math.max(grand - outstandingAmount, 0);
    }

    if(previousDue > 0){
        return grand + previousDue;
    }

    return grand;

}

/* Row Total */

// Product charges change the unit price (same rounding as save_invoice.php).
function chargedUnitPrice(row, price){

    let unit = price;

    row.find(".item-charge").each(function(){
        let value = parseFloat($(this).val()) || 0;
        if(value <= 0){
            return;
        }
        let perUnit = $(this).data("value-type") === "percent"
            ? Math.round(price * value) / 100
            : value;
        perUnit = Math.round(perUnit * 100) / 100;
        unit += $(this).data("charge-type") === "less" ? -perUnit : perUnit;
    });

    return Math.round(unit * 100) / 100;

}

function resetItemCharges(row){
    row.find(".item-charge").each(function(){
        $(this).val($(this).data("default"));
    });
}

function calculateRow(row){

    let price = parseFloat(
        row.find(".price").val()
    ) || 0;

    let qty = parseFloat(
        row.find(".qty").val()
    ) || 0;

    let total = chargedUnitPrice(row, price) * qty;

    row.find(".line_total")
       .val(total.toFixed(2));

    calculateGrandTotal();

}

/* Grand Total */

function calculateGrandTotal(){

    let subtotal = 0;

    $(".line_total").each(function(){

        subtotal += parseFloat(
            $(this).val()
        ) || 0;

    });

    let grand = subtotal;

    $(".charge").each(function(){

        let amount = parseFloat(
            $(this).val()
        ) || 0;

        let wrapper = $(this).closest(".col-md-3");

        let type = wrapper
                    .find(".charge_type")
                    .val();

        let valueType = wrapper
                    .find(".charge_value_type")
                    .val();

        let chargeAmount = valueType == "percent"
            ? (subtotal * amount / 100)
            : amount;

        if(type=="less"){

            grand -= chargeAmount;

        }else{

            grand += chargeAmount;

        }

    });

    $("#grand_total")
        .val(grand.toFixed(2));

    if(!paidAmountManuallyChanged && paidAmountAutoFill){
        $("#paid_amount")
            .val(autoPaidAmountForCurrentSelection(grand).toFixed(2));

    }

    calculateDue();

}

/* Due */

function calculateDue(){

    let grand = parseFloat(
        $("#grand_total").val()
    ) || 0;

    let paid = parseFloat(
        $("#paid_amount").val()
    ) || 0;

    // Exchange: the credit pays first; what is left of it is refunded or kept on account.
    let exchangeRefund = exchangeMode ? exchangeRefundAmount(grand) : 0;
    grand = exchangePayableTotal(grand);

    let customerBalance = selectedCustomerBalanceAmount();
    let isInstantCustomer = $("#customer_type").val() === "instant";
    let previousDueTotal = !isInstantCustomer
        ? Math.max(customerBalance, 0)
        : 0;
    let outstandingAmountTotal = !isInstantCustomer
        ? Math.abs(Math.min(customerBalance, 0))
        : 0;
    let finalCustomerBalance = customerBalance + grand - paid;
    let totalDue = isInstantCustomer
        ? Math.max(grand - paid, 0)
        : Math.max(finalCustomerBalance, 0);
    let outstandingPayable = !isInstantCustomer && finalCustomerBalance < -0.01
        ? Math.abs(finalCustomerBalance)
        : 0;
    let appliedOutstandingAmount = !isInstantCustomer && outstandingAmountTotal > 0
        ? Math.min(outstandingAmountTotal, Math.max(grand - Math.min(paid, grand), 0))
        : 0;

    if(isInstantCustomer){
        $("#due_amount_label").text("Due Amount");
        $("#due_amount").val((grand - paid).toFixed(2));
    }else if(outstandingPayable > 0.01){
        $("#due_amount_label").text("Advance Amount");
        $("#due_amount").val(outstandingPayable.toFixed(2));
    }else{
        $("#due_amount_label").text("Due Amount");
        $("#due_amount").val(totalDue.toFixed(2));
    }

    if(exchangeRefund > 0){
        $("#due_amount_label").text("Refund to Customer");
        $("#due_amount").val(exchangeRefund.toFixed(2));
    }

    // The Instant Customer note under Paid Amount is not shown (Paid starts at 0.00).
    $("#paid_amount_warning").hide();
    let status = "due";

    if(isInstantCustomer){
        if(Math.abs(grand - paid) <= 0.01){
            status = "paid";
        }else if(paid > 0){
            status = "partial";
        }
    }else if(outstandingPayable > 0.01 || totalDue <= 0.01){

        status = "paid";

    }else if(paid > 0 || appliedOutstandingAmount > 0){

        status = "partial";

    }

    $("#payment_status").val(status);

    if(paid > 0){

        $("#receive_wallet_id")
            .prop("required", true);

    }else{

        $("#receive_wallet_id")
            .prop("required", false);

    }

}

</script>

<script>
document.addEventListener("DOMContentLoaded", function(){
    const staff = document.getElementById("reference_staff_id");
    const table = document.getElementById("reference_table_id");
    const save = document.getElementById("save-invoice-button");
    const print = document.getElementById("print-invoice-button");
    const reference = table || staff;
    if(!reference) return;
    function syncTableStaff(){
        if(table && staff){ const selected = table.options[table.selectedIndex]; staff.value = selected && selected.dataset.staffId ? selected.dataset.staffId : ""; }
        if(save) save.disabled = !reference.value;
        if(print) print.disabled = !reference.value;
    }
    reference.addEventListener("change", syncTableStaff);
    if(window.jQuery && jQuery.fn.select2){ jQuery(reference).on("change", syncTableStaff); }
    syncTableStaff();
});
</script>

' . ($barcode_scan_enabled ? barcode_scan_script($barcode_lookup) . quick_add_product_script('#productTable') : '');
?>
<?= invoice_warranty_script($conn, (int)$user_id); ?>
<?php
// Sale with Any Branch (admin): a branch choice under each product.
require_once '../includes/sale_any_branch_helper.php';
if(!$exchange_invoice && sale_any_branch_enabled($conn, (int)$user_id)) $page_script = ($page_script ?? '') . sale_any_branch_script('#productTable', (int)selected_branch_id($conn, true));
?>
<?php if($invoice_route_sheet) $page_script = ($page_script ?? '') . '<script>jQuery.ajaxPrefilter(function(o){ if(String(o.url||"").indexOf("get_product.php") !== -1){ o.data = (o.data ? o.data + "&" : "") + "route_sheet_id=' . (int)$invoice_route_sheet['id'] . '"; } });</script>'; ?>
<?php if($invoice_quick_customer !== '') $page_script = ($page_script ?? '') . quick_add_contact_script('customer', 'select.customer-select', ['data-customer-balance' => '0.00', 'data-customer-previous-due' => '0.00']); ?>

<?php
if($invoice_cash_box_mode){
    $page_script .= <<<'CASHBOX'
<script>
// Cash Box: the cash received must cover the Grand Total (no partial payment here). Paid = the
// cash received, up to what is payable now (with any previous due); Return = the change left over.
// An empty Receive Amount keeps the normal full payment.
(function(){
    if(typeof calculateDue !== "function" || typeof autoPaidAmountForCurrentSelection !== "function") return;
    function cashBoxShort(){
        const raw = $.trim($("#cash_received").val());
        const grand = parseFloat($("#grand_total").val()) || 0;
        return raw !== "" && (parseFloat(raw) || 0) < grand - 0.009;
    }
    const baseCalculateDue = calculateDue;
    calculateDue = function(){
        const payable = autoPaidAmountForCurrentSelection(parseFloat($("#grand_total").val()) || 0);
        const raw = $.trim($("#cash_received").val());
        const received = Math.max(parseFloat(raw) || 0, 0);
        const paid = raw === "" ? payable : Math.min(Math.max(received, parseFloat($("#grand_total").val()) || 0), payable);
        $("#paid_amount").val(paid.toFixed(2));
        $("#cash_return").val((raw === "" ? 0 : Math.max(received - payable, 0)).toFixed(2));
        baseCalculateDue();
        $("#cash_received_warning").toggle(cashBoxShort());
    };
    $(document).on("input change", "#cash_received", function(){ calculateDue(); });
    $(function(){
        calculateDue();
        const form = document.querySelector("form[action=\"save_invoice.php\"]");
        // Runs before the page's own save handlers, so a short Receive Amount saves nothing.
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
CASHBOX;
}
// Quotation/Challan → Invoice: the quotation's customer, lines and charges filled in here.
$from_quotation_id = (int)($_GET['from_quotation'] ?? 0);
if($from_quotation_id > 0 && empty($exchange_invoice)){
    require_once '../includes/sales_document_helper.php';
    $from_quotation = sales_documents_enabled($conn, (int)$user_id) ? sales_document_get($conn, (int)$user_id, $from_quotation_id) : null;
    if($from_quotation && $from_quotation['doc_type'] === 'quotation') $page_script .= sales_document_invoice_prefill_script($from_quotation);
}
// Challan → Invoice: the challan's company and products (at their sale price); once saved, the
// invoice is linked to the challan, whose no is printed on the invoice as Ref.
$from_challan_id = (int)($_GET['from_challan'] ?? 0);
if($from_challan_id > 0 && empty($exchange_invoice)){
    require_once '../includes/sales_document_helper.php';
    $from_challan = sales_documents_enabled($conn, (int)$user_id) ? sales_document_get($conn, (int)$user_id, $from_challan_id) : null;
    // Not yet invoiced (or its invoice was deleted since): filled in. Already invoiced: a note says so.
    if($from_challan && $from_challan['doc_type'] === 'challan'){
        $from_challan_invoice = sales_document_live_invoice_id($conn, $from_challan);
        if($from_challan_invoice <= 0){
            $page_script .= sales_document_invoice_prefill_script($from_challan);
        }else{
            $page_script .= '<script>$(function(){ $("<div class=\"alert alert-warning py-2 mb-2\">").html(' . json_encode('Challan ' . htmlspecialchars((string)$from_challan['doc_no']) . ' already has an invoice: <a href="print_invoice.php?id=' . $from_challan_invoice . '" target="_blank">view it</a>.') . ').insertBefore($("#productTable").closest(".table-responsive").length ? $("#productTable").closest(".table-responsive") : $("#productTable")); });</script>';
        }
    }
}
if(!empty($sale_by_model_on)) $page_script .= sale_by_model_script('#productTable', $sale_by_model_map);
// Mouse on a line's Price: the product's last 3 sales.
require_once '../includes/product_price_history_helper.php';
$page_script .= product_price_history_script();
// Invoice preview before saving: the mouse kept on Pay & Print for 3 seconds, or Ctrl+P. The
// print page draws it from the form in its own print style (assets/js/invoice_preview.js).
$page_script = ($page_script ?? '') . '<script>window.INVOICE_PREVIEW=' . json_encode(['url' => app_path('sales/print_invoice.php')], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ';</script>'
    . '<script src="' . htmlspecialchars(app_path('assets/js/invoice_preview.js') . '?v=' . (int)@filemtime(dirname(__DIR__) . '/assets/js/invoice_preview.js')) . '"></script>';
// Keyboard: the page opens on the Customer box; Tab goes on, Esc goes back (assets/js/form_key_nav.js).
$page_script = ($page_script ?? '') . '<script src="' . htmlspecialchars(app_path('assets/js/form_key_nav.js') . '?v=' . (int)@filemtime(dirname(__DIR__) . '/assets/js/form_key_nav.js')) . '"></script><script>FormKeyNav(' . json_encode('#customer_type, .customer-select') . ');</script>';
require_once '../includes/footer.php';
?>
