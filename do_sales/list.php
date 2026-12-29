<?php
// Create Invoice(DO) → More: every DO, with filters (status, date, search) and the same actions.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/do_sales_helper.php';

$user_id = (int)$_SESSION['user_id'];
if (is_super_admin_user() || is_agent_user() || !do_sales_enabled($conn, $user_id)) {
    header('Location: ' . app_path('dashboard.php?error=Permission denied'));
    exit;
}
do_sales_schema($conn);
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$vendor_word = function_exists('supplier_display_text') ? supplier_display_text('Supplier') : 'Vendor';
$filters = [
    'status' => in_array($_GET['status'] ?? '', ['sold', 'available'], true) ? $_GET['status'] : '',
    'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? $_GET['from'] : '',
    'to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? $_GET['to'] : '',
    'q' => trim((string)($_GET['q'] ?? '')),
];
$rows = do_sales_list($conn, $user_id, $filters);
$purchase_sum = array_sum(array_map(fn($r) => (float)$r['total_amount'], $rows));
$sale_sum = array_sum(array_map(fn($r) => $r['invoice_id'] !== null ? (float)$r['sale_total'] : 0, $rows));
$sold_count = count(array_filter($rows, fn($r) => $r['invoice_id'] !== null));

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<style>
.do-no{display:inline-block;font-weight:700;background:#fff3cd;color:#856404;border:1px solid #ffe08a;border-radius:4px;padding:1px 7px;white-space:nowrap}
.do-badge-sold{background:#e7f6ec;color:#1e7e34;font-weight:700;font-size:11px;padding:2px 7px;border-radius:10px}
.do-badge-open{background:#fff4e5;color:#b45309;font-weight:700;font-size:11px;padding:2px 7px;border-radius:10px}
.do-sep{color:#adb5bd;margin:0 .45rem}
</style>
<section class="content"><div class="container-fluid">
<div class="card card-outline card-primary">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-truck-loading mr-2"></i>All DOs
        <span class="do-sep">||</span>DOs: <strong><?= count($rows); ?></strong>
        <span class="do-sep">||</span>Sold: <strong class="text-success"><?= $sold_count; ?></strong>
        <span class="do-sep">||</span>Purchase: <strong><?= number_format($purchase_sum, 2); ?></strong>
        <span class="do-sep">||</span>Sales: <strong><?= number_format($sale_sum, 2); ?></strong></h3>
        <div class="card-tools"><a href="index.php" class="btn btn-light btn-sm"><i class="fas fa-arrow-left mr-1"></i>Create Invoice(DO)</a></div></div>
    <div class="card-body">
        <form method="get" class="form-row align-items-end mb-2" id="do-filter">
            <div class="col-md-2 col-6 mb-2"><label class="small mb-0">Status</label>
                <select name="status" class="form-control form-control-sm"><option value="">All</option><option value="available" <?= $filters['status'] === 'available' ? 'selected' : ''; ?>>Not sold</option><option value="sold" <?= $filters['status'] === 'sold' ? 'selected' : ''; ?>>Sold</option></select></div>
            <div class="col-md-2 col-6 mb-2"><label class="small mb-0">From</label><input type="date" name="from" value="<?= $h($filters['from']); ?>" class="form-control form-control-sm"></div>
            <div class="col-md-2 col-6 mb-2"><label class="small mb-0">To</label><input type="date" name="to" value="<?= $h($filters['to']); ?>" class="form-control form-control-sm"></div>
            <div class="col mb-2"><label class="small mb-0">Search</label><input type="search" name="q" value="<?= $h($filters['q']); ?>" class="form-control form-control-sm" placeholder="DO No., purchase no., <?= $h(strtolower($vendor_word)); ?>, invoice, customer"></div>
            <div class="col-auto mb-2"><button class="btn btn-primary btn-sm"><i class="fas fa-search"></i></button> <a href="list.php" class="btn btn-light btn-sm" title="Reset filters"><i class="fas fa-undo"></i></a></div>
        </form>
        <?php require __DIR__ . '/do_table.php'; do_sales_table($rows, $h, $vendor_word, 'do-all'); ?>
    </div>
</div>
</div></section>
<?php
$page_script = ($page_script ?? '') . '<script>jQuery("#do-filter").on("change", "select, input[type=date]", function () { this.form.submit(); });</script>';
require_once '../includes/footer.php';
