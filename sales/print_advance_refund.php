<?php
// Payment Voucher of a customer's advance paid back in cash (Previous Due/Advance → Pay).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/printing_helper.php';

$user_id = (int)$_SESSION['user_id'];
$voucher_no = trim((string)($_GET['no'] ?? ''));

$stmt = mysqli_prepare($conn, "SELECT cp.*, c.customer_name, c.phone AS customer_phone,
        (SELECT w.wallet_name FROM transactions t INNER JOIN wallets w ON w.id=t.wallet_id AND w.user_id=t.user_id
          WHERE t.user_id=cp.user_id AND t.txn_no=cp.receipt_no ORDER BY t.id LIMIT 1) AS wallet_name
    FROM customer_payments cp LEFT JOIN customers c ON c.id=cp.customer_id AND c.user_id=cp.user_id
    WHERE cp.user_id=? AND cp.receipt_no=? AND cp.amount<0 AND cp.note LIKE 'Advance Refund - %' LIMIT 1");
mysqli_stmt_bind_param($stmt, 'is', $user_id, $voucher_no);
mysqli_stmt_execute($stmt);
$payment = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
if (!$payment) die('Payment voucher not found.');

$amount = abs((float)$payment['amount']);
$extra_note = trim((string)preg_replace('/^Advance Refund - \S+:?\s*/', '', (string)$payment['note']));
// The customer's advance just before this payback, and what is left after it.
$customer_id = (int)$payment['customer_id'];
$created = mysqli_real_escape_string($conn, (string)$payment['created_at']);
$billed = (float)mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(total_amount),0) FROM invoices WHERE user_id={$user_id} AND customer_id={$customer_id} AND accounting_status='posted' AND created_at<='{$created}'"))[0]
    + (float)mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(amount),0) FROM customer_opening_dues WHERE user_id={$user_id} AND customer_id={$customer_id} AND created_at<='{$created}'"))[0];
$paid_before = (float)mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(amount),0) FROM customer_payments WHERE user_id={$user_id} AND customer_id={$customer_id} AND id<" . (int)$payment['id']))[0];
$advance_before = round(max(0, $paid_before - $billed), 2);
$advance_after = round(max(0, $advance_before - $amount), 2);

$company_stmt = mysqli_prepare($conn, 'SELECT name, address, phone, email FROM users WHERE id=? LIMIT 1');
mysqli_stmt_bind_param($company_stmt, 'i', $user_id);
mysqli_stmt_execute($company_stmt);
$company = mysqli_fetch_assoc(mysqli_stmt_get_result($company_stmt)) ?: [];
if ($print_branch_contact = printing_branch_contact($conn, (int)($payment['branch_id'] ?? 0))) {
    $company['address'] = $print_branch_contact['address'];
    $company['phone'] = $print_branch_contact['phone'];
}
?>
<!doctype html><html><head><meta charset="utf-8"><title>Payment Voucher <?= htmlspecialchars($voucher_no); ?></title>
<style>
*{box-sizing:border-box}body{margin:0;background:#eef2f7;color:#172033;font-family:Arial,Helvetica,sans-serif}.toolbar{width:820px;margin:20px auto 0;text-align:right}.toolbar button{background:#1769e0;color:#fff;border:0;border-radius:5px;padding:9px 16px;font-weight:bold;cursor:pointer}.voucher{width:820px;margin:14px auto 30px;background:#fff;padding:46px 52px;box-shadow:0 10px 30px rgba(15,23,42,.12)}.head{display:flex;justify-content:space-between;border-bottom:3px solid #1769e0;padding-bottom:20px}.company{font-size:26px;font-weight:800;color:#102e58}.muted{color:#667085;font-size:13px;line-height:1.55}.title{text-align:right;font-size:22px;font-weight:800;letter-spacing:1px;color:#1769e0}.grid{display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-top:28px}.box{border:1px solid #d9e1ec;border-radius:7px;padding:17px}.label{font-size:11px;text-transform:uppercase;letter-spacing:.7px;color:#667085;font-weight:bold;margin-bottom:7px}.value{font-size:16px;font-weight:700}.details{width:100%;border-collapse:collapse;margin-top:26px}.details th{background:#102e58;color:#fff;text-align:left;padding:12px}.details td{padding:14px;border-bottom:1px solid #dfe6ef}.right{text-align:right}.amount{font-size:22px;font-weight:800;color:#d24444}.note{margin-top:22px;border-left:4px solid #1769e0;background:#f6f9fd;padding:13px;white-space:pre-line}.footer{display:flex;justify-content:space-between;margin-top:48px;color:#667085;font-size:12px}.sign{width:180px;border-top:1px solid #9aa7b8;padding-top:7px;text-align:center}@media print{body{background:#fff}.toolbar{display:none}.voucher{box-shadow:none;margin:0;width:100%;padding:0}}
</style></head><body>
<div class="toolbar"><button onclick="window.print()">Print Voucher</button></div>
<main class="voucher"><header class="head"><div><div class="company"><?= htmlspecialchars($company['name'] ?? 'Company'); ?></div><div class="muted"><?= nl2br(htmlspecialchars($company['address'] ?? '')); ?><br><?= htmlspecialchars($company['phone'] ?? ''); ?><?= !empty($company['phone']) && !empty($company['email']) ? ' · ' : ''; ?><?= htmlspecialchars($company['email'] ?? ''); ?></div></div><div><div class="title">PAYMENT VOUCHER</div><div class="muted" style="text-align:right;margin-top:8px">Voucher No: <?= htmlspecialchars($voucher_no); ?><br>Date: <?= htmlspecialchars(app_date($payment['payment_date'])); ?></div></div></header>
<section class="grid"><div class="box"><div class="label">Paid To (Customer)</div><div class="value"><?= htmlspecialchars($payment['customer_name'] ?: 'Customer'); ?></div><div class="muted"><?= htmlspecialchars((string)($payment['customer_phone'] ?? '')); ?></div></div><div class="box"><div class="label">Payment From Wallet</div><div class="value"><?= htmlspecialchars($payment['wallet_name'] ?: '—'); ?></div></div></section>
<table class="details"><thead><tr><th>Description</th><th class="right">Amount</th></tr></thead><tbody><tr><td>Customer's advance paid back</td><td class="right amount">BDT <?= number_format($amount, 2); ?></td></tr></tbody></table>
<table class="details" style="width:50%;margin-left:auto;margin-top:14px"><tbody>
<tr><td>Advance Before</td><td class="right">BDT <?= number_format($advance_before, 2); ?></td></tr>
<tr><td>Paid Now</td><td class="right">BDT <?= number_format($amount, 2); ?></td></tr>
<tr><td><strong>Advance Left</strong></td><td class="right"><strong>BDT <?= number_format($advance_after, 2); ?></strong></td></tr>
</tbody></table>
<?php if ($extra_note !== '') { ?><div class="note"><strong>Note</strong><br><?= htmlspecialchars($extra_note); ?></div><?php } ?>
<?php // The customer signs that the money was received; the company signs that it was paid. ?>
<footer class="footer" style="align-items:flex-end"><div class="sign">Received By (Customer)</div><div class="sign">Authorized Signature</div></footer>
<div class="muted" style="margin-top:12px;font-size:11px">Generated on <?= date('d-m-Y h:i A'); ?></div><div style="text-align:center;margin-top:18px;padding-top:8px;border-top:1px solid #e5eaf1;font-size:11px;color:#94a3b8">Powered by You2 Technologies</div></main>
</body></html>
