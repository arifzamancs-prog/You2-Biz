<?php
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/booking_invoice_helper.php';
require_once '../includes/project_package_helper.php';
require_once '../includes/branch_context_helper.php';
require_once '../includes/customer_portal_helper.php';
require_sales_access();

$user_id = (int)$_SESSION['user_id'];
ensure_branch_accounting_columns($conn, $user_id);
$branch_scope = branch_scope_sql($conn, 'bi');
ensure_booking_invoice_table($conn);
ensure_invoice_request_table($conn);
ensure_booking_invoice_type_table($conn, $user_id);
$project_package_labels = project_package_labels($conn, $user_id);
// The Service Category column is left out of the list; Housing keeps its Project column.
$show_project_column = project_package_company_type($conn, $user_id) === 'Housing';

if($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'confirm'){
    $invoice_id = (int)($_POST['invoice_id'] ?? 0);
    try {
        confirm_booking_invoice($conn, $invoice_id, $user_id);
        header('Location: print.php?id=' . $invoice_id);
    } catch(Throwable $error) {
        header('Location: invoice_list.php?error=' . urlencode($error->getMessage()));
    }
    exit;
}

if($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete'){
    $invoice_id = (int)($_POST['invoice_id'] ?? 0);
    $delete_branch_scope = branch_scope_sql($conn, 'booking_invoices');
    $delete_stmt = mysqli_prepare($conn, "DELETE FROM booking_invoices WHERE id=? AND user_id=? {$delete_branch_scope} AND status='pending'");
    mysqli_stmt_bind_param($delete_stmt, 'ii', $invoice_id, $user_id);
    mysqli_stmt_execute($delete_stmt);
    if(mysqli_stmt_affected_rows($delete_stmt) > 0){
        $request_stmt = mysqli_prepare($conn, "UPDATE invoice_requests SET status='rejected', completed_invoice_id=NULL, completed_at=NULL WHERE completed_invoice_id=? AND user_id=? AND status='completed'");
        mysqli_stmt_bind_param($request_stmt, 'ii', $invoice_id, $user_id);
        mysqli_stmt_execute($request_stmt);
    }
    header('Location: invoice_list.php?deleted=1');
    exit;
}
$invoice_types = booking_invoice_types($conn, $user_id, false);
$selected_type = trim($_GET['invoice_type'] ?? '');
$date_from = trim($_GET['date_from'] ?? '');
$date_to = trim($_GET['date_to'] ?? '');

if(!array_key_exists($selected_type, $invoice_types)) $selected_type = '';
if(!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_from)) $date_from = '';
if(!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_to)) $date_to = '';

$where = "bi.user_id={$user_id}{$branch_scope}";
if($selected_type !== '') $where .= " AND bi.invoice_type='" . mysqli_real_escape_string($conn, $selected_type) . "'";
if($date_from !== '') $where .= " AND bi.invoice_date >= '" . mysqli_real_escape_string($conn, $date_from) . "'";
if($date_to !== '') $where .= " AND bi.invoice_date <= '" . mysqli_real_escape_string($conn, $date_to) . "'";

