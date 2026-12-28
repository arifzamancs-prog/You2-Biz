<?php

// Printable transaction history (ledger) of one Partner Shop. ?type= limits it to one kind of
// entry (Brought, Paid, Given, Received, Opening Due), as the Type filter on the ledger page.
// partner_ledger_share.php shows this same page to the partner itself (public link, no login):
// it sets $partner and $user_id first and adds the You2 Technologies panels beside the paper.
// The printed copy is the partner's copy either way: it speaks to the partner ("You owe" = the
// partner owes, "We owe" = the shop owes) and shows the last update, the same as the link.
$public_view = defined('PARTNER_LEDGER_PUBLIC');
$partner_copy = true;
if (!$public_view) {
    require_once '../includes/auth.php';
}
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/partner_shop_helper.php';
require_once __DIR__ . '/../includes/printing_helper.php';
require_once __DIR__ . '/../includes/invoice_pad_ui.php';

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
$types = ['Brought', 'Paid', 'Given', 'Received', 'Opening Due', 'Settled'];
$type = !$public_view && in_array((string)($_GET['type'] ?? ''), $types, true) ? (string)$_GET['type'] : '';

$balance = partner_shop_balances($conn, $user_id, $partner);
$rows = partner_shop_ledger_rows($conn, $user_id, $partner);
if ($type !== '') $rows = array_values(array_filter($rows, fn($row) => $row['type'] === $type));
// Newest entry first (as the Partner Ledger page); each row keeps the balance after that entry.
$rows = array_reverse($rows);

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
// Ledger Settings (as Invoice Settings): pad, objects, text and moved parts. Saved for the company,
// so the shared link shows the same; the settings button and panel are only on the company's print.
$pad_ui = invoice_pad_ui($conn, $user_id, 'partner', true, ['top' => 16, 'side' => 14, 'bottom' => 16]);
if ($public_view) $pad_ui['editable'] = false;
if ($pad_ui['image']) {
    // The pad already carries the company header.
    $show_company_block = false;
    $header_image_url = '';
}
$part = fn($key, $resizable = false) => invoice_pad_ui_part_attr($pad_ui, $key, $resizable);
$total_we = array_sum(array_column($rows, 'we_owe'));
$total_they = array_sum(array_column($rows, 'they_owe'));
$money = fn($value) => number_format(abs((float)$value), 2);
// net > 0: the partner owes the company. The partner's own copy says it the other way round.
$balance_text = function ($net) use ($money, $partner_copy) {
    if (abs($net) < 0.005) return 'Settled';
    if ($partner_copy) return ($net > 0 ? 'You owe ' : 'We owe ') . $money($net);
    return ($net > 0 ? 'They owe ' : 'You owe ') . $money($net);
};
$label = $partner_copy
    ? ['we_owe' => 'We Owe', 'they_owe' => 'You Owe', 'brought' => 'Brought from you', 'paid' => 'Paid to you', 'given' => 'Given to you', 'received' => 'Received from you']
    : ['we_owe' => 'You Owe', 'they_owe' => 'They Owe', 'brought' => 'Brought from them', 'paid' => 'Paid', 'given' => 'Given to them', 'received' => 'Received'];
