<?php

// Printable transaction history (ledger) of one Partner Shop. ?type= limits it to one kind of
// entry (Brought, Paid, Given, Received, Opening Due), as the Type filter on the ledger page.
// partner_ledger_share.php shows this same page to the partner itself (public link, no login):
// it sets $partner and $user_id first, and the page then speaks to the partner ("You owe" =
// the partner owes) with the You2 Technologies panels beside the paper.
$public_view = defined('PARTNER_LEDGER_PUBLIC');
if (!$public_view) {
    require_once '../includes/auth.php';
}
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/partner_shop_helper.php';
require_once __DIR__ . '/../includes/printing_helper.php';

if (!$public_view) {
    $user_id = (int)$_SESSION['user_id'];
    if (!partner_shop_enabled($conn, $user_id)) {
        header('Location: invoice_list.php');
        exit;
    }
    $partner = partner_shop_get($conn, $user_id, (int)($_GET['id'] ?? 0));
    if (!$partner) {
        header('Location: partner_shops.php');
        exit;
    }
}
$types = ['Brought', 'Paid', 'Given', 'Received', 'Opening Due'];
$type = !$public_view && in_array((string)($_GET['type'] ?? ''), $types, true) ? (string)$_GET['type'] : '';

$balance = partner_shop_balances($conn, $user_id, $partner);
$rows = partner_shop_ledger_rows($conn, $user_id, $partner);
if ($type !== '') $rows = array_values(array_filter($rows, fn($row) => $row['type'] === $type));

$profile = printing_company_profile_data($conn);
$company_name = trim((string)($profile['name'] ?? '')) ?: 'Company';
$company_address = trim((string)($profile['address'] ?? ''));
$company_phone = trim((string)($profile['phone'] ?? ''));
if ($branch_contact = printing_branch_contact($conn, (int)$partner['branch_id'])) {
    $company_address = $branch_contact['address'];
    $company_phone = $branch_contact['phone'];
}
$company_logo_url = should_print_company_logo($conn) ? current_print_company_logo_url($conn) : '';
// Printing Option: Company Profile Inactive + an Invoice Header image -> the image replaces the
// company block (here and on the shared link), as on the sales invoice.
$GLOBALS['printing_branch_context'] = (int)$partner['branch_id'];
$header_image_url = should_print_company_profile($conn) ? '' : print_invoice_header_url($conn);
$show_company_block = should_print_company_profile($conn);
$total_we = array_sum(array_column($rows, 'we_owe'));
$total_they = array_sum(array_column($rows, 'they_owe'));
$money = fn($value) => number_format(abs((float)$value), 2);
// net > 0: the partner owes the company. The partner's own copy says it the other way round.
$balance_text = function ($net) use ($money, $public_view) {
    if (abs($net) < 0.005) return 'Settled';
    if ($public_view) return ($net > 0 ? 'You owe ' : 'We owe ') . $money($net);
    return ($net > 0 ? 'They owe ' : 'You owe ') . $money($net);
};
$label = $public_view
    ? ['we_owe' => 'We Owe', 'they_owe' => 'You Owe', 'brought' => 'Brought from you', 'paid' => 'Paid to you', 'given' => 'Given to you', 'received' => 'Received from you']
    : ['we_owe' => 'You Owe', 'they_owe' => 'They Owe', 'brought' => 'Brought from them', 'paid' => 'Paid', 'given' => 'Given to them', 'received' => 'Received'];
