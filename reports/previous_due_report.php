<?php
// Previous Due Report: every previous (opening) due entry of customers, with what has been paid
// and what is still due. The Previous Due page shows only the last 7 and links here (More).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/customer_opening_due_helper.php';

if (is_agent_user()) {
    header('Location: ' . app_path('sales/invoice_list.php'));
    exit;
}

$user_id = (int)$_SESSION['user_id'];
ensure_customer_opening_due_tables($conn);

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$valid_date = static function ($value) { $d = DateTime::createFromFormat('!Y-m-d', (string)$value); return $d && $d->format('Y-m-d') === $value ? $value : ''; };
// Full history by default; dates narrow it.
$from = $valid_date($_GET['from'] ?? '');
$to = $valid_date($_GET['to'] ?? '');
if ($from !== '' && $to !== '' && $from > $to) [$from, $to] = [$to, $from];
$status = in_array($_GET['status'] ?? '', ['due', 'paid', 'advance'], true) ? $_GET['status'] : '';

$where = 'od.user_id=' . $user_id . stock_customer_scope($conn, 'od');
if ($from !== '') $where .= " AND od.entry_date >= '" . mysqli_real_escape_string($conn, $from) . "'";
if ($to !== '') $where .= " AND od.entry_date <= '" . mysqli_real_escape_string($conn, $to) . "'";
if ($status === 'due') $where .= ' AND od.amount > 0 AND od.due_amount > 0.009';
if ($status === 'paid') $where .= ' AND od.amount > 0 AND od.due_amount <= 0.009';
if ($status === 'advance') $where .= ' AND od.amount < 0';

$rows = mysqli_fetch_all(mysqli_query($conn, "SELECT od.id, od.customer_id, od.due_no, od.entry_date, od.amount, od.paid_amount, od.due_amount, od.notes,
        c.customer_name, c.phone, c.customer_code
    FROM customer_opening_dues od
    INNER JOIN customers c ON c.id = od.customer_id AND c.user_id = od.user_id
    WHERE {$where}
    ORDER BY od.entry_date DESC, od.id DESC"), MYSQLI_ASSOC);

$total = $paid = $due = 0.0;
foreach ($rows as $row) {
    if ((float)$row['amount'] < 0) continue; // An advance is not a due.
    $total += (float)$row['amount'];
    $paid += (float)$row['paid_amount'];
    $due += (float)$row['due_amount'];
}
$money = static function ($value) { $value = round((float)$value, 2); return number_format($value, abs($value - round($value)) < 0.005 ? 0 : 2); };
?>
<section class="content"><div class="container-fluid">
<div class="card report-filter"><div class="card-header d-flex align-items-center"><h3 class="card-title"><i class="fas fa-history mr-2"></i>Previous Due Report</h3>
    <a href="<?= $h(app_path('sales/opening_due_entry.php')) ?>" class="btn btn-primary btn-sm ml-auto"><i class="fas fa-plus mr-1"></i>Add Previous Due</a></div>
<div class="card-body">
<form method="get"><div class="row align-items-end">
    <div class="col-md-3 form-group"><label for="pd-from">From</label><input id="pd-from" type="date" name="from" class="form-control" value="<?= $h($from) ?>"></div>
    <div class="col-md-3 form-group"><label for="pd-to">To</label><input id="pd-to" type="date" name="to" class="form-control" value="<?= $h($to) ?>"></div>
    <div class="col-md-3 form-group"><label for="pd-status">Status</label><select id="pd-status" name="status" class="form-control">
        <option value="">All</option>
        <option value="due" <?= $status === 'due' ? 'selected' : '' ?>>Due</option>
        <option value="paid" <?= $status === 'paid' ? 'selected' : '' ?>>Paid</option>
        <option value="advance" <?= $status === 'advance' ? 'selected' : '' ?>>Advance</option>
    </select></div>
    <div class="col-md-3 form-group"><button class="btn btn-primary btn-block"><i class="fas fa-search mr-1"></i>Search</button></div>
</div></form>
<div class="row">
    <div class="col-md-4"><div class="small-box bg-info mb-2"><div class="inner"><h3><?= $h($money($total)) ?></h3><p>Total previous due (<?= count($rows) ?> entr<?= count($rows) === 1 ? 'y' : 'ies' ?>)</p></div><div class="icon"><i class="fas fa-file-invoice"></i></div></div></div>
    <div class="col-md-4"><div class="small-box bg-success mb-2"><div class="inner"><h3><?= $h($money($paid)) ?></h3><p>Paid</p></div><div class="icon"><i class="fas fa-hand-holding-usd"></i></div></div></div>
    <div class="col-md-4"><div class="small-box <?= $due > 0.009 ? 'bg-danger' : 'bg-secondary' ?> mb-2"><div class="inner"><h3><?= $h($money($due)) ?></h3><p>Still due</p></div><div class="icon"><i class="fas fa-hourglass-half"></i></div></div></div>
</div>
</div></div>

<div class="card"><div class="card-body">
<div class="table-responsive">
<table id="previous-due-report" class="table table-bordered table-striped mb-0">
<thead><tr><th style="width:110px">Date</th><th style="width:26%">Reference</th><th style="width:20%">Customer</th><th class="text-right" style="width:11%">Total</th><th class="text-right" style="width:11%">Paid</th><th class="text-right" style="width:11%">Due</th><th>Action</th></tr></thead>
<tbody>
<?php foreach ($rows as $row) { $advance = (float)$row['amount'] < 0; ?>
<tr>
    <td class="text-nowrap" data-order="<?= $h($row['entry_date']) ?>"><?= $h(app_date($row['entry_date'])) ?></td>
    <td><a href="<?= $h(app_path('sales/print_opening_due.php?id=' . (int)$row['id'])) ?>" target="_blank" title="Print"><?= $h($row['due_no']) ?></a><?php if (trim((string)$row['notes']) !== '') { ?><br><small class="text-muted"><?= $h($row['notes']) ?></small><?php } ?></td>
    <td><?= $h($row['customer_name']) ?><?php if (trim((string)$row['phone']) !== '') { ?><br><small class="text-muted"><?= $h($row['phone']) ?></small><?php } ?></td>
    <td class="text-right"><?= $h($money($row['amount'])) ?></td>
    <td class="text-right"><?= $h($money($row['paid_amount'])) ?></td>
    <td class="text-right"><?php if ($advance) { ?><span class="text-success font-weight-bold" title="Advance: the customer is to get this back">Advance <?= $h($money(abs((float)$row['amount']))) ?></span><?php } else { ?><?= $h($money($row['due_amount'])) ?><?php } ?></td>
    <td class="text-nowrap"><?php if ((float)$row['due_amount'] > 0.009) { ?><a href="<?= $h(app_path('sales/payment_entry.php?customer_id=' . (int)$row['customer_id'])) ?>" class="btn btn-primary btn-sm" title="Receive payment">Pay</a><?php } elseif (!$advance) { ?><span class="badge badge-success">Paid</span><?php } ?>
        <a href="<?= $h(app_path('customers/customer_ledger.php?id=' . (int)$row['customer_id'])) ?>" class="btn btn-success btn-sm" title="Customer ledger">Ledger</a></td>
</tr>
<?php } ?>
</tbody>
</table>
</div>
</div></div>
</div></section>
<?php $page_script = ($page_script ?? '') . '<script>$(function(){ if($.fn.DataTable && document.getElementById("previous-due-report")) $("#previous-due-report").DataTable({order:[[0,"desc"]],pageLength:25,autoWidth:false,language:{emptyTable:"No previous due entries."}}); });</script>'; ?>
<?php require_once '../includes/footer.php'; ?>
