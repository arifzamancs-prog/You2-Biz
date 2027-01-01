<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/invoice_posting_helper.php';
require_once '../includes/customer_due_allocation_helper.php';
require_once '../includes/branch_context_helper.php';
require_once '../includes/product_category_helper.php';
require_once '../includes/project_package_helper.php';
require_once '../includes/sales_return_helper.php';
require_once '../includes/paid_wallet_helper.php';
require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

$user_id = (int)$_SESSION['user_id'];
$restaurant_invoice_layout = restaurant_catalog_enabled($conn, $user_id);
// Inventory & Sales and Fashion Retail lists do not need Customer and Due columns.
$compact_invoice_layout = !$restaurant_invoice_layout && in_array(project_package_company_type($conn, $user_id), ['Stock Product', 'Fashion house'], true);
$show_customer_due_columns = !$restaurant_invoice_layout && !$compact_invoice_layout;
ensure_invoice_posting_columns($conn);
ensure_branch_accounting_columns($conn, $user_id);
$branch_scope = branch_scope_sql($conn, 'invoices');
$show_actions = !is_agent_user();
$agent_user_id = (int)($_SESSION['login_user_id'] ?? 0);
$date_from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date_from'] ?? '')) ? (string)$_GET['date_from'] : '';
$date_to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date_to'] ?? '')) ? (string)$_GET['date_to'] : '';
if($date_from !== '' && $date_to !== '' && $date_to < $date_from){
    $date_to = $date_from;
}
$date_scope = '';
if($date_from !== '') $date_scope .= " AND invoice_date>='" . $date_from . "'";
if($date_to !== '') $date_scope .= " AND invoice_date<='" . $date_to . "'";
// Invoice number search.
$invoice_search = substr(trim((string)($_GET['invoice_no'] ?? '')), 0, 100);
if($invoice_search !== ''){
    $invoice_like = addcslashes(mysqli_real_escape_string($conn, $invoice_search), '%_');
    $date_scope .= " AND invoice_no LIKE '%" . $invoice_like . "%'";
}
// Sales Return keeps its credit notes (REF-...) on the Sales Return page, not in the invoice list.
$return_module_list = sales_return_enabled($conn, (int)$user_id);
// E-shop invoices whose order was cancelled (money never received) show as Cancelled.
$cancelled_eshop_invoices = [];
try{
    $eshop_tables = mysqli_query($conn, "SHOW TABLES LIKE 'eshop_delivery'");
    if($eshop_tables && mysqli_num_rows($eshop_tables) > 0){
        $cancel_stmt = mysqli_prepare($conn, "SELECT o.invoice_id FROM eshop_orders o JOIN eshop_delivery d ON d.order_id=o.id WHERE o.company_id=? AND d.status='cancelled'");
        mysqli_stmt_bind_param($cancel_stmt, 'i', $user_id);
        mysqli_stmt_execute($cancel_stmt);
        foreach(mysqli_fetch_all(mysqli_stmt_get_result($cancel_stmt)) as $cancel_row){ $cancelled_eshop_invoices[(int)$cancel_row[0]] = true; }
    }
}catch(Throwable $e){
    $cancelled_eshop_invoices = [];
}
if($return_module_list){
    sales_return_schema($conn);
    $date_scope .= " AND COALESCE(created_by_type,'')<>'sales_refund'";
}
// Partner Shop invoices (Given) are on the Partner Ledger, not here.
require_once __DIR__ . '/../includes/partner_shop_flag_helper.php';
$date_scope .= partner_shop_exclude_sql($conn, (int)$user_id, 'customer_id', 'customer');
// Every invoice is loaded; the list shows its first rows at once and the rest follow
// in the background (includes/quick_load_helper.php).
if(is_agent_user()){
    $sql = "SELECT *
            FROM invoices
            WHERE user_id=?
            {$branch_scope}
            {$date_scope}
            AND created_by_user_id=?
            ORDER BY id DESC";
}else{
    $sql = "SELECT *
            FROM invoices
            WHERE user_id=?
            {$branch_scope}
            {$date_scope}
            ORDER BY id DESC";
}

