<?php

// Sales → Quotation/Challan: the saved quotations and delivery challans (print only, no accounting).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/sales_document_helper.php';

$user_id = (int)$_SESSION['user_id'];
if (!sales_documents_enabled($conn, $user_id)) {
    header('Location: ' . app_path('dashboard.php'));
    exit;
}
ensure_sales_document_tables($conn);
if (empty($_SESSION['sales_document_csrf'])) $_SESSION['sales_document_csrf'] = bin2hex(random_bytes(32));

$type = sales_document_type($_GET['type'] ?? 'quotation');
$types = sales_document_types();
$message = (string)($_SESSION['sales_document_flash'] ?? '');
unset($_SESSION['sales_document_flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    if (!manager_can_modify() || !hash_equals($_SESSION['sales_document_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $_SESSION['sales_document_flash'] = 'Request could not be verified. Please try again.';
    } else {
        $_SESSION['sales_document_flash'] = sales_document_delete($conn, $user_id, (int)($_POST['id'] ?? 0)) ? 'Deleted.' : 'Not found.';
    }
    header('Location: quotation_challan.php?type=' . $type);
    exit;
}

$branch_sql = function_exists('branch_scope_sql') ? branch_scope_sql($conn, 'sales_documents') : '';
$stmt = mysqli_prepare($conn, "SELECT id, doc_no, doc_date, customer_name, customer_phone, grand_total, COALESCE((SELECT inv.id FROM invoices inv WHERE inv.id=sales_documents.invoice_id AND inv.user_id=sales_documents.user_id), 0) AS invoice_id, valid_until, created_by_name, (SELECT COUNT(*) FROM sales_document_items i WHERE i.document_id=sales_documents.id) AS item_count, (SELECT COALESCE(SUM(quantity),0) FROM sales_document_items i WHERE i.document_id=sales_documents.id) AS qty_total FROM sales_documents WHERE user_id=? AND doc_type=? {$branch_sql} ORDER BY id DESC");
mysqli_stmt_bind_param($stmt, 'is', $user_id, $type);
mysqli_stmt_execute($stmt);
$rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
$qty = fn($v) => rtrim(rtrim(number_format((float)$v, 3, '.', ','), '0'), '.');

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>

