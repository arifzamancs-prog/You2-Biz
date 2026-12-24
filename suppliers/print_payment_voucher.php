<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/printing_helper.php';
require_once '../includes/vendor_due_helper.php';
require_once '../includes/supplier_opening_due_helper.php';
// A Previous Due payment (Vendors → Previous Due) has no purchase: its reference is the due entry.
$voucher_opening_join = supplier_opening_due_table_exists($conn) ? ' LEFT JOIN supplier_opening_dues od ON od.id=sp.opening_due_id' : '';
$voucher_reference_sql = supplier_opening_due_table_exists($conn) ? "COALESCE(p.purchase_no, CONCAT('Previous Due ', od.due_no))" : 'p.purchase_no';
$voucher_for = static fn($no) => strpos((string)$no, 'Previous Due ') === 0 ? (string)$no : 'purchase ' . $no;

$user_id = (int)$_SESSION['user_id'];
$payment_id = (int)($_GET['id'] ?? 0);

$payment_stmt = mysqli_prepare(
    $conn,
    "SELECT sp.*, s.supplier_name, s.phone AS supplier_phone, {$voucher_reference_sql} AS purchase_no, w.wallet_name
     FROM supplier_payments sp
     LEFT JOIN suppliers s ON s.id=sp.supplier_id
     LEFT JOIN purchases p ON p.id=sp.purchase_id{$voucher_opening_join}
     LEFT JOIN wallets w ON w.id=sp.wallet_id
     WHERE sp.id=? AND sp.user_id=? LIMIT 1"
);
mysqli_stmt_bind_param($payment_stmt, 'ii', $payment_id, $user_id);
mysqli_stmt_execute($payment_stmt);
$payment = mysqli_fetch_assoc(mysqli_stmt_get_result($payment_stmt));
if(!$payment){ die('Payment voucher not found.'); }

// Multi-wallet payment: the other wallets' rows of the same purchase and day are on this voucher too.
$with_ids = array_filter(array_map('intval', explode(',', (string)($_GET['with'] ?? ''))));

if($with_ids){
    $with_list = implode(',', $with_ids);
    $with_result = mysqli_query(
        $conn,
        "SELECT sp.amount, w.wallet_name
         FROM supplier_payments sp
         LEFT JOIN wallets w ON w.id=sp.wallet_id
         WHERE sp.id IN ({$with_list})
         AND sp.user_id=" . (int)$user_id . "
         AND sp.purchase_id=" . (int)$payment['purchase_id'] . "
         AND sp.payment_date='" . mysqli_real_escape_string($conn, (string)$payment['payment_date']) . "'
         ORDER BY sp.id"
    );
    $wallet_parts = [];

    while($with_result && $with_row = mysqli_fetch_assoc($with_result)){
        if(!$wallet_parts){
            $wallet_parts[] = (string)$payment['wallet_name'] . ': ' . number_format((float)$payment['amount'], 2);
        }

        $payment['amount'] = (float)$payment['amount'] + (float)$with_row['amount'];
        $wallet_parts[] = (string)$with_row['wallet_name'] . ': ' . number_format((float)$with_row['amount'], 2);
    }

    if($wallet_parts){
        $payment['wallet_name'] = implode(', ', $wallet_parts);
    }
}

// Partner Ledger payment (?lines=): one payment spread over several purchases, one line each.
$voucher_lines = [['purchase_no' => (string)$payment['purchase_no'], 'amount' => (float)$payment['amount']]];
$line_ids = array_filter(array_map('intval', explode(',', (string)($_GET['lines'] ?? ''))));
if($line_ids){
    $line_result = mysqli_query(
        $conn,
        "SELECT sp.amount, {$voucher_reference_sql} AS purchase_no
         FROM supplier_payments sp
         LEFT JOIN purchases p ON p.id=sp.purchase_id{$voucher_opening_join}
         WHERE sp.id IN (" . implode(',', $line_ids) . ")
         AND sp.user_id=" . (int)$user_id . "
         AND sp.supplier_id=" . (int)$payment['supplier_id'] . "
         AND sp.wallet_id=" . (int)$payment['wallet_id'] . "
         AND sp.payment_date='" . mysqli_real_escape_string($conn, (string)$payment['payment_date']) . "'
         ORDER BY sp.id"
    );
    $found = $line_result ? mysqli_fetch_all($line_result, MYSQLI_ASSOC) : [];
    if($found){
        $voucher_lines = array_map(fn($row) => ['purchase_no' => (string)$row['purchase_no'], 'amount' => (float)$row['amount']], $found);
        $payment['amount'] = array_sum(array_column($voucher_lines, 'amount'));
        $payment['purchase_no'] = implode(', ', array_filter(array_column($voucher_lines, 'purchase_no')));
    }
}

