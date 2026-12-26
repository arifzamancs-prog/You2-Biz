<?php
// Money Receipt of a vendor's advance received back in cash (Vendors → Previous Due/Advance → Receive).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/printing_helper.php';
require_once '../includes/supplier_ledger_helper.php';

$user_id = (int)$_SESSION['user_id'];
$payment_id = (int)($_GET['id'] ?? 0);

$stmt = mysqli_prepare($conn, "SELECT sp.*, s.supplier_name, s.phone AS supplier_phone, w.wallet_name
    FROM supplier_payments sp LEFT JOIN suppliers s ON s.id=sp.supplier_id AND s.user_id=sp.user_id
    LEFT JOIN wallets w ON w.id=sp.wallet_id
    WHERE sp.id=? AND sp.user_id=? AND sp.amount<0 AND sp.note LIKE 'Advance Received - %' LIMIT 1");
mysqli_stmt_bind_param($stmt, 'ii', $payment_id, $user_id);
mysqli_stmt_execute($stmt);
$payment = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
if (!$payment) die('Money receipt not found.');

$vendor_word = supplier_display_text('Supplier');
$amount = abs((float)$payment['amount']);
preg_match('/^Advance Received - (\S+?)(?::\s*(.*))?$/s', (string)$payment['note'], $note_parts);
$receipt_no = (string)($note_parts[1] ?? ('VRC-' . $payment_id));
$extra_note = trim((string)($note_parts[2] ?? ''));
// The vendor's advance now (after this receipt) and just before it.
$ledger = supplier_ledger_data($conn, $user_id, (int)$payment['supplier_id']);
$later = (float)mysqli_fetch_row(mysqli_query($conn, 'SELECT COALESCE(SUM(amount),0) FROM supplier_payments WHERE user_id=' . $user_id . ' AND supplier_id=' . (int)$payment['supplier_id'] . ' AND id>' . $payment_id))[0];
$advance_after = round(max(0, -((float)($ledger['current_due'] ?? 0)) - $later), 2);
$advance_before = round($advance_after + $amount, 2);

$company_stmt = mysqli_prepare($conn, 'SELECT name, address, phone, email FROM users WHERE id=? LIMIT 1');
mysqli_stmt_bind_param($company_stmt, 'i', $user_id);
mysqli_stmt_execute($company_stmt);
$company = mysqli_fetch_assoc(mysqli_stmt_get_result($company_stmt)) ?: [];
if ($print_branch_contact = printing_branch_contact($conn, (int)($payment['branch_id'] ?? 0))) {
    $company['address'] = $print_branch_contact['address'];
    $company['phone'] = $print_branch_contact['phone'];
}
?>
<!doctype html><html><head><meta charset="utf-8"><title>Money Receipt <?= htmlspecialchars($receipt_no); ?></title>
<style>
*{box-sizing:border-box}body{margin:0;background:#eef2f7;color:#172033;font-family:Arial,Helvetica,sans-serif}.toolbar{width:820px;margin:20px auto 0;text-align:right}.toolbar button{background:#1769e0;color:#fff;border:0;border-radius:5px;padding:9px 16px;font-weight:bold;cursor:pointer}.voucher{width:820px;margin:14px auto 30px;background:#fff;padding:46px 52px;box-shadow:0 10px 30px rgba(15,23,42,.12)}.head{display:flex;justify-content:space-between;border-bottom:3px solid #16803c;padding-bottom:20px}.company{font-size:26px;font-weight:800;color:#102e58}.muted{color:#667085;font-size:13px;line-height:1.55}.title{text-align:right;font-size:22px;font-weight:800;letter-spacing:1px;color:#16803c}.grid{display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-top:28px}.box{border:1px solid #d9e1ec;border-radius:7px;padding:17px}.label{font-size:11px;text-transform:uppercase;letter-spacing:.7px;color:#667085;font-weight:bold;margin-bottom:7px}.value{font-size:16px;font-weight:700}.details{width:100%;border-collapse:collapse;margin-top:26px}.details th{background:#102e58;color:#fff;text-align:left;padding:12px}.details td{padding:14px;border-bottom:1px solid #dfe6ef}.right{text-align:right}.amount{font-size:22px;font-weight:800;color:#16803c}.note{margin-top:22px;border-left:4px solid #16803c;background:#f6f9fd;padding:13px;white-space:pre-line}.footer{display:flex;justify-content:space-between;align-items:flex-end;margin-top:48px;color:#667085;font-size:12px}.sign{width:180px;border-top:1px solid #9aa7b8;padding-top:7px;text-align:center}@media print{body{background:#fff}.toolbar{display:none}.voucher{box-shadow:none;margin:0;width:100%;padding:0}}
</style></head><body>
<div class="toolbar"><button onclick="window.print()">Print Receipt</button></div>
<main class="voucher"><header class="head"><div><div class="company"><?= htmlspecialchars($company['name'] ?? 'Company'); ?></div><div class="muted"><?= nl2br(htmlspecialchars($company['address'] ?? '')); ?><br><?= htmlspecialchars($company['phone'] ?? ''); ?><?= !empty($company['phone']) && !empty($company['email']) ? ' · ' : ''; ?><?= htmlspecialchars($company['email'] ?? ''); ?></div></div><div><div class="title">MONEY RECEIPT</div><div class="muted" style="text-align:right;margin-top:8px">Receipt No: <?= htmlspecialchars($receipt_no); ?><br>Date: <?= htmlspecialchars(app_date($payment['payment_date'])); ?></div></div></header>
<section class="grid"><div class="box"><div class="label">Received From (<?= htmlspecialchars($vendor_word); ?>)</div><div class="value"><?= htmlspecialchars($payment['supplier_name'] ?: $vendor_word); ?></div><div class="muted"><?= htmlspecialchars((string)($payment['supplier_phone'] ?? '')); ?></div></div><div class="box"><div class="label">Received To Wallet</div><div class="value"><?= htmlspecialchars($payment['wallet_name'] ?: '—'); ?></div></div></section>
<table class="details"><thead><tr><th>Description</th><th class="right">Amount</th></tr></thead><tbody><tr><td>Advance received back from <?= htmlspecialchars(strtolower($vendor_word)); ?></td><td class="right amount">BDT <?= number_format($amount, 2); ?></td></tr></tbody></table>
<table class="details" style="width:50%;margin-left:auto;margin-top:14px"><tbody>
<tr><td>Advance Before</td><td class="right">BDT <?= number_format($advance_before, 2); ?></td></tr>
<tr><td>Received Now</td><td class="right">BDT <?= number_format($amount, 2); ?></td></tr>
<tr><td><strong>Advance Left</strong></td><td class="right"><strong>BDT <?= number_format($advance_after, 2); ?></strong></td></tr>
</tbody></table>
<?php if ($extra_note !== '') { ?><div class="note"><strong>Note</strong><br><?= htmlspecialchars($extra_note); ?></div><?php } ?>
<?php // The vendor signs that it paid; the company signs that it received. ?>
<footer class="footer"><div class="sign">Paid By (<?= htmlspecialchars($vendor_word); ?>)</div><div class="sign">Authorized Signature</div></footer>
<div class="muted" style="margin-top:12px;font-size:11px">Generated on <?= date('d-m-Y h:i A'); ?></div>
<div style="text-align:center;margin-top:18px;padding-top:8px;border-top:1px solid #e5eaf1;font-size:11px;color:#94a3b8">Powered by You2 Technologies</div></main>
</body></html>
