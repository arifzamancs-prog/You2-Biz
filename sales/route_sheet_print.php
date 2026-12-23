<?php
// Route sheet print — laid out like the paper "Daily Work Report": SR, driver, route, date and
// day; per product the pack size, Phase 1 / Phase 2 / Return / Damage / Sold in Ctn + Pcs, rate and
// value; then total, expense / commission and net, and the three signatures. ?all=1 lists every
// active product (a blank form to fill by hand in the morning).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/route_sales_helper.php';
require_once '../includes/printing_helper.php';
require_once '../includes/invoice_pad_ui.php';

$user_id = (int)$_SESSION['user_id'];
if (!route_sales_enabled($conn, $user_id)) { header('Location: invoice_list.php'); exit; }
$sheet = route_sheet_get($conn, $user_id, (int)($_GET['id'] ?? 0));
if (!$sheet) { header('Location: route_sheets.php'); exit; }
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$all = !empty($_GET['all']) && $sheet['status'] === 'open';
$rows = array_values(array_filter(route_sheet_rows($conn, $user_id, $sheet), fn($r) => $all || $r['issued'] > 0 || $r['invoiced'] > 0));
$settled = $sheet['status'] === 'settled';
$profile = function_exists('printing_company_profile_data') ? printing_company_profile_data($conn) : [];
$company = trim((string)($profile['name'] ?? $profile['company_name'] ?? ($_SESSION['user_name'] ?? '')));
$company_address = trim((string)($profile['address'] ?? ''));
$company_phone = trim((string)($profile['phone'] ?? ''));
if (function_exists('printing_branch_contact') && ($branch_contact = printing_branch_contact($conn, (int)$sheet['branch_id']))) {
    $company_address = $branch_contact['address'];
    $company_phone = $branch_contact['phone'];
}
$company_logo_url = should_print_company_logo($conn) ? current_print_company_logo_url($conn) : '';
// Printing Option: Company Profile Inactive + an Invoice Header image -> the image replaces the company block.
$GLOBALS['printing_branch_context'] = (int)$sheet['branch_id'];
$show_company_block = should_print_company_profile($conn);
$header_image_url = $show_company_block ? '' : print_invoice_header_url($conn);
// Sheet Settings (as Invoice Settings): pad, objects, text and moved parts, saved for the company.
$pad_ui = invoice_pad_ui($conn, $user_id, 'distribution', true, ['top' => 10, 'side' => 10, 'bottom' => 12]);
if ($pad_ui['image']) {
    // The pad already carries the company header.
    $show_company_block = false;
    $header_image_url = '';
}
$part = fn($key, $resizable = false) => invoice_pad_ui_part_attr($pad_ui, $key, $resizable);
$expenses = mysqli_fetch_all(mysqli_query($conn, 'SELECT title, amount FROM route_sheet_expenses WHERE sheet_id=' . (int)$sheet['id'] . ' ORDER BY id'), MYSQLI_ASSOC);
$cell = static function ($qty, $pack, $show) {
    if (!$show) return '<td></td><td></td>';
    [$c, $p] = route_split($qty, $pack);
    return '<td class="n">' . ($c ?: '') . '</td><td class="n">' . ($p ?: '') . '</td>';
};
$total = 0.0;
?><!doctype html>
<html><head><meta charset="utf-8"><title>Distribution Sheet <?= $h($sheet['sheet_no']) ?></title>
<style>
*{box-sizing:border-box}body{margin:0;background:#eef2f7;color:#111;font-family:Arial,Helvetica,sans-serif}
.toolbar{width:210mm;margin:14px auto 0;display:flex;gap:8px;justify-content:flex-end}
.toolbar a,.toolbar button{background:#1769e0;color:#fff;border:0;border-radius:5px;padding:8px 14px;font-size:13px;text-decoration:none;cursor:pointer}
.toolbar a.light{background:#fff;color:#1769e0;border:1px solid #1769e0}
.page{width:210mm;min-height:297mm;margin:10px auto 20px;background:#fff;padding:10mm 10mm 12mm;box-shadow:0 6px 24px rgba(0,0,0,.08)}
.company{display:flex;align-items:center;justify-content:center;gap:12px;text-align:center}
.company img{max-height:60px;max-width:140px}
.company .muted{font-size:12px;color:#333}
.header-image{text-align:center}.header-image img{max-width:100%;max-height:40mm}
h1{font-size:26px;text-align:center;margin:0}h2{font-size:15px;text-align:center;margin:2px 0 10px;font-weight:600}
.inv-btn{background:#fff!important;color:#1769e0!important;border:1px solid #1769e0!important}
.meta{display:grid;grid-template-columns:1fr 1fr;gap:4px 24px;font-size:12px;margin-bottom:8px}
.meta div{border-bottom:1px dotted #555;padding:2px 0}.meta b{font-weight:600}
table{width:100%;border-collapse:collapse;font-size:11px}
th,td{border:1px solid #000;padding:3px 4px}th{background:#f2f2f2;font-weight:700;text-align:center}
td.n{text-align:right;white-space:nowrap}td.c{text-align:center}
.foot{display:flex;justify-content:space-between;align-items:flex-end;margin-top:8px;gap:20px}
.sum{width:auto;margin-left:auto;border-collapse:collapse;font-size:12px;min-width:280px}.sum td:first-child{white-space:nowrap}.sum td{border:1px solid #000;padding:4px 8px}.sum td:last-child{text-align:right;min-width:110px}
.signs{display:flex;justify-content:space-between;margin-top:46px;font-size:12px}.signs div{border-top:1px solid #000;padding-top:4px;min-width:150px;text-align:center}
.powered{text-align:center;font-size:10px;color:#666;margin-top:14px}
@page{size:A4;margin:8mm}
@media print{body{background:#fff}.toolbar{display:none}.page{box-shadow:none;margin:0;width:auto;min-height:0;padding:0}}
</style>
<?= invoice_pad_ui_head($pad_ui); ?>
</head><body>
<div class="toolbar">
    <?= invoice_pad_ui_button($pad_ui); ?>
    <?php if ($sheet['status'] === 'open') { ?><a class="light" href="?id=<?= (int)$sheet['id'] ?><?= $all ? '' : '&all=1' ?>"><?= $all ? 'Only products on the sheet' : 'All products (blank form)' ?></a><?php } ?>
    <button onclick="window.print()">Print</button>
</div>
<?= invoice_pad_ui_panel($pad_ui); ?>
<main class="page">
<?= invoice_pad_ui_layer($pad_ui); ?>
<div class="page-body">
    <?php if ($show_company_block) { ?>
    <div class="company"<?= $part('company') ?>>
        <?php if ($company_logo_url !== '') { ?><img src="<?= $h($company_logo_url) ?>" alt=""><?php } ?>
        <div>
            <h1><?= $h($company !== '' ? $company : 'Company') ?></h1>
            <?php if ($company_address !== '' && $company_address !== 'None') { ?><div class="muted"><?= $h($company_address) ?></div><?php } ?>
            <?php if ($company_phone !== '' && $company_phone !== 'None') { ?><div class="muted">Phone: <?= $h($company_phone) ?></div><?php } ?>
        </div>
    </div>
    <?php } elseif ($header_image_url !== '') { ?>
    <div class="header-image"<?= $part('header', true) ?>><img src="<?= $h($header_image_url) ?>" alt=""<?= invoice_pad_ui_part_img_style($pad_ui, 'header') ?>></div>
    <?php } ?>
    <div class="title"<?= $part('title') ?>><h2<?= invoice_pad_ui_heading_attr($pad_ui) ?>>Daily Work Report</h2></div>
    <div class="meta">
        <div><b>SR / Representative:</b> <?= $h($sheet['sr_name'] ?? '') ?></div>
        <div><b>Date:</b> <?= $h(date('d-m-Y', strtotime((string)$sheet['sheet_date']))) ?> &nbsp; <b>Day:</b> <?= $h(date('l', strtotime((string)$sheet['sheet_date']))) ?></div>
        <div><b>Driver:</b> <?= $h($sheet['driver_name'] ?? '') ?></div>
        <div><b>Area / Route:</b> <?= $h($sheet['route_name']) ?> &nbsp; <b>Sheet:</b> <?= $h($sheet['sheet_no']) ?></div>
    </div>
    <table>
        <thead>
            <tr><th rowspan="2">Sl</th><th rowspan="2">Product</th><th rowspan="2">Pack<br>Size</th><th colspan="2">Phase 1</th><th colspan="2">Phase 2</th><th colspan="2">Return</th><th colspan="2">Damage</th><th colspan="2">Sold</th><th rowspan="2">Rate</th><th rowspan="2">Total Value</th></tr>
            <tr><th>Ctn</th><th>Pcs</th><th>Ctn</th><th>Pcs</th><th>Ctn</th><th>Pcs</th><th>Ctn</th><th>Pcs</th><th>Ctn</th><th>Pcs</th></tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $i => $r) { $show_evening = $settled || $r['return'] > 0 || $r['damage'] > 0; $value = $show_evening ? $r['value'] : 0; $total += $value; ?>
            <tr>
                <td class="c"><?= $i + 1 ?></td>
                <td><?= $h($r['product_name']) ?></td>
                <td class="c"><?= $r['pack'] > 1 ? (int)$r['pack'] : '' ?></td>
                <?= $cell($r['phase1'], $r['pack'], $r['phase1'] > 0) ?>
                <?= $cell($r['phase2'], $r['pack'], $r['phase2'] > 0) ?>
                <?= $cell($r['return'], $r['pack'], $show_evening && $r['return'] > 0) ?>
                <?= $cell($r['damage'], $r['pack'], $show_evening && $r['damage'] > 0) ?>
                <?= $cell($r['sold'], $r['pack'], $show_evening && $r['sold'] > 0) ?>
                <td class="n"><?= number_format($r['rate'], 2) ?></td>
                <td class="n"><?= $show_evening && $value ? number_format($value, 2) : '' ?></td>
            </tr>
        <?php } ?>
        <?php for ($i = 0; $i < 2; $i++) { ?><tr><td>&nbsp;</td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td></tr><?php } ?>
        </tbody>
    </table>
    <div class="foot">
        <div style="font-size:11px;color:#333"><?php if ($settled && ((float)$sheet['shortage_value'] > 0 || (float)$sheet['cash_short'] > 0)) { ?>SR due: <?= number_format((float)$sheet['sr_due'], 2) ?> (short pieces <?= number_format((float)$sheet['shortage_value'], 2) ?>, cash <?= number_format((float)$sheet['cash_short'], 2) ?>)<?php } ?></div>
        <table class="sum"<?= $part('summary') ?>>
            <?php // Total: the goods sold for money (invoices + short pieces); Net: what the SR answers for (cash handed over + SR due). ?>
            <tr><td>Total Taka</td><td><?= $settled ? number_format((float)$sheet['sale_value'], 2) : ($total ? number_format($total, 2) : '') ?></td></tr>
            <tr><td>Expense / Commission</td><td><?= $settled ? number_format((float)$sheet['commission_amount'] + (float)$sheet['expense_total'], 2) : '' ?></td></tr>
            <tr><td><b>Net Taka</b></td><td><b><?= $settled ? number_format((float)$sheet['sale_value'] - (float)$sheet['commission_amount'] - (float)$sheet['expense_total'], 2) : '' ?></b></td></tr>
        </table>
    </div>
    <?php if ($settled && $expenses) { ?><div style="font-size:11px;margin-top:6px">Expenses: <?= $h(implode(', ', array_map(fn($e) => $e['title'] . ' ' . number_format((float)$e['amount'], 2), $expenses))) ?>; Commission <?= $h((float)$sheet['commission_pct']) ?>% = <?= number_format((float)$sheet['commission_amount'], 2) ?></div><?php } ?>
    <div class="print-end">
    <div class="signs"><div<?= $part('sign1') ?>>Accountant</div><div<?= $part('sign2') ?>>Sales Representative</div><div<?= $part('sign3') ?>>Owner / Manager</div></div>
    <div class="powered"<?= $part('powered') ?>>Powered by You2 Technologies</div>
    </div>
</div>
</main>
<?= invoice_pad_ui_script($pad_ui); ?>
</body></html>
