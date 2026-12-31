<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/printing_helper.php';
require_once '../includes/branch_helper.php';
require_once '../includes/customer_due_allocation_helper.php';

$user_id = (int)$_SESSION['user_id'];
ensure_customer_opening_due_tables($conn);
$receipt_no = trim((string)($_GET['no'] ?? ''));

// The wallet entry is the receipt itself: amount, wallet, collecting branch and time.
$stmt = mysqli_prepare(
    $conn,
    "SELECT t.*, w.wallet_name, COALESCE(NULLIF(b.branch_name, ''), 'Head Office') AS branch_name
     FROM transactions t
     LEFT JOIN wallets w ON w.id=t.wallet_id
     LEFT JOIN branches b ON b.id=t.branch_id
     WHERE t.user_id=? AND t.txn_no=? AND t.transaction_type='receive_payment'
     LIMIT 1"
);
mysqli_stmt_bind_param($stmt, "is", $user_id, $receipt_no);
mysqli_stmt_execute($stmt);
$receipt = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

if($receipt_no === '' || !$receipt){
    die('Money Receipt Not Found');
}

// Multi-wallet payment: the other wallets' entries use the receipt number with "-2", "-3", ...
$split_stmt = mysqli_prepare(
    $conn,
    "SELECT t.amount, w.wallet_name
     FROM transactions t
     LEFT JOIN wallets w ON w.id=t.wallet_id
     WHERE t.user_id=? AND t.transaction_type='receive_payment' AND t.reference_id=?
     AND t.txn_no REGEXP CONCAT('^', ?, '-[0-9]{1,2}$')
     ORDER BY t.id"
);
$receipt_regex = preg_quote($receipt_no);
$receipt_reference_id = (int)$receipt['reference_id'];
mysqli_stmt_bind_param($split_stmt, "iis", $user_id, $receipt_reference_id, $receipt_regex);
mysqli_stmt_execute($split_stmt);
$split_rows = mysqli_fetch_all(mysqli_stmt_get_result($split_stmt), MYSQLI_ASSOC);

if($split_rows){
    $wallet_parts = [(string)$receipt['wallet_name'] . ': ' . number_format((float)$receipt['amount'], 2)];

    foreach($split_rows as $split_row){
        $receipt['amount'] = (float)$receipt['amount'] + (float)$split_row['amount'];
        $wallet_parts[] = (string)$split_row['wallet_name'] . ': ' . number_format((float)$split_row['amount'], 2);
    }

    $receipt['wallet_name'] = implode(', ', $wallet_parts);
}

// Due entries this payment cleared (they may belong to different branches).
$stmt = mysqli_prepare(
    $conn,
    "SELECT cp.customer_id, cp.amount, i.invoice_no, d.due_no,
            COALESCE(NULLIF(b.branch_name, ''), 'Head Office') AS branch_name
     FROM customer_payments cp
     LEFT JOIN invoices i ON i.id=cp.invoice_id
     LEFT JOIN customer_opening_dues d ON d.id=cp.opening_due_id
     LEFT JOIN branches b ON b.id=cp.branch_id
     WHERE cp.user_id=? AND cp.receipt_no=?
     ORDER BY cp.id"
);
mysqli_stmt_bind_param($stmt, "is", $user_id, $receipt_no);
mysqli_stmt_execute($stmt);
$lines = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
foreach($lines as &$line){
    $line['reference_no'] = (string)($line['invoice_no'] ?? $line['due_no'] ?? '');
}
unset($line);

$customer = null;
$customer_id = (int)($lines[0]['customer_id'] ?? 0);

if($customer_id > 0){
    $stmt = mysqli_prepare($conn, "SELECT customer_name, customer_code, phone FROM customers WHERE id=? AND user_id=?");
    mysqli_stmt_bind_param($stmt, "ii", $customer_id, $user_id);
    mysqli_stmt_execute($stmt);
    $customer = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
}else{
    // Instant (unregistered) customer: the wallet entry points at the invoice.
    $stmt = mysqli_prepare(
        $conn,
        "SELECT i.invoice_no, i.customer_name, COALESCE(NULLIF(b.branch_name, ''), 'Head Office') AS branch_name
         FROM invoices i LEFT JOIN branches b ON b.id=i.branch_id
         WHERE i.id=? AND i.user_id=?"
    );
    $reference_id = (int)$receipt['reference_id'];
    mysqli_stmt_bind_param($stmt, "ii", $reference_id, $user_id);
    mysqli_stmt_execute($stmt);
    $invoice = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    if($invoice){
        $customer = ['customer_name' => $invoice['customer_name'], 'customer_code' => '', 'phone' => ''];
        $lines = [[
            'amount' => (float)$receipt['amount'],
            'reference_no' => $invoice['invoice_no'],
            'branch_name' => $invoice['branch_name'],
        ]];
    }
}