<div class="card">
    <div class="card-header d-flex align-items-center flex-wrap" style="gap:8px">
        <h3 class="card-title mb-0 mr-auto"><i class="fas fa-file-signature mr-2"></i>Quotation / Delivery Challan</h3>
        <a href="sales_document.php?type=quotation" class="btn btn-primary btn-sm"><i class="fas fa-plus mr-1"></i>New Quotation</a>
        <a href="sales_document.php?type=challan" class="btn btn-success btn-sm"><i class="fas fa-plus mr-1"></i>New Delivery Challan</a>
    </div>
    <div class="card-body">
        <?php if ($message !== '') { ?><div class="alert alert-info py-2"><?= htmlspecialchars($message); ?></div><?php } ?>
        <p class="text-muted small mb-3">Only for printing: they do not change stock, wallets, customer dues or reports.</p>

        <ul class="nav nav-tabs mb-3">
            <?php foreach ($types as $key => $label) { ?>
                <li class="nav-item"><a class="nav-link<?= $key === $type ? ' active' : ''; ?>" href="?type=<?= $key; ?>"><?= htmlspecialchars($label); ?></a></li>
            <?php } ?>
        </ul>

        <table id="example1" class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th><?= $type === 'challan' ? 'Challan No' : 'Quotation No'; ?></th>
                    <th>Date</th>
                    <th>Company</th>
                    <th class="text-right"><?= $type === 'challan' ? 'Items / Qty' : 'Total'; ?></th>
                    <?php if ($type === 'quotation') { ?><th>Valid Till</th><?php } else { ?><th>Invoice</th><?php } ?>
                    <th>By</th>
                    <th style="width:1%">Action</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $row) { ?>
                <tr>
                    <td><?= htmlspecialchars($row['doc_no']); ?></td>
                    <td data-order="<?= htmlspecialchars($row['doc_date']); ?>"><?= htmlspecialchars(app_date($row['doc_date'])); ?></td>
                    <td><?= htmlspecialchars($row['customer_name']); ?><?php if ($row['customer_phone'] !== '') { ?><small class="d-block text-muted"><?= htmlspecialchars($row['customer_phone']); ?></small><?php } ?></td>
                    <td class="text-right"><?= $type === 'challan' ? (int)$row['item_count'] . ' / ' . $qty($row['qty_total']) : 'BDT ' . number_format((float)$row['grand_total'], 2); ?></td>
                    <?php if ($type === 'quotation') { ?>
                        <td><?= $row['valid_until'] ? htmlspecialchars(app_date($row['valid_until'])) : '-'; ?></td>
                    <?php } else { ?>
                        <td><?php if ((int)$row['invoice_id'] > 0) { ?><a href="print_invoice.php?id=<?= (int)$row['invoice_id']; ?>" target="_blank">View</a><?php } else { ?>-<?php } ?></td>
                    <?php } ?>
                    <td><?= htmlspecialchars($row['created_by_name']); ?></td>
                    <td class="text-nowrap">
                        <a href="sales_document_print.php?id=<?= (int)$row['id']; ?>" target="_blank" class="btn btn-success btn-sm" title="Print" aria-label="Print"><i class="fas fa-print"></i></a>
                        <?php // PDF: the document exactly as it prints, saved as a file (assets/js/invoice_pdf.js). ?>
                        <a href="sales_document_print.php?id=<?= (int)$row['id']; ?>" class="btn btn-info btn-sm invoice-pdf" data-name="<?= htmlspecialchars((string)$row['doc_no']); ?>" title="Download PDF" aria-label="Download PDF"><i class="fas fa-download"></i></a>
                        <?php if ($type === 'quotation' && !is_agent_user()) { ?>
                        <?php // Make the invoice from this quotation (Create Invoice, filled in; saved there as usual). ?>
                        <a href="create_invoice.php?from_quotation=<?= (int)$row['id']; ?>" class="btn btn-primary btn-sm" title="Create Invoice from this quotation" aria-label="Create Invoice"><i class="fas fa-file-invoice"></i></a>
                        <?php } elseif ($type === 'challan' && !is_agent_user() && (int)$row['invoice_id'] <= 0) { ?>
                        <?php // Make the invoice from this challan: its company and products filled in, the challan no as Ref. ?>
                        <a href="create_invoice.php?from_challan=<?= (int)$row['id']; ?>" class="btn btn-primary btn-sm" title="Create Invoice from this challan" aria-label="Create Invoice"><i class="fas fa-file-invoice"></i></a>
                        <?php } ?>
                        <?php if (manager_can_modify()) { ?>
                        <a href="sales_document.php?id=<?= (int)$row['id']; ?>" class="btn btn-warning btn-sm" title="Edit" aria-label="Edit"><i class="fas fa-edit"></i></a>
                        <form method="post" class="d-inline" onsubmit="return confirm('Delete <?= htmlspecialchars($row['doc_no']); ?>?');">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= (int)$row['id']; ?>">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['sales_document_csrf']); ?>">
                            <button type="submit" class="btn btn-danger btn-sm" title="Delete" aria-label="Delete"><i class="fas fa-trash-alt"></i></button>
                        </form>
                        <?php } ?>
                    </td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
</div>

<?php
// PDF button: the two libraries load only when a PDF is asked for (assets/js/invoice_pdf.js).
$doc_pdf_v = static fn($file) => app_path($file) . '?v=' . (int)@filemtime(dirname(__DIR__) . '/' . $file);
$page_script = ($page_script ?? '') . '<script>window.INVOICE_PDF=' . json_encode(['libs' => [$doc_pdf_v('assets/vendor/html2canvas.min.js'), $doc_pdf_v('assets/vendor/jspdf.umd.min.js')]], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ';</script>'
    . '<script src="' . htmlspecialchars($doc_pdf_v('assets/js/invoice_pdf.js')) . '"></script>';
require_once '../includes/footer.php';
?>
