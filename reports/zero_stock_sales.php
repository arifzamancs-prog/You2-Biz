<?php
// Zero Stock Sales: products sold when the branch had no stock (Sell at Zero Stock, a Super Admin
// setting for Inventory & Sales / Fashion Retail). Each line shows how much was sold without stock,
// how much later stock (vendor purchase, transfer, return …) has filled, and what is still pending.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/branch_context_helper.php';
require_once '../includes/fifo_inventory_helper.php';
require_once '../includes/negative_stock_helper.php';

$user_id = (int)$_SESSION['user_id'];
if (!negative_stock_enabled($conn, $user_id) && !negative_stock_has_history($conn, $user_id)) {
    header('Location: ' . app_path('dashboard.php?error=' . rawurlencode('Sell at Zero Stock is not active for this company.')));
    exit;
}

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$valid_date = static function ($value) { $d = DateTime::createFromFormat('!Y-m-d', (string)$value); return $d && $d->format('Y-m-d') === $value ? $value : ''; };
// This month by default.
$from = $valid_date($_GET['from'] ?? '') ?: date('Y-m-01');
$to = $valid_date($_GET['to'] ?? '') ?: date('Y-m-d');
if ($from > $to) [$from, $to] = [$to, $from];
$status = in_array($_GET['status'] ?? '', ['pending', 'adjusted'], true) ? $_GET['status'] : '';
$show_branch = company_multi_branch_enabled($conn, $user_id);

$status_sql = $status === 'pending' ? ' AND sb.remaining_quantity < -0.0001' : ($status === 'adjusted' ? ' AND sb.remaining_quantity >= -0.0001' : '');
$stmt = mysqli_prepare($conn, "SELECT sb.id, sb.batch_date, sb.variant_name, sb.quantity, sb.remaining_quantity, sb.unit_cost,
        p.product_name, p.sku, i.id AS invoice_id, i.invoice_no, i.customer_name, ii.quantity AS line_qty, ii.cost_amount,
        COALESCE(NULLIF(b.branch_name, ''), 'Head Office') AS branch_name
    FROM stock_batches sb
    INNER JOIN invoice_items ii ON ii.id = sb.source_id
    INNER JOIN invoices i ON i.id = ii.invoice_id AND i.user_id = sb.user_id
    LEFT JOIN products p ON p.id = sb.product_id
    LEFT JOIN branches b ON b.id = sb.branch_id
    WHERE sb.user_id = ? AND sb.source_type = 'stock_shortage' AND sb.batch_date BETWEEN ? AND ?" . branch_scope_sql($conn, 'sb') . $status_sql . "
    ORDER BY sb.id DESC");
mysqli_stmt_bind_param($stmt, 'iss', $user_id, $from, $to);
mysqli_stmt_execute($stmt);
$rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);

$total_short = $total_pending = 0.0;
$pending_lines = 0;
foreach ($rows as &$row) {
    $row['short'] = -(float)$row['quantity'];
    $row['pending'] = max(0, -(float)$row['remaining_quantity']);
    $row['filled'] = max(0, $row['short'] - $row['pending']);
    $total_short += $row['short'];
    $total_pending += $row['pending'];
    if ($row['pending'] > 0.0001) $pending_lines++;
}
unset($row);
$qty = static fn($v) => rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
?>
<section class="content"><div class="container-fluid">
<div class="card report-filter"><div class="card-header"><h3 class="card-title"><i class="fas fa-box-open mr-2"></i>Zero Stock Sales</h3></div><div class="card-body">
<p class="text-muted small mb-3">Products sold when the branch had no stock. The stock went below zero; stock that comes in later (a vendor purchase, a transfer, a return) fills it first, and the sale's cost is then set from that stock's real cost.</p>
<form method="get"><div class="row align-items-end">
    <div class="col-md-3 form-group"><label for="zs-from">From</label><input id="zs-from" type="date" name="from" class="form-control" value="<?= $h($from) ?>"></div>
    <div class="col-md-3 form-group"><label for="zs-to">To</label><input id="zs-to" type="date" name="to" class="form-control" value="<?= $h($to) ?>"></div>
    <div class="col-md-3 form-group"><label for="zs-status">Status</label><select id="zs-status" name="status" class="form-control">
        <option value="">All</option>
        <option value="pending" <?= $status === 'pending' ? 'selected' : '' ?>>Pending (stock not in yet)</option>
        <option value="adjusted" <?= $status === 'adjusted' ? 'selected' : '' ?>>Adjusted</option>
    </select></div>
    <div class="col-md-3 form-group"><button class="btn btn-primary btn-block"><i class="fas fa-search mr-1"></i>Search</button></div>