// Due still open after this receipt, across all branches.
$remaining_due = null;
if($customer_id > 0){
    $stmt = mysqli_prepare(
        $conn,
        "SELECT GREATEST(
            COALESCE((SELECT SUM(total_amount) FROM invoices WHERE user_id=? AND customer_id=? AND accounting_status='posted'),0)
            + COALESCE((SELECT SUM(amount) FROM customer_opening_dues WHERE user_id=? AND customer_id=?),0)
            - COALESCE((SELECT SUM(amount) FROM customer_payments WHERE user_id=? AND customer_id=?),0),
            0
        ) AS due"
    );
    mysqli_stmt_bind_param($stmt, "iiiiii", $user_id, $customer_id, $user_id, $customer_id, $user_id, $customer_id);
    mysqli_stmt_execute($stmt);
    $remaining_due = (float)(mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['due'] ?? 0);
}

// "Two Thousand Two Hundred Fifty Taka Only" (lakh / crore, as written in Bangladesh), and paisa.
if(!function_exists('money_receipt_words')){
    function money_receipt_words($amount)
    {
        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
        $two = function ($n) use ($ones, $tens) { return $n < 20 ? $ones[$n] : trim($tens[intdiv($n, 10)] . ' ' . $ones[$n % 10]); };
        $three = function ($n) use ($ones, $two) { $h = intdiv($n, 100); $r = $n % 100; return trim(($h ? $ones[$h] . ' Hundred' : '') . ($r ? ' ' . $two($r) : '')); };
        $amount = round(abs((float)$amount), 2);
        $taka = (int)floor($amount);
        $paisa = (int)round(($amount - $taka) * 100);
        $parts = [];
        $crore = intdiv($taka, 10000000); $taka %= 10000000;
        $lakh = intdiv($taka, 100000); $taka %= 100000;
        $thousand = intdiv($taka, 1000); $taka %= 1000;
        if ($crore) $parts[] = trim(str_replace(' Taka Only', '', money_receipt_words($crore))) . ' Crore';
        if ($lakh) $parts[] = $two($lakh) . ' Lakh';
        if ($thousand) $parts[] = $two($thousand) . ' Thousand';
        if ($taka) $parts[] = $three($taka);
        $words = trim(implode(' ', array_filter($parts)));
        if ($words === '') $words = 'Zero';
        return $words . ' Taka' . ($paisa ? ' and ' . $two($paisa) . ' Paisa' : '') . ' Only';
    }
}

if(!function_exists('contact_name_with_code')){
    function contact_name_with_code($name, $code)
    {
        $code = trim((string)$code);

        return $code === '' ? (string)$name : $name . ' (ID: ' . $code . ')';
    }
}

$stmt = mysqli_prepare($conn, "SELECT name, address, email, phone FROM users WHERE id=?");
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$profile = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

$account_name = $profile['name'] ?? 'Account';
$account_address = $profile['address'] ?? '';
$account_phone = $profile['phone'] ?? '';
// Multi-branch: address and phone of the branch that collected the payment.
if($print_branch_contact = printing_branch_contact($conn, (int)($receipt['branch_id'] ?? 0))){
    $account_address = $print_branch_contact['address'];
    $account_phone = $print_branch_contact['phone'];
}
$pos_printing = is_pos_printing($conn);
$custom_printing = is_custom_printing($conn);
$custom_size = current_printing_custom_size($conn);
$custom_top_margin = current_printing_custom_top_margin($conn);
$general_top_margin = current_printing_general_top_margin($conn);
$use_general_top_margin = should_use_general_top_margin($conn);
$print_page_size = $custom_printing
    ? $custom_size['width'] . 'in ' . $custom_size['height'] . 'in'
    : ($pos_printing ? printing_pos_page_size_css($conn) : 'A4');
$print_page_width = $custom_printing
    ? $custom_size['width'] . 'in'
    : ($pos_printing ? printing_pos_width_css($conn) : '210mm');
$print_page_margin = $custom_printing
    ? $custom_top_margin . 'in 12mm 12mm 12mm'
    : ($pos_printing ? printing_pos_margin_css($conn) : ($use_general_top_margin ? $general_top_margin . 'in 12mm 12mm 12mm' : '12mm'));
