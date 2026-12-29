<?php
// Debit/Credit Voucher print: Debit, Credit, Receive, Pay. includes/dc_voucher_helper.php
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/dc_voucher_helper.php';

dc_voucher_require_access($conn);
dc_voucher_tables($conn);

$user_id = (int)$_SESSION['user_id'];
$v = dc_voucher_get($conn, $user_id, (int)($_GET['id'] ?? 0));
if (!$v) die('Voucher not found.');

$type = (string)$v['entry_type'];
$is_return = dc_voucher_is_return($type);
$vendor_word = dc_voucher_vendor_word();
$side = $v['party_type'] === 'vendor' ? $vendor_word : 'Customer';
// Credit and Receive: green; Debit and Pay: orange.
$is_in = dc_voucher_sign($type) < 0;
$text = [
    'debit' => ['DEBIT VOUCHER', 'Debited To', 'Debited to the ' . strtolower($side) . "'s account", 'Received By'],
    'credit' => ['CREDIT VOUCHER', 'Credited To', 'Credited to the ' . strtolower($side) . "'s account", 'Given By'],
    'receive' => ['RECEIPT VOUCHER', 'Received From', 'Received back from the ' . strtolower($side), 'Paid By'],
    'pay' => ['PAYMENT VOUCHER', 'Paid To', 'Paid back to the ' . strtolower($side), 'Received By'],
][$type] ?? ['DEBIT VOUCHER', 'Debited To', 'Debited', 'Received By'];

// The party's voucher balance up to and including this one (+ to receive, − to pay).
$stmt = mysqli_prepare($conn, "SELECT COALESCE(SUM(CASE WHEN entry_type IN ('debit','pay') THEN amount ELSE -amount END),0) FROM dc_vouchers
    WHERE user_id=? AND party_type=? AND party_id=? AND (entry_date<? OR (entry_date=? AND id<=?))");
mysqli_stmt_bind_param($stmt, 'isissi', $user_id, $v['party_type'], $v['party_id'], $v['entry_date'], $v['entry_date'], $v['id']);
mysqli_stmt_execute($stmt);
$balance = (float)mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0];
$balance_before = $balance - dc_voucher_sign($type) * (float)$v['amount'];

