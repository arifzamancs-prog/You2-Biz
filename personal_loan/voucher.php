<?php
// Personal Loan voucher: Give, Take, and the returns (Received Back, Paid Back). includes/personal_loan_helper.php
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/personal_loan_helper.php';

personal_loan_require_access($conn);
personal_loan_tables($conn);

$user_id = (int)$_SESSION['user_id'];
$id = (int)($_GET['id'] ?? 0);
$stmt = mysqli_prepare($conn, "SELECT l.*, p.name, p.relation, p.phone, p.address
    FROM personal_loans l LEFT JOIN personal_loan_persons p ON p.id=l.person_id AND p.user_id=l.user_id
    WHERE l.id=? AND l.user_id=? LIMIT 1");
mysqli_stmt_bind_param($stmt, 'ii', $id, $user_id);
mysqli_stmt_execute($stmt);
$loan = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
if (!$loan) die('Voucher not found.');

$type = (string)$loan['loan_type'];
$is_return = personal_loan_is_return($type);
// Money in (Take, Received Back): green; money out (Give, Paid Back): orange.
$is_take = personal_loan_sign($type) < 0;
$text = [
    'give' => ['LOAN GIVEN VOUCHER', 'Loan Given To', 'Personal loan given', 'Received By'],
    'take' => ['LOAN RECEIVED VOUCHER', 'Loan Taken From', 'Personal loan taken', 'Given By'],
    'return_in' => ['LOAN RETURN RECEIVED VOUCHER', 'Loan Returned By', 'Loan paid back (received)', 'Paid By'],
    'return_out' => ['LOAN RETURN PAID VOUCHER', 'Loan Returned To', 'Loan paid back (paid)', 'Received By'],
][$type] ?? ['LOAN GIVEN VOUCHER', 'Loan Given To', 'Personal loan given', 'Received By'];
// The person's balance up to and including this entry (given − taken).
$stmt = mysqli_prepare($conn, "SELECT COALESCE(SUM(CASE WHEN loan_type IN ('give','return_out') THEN amount ELSE -amount END),0) FROM personal_loans
    WHERE user_id=? AND person_id=? AND (loan_date<? OR (loan_date=? AND id<=?))");
mysqli_stmt_bind_param($stmt, 'iissi', $user_id, $loan['person_id'], $loan['loan_date'], $loan['loan_date'], $loan['id']);
mysqli_stmt_execute($stmt);
$balance = (float)mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0];

$company = personal_loan_company($conn, $user_id);
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$title = $text[0];
$balance_before = $balance - personal_loan_sign($type) * (float)$loan['amount'];
$balance_words = static fn($b) => abs($b) < 0.005 ? 'Settled' : 'BDT ' . personal_loan_money(abs($b)) . ($b > 0 ? ' (to get back)' : ' (to give back)');
?>
<!doctype html><html><head><meta charset="utf-8"><title><?= $h($title . ' ' . $loan['voucher_no']); ?></title>
<style>
*{box-sizing:border-box}body{margin:0;background:#eef2f7;color:#172033;font-family:Arial,Helvetica,sans-serif}
.toolbar{width:820px;margin:20px auto 0;text-align:right}.toolbar button{background:#1769e0;color:#fff;border:0;border-radius:5px;padding:9px 16px;font-weight:bold;cursor:pointer}
.voucher{width:820px;margin:14px auto 30px;background:#fff;padding:42px 50px;box-shadow:0 10px 30px rgba(15,23,42,.12)}
.head{display:flex;justify-content:space-between;border-bottom:3px solid <?= $is_take ? '#15803d' : '#c2410c'; ?>;padding-bottom:18px}
.company{font-size:25px;font-weight:800;color:#102e58}.muted{color:#667085;font-size:13px;line-height:1.55}
.title{text-align:right;font-size:21px;font-weight:800;letter-spacing:1px;color:<?= $is_take ? '#15803d' : '#c2410c'; ?>}
.grid{display:grid;grid-template-columns:1.3fr 1fr;gap:18px;margin-top:26px}.box{border:1px solid #d9e1ec;border-radius:7px;padding:15px}
.label{font-size:11px;text-transform:uppercase;letter-spacing:.7px;color:#667085;font-weight:bold;margin-bottom:6px}.value{font-size:16px;font-weight:700}
.details{width:100%;border-collapse:collapse;margin-top:24px}.details th{background:#102e58;color:#fff;text-align:left;padding:11px}.details td{padding:13px;border-bottom:1px solid #dfe6ef}
.right{text-align:right}.amount{font-size:22px;font-weight:800;color:<?= $is_take ? '#15803d' : '#c2410c'; ?>}
.note{margin-top:20px;border-left:4px solid #1769e0;background:#f6f9fd;padding:12px;white-space:pre-line}
.footer{display:flex;justify-content:space-between;align-items:flex-end;margin-top:60px;color:#667085;font-size:12px}.sign{width:200px;border-top:1px solid #9aa7b8;padding-top:7px;text-align:center}
@media print{body{background:#fff}.toolbar{display:none}.voucher{box-shadow:none;margin:0;width:100%;padding:0}}
</style></head><body>
<div class="toolbar"><button onclick="window.print()">Print Voucher</button></div>
<main class="voucher">
<header class="head"><div><div class="company"><?= $h($company['name'] ?? 'Company'); ?></div><div class="muted"><?= nl2br($h($company['address'] ?? '')); ?><br><?= $h($company['phone'] ?? ''); ?><?= !empty($company['phone']) && !empty($company['email']) ? ' · ' : ''; ?><?= $h($company['email'] ?? ''); ?></div></div>
<div><div class="title"><?= $h($title); ?></div><div class="muted" style="text-align:right;margin-top:8px">Voucher No: <?= $h($loan['voucher_no']); ?><br>Date: <?= $h(app_date($loan['loan_date'])); ?></div></div></header>
<section class="grid">
    <div class="box"><div class="label"><?= $h($text[1]); ?></div><div class="value"><?= $h($loan['name'] ?? '-'); ?><?php if (trim((string)$loan['relation']) !== '') { ?> <span class="muted" style="font-weight:400">(<?= $h($loan['relation']); ?>)</span><?php } ?></div>
        <div class="muted"><?php if (trim((string)$loan['phone']) !== '') { ?>Phone: <?= $h($loan['phone']); ?><br><?php } ?><?= nl2br($h($loan['address'] ?? '')); ?></div></div>
    <?php if ($is_return) { ?><div class="box"><div class="label">Balance Before</div><div class="value"><?= $h($balance_words($balance_before)); ?></div></div>
    <?php } else { ?><div class="box"><div class="label">Return Date</div><div class="value"><?= $h(app_date($loan['return_date'])); ?></div></div><?php } ?>
</section>
<table class="details"><thead><tr><th>Description</th><th class="right">Amount</th></tr></thead><tbody>
<tr><td><?= $h($text[2]); ?></td><td class="right amount">BDT <?= $h(personal_loan_money($loan['amount'])); ?></td></tr></tbody></table>
<table class="details" style="width:50%;margin-left:auto;margin-top:12px"><tbody>
<tr><td><strong><?= abs($balance) < 0.005 ? 'Balance' : ($balance > 0 ? 'Balance (to get back)' : 'Balance (to give back)'); ?></strong></td><td class="right"><strong><?= abs($balance) < 0.005 ? 'Settled' : 'BDT ' . $h(personal_loan_money(abs($balance))); ?></strong></td></tr>
</tbody></table>
<?php if (trim((string)$loan['note']) !== '') { ?><div class="note"><strong>Note</strong><br><?= $h($loan['note']); ?></div><?php } ?>
<?php // Give: the person signs that the money was received. Take: the person signs that it was given. ?>
<footer class="footer"><div class="sign"><?= $h($text[3]); ?> (<?= $h($loan['name'] ?? ''); ?>)</div><div class="sign">Authorized Signature</div></footer>
<div class="muted" style="margin-top:12px;font-size:11px">Generated on <?= date('d-m-Y h:i A'); ?></div>
<div style="text-align:center;margin-top:18px;padding-top:8px;border-top:1px solid #e5eaf1;font-size:11px;color:#94a3b8">Powered by You2 Technologies</div>
</main>
</body></html>