$general_printing = current_printing_option($conn) === 'general';
$general_page_padding_top = $use_general_top_margin ? ($general_top_margin . 'in') : '22mm';
$screen_page_padding = $pos_printing
    ? '8px'
    : ($custom_printing
        ? ($custom_top_margin . 'in 18mm 22mm')
        : ($general_printing ? ($general_page_padding_top . ' 18mm 22mm') : '22mm 18mm'));
$company_logo_url = current_print_company_logo_url($conn);
// Brands (turned on by Super Admin): the branch's brand name and logo replace the company's.
if($print_brand = branch_brand_print_identity($conn, (int)$user_id, (int)($receipt['branch_id'] ?? 0))){
    $account_name = $print_brand['name'];
    if($print_brand['logo_url'] !== '') $company_logo_url = $print_brand['logo_url'];
}
$show_general_company_logo = $general_printing && should_print_company_logo($conn) && $company_logo_url !== '';

// Partner Ledger: a discount given with this receipt (taken off the due without cash).
$receipt_discount = 0.0;
$discount_table = mysqli_query($conn, "SHOW TABLES LIKE 'partner_discounts'");
if($discount_table && mysqli_num_rows($discount_table) > 0){
    $discount_stmt = mysqli_prepare($conn, "SELECT COALESCE(SUM(amount),0) FROM partner_discounts WHERE user_id=? AND ref_no=? AND direction='given'");
    mysqli_stmt_bind_param($discount_stmt, 'is', $user_id, $receipt_no);
    mysqli_stmt_execute($discount_stmt);
    $receipt_discount = round((float)(mysqli_fetch_row(mysqli_stmt_get_result($discount_stmt))[0] ?? 0), 2);
}