$company = dc_voucher_company($conn, $user_id);
$h = static fn($x) => htmlspecialchars((string)$x, ENT_QUOTES, 'UTF-8');
$title = $text[0];
$balance_words = static fn($b) => abs($b) < 0.005 ? 'Settled' : 'BDT ' . dc_voucher_money(abs($b)) . ($b > 0 ? ' (to receive)' : ' (to pay)');
$color = $is_in ? '#15803d' : '#c2410c';
?>
<!doctype html><html><head><meta charset="utf-8"><title><?= $h($title . ' ' . $v['voucher_no']); ?></title>
<style>
*{box-sizing:border-box}body{margin:0;background:#eef2f7;color:#172033;font-family:Arial,Helvetica,sans-serif}
.toolbar{width:820px;margin:20px auto 0;text-align:right}.toolbar button{background:#1769e0;color:#fff;border:0;border-radius:5px;padding:9px 16px;font-weight:bold;cursor:pointer}
.voucher{width:820px;margin:14px auto 30px;background:#fff;padding:42px 50px;box-shadow:0 10px 30px rgba(15,23,42,.12)}
.head{display:flex;justify-content:space-between;border-bottom:3px solid <?= $color; ?>;padding-bottom:18px}
.company{font-size:25px;font-weight:800;color:#102e58}.muted{color:#667085;font-size:13px;line-height:1.55}
.title{text-align:right;font-size:21px;font-weight:800;letter-spacing:1px;color:<?= $color; ?>}
.grid{display:grid;grid-template-columns:1.3fr 1fr;gap:18px;margin-top:26px}.box{border:1px solid #d9e1ec;border-radius:7px;padding:15px}
.label{font-size:11px;text-transform:uppercase;letter-spacing:.7px;color:#667085;font-weight:bold;margin-bottom:6px}.value{font-size:16px;font-weight:700}
.side{display:inline-block;font-size:11px;font-weight:700;padding:1px 7px;border-radius:9px;background:#e8eefc;color:#2b4c9b;vertical-align:2px;margin-left:4px}
.details{width:100%;border-collapse:collapse;margin-top:24px}.details th{background:#102e58;color:#fff;text-align:left;padding:11px;-webkit-print-color-adjust:exact;print-color-adjust:exact}.details td{padding:13px;border-bottom:1px solid #dfe6ef}
.right{text-align:right}.amount{font-size:22px;font-weight:800;color:<?= $color; ?>}
.posted{display:inline-block;margin-top:6px;font-size:11px;font-weight:700;padding:2px 8px;border-radius:9px;background:#e7f6ec;color:#1e7e34;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.note{margin-top:20px;border-left:4px solid #1769e0;background:#f6f9fd;padding:12px;white-space:pre-line}
.footer{display:flex;justify-content:space-between;align-items:flex-end;margin-top:60px;color:#667085;font-size:12px}.sign{width:200px;border-top:1px solid #9aa7b8;padding-top:7px;text-align:center}
@media print{body{background:#fff}.toolbar{display:none}.voucher{box-shadow:none;margin:0;width:100%;padding:0}}
</style></head><body>
<div class="toolbar"><button onclick="window.print()">Print Voucher</button></div>
<main class="voucher">
<header class="head"><div><div class="company"><?= $h($company['name'] ?? 'Company'); ?></div><div class="muted"><?= nl2br($h($company['address'] ?? '')); ?><br><?= $h($company['phone'] ?? ''); ?><?= !empty($company['phone']) && !empty($company['email']) ? ' · ' : ''; ?><?= $h($company['email'] ?? ''); ?></div></div>
<div><div class="title"><?= $h($title); ?></div><div class="muted" style="text-align:right;margin-top:8px">Voucher No: <?= $h($v['voucher_no']); ?><br>Date: <?= $h(app_date($v['entry_date'])); ?></div>
<?php if (!empty($v['posted_live'])) { ?><div style="text-align:right"><span class="posted">Posted to ledger</span><?php if (trim((string)($v['wallet_name'] ?? '')) !== '') { ?><div class="muted" style="margin-top:4px"><?= dc_voucher_money_in($type) ? 'Received to' : 'Paid from'; ?>: <?= $h($v['wallet_name']); ?></div><?php } ?></div><?php } ?></div></header>
<section class="grid">
    <div class="box"><div class="label"><?= $h($text[1]); ?></div><div class="value"><?= $h($v['name'] ?? '-'); ?><span class="side"><?= $h($side); ?></span></div>
        <div class="muted"><?php if (trim((string)$v['code']) !== '') { ?>ID: <?= $h($v['code']); ?><br><?php } ?><?php if (trim((string)$v['phone']) !== '') { ?>Phone: <?= $h($v['phone']); ?><br><?php } ?><?= nl2br($h($v['address'] ?? '')); ?></div></div>
    <div class="box"><div class="label">Balance Before</div><div class="value"><?= $h($balance_words($balance_before)); ?></div></div>
</section>
<table class="details"><thead><tr><th>Description</th><th class="right">Amount</th></tr></thead><tbody>
<tr><td><?= $h($text[2]); ?></td><td class="right amount">BDT <?= $h(dc_voucher_money($v['amount'])); ?></td></tr></tbody></table>
<table class="details" style="width:50%;margin-left:auto;margin-top:12px"><tbody>
<tr><td><strong><?= abs($balance) < 0.005 ? 'Balance' : ($balance > 0 ? 'Balance (to receive)' : 'Balance (to pay)'); ?></strong></td><td class="right"><strong><?= abs($balance) < 0.005 ? 'Settled' : 'BDT ' . $h(dc_voucher_money(abs($balance))); ?></strong></td></tr>
</tbody></table>
<?php if (trim((string)$v['note']) !== '') { ?><div class="note"><strong>Note</strong><br><?= $h($v['note']); ?></div><?php } ?>
<footer class="footer"><div class="sign"><?= $h($text[3]); ?> (<?= $h($v['name'] ?? ''); ?>)</div><div class="sign">Authorized Signature</div></footer>
<div class="muted" style="margin-top:12px;font-size:11px">Generated on <?= date('d-m-Y h:i A'); ?></div>
<div style="text-align:center;margin-top:18px;padding-top:8px;border-top:1px solid #e5eaf1;font-size:11px;color:#94a3b8">Powered by You2 Technologies</div>
</main>
</body></html>