$stmt = mysqli_prepare($conn, $sql);
if(is_agent_user()){
    mysqli_stmt_bind_param($stmt, "ii", $user_id, $agent_user_id);
}else{
    mysqli_stmt_bind_param($stmt, "i", $user_id);
}

mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$invoice_rows = mysqli_fetch_all($result, MYSQLI_ASSOC);

// Products of the loaded invoices ("Name x qty"), read in one query.
$invoice_products = [];
$invoice_ids = array_map('intval', array_column($invoice_rows, 'id'));
if($invoice_ids){
    $product_sql = "SELECT ii.invoice_id, ii.variant_name, ii.quantity, p.product_name
                    FROM invoice_items ii
                    LEFT JOIN products p ON p.id=ii.product_id AND p.user_id=?
                    WHERE ii.invoice_id IN (" . implode(',', $invoice_ids) . ")
                    ORDER BY ii.invoice_id, ii.id";
    $product_stmt = mysqli_prepare($conn, $product_sql);
    mysqli_stmt_bind_param($product_stmt, "i", $user_id);
    mysqli_stmt_execute($product_stmt);
    foreach(mysqli_fetch_all(mysqli_stmt_get_result($product_stmt), MYSQLI_ASSOC) as $item){
        $name = trim((string)($item['product_name'] ?? '')) !== '' ? (string)$item['product_name'] : 'Deleted product';
        $variant = trim((string)($item['variant_name'] ?? ''));
        if($variant !== '' && $variant !== '0'){
            $name .= ' (' . $variant . ')';
        }
        $invoice_products[(int)$item['invoice_id']][] = $name . ' x ' . (int)$item['quantity'];
    }
}

// Customer column: each customer's Code (Customer ID), read in one query.
$invoice_customer_codes = [];
$invoice_customer_ids = array_values(array_unique(array_filter(array_map('intval', array_column($invoice_rows, 'customer_id')))));
if($invoice_customer_ids){
    $code_result = mysqli_query($conn, 'SELECT id, customer_code FROM customers WHERE user_id=' . (int)$user_id . ' AND id IN (' . implode(',', $invoice_customer_ids) . ')');
    while($code_result && ($code_row = mysqli_fetch_assoc($code_result))) $invoice_customer_codes[(int)$code_row['id']] = trim((string)($code_row['customer_code'] ?? ''));
}

// Bill No (Invoice Settings → Traditional Style on): the invoice's serial number in the company, as on
// the Traditional Style print (1st invoice = 1, 11th = 11).
require_once '../includes/invoice_pad_helper.php';
$invoice_bill_nos = !empty(invoice_pad_settings($conn, $user_id)['stamps']['bill_style']) ? invoice_bill_no_map($conn, $user_id) : null;
// Bill No. as Invoice No. (Super Admin): the Bill No the invoice was made with (Bill-101), '-' for one
// made with the auto INV- number. (Traditional Style's serial Bill No keeps its own column.)
require_once '../includes/custom_doc_no_helper.php';
$invoice_custom_bill_col = $invoice_bill_nos === null && custom_doc_no_enabled($conn, (int)$user_id);