// ?style=voucher (Partner Ledger): the same receipt in the Payment Voucher look.
if(($_GET['style'] ?? '') === 'voucher'){
    $profile_email = $profile['email'] ?? '';
    $received_from = $customer ? contact_name_with_code($customer['customer_name'], $customer['customer_code'] ?? '') : 'Customer';
    $references = implode(', ', array_filter(array_column($lines, 'reference_no')));
    // Due before this receipt and after it (only for a registered customer).
    $voucher_previous_due = null;
    if($customer_id > 0){
        $first_row = mysqli_fetch_row(mysqli_query($conn, "SELECT MIN(id), MIN(created_at) FROM customer_payments WHERE user_id=" . (int)$user_id . " AND receipt_no='" . mysqli_real_escape_string($conn, $receipt_no) . "'"));
        $first_id = (int)($first_row[0] ?? 0);
        $at = mysqli_real_escape_string($conn, (string)($first_row[1] ?? date('Y-m-d H:i:s')));
        $due_row = mysqli_fetch_row(mysqli_query($conn, "SELECT
            COALESCE((SELECT SUM(total_amount) FROM invoices WHERE user_id=" . (int)$user_id . " AND customer_id={$customer_id} AND accounting_status='posted' AND created_at<='{$at}'),0)
            + COALESCE((SELECT SUM(amount) FROM customer_opening_dues WHERE user_id=" . (int)$user_id . " AND customer_id={$customer_id} AND created_at<='{$at}'),0)
            - COALESCE((SELECT SUM(amount) FROM customer_payments WHERE user_id=" . (int)$user_id . " AND customer_id={$customer_id} AND id<{$first_id}),0)"));
        $voucher_previous_due = max(round((float)($due_row[0] ?? 0), 2), 0);
        // Partner Shop: the partner's net balance (both sides) before and after this receipt.
        require_once __DIR__ . '/../includes/vendor_due_helper.php';
        $voucher_partner = partner_for_party($conn, $user_id, 0, $customer_id);
        if($voucher_partner){
            $voucher_net_before = partner_net_before($conn, $user_id, $voucher_partner, (string)($first_row[1] ?? date('Y-m-d H:i:s')), 0, 0, $first_id);
            $voucher_net_after = round($voucher_net_before - (float)$receipt['amount'] - $receipt_discount, 2);
        }
    }
?>
<!doctype html><html><head><meta charset="utf-8"><title>Receipt Voucher <?= htmlspecialchars($receipt_no); ?></title>
<style>
/* Dark header bars and the Total Due row print exactly as on screen; without this, browsers drop
   background colours when printing and their white text comes out faded on white paper. */
*{-webkit-print-color-adjust:exact;print-color-adjust:exact}
*{box-sizing:border-box}body{margin:0;background:#eef2f7;color:#172033;font-family:Arial,Helvetica,sans-serif}.toolbar{width:820px;margin:20px auto 0;text-align:right}.toolbar button{background:#1769e0;color:#fff;border:0;border-radius:5px;padding:9px 16px;font-weight:bold;cursor:pointer}.voucher{width:820px;margin:14px auto 30px;background:#fff;padding:46px 52px;box-shadow:0 10px 30px rgba(15,23,42,.12)}.head{display:flex;justify-content:space-between;border-bottom:3px solid #1769e0;padding-bottom:20px}.company{font-size:26px;font-weight:800;color:#102e58}.muted{color:#667085;font-size:13px;line-height:1.55}.title{text-align:right;font-size:22px;font-weight:800;letter-spacing:1px;color:#1769e0}.grid{display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-top:28px}.box{border:1px solid #d9e1ec;border-radius:7px;padding:17px}.label{font-size:11px;text-transform:uppercase;letter-spacing:.7px;color:#667085;font-weight:bold;margin-bottom:7px}.value{font-size:16px;font-weight:700}.details{width:100%;border-collapse:collapse;margin-top:26px}.details th{background:#102e58;color:#fff;text-align:left;padding:12px}.details td{padding:14px;border-bottom:1px solid #dfe6ef}.right{text-align:right}.amount{font-size:22px;font-weight:800;color:#16803c}.note{margin-top:22px;border-left:4px solid #1769e0;background:#f6f9fd;padding:13px;white-space:pre-line}.footer{display:flex;justify-content:space-between;margin-top:48px;color:#667085;font-size:12px}.sign{width:180px;border-top:1px solid #9aa7b8;padding-top:7px;text-align:center}@media print{body{background:#fff}.toolbar{display:none}.voucher{box-shadow:none;margin:0;width:100%;padding:0}}
</style></head><body>
<div class="toolbar"><button onclick="window.print()">Print Voucher</button></div>
<main class="voucher"><header class="head"><div><div class="company"><?= htmlspecialchars($account_name); ?></div><div class="muted"><?= nl2br(htmlspecialchars($account_address)); ?><br><?= htmlspecialchars($account_phone); ?><?= $account_phone !== '' && $profile_email !== '' ? ' · ' : ''; ?><?= htmlspecialchars($profile_email); ?></div></div><div><div class="title">RECEIPT VOUCHER</div><div class="muted" style="text-align:right;margin-top:8px">Voucher No: <?= htmlspecialchars($receipt_no); ?><br>Date: <?= htmlspecialchars(app_date($receipt['txn_date'] ?? $receipt['created_at'] ?? date('Y-m-d'))); ?></div></div></header>
<section class="grid"><div class="box"><div class="label">Received From</div><div class="value"><?= htmlspecialchars($received_from); ?></div><div class="muted"><?= htmlspecialchars((string)($customer['phone'] ?? '')); ?></div></div><div class="box"><div class="label">Received To Wallet</div><div class="value"><?= htmlspecialchars($receipt['wallet_name'] ?: '—'); ?></div><div class="label" style="margin-top:15px">Invoice Reference</div><div class="value"><?= htmlspecialchars($references !== '' ? $references : '—'); ?></div></div></section>
<table class="details"><thead><tr><th>Description</th><th class="right">Amount</th></tr></thead><tbody>
<?php foreach($lines as $line){ ?><tr><td>Due payment received for <?= htmlspecialchars($line['reference_no'] !== '' ? $line['reference_no'] : 'previous due'); ?></td><td class="right"><?= number_format((float)$line['amount'], 2); ?></td></tr><?php } ?>
<tr><td><strong>Total Received</strong></td><td class="right amount">BDT <?= number_format((float)$receipt['amount'], 2); ?></td></tr>
<?php if($receipt_discount > 0){ ?><tr><td>Discount given</td><td class="right">BDT <?= number_format($receipt_discount, 2); ?></td></tr><tr><td><strong>Total cleared</strong></td><td class="right"><strong>BDT <?= number_format((float)$receipt['amount'] + $receipt_discount, 2); ?></strong></td></tr><?php } ?>
</tbody></table>
<?php if(!empty($voucher_partner)){ ?><table class="details" style="width:50%;margin-left:auto;margin-top:14px"><tbody>
<tr><td>Previous Balance</td><td class="right"><?= htmlspecialchars(partner_net_text($voucher_net_before)); ?></td></tr>
<tr><td>Received Now</td><td class="right">BDT <?= number_format((float)$receipt['amount'], 2); ?></td></tr>
<?php if($receipt_discount > 0){ ?><tr><td>Discount</td><td class="right">BDT <?= number_format($receipt_discount, 2); ?></td></tr><?php } ?>
<tr><td><strong>Balance</strong></td><td class="right"><strong><?= htmlspecialchars(partner_net_text($voucher_net_after)); ?></strong></td></tr>
</tbody></table><?php }elseif($voucher_previous_due !== null){ ?><table class="details" style="width:50%;margin-left:auto;margin-top:14px"><tbody>
<tr><td>Previous Due</td><td class="right">BDT <?= number_format($voucher_previous_due, 2); ?></td></tr>
<tr><td>Received Now</td><td class="right">BDT <?= number_format((float)$receipt['amount'], 2); ?></td></tr>
<?php if($receipt_discount > 0){ ?><tr><td>Discount</td><td class="right">BDT <?= number_format($receipt_discount, 2); ?></td></tr><?php } ?>
<tr><td><strong>Remaining Due</strong></td><td class="right"><strong>BDT <?= number_format(max($voucher_previous_due - (float)$receipt['amount'] - $receipt_discount, 0), 2); ?></strong></td></tr>
</tbody></table><?php } ?>
<?php if(trim((string)($receipt['note'] ?? '')) !== ''){ ?><div class="note"><strong>Note</strong><br><?= htmlspecialchars($receipt['note']); ?></div><?php } ?><footer class="footer"><div>Generated on <?= date('d-m-Y h:i A'); ?></div><div class="sign">Authorized Signature</div></footer><div style="text-align:center;margin-top:18px;padding-top:8px;border-top:1px solid #e5eaf1;font-size:11px;color:#94a3b8">Powered by You2 Technologies</div></main>
</body></html>
<?php
    exit;
}

?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>Money Receipt <?= htmlspecialchars($receipt_no); ?></title>

<style>
/* Dark header bars and the Total Due row print exactly as on screen; without this, browsers drop
   background colours when printing and their white text comes out faded on white paper. */
*{-webkit-print-color-adjust:exact;print-color-adjust:exact}
@page{
    size:<?= htmlspecialchars($print_page_size); ?>;
    margin:<?= htmlspecialchars($print_page_margin); ?>;
}

*{
    box-sizing:border-box;
}

body{
    background:#eef1f5;
    color:#111827;
    font-family:Arial, Helvetica, sans-serif;
    font-size:<?= $pos_printing ? '11px' : '13px'; ?>;
    line-height:1.4;
    margin:0;
}

.page{
    background:#fff;
    box-shadow:0 8px 28px rgba(15,23,42,.16);
    margin:18px auto;
    padding:<?= htmlspecialchars($screen_page_padding); ?>;
    width:<?= htmlspecialchars($print_page_width); ?>;
}

.toolbar{
    margin:18px auto 0;
    text-align:right;
    width:<?= htmlspecialchars($print_page_width); ?>;
}

.btn{
    background:#111827;
    border:0;
    border-radius:4px;
    color:#fff;
    cursor:pointer;
    padding:7px 12px;
}

.company-head{
    align-items:center;
    display:flex;
    gap:12px;
    justify-content:<?= $pos_printing ? 'center' : 'flex-start'; ?>;
    margin-bottom:6px;
}

.company-logo-print{
    flex:0 0 auto;
    max-height:54px;
    max-width:72px;
    object-fit:contain;
}

.text-center{
    text-align:center;
}

.text-right{
    text-align:right;
}

.muted{
    color:#5f6b7a;
}

h1{
    font-size:<?= $pos_printing ? '15px' : '26px'; ?>;
    margin:0 0 5px;
}

.title{
    border-bottom:<?= $pos_printing ? '1px dashed #111' : '2px solid #111827'; ?>;
    border-top:<?= $pos_printing ? '1px dashed #111' : '0'; ?>;
    font-size:<?= $pos_printing ? '12px' : '24px'; ?>;
    font-weight:bold;
    margin:<?= $pos_printing ? '8px 0' : '18px 0'; ?>;
    padding:<?= $pos_printing ? '5px 0' : '0 0 14px'; ?>;
    text-align:<?= $pos_printing ? 'center' : 'left'; ?>;
    text-transform:uppercase;
}

.line{
    display:flex;
    justify-content:space-between;
    gap:10px;
    padding:2px 0;
}

table{
    border-collapse:collapse;
    margin-top:<?= $pos_printing ? '8px' : '18px'; ?>;
    width:100%;
}

th,
td{
    border-bottom:<?= $pos_printing ? '1px dashed #bbb' : '1px solid #e5e7eb'; ?>;
    padding:<?= $pos_printing ? '4px 0' : '9px 8px'; ?>;
    vertical-align:top;
}

th{
    background:<?= $pos_printing ? 'transparent' : '#111827'; ?>;
    color:<?= $pos_printing ? '#111' : '#fff'; ?>;
    font-size:<?= $pos_printing ? '10px' : '12px'; ?>;
    text-align:left;
}

.summary td{
    border:0;
    padding:2px 0;
}

.grand td{
    border-top:1px dashed #111;
    font-size:<?= $pos_printing ? '13px' : '15px'; ?>;
    font-weight:bold;
    padding-top:5px;
}

.signatures{
    display:flex;
    justify-content:space-between;
    margin-top:60px;
}

.signatures span{
    border-top:1px solid #111;
    min-width:160px;
    padding-top:4px;
    text-align:center;
}

@media print{
    body{
        background:#fff;
    }

    .toolbar{
        display:none;
    }

    .page{
        box-shadow:none;
        margin:0;
        padding:0;
        width:auto;
    }
}
</style>
<?php if(!$pos_printing){ echo printing_fit_one_page_html('.page', printing_fit_area_mm($conn)); } ?>
<?= $pos_printing ? printing_pos_fit_script($conn, '.page', $print_page_margin) : ''; // POS: one page as tall as the receipt ?>
</head>

<body>

<div class="toolbar">
    <a class="btn" href="receive_payment.php<?= isset($_GET['back']) ? '?success=1&receipt=' . urlencode($receipt_no) : ''; ?>" style="text-decoration:none;">Back</a>
    <button class="btn" onclick="window.print()">Print</button>
</div>

<?php if(!$pos_printing){
    // A4 / custom size: letterhead, receipt box, received-from and payment boxes, references,
    // amount in words, totals and signatures.
    $mr_date = app_datetime($receipt['created_at']);
    $mr_from = $customer ? contact_name_with_code($customer['customer_name'], $customer['customer_code'] ?? '') : 'Customer';
    // Due just before this receipt (registered customer), so an old receipt still shows its own figures.
    $mr_previous_due = null;
    $mr_remaining_due = $remaining_due;
    if($customer_id > 0){
        $mr_first = mysqli_fetch_row(mysqli_query($conn, "SELECT MIN(id), MIN(created_at) FROM customer_payments WHERE user_id=" . (int)$user_id . " AND receipt_no='" . mysqli_real_escape_string($conn, $receipt_no) . "'"));
        $mr_first_id = (int)($mr_first[0] ?? 0);
        $mr_at = mysqli_real_escape_string($conn, (string)($mr_first[1] ?? date('Y-m-d H:i:s')));
        $mr_due_row = mysqli_fetch_row(mysqli_query($conn, "SELECT
            COALESCE((SELECT SUM(total_amount) FROM invoices WHERE user_id=" . (int)$user_id . " AND customer_id={$customer_id} AND accounting_status='posted' AND created_at<='{$mr_at}'),0)
            + COALESCE((SELECT SUM(amount) FROM customer_opening_dues WHERE user_id=" . (int)$user_id . " AND customer_id={$customer_id} AND created_at<='{$mr_at}'),0)
            - COALESCE((SELECT SUM(amount) FROM customer_payments WHERE user_id=" . (int)$user_id . " AND customer_id={$customer_id} AND id<{$mr_first_id}),0)"));
        $mr_previous_due = max(round((float)($mr_due_row[0] ?? 0), 2), 0);
        $mr_remaining_due = max(round($mr_previous_due - (float)$receipt['amount'] - $receipt_discount, 2), 0);
    }
?>
<style>
.mr{color:#1f2937;font-size:13px}
.mr-head{display:flex;justify-content:space-between;align-items:flex-start;gap:20px;padding-bottom:14px;border-bottom:3px solid #1d4ed8}
.mr-co{display:flex;align-items:center;gap:14px}
.mr-co img{max-height:64px;max-width:90px;object-fit:contain}
.mr-co h1{font-size:24px;margin:0 0 3px;color:#0f172a;letter-spacing:.2px}
.mr-co .mr-sub{color:#64748b;font-size:12px;line-height:1.5}
.mr-badge{text-align:right}
.mr-badge .mr-title{display:inline-block;background:#1d4ed8;color:#fff;font-weight:800;letter-spacing:2px;font-size:15px;padding:7px 16px;border-radius:4px}
.mr-badge .mr-meta{margin-top:8px;font-size:12px;color:#475569;line-height:1.7}
.mr-badge .mr-meta b{color:#0f172a}
.mr-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-top:18px}
.mr-box{border:1px solid #dbe3ee;border-radius:6px;padding:11px 14px;background:#fafcff}
.mr-label{font-size:10.5px;text-transform:uppercase;letter-spacing:.8px;color:#64748b;font-weight:700;margin-bottom:5px}
.mr-value{font-size:15px;font-weight:700;color:#0f172a}
.mr-small{font-size:12px;color:#475569;margin-top:2px}
.mr-kv{display:flex;justify-content:space-between;font-size:12.5px;padding:2px 0}
.mr-kv span{color:#64748b}
.mr-table{width:100%;border-collapse:collapse;margin-top:18px}
.mr-table th{background:#0f172a;color:#fff;font-size:11.5px;text-transform:uppercase;letter-spacing:.5px;padding:8px 10px;text-align:left;border:0}
.mr-table td{padding:8px 10px;border-bottom:1px solid #e5eaf1;font-size:13px}
.mr-table tr:nth-child(even) td{background:#f8fafc}
.mr-table .r{text-align:right}
.mr-bottom{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;margin-top:16px}
.mr-words{flex:1;border-left:4px solid #1d4ed8;background:#f1f5fd;padding:10px 12px;border-radius:0 6px 6px 0}
.mr-words .mr-value{font-size:13.5px;font-style:italic;font-weight:600}
.mr-sum{width:270px;border:1px solid #dbe3ee;border-radius:6px;overflow:hidden}
.mr-sum div{display:flex;justify-content:space-between;padding:7px 12px;font-size:13px;border-bottom:1px solid #e5eaf1}
.mr-sum div span{color:#475569}
.mr-sum .mr-total{background:#1d4ed8;color:#fff;font-weight:800;font-size:15px;border-bottom:0}
.mr-sum .mr-total span{color:#fff}
.mr-sum .mr-due b{color:#b91c1c}
.mr-note{margin-top:14px;font-size:12.5px;color:#334155;background:#fafafa;border:1px dashed #cbd5e1;border-radius:6px;padding:8px 12px;white-space:pre-line}
.mr-sign{display:flex;justify-content:space-between;margin-top:56px}
.mr-sign span{min-width:190px;border-top:1px solid #334155;padding-top:5px;text-align:center;font-size:12px;color:#334155}
.mr-foot{margin-top:18px;padding-top:8px;border-top:1px solid #e5eaf1;text-align:center;font-size:10.5px;color:#94a3b8}
</style>
<main class="page mr">
    <header class="mr-head">
        <div class="mr-co">
            <?php if($show_general_company_logo){ ?><img src="<?= htmlspecialchars($company_logo_url); ?>" alt="Company Logo"><?php } ?>
            <div>
                <h1><?= htmlspecialchars($account_name); ?></h1>
                <div class="mr-sub">
                    <?php if(!empty($account_address) && $account_address != 'None'){ ?><?= htmlspecialchars($account_address); ?><br><?php } ?>
                    <?php if(!empty($account_phone)){ ?>Phone: <?= htmlspecialchars($account_phone); ?><?php } ?>
                </div>
            </div>
        </div>
        <div class="mr-badge">
            <div class="mr-title">MONEY RECEIPT</div>
            <div class="mr-meta">Receipt No: <b><?= htmlspecialchars($receipt_no); ?></b><br>Date: <b><?= htmlspecialchars($mr_date); ?></b></div>
        </div>
    </header>

    <section class="mr-grid">
        <div class="mr-box">
            <div class="mr-label">Received From</div>
            <div class="mr-value"><?= htmlspecialchars($mr_from); ?></div>
            <?php if(!empty($customer['phone'])){ ?><div class="mr-small">Phone: <?= htmlspecialchars($customer['phone']); ?></div><?php } ?>
        </div>
        <div class="mr-box">
            <div class="mr-label">Payment Details</div>
            <div class="mr-kv"><span>Received In</span><b><?= htmlspecialchars((string)$receipt['wallet_name']); ?></b></div>
            <div class="mr-kv"><span>Received At</span><b><?= htmlspecialchars($receipt['branch_name']); ?></b></div>
        </div>
    </section>

    <table class="mr-table">
        <thead><tr><th style="width:44px">SL</th><th>Due Reference</th><th>Branch</th><th class="r">Amount (BDT)</th></tr></thead>
        <tbody>
        <?php foreach($lines as $mr_i => $line){ ?>
            <tr><td><?= $mr_i + 1; ?></td><td><?= htmlspecialchars($line['reference_no'] !== '' ? $line['reference_no'] : 'Previous due'); ?></td><td><?= htmlspecialchars($line['branch_name']); ?></td><td class="r"><?= number_format((float)$line['amount'], 2); ?></td></tr>
        <?php } ?>
        </tbody>
    </table>

    <section class="mr-bottom">
        <div class="mr-words">
            <div class="mr-label">Amount in Words</div>
            <div class="mr-value"><?= htmlspecialchars(money_receipt_words((float)$receipt['amount'])); ?></div>
        </div>
        <div class="mr-sum">
            <?php if($mr_previous_due !== null){ ?><div><span>Previous Due</span><b>BDT <?= number_format($mr_previous_due, 2); ?></b></div><?php } ?>
            <div class="mr-total"><span>Total Received</span><span>BDT <?= number_format((float)$receipt['amount'], 2); ?></span></div>
            <?php if($receipt_discount > 0){ ?><div><span>Discount</span><b>BDT <?= number_format($receipt_discount, 2); ?></b></div><?php } ?>
            <?php if($mr_remaining_due !== null){ ?><div class="mr-due"><span>Remaining Due</span><b>BDT <?= number_format($mr_remaining_due, 2); ?></b></div><?php } ?>
        </div>
    </section>

    <?php if(trim((string)($receipt['note'] ?? '')) !== ''){ ?><div class="mr-note"><b>Note:</b> <?= htmlspecialchars((string)$receipt['note']); ?></div><?php } ?>

    <div class="mr-sign"><span>Customer Signature</span><span>Authorized Signature</span></div>
    <footer class="mr-foot"><span>Powered by You2 Technologies</span></footer>
</main>
<?php }else{ ?>
<main class="page">
    <div class="<?= $pos_printing ? 'text-center' : ''; ?>">
        <div class="company-head">
            <?php if(!$pos_printing && $show_general_company_logo){ ?>
                <img src="<?= htmlspecialchars($company_logo_url); ?>" alt="Company Logo" class="company-logo-print">
            <?php } ?>
            <h1><?= htmlspecialchars($account_name); ?></h1>
        </div>
        <?php if(!empty($account_address) && $account_address != 'None'){ ?>
            <div class="muted"><?= htmlspecialchars($account_address); ?></div>
        <?php } ?>
        <?php if(!empty($account_phone)){ ?>
            <div class="muted">Phone: <?= htmlspecialchars($account_phone); ?></div>
        <?php } ?>
    </div>

    <div class="title">Money Receipt</div>

    <div class="line">
        <span>Receipt No</span>
        <strong><?= htmlspecialchars($receipt_no); ?></strong>
    </div>
    <div class="line">
        <span>Date</span>
        <span><?= htmlspecialchars(app_datetime($receipt['created_at'])); ?></span>
    </div>
    <?php if($customer){ ?>
        <div class="line">
            <span>Customer</span>
            <span><?= htmlspecialchars(contact_name_with_code($customer['customer_name'], $customer['customer_code'] ?? '')); ?></span>
        </div>
        <?php if(!empty($customer['phone'])){ ?>
            <div class="line">
                <span>Phone</span>
                <span><?= htmlspecialchars($customer['phone']); ?></span>
            </div>
        <?php } ?>
    <?php } ?>
    <div class="line">
        <span>Received At</span>
        <span><?= htmlspecialchars($receipt['branch_name']); ?></span>
    </div>
    <div class="line">
        <span>Received In</span>
        <span><?= htmlspecialchars((string)$receipt['wallet_name']); ?></span>
    </div>

    <table>
        <thead>
        <tr>
            <th>Due Reference</th>
            <th>Branch</th>
            <th class="text-right">Paid</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach($lines as $line){ ?>
            <tr>
                <td><?= htmlspecialchars($line['reference_no']); ?></td>
                <td><?= htmlspecialchars($line['branch_name']); ?></td>
                <td class="text-right"><?= number_format((float)$line['amount'], 2); ?></td>
            </tr>
        <?php } ?>
        </tbody>
    </table>

    <table class="summary">
        <tr class="grand">
            <td>Total Received</td>
            <td class="text-right">BDT <?= number_format((float)$receipt['amount'], 2); ?></td>
        </tr>
        <?php if($remaining_due !== null){ ?>
            <tr>
                <td>Remaining Due</td>
                <td class="text-right">BDT <?= number_format($remaining_due, 2); ?></td>
            </tr>
        <?php } ?>
    </table>

    <?php if(!$pos_printing){ ?>
        <div class="signatures">
            <span>Customer Signature</span>
            <span>Authorized Signature</span>
        </div>
    <?php }else{ ?>
        <p class="text-center muted" style="margin-top:12px;">Thank you</p>
    <?php } ?>
</main>
<?php } ?>

<script>
window.addEventListener("load", function(){ window.print(); });
</script>

</body>
</html>