</div></form>
<div class="row">
    <div class="col-md-4"><div class="small-box bg-info mb-2"><div class="inner"><h3><?= count($rows) ?></h3><p>Lines sold at zero stock</p></div><div class="icon"><i class="fas fa-receipt"></i></div></div></div>
    <div class="col-md-4"><div class="small-box bg-secondary mb-2"><div class="inner"><h3><?= $h($qty($total_short)) ?></h3><p>Qty sold without stock</p></div><div class="icon"><i class="fas fa-box-open"></i></div></div></div>
    <div class="col-md-4"><div class="small-box <?= $total_pending > 0.0001 ? 'bg-danger' : 'bg-success' ?> mb-2"><div class="inner"><h3><?= $h($qty($total_pending)) ?></h3><p>Qty still pending (<?= $pending_lines ?> line<?= $pending_lines === 1 ? '' : 's' ?>)</p></div><div class="icon"><i class="fas fa-hourglass-half"></i></div></div></div>
</div>
</div></div>

<div class="card"><div class="card-body">
<div class="table-responsive">
<table id="zero-stock-sales" class="table table-bordered table-striped table-sm mb-0">
<thead><tr>
    <th>Date</th><th>Invoice</th><?php if ($show_branch) { ?><th>Branch</th><?php } ?><th>Product</th>
    <th class="text-right">Sold without stock</th><th class="text-right">Adjusted</th><th class="text-right">Pending</th><th>Status</th>
</tr></thead>
<tbody>
<?php foreach ($rows as $row) {
    $pending = $row['pending'] > 0.0001;
    $partly = $pending && $row['filled'] > 0.0001; ?>
<tr>
    <td data-order="<?= $h($row['batch_date']) ?>"><?= $h(date('d-m-Y', strtotime((string)$row['batch_date']))) ?></td>
    <td><a href="<?= $h(app_path('sales/print_invoice.php?id=' . (int)$row['invoice_id'])) ?>" target="_blank"><?= $h($row['invoice_no']) ?></a><?php if (trim((string)$row['customer_name']) !== '') { ?><br><small class="text-muted"><?= $h($row['customer_name']) ?></small><?php } ?></td>
    <?php if ($show_branch) { ?><td><?= $h($row['branch_name']) ?></td><?php } ?>
    <td><?= $h($row['product_name'] ?? 'Product') ?><?= trim((string)$row['variant_name']) !== '' ? ' (' . $h($row['variant_name']) . ')' : '' ?><?php if (trim((string)$row['sku']) !== '') { ?><br><small class="text-muted">Code: <?= $h($row['sku']) ?></small><?php } ?></td>
    <td class="text-right"><?= $h($qty($row['short'])) ?></td>
    <td class="text-right"><?= $h($qty($row['filled'])) ?></td>
    <td class="text-right <?= $pending ? 'text-danger font-weight-bold' : '' ?>"><?= $h($qty($row['pending'])) ?></td>
    <td><?php if (!$pending) { ?><span class="badge badge-success">Adjusted</span><?php } elseif ($partly) { ?><span class="badge badge-warning">Partly adjusted</span><?php } else { ?><span class="badge badge-danger">Pending</span><?php } ?></td>
</tr>
<?php } ?>
</tbody>
</table>
</div>
</div></div>
</div></section>
<?php $page_script = ($page_script ?? '') . '<script>$(function(){ if($.fn.DataTable && document.getElementById("zero-stock-sales")) $("#zero-stock-sales").DataTable({order:[[0,"desc"]],pageLength:25,language:{emptyTable:"No zero-stock sales in this period."}}); });</script>'; ?>
<?php require_once '../includes/footer.php'; ?>
