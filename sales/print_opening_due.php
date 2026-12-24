<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/printing_helper.php';
require_once '../includes/customer_opening_due_helper.php';

// Previous Due Entry: a printable voucher for one entry (same look as the payment voucher).
$user_id = (int)$_SESSION['user_id'];
$entry_id = (int)($_GET['id'] ?? 0);
ensure_customer_opening_due_tables($conn);

$stmt = mysqli_prepare(
    $conn,
    "SELECT od.*, c.customer_name, c.customer_code, c.phone, c.address
     FROM customer_opening_dues od
     LEFT JOIN customers c ON c.id=od.customer_id AND c.user_id=od.user_id
     WHERE od.id=? AND od.user_id=? LIMIT 1"
);
mysqli_stmt_bind_param($stmt, 'ii', $entry_id, $user_id);
mysqli_stmt_execute($stmt);
$entry = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
if(!$entry){ die('Previous due entry not found.'); }

$company_stmt = mysqli_prepare($conn, 'SELECT name, address, phone, email FROM users WHERE id=? LIMIT 1');
mysqli_stmt_bind_param($company_stmt, 'i', $user_id);
mysqli_stmt_execute($company_stmt);
$company = mysqli_fetch_assoc(mysqli_stmt_get_result($company_stmt)) ?: [];
// Multi-branch: address and phone of the branch that made the entry.
if($print_branch_contact = printing_branch_contact($conn, (int)($entry['branch_id'] ?? 0))){
    $company['address'] = $print_branch_contact['address'];
    $company['phone'] = $print_branch_contact['phone'];
}

$customer_label = (string)($entry['customer_name'] ?: 'Customer');
if(trim((string)($entry['customer_code'] ?? '')) !== '') $customer_label .= ' (ID: ' . $entry['customer_code'] . ')';
$amount = (float)$entry['amount'];
$paid = (float)$entry['paid_amount'];
$due = (float)$entry['due_amount'];
// Amounts without decimals (paisa shows only when there is some).
function due_print_amount($value)
{
    $value = round((float)$value, 2);
    return number_format($value, abs($value - round($value)) < 0.005 ? 0 : 2);
}
// A negative entry is the customer's advance: the company owes them this amount.
$is_advance = $amount < 0;
$status = $is_advance ? 'Advance' : ($due <= 0.009 ? 'Paid' : ($paid > 0.009 ? 'Partial' : 'Due'));

