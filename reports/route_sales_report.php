<?php
// Route Sales Report: per SR (sheets, sales, commission, expenses, short, SR due), per product
// (taken, invoiced, free, returned, damaged, short) for settled sheets in the date range, and the
// goods still out on open sheets.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/route_sales_helper.php';

$user_id = (int)$_SESSION['user_id'];
if (!route_sales_enabled($conn, $user_id) || is_agent_user()) {
    header('Location: ' . app_path('dashboard.php'));
    exit;
}
route_sales_schema($conn);
require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$m = static fn($v) => number_format((float)$v, 2);
$valid = static function ($v) { $d = DateTime::createFromFormat('!Y-m-d', (string)$v); return $d && $d->format('Y-m-d') === $v ? $v : ''; };
$from = $valid($_GET['from'] ?? '') ?: date('Y-m-01');
$to = $valid($_GET['to'] ?? '') ?: date('Y-m-d');
if ($from > $to) [$from, $to] = [$to, $from];
$branch_id = (int)selected_branch_id($conn, false);
$branch_sql = $branch_id > 0 ? ' AND rs.branch_id=' . $branch_id : '';
$range_sql = " AND rs.sheet_date BETWEEN '" . mysqli_real_escape_string($conn, $from) . "' AND '" . mysqli_real_escape_string($conn, $to) . "'";

