<?php
// Customer Due Report. At the top, right now: every customer who still owes (Due) and every one
// with an advance (the company owes them), each list printable on its own, the same figures as
// the Customer Ledger (invoices + previous due / advance entries - payments). Below: every
// previous (opening) due entry, with what has been paid and what is still due (the Previous
// Due page links here: More).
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
<<<<<<< HEAD
// Right now: each customer's balance, as the Customer Ledger and the Previous Due/Advance list.
$balance_rows = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM (
        SELECT c.id AS customer_id, c.customer_code, c.customer_name, c.phone, c.address,
               COALESCE(inv.total, 0) + COALESCE(od.total, 0) AS total_amount,
               COALESCE(pay.paid, 0) AS paid_amount,
               COALESCE(inv.total, 0) + COALESCE(od.total, 0) - COALESCE(pay.paid, 0) AS balance
        FROM customers c
        LEFT JOIN (SELECT customer_id, SUM(total_amount) AS total FROM invoices WHERE user_id={$user_id} AND accounting_status='posted' GROUP BY customer_id) inv ON inv.customer_id = c.id
        LEFT JOIN (SELECT customer_id, SUM(amount) AS total FROM customer_opening_dues WHERE user_id={$user_id} GROUP BY customer_id) od ON od.customer_id = c.id
        LEFT JOIN (SELECT customer_id, SUM(amount) AS paid FROM customer_payments WHERE user_id={$user_id} GROUP BY customer_id) pay ON pay.customer_id = c.id
        WHERE c.user_id={$user_id}
    ) t
    WHERE ABS(t.balance) > 0.009
    ORDER BY ABS(t.balance) DESC, t.customer_name"), MYSQLI_ASSOC);
$now_due = array_values(array_filter($balance_rows, fn($r) => (float)$r['balance'] > 0.009));
$now_advance = array_values(array_filter($balance_rows, fn($r) => (float)$r['balance'] < -0.009));
$now_due_sum = array_sum(array_map(fn($r) => (float)$r['balance'], $now_due));
$now_advance_sum = -array_sum(array_map(fn($r) => (float)$r['balance'], $now_advance));
=======
// Net: what is still due after the customers' advances (below zero: more advance than due).
$net = round($due - $advance_total, 2);
$net_label = $net < 0 ? 'Net Advance' : 'Net Due';
>>>>>>> 6ddedf9fedf80abdcd69681097443c200be6ea75
$company_profile = printing_company_profile_data($conn);
$money = static function ($value) { $value = round((float)$value, 2); return number_format($value, abs($value - round($value)) < 0.005 ? 0 : 2); };
?>
<section class="content"><div class="container-fluid">
<?php // Company heading of every print. ?>
<div class="report-print-header d-none">
    <h2><?= $h($company_profile['name']) ?></h2>
    <div><?= $h($company_profile['address']) ?></div>
    <div>Phone: <?= $h($company_profile['phone']) ?><?= trim((string)$company_profile['email']) !== '' ? ' | Email: ' . $h($company_profile['email']) : '' ?></div>
</div>
<div class="card report-filter"><div class="card-header d-flex align-items-center flex-wrap" style="gap:.4rem"><h3 class="card-title mr-auto"><i class="fas fa-history mr-2"></i>Customer Due Report <small class="text-muted">(as of <?= $h(app_date(date('Y-m-d'))) ?>)</small></h3>
    <button type="button" class="btn btn-danger btn-sm pd-print" data-print="due"><i class="fas fa-print mr-1"></i>Print Due List</button>
    <button type="button" class="btn btn-success btn-sm pd-print" data-print="advance"><i class="fas fa-print mr-1"></i>Print Advance List</button>
    <button type="button" class="btn btn-info btn-sm pd-print" data-print="both"><i class="fas fa-print mr-1"></i>Print Both</button></div></div>