// The partner's own copy names each entry from its side: what the shop gave, the partner brought.
$type_text = function ($type) use ($partner_copy) {
    if (!$partner_copy) return $type;
    return ['Given' => 'Brought', 'Received' => 'Paid', 'Brought' => 'Given', 'Paid' => 'Received'][$type] ?? $type;
};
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
.head{display:flex;justify-content:space-between;align-items:flex-start;gap:24px;border-bottom:2px solid #111827;padding-bottom:18px}
.company{display:flex;gap:10px;align-items:center}
.company img{max-height:52px;max-width:90px;object-fit:contain}
.company h1{margin:0;font-size:22px}
.muted{color:#6b7280}
.title{text-align:right;margin-left:auto;flex:0 0 auto}
/* Invoice Header image: fills the space left of the title, never stretched. */
.header-image{flex:1 1 auto;min-width:0;display:flex;align-items:center;height:30mm}
.header-image img{max-width:100%;max-height:100%;object-fit:contain;object-position:left center;display:block}
.title h2{margin:0 0 8px;font-size:24px;color:#111827;text-transform:uppercase}
.partner{margin:14px 0 10px;display:flex;justify-content:space-between;gap:12px}
.partner .box{border:1px solid #111827;border-radius:6px;padding:8px 12px;flex:1}
.partner .box strong{font-size:14px}
table{width:100%;border-collapse:collapse;margin-top:8px}
th{background:#111827;color:#fff;font-size:11px;text-transform:uppercase;letter-spacing:.3px;padding:7px 6px;text-align:left}
/* Clear black lines, so they show on paper. */
td{border-bottom:1px solid #111827;padding:7px 6px;vertical-align:top}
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
/* Paper: whatever size is chosen in the print window (A4, A5, Letter...); the page fills the
   printable area (inside the 10 mm page margins) and nothing is
   clipped; the screen-only rules below are for screens, never for printing. */
@media print{html,body{margin:0;padding:0;background:#fff}.toolbar{display:none}.page{box-shadow:none;margin:0!important;width:auto!important;min-height:auto;padding:0!important;overflow:visible!important}@page{margin:10mm}
    /* The Total row prints once, at the end (browsers otherwise repeat a tfoot at the foot of every
       page); the column heads still repeat. A row, the Total and the signatures are never cut in
       two by a page break; the signatures stay with the Total. */
    tfoot{display:table-row-group}thead{display:table-header-group}
    tr{break-inside:avoid;page-break-inside:avoid}
    tfoot tr{break-before:avoid;page-break-before:avoid}
    .sign{margin-top:40px;break-inside:avoid;page-break-inside:avoid;break-before:avoid;page-break-before:avoid}
    .powered{break-before:avoid;page-break-before:avoid}}
/* Small paper (A5 and smaller; the printable width is then about 128 mm): the same ledger in a
   smaller type, the Type shown under the date (as on phones), so every column fits the width. */
@media print and (max-width:160mm){
    body{font-size:10px}
    .head{padding-bottom:6px}
    .header-image{height:20mm;margin-right:8px}
    .company h1{font-size:16px}
    .company img{max-height:36px;max-width:60px}
    .title h2{font-size:13px}
    .title .muted{font-size:8.5px}
    .partner{margin:8px 0 6px;gap:6px}
    .partner .box{padding:5px 7px;font-size:9.5px}
    .partner .box strong{font-size:10.5px}
    th{font-size:8.5px;padding:4px 3px;letter-spacing:0}
    td{padding:4px 3px;font-size:9.5px}
    .ref{font-size:9px}
    td .muted{font-size:8px!important}
    td div[style*="font-size:11px"]{font-size:8.5px!important}
    table.ledger thead th:nth-child(2),table.ledger tbody td:nth-child(2),table.ledger tfoot td:nth-child(2){display:none}
    .type-in-date{display:block;margin-top:2px;font-weight:bold;font-size:9px}
    .sign{margin-top:30px}
    .sign div{width:44%;font-size:9.5px}
}
/* Powered by under the signatures (the printed copy and the shared link). */
.powered{margin-top:18px;text-align:center;font-size:10px;color:#6b7280}
<?php if ($public_view) { ?>
/* Public link: one You2 Technologies card in the empty space left of the paper (screen only);
   below the paper on narrower screens. */
.powered{margin-top:18px;text-align:center;font-size:10px;color:#6b7280}
/* A plain card: white, thin border, ordinary text and links (no colours or decoration). */
/* Everything centred: logo, name and tagline one under another, then phone and website. */
.y2-ad{box-sizing:border-box;background:#fff;color:#111827;border:1px solid #d7dde5;border-radius:6px;padding:16px;text-align:center;-webkit-font-smoothing:antialiased}
.y2-ad .y2-head{padding-bottom:10px;border-bottom:1px solid #e5e7eb}
/* Logo and "You2 Biz" on one centred line; the tagline under them. */
.y2-ad .y2-name{display:flex;align-items:center;justify-content:center;gap:8px}
.y2-ad .logo img{width:100%;height:100%;object-fit:contain;display:block}
.y2-ad .logo{flex:0 0 36px;width:36px;height:36px;display:flex;align-items:center;justify-content:center}
.y2-ad .brand{font-size:17px;font-weight:700;line-height:1.2;color:#111827}
.y2-ad .tag{display:block;font-size:12px;font-weight:400;color:#374151;margin-top:4px}
/* Phone and website: icon and text centred on each line. */
.y2-ad .contact{display:flex;align-items:center;justify-content:center;gap:8px;margin-top:10px;font-size:14px;line-height:1.3;color:#111827;text-decoration:none}
.y2-ad .contact + .contact{margin-top:6px}
.y2-ad .contact svg{flex:0 0 16px;width:16px;height:16px;fill:none;stroke:#374151;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
.y2-ad .call{font-weight:700;letter-spacing:.2px}
.y2-ad .site{font-size:13px;font-weight:600;color:#1d4ed8}
.y2-ad .site svg{stroke:#1d4ed8}
.y2-ad .contact:hover span{text-decoration:underline}
.y2-side{position:fixed;top:50%;transform:translateY(-50%);width:236px;left:calc((100vw - 210mm) / 4 - 118px)}
.y2-bottom{display:none;width:210mm;max-width:calc(100% - 20px);margin:0 auto 20px}
.y2-bottom .y2-ad{max-width:420px;margin:0 auto}
@media screen and (max-width:1340px){.y2-side{display:none}.y2-bottom{display:block}}
@media screen and (max-width:820px){.toolbar,.page{width:auto;margin-left:10px;margin-right:10px}.page{padding:14px;min-height:0;overflow-x:auto}}
@media print{.y2-side,.y2-bottom{display:none!important}}
/* Phones: the same lines as on paper, only smaller: the header image and PARTNER LEDGER side by
   side, and the Partner Shop and balance boxes side by side. */
@media screen and (max-width:600px){
    .head{align-items:center}
    .head{gap:8px;padding-bottom:10px}
    .header-image{height:auto !important}
    .header-image img{width:100%;height:auto;max-height:70px}
    .title h2{font-size:12px;margin-bottom:2px}
    .title .muted{font-size:9px}
    .partner{gap:6px}
    .partner .box{padding:6px 7px;font-size:10px}
    .partner .box strong{font-size:11px}
    /* No Type column: the type is shown under the date instead. */
    table.ledger thead th:nth-child(2),table.ledger tbody td:nth-child(2),table.ledger tfoot td:nth-child(2){display:none}
    .type-in-date{display:block;margin-top:3px;font-weight:bold;font-size:11px}
    /* Ref No wider (the Type column's room), breaking only after a dash: INV- / 26120615341584. */
    table.ledger thead th:nth-child(3){width:30%!important}
    table.ledger .ref{word-break:normal;overflow-wrap:normal;font-size:11px}
}
<?php } ?>
</style>
<?= invoice_pad_ui_head($pad_ui); ?>
</head>
<body>
<div class="toolbar"><?= invoice_pad_ui_button($pad_ui); ?><button type="button" onclick="window.print()">Print</button></div>
<?= invoice_pad_ui_panel($pad_ui); ?>
<main class="page">
<?= invoice_pad_ui_layer($pad_ui); ?>
<div class="page-body">
    <section class="head">
        <?php if ($show_company_block) { ?>
        <div class="company"<?= $part('company'); ?>>
            <?php if ($company_logo_url !== '') { ?><img src="<?= htmlspecialchars($company_logo_url); ?>" alt=""><?php } ?>
            <div>
                <h1><?= htmlspecialchars($company_name); ?></h1>
                <?php if ($company_address !== '' && $company_address !== 'None') { ?><div class="muted"><?= htmlspecialchars($company_address); ?></div><?php } ?>
                <?php if ($company_phone !== '' && $company_phone !== 'None') { ?><div class="muted">Phone: <?= htmlspecialchars($company_phone); ?></div><?php } ?>
            </div>
        </div>
        <?php } elseif ($header_image_url !== '') { ?>
        <div class="header-image"<?= $part('header', true); ?>><img src="<?= htmlspecialchars($header_image_url); ?>" alt=""<?= invoice_pad_ui_part_img_style($pad_ui, 'header'); ?>></div>
        <?= print_invoice_header_fit_script('.header-image', '.head', '.title'); ?>
        <?php } ?>
        <div class="title"<?= $part('title'); ?>>
            <h2<?= invoice_pad_ui_heading_attr($pad_ui); ?>>PARTNER LEDGER</h2>
            <div class="muted">Printed: <?= htmlspecialchars(app_date(date('Y-m-d'))); ?></div>
            <?php if ($partner_copy && $last_update !== '') { ?><div class="muted">Last update: <?= htmlspecialchars(app_date($last_update) . (strlen($last_update) > 10 ? ' ' . date('h:i A', strtotime($last_update)) : '')); ?></div><?php } ?>
            <?php if ($type !== '') { ?><div class="muted">Only: <?= htmlspecialchars($type_text($type)); ?></div><?php } ?>
        </div>
    </section>

    <section class="partner">
        <div class="box"<?= $part('billto'); ?>>
            <div class="muted">Partner Shop</div>
            <strong><?= htmlspecialchars($partner['name']); ?></strong>
            <?php if (!empty($partner['phone'])) { ?><div>Phone: <?= htmlspecialchars($partner['phone']); ?></div><?php } ?>
            <?php if (!empty($partner['address'])) { ?><div><?= htmlspecialchars($partner['address']); ?></div><?php } ?>
        </div>
        <div class="box"<?= $part('box2'); ?>>
            <?php // The shared link leaves these two lines out when its Share Link switch is off. ?>
            <?php $show_totals = !$public_view || !partner_shop_share_hides_totals($conn, $user_id, (int)$partner['id']); ?>
            <?php if ($show_totals) { ?>
            <div><?= $label['brought']; ?>: <strong><?= $money($balance['brought']); ?></strong> · <?= $label['paid']; ?>: <?= $money($balance['paid']); ?></div>
            <div><?= $label['given']; ?>: <strong><?= $money($balance['given']); ?></strong> · <?= $label['received']; ?>: <?= $money($balance['received']); ?></div>
            <?php } ?>
            <div<?= $show_totals ? ' style="margin-top:4px"' : ''; ?>>Balance: <strong class="<?= ($partner_copy ? $balance['net'] > 0.004 : $balance['net'] < -0.004) ? 'owe-you' : 'owe-them'; ?>"><?= htmlspecialchars($balance_text($balance['net'])); ?></strong></div>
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
                    <td class="nowrap" data-label="Date"><?= htmlspecialchars(app_date($row['date'])); ?><?php if (!empty($row['sort']) && strlen((string)$row['sort']) > 10) { ?><div class="muted" style="font-size:11px"><?= htmlspecialchars(date('h:i A', strtotime($row['sort']))); ?></div><?php } ?><div class="type-in-date"><?= htmlspecialchars($type_text($row['type'])); ?></div></td>
                    <td data-label="Type"><?= htmlspecialchars($type_text($row['type'])); ?></td>
                    <td class="ref" data-label="Ref No"><?= $row['ref'] !== '' ? str_replace('-', '-<wbr>', htmlspecialchars($row['ref'])) : '-'; ?><?= partner_ledger_note_html($row); ?></td>
                    <td data-label="Details"><?= partner_ledger_details_html($row); ?></td>
                    <td class="num" data-label="<?= htmlspecialchars($label['we_owe']); ?>"><?= partner_owe_amount_html($row['we_owe'], $row); ?></td>
                    <td class="num" data-label="<?= htmlspecialchars($label['they_owe']); ?>"><?= partner_owe_amount_html($row['they_owe'], $row); ?></td>
                    <td data-label="Balance" class="num <?= ($partner_copy ? $row['net'] > 0.004 : $row['net'] < -0.004) ? 'owe-you' : 'owe-them'; ?>"><?= htmlspecialchars($balance_text($row['net'])); ?></td>
                </tr>
            <?php } ?>
        </tbody>
        <?php if ($rows) { ?>
        <tfoot>
            <tr>
                <?php // Date, Type and Ref No + Details as three cells (not one colspan="4"), so the phone
                      // layout can hide the Type cell like the Type column and the totals stay under
                      // We Owe / You Owe / Balance. ?>
                <td class="nowrap">Total<?= $type !== '' ? ' (' . htmlspecialchars($type_text($type)) . ')' : ''; ?></td>
                <td></td>
                <td colspan="2"></td>
                <td class="num" data-label="<?= htmlspecialchars($label['we_owe']); ?>"><?= ($total_we < 0 ? '−' : '') . $money($total_we); ?></td>
                <td class="num" data-label="<?= htmlspecialchars($label['they_owe']); ?>"><?= ($total_they < 0 ? '−' : '') . $money($total_they); ?></td>
                <td class="num" data-label="Balance"><?= $type === '' ? htmlspecialchars($balance_text($balance['net'])) : ''; ?></td>
            </tr>
        </tfoot>
        <?php } ?>
    </table>

    <div class="print-end">
    <div class="sign"><div<?= $part('sign1'); ?>>Partner Signature</div><div<?= $part('sign2'); ?>>Authorized Signature</div></div>
    <div class="powered"<?= $part('powered'); ?>>Powered by You2 Technologies</div>
    </div>
</div>
</main>
<?= invoice_pad_ui_script($pad_ui); ?>
<?php if ($public_view) {
    $y2_site = 'https://www.you2technologies.com';
    $y2_ad = '<div class="y2-ad">'
        . '<div class="y2-head"><div class="y2-name"><span class="logo"><img src="' . htmlspecialchars(app_path('assets/you2biz-logo.png')) . '" alt="You2 Biz"></span><span class="brand">You2 Biz</span></div><small class="tag">Business software for every shop</small></div>'
        // Phone and globe icons drawn inline (this public page loads no icon font).
        . '<a class="contact call" href="tel:+8801977592783"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.4 1.8.7 2.7a2 2 0 0 1-.5 2.1L8 9.8a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.7.7a2 2 0 0 1 1.7 2z"/></svg><span>+8801977592783</span></a>'
        . '<a class="contact site" href="' . $y2_site . '" target="_blank" rel="noopener"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M2 12h20"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg><span>www.you2technologies.com</span></a>'
        . '</div>';
?>
<aside class="y2-side"><?= $y2_ad; ?></aside>
<div class="y2-bottom"><?= $y2_ad; ?></div>
<?php } ?>
<script src="<?= htmlspecialchars(app_path('assets/js/a4_pages.js')); ?>"></script>
<?php // A4 sheets on screen, except with Ledger Settings in use (one sheet with the pad / objects,
      // which then print on every page) or while they are being arranged. ?>
<script>
(function () {
    var arranging = location.hash.indexOf('#invoice-settings') === 0;
    if (!<?= $pad_ui['on'] ? 'true' : 'false'; ?> && !arranging) A4Pages.init({page: 'main.page', table: 'table.ledger'});
    var btn = document.getElementById('inv-set-btn');
    if (btn) btn.addEventListener('click', function () { A4Pages.stop(); });
})();
</script>
</body>
</html>
