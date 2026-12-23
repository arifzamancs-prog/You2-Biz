<?php
// Route Sales → Route Sheets: the day's SR sheets of this branch, and a new sheet (SR, driver,
// route, date). The sheet itself: route_sheet.php.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/route_sales_helper.php';

$user_id = (int)$_SESSION['user_id'];
if (!route_sales_enabled($conn, $user_id) || is_agent_user()) {
    header('Location: invoice_list.php');
    exit;
}
route_sales_schema($conn);
$branch_id = (int)selected_branch_id($conn, true);
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'create') {
    $date = (string)($_POST['sheet_date'] ?? date('Y-m-d'));
    $sr = (int)($_POST['sr_staff_id'] ?? 0);
    $driver = (int)($_POST['driver_staff_id'] ?? 0);
    $route = trim(mb_substr((string)($_POST['route_name'] ?? ''), 0, 150));
    $staff_ok = static function ($id) use ($conn, $user_id) { return $id > 0 && (bool)mysqli_fetch_row(mysqli_query($conn, 'SELECT id FROM staff WHERE id=' . (int)$id . ' AND user_id=' . $user_id . ' LIMIT 1')); };
    $no = trim(mb_substr(preg_replace('/\s+/', ' ', (string)($_POST['sheet_no'] ?? '')), 0, 40));
    if ($no === '') $no = route_sheet_new_no($conn, $user_id);
    if (route_sheet_no_taken($conn, $user_id, $no)) $error = 'Sheet No ' . $no . ' is already used. Give another number.';
    elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $error = 'Choose the date.';
    elseif (!$staff_ok($sr)) $error = 'Choose the SR (sales representative).';
    elseif ($driver > 0 && !$staff_ok($driver)) $error = 'Choose a driver from the staff list.';
    else {
        $stmt = mysqli_prepare($conn, 'INSERT INTO route_sheets (user_id, branch_id, sheet_no, sheet_date, sr_staff_id, driver_staff_id, route_name, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $created_by = (int)($_SESSION['login_user_id'] ?? $user_id);
        mysqli_stmt_bind_param($stmt, 'iissiisi', $user_id, $branch_id, $no, $date, $sr, $driver, $route, $created_by);
        mysqli_stmt_execute($stmt);
        header('Location: route_sheet.php?id=' . (int)mysqli_insert_id($conn));
        exit;
    }
}

$staff = mysqli_fetch_all(mysqli_query($conn, "SELECT id, name, staff_code, designation FROM staff WHERE user_id={$user_id} AND COALESCE(status,'active')='active' ORDER BY name"), MYSQLI_ASSOC);
$routes = mysqli_fetch_all(mysqli_query($conn, "SELECT DISTINCT route_name FROM route_sheets WHERE user_id={$user_id} AND route_name<>'' ORDER BY route_name"), MYSQLI_ASSOC);
$status = in_array($_GET['status'] ?? '', ['open', 'settled'], true) ? $_GET['status'] : '';
$sheets = mysqli_query($conn, "SELECT rs.*, sr.name AS sr_name, dr.name AS driver_name FROM route_sheets rs
    LEFT JOIN staff sr ON sr.id=rs.sr_staff_id AND sr.user_id=rs.user_id
    LEFT JOIN staff dr ON dr.id=rs.driver_staff_id AND dr.user_id=rs.user_id
    WHERE rs.user_id={$user_id} AND rs.branch_id={$branch_id}" . ($status !== '' ? " AND rs.status='{$status}'" : '') . "
    ORDER BY rs.sheet_date DESC, rs.id DESC LIMIT 300");

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<section class="content pt-3"><div class="container-fluid">
<?php if ($error !== '') { ?><div class="alert alert-danger"><?= $h($error) ?></div><?php } ?>
<div class="row">
    <div class="col-lg-3">
        <?php // Compact form: small fields, Sheet No and Date on one line. ?>
        <style>.rs-new .form-group{margin-bottom:.45rem}.rs-new label{margin-bottom:.1rem;font-size:.85rem}</style>
        <div class="card rs-new"><div class="card-header py-2"><h3 class="card-title" style="font-size:1rem"><i class="fas fa-truck mr-1"></i>New Distribution Sheet</h3></div><div class="card-body py-2">
            <form method="post">
                <input type="hidden" name="stock_csrf" value="<?= $h(stock_csrf_token()) ?>">
                <input type="hidden" name="action" value="create">
                <div class="form-row">
                    <div class="form-group col-4"><label for="rs-no">Sheet No</label><input id="rs-no" name="sheet_no" class="form-control form-control-sm" maxlength="40" value="<?= $h($error !== '' && isset($_POST['sheet_no']) ? $_POST['sheet_no'] : route_sheet_new_no($conn, $user_id)) ?>" required></div>
                    <div class="form-group col-8"><label for="rs-date">Date</label><input id="rs-date" type="date" name="sheet_date" class="form-control form-control-sm" value="<?= $h(date('Y-m-d')) ?>" required></div>
                </div>
                <div class="form-group"><label for="rs-sr">SR (Sales Representative)</label><select id="rs-sr" name="sr_staff_id" class="form-control form-control-sm" required><option value="">Select staff</option><?php foreach ($staff as $s) { ?><option value="<?= (int)$s['id'] ?>"><?= $h($s['name'] . (trim((string)$s['designation']) !== '' ? ' — ' . $s['designation'] : '')) ?></option><?php } ?></select></div>
                <div class="form-group"><label for="rs-driver">Driver <small class="text-muted">(optional)</small></label><select id="rs-driver" name="driver_staff_id" class="form-control form-control-sm"><option value="">None</option><?php foreach ($staff as $s) { ?><option value="<?= (int)$s['id'] ?>"><?= $h($s['name']) ?></option><?php } ?></select></div>
                <div class="form-group"><label for="rs-route">Area / Route</label><input id="rs-route" name="route_name" class="form-control form-control-sm" maxlength="150" list="rs-routes" placeholder="e.g. Mirpur 10 — Pallabi"><datalist id="rs-routes"><?php foreach ($routes as $r) { ?><option value="<?= $h($r['route_name']) ?>"><?php } ?></datalist></div>
                <button class="btn btn-primary btn-block mt-1"><i class="fas fa-plus mr-1"></i>Open Sheet</button>
                <?php if (!$staff) { ?><small class="text-danger d-block mt-2">Add the SR and driver in Staff Manage first.</small><?php } ?>
            </form>
        </div></div>
    </div>
    <div class="col-lg-9">
        <div class="card"><div class="card-header d-flex flex-wrap align-items-center" style="gap:.5rem"><h3 class="card-title mb-0">Wholesale Distribution</h3>
            <div class="btn-group btn-group-sm ml-auto"><a class="btn btn-outline-secondary<?= $status === '' ? ' active' : '' ?>" href="route_sheets.php">All</a><a class="btn btn-outline-secondary<?= $status === 'open' ? ' active' : '' ?>" href="?status=open">Open</a><a class="btn btn-outline-secondary<?= $status === 'settled' ? ' active' : '' ?>" href="?status=settled">Settled</a></div>
            <a class="btn btn-sm btn-outline-primary" href="<?= $h(app_path('reports/route_sales_report.php')) ?>"><i class="fas fa-chart-bar mr-1"></i>Report</a></div>
        <div class="card-body"><div class="table-responsive">
            <table class="table table-bordered table-striped table-sm mb-0" id="route-sheets-table">
                <thead><tr><th>Date</th><th>Sheet No</th><th>SR / Driver</th><th>Route</th><th class="text-right">Sale Value</th><th class="text-right">SR Due</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php while ($sheets && ($row = mysqli_fetch_assoc($sheets))) { $due_left = (float)$row['sr_due'] - (float)$row['sr_due_paid']; ?>
                    <tr>
                        <td data-order="<?= $h($row['sheet_date']) ?>"><?= $h(date('d-m-Y', strtotime((string)$row['sheet_date']))) ?></td>
                        <td><a href="route_sheet.php?id=<?= (int)$row['id'] ?>"><?= $h($row['sheet_no']) ?></a></td>
                        <td><?= $h($row['sr_name'] ?? '-') ?><?php if (trim((string)$row['driver_name']) !== '') { ?><br><small class="text-muted">Driver: <?= $h($row['driver_name']) ?></small><?php } ?></td>
                        <td><?= $h($row['route_name']) ?></td>
                        <td class="text-right"><?= $row['status'] === 'settled' ? number_format((float)$row['sale_value'], 2) : '-' ?></td>
                        <td class="text-right <?= $due_left > 0.009 ? 'text-danger font-weight-bold' : '' ?>"><?= $row['status'] === 'settled' ? number_format(max(0, $due_left), 2) : '-' ?></td>
                        <td><?= $row['status'] === 'settled' ? '<span class="badge badge-success">Settled</span>' : '<span class="badge badge-warning">Open</span>' ?></td>
                        <td class="text-nowrap"><a class="btn btn-primary btn-xs" href="route_sheet.php?id=<?= (int)$row['id'] ?>">Open</a> <a class="btn btn-success btn-xs" target="_blank" href="route_sheet_print.php?id=<?= (int)$row['id'] ?>"><i class="fas fa-print"></i></a></td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        </div></div></div>
    </div>
</div>
</div></section>
<?php $page_script = ($page_script ?? '') . '<script>$(function(){ if($.fn.DataTable) $("#route-sheets-table").DataTable({order:[[0,"desc"]],pageLength:25,language:{emptyTable:"No distribution sheets yet. Open one on the left."}}); });</script>'; ?>
<?php require_once '../includes/footer.php'; ?>