<?php // Right now: customers who owe (Due) and customers with an advance, each its own list. ?>
<?php foreach ([['due', $now_due, $now_due_sum, 'Customers with Due', 'danger', 'fa-hand-holding-usd', 'Due', 'No customer has any due now.'], ['advance', $now_advance, $now_advance_sum, 'Customers with Advance', 'success', 'fa-wallet', 'Advance', 'No customer has an advance now.']] as [$sec_key, $sec_rows, $sec_sum, $sec_title, $sec_color, $sec_icon, $sec_word, $sec_empty]) { ?>
<div class="card pd-now pd-now-<?= $sec_key ?>" style="border-top:3px solid var(--<?= $sec_color ?>)">
    <div class="card-header"><h3 class="card-title"><i class="fas <?= $sec_icon ?> mr-2 text-<?= $sec_color ?>"></i><?= $h($sec_title) ?>
        <span class="pd-sep">||</span><?= count($sec_rows) ?> customer<?= count($sec_rows) === 1 ? '' : 's' ?>
        <span class="pd-sep">||</span><?= $h($sec_word) ?>: <strong class="text-<?= $sec_color ?>"><?= $h($money($sec_sum)) ?></strong></h3></div>
    <div class="card-body">
        <div class="report-print-title d-none"><?= $h($sec_title) ?></div>
        <div class="report-print-range d-none">As of <?= $h(app_date(date('Y-m-d'))) ?> | <?= count($sec_rows) ?> customer<?= count($sec_rows) === 1 ? '' : 's' ?> | Total <?= $h($sec_word) ?>: <?= $h($money($sec_sum)) ?></div>
        <div class="table-responsive">
        <table id="pd-now-<?= $sec_key ?>-table" class="table table-bordered table-striped table-sm mb-0 pd-now-table">
            <thead><tr><th style="width:1%">SL No.</th><th style="width:9%">Code</th><th>Customer</th><th style="width:12%">Phone</th><th style="width:20%">Address</th><th class="text-right" style="width:11%">Total</th><th class="text-right" style="width:11%">Paid</th><th class="text-right" style="width:11%"><?= $h($sec_word) ?></th></tr></thead>
            <tbody>
            <?php $sec_sl = 0; foreach ($sec_rows as $row) { $sec_sl++; ?>
            <tr>
                <td><?= $sec_sl ?></td>
                <td><?= $h($row['customer_code']) ?></td>
                <td><a href="<?= $h(app_path('customers/customer_ledger.php?id=' . (int)$row['customer_id'])) ?>" title="Customer ledger"><strong><?= $h($row['customer_name']) ?></strong></a></td>
                <td><?= $h($row['phone']) ?></td>
                <td><?= $h($row['address']) ?></td>
                <td class="text-right"><?= $h($money($row['total_amount'])) ?></td>
                <td class="text-right"><?= $h($money($row['paid_amount'])) ?></td>
                <td class="text-right"><strong class="text-<?= $sec_color ?>"><?= $h($money(abs((float)$row['balance']))) ?></strong></td>
            </tr>
            <?php } ?>
            </tbody>
            <tfoot><tr><th colspan="7" class="text-right">Total <?= $h($sec_word) ?> (<?= count($sec_rows) ?> customer<?= count($sec_rows) === 1 ? '' : 's' ?>)</th><th class="text-right text-<?= $sec_color ?>"><?= $h($money($sec_sum)) ?></th></tr></tfoot>
        </table>
        </div>
        <?php if (!$sec_rows) { ?><div class="text-center text-muted small mt-2 pd-empty"><?= $h($sec_empty) ?></div><?php } ?>
    </div>
</div>
<?php } ?>

<?php // Below: every previous due / advance entry (filtered by date and status). ?>
<div class="card report-filter pd-entries-filter"><div class="card-header d-flex align-items-center"><h3 class="card-title"><i class="fas fa-list mr-2"></i>Previous Due / Advance entries</h3>
    <button type="button" class="btn btn-secondary btn-sm ml-auto pd-print" data-print="entries"><i class="fas fa-print mr-1"></i>Print Entries</button></div>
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

