<?php

// Print of a Quotation or Delivery Challan: the company header as on invoices (Printing Option),
// A4 or the POS roll. A challan shows quantities only.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/sales_document_helper.php';
require_once '../includes/printing_helper.php';
require_once '../includes/invoice_pad_ui.php';

$user_id = (int)$_SESSION['user_id'];
$doc = sales_documents_enabled($conn, $user_id) ? sales_document_get($conn, $user_id, (int)($_GET['id'] ?? 0)) : null;
if (!$doc) {
    http_response_code(404);
    exit('Document not found.');
}
$is_quotation = $doc['doc_type'] === 'quotation';
// The Dis column only when some line has a discount.
$show_dis = $is_quotation && array_filter($doc['items'], fn($item) => (float)$item['discount'] > 0) !== [];
$title = $is_quotation ? 'Quotation' : 'Delivery Challan';
// One line per product: a product written more than once is added up (Qty, Total), and its
// variants show under it as "V1[2], V2[4]". On a quotation only lines with the same
// price and discount are joined, so Price and Total stay right.
$print_items = [];
foreach ($doc['items'] as $item) {
    $key = (int)$item['product_id'] . ($is_quotation ? '|' . round((float)$item['unit_price'], 2) . '|' . round((float)$item['discount'], 2) : '');
    if ((int)$item['product_id'] <= 0) $key = 'line' . count($print_items);
    if (!isset($print_items[$key])) {
        $print_items[$key] = $item + ['variants' => []];
        $print_items[$key]['quantity'] = 0;
        $print_items[$key]['line_total'] = 0;
    }
    $print_items[$key]['quantity'] += (float)$item['quantity'];
    $print_items[$key]['line_total'] += (float)$item['line_total'];
    $variant = trim((string)$item['variant_name']);
    if ($variant !== '') $print_items[$key]['variants'][$variant] = ($print_items[$key]['variants'][$variant] ?? 0) + (float)$item['quantity'];
}
$print_items = array_values($print_items);
// Sell by Pcs/Pair/Set: each line's unit after its quantity ("7 Pair"); nothing when the setting is off.
require_once '../includes/qty_unit_helper.php';
$qty_units = qty_unit_print_map($conn, $user_id, array_column($print_items, 'product_id'));
$branch_id = (int)$doc['branch_id'];
$GLOBALS['printing_branch_context'] = $branch_id;