// The customer's account now, the same figures as the Customer Ledger (invoices + previous due
// entries, all payments): total due, paid and still due. Every line is in the Customer Ledger.
$customer_id = (int)$entry['customer_id'];
$sum_row = mysqli_fetch_row(mysqli_query($conn, "SELECT
    COALESCE((SELECT SUM(total_amount) FROM invoices WHERE user_id={$user_id} AND customer_id={$customer_id} AND accounting_status='posted'),0)
    + COALESCE((SELECT SUM(amount) FROM customer_opening_dues WHERE user_id={$user_id} AND customer_id={$customer_id}),0),
    COALESCE((SELECT SUM(amount) FROM customer_payments WHERE user_id={$user_id} AND customer_id={$customer_id}),0)")) ?: [0, 0];
$all_total = (float)$sum_row[0];
$all_paid = (float)$sum_row[1];
$all_due = round($all_total - $all_paid, 2);
?>
<!doctype html><html><head><meta charset="utf-8"><title>Previous Due <?= htmlspecialchars($entry['due_no']); ?></title>
<style>
*{box-sizing:border-box}body{margin:0;background:#eef2f7;color:#172033;font-family:Arial,Helvetica,sans-serif}.toolbar{width:820px;margin:20px auto 0;text-align:right}.toolbar button{background:#1769e0;color:#fff;border:0;border-radius:5px;padding:9px 16px;font-weight:bold;cursor:pointer}.voucher{width:820px;margin:14px auto 30px;background:#fff;padding:46px 52px;box-shadow:0 10px 30px rgba(15,23,42,.12)}.head{display:flex;justify-content:space-between;border-bottom:3px solid #1769e0;padding-bottom:20px}.company{font-size:26px;font-weight:800;color:#102e58}.muted{color:#667085;font-size:13px;line-height:1.55}.title{text-align:right;font-size:22px;font-weight:800;letter-spacing:1px;color:#1769e0}.grid{display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-top:28px}.box{border:1px solid #d9e1ec;border-radius:7px;padding:17px}.label{font-size:11px;text-transform:uppercase;letter-spacing:.7px;color:#667085;font-weight:bold;margin-bottom:7px}.value{font-size:16px;font-weight:700}.details{width:100%;border-collapse:collapse;margin-top:26px}.details th{background:#102e58;color:#fff;text-align:left;padding:12px}.details td{padding:14px;border-bottom:1px solid #dfe6ef}.right{text-align:right}.amount{font-size:22px;font-weight:800;color:#d24444}.badge{display:inline-block;padding:3px 10px;border-radius:12px;font-size:12px;font-weight:bold;background:#fde8e8;color:#b42318}.badge.paid{background:#e7f6ec;color:#16803c}.badge.advance{background:#e7f6ec;color:#16803c}.amount.advance{color:#16803c}.badge.partial{background:#fff4e0;color:#b45309}.note{margin-top:22px;border-left:4px solid #1769e0;background:#f6f9fd;padding:13px;white-space:pre-line}.footer{display:flex;justify-content:space-between;margin-top:48px;color:#667085;font-size:12px}.sign{width:180px;border-top:1px solid #9aa7b8;padding-top:7px;text-align:center}@media print{body{background:#fff}.toolbar{display:none}.voucher{box-shadow:none;margin:0;width:100%;padding:0}}
</style></head><body>
<div class="toolbar"><button onclick="window.print()">Print</button></div>
<main class="voucher"><header class="head"><div><div class="company"><?= htmlspecialchars($company['name'] ?? 'Company'); ?></div><div class="muted"><?= nl2br(htmlspecialchars($company['address'] ?? '')); ?><br><?= htmlspecialchars($company['phone'] ?? ''); ?><?= !empty($company['phone']) && !empty($company['email']) ? ' · ' : ''; ?><?= htmlspecialchars($company['email'] ?? ''); ?></div></div><div><div class="title"><?= $is_advance ? 'PREVIOUS ADVANCE' : 'PREVIOUS DUE'; ?></div><div class="muted" style="text-align:right;margin-top:8px">Reference: <?= htmlspecialchars($entry['due_no']); ?><br>Date: <?= htmlspecialchars(app_date($entry['entry_date'])); ?></div><div style="text-align:right;margin-top:8px"><span class="badge <?= strtolower($status); ?>"><?= $status; ?></span></div></div></header>
<section class="grid"><div class="box"><div class="label">Customer</div><div class="value"><?= htmlspecialchars($customer_label); ?></div><div class="muted"><?= htmlspecialchars((string)($entry['phone'] ?? '')); ?><?= trim((string)($entry['address'] ?? '')) !== '' ? '<br>' . htmlspecialchars($entry['address']) : ''; ?></div></div><div class="box"><div class="label">Reference</div><div class="value"><?= htmlspecialchars($entry['due_no']); ?></div><div class="label" style="margin-top:15px">Entry Date</div><div class="value"><?= htmlspecialchars(app_date($entry['entry_date'])); ?></div></div></section>
<table class="details"><thead><tr><th>Description</th><th class="right">Amount</th></tr></thead><?php if($is_advance){ ?>
<tbody><tr><td>Advance brought forward (the customer is to get this back)</td><td class="right">BDT <?= due_print_amount(abs($amount)); ?></td></tr></tbody></table>
<table class="details" style="width:50%;margin-left:auto;margin-top:14px"><tbody>
<tr><td><strong>Payable to Customer</strong></td><td class="right amount advance">BDT <?= due_print_amount(abs($amount)); ?></td></tr>
</tbody></table>
<?php }else{ ?>
<tbody><tr><td>Previous due brought forward</td><td class="right">BDT <?= due_print_amount($amount); ?></td></tr></tbody></table>
<table class="details" style="width:50%;margin-left:auto;margin-top:14px"><tbody>
<tr><td>Customer Total Due</td><td class="right">BDT <?= due_print_amount($all_total); ?></td></tr>
<tr><td>Paid</td><td class="right">BDT <?= due_print_amount($all_paid); ?></td></tr>
<tr><td><strong><?= $all_due < -0.009 ? 'Advance' : 'Remaining Due'; ?></strong></td><td class="right amount">BDT <?= due_print_amount(abs($all_due)); ?></td></tr>
</tbody></table>
<div class="muted" style="text-align:right;margin-top:6px">Customer account now (same as the Customer Ledger, where every invoice, due and payment is listed).</div>
<?php } ?>
<?php if(trim((string)$entry['notes']) !== ''){ ?><div class="note"><strong>Note</strong><br><?= htmlspecialchars($entry['notes']); ?></div><?php } ?><footer class="footer"><div>Generated on <?= date('d-m-Y h:i A'); ?></div><div class="sign">Authorized Signature</div></footer><div style="text-align:center;margin-top:18px;padding-top:8px;border-top:1px solid #e5eaf1;font-size:11px;color:#94a3b8">Powered by You2 Technologies</div></main>
</body></html>