<<<<<<< HEAD
<?php // Summary: what was entered as previous due, what is paid of it, what is still due, and the advances. ?>
<div class="row pd-summary pd-entries">
    <div class="col-6 col-lg-3"><div class="small-box bg-info mb-3"><div class="inner"><h3><?= $h($money($total)) ?></h3><p>Previous Due (<?= $due_entries ?> entr<?= $due_entries === 1 ? 'y' : 'ies' ?>)</p></div><div class="icon"><i class="fas fa-file-invoice"></i></div></div></div>
    <div class="col-6 col-lg-3"><div class="small-box bg-success mb-3"><div class="inner"><h3><?= $h($money($paid)) ?></h3><p>Paid</p></div><div class="icon"><i class="fas fa-hand-holding-usd"></i></div></div></div>
    <div class="col-6 col-lg-3"><div class="small-box <?= $due > 0.009 ? 'bg-danger' : 'bg-secondary' ?> mb-3"><div class="inner"><h3><?= $h($money($due)) ?></h3><p>Still Due</p></div><div class="icon"><i class="fas fa-hourglass-half"></i></div></div></div>
    <div class="col-6 col-lg-3"><div class="small-box bg-teal mb-3" style="background:#0f766e!important;color:#fff"><div class="inner"><h3><?= $h($money($advance_total)) ?></h3><p>Advance (<?= $advance_entries ?> entr<?= $advance_entries === 1 ? 'y' : 'ies' ?>)</p></div><div class="icon"><i class="fas fa-wallet"></i></div></div></div>
=======
<?php // Summary: what was entered as previous due, what is paid of it, what is left of it, the advances,
// and the net (due left − advance). ?>
<div class="row pd-summary">
    <div class="col-6 col-md-4 col-xl"><div class="small-box bg-info mb-3"><div class="inner"><h3><?= $h($money($total)) ?></h3><p>Previous Due (<?= $due_entries ?> entr<?= $due_entries === 1 ? 'y' : 'ies' ?>)</p></div><div class="icon"><i class="fas fa-file-invoice"></i></div></div></div>
    <div class="col-6 col-md-4 col-xl"><div class="small-box bg-success mb-3"><div class="inner"><h3><?= $h($money($paid)) ?></h3><p>Paid</p></div><div class="icon"><i class="fas fa-hand-holding-usd"></i></div></div></div>
    <div class="col-6 col-md-4 col-xl"><div class="small-box <?= $due > 0.009 ? 'bg-danger' : 'bg-secondary' ?> mb-3"><div class="inner"><h3><?= $h($money($due)) ?></h3><p>Due Left (before advance)</p></div><div class="icon"><i class="fas fa-hourglass-half"></i></div></div></div>
    <div class="col-6 col-md-4 col-xl"><div class="small-box bg-teal mb-3" style="background:#0f766e!important;color:#fff"><div class="inner"><h3><?= $h($money($advance_total)) ?></h3><p>Advance (<?= $advance_entries ?> entr<?= $advance_entries === 1 ? 'y' : 'ies' ?>)</p></div><div class="icon"><i class="fas fa-wallet"></i></div></div></div>
    <div class="col-12 col-md-8 col-xl"><div class="small-box mb-3" style="background:<?= $net < 0 ? '#0f766e' : '#7f1d1d' ?>!important;color:#fff"><div class="inner"><h3><?= $h($money(abs($net))) ?></h3><p><?= $h($net_label) ?> (Due Left − Advance)</p></div><div class="icon"><i class="fas fa-balance-scale"></i></div></div></div>
>>>>>>> 6ddedf9fedf80abdcd69681097443c200be6ea75
</div>

