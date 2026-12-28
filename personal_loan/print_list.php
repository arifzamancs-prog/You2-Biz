<?php
// Personal Loan → Print List: the history (loans and returns) with the same filters as the page.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/personal_loan_helper.php';

personal_loan_require_access($conn);
personal_loan_tables($conn);

$user_id = (int)$_SESSION['user_id'];
$filters = personal_loan_filters($_GET);
$kinds = PERSONAL_LOAN_TYPES;
$rows = personal_loan_rows($conn, $user_id, $filters, $kinds);
$persons = personal_loan_persons($conn, $user_id);
$company = personal_loan_company($conn, $user_id);
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$sums = array_fill_keys($kinds, 0.0);
foreach ($rows as $row) $sums[$row['loan_type']] += (float)$row['amount'];

$filter_text = [];
if ($filters['type'] !== '') $filter_text[] = 'Type: ' . personal_loan_type_label($filters['type']);
if ($filters['person'] > 0 && isset($persons[$filters['person']])) $filter_text[] = 'Person: ' . personal_loan_person_text($persons[$filters['person']]);
if ($filters['from'] !== '' || $filters['to'] !== '') $filter_text[] = 'Date: ' . ($filters['from'] !== '' ? app_date($filters['from']) : '…') . ' to ' . ($filters['to'] !== '' ? app_date($filters['to']) : '…');
if ($filters['q'] !== '') $filter_text[] = 'Search: ' . $filters['q'];
?>
<!doctype html><html><head><meta charset="utf-8"><title>Personal Loan List</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#eef2f7;color:#172033;font-family:Arial,Helvetica,sans-serif;font-size:12.5px}
.toolbar{max-width:1000px;margin:18px auto 0;text-align:right}.toolbar button{background:#1769e0;color:#fff;border:0;border-radius:5px;padding:8px 15px;font-weight:bold;cursor:pointer}
.page{max-width:1000px;margin:12px auto 30px;background:#fff;padding:30px 34px;box-shadow:0 10px 30px rgba(15,23,42,.12)}
.head{display:flex;justify-content:space-between;border-bottom:2px solid #102e58;padding-bottom:12px;margin-bottom:12px}
.company{font-size:21px;font-weight:800;color:#102e58}.muted{color:#667085;font-size:12px;line-height:1.5}.title{font-size:18px;font-weight:800;text-align:right}
table{width:100%;border-collapse:collapse}th{background:#102e58;color:#fff;text-align:left;padding:7px 6px;font-size:11.5px}td{padding:6px;border-bottom:1px solid #dfe6ef;vertical-align:top}
.right{text-align:right}.out{color:#c62828;font-weight:bold}.in{color:#15803d;font-weight:bold}tfoot td{font-weight:bold;border-top:2px solid #102e58}
.sum{display:flex;gap:10px;margin:10px 0}.sum div{flex:1;border:1px solid #d9e1ec;border-radius:6px;padding:8px 10px}.sum b{display:block;font-size:15px;margin-top:2px}
@media print{body{background:#fff}.toolbar{display:none}.page{box-shadow:none;margin:0;max-width:none;padding:0}th{-webkit-print-color-adjust:exact;print-color-adjust:exact}}
</style></head><body>
<div class="toolbar"><button onclick="window.print()">Print</button></div>
<div class="page">
<div class="head"><div><div class="company"><?= $h($company['name'] ?? 'Company'); ?></div><div class="muted"><?= $h($company['address'] ?? ''); ?><?= !empty($company['phone']) ? ' · ' . $h($company['phone']) : ''; ?></div></div>
<div><div class="title">PERSONAL LOAN LIST</div><div class="muted" style="text-align:right">Printed: <?= date('d-m-Y h:i A'); ?><?php if ($filter_text) { ?><br><?= $h(implode(' | ', $filter_text)); ?><?php } ?></div></div></div>
<div class="sum">
    <div>Given<b class="out"><?= $h(personal_loan_money($sums['give'])); ?></b></div>
    <div>Taken<b class="in"><?= $h(personal_loan_money($sums['take'])); ?></b></div>
    <div>Received Back<b class="in"><?= $h(personal_loan_money($sums['return_in'])); ?></b></div>
    <div>Paid Back<b class="out"><?= $h(personal_loan_money($sums['return_out'])); ?></b></div>
</div>
<table><thead><tr><th>SL No.</th><th>Date</th><th>Voucher No</th><th>Person</th><th>Phone</th><th>Type</th><th class="right">Amount</th><th>Return Date</th><th>Note</th></tr></thead><tbody>
<?php $sl = 0; foreach ($rows as $row) { $sl++; $type = (string)$row['loan_type']; $cls = personal_loan_sign($type) > 0 ? 'out' : 'in'; ?>
<tr><td><?= $sl; ?></td><td><?= $h(app_date($row['loan_date'])); ?></td><td><?= $h($row['voucher_no']); ?></td><td><?= $h($row['name'] ?? '-'); ?><?= trim((string)$row['relation']) !== '' ? ' (' . $h($row['relation']) . ')' : ''; ?></td><td><?= $h($row['phone']); ?></td><td class="<?= $cls; ?>"><?= $h(personal_loan_type_label($type)); ?></td><td class="right <?= $cls; ?>"><?= $h(personal_loan_money($row['amount'])); ?></td><td><?= personal_loan_is_return($type) ? '—' : $h(app_date($row['return_date'])); ?></td><td><?= $h($row['note']); ?></td></tr>
<?php } if (!$rows) { ?><tr><td colspan="9" style="text-align:center;color:#667085;padding:18px">Nothing recorded.</td></tr><?php } ?>
</tbody><?php if ($rows) { ?><tfoot><tr><td colspan="9" class="right">Given: <span class="out"><?= $h(personal_loan_money($sums['give'])); ?></span> | Taken: <span class="in"><?= $h(personal_loan_money($sums['take'])); ?></span> | Received Back: <span class="in"><?= $h(personal_loan_money($sums['return_in'])); ?></span> | Paid Back: <span class="out"><?= $h(personal_loan_money($sums['return_out'])); ?></span></td></tr></tfoot><?php } ?></table>
<div style="text-align:center;margin-top:18px;padding-top:8px;border-top:1px solid #e5eaf1;font-size:10.5px;color:#94a3b8">Powered by You2 Technologies</div>
</div>
</body></html>