$invoice_result = mysqli_query($conn, "SELECT bi.id, bi.invoice_no, bi.invoice_type, bi.invoice_date, bi.amount, bi.status, bi.customer_id, bi.project_id, bi.package_id, bi.block_name, bi.road_no, bi.plot_no, bi.file_no, c.customer_name, c.customer_code, c.email AS customer_email, p.project_name, pk.package_name FROM booking_invoices bi LEFT JOIN customers c ON c.id = bi.customer_id AND c.user_id = bi.user_id LEFT JOIN projects p ON p.id = bi.project_id AND p.user_id = bi.user_id LEFT JOIN packages pk ON pk.id = bi.package_id AND pk.user_id = bi.user_id WHERE {$where} ORDER BY bi.invoice_date DESC, bi.id DESC");
$invoices = [];
$transaction_count = 0;
$transaction_total = 0;
while($invoice_result && $invoice = mysqli_fetch_assoc($invoice_result)){
    $invoices[] = $invoice;
    $transaction_count++;
    $transaction_total += (float)$invoice['amount'];
}

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<div class="card">
    <div class="card-header"><h3 class="card-title">Invoice List</h3><div class="card-tools"><a href="index.php" class="btn btn-primary btn-sm"><i class="fas fa-plus"></i> Create Invoice</a></div></div>
    <div class="card-body">
        <?php if(isset($_GET['deleted'])){ ?><div class="alert alert-success">Invoice deleted successfully.</div><script>if(window.history && window.history.replaceState){ window.history.replaceState({}, document.title, window.location.pathname); }</script><?php } ?>
        <?php if(isset($_GET['confirmed'])){ ?><div class="alert alert-success">Invoice confirmed and wallet balance updated.</div><?php } ?>
        <?php if(isset($_GET['updated'])){ ?><div class="alert alert-success">Invoice updated and wallet balance adjusted.</div><?php } ?>
        <?php if(isset($_GET['email_sent'])){ $invoice_email_sent_to = (string)($_SESSION['invoice_email_sent_to'] ?? ''); unset($_SESSION['invoice_email_sent_to']); ?><div class="alert alert-success"><?= $invoice_email_sent_to !== '' ? 'Invoice PDF emailed to ' . htmlspecialchars($invoice_email_sent_to) : 'Invoice PDF emailed to the customer successfully.'; ?></div><script>if(window.history && window.history.replaceState){ window.history.replaceState({}, document.title, window.location.pathname); }</script><?php } ?>
        <?php if(isset($_GET['error'])){ ?><div class="alert alert-danger"><?= htmlspecialchars($_GET['error']); ?></div><?php } ?>
        <form data-table-filter method="get" class="mb-3"><div class="row">
            <div class="col-md-4 form-group"><label>Payment Type</label><select name="invoice_type" class="form-control"><option value="">All Types</option><?php foreach($invoice_types as $type_key => $type_name){ ?><option value="<?= htmlspecialchars($type_key); ?>" <?= $selected_type === $type_key ? 'selected' : ''; ?>><?= htmlspecialchars($type_name); ?></option><?php } ?></select></div>
            <div class="col-md-3 form-group"><label>From Date</label><input type="date" name="date_from" class="form-control" value="<?= htmlspecialchars($date_from); ?>"></div>
            <div class="col-md-3 form-group"><label>To Date</label><input type="date" name="date_to" class="form-control" value="<?= htmlspecialchars($date_to); ?>"></div>
            <div class="col-md-2 form-group d-flex align-items-end"><button class="btn btn-primary mr-2" type="submit">Search</button><a href="invoice_list.php" class="btn btn-secondary">Reset</a></div>
        </div></form>
        <table data-no-quick-load id="example1" class="table table-bordered table-striped"><thead><tr><th class="gs-list-date">Date</th><th class="gs-list-no">Invoice No</th><th>Type</th><th class="gs-list-customer">Customer</th><?php if($show_project_column){ ?><th><?= htmlspecialchars($project_package_labels['project']); ?></th><?php } ?><th class="gs-list-service"><?= htmlspecialchars($project_package_labels['package']); ?></th><th>Amount</th><th>Status</th><th width="175">Action</th></tr></thead><tbody>
            <?php foreach($invoices as $invoice){ $pending = ($invoice['status'] ?? 'pending') === 'pending'; ?><tr><td class="text-nowrap"><?= htmlspecialchars(date('d-m-Y', strtotime($invoice['invoice_date']))); ?></td><td class="text-nowrap"><?= htmlspecialchars($invoice['invoice_no']); ?></td><td><?= htmlspecialchars(booking_invoice_type_label($invoice['invoice_type'], $invoice_types)); ?></td><td><?= htmlspecialchars($invoice['customer_name'] ? $invoice['customer_name'] . ' [ID: ' . ($invoice['customer_code'] ?: '-') . ']' : ('Missing Customer #' . (int)$invoice['customer_id'])); ?></td><?php if($show_project_column){ ?><td><?= htmlspecialchars($invoice['project_name'] ?: ('Missing ' . $project_package_labels['project'] . ' #' . (int)$invoice['project_id'])); ?></td><?php } ?><td><?= htmlspecialchars($invoice['package_name'] ?: ('Missing ' . $project_package_labels['package'] . ' #' . (int)$invoice['package_id'])); ?><?php if(project_package_company_type($conn, $user_id) === 'Housing'){ ?><div class="small text-muted">File: <?= htmlspecialchars($invoice['file_no'] ?: '-'); ?> | Block: <?= htmlspecialchars($invoice['block_name'] ?: '-'); ?> | Road: <?= htmlspecialchars($invoice['road_no'] ?: '-'); ?> | Plot: <?= htmlspecialchars($invoice['plot_no'] ?: '-'); ?></div><?php } ?></td><td>BDT <?= number_format((float)$invoice['amount'], 2); ?></td><td><span class="badge badge-<?= $pending ? 'warning' : 'success'; ?>"><?= $pending ? 'Pending' : 'Confirmed'; ?></span></td><td><?php if($pending){ ?><form method="post" class="d-inline invoice-confirm-form" onsubmit="return confirm('Confirm this invoice and update the wallet?');"><input type="hidden" name="action" value="confirm"><input type="hidden" name="invoice_id" value="<?= (int)$invoice['id']; ?>"><button class="btn btn-success btn-sm" title="Confirm" aria-label="Confirm"><i class="fas fa-check"></i></button></form><?php } ?><a href="edit_invoice.php?id=<?= (int)$invoice['id']; ?>" class="btn btn-warning btn-sm" title="Edit Invoice" aria-label="Edit Invoice"><i class="fas fa-edit"></i></a><a href="print.php?id=<?= (int)$invoice['id']; ?>" class="btn btn-info btn-sm" title="Print" target="_blank" rel="noopener"><i class="fas fa-print"></i></a><?php $customer_email = trim((string)($invoice['customer_email'] ?? '')); ?><form method="post" action="email_invoice.php" class="d-inline" data-email="<?= htmlspecialchars($customer_email, ENT_QUOTES, 'UTF-8'); ?>" onsubmit="var to=this.getAttribute('data-email'); if(!to){ alert('This customer has no email address. Add it in Customer Manage first.'); return false; } return confirm('Send the invoice PDF to this email?\n\n' + to);"><input type="hidden" name="invoice_id" value="<?= (int)$invoice['id']; ?>"><button class="btn btn-primary btn-sm" title="Email invoice PDF" aria-label="Email invoice PDF"><i class="fas fa-envelope"></i></button></form><form method="post" action="delete_invoice.php" class="d-inline" onsubmit="return confirm('Delete this invoice? Its wallet effect will be reversed.');"><input type="hidden" name="invoice_id" value="<?= (int)$invoice['id']; ?>"><button class="btn btn-danger btn-sm" title="Delete Invoice" aria-label="Delete Invoice"><i class="fas fa-trash"></i></button></form></td></tr><?php } ?>
        </tbody></table>
        <style>
            /* Date and Invoice No stay on one line; the Service column gives up the width. */
            #example1 .gs-list-date { width: 110px; min-width: 105px; white-space: nowrap; }
            #example1 .gs-list-no { min-width: 190px; white-space: nowrap; }
            #example1 .gs-list-service { width: 150px; }
            #example1 .gs-list-customer { min-width: 220px; }
        </style>
    </div>
</div>
<script>document.querySelectorAll('.invoice-confirm-form').forEach(function(form){form.addEventListener('submit',function(){form.target='_blank';window.setTimeout(function(){window.location.reload();},450);});});</script>
<?php require_once '../includes/footer.php'; ?>