<div class="card pd-entries"><div class="card-body">
<div class="pd-entries-print d-none">
    <div class="report-print-title">Previous Due / Advance Entries</div>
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
<?php $page_script = ($page_script ?? '') . '<script>$(function(){ /* Print Due / Advance / Both / Entries: only that part is printed. */ var nowTables = []; if($.fn.DataTable){ $(".pd-now-table").each(function(){ if($(this).find("tbody tr").length) nowTables.push($(this).DataTable({order:[],pageLength:25,autoWidth:false,columnDefs:[{targets:0,orderable:false}]})); }); } $(".pd-print").on("click", function(){ document.body.setAttribute("data-pd-print", $(this).data("print")); window.print(); }); var nowLen = []; window.addEventListener("beforeprint", function(){ nowLen = nowTables.map(function(t){ var l = t.page.len(); t.page.len(-1).draw(false); return l; }); }); window.addEventListener("afterprint", function(){ nowTables.forEach(function(t, i){ t.page.len(nowLen[i]).draw(false); }); document.body.removeAttribute("data-pd-print"); }); if($.fn.DataTable && document.getElementById("previous-due-report")){ var pdTable = $("#previous-due-report").DataTable({order:[],pageLength:25,autoWidth:false,language:{emptyTable:"No previous due entries."}}); var pdLen = 25; /* Print: every row, not one page of the list. */ window.addEventListener("beforeprint", function(){ pdLen = pdTable.page.len(); pdTable.page.len(-1).draw(false); }); window.addEventListener("afterprint", function(){ pdTable.page.len(pdLen).draw(false); }); } });</script>
<style>
@page{ size:A4 portrait; margin:12mm; }
#previous-due-report tfoot th,.pd-now-table tfoot th{background:#f1f5f9}
.pd-sep{color:#adb5bd;margin:0 .45rem}
@media print{
    html,body{background:#fff!important;color:#172033!important;font-family:Arial,sans-serif;font-size:10px}
    .main-header,.main-sidebar,.main-footer,.report-filter,.pd-summary,.dataTables_length,.dataTables_filter,.dataTables_info,.dataTables_paginate{display:none!important}
    .content-wrapper,.content,.container-fluid{margin:0!important;padding:0!important;max-width:none!important;width:100%!important;transition:none!important}
    .card{border:none!important;box-shadow:none!important}
    .card-body{padding:0!important}
    .table-responsive{overflow:visible!important}
    /* Which part: Print Due List / Advance List / Both / Entries (Ctrl+P alone: Both). */
    body:not([data-pd-print]) .pd-entries,body[data-pd-print="both"] .pd-entries,
    body[data-pd-print="due"] .pd-now-advance,body[data-pd-print="due"] .pd-entries,
    body[data-pd-print="advance"] .pd-now-due,body[data-pd-print="advance"] .pd-entries,
    body[data-pd-print="entries"] .pd-now{display:none!important}
    .pd-now .card-header{display:none!important}
    .pd-now .report-print-title,.pd-now .report-print-range,.pd-entries-print{display:block!important;text-align:center}
    .pd-now .report-print-title{margin-top:4px!important}
    .pd-now-advance{margin-top:16px}
    body[data-pd-print="both"] .pd-now-advance{page-break-before:auto}
    .pd-empty{display:block!important}
    .tt-filter,.tt-menu,.tt-grip,.dataTables_wrapper .dropdown{display:none!important}
    .pd-now-table{border-collapse:collapse!important;width:100%!important;font-size:10px}
    .pd-now-table thead{display:table-header-group}
    .pd-now-table tr{page-break-inside:avoid}
    .pd-now-table th,.pd-now-table td{border:1px solid #cbd5e1!important;padding:5px 6px!important}
    .pd-now-table th{background:#eaf1fb!important;color:#1e3a5f!important;text-transform:uppercase;font-size:9px}
    .pd-now-table tfoot th{background:#dbeafe!important}
    .pd-now-table a{color:#172033!important;text-decoration:none}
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