// Company header, as on the sales invoice.
$profile = printing_company_profile_data($conn);
$account_name = (string)($profile['name'] ?? 'Company');
$account_address = (string)($profile['address'] ?? '');
$account_phone = (string)($profile['phone'] ?? '');
$account_email = (string)($profile['email'] ?? '');
if ($branch_contact = printing_branch_contact($conn, $branch_id)) {
    $account_address = $branch_contact['address'];
    $account_phone = $branch_contact['phone'];
}
if (!company_invoice_contact_visibility($conn, $user_id)['email']) $account_email = '';
$company_logo_url = current_print_company_logo_url($conn);
if (function_exists('branch_brand_print_identity') && ($brand = branch_brand_print_identity($conn, $user_id, $branch_id))) {
    $account_name = $brand['name'];
    if ($brand['logo_url'] !== '') $company_logo_url = $brand['logo_url'];
}
$show_logo = should_print_company_logo($conn) && $company_logo_url !== '';
$show_profile = should_print_company_profile($conn);
$header_url = $show_profile ? '' : print_invoice_header_url($conn);
$vat_text = print_vat_text($conn);
$pos = is_pos_printing($conn);
$clean = fn($v) => trim((string)$v) === 'None' ? '' : trim((string)$v);
$qty = fn($v) => rtrim(rtrim(number_format((float)$v, 3, '.', ','), '0'), '.');
$delivery = trim((string)$doc['delivery_address']) !== '' ? $doc['delivery_address'] : $doc['customer_address'];
// Quotation Settings / Challan Settings (A4): own pad, objects and moveable text, as on invoices.
$pad_ui = invoice_pad_ui($conn, $user_id, $is_quotation ? 'quotation' : 'challan', !$pos, ['top' => 14, 'side' => 12, 'bottom' => 14]);
if ($pad_ui['image']) {
    // The pad already carries the company header.
    $show_profile = false;
    $header_url = '';
}
$invoice_no = (int)$doc['invoice_id'] > 0 ? (string)(mysqli_fetch_row(mysqli_query($conn, 'SELECT invoice_no FROM invoices WHERE id=' . (int)$doc['invoice_id'] . ' AND user_id=' . $user_id))[0] ?? '') : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars($title . ' ' . $doc['doc_no']); ?></title>
<style>
*{box-sizing:border-box;-webkit-print-color-adjust:exact;print-color-adjust:exact}
body{margin:0;background:#eef1f5;color:#1f2933;font-family:Arial,Helvetica,sans-serif;font-size:13px}
.toolbar{width:<?= $pos ? '80mm' : '210mm'; ?>;margin:12px auto 0;text-align:right}
.toolbar button{background:#2563eb;border:0;border-radius:4px;color:#fff;cursor:pointer;font-size:14px;padding:8px 16px}
.page{width:<?= $pos ? '80mm' : '210mm'; ?>;min-height:<?= $pos ? '0' : '297mm'; ?>;margin:10px auto 20px;background:#fff;padding:<?= $pos ? '4mm' : '14mm 12mm'; ?>;box-shadow:0 2px 12px rgba(0,0,0,.08)}
.head{display:flex;justify-content:space-between;align-items:flex-start;gap:24px;padding-bottom:16px}
.header-line{border-top:2px solid #111827;height:0;padding-bottom:6px;margin-bottom:-6px}
.company{display:flex;gap:12px;align-items:center}
.company img{max-height:60px;max-width:110px;object-fit:contain}
.company h1{margin:0 0 4px;font-size:22px}
.muted{color:#5f6b7a}
.header-image{flex:1 1 auto;min-width:0;display:flex;align-items:center;height:30mm}
.header-image img{max-width:100%;max-height:100%;object-fit:contain;object-position:left center;display:block}
.title{text-align:right;margin-left:auto;flex:0 0 auto}
.doc-barcode-wrap{margin-top:6px}.doc-barcode-wrap svg{margin-left:auto;display:block}
.title h2{margin:0 0 8px;font-size:24px;color:#111827;text-transform:uppercase;letter-spacing:.5px}
.vat{display:inline-block;margin-top:6px;padding:2px 8px;border:1px solid #1f2933;border-radius:4px;font-size:12px}
.boxes{display:flex;gap:12px;margin:14px 0 10px}
.box{flex:1;border:1px solid #111827;border-radius:6px;padding:9px 12px;line-height:1.5}
.box .label{font-size:11px;text-transform:uppercase;letter-spacing:.4px;color:#6b7280;font-weight:bold}
table{width:100%;border-collapse:collapse;margin-top:6px}
th{background:#111827;color:#fff;font-size:11px;text-transform:uppercase;letter-spacing:.3px;padding:8px 6px;text-align:left}
td{border-bottom:1px solid #111827;padding:8px 6px;vertical-align:top}
.num{text-align:right;white-space:nowrap}
.ctr{text-align:center;white-space:nowrap}
.challan-total{margin:10px 0 0;text-align:right;font-size:14px;color:#1f2933}
.small{font-size:11px;color:#6b7280}
.totals{width:280px;margin-left:auto;margin-top:10px}
.totals td{border:0;padding:4px 6px}
.totals .grand td{font-weight:bold;font-size:15px}
/* The line above the Total: its own row, so it can be removed (×) apart from the Total. */
.totals tr.total-line td{padding:0;height:0;border-top:2px solid #111827;font-size:0;line-height:0}
.notes{margin-top:16px;padding:10px 12px;background:#f6f8fb;border-left:4px solid #111827;white-space:pre-line}
.sign{display:flex;justify-content:space-between;gap:30px;margin-top:60px}
.sign div{flex:1;border-top:1px solid #111827;padding-top:6px;text-align:center;font-size:12px}
.powered{margin-top:22px;text-align:center;font-size:11px;color:#6b7280}
<?php if ($pos) { ?>
/* POS roll: one column. */
body{font-size:11px}.head{flex-direction:column;align-items:center;text-align:center;gap:8px;padding-bottom:8px}
.company{flex-direction:column}.title{text-align:center;margin:0}.title h2{font-size:15px}.boxes{flex-direction:column;gap:6px}
.header-image{height:auto}.header-image img{max-height:22mm;margin:0 auto}
th,td{padding:4px 3px}.totals{width:100%}.sign{margin-top:36px}
<?php } ?>
@media print{
    body{background:#fff}.toolbar{display:none}
    .page{box-shadow:none;margin:0;width:auto;min-height:0;padding:0}
    @page{size:<?= $pos ? '80mm 120mm' : 'A4'; ?>;margin:<?= $pos ? '4mm' : '12mm'; ?>}
}
</style>
<?= $pos ? printing_pos_fit_script($conn, '.page', '4mm') : ''; // POS: one page as tall as the receipt ?>
<?= invoice_pad_ui_head($pad_ui); ?>
</head>
<body>
<div class="toolbar"><?= invoice_pad_ui_button($pad_ui); ?><button type="button" onclick="window.print()">Print</button></div>
<?= invoice_pad_ui_panel($pad_ui); ?>
<main class="page">
<?= invoice_pad_ui_layer($pad_ui); ?>
<div class="page-body">
    <section class="head">
        <?php if ($show_profile) { ?>
        <div class="company"<?= invoice_pad_ui_part_attr($pad_ui, 'company'); ?>>
            <?php if ($show_logo) { ?><img src="<?= htmlspecialchars($company_logo_url); ?>" alt=""><?php } ?>
            <div>
                <h1><?= htmlspecialchars($account_name); ?></h1>
                <?php if ($clean($account_address) !== '') { ?><div class="muted"><?= nl2br(htmlspecialchars($clean($account_address))); ?></div><?php } ?>
                <?php if ($clean($account_phone) !== '' || $clean($account_email) !== '') { ?><div class="muted"><?= htmlspecialchars(implode(' | ', array_filter(['Phone: ' . $clean($account_phone), $clean($account_email) !== '' ? 'Email: ' . $clean($account_email) : ''], fn($v) => $v !== '' && $v !== 'Phone: '))); ?></div><?php } ?>
                <?php if ($vat_text !== '') { ?><div class="vat"><?= htmlspecialchars($vat_text); ?></div><?php } ?>
            </div>
        </div>
        <?php } elseif ($header_url !== '') { ?>
        <div class="header-image"<?= invoice_pad_ui_part_attr($pad_ui, 'header', true); ?>><img src="<?= htmlspecialchars($header_url); ?>" alt=""<?= invoice_pad_ui_part_img_style($pad_ui, 'header'); ?>></div>
        <?= function_exists('print_invoice_header_fit_script') && !$pos ? print_invoice_header_fit_script('.header-image', '.head', '.title') : ''; ?>
        <?php } ?>
        <div class="title"<?= invoice_pad_ui_part_attr($pad_ui, 'title'); ?>>
            <h2<?= invoice_pad_ui_heading_attr($pad_ui); ?>><?= htmlspecialchars($title); ?></h2>
            <div class="muted" data-heading-part><?= $is_quotation ? 'Quotation No' : 'Challan No'; ?></div>
            <strong data-heading-part><?= htmlspecialchars($doc['doc_no']); ?></strong>
            <?php // The number as a barcode: with the invoice barcode on, or "Use customized Bill No." Active.
            require_once '../includes/custom_doc_no_helper.php';
            if (should_print_invoice_barcode($conn) || custom_doc_no_enabled($conn, (int)$doc['user_id'])) { ?><div class="doc-barcode-wrap"><?= printing_invoice_barcode_html($doc['doc_no'], 0.9, 36); ?></div><?php } ?>
            <div class="muted">Date: <?= htmlspecialchars(app_date($doc['doc_date'])); ?></div>
            <?php if ($is_quotation && $doc['valid_until']) { ?><div class="muted">Valid till: <?= htmlspecialchars(app_date($doc['valid_until'])); ?></div><?php } ?>
        </div>
    </section>
    <?php // The line under the header: its own part, so Move Objects can move / resize it. ?>
    <div class="header-line"<?= invoice_pad_ui_part_attr($pad_ui, 'hline'); ?><?= invoice_pad_ui_remove_attr($pad_ui, 'hline'); ?>></div>

    <section class="boxes">
        <div class="box"<?= invoice_pad_ui_part_attr($pad_ui, 'billto'); ?>>
            <div class="label"><?= $is_quotation ? 'Quotation For' : 'Deliver To'; ?></div>
            <strong><?= htmlspecialchars($doc['customer_name']); ?></strong>
            <?php if ($is_quotation && trim((string)($doc['pr_no'] ?? '')) !== '') { // Quotation: PR No right under the company name. ?>
            <div>PR No: <?= htmlspecialchars(trim((string)$doc['pr_no'])); ?></div>
            <?php } ?>
            <?php if (!$is_quotation) {
                // Challan, under the company name: PO Name, PO No, PR No (only the filled ones); then
                // "Name: …" (the Name box of the form), when it is filled or one of them is there.
                $challan_refs = array_filter(['PO Name' => trim((string)($doc['po_name'] ?? '')), 'PO No' => trim((string)($doc['po_no'] ?? '')), 'PR No' => trim((string)($doc['pr_no'] ?? ''))], fn($value) => $value !== '');
                foreach ($challan_refs as $ref_label => $ref_value) { ?>
            <div><?= htmlspecialchars($ref_label); ?>: <?= htmlspecialchars($ref_value); ?></div>
            <?php } $challan_contact = trim((string)($doc['contact_name'] ?? '')); if ($challan_refs || $challan_contact !== '') { ?>
            <div<?= invoice_pad_ui_remove_attr($pad_ui, 'to_name'); ?>>Name: <?= htmlspecialchars($challan_contact); ?></div>
            <?php } } ?>
            <?php // Name, Phone, Address: each removable with × (Move Objects); the box gets shorter. ?>
            <?php if ($doc['customer_phone'] !== '') { ?><div<?= invoice_pad_ui_remove_attr($pad_ui, 'to_phone'); ?>>Phone: <?= htmlspecialchars($doc['customer_phone']); ?></div><?php } ?>
            <?php if (trim((string)($is_quotation ? $doc['customer_address'] : $delivery)) !== '') { ?><div<?= invoice_pad_ui_remove_attr($pad_ui, 'to_address'); ?>>Address: <?= nl2br(htmlspecialchars(trim((string)($is_quotation ? $doc['customer_address'] : $delivery)))); ?></div><?php } ?>
        </div>
        <?php if (!$is_quotation && ($doc['vehicle'] !== '' || $invoice_no !== '')) { ?>
        <div class="box"<?= invoice_pad_ui_part_attr($pad_ui, 'box2'); ?>>
            <?php if ($invoice_no !== '') { ?><div class="label">Invoice</div><div><?= htmlspecialchars($invoice_no); ?></div><?php } ?>
            <?php if ($doc['vehicle'] !== '') { ?><div class="label" style="margin-top:4px">SCM Name</div><div><?= htmlspecialchars($doc['vehicle']); ?></div><?php } ?>
        </div>
        <?php } ?>
    </section>

    <?php // The products table (SL, Product, Qty…): its own part, so Move Objects can move / resize it. ?>
    <table<?= invoice_pad_ui_part_attr($pad_ui, 'items'); ?>>
        <thead>
            <tr>
                <th class="ctr" style="width:7%">SL</th>
                <th>Product</th>
                <th class="<?= $is_quotation ? 'num' : 'ctr'; ?>" style="width:<?= $is_quotation ? '10' : '16'; ?>%">Qty</th>
                <?php if ($is_quotation) { ?>
                <th class="num" style="width:15%">Price</th>
                <?php if ($show_dis) { ?><th class="num" style="width:12%">Dis</th><?php } ?>
                <th class="num" style="width:16%">Total</th>
                <?php } ?>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($print_items as $i => $item) { ?>
            <tr>
                <td class="ctr"><?= $i + 1; ?></td>
                <td>
                    <?= htmlspecialchars($item['product_name']); ?>
                    <?php
                    $item_details = [];
                    foreach ($item['variants'] as $variant_name => $variant_qty) $item_details[] = $variant_name . '[' . $qty($variant_qty) . ']';
                    if ($item_details) { ?><div class="small" style="color:#000"><?= htmlspecialchars(implode(', ', $item_details)); ?></div><?php } ?>
                </td>
                <td class="<?= $is_quotation ? 'num' : 'ctr'; ?>"><?= $qty($item['quantity']) . htmlspecialchars(qty_unit_suffix($qty_units, $item['product_id'] ?? 0)); ?></td>
                <?php if ($is_quotation) { ?>
                <td class="num"><?= number_format((float)$item['unit_price'], 2); ?></td>
                <?php if ($show_dis) { ?><td class="num"><?= (float)$item['discount'] > 0 ? number_format((float)$item['discount'], 2) : '-'; ?></td><?php } ?>
                <td class="num"><?= number_format((float)$item['line_total'], 2); ?></td>
                <?php } ?>
            </tr>
        <?php } ?>
        </tbody>
    </table>

    <?php if ($is_quotation) { ?>
    <?php // The price block: its own part, so Move Objects can move / resize it. ?>
    <table class="totals"<?= invoice_pad_ui_part_attr($pad_ui, 'summary'); ?>>
        <?php // Subtotal: removable with × (Move Objects); the last row is the quotation's Total. ?>
        <tr<?= invoice_pad_ui_remove_attr($pad_ui, 'sum_subtotal'); ?>><td>Subtotal</td><td class="num"><?= number_format((float)$doc['subtotal'], 2); ?></td></tr>
        <?php if ((float)$doc['discount_total'] > 0) { ?><tr><td>Product Discount</td><td class="num">- <?= number_format((float)$doc['discount_total'], 2); ?></td></tr><?php } ?>
        <?php foreach (($doc['charges'] ?? []) as $charge) { ?>
        <tr><td><?= htmlspecialchars($charge['charge_name']); ?><?= $charge['value_type'] === 'percent' ? ' (' . rtrim(rtrim(number_format((float)$charge['input_value'], 2, '.', ''), '0'), '.') . '%)' : ''; ?></td><td class="num"><?= $charge['charge_type'] === 'less' ? '- ' : '+ '; ?><?= number_format((float)$charge['amount'], 2); ?></td></tr>
        <?php } ?>
        <tr class="total-line"<?= invoice_pad_ui_remove_attr($pad_ui, 'sum_line'); ?>><td colspan="2"></td></tr>
        <tr class="grand"<?= invoice_pad_ui_remove_attr($pad_ui, 'sum_grand'); ?>><td>Total</td><td class="num">BDT <?= number_format((float)$doc['grand_total'], 2); ?></td></tr>
    </table>
    <?php } else { ?>
    <?php // Total items / Total quantity: moved with Move Objects, or removed with × (↺ brings it back). ?>
    <p class="challan-total"<?= invoice_pad_ui_part_attr($pad_ui, 'ctotal'); ?><?= invoice_pad_ui_remove_attr($pad_ui, 'ctotal'); ?>>Total items: <strong><?= count($print_items); ?></strong> &middot; Total quantity: <strong><?= $qty(array_sum(array_column($doc['items'], 'quantity'))); ?></strong></p>
    <?php } ?>

    <?php if (trim((string)$doc['notes']) !== '') { ?><div class="notes"><?= htmlspecialchars(trim((string)$doc['notes'])); ?></div><?php } ?>

    <div class="print-end">
    <div class="sign">
        <?php if ($is_quotation) { ?>
            <div<?= invoice_pad_ui_part_attr($pad_ui, 'sign1'); ?><?= invoice_pad_ui_remove_attr($pad_ui, 'sign1'); ?>>Company Signature</div><div<?= invoice_pad_ui_part_attr($pad_ui, 'sign2'); ?><?= invoice_pad_ui_remove_attr($pad_ui, 'sign2'); ?>>Authorized Signature</div>
        <?php } else { ?>
            <div<?= invoice_pad_ui_part_attr($pad_ui, 'sign1'); ?><?= invoice_pad_ui_remove_attr($pad_ui, 'sign1'); ?>>Received By</div><div<?= invoice_pad_ui_part_attr($pad_ui, 'sign2'); ?><?= invoice_pad_ui_remove_attr($pad_ui, 'sign2'); ?>>Delivered By</div><div<?= invoice_pad_ui_part_attr($pad_ui, 'sign3'); ?><?= invoice_pad_ui_remove_attr($pad_ui, 'sign3'); ?>>Authorized Signature</div>
        <?php } ?>
    </div>
    <div class="powered"<?= invoice_pad_ui_part_attr($pad_ui, 'powered'); ?>><?= function_exists('printing_powered_by_html') ? printing_powered_by_html() : 'Powered by You2 Technologies'; ?></div>
    </div>
</div>
</main>
<?= invoice_pad_ui_script($pad_ui); ?>
</body>
</html>