// Latest entry: the partner sees how fresh its copy is.
$last_update = '';
foreach ($rows as $row) {
    $when = (string)($row['sort'] ?? $row['date'] ?? '');
    if ($when > $last_update) $last_update = $when;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Partner Ledger - <?= htmlspecialchars($partner['name']); ?></title>
<?php if ($public_view) { ?><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><?php } ?>
<style>
/* Dark header bars print exactly as on screen (browsers drop background colours otherwise). */
*{-webkit-print-color-adjust:exact;print-color-adjust:exact}
body{font-family:Arial,Helvetica,sans-serif;color:#1f2933;background:#eef1f5;margin:0;font-size:13px}
.toolbar{width:210mm;margin:12px auto 0;text-align:right}
.toolbar button{background:#2563eb;border:0;border-radius:4px;color:#fff;cursor:pointer;font-size:13px;padding:8px 14px}
.page{width:210mm;min-height:297mm;margin:10px auto 20px;background:#fff;box-sizing:border-box;padding:16mm 14mm;box-shadow:0 2px 12px rgba(0,0,0,.08)}
.head{display:flex;justify-content:space-between;align-items:flex-start;border-bottom:2px solid #111827;padding-bottom:10px}
.company{display:flex;gap:10px;align-items:center}
.company img{max-height:52px;max-width:90px;object-fit:contain}
.company h1{margin:0;font-size:22px}
.muted{color:#6b7280}
.title{text-align:right;margin-left:auto;flex:0 0 auto}
/* Invoice Header image: fills the space left of the title, never stretched. */
.header-image{flex:1 1 auto;min-width:0;display:flex;align-items:center;height:30mm;margin-right:12px}
.header-image img{max-width:100%;max-height:100%;object-fit:contain;object-position:left center;display:block}
.title h2{margin:0 0 4px;font-size:18px;letter-spacing:.5px}
.partner{margin:14px 0 10px;display:flex;justify-content:space-between;gap:12px}
.partner .box{border:1px solid #d7dde5;border-radius:6px;padding:8px 12px;flex:1}
.partner .box strong{font-size:14px}
table{width:100%;border-collapse:collapse;margin-top:8px}
th{background:#111827;color:#fff;font-size:11px;text-transform:uppercase;letter-spacing:.3px;padding:7px 6px;text-align:left}
td{border-bottom:1px solid #e5e7eb;padding:7px 6px;vertical-align:top}
.num{text-align:right;white-space:nowrap}
.nowrap{white-space:nowrap}
/* Ref No: a narrow column; long numbers break onto a second line instead of widening it. */
.ref{word-break:break-all;font-size:12px}
/* The Type shown under the date: only on phones, where the Type column is hidden. */
.type-in-date{display:none}
tfoot td{font-weight:bold;border-top:2px solid #111827}
.owe-you{color:#b91c1c}.owe-them{color:#15803d}
.sign{display:flex;justify-content:space-between;margin-top:60px}
.sign div{width:40%;border-top:1px solid #111827;text-align:center;padding-top:6px}
@media print{body{background:#fff}.toolbar{display:none}.page{box-shadow:none;margin:0;width:auto;min-height:auto;padding:0}@page{size:A4;margin:12mm}}
<?php if ($public_view) { ?>
/* Public link: one You2 Technologies card in the empty space left of the paper (screen only);
   below the paper on narrower screens. */
.powered{margin-top:18px;text-align:center;font-size:10px;color:#6b7280}
.y2-ad{position:relative;overflow:hidden;box-sizing:border-box;background:linear-gradient(155deg,#0a2f5c 0%,#0f4c9a 55%,#1b74e4 100%);color:#fff;border-radius:16px;padding:22px 18px 18px;box-shadow:0 10px 30px rgba(10,47,92,.35)}
.y2-ad:before,.y2-ad:after{content:"";position:absolute;border-radius:50%;background:rgba(255,255,255,.07);pointer-events:none}
.y2-ad:before{width:170px;height:170px;top:-70px;right:-60px}
.y2-ad:after{width:120px;height:120px;bottom:-50px;left:-40px}
.y2-ad > *{position:relative}
.y2-ad .y2-head{display:flex;align-items:center;gap:10px}
/* You2 Biz logo in the same 44px box. */
.y2-ad .logo img{width:100%;height:100%;object-fit:contain;display:block}
.y2-ad .logo{flex:0 0 44px;height:44px;border-radius:12px;overflow:hidden;padding:4px;background:#fff;color:#0a2f5c;font-weight:900;font-size:18px;display:flex;align-items:center;justify-content:center;box-shadow:0 4px 10px rgba(0,0,0,.2)}
.y2-ad .brand{font-size:17px;font-weight:bold;line-height:1.15}
.y2-ad .brand small{display:block;font-size:11px;font-weight:normal;opacity:.8;margin-top:2px}
.y2-ad .pitch{margin:16px 0 12px;padding:10px 12px;border-radius:10px;background:rgba(255,255,255,.1);border:1px solid rgba(255,255,255,.15);font-size:13.5px;font-weight:bold;line-height:1.35}
.y2-ad ul{list-style:none;padding:0;margin:0 0 16px;font-size:12.5px;line-height:1.95}
.y2-ad ul li:before{content:"\2713";display:inline-block;width:16px;height:16px;line-height:16px;margin-right:8px;border-radius:50%;background:#22c55e;color:#fff;font-size:10px;font-weight:bold;text-align:center;vertical-align:1px}
.y2-ad a{text-decoration:none}
.y2-ad .call{display:block;text-align:center;background:#facc15;color:#1f2933;border-radius:10px;padding:9px 6px;box-shadow:0 4px 12px rgba(250,204,21,.3)}
.y2-ad .call small{display:block;font-size:10.5px;font-weight:bold;letter-spacing:.6px;text-transform:uppercase;opacity:.75}
.y2-ad .call strong{font-size:17px;letter-spacing:.3px}
.y2-ad .site{display:block;text-align:center;margin-top:9px;border:1px solid rgba(255,255,255,.55);color:#fff;border-radius:10px;padding:8px 4px;font-size:12px;font-weight:bold}
.y2-ad .call:hover,.y2-ad .site:hover{filter:brightness(1.08)}
.y2-side{position:fixed;top:50%;transform:translateY(-50%);width:236px;left:calc((100vw - 210mm) / 4 - 118px)}
.y2-bottom{display:none;width:210mm;max-width:calc(100% - 20px);margin:0 auto 20px}
.y2-bottom .y2-ad{max-width:420px;margin:0 auto}
@media (max-width:1340px){.y2-side{display:none}.y2-bottom{display:block}}
@media (max-width:820px){.toolbar,.page{width:auto;margin-left:10px;margin-right:10px}.page{padding:14px;min-height:0;overflow-x:auto}}
@media print{.y2-side,.y2-bottom{display:none!important}}
/* Phones: the same lines as on paper, only smaller: the header image and PARTNER LEDGER side by
   side, and the Partner Shop and balance boxes side by side. */
@media (max-width:600px){
    .head{align-items:center}
    .header-image{height:auto;margin-right:8px}
    .header-image img{width:100%;height:auto;max-height:70px}
    .title h2{font-size:12px;margin-bottom:2px}
    .title .muted{font-size:9px}
    .partner{gap:6px}
    .partner .box{padding:6px 7px;font-size:10px}
    .partner .box strong{font-size:11px}
    /* No Type column: the type is shown under the date instead. */
    table.ledger thead th:nth-child(2),table.ledger tbody td:nth-child(2){display:none}
    .type-in-date{display:block;margin-top:3px;font-weight:bold;font-size:11px}
    /* Ref No wider (the Type column's room), breaking only after a dash: INV- / 26120615341584. */
    table.ledger thead th:nth-child(3){width:30%!important}
    table.ledger .ref{word-break:normal;overflow-wrap:normal;font-size:11px}
}
<?php } ?>
</style>
</head>
<body>
<div class="toolbar"><button type="button" onclick="window.print()">Print</button></div>
<main class="page">
    <section class="head">
        <?php if ($show_company_block) { ?>
        <div class="company">
            <?php if ($company_logo_url !== '') { ?><img src="<?= htmlspecialchars($company_logo_url); ?>" alt=""><?php } ?>
            <div>
                <h1><?= htmlspecialchars($company_name); ?></h1>
                <?php if ($company_address !== '' && $company_address !== 'None') { ?><div class="muted"><?= htmlspecialchars($company_address); ?></div><?php } ?>
                <?php if ($company_phone !== '' && $company_phone !== 'None') { ?><div class="muted">Phone: <?= htmlspecialchars($company_phone); ?></div><?php } ?>
            </div>
        </div>
        <?php } elseif ($header_image_url !== '') { ?>
        <div class="header-image"><img src="<?= htmlspecialchars($header_image_url); ?>" alt=""></div>
        <?php } ?>
        <div class="title">
            <h2>PARTNER LEDGER</h2>
            <div class="muted">Printed: <?= htmlspecialchars(app_date(date('Y-m-d'))); ?></div>
            <?php if ($public_view && $last_update !== '') { ?><div class="muted">Last update: <?= htmlspecialchars(app_date($last_update) . (strlen($last_update) > 10 ? ' ' . date('h:i A', strtotime($last_update)) : '')); ?></div><?php } ?>
            <?php if ($type !== '') { ?><div class="muted">Only: <?= htmlspecialchars($type); ?></div><?php } ?>
        </div>
    </section>

    <section class="partner">
        <div class="box">
            <div class="muted">Partner Shop</div>
            <strong><?= htmlspecialchars($partner['name']); ?></strong>
            <?php if (!empty($partner['phone'])) { ?><div>Phone: <?= htmlspecialchars($partner['phone']); ?></div><?php } ?>
            <?php if (!empty($partner['address'])) { ?><div><?= htmlspecialchars($partner['address']); ?></div><?php } ?>
        </div>
        <div class="box">
            <div><?= $label['brought']; ?>: <strong><?= $money($balance['brought']); ?></strong> · <?= $label['paid']; ?>: <?= $money($balance['paid']); ?></div>
            <div><?= $label['given']; ?>: <strong><?= $money($balance['given']); ?></strong> · <?= $label['received']; ?>: <?= $money($balance['received']); ?></div>
            <div style="margin-top:4px">Balance: <strong class="<?= ($public_view ? $balance['net'] > 0.004 : $balance['net'] < -0.004) ? 'owe-you' : 'owe-them'; ?>"><?= htmlspecialchars($balance_text($balance['net'])); ?></strong></div>
        </div>
    </section>

    <table class="ledger">
        <thead>
            <tr>
                <th style="width:12%">Date</th>
                <th style="width:10%">Type</th>
                <th style="width:15%">Ref No</th>
                <th>Details</th>
                <th class="num" style="width:11%"><?= $label['we_owe']; ?></th>
                <th class="num" style="width:11%"><?= $label['they_owe']; ?></th>
                <th class="num" style="width:15%">Balance</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!$rows) { ?><tr><td colspan="7" class="muted" style="text-align:center">No entries.</td></tr><?php } ?>
            <?php foreach ($rows as $row) { ?>
                <tr>
                    <td class="nowrap" data-label="Date"><?= htmlspecialchars(app_date($row['date'])); ?><?php if (!empty($row['sort']) && strlen((string)$row['sort']) > 10) { ?><div class="muted" style="font-size:11px"><?= htmlspecialchars(date('h:i A', strtotime($row['sort']))); ?></div><?php } ?><div class="type-in-date"><?= htmlspecialchars($row['type']); ?></div></td>
                    <td data-label="Type"><?= htmlspecialchars($row['type']); ?></td>
                    <td class="ref" data-label="Ref No"><?= $row['ref'] !== '' ? str_replace('-', '-<wbr>', htmlspecialchars($row['ref'])) : '-'; ?></td>
                    <td data-label="Details"><?= htmlspecialchars($row['details'] !== '' ? $row['details'] : '-'); ?></td>
                    <td class="num" data-label="<?= htmlspecialchars($label['we_owe']); ?>"><?= abs($row['we_owe']) > 0.004 ? ($row['we_owe'] > 0 ? '+' : '−') . $money($row['we_owe']) : ''; ?></td>
                    <td class="num" data-label="<?= htmlspecialchars($label['they_owe']); ?>"><?= abs($row['they_owe']) > 0.004 ? ($row['they_owe'] > 0 ? '+' : '−') . $money($row['they_owe']) : ''; ?></td>
                    <td data-label="Balance" class="num <?= ($public_view ? $row['net'] > 0.004 : $row['net'] < -0.004) ? 'owe-you' : 'owe-them'; ?>"><?= htmlspecialchars($balance_text($row['net'])); ?></td>
                </tr>
            <?php } ?>
        </tbody>
        <?php if ($rows) { ?>
        <tfoot>
            <tr>
                <td colspan="4">Total<?= $type !== '' ? ' (' . htmlspecialchars($type) . ')' : ''; ?></td>
                <td class="num" data-label="<?= htmlspecialchars($label['we_owe']); ?>"><?= ($total_we < 0 ? '−' : '') . $money($total_we); ?></td>
                <td class="num" data-label="<?= htmlspecialchars($label['they_owe']); ?>"><?= ($total_they < 0 ? '−' : '') . $money($total_they); ?></td>
                <td class="num" data-label="Balance"><?= $type === '' ? htmlspecialchars($balance_text($balance['net'])) : ''; ?></td>
            </tr>
        </tfoot>
        <?php } ?>
    </table>

    <div class="sign"><div>Partner Signature</div><div>Authorized Signature</div></div>
    <?php if ($public_view) { ?><div class="powered">Powered by You2 Technologies</div><?php } ?>
</main>
<?php if ($public_view) {
    $y2_site = 'https://www.you2technologies.com';
    $y2_ad = '<div class="y2-ad">'
        . '<div class="y2-head"><div class="logo"><img src="' . htmlspecialchars(app_path('assets/you2biz-logo.png')) . '" alt="You2 Biz"></div><div class="brand">You2 Biz<small>Business software for every shop</small></div></div>'
        . '<div class="pitch">Want a ledger like this for your own shop?</div>'
        . '<ul><li>Inventory &amp; Sales</li><li>Stock &amp; Warehouse</li><li>Customer &amp; Vendor Due</li><li>Partner Shop Ledger</li><li>Wallet &amp; Accounts</li></ul>'
        . '<a class="call" href="tel:+8801977592783"><small>&#9742; Call now</small><strong>+8801977592783</strong></a>'
        . '<a class="site" href="' . $y2_site . '" target="_blank" rel="noopener">www.you2technologies.com</a>'
        . '</div>';
?>
<aside class="y2-side"><?= $y2_ad; ?></aside>
<div class="y2-bottom"><?= $y2_ad; ?></div>
<?php } ?>
</body>
</html>
