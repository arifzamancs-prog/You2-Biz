<?php
// Super Admin > Ledger Documents: every document uploaded on customer, vendor and staff
// ledgers, of every company. Click a name to open it (PDF / pictures in the browser).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/app_config.php';
require_once '../includes/ledger_document_helper.php';

require_super_admin_user();
ensure_ledger_documents_table($conn);

if (isset($_GET['view'])) {
    $document = ledger_document_find($conn, (int)$_GET['view'], 0);
    if (!$document) {
        http_response_code(404);
        exit('Document not found.');
    }
    ledger_document_send($document, !empty($_GET['download']));
}

$types = ledger_document_party_types();
$company_filter = (int)($_GET['company_id'] ?? 0);
$type_filter = (string)($_GET['type'] ?? '');
if (!isset($types[$type_filter])) {
    $type_filter = '';
}

$where = '1=1';
if ($company_filter > 0) {
    $where .= ' AND d.user_id=' . $company_filter;
}
if ($type_filter !== '') {
    $where .= " AND d.party_type='" . mysqli_real_escape_string($conn, $type_filter) . "'";
}
$documents = mysqli_query($conn, "SELECT d.*, u.name AS company_name,
        CASE d.party_type WHEN 'customer' THEN c.customer_name WHEN 'supplier' THEN s.supplier_name WHEN 'staff' THEN st.name END AS party_name
    FROM ledger_documents d
    LEFT JOIN users u ON u.id=d.user_id
    LEFT JOIN customers c ON d.party_type='customer' AND c.id=d.party_id AND c.user_id=d.user_id
    LEFT JOIN suppliers s ON d.party_type='supplier' AND s.id=d.party_id AND s.user_id=d.user_id
    LEFT JOIN staff st ON d.party_type='staff' AND st.id=d.party_id AND st.user_id=d.user_id
    WHERE {$where}
    ORDER BY d.id DESC");
$companies = mysqli_query($conn, "SELECT DISTINCT u.id, u.name FROM ledger_documents d JOIN users u ON u.id=d.user_id ORDER BY u.name");
$enabled_count = (int)(mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM users WHERE role='admin' AND ledger_documents_enabled=1"))[0] ?? 0);

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
$e = fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
?>
<div class="card">
    <div class="card-header">
        <h3 class="card-title"><i class="fas fa-paperclip mr-2"></i>Uploaded Ledger Documents</h3>
        <div class="card-tools"><span class="badge badge-info"><?= $enabled_count; ?> compan<?= $enabled_count === 1 ? 'y' : 'ies'; ?> active</span></div>
    </div>
    <div class="card-body">
        <p class="text-muted mb-3">Documents on customer, vendor and staff ledgers (up to <?= LEDGER_DOCUMENT_MAX_FILES; ?> per record, 5 MB each). Turn the option on or off for a company in <a href="<?= $e(app_path('super_admin/index.php')); ?>">Subscription</a> (Ledger Documents).</p>
        <form method="get" class="form-inline mb-3">
            <select name="company_id" class="form-control form-control-sm mr-2 mb-2">
                <option value="0">All companies</option>
                <?php while ($company = mysqli_fetch_assoc($companies)) { ?>
                    <option value="<?= (int)$company['id']; ?>" <?= $company_filter === (int)$company['id'] ? 'selected' : ''; ?>><?= $e($company['name']); ?></option>
                <?php } ?>
            </select>
            <select name="type" class="form-control form-control-sm mr-2 mb-2">
                <option value="">All ledgers</option>
                <?php foreach ($types as $key => $label) { ?>
                    <option value="<?= $e($key); ?>" <?= $type_filter === $key ? 'selected' : ''; ?>><?= $e($label); ?></option>
                <?php } ?>
            </select>
            <button type="submit" class="btn btn-sm btn-primary mb-2"><i class="fas fa-filter mr-1"></i>Filter</button>
        </form>
        <div class="table-responsive">
            <table class="table table-bordered table-striped table-sm">
                <thead>
                    <tr><th>Company</th><th>Ledger</th><th>Name</th><th>Document</th><th>Size</th><th>Uploaded</th><th style="width:90px">Action</th></tr>
                </thead>
                <tbody>
                <?php if (!$documents || mysqli_num_rows($documents) === 0) { ?>
                    <tr><td colspan="7" class="text-center text-muted">No documents found.</td></tr>
                <?php } ?>
                <?php while ($documents && ($document = mysqli_fetch_assoc($documents))) {
                    $view_url = app_path('super_admin/ledger_documents.php?view=' . (int)$document['id']);
                ?>
                    <tr>
                        <td><?= $e($document['company_name'] ?: ('#' . $document['user_id'])); ?></td>
                        <td><?= $e($types[$document['party_type']] ?? $document['party_type']); ?></td>
                        <td><?= $e($document['party_name'] ?: '(deleted)'); ?></td>
                        <td><a href="<?= $e($view_url); ?>" target="_blank" rel="noopener"><i class="fas fa-paperclip mr-1"></i><?= $e($document['original_name']); ?></a></td>
                        <td class="text-nowrap"><?= $e(ledger_document_format_size($document['file_size'])); ?></td>
                        <td class="text-nowrap"><?= $e(date('d-m-Y h:i A', strtotime((string)$document['created_at']))); ?></td>
                        <td class="text-nowrap">
                            <a href="<?= $e($view_url); ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary" title="View"><i class="fas fa-eye"></i></a>
                            <a href="<?= $e($view_url . '&download=1'); ?>" class="btn btn-sm btn-outline-secondary" title="Download"><i class="fas fa-download"></i></a>
                        </td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php require_once '../includes/footer.php'; ?>
