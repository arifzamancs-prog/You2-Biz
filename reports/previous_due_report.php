<?php
// Previous Due Report: every previous (opening) due entry of customers, with what has been paid
// and what is still due. The Previous Due page shows only the last 7 and links here (More).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/customer_opening_due_helper.php';
require_once '../includes/printing_helper.php';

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

$total = $paid = $due = $advance_total = 0.0;
$due_entries = $advance_entries = 0;
foreach ($rows as $row) {
    if ((float)$row['amount'] < 0) { $advance_total += abs((float)$row['amount']); $advance_entries++; continue; } // An advance is not a due.
    $due_entries++;
    $total += (float)$row['amount'];
    $paid += (float)$row['paid_amount'];
    $due += (float)$row['due_amount'];
}
// Net: what is still due after the customers' advances (below zero: more advance than due).
$net = round($due - $advance_total, 2);
$net_label = $net < 0 ? 'Net Advance' : 'Net Due';
$company_profile = printing_company_profile_data($conn);
$money = static function ($value) { $value = round((float)$value, 2); return number_format($value, abs($value - round($value)) < 0.005 ? 0 : 2); };
?>
<section class="content"><div class="container-fluid">
<div class="card report-filter"><div class="card-header d-flex align-items-center"><h3 class="card-title"><i class="fas fa-history mr-2"></i>Previous Due Report</h3>
    <button type="button" onclick="window.print()" class="btn btn-info btn-sm ml-auto"><i class="fas fa-print mr-1"></i>Print</button></div>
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
</div></div>

<?php // Summary: what was entered as previous due, what is paid of it, what is left of it, the advances,
// and the net (due left − advance). ?>
<div class="row pd-summary">
    <div class="col-6 col-md-4 col-xl"><div class="small-box bg-info mb-3"><div class="inner"><h3><?= $h($money($total)) ?></h3><p>Previous Due (<?= $due_entries ?> entr<?= $due_entries === 1 ? 'y' : 'ies' ?>)</p></div><div class="icon"><i class="fas fa-file-invoice"></i></div></div></div>
    <div class="col-6 col-md-4 col-xl"><div class="small-box bg-success mb-3"><div class="inner"><h3><?= $h($money($paid)) ?></h3><p>Paid</p></div><div class="icon"><i class="fas fa-hand-holding-usd"></i></div></div></div>
    <div class="col-6 col-md-4 col-xl"><div class="small-box <?= $due > 0.009 ? 'bg-danger' : 'bg-secondary' ?> mb-3"><div class="inner"><h3><?= $h($money($due)) ?></h3><p>Due Left (before advance)</p></div><div class="icon"><i class="fas fa-hourglass-half"></i></div></div></div>
    <div class="col-6 col-md-4 col-xl"><div class="small-box bg-teal mb-3" style="background:#0f766e!important;color:#fff"><div class="inner"><h3><?= $h($money($advance_total)) ?></h3><p>Advance (<?= $advance_entries ?> entr<?= $advance_entries === 1 ? 'y' : 'ies' ?>)</p></div><div class="icon"><i class="fas fa-wallet"></i></div></div></div>
    <div class="col-12 col-md-8 col-xl"><div class="small-box mb-3" style="background:<?= $net < 0 ? '#0f766e' : '#7f1d1d' ?>!important;color:#fff"><div class="inner"><h3><?= $h($money(abs($net))) ?></h3><p><?= $h($net_label) ?> (Due Left − Advance)</p></div><div class="icon"><i class="fas fa-balance-scale"></i></div></div></div>
</div>

<div class="card"><div class="card-body">
<div class="report-print-header d-none">
    <h2><?= $h($company_profile['name']) ?></h2>
    <div><?= $h($company_profile['address']) ?></div>
    <div>Phone: <?= $h($company_profile['phone']) ?><?= trim((string)$company_profile['email']) !== '' ? ' | Email: ' . $h($company_profile['email']) : '' ?></div>
    <div class="report-print-title">Previous Due Report</div>
    <div class="report-print-range">Date: <?= $h($from !== '' ? app_date($from) : 'Start') ?> to <?= $h($to !== '' ? app_date($to) : 'Today') ?><?= $status !== '' ? ' | Status: ' . $h(ucfirst($status)) : '' ?></div>
    <div class="report-print-totals">Previous Due: <?= $h($money($total)) ?> &nbsp;|&nbsp; Paid: <?= $h($money($paid)) ?> &nbsp;|&nbsp; Due Left: <?= $h($money($due)) ?> &nbsp;|&nbsp; Advance: <?= $h($money($advance_total)) ?> &nbsp;|&nbsp; <?= $h($net_label) ?>: <?= $h($money(abs($net))) ?></div>