// Wallets the paid amount went into, shown small under Paid (includes/paid_wallet_helper.php).
$invoice_wallets = paid_wallets_for_sales_invoices($conn, $user_id, $invoice_ids);
?>


        <div class="container-fluid">

            <?php // No page title or Create Invoice button here: the sidebar has both pages. ?>

        </div>
    </section>

    <section class="content">

        <div class="container-fluid">

            <?php if(isset($_GET['success'])){ ?>

                <div class="alert alert-success">
                    <?= isset($_GET['received']) ? 'Payment received for ' . htmlspecialchars((string)$_GET['received']) . ' and added to the wallet.' : (isset($_GET['cancelled']) ? 'E-shop order ' . htmlspecialchars((string)$_GET['cancelled']) . ' cancelled: products are back in stock and the due is cleared.' : 'Invoice Created Successfully.') ?>
                </div>

            <?php } ?>

            <?php if(isset($_GET['error'])){ ?>

                <div class="alert alert-danger">
                    <?= htmlspecialchars($_GET['error']); ?>
                </div>

            <?php } ?>

            
            <div class="card">

                <div class="card-header">
                    <h3 class="card-title">
                        All Invoices
                    </h3>
                </div>

                <div class="card-body">

                    <?php // Date filter: put on the table's top line, between "Show entries" and "Search" (assets/js/table_tools.js). ?>
                    <form method="get" id="invoice-date-filter" data-table-filter class="d-flex flex-wrap align-items-center mb-2" style="gap:6px">
                        <label for="invoice-date-from" class="mb-0">From</label>
                        <input type="date" class="form-control form-control-sm" id="invoice-date-from" name="date_from" value="<?= htmlspecialchars($date_from, ENT_QUOTES, 'UTF-8') ?>" style="width:150px">
                        <label for="invoice-date-to" class="mb-0">To</label>
                        <input type="date" class="form-control form-control-sm" id="invoice-date-to" name="date_to" value="<?= htmlspecialchars($date_to, ENT_QUOTES, 'UTF-8') ?>" style="width:150px">
                        <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-filter"></i> Filter</button>
                    </form>

                    <?php // data-desktop-table: no Responsive collapsing (columns are resized and hidden by the user: table_tools.js). ?>
                    <table
                        id="example1"
                        data-desktop-table
                        class="table table-bordered table-striped">

                        <thead>

                        <tr>

                            <?php if($invoice_bill_nos !== null || $invoice_custom_bill_col){ ?><th class="invoice-list-bill">Bill No</th><?php } ?>
                            <th class="invoice-list-date">Date</th>
                            <th class="invoice-list-no">Invoice No</th>
                            <?php if(!$restaurant_invoice_layout){ ?><th class="invoice-list-customer">Customer</th><?php } ?>
                            <th class="invoice-list-products">Product</th>
                            <?php if(!$restaurant_invoice_layout){ ?><th class="invoice-list-amount">Total</th><?php } ?>
                            <th class="invoice-list-amount"><?= $restaurant_invoice_layout ? 'Amount' : 'Paid' ?></th>
                            <?php if($show_customer_due_columns){ ?><th>Due</th><?php } ?>
                            <th class="invoice-list-wallet">Wallet</th>
                            <th class="invoice-list-status">Status</th>
                            <?php if($show_actions){ ?>
                                <th class="invoice-list-action">Action</th>
                            <?php } ?>

                        </tr>

                        </thead>

                        <tbody>

                        <?php
                        $sl = 1;
                        // Delivery Challan from an invoice (Inventory & Sales, Fashion house): printed only.
                        require_once '../includes/sales_document_helper.php';
                        $invoice_challan_on = manager_can_modify() && sales_documents_enabled($conn, (int)$user_id);

                        foreach($invoice_rows as $row){
                            $row_customer_id = (int)$row['customer_id'];
                            // Every invoice can be edited / deleted (no "customer's last invoice only" rule);
                            // a return / refund on it still locks it below.
                            $can_modify_invoice = (int)$row['id'] > 0;

                            // An invoice linked to a refund, return or exchange is locked (edit/delete refuse it too).
                            if($can_modify_invoice){
                                try{
                                    sales_refund_protect_invoice($conn, (int)$user_id, (int)$row['id']);
                                }catch(RuntimeException $e){
                                    $can_modify_invoice = false;
                                }
                            }
                        ?>

                        <tr>


                            <?php if($invoice_bill_nos !== null){ ?><td><?= (int)($invoice_bill_nos[(int)$row['id']] ?? 0); ?></td><?php } ?>
                            <?php if($invoice_custom_bill_col){ $row_bill = custom_doc_no_bill_of($row); ?><td class="text-nowrap"><?= $row_bill !== '' ? htmlspecialchars($row_bill) : '<span class="text-muted">-</span>'; ?></td><?php } ?>
                            <td>
                                <?php echo app_date($row['invoice_date']); ?>
                            </td>

                            <td>
                                <?php // Click the invoice number to open the invoice (replaces the View button). ?>
                                <?php if(($row['accounting_status'] ?? 'posted') === 'pending'){ ?>
                                <a href="view_invoice.php?id=<?= (int)$row['id']; ?>" title="View invoice"><?= htmlspecialchars((string)$row['invoice_no'], ENT_QUOTES, 'UTF-8'); ?></a>
                                <?php }else{ ?>
                                <a href="print_invoice.php?id=<?= (int)$row['id']; ?>" data-print-in-page="1" title="Print invoice"><?= htmlspecialchars((string)$row['invoice_no'], ENT_QUOTES, 'UTF-8'); ?></a>
                                <?php } ?>
                            </td>

                            <?php // Customer: the name, and its Code under it. ?>
                            <?php if(!$restaurant_invoice_layout){ ?><td class="invoice-list-customer">
                                <?= htmlspecialchars((string)$row['customer_name'], ENT_QUOTES, 'UTF-8'); ?>
                                <?php $row_customer_code = $invoice_customer_codes[(int)($row['customer_id'] ?? 0)] ?? ''; if($row_customer_code !== ''){ ?><div class="small text-muted">[Code: <?= htmlspecialchars($row_customer_code, ENT_QUOTES, 'UTF-8'); ?>]</div><?php } ?>
                            </td><?php } ?>

                            <td class="invoice-list-products">
                                <?php foreach($invoice_products[(int)$row['id']] ?? [] as $product_line){ ?>
                                    <div><?= htmlspecialchars($product_line, ENT_QUOTES, 'UTF-8'); ?></div>
                                <?php } ?>
                            </td>

                            <?php if(!$restaurant_invoice_layout){ ?><td>
                                <?php echo number_format(
                                    $row['total_amount'],
                                    2
                                ); ?>
                            </td><?php } ?>

                            <td>
                                <?php
                                $list_paid = isset($cancelled_eshop_invoices[(int)$row['id']]) ? 0 : (float)$row['paid_amount'];
                                echo number_format($list_paid, 2);
                                ?>
                            </td>

                            <?php if($show_customer_due_columns){ ?><td>
                                <?php echo number_format(
                                    $row['due_amount'],
                                    2
                                ); ?>
                            </td><?php } ?>

                            <td class="invoice-list-wallet">
                                <?php // The wallet only matters once money was received. ?>
                                <?= $list_paid > 0.009 && !empty($invoice_wallets[(int)$row['id']])
                                    ? paid_wallets_names_html($invoice_wallets[(int)$row['id']])
                                    : '-'; ?>
                            </td>

                            <td>

                                <?php

                                $is_cancelled_row = isset($cancelled_eshop_invoices[(int)$row['id']]);
                                if($is_cancelled_row){

                                    echo '<span class="badge badge-danger" title="E-shop order cancelled: payment not received, products returned to stock.">
                                            Cancelled
                                          </span>';

                                }elseif(($row['accounting_status'] ?? 'posted') === 'pending'){

                                    echo '<span class="badge badge-secondary">
                                            Pending
                                          </span>';

                                }elseif($row['payment_status']=='paid'){

                                    echo '<span class="badge badge-success">
                                            Paid
                                          </span>';

                                }elseif(
                                    $row['payment_status']=='partial'
                                ){

                                    echo '<span class="badge badge-warning">
                                            Partial
                                          </span>';

                                }else{

                                    echo '<span class="badge badge-danger">
                                            Due
                                          </span>';

                                }

                                $row_return_state = '';
                                if(!$is_cancelled_row && $return_module_list && (float)$row['total_amount'] > 0 && ($row['created_by_type'] ?? '') !== 'sales_refund'){
                                    $row_return_state = sales_return_invoice_state($conn, $row);
                                    $return_badge = sales_return_state_badge($row_return_state);

                                    if($return_badge !== ''){
                                        echo '<br>' . $return_badge;
                                    }
                                }

                                ?>

                            </td>

                            <?php if($show_actions){ ?>
                            <td class="invoice-list-action">

                                                                <?php // Print the invoice (new tab). A pending invoice keeps the PDF download: opening its print would post it. ?>
                                <?php if(($row['accounting_status'] ?? 'posted') === 'pending'){ ?>
                                <a href="download_invoice.php?id=<?= (int)$row['id']; ?>"
                                   class="btn btn-info btn-sm"
                                   title="Download invoice PDF"
                                   aria-label="Download invoice PDF"
                                   download>
                                    <i class="fas fa-download"></i>
                                </a>
                                <?php }else{ ?>
                                <a href="print_invoice.php?id=<?= (int)$row['id']; ?>"
                                   class="btn btn-info btn-sm"
                                   title="Print invoice"
                                   aria-label="Print invoice"
                                   data-print-in-page="1">
                                    <i class="fas fa-print"></i>
                                </a>
                                <?php // PDF: the invoice exactly as it prints, saved as a file (assets/js/invoice_pdf.js). ?>
                                <a href="print_invoice.php?id=<?= (int)$row['id']; ?>"
                                   class="btn btn-primary btn-sm invoice-pdf"
                                   data-name="<?= htmlspecialchars((string)$row['invoice_no']); ?>"
                                   title="Download PDF"
                                   aria-label="Download PDF">
                                    <i class="fas fa-download"></i>
                                </a>
                                <?php // WhatsApp: the invoice PDF link to the customer's number (or a number typed). ?>
                                <button type="button" class="btn btn-success btn-sm invoice-whatsapp" data-id="<?= (int)$row['id']; ?>" title="Send invoice on WhatsApp" aria-label="Send invoice on WhatsApp"><i class="fab fa-whatsapp"></i></button>
                                <?php } ?>
                                <?php if($invoice_challan_on && ($row['accounting_status'] ?? 'posted') !== 'pending'){ ?>
                                <a href="sales_document.php?from_invoice=<?= (int)$row['id']; ?>" class="btn btn-secondary btn-sm" title="Delivery Challan" aria-label="Delivery Challan"><i class="fas fa-truck"></i></a>
                                <?php } ?>
                                <?php if(manager_can_modify()){ ?>
                                <?php if($can_modify_invoice){ ?>
                                <a href="edit_invoice.php?id=<?php echo $row['id']; ?>"
                                class="btn btn-warning btn-sm" title="Edit invoice" aria-label="Edit invoice">
                                    <i class="fas fa-edit"></i>
                                </a>
                                <a href="delete_invoice.php?id=<?php echo $row['id']; ?>"
                                class="btn btn-danger btn-sm" title="Delete invoice" aria-label="Delete invoice"
                                onclick="return confirm('Are you sure you want to delete this invoice?');">
                                    <i class="fas fa-trash-alt"></i>
                                </a>
                                <?php }else{ ?>
                                <button
                                    type="button"
                                    class="btn btn-warning btn-sm"
                                    disabled
                                    title="<?= htmlspecialchars(customer_invoice_modify_lock_message()); ?>">
                                    <i class="fas fa-edit"></i>
                                </button>
                                <button
                                    type="button"
                                    class="btn btn-danger btn-sm"
                                    disabled
                                    title="<?= htmlspecialchars(customer_invoice_modify_lock_message()); ?>">
                                    <i class="fas fa-trash-alt"></i>
                                </button>
                                <?php } ?>
                                <?php } ?>
                                <?php $is_eshop_row = ($row['created_by_type'] ?? '') === 'eshop'; ?>
                                <?php if(($row['accounting_status'] ?? 'posted') === 'pending'){ ?>
                                    <a href="post_invoice.php?id=<?php echo $row['id']; ?>&reload_parent=invoice_list"
                                       data-print-in-page="1" data-reload="1"
                                       class="btn btn-success btn-sm"
                                       <?= $is_eshop_row ? 'title="Confirm the online order: stock is deducted, money stays due (cash on delivery)."' : '' ?>>
                                        <?= $is_eshop_row ? 'Create Invoice' : 'Pay & Print' ?>
                                    </a>
                                <?php }else{ ?>
                                    <?php // No View button: the invoice number opens the invoice. ?>
                                    <?php if($is_eshop_row && (float)($row['due_amount'] ?? 0) > 0.009 && ($row_return_state ?? '') !== 'returned' && manager_can_modify()){ ?>
                                    <a href="payment_entry.php?id=<?= (int)$row['id']; ?>&return=invoice_list"
                                       class="btn btn-primary btn-sm"
                                       title="Cash received from the courier/customer: record it into a wallet.">
                                        Received
                                    </a>
                                    <?php if((float)($row['paid_amount'] ?? 0) <= 0.009){ ?>
                                    <form method="post" action="eshop_cancel_invoice.php" class="d-inline"
                                          onsubmit="var r=prompt('Cancel this E-shop order? Products go back to stock and the full due (with delivery charge) is cleared.\n\nReason (optional):',''); if(r===null) return false; this.reason.value=r; return true;">
                                        <input type="hidden" name="invoice_id" value="<?= (int)$row['id']; ?>">
                                        <input type="hidden" name="reason" value="">
                                        <button type="submit" class="btn btn-outline-danger btn-sm" title="Money was not received: cancel the order and return the products to stock.">Cancel</button>
                                    </form>
                                    <?php } ?>
                                    <?php } ?>
                                <?php } ?>

                            </td>
                            <?php } ?>

                        </tr>

                        <?php } ?>

                        </tbody>

                    </table>


                    <style>
                        #example1 .invoice-list-no { width: 160px; min-width: 150px; }
                        #example1 .invoice-list-customer { min-width: 130px; }
                        /* A little less side padding in the cells, so the action icons fit on one line. */
                        #example1 > tbody > tr > td { padding-left: .5rem; padding-right: .5rem; }
                        #example1 .invoice-list-products { min-width: 150px; }
                        #example1 .invoice-list-status { width: 1%; }
                        /* Date, Total, Paid and Wallet only as wide as they need; Product takes the rest. */
                        #example1 .invoice-list-bill { width: 1%; white-space: nowrap; }
                        #example1 .invoice-list-date { width: 1%; min-width: 95px; white-space: nowrap; }
                        #example1 .invoice-list-amount { width: 1%; min-width: 80px; white-space: nowrap; }
                        #example1 .invoice-list-wallet { width: 1%; min-width: 90px; }
                        #example1 .invoice-list-action { width: 1%; white-space: nowrap; }
                        /* Icon buttons side by side, close together, so the whole row fits. */
                        #example1 .invoice-list-action .btn { padding: .25rem .45rem; margin: 0 1px 2px 0; }
                    </style>

                </div>

            </div>

        </div>