// Per SR (settled sheets in the range).
$by_sr = mysqli_fetch_all(mysqli_query($conn, "SELECT rs.sr_staff_id, COALESCE(s.name,'-') sr_name, COUNT(*) sheets, SUM(rs.invoice_total) invoice_total, SUM(rs.collected_amount) collected,
        SUM(rs.commission_amount) commission, SUM(rs.expense_total) expenses, SUM(rs.shortage_value) short_value, SUM(rs.cash_short) cash_short, SUM(rs.sr_due - rs.sr_due_paid) due_left
    FROM route_sheets rs LEFT JOIN staff s ON s.id=rs.sr_staff_id AND s.user_id=rs.user_id
    WHERE rs.user_id={$user_id} AND rs.status='settled'{$branch_sql}{$range_sql}
    GROUP BY rs.sr_staff_id, s.name ORDER BY invoice_total DESC"), MYSQLI_ASSOC);

// Per product (settled sheets in the range).
$by_product = mysqli_fetch_all(mysqli_query($conn, "SELECT p.id, p.product_name, COALESCE(p.package_size,0) pack, SUM(l.phase1_qty + l.phase2_qty) taken, SUM(l.return_qty) returned, SUM(l.damage_qty) damaged,
        SUM(l.shortage_qty) short, SUM(l.writeoff_cost) writeoff, SUM(l.phase1_qty + l.phase2_qty - l.return_qty - l.damage_qty) sold
    FROM route_sheet_lines l INNER JOIN route_sheets rs ON rs.id=l.sheet_id INNER JOIN products p ON p.id=l.product_id
    WHERE rs.user_id={$user_id} AND rs.status='settled'{$branch_sql}{$range_sql}
    GROUP BY p.id, p.product_name, p.package_size ORDER BY p.product_name"), MYSQLI_ASSOC);
$free = [];
$result = mysqli_query($conn, "SELECT ii.product_id, SUM(ii.quantity) q FROM invoice_items ii INNER JOIN invoices i ON i.id=ii.invoice_id INNER JOIN route_sheets rs ON rs.id=i.route_sheet_id
    WHERE rs.user_id={$user_id} AND rs.status='settled' AND ii.unit_price<=0{$branch_sql}{$range_sql} GROUP BY ii.product_id");
while ($result && ($row = mysqli_fetch_assoc($result))) $free[(int)$row['product_id']] = (int)$row['q'];

// Out now: open sheets (any date).
$open_sheets = mysqli_fetch_all(mysqli_query($conn, "SELECT rs.* , COALESCE(s.name,'-') sr_name FROM route_sheets rs LEFT JOIN staff s ON s.id=rs.sr_staff_id AND s.user_id=rs.user_id
    WHERE rs.user_id={$user_id} AND rs.status='open'{$branch_sql} ORDER BY rs.sheet_date, rs.id"), MYSQLI_ASSOC);
?>
<section class="content"><div class="container-fluid">
<?php // Title and the date filter on one short line. ?>
<div class="card report-filter"><div class="card-header py-2 d-flex flex-wrap align-items-center" style="gap:.5rem">
<h3 class="card-title mb-0"><i class="fas fa-truck mr-2"></i>Wholesale Distribution Report</h3>
<form method="get" class="ml-auto d-flex flex-wrap align-items-center" style="gap:.4rem">
    <label for="rr-from" class="mb-0 small font-weight-bold">From</label><input id="rr-from" type="date" name="from" class="form-control form-control-sm" style="width:150px" value="<?= $h($from) ?>">
    <label for="rr-to" class="mb-0 small font-weight-bold">To</label><input id="rr-to" type="date" name="to" class="form-control form-control-sm" style="width:150px" value="<?= $h($to) ?>">
    <button class="btn btn-sm btn-primary"><i class="fas fa-search mr-1"></i>Search</button>
</form>
</div></div>

<div class="card"><div class="card-header"><h3 class="card-title">By SR</h3></div><div class="card-body p-0"><div class="table-responsive">
<table class="table table-bordered table-striped table-sm mb-0">
<thead><tr><th>SR</th><th class="text-right">Sheets</th><th class="text-right">Invoices Total</th><th class="text-right">Collected</th><th class="text-right">Commission</th><th class="text-right">Expenses</th><th class="text-right">Short Pieces</th><th class="text-right">Cash Short</th><th class="text-right">SR Due Left</th></tr></thead>
<tbody>
<?php $tot = ['sheets' => 0, 'invoice_total' => 0, 'collected' => 0, 'commission' => 0, 'expenses' => 0, 'short_value' => 0, 'cash_short' => 0, 'due_left' => 0];
foreach ($by_sr as $r) { foreach ($tot as $k => $v) $tot[$k] += (float)$r[$k]; ?>
<tr><td><?= $h($r['sr_name']) ?></td><td class="text-right"><?= (int)$r['sheets'] ?></td><td class="text-right"><?= $m($r['invoice_total']) ?></td><td class="text-right"><?= $m($r['collected']) ?></td><td class="text-right"><?= $m($r['commission']) ?></td><td class="text-right"><?= $m($r['expenses']) ?></td><td class="text-right"><?= $m($r['short_value']) ?></td><td class="text-right"><?= $m($r['cash_short']) ?></td><td class="text-right <?= (float)$r['due_left'] > 0.009 ? 'text-danger font-weight-bold' : '' ?>"><?= $m(max(0, (float)$r['due_left'])) ?></td></tr>
<?php } ?>
<?php if (!$by_sr) { ?><tr><td colspan="9" class="text-center text-muted">No settled sheets in this period.</td></tr><?php } ?>
</tbody>
<?php if ($by_sr) { ?><tfoot><tr class="font-weight-bold"><td>Total</td><td class="text-right"><?= (int)$tot['sheets'] ?></td><td class="text-right"><?= $m($tot['invoice_total']) ?></td><td class="text-right"><?= $m($tot['collected']) ?></td><td class="text-right"><?= $m($tot['commission']) ?></td><td class="text-right"><?= $m($tot['expenses']) ?></td><td class="text-right"><?= $m($tot['short_value']) ?></td><td class="text-right"><?= $m($tot['cash_short']) ?></td><td class="text-right"><?= $m(max(0, $tot['due_left'])) ?></td></tr></tfoot><?php } ?>
</table></div></div></div>

<div class="card"><div class="card-header"><h3 class="card-title">By Product</h3></div><div class="card-body p-0"><div class="table-responsive">
<table class="table table-bordered table-striped table-sm mb-0">
<thead><tr><th>Product</th><th class="text-right">Taken</th><th class="text-right">Returned</th><th class="text-right">Damage</th><th class="text-right">Sold</th><th class="text-right">Free (in sold)</th><th class="text-right">Short</th><th class="text-right">Damage + Short Cost</th></tr></thead>
<tbody>
<?php foreach ($by_product as $r) { $p = (int)$r['pack']; ?>
<tr><td><?= $h($r['product_name']) ?></td><td class="text-right"><?= $h(route_ctn_pcs($r['taken'], $p)) ?></td><td class="text-right"><?= $h(route_ctn_pcs($r['returned'], $p)) ?></td><td class="text-right"><?= (int)$r['damaged'] ? $h(route_ctn_pcs($r['damaged'], $p)) : '-' ?></td><td class="text-right"><?= $h(route_ctn_pcs($r['sold'], $p)) ?></td><td class="text-right"><?= !empty($free[(int)$r['id']]) ? $h(route_ctn_pcs($free[(int)$r['id']], $p)) : '-' ?></td><td class="text-right <?= (int)$r['short'] > 0 ? 'text-danger' : '' ?>"><?= (int)$r['short'] ? $h(route_ctn_pcs($r['short'], $p)) : '-' ?></td><td class="text-right"><?= $m($r['writeoff']) ?></td></tr>
<?php } ?>
<?php if (!$by_product) { ?><tr><td colspan="8" class="text-center text-muted">No settled sheets in this period.</td></tr><?php } ?>
</tbody></table></div></div></div>

<div class="card"><div class="card-header"><h3 class="card-title">Out Now (open sheets)</h3></div><div class="card-body p-0"><div class="table-responsive">
<table class="table table-bordered table-sm mb-0">
<thead><tr><th>Date</th><th>Sheet</th><th>SR</th><th>Route</th><th>Goods with the SR (taken − invoiced − returned − damage)</th></tr></thead>
<tbody>
<?php foreach ($open_sheets as $s) { $parts = []; foreach (route_sheet_rows($conn, $user_id, $s) as $r) { $out = $r['issued'] - $r['invoiced'] - $r['return'] - $r['damage']; if ($out > 0) $parts[] = $r['product_name'] . ': ' . route_ctn_pcs($out, $r['pack']); } ?>
<tr><td><?= $h(date('d-m-Y', strtotime((string)$s['sheet_date']))) ?></td><td><a href="<?= $h(app_path('sales/route_sheet.php?id=' . (int)$s['id'])) ?>"><?= $h($s['sheet_no']) ?></a></td><td><?= $h($s['sr_name']) ?></td><td><?= $h($s['route_name']) ?></td><td><?= $parts ? $h(implode(' · ', $parts)) : '<span class="text-muted">Nothing out</span>' ?></td></tr>
<?php } ?>
<?php if (!$open_sheets) { ?><tr><td colspan="5" class="text-center text-muted">No open sheets.</td></tr><?php } ?>
</tbody></table></div></div></div>
</div></section>
<?php require_once '../includes/footer.php'; ?>