</div>
<div class="table-responsive">
<table id="previous-due-report" class="table table-bordered table-striped mb-0">
<?php // As the Customer Due/Advance List (Previous Due/Advance page): SL No., Due and Advance in their own columns. ?>
<thead><tr><th style="width:1%">SL No.</th><th style="width:110px">Date</th><th style="width:15%">Reference</th><th style="width:27%">Customer</th><th class="text-right" style="width:9%">Total</th><th class="text-right" style="width:9%">Paid</th><th class="text-right" style="width:9%">Due</th><th class="text-right" style="width:9%">Advance</th></tr></thead>
<tbody>
<?php $row_sl = 0; foreach ($rows as $row) { $advance = (float)$row['amount'] < 0; $row_sl++; ?>
<tr>
    <td><?= $row_sl ?></td>
    <td class="text-nowrap" data-order="<?= $h($row['entry_date']) ?>"><?= $h(app_date($row['entry_date'])) ?></td>
    <td><a href="<?= $h(app_path('sales/print_opening_due.php?id=' . (int)$row['id'])) ?>" target="_blank" title="Print"><?= $h($row['due_no']) ?></a><?php if (trim((string)$row['notes']) !== '') { ?><br><small class="text-muted"><?= $h($row['notes']) ?></small><?php } ?></td>
    <td><a href="<?= $h(app_path('customers/customer_ledger.php?id=' . (int)$row['customer_id'])) ?>" title="Customer ledger"><strong><?= $h($row['customer_name']) ?></strong></a><?php if (trim((string)$row['phone']) !== '') { ?>, <span class="text-muted">Phone: <?= $h($row['phone']) ?></span><?php } ?></td>
    <?php // A due entry: Total / Paid / Due. An advance entry: only its Advance (payments never go against it). ?>
    <td class="text-right"><?= $advance ? '<span class="text-muted">-</span>' : $h($money($row['amount'])) ?></td>
    <td class="text-right"><?= $advance ? '<span class="text-muted">-</span>' : $h($money($row['paid_amount'])) ?></td>
    <td class="text-right"><?php if (!$advance && (float)$row['due_amount'] > 0.009) { ?><strong class="text-danger"><?= $h($money($row['due_amount'])) ?></strong><?php } else { ?><span class="text-muted">-</span><?php } ?></td>
    <td class="text-right"><?php if ($advance) { ?><strong style="color:#0f766e"><?= $h($money(abs((float)$row['amount']))) ?></strong><?php } else { ?><span class="text-muted">-</span><?php } ?></td>
</tr>
<?php } ?>
</tbody>
<?php // Totals of every entry in the report (all pages), and the net after the advances. ?>
<tfoot>
<tr><th colspan="4" class="text-right">Total (all <?= count($rows) ?> entr<?= count($rows) === 1 ? 'y' : 'ies' ?>)</th><th class="text-right"><?= $h($money($total)) ?></th><th class="text-right"><?= $h($money($paid)) ?></th><th class="text-right text-danger"><?= $h($money($due)) ?></th><th class="text-right" style="color:#0f766e"><?= $h($money($advance_total)) ?></th></tr>
<tr><th colspan="6" class="text-right"><?= $h($net_label) ?> (Due Left − Advance)</th><th colspan="2" class="text-right" style="color:<?= $net < 0 ? '#0f766e' : '#b91c1c' ?>;font-size:1.05rem"><?= $h($money(abs($net))) ?></th></tr>
</tfoot>
</table>
</div>
</div></div>
</div></section>
<?php $page_script = ($page_script ?? '') . '<script>$(function(){ if($.fn.DataTable && document.getElementById("previous-due-report")){ var pdTable = $("#previous-due-report").DataTable({order:[],pageLength:25,autoWidth:false,language:{emptyTable:"No previous due entries."}}); var pdLen = 25; /* Print: every row, not one page of the list. */ window.addEventListener("beforeprint", function(){ pdLen = pdTable.page.len(); pdTable.page.len(-1).draw(false); }); window.addEventListener("afterprint", function(){ pdTable.page.len(pdLen).draw(false); }); } });</script>
<style>
@page{ size:A4 portrait; margin:12mm; }
#previous-due-report tfoot th{background:#f1f5f9}
@media print{
    html,body{background:#fff!important;color:#172033!important;font-family:Arial,sans-serif;font-size:10px}
    .main-header,.main-sidebar,.main-footer,.report-filter,.pd-summary,.dataTables_length,.dataTables_filter,.dataTables_info,.dataTables_paginate{display:none!important}
    .content-wrapper,.content,.container-fluid{margin:0!important;padding:0!important;max-width:none!important;width:100%!important}
    .card{border:none!important;box-shadow:none!important}
    .card-body{padding:0!important}
    .table-responsive{overflow:visible!important}
    .report-print-header{display:block!important;text-align:center;border-bottom:2px solid #1d4ed8;margin-bottom:12px;padding-bottom:9px}
    .report-print-header h2{font-size:22px;font-weight:700;margin:0 0 4px;color:#102a43}
    .report-print-title{font-size:15px;font-weight:800;letter-spacing:.08em;margin-top:10px;text-transform:uppercase;color:#1e3a5f}
    .report-print-range,.report-print-totals{font-size:10px;color:#64748b;margin-top:3px}
    .report-print-totals{color:#172033;font-weight:700}
    #previous-due-report{border-collapse:collapse!important;width:100%!important;font-size:10px}
    #previous-due-report thead{display:table-header-group}
    #previous-due-report tr{page-break-inside:avoid}
    #previous-due-report th,#previous-due-report td{border:1px solid #cbd5e1!important;padding:6px 7px!important}
    #previous-due-report th{background:#eaf1fb!important;color:#1e3a5f!important;text-transform:uppercase;font-size:9px}
    #previous-due-report tfoot th{background:#dbeafe!important}
    #previous-due-report a{color:#172033!important;text-decoration:none}
}
</style>'; ?>
<?php require_once '../includes/footer.php'; ?>