<?php // WhatsApp number for an invoice whose customer has no saved number (Instant Customer). ?>
<div class="modal fade" id="invoice-whatsapp-modal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm" role="document">
        <form class="modal-content" id="invoice-whatsapp-form">
            <div class="modal-header py-2"><h5 class="modal-title"><i class="fab fa-whatsapp text-success mr-1"></i>Send on WhatsApp</h5><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>
            <div class="modal-body">
                <div class="small text-muted mb-2" id="invoice-whatsapp-for"></div>
                <label class="mb-1" for="invoice-whatsapp-number">WhatsApp Number</label>
                <input type="tel" id="invoice-whatsapp-number" class="form-control" placeholder="01XXXXXXXXX" autocomplete="off" required>
                <div class="invalid-feedback">Enter a valid mobile number.</div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-light border" data-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-success"><i class="fab fa-whatsapp mr-1"></i>Send</button>
            </div>
        </form>
    </div>
</div>
<?php ob_start(); ?>
<script>
(function () {
    // The number as WhatsApp wants it: digits with the country code (01XXXXXXXXX gets 880).
    var waNumber = function (phone) {
        var d = String(phone || '').replace(/\D+/g, '');
        if (d.indexOf('00') === 0) d = d.slice(2);
        if (d.length === 11 && d.indexOf('01') === 0) d = '88' + d;
        else if (d.length === 10 && d.charAt(0) === '1') d = '880' + d;
        return d.length >= 8 && d.length <= 15 ? d : '';
    };
    var waLink = function (number, message) { return 'https://wa.me/' + number + '?text=' + encodeURIComponent(message); };
    var pending = null;

    // The rows are paged by DataTables, so the click is caught on the page.
    $(document).on('click', '.invoice-whatsapp', function () {
        var button = $(this);
        // Opened at once (still the click), so the browser does not block it; filled in below.
        var win = window.open('about:blank', '_blank');
        button.prop('disabled', true);
        $.getJSON('invoice_whatsapp.php', { id: button.data('id') }).done(function (res) {
            if (!res || !res.ok) {
                if (win) win.close();
                alert((res && res.error) || 'Could not send the invoice.');
                return;
            }
            if (res.phone) {
                if (win) win.location.href = waLink(res.phone, res.message); else window.open(waLink(res.phone, res.message), '_blank');
                return;
            }
            // No saved number: ask for it.
            if (win) win.close();
            pending = res;
            $('#invoice-whatsapp-for').text(res.customer + ' — no mobile number saved.');
            $('#invoice-whatsapp-number').val('').removeClass('is-invalid');
            $('#invoice-whatsapp-modal').modal('show');
        }).fail(function () {
            if (win) win.close();
            alert('Could not send the invoice. Please try again.');
        }).always(function () { button.prop('disabled', false); });
    });
    $('#invoice-whatsapp-modal').on('shown.bs.modal', function () { $('#invoice-whatsapp-number').trigger('focus'); });
    $('#invoice-whatsapp-form').on('submit', function (e) {
        e.preventDefault();
        var number = waNumber($('#invoice-whatsapp-number').val());
        if (!number || !pending) { $('#invoice-whatsapp-number').addClass('is-invalid'); return; }
        window.open(waLink(number, pending.message), '_blank');
        $('#invoice-whatsapp-modal').modal('hide');
    });
})();
</script>
<?php $page_script = ($page_script ?? '') . ob_get_clean(); ?>
<?php
// Invoice PDF button: the two libraries load only when a PDF is asked for.
$invoice_pdf_v = static fn($file) => app_path($file) . '?v=' . (int)@filemtime(dirname(__DIR__) . '/' . $file);
// Invoice number, Print and Pay & Print: printed here, without a new tab (assets/js/print_in_page.js).
$page_script .= '<script src="' . htmlspecialchars($invoice_pdf_v('assets/js/print_in_page.js')) . '"></script>';
$page_script .= '<script>window.INVOICE_PDF=' . json_encode(['libs' => [$invoice_pdf_v('assets/vendor/html2canvas.min.js'), $invoice_pdf_v('assets/vendor/jspdf.umd.min.js')]], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ';</script>'
    . '<script src="' . htmlspecialchars($invoice_pdf_v('assets/js/invoice_pdf.js')) . '"></script>';
?>
<?php
require_once '../includes/footer.php';
?>