// Due to this vendor just before this payment, and what is left after it.
$voucher_previous_due = vendor_due_before($conn, $user_id, (int)$payment['supplier_id'], (string)$payment['created_at'], 0, $payment_id);
$voucher_remaining_due = max(round($voucher_previous_due - (float)$payment['amount'], 2), 0);
// Partner Shop: the partner's net balance (both sides) before and after this payment.
$voucher_partner = partner_for_party($conn, $user_id, (int)$payment['supplier_id']);
if($voucher_partner){
    $voucher_net_before = partner_net_before($conn, $user_id, $voucher_partner, (string)$payment['created_at'], 0, $payment_id);
    $voucher_net_after = round($voucher_net_before + (float)$payment['amount'], 2);
}

$company_stmt = mysqli_prepare($conn, 'SELECT name, address, phone, email FROM users WHERE id=? LIMIT 1');
mysqli_stmt_bind_param($company_stmt, 'i', $user_id);
mysqli_stmt_execute($company_stmt);
$company = mysqli_fetch_assoc(mysqli_stmt_get_result($company_stmt)) ?: [];
// Multi-branch: address and phone of the branch that paid.
if($print_branch_contact = printing_branch_contact($conn, (int)($payment['branch_id'] ?? 0))){
    $company['address'] = $print_branch_contact['address'];
    $company['phone'] = $print_branch_contact['phone'];
}
$voucher_no = 'SPV-' . str_pad((string)$payment_id, 6, '0', STR_PAD_LEFT);
?>
<!doctype html><html><head><meta charset="utf-8"><title>Payment Voucher <?= htmlspecialchars($voucher_no); ?></title>
<style>
*{box-sizing:border-box}body{margin:0;background:#eef2f7;color:#172033;font-family:Arial,Helvetica,sans-serif}.toolbar{width:820px;margin:20px auto 0;text-align:right}.toolbar button{background:#1769e0;color:#fff;border:0;border-radius:5px;padding:9px 16px;font-weight:bold;cursor:pointer}.voucher{width:820px;margin:14px auto 30px;background:#fff;padding:46px 52px;box-shadow:0 10px 30px rgba(15,23,42,.12)}.head{display:flex;justify-content:space-between;border-bottom:3px solid #1769e0;padding-bottom:20px}.company{font-size:26px;font-weight:800;color:#102e58}.muted{color:#667085;font-size:13px;line-height:1.55}.title{text-align:right;font-size:22px;font-weight:800;letter-spacing:1px;color:#1769e0}.grid{display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-top:28px}.box{border:1px solid #d9e1ec;border-radius:7px;padding:17px}.label{font-size:11px;text-transform:uppercase;letter-spacing:.7px;color:#667085;font-weight:bold;margin-bottom:7px}.value{font-size:16px;font-weight:700}.details{width:100%;border-collapse:collapse;margin-top:26px}.details th{background:#102e58;color:#fff;text-align:left;padding:12px}.details td{padding:14px;border-bottom:1px solid #dfe6ef}.right{text-align:right}.amount{font-size:22px;font-weight:800;color:#d24444}.note{margin-top:22px;border-left:4px solid #1769e0;background:#f6f9fd;padding:13px;white-space:pre-line}.footer{display:flex;justify-content:space-between;margin-top:48px;color:#667085;font-size:12px}.sign{width:180px;border-top:1px solid #9aa7b8;padding-top:7px;text-align:center}@media print{body{background:#fff}.toolbar{display:none}.voucher{box-shadow:none;margin:0;width:100%;padding:0}}
</style></head><body>
<div class="toolbar"><button onclick="window.print()">Print Voucher</button></div>
<main class="voucher"><header class="head"><div><div class="company"><?= htmlspecialchars($company['name'] ?? 'Company'); ?></div><div class="muted"><?= nl2br(htmlspecialchars($company['address'] ?? '')); ?><br><?= htmlspecialchars($company['phone'] ?? ''); ?><?= !empty($company['phone']) && !empty($company['email']) ? ' · ' : ''; ?><?= htmlspecialchars($company['email'] ?? ''); ?></div></div><div><div class="title">PAYMENT VOUCHER</div><div class="muted" style="text-align:right;margin-top:8px">Voucher No: <?= htmlspecialchars($voucher_no); ?><br>Date: <?= htmlspecialchars(app_date($payment['payment_date'])); ?></div></div></header>
<section class="grid"><div class="box"><div class="label">Paid To</div><div class="value"><?= htmlspecialchars($payment['supplier_name'] ?: supplier_display_text('Supplier')); ?></div><div class="muted"><?= htmlspecialchars($payment['supplier_phone'] ?: ''); ?></div></div><div class="box"><div class="label">Payment From Wallet</div><div class="value"><?= htmlspecialchars($payment['wallet_name'] ?: '—'); ?></div><div class="label" style="margin-top:15px">Purchase Reference</div><div class="value"><?= htmlspecialchars($payment['purchase_no'] ?: '—'); ?></div></div></section>
<table class="details"><thead><tr><th>Description</th><th class="right">Amount</th></tr></thead><tbody><?php if(count($voucher_lines) > 1){ foreach($voucher_lines as $voucher_line){ ?><tr><td><?= supplier_display_text('Supplier'); ?> due payment for <?= htmlspecialchars($voucher_for($voucher_line['purchase_no'])); ?></td><td class="right"><?= number_format($voucher_line['amount'], 2); ?></td></tr><?php } ?><tr><td><strong>Total Paid</strong></td><td class="right amount">BDT <?= number_format((float)$payment['amount'], 2); ?></td></tr><?php }else{ ?><tr><td><?= supplier_display_text('Supplier'); ?> due payment for <?= htmlspecialchars($voucher_for($payment['purchase_no'] ?: '')); ?></td><td class="right amount">BDT <?= number_format((float)$payment['amount'], 2); ?></td></tr><?php } ?></tbody></table>
<table class="details" style="width:50%;margin-left:auto;margin-top:14px"><tbody>
<?php if($voucher_partner){ ?>
<tr><td>Previous Balance</td><td class="right"><?= htmlspecialchars(partner_net_text($voucher_net_before)); ?></td></tr>
<tr><td>Paid Now</td><td class="right">BDT <?= number_format((float)$payment['amount'], 2); ?></td></tr>
<tr><td><strong>Balance</strong></td><td class="right"><strong><?= htmlspecialchars(partner_net_text($voucher_net_after)); ?></strong></td></tr>
<?php }else{ ?>
<tr><td>Previous Due</td><td class="right">BDT <?= number_format($voucher_previous_due, 2); ?></td></tr>
<tr><td>Paid Now</td><td class="right">BDT <?= number_format((float)$payment['amount'], 2); ?></td></tr>
<tr><td><strong>Remaining Due</strong></td><td class="right"><strong>BDT <?= number_format($voucher_remaining_due, 2); ?></strong></td></tr>
<?php } ?>
</tbody></table>
<?php if(trim((string)$payment['note']) !== ''){ ?><div class="note"><strong>Note</strong><br><?= htmlspecialchars($payment['note']); ?></div><?php } ?><footer class="footer"><div>Generated on <?= date('d-m-Y h:i A'); ?></div><div class="sign">Authorized Signature</div></footer><div style="text-align:center;margin-top:18px;padding-top:8px;border-top:1px solid #e5eaf1;font-size:11px;color:#94a3b8">Powered by You2 Technologies</div></main>
</body></html>
