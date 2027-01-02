<?php

/*
 * Pad / Objects / Text / Seal settings panel and sheet layer for print pages (Print Invoice,
 * Quotation, Delivery Challan). Each print keeps its own settings ($kind); see invoice_pad_helper.php.
 * A page wraps its content in <div class="page-body"> inside <main class="page">, prints
 * invoice_pad_ui_head() in <head>, the button in its toolbar, the panel after the toolbar, the
 * layer first in .page, and the script after </main>.
 */

require_once __DIR__ . '/invoice_pad_helper.php';

/*
 * $allowed: A4 or Custom Size print (not POS). $plain_box: the page's own paddings (mm) used when
 * there is no pad. $sheet: the paper ['w', 'h'] in mm (A4 by default; Custom Size its own).
 * $stamps_shown: ['seal' => url, 'paid' => url] shown on this print (Invoice only).
 * $sheet_layout: the sheet layout (signatures at the foot of the paper) even with no settings saved.
 */
function invoice_pad_ui($conn, $company_id, $kind, $allowed, array $plain_box, array $stamps_shown = [], array $sheet = ['w' => 210, 'h' => 297], $sheet_layout = false)
{
    $kind = invoice_pad_kind($kind);
    $pad = $allowed ? invoice_pad_settings($conn, $company_id, $kind) : ['file' => '', 'url' => '', 'objects' => [], 'boxes' => [], 'stamps' => []];
    $image = $allowed && $pad['url'] !== '';
    $on = $image || ($allowed && ($sheet_layout || $pad['objects'] || $pad['stamps'] || $pad['boxes']));
    // Seal / PAID that have been moved sit on the sheet at their own place, not in their row.
    $layer_stamps = [];
    if ($on) {
        foreach ($stamps_shown as $key => $url) {
            if (isset($pad['stamps'][$key])) $layer_stamps[$key] = $url;
        }
    }
    // A customer's public invoice link (share_invoice.php) only shows the invoice.
    $editable = $allowed && !defined('INVOICE_PUBLIC_VIEW') && invoice_pad_can_edit();
    if ($editable && empty($_SESSION['invoice_pad_csrf'])) $_SESSION['invoice_pad_csrf'] = bin2hex(random_bytes(32));
    return [
        'kind' => $kind,
        'label' => ['invoice' => 'Invoice', 'quotation' => 'Quotation', 'challan' => 'Challan', 'purchase' => 'Purchase', 'partner' => 'Ledger', 'distribution' => 'Sheet'][$kind],
        'company_id' => (int)$company_id,
        'pad' => $pad,
        'image' => $image,
        'on' => $on,
        'editable' => $editable,
        'box' => $image ? ['top' => $pad['top'], 'side' => $pad['side'], 'bottom' => $pad['bottom']] : $plain_box,
        'stamps_shown' => (bool)$stamps_shown,
        'layer_stamps' => $layer_stamps,
        'sheet' => ($sheet = ['w' => round(max(50, (float)$sheet['w']), 1), 'h' => round(max(50, (float)$sheet['h']), 1)]),
        // Page size (Invoice Settings): the paper printed on. The sheet keeps its own size (all
        // places are in its mm) and is zoomed to fit the paper whole, proportions kept.
        'paper' => ($paper = $allowed && !empty($pad['stamps']['paper']) ? $pad['stamps']['paper'] : $sheet),
        'zoom' => round(min($paper['w'] / $sheet['w'], $paper['h'] / $sheet['h']), 4),
    ];
}

// data-move attributes of a page part that Move Objects can shift ('title' block, 'status' badge):
// moved ones are shifted (mm) from their own place, which stays kept for them.
function invoice_pad_ui_part_attr(array $ui, $key, $resizable = false)
{
    $place = $ui['on'] ? ($ui['pad']['stamps'][$key] ?? null) : null;
    // Resize: an image part (banner) gets its own width; a block (title, status) is scaled to w;
    // 'rows' (a table): made shorter / taller (rows and text scaled by k), its width kept.
    $resize = $resizable === 'rows' ? 'rows' : ($resizable ? 'img' : 'scale');
    // A moved banner slot shrinks to its picture, so the handle sits at the picture's corner.
    return ' data-move="' . htmlspecialchars($key) . '" data-resize="' . $resize . '"'
        . ($place ? ' data-moved="1" data-w="' . $place['w'] . '" style="position:relative;left:' . $place['x'] . 'mm;top:' . $place['y'] . 'mm;z-index:3' . ($resize === 'img' ? ';flex:0 0 auto;align-items:flex-start' : '') . (isset($place['k']) ? ';--rk:' . (float)$place['k'] : '') . '"' : '');
}

// The print's heading (Sales Invoice, Quotation, Purchase…): Move Objects shows × on it to remove
// it (↺ brings it back). With it go the parts marked data-heading-part (number, reference,
// barcode); the date stays.
function invoice_pad_ui_heading_attr(array $ui)
{
    $off = $ui['on'] && !empty($ui['pad']['stamps']['heading_off']);
    return ' data-heading="1"' . ($off ? ' class="inv-heading-off"' : '');
}

// A part Move Objects can remove with × (↺ brings it back): the line under the header ('hline').
// Saved as {key}_off.
function invoice_pad_ui_remove_attr(array $ui, $key)
{
    $off = $ui['on'] && !empty($ui['pad']['stamps'][$key . '_off']);
    return ' data-remove="' . htmlspecialchars($key) . '"' . ($off ? ' data-off="1"' : '');
}

// A print table whose columns Move Objects can remove (×) and widen / narrow (drag a heading's
// right edge): $table is 'items' (A4 products table) or 'bill' (Traditional Style grid). Each <th>
// carries invoice_pad_ui_col('key'); $keep: no × (the product column).
function invoice_pad_ui_cols_attr(array $ui, $table)
{
    return ' data-cols="' . htmlspecialchars($table) . '"';
}
function invoice_pad_ui_col($key, $keep = false)
{
    return ' data-col="' . htmlspecialchars($key) . '"' . ($keep ? ' data-col-keep="1"' : '');
}

// The header banner's image once moved: its own width (mm), no longer held to its slot.
function invoice_pad_ui_part_img_style(array $ui, $key)
{
    $place = $ui['on'] ? ($ui['pad']['stamps'][$key] ?? null) : null;
    return $place ? ' style="width:' . $place['w'] . 'mm;height:auto;max-width:none;max-height:none"' : '';
}

// Is this seal / PAID on the sheet (so not in its row)?
function invoice_pad_ui_stamp_on_sheet(array $ui, $key)
{
    return isset($ui['layer_stamps'][$key]);
}

function invoice_pad_ui_head(array $ui)
{
    ob_start();
    if ($ui['on']) { ?>
<script>
// Resized blocks (title, status): scaled from their own size to their saved width (mm); the space
// they take on the page stays the same.
window.invPadScale = function () {
    var probe = document.createElement('div');
    probe.style.cssText = 'position:absolute;visibility:hidden;width:100mm;height:1px';
    document.body.appendChild(probe);
    var mm = probe.getBoundingClientRect().width / 100;
    probe.parentNode.removeChild(probe);
    document.querySelectorAll('[data-moved][data-resize="scale"][data-w]').forEach(function (el) {
        var natural = el.offsetWidth;
        if (!natural || !mm) return;
        el.style.transformOrigin = 'top left';
        el.style.transform = 'scale(' + (el.getAttribute('data-w') * mm / natural).toFixed(4) + ')';
    });
};
document.addEventListener('DOMContentLoaded', window.invPadScale);
</script>
<style>
@page{size:<?= $ui['paper']['w']; ?>mm <?= $ui['paper']['h']; ?>mm;margin:0}
<?php if(abs($ui['zoom'] - 1) > 0.0005){ // Page size other than the sheet: the whole sheet zoomed to fit the paper. ?>
.page{zoom:<?= $ui['zoom']; ?>}
/* Zoomed: the pad and its objects stay inside the zoomed sheet (position fixed would place them
   by the paper, unzoomed, so they would not sit where they are on screen). */
@media print{.page{margin:0 auto !important}.inv-pad-layer{position:absolute !important}}
<?php } ?>
.page{position:relative;padding:<?= $ui['box']['top']; ?>mm <?= $ui['box']['side']; ?>mm <?= $ui['box']['bottom']; ?>mm;overflow:hidden}
.page-body{position:relative;z-index:1}
/* Signatures, thank-you and powered-by sit at the foot of the sheet whatever the content's
   length, so objects (logos, seals) placed on them stay on them on every invoice. */
.page{display:flex;flex-direction:column;min-height:<?= $ui['sheet']['h']; ?>mm}
.page-body{flex:1 0 auto;display:flex;flex-direction:column}
.page-body>.print-end{margin-top:auto}
.inv-pad-layer{position:absolute;left:0;top:0;width:<?= $ui['sheet']['w']; ?>mm;height:<?= $ui['sheet']['h']; ?>mm;z-index:0;pointer-events:none}
.inv-pad-bg{position:absolute;left:0;top:0;width:100%;height:100%;display:block}
.inv-pad-obj{position:absolute;display:block}
.inv-pad-obj img{width:100%;display:block;-webkit-user-drag:none;user-select:none}
.inv-box{position:absolute;font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.5;color:#111827;word-wrap:break-word}
.inv-box-text{min-height:1.5em;padding:1px 3px;outline:none}
.inv-box-text p{margin:0}
.inv-heading-off{display:none !important}
[data-remove][data-off]{display:none !important}
/* A removed label keeps no room: its value moves up to the label's place. */
.page.arranging .label[data-remove][data-off]{display:flex !important}
/* A removed signature keeps its place (only hidden), so the others stay where they are. */
[data-remove^="sign"][data-off]{display:block !important;visibility:hidden}
.page.arranging [data-remove^="sign"][data-off]{visibility:visible}
/* With the heading go its number, reference and barcode (data-heading-part); the date stays. */
.inv-heading-off ~ [data-heading-part]{display:none !important}
@media print{
    .page{padding:<?= $ui['box']['top']; ?>mm <?= $ui['box']['side']; ?>mm <?= $ui['box']['bottom']; ?>mm !important;width:<?= $ui['sheet']['w']; ?>mm !important;min-height:<?= $ui['sheet']['h']; ?>mm !important;overflow:visible;display:flex !important}
    /* Fixed: the pad and its objects are behind every printed page. */
    .inv-pad-layer{position:fixed}
}
</style>
<?= printing_fit_one_page_html('.page-body', ['width' => $ui['sheet']['w'] - 2 * $ui['box']['side'], 'height' => $ui['sheet']['h'] - $ui['box']['top'] - $ui['box']['bottom']]); ?>
<style>
/* A long print over more than one page: a product row, the price block and the signatures are
   never cut in two; the table's heading row is printed again at the top of each page. */
@media print{
    .page-body thead{display:table-header-group}
    .page-body tr{break-inside:avoid;page-break-inside:avoid}
    .page-body [data-move="summary"],.page-body .bill-sum,.page-body [data-move="billto"],.page-body .bill-head{break-inside:avoid;page-break-inside:avoid}
}
</style>
<style id="inv-multi-page" media="print"></style>
<script>
// Text boxes on the pad (Invoice Settings → T, e.g. terms and conditions) sit on the sheet layer, which
// prints behind every page. On a long invoice the products / totals reach down to them: the text lay over
// the rows and came again on each printed page (user, 2027-01-02). Such a box (one the products table or
// the price block runs into) is shown instead once, in the flow after the totals, before the signatures.
// Boxes above the products table (header text) and boxes in free space stay where they were placed.
// The box itself stays in the layer, hidden (it is what Invoice Settings saves); a copy is shown.
(function () {
    var side = <?= json_encode((float)$ui['box']['side']); ?>;
    window.invPadUnflowBoxes = function () {
        document.querySelectorAll('.inv-box-flow').forEach(function (flow) { flow.parentNode.removeChild(flow); });
        document.querySelectorAll('#inv-pad-boxes .inv-box[data-flowed]').forEach(function (box) { box.style.display = ''; box.removeAttribute('data-flowed'); });
    };
    window.invPadFlowBoxes = function () {
        window.invPadUnflowBoxes();
        var page = document.querySelector('.page'), body = document.querySelector('.page-body');
        if (!page || !body || page.classList.contains('arranging')) return;
        var items = body.querySelector('table.items'), end = body.querySelector(':scope > .print-end');
        if (!items) return;
        var top = items.getBoundingClientRect().top, bottom = top;
        Array.prototype.forEach.call(body.children, function (child) {
            if (child === end || child.offsetParent === null) return;
            bottom = Math.max(bottom, child.getBoundingClientRect().bottom);
        });
        var hit = [];
        document.querySelectorAll('#inv-pad-boxes .inv-box').forEach(function (box) {
            var r = box.getBoundingClientRect();
            if (r.height > 0 && r.top < bottom && r.bottom > top) hit.push(box);
        });
        if (!hit.length) return;
        hit.sort(function (a, b) { return (+a.dataset.y) - (+b.dataset.y); });
        var flow = document.createElement('div');
        flow.className = 'inv-box-flow';
        flow.style.cssText = 'position:relative;margin:4mm 0 2mm;break-inside:avoid;page-break-inside:avoid';
        hit.forEach(function (box) {
            var copy = box.cloneNode(true);
            copy.querySelectorAll('.inv-box-tool').forEach(function (tool) { tool.parentNode.removeChild(tool); });
            copy.style.cssText = 'position:relative;left:auto;top:auto;width:' + (+box.dataset.w) + 'mm;max-width:100%;margin-left:' + Math.max(0, (+box.dataset.x) - side) + 'mm';
            flow.appendChild(copy);
            box.setAttribute('data-flowed', '1');
            box.style.display = 'none';
        });
        // Before the foot block and before any gap put there for the print (it belongs under the terms).
        body.insertBefore(flow, body.querySelector(':scope > .inv-foot-gap') || end || null);
    };
    window.addEventListener('load', window.invPadFlowBoxes);
})();
// More than one page: the sheet's edge-to-edge layout (@page margin 0, room kept by the sheet's
// padding) would leave page 1 without its bottom margin and the next pages without their top
// margin. Then the padding is repeated on every page (box-decoration-break: clone), so each page
// keeps the same writing space, and the pad / objects stay where they are on every page.
// Runs after the one-page fit above, so a print shrunk onto one page stays as it is.
(function () {
    var box = <?= json_encode($ui['box']); ?>, sheet = <?= json_encode($ui['sheet']); ?>, padImage = <?= $ui['image'] ? 'true' : 'false'; ?>;
    // Save Paper (Invoice Settings): next pages without page 1's header room, foot right after the content.
    window.invPadSavePaper = <?= !empty($ui['pad']['stamps']['save_paper']) ? 'true' : 'false'; ?>;
    var css = document.getElementById('inv-multi-page');
    window.addEventListener('beforeprint', function () {
        var page = document.querySelector('.page'), body = document.querySelector('.page-body');
        if (!page || !body || !css) return;
        var probe = document.createElement('div');
        probe.style.cssText = 'position:absolute;visibility:hidden;width:100mm;height:1px';
        document.body.appendChild(probe);
        var mm = probe.getBoundingClientRect().width / 100;
        probe.parentNode.removeChild(probe);
        var saveP = page.style.minHeight, saveB = body.style.flex;
        page.style.minHeight = '0'; body.style.flex = 'none';
        var h = body.scrollHeight;
        page.style.minHeight = saveP; body.style.flex = saveB;
        var scale = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--print-fit-scale')) || 1;
        var area = (sheet.h - box.top - box.bottom) * mm;
        if (h * scale <= area + 2) { css.textContent = ''; return; }
        // Parts moved with Move Objects (products table, price block…) are only drawn shifted: the page
        // breaks still fall where they were, so page 1 ended early and page 2 began cut off (user,
        // 2027-01-02). For the print their shift becomes real room (margins), each one counted from the
        // one before, so everything is drawn exactly where it was and the pages break at the right rows.
        Array.prototype.forEach.call(body.children, function (el) {
            if (el.hasAttribute('data-shift-saved')) {
                el.style.top = el.getAttribute('data-top-was');
                el.style.marginTop = el.getAttribute('data-margin-was');
                el.removeAttribute('data-shift-saved');
            }
        });
        var before = 0;
        Array.prototype.forEach.call(body.children, function (el) {
            // The terms (text boxes after the totals) and the foot follow the content: no room kept for them.
            if (el.offsetParent === null || el.matches('.print-end, .inv-box-flow, .inv-foot-gap')) return;
            var cs = getComputedStyle(el);
            var shift = cs.position === 'relative' ? (parseFloat(cs.top) || 0) : 0;
            if (Math.abs(shift) < 0.5 && Math.abs(before) < 0.5) { before = 0; return; }
            el.setAttribute('data-shift-saved', '1');
            el.setAttribute('data-top-was', el.style.top || '');
            el.setAttribute('data-margin-was', el.style.marginTop || '');
            el.style.marginTop = ((parseFloat(cs.marginTop) || 0) + shift - before) + 'px';
            if (shift) el.style.top = '0px';
            before = shift;
        });
        page.style.minHeight = '0'; body.style.flex = 'none';
        h = body.scrollHeight;
        page.style.minHeight = saveP; body.style.flex = saveB;
        // The next pages keep page 1's header room too (user, 2027-01-02): their writing starts where it
        // starts on page 1 under the header (banner, company block), so a pre-printed pad's header is not
        // written over. The top padding grows to that height on every page, and page 1's first block is
        // pulled up by the same amount, so page 1 stays exactly as it was. The bottom room (the sheet's
        // bottom padding) is repeated on every page as before.
        var pageTop = page.getBoundingClientRect().top, headTop = 0;
        ['.header-line', '.info-grid', '.bill-head', 'table.items'].some(function (sel) {
            var el = body.querySelector(sel);
            if (!el || el.offsetParent === null) return false;
            headTop = (el.getBoundingClientRect().top - pageTop) / mm;
            return true;
        });
        var extra = Math.max(0, Math.min(sheet.h / 2, headTop) - box.top);
        var first = Array.prototype.find.call(body.children, function (el) { return el.offsetParent !== null; });
        if (!(extra > 1 && first) || window.invPadSavePaper) extra = 0;
        // The last page's signatures / thank-you stay at its foot, as on a one-page invoice (user,
        // 2027-01-02). The pages are laid out here as the printer will (a product row, the price block
        // and the foot are never split; the products table's heading comes again on each page), and a
        // gap is put before the foot block so it reaches the last page's bottom.
        document.querySelectorAll('.inv-foot-gap').forEach(function (el) { el.parentNode.removeChild(el); });
        // Plain paper (no pad picture) has nothing printed at its foot: a print of more than one page
        // keeps only a small bottom margin on each page, so it takes fewer pages (user, 2027-01-02).
        // A pad picture keeps its own bottom room (its printed footer).
        var padTop = box.top + extra, padBottom = padImage ? box.bottom : Math.min(box.bottom, 10);
        var usable = (sheet.h - padTop - padBottom) * mm;
        var end = body.querySelector(':scope > .print-end');
        if (end && usable > 0 && !window.invPadSavePaper) {
            var units = [];
            Array.prototype.forEach.call(body.children, function (el) {
                if (el === end || el.offsetParent === null) return;
                var table = el.matches('table.items') ? el : null;
                if (table && table.tHead && table.tBodies[0]) {
                    units.push({ el: table.tHead, head: 0 });
                    Array.prototype.forEach.call(table.tBodies[0].rows, function (row) { units.push({ el: row, head: table.tHead.getBoundingClientRect().height }); });
                } else {
                    units.push({ el: el, head: 0 });
                }
            });
            units.push({ el: end, head: 0 });
            // Each unit's height with the room after it (up to the next unit's top).
            for (var i = 0; i < units.length; i++) {
                var r = units[i].el.getBoundingClientRect(), next = units[i + 1] ? units[i + 1].el.getBoundingClientRect().top : r.bottom;
                units[i].h = Math.max(r.height, next - r.top);
            }
            var endH = end.getBoundingClientRect().height;
            var used = -extra * mm;
            for (var j = 0; j < units.length - 1; j++) {
                if (used > 0 && used + units[j].h > usable - mm) used = units[j].head;
                used += units[j].h;
            }
            // The foot does not fit under the rest: it starts a page of its own (a forced page break),
            // at that page's foot.
            var ownPage = used + endH > usable - 2 * mm;
            if (ownPage) used = 0;
            var gap = usable - used - endH - 3 * mm;
            if (gap > 0 || ownPage) {
                var spacer = document.createElement('div');
                spacer.className = 'inv-foot-gap';
                spacer.style.cssText = 'height:' + (Math.max(0, gap) / mm).toFixed(1) + 'mm;flex:none' + (ownPage ? ';break-before:page;page-break-before:always' : '');
                body.insertBefore(spacer, end);
            }
        }
        css.textContent = '.page{-webkit-box-decoration-break:clone;box-decoration-break:clone;min-height:0 !important;padding-bottom:' + padBottom.toFixed(1) + 'mm !important}'
            + '.inv-foot-gap{display:block}.page-body>.print-end{margin-top:0 !important}'
            // Save Paper: the foot block and the terms close up (room to sign is kept).
            + (window.invPadSavePaper ? '.signatures{margin-top:60px !important;margin-bottom:12px !important}.footer-note{margin-top:8px !important}'
                + '.print-end>[data-move="thanks"]{margin-bottom:2mm !important}.inv-box-flow{margin:2mm 0 1mm !important}' : '')
            + '.page{min-height:0 !important'
            + (extra ? ';padding-top:' + padTop.toFixed(1) + 'mm !important}'
                + '.page-body > .inv-head-pull{margin-top:-' + extra.toFixed(1) + 'mm !important}' : '}');
        document.querySelectorAll('.inv-head-pull').forEach(function (el) { el.classList.remove('inv-head-pull'); });
        if (extra) first.classList.add('inv-head-pull');
    });
    window.addEventListener('afterprint', function () {
        if (css) css.textContent = '';
        document.querySelectorAll('[data-shift-saved]').forEach(function (el) {
            el.style.top = el.getAttribute('data-top-was');
            el.style.marginTop = el.getAttribute('data-margin-was');
            el.removeAttribute('data-shift-saved');
        });
        document.querySelectorAll('.inv-foot-gap').forEach(function (el) { el.parentNode.removeChild(el); });
        document.querySelectorAll('.inv-head-pull').forEach(function (el) { el.classList.remove('inv-head-pull'); });
    });
})();
</script>
<?php }
    if ($ui['editable']) { ?>
<style>
.toolbar{display:flex;justify-content:flex-end;gap:8px}
button.inv-btn,label.inv-btn,.toolbar button.inv-btn{display:inline-block;border:1px solid #cbd5e1;border-radius:4px;background:#fff;color:#1f2937;cursor:pointer;font:13px Arial,Helvetica,sans-serif;line-height:1.4;padding:6px 12px;margin:0}
button.inv-btn.on,.toolbar button.inv-btn.on{background:#1d4ed8;color:#fff;border-color:#1d4ed8}
button.inv-btn-primary{background:#2563eb;color:#fff;border-color:#2563eb}
button.inv-btn:disabled{opacity:.5;cursor:default}
.inv-set{display:none;width:<?= $ui['sheet']['w']; ?>mm;max-width:100%;box-sizing:border-box;margin:10px auto 0;padding:10px;background:linear-gradient(180deg,#f8fafc,#eef2f7);border:1px solid #e2e8f0;border-radius:10px;font-size:13px;flex-wrap:wrap;gap:10px;align-items:stretch}
.inv-set.show{display:flex}
.inv-group{display:flex;flex-wrap:wrap;align-items:center;gap:10px;padding:7px 12px;background:#fff;border:1px solid #e5e7eb;border-radius:8px}
.inv-group-head{font-weight:bold;color:#1f2937;white-space:nowrap}
.inv-choices{display:flex;gap:6px}
.inv-choice{width:30px;height:42px;border:2px solid #d1d5db;border-radius:4px;background:#fff;display:flex;align-items:center;justify-content:center;overflow:hidden;cursor:pointer;padding:0;font:bold 13px Georgia,serif;color:#6b7280}
.inv-choice img{width:100%;height:100%;object-fit:fill}
.inv-choice.chosen{border-color:#2563eb;box-shadow:0 0 0 2px rgba(37,99,235,.25)}
.inv-upload{position:relative;overflow:hidden;cursor:pointer;display:inline-block;padding:6px 12px;font-size:13px}
.inv-upload input{position:absolute;inset:0;opacity:0;cursor:pointer;font-size:0}
.inv-count{background:#ede9fe;color:#6d28d9;border-radius:10px;padding:0 7px;font-size:11px}
.inv-status{color:#6b7280;font-size:12px}
.inv-status.bad{color:#dc2626}
.inv-hint{flex-basis:100%;color:#6b7280;font-size:11.5px}
/* Arranging: the pad picture stays at the back, under the invoice (a full-page pad would hide it),
   while logos, seals and text boxes come above it to be moved (user, 2027-01-02). */
.page.arranging .inv-pad-layer{z-index:auto}
.page.arranging .inv-pad-bg{z-index:0}
.page.arranging #inv-pad-objs,.page.arranging #inv-pad-boxes,.page.arranging #inv-pad-stamps{position:relative;z-index:2}
.page.arranging .page-body{opacity:.55}
.page.arranging [data-moved]{outline:1px dashed #2563eb;outline-offset:2px;cursor:move;touch-action:none;user-select:none}
.inv-part-resize{display:none;position:absolute;right:-9px;bottom:-9px;align-items:center;justify-content:center;color:#fff;background:#2563eb;border-radius:50%;width:18px;height:18px;font-size:12px;line-height:1;cursor:nwse-resize;z-index:4}
[data-resize="rows"] > .inv-part-resize{cursor:ns-resize}
.page.arranging .inv-part-resize{display:flex}
@media print{.inv-part-resize{display:none !important}}
.page.arranging .inv-pad-obj{pointer-events:auto;cursor:move;outline:1px dashed #2563eb;touch-action:none}
.page.arranging .inv-pad-obj.moving{outline:2px solid #2563eb}
.inv-tool{display:none;position:absolute;align-items:center;justify-content:center;color:#fff;background:#2563eb;border-radius:50%;width:18px;height:18px;font-size:12px;line-height:1}
.page.arranging .inv-tool{display:flex}
.inv-remove{top:-9px;right:-9px;background:#dc2626;cursor:pointer}
.page.arranging .inv-box{pointer-events:auto;outline:1px dashed #7c3aed}
.page.arranging .inv-box-text{cursor:text;background:rgba(255,255,255,.6)}
.inv-box-tool{display:none;position:absolute;align-items:center;justify-content:center;color:#fff;background:#7c3aed;border-radius:50%;width:18px;height:18px;font-size:11px;line-height:1;user-select:none;touch-action:none}
.page.arranging .inv-box-tool{display:flex}
.inv-box-move{left:-9px;top:-9px;cursor:move}
.inv-box-remove{right:-9px;top:-9px;background:#dc2626;cursor:pointer}
.inv-box-resize{right:-9px;bottom:-9px;cursor:ew-resize}
.inv-fmt{min-width:30px;padding:6px 8px}
.inv-size{border:1px solid #cbd5e1;border-radius:4px;background:#fff;color:#1f2937;font:13px Arial,Helvetica,sans-serif;padding:5px 6px;height:31px}
.inv-resize{right:-9px;bottom:-9px;cursor:nwse-resize}
[data-heading],[data-remove]{position:relative}
.page.arranging [data-remove][data-off]{display:block !important;opacity:.35}
/* Removed Bill To lines and the status badge keep their own layout while shown faded. */
.page.arranging .line[data-remove][data-off]{display:flex !important}
.page.arranging span[data-remove][data-off]{display:inline-block !important}
.page.arranging tr[data-remove][data-off]{display:table-row !important}
tr[data-remove]{position:relative}
.page.arranging .inv-heading-off{display:block !important;opacity:.35;text-decoration:line-through}
.page.arranging .inv-heading-off ~ [data-heading-part]{display:revert !important;opacity:.35;text-decoration:line-through}
.inv-heading-tool{display:none;position:absolute;top:-9px;right:-12px;align-items:center;justify-content:center;width:18px;height:18px;border-radius:50%;background:#dc2626;color:#fff;font:bold 12px/1 Arial,sans-serif;cursor:pointer;z-index:5;text-decoration:none}
.inv-heading-tool.restore{background:#16a34a}
.page.arranging .inv-heading-tool{display:flex}
@media print{.inv-heading-tool{display:none !important}}
/* Buttons (Print, Settings) and the settings panel never print. */
@media print{.inv-set,.toolbar,.inv-btn{display:none !important}}
</style>
<?php }
    return ob_get_clean();
}

function invoice_pad_ui_button(array $ui)
{
    ob_start(); ?><?php if($ui['editable']){ ?><button type="button" class="inv-btn" id="inv-set-btn">&#9881; <?= htmlspecialchars($ui['label']); ?> Settings</button><?php } ?><?php
    return ob_get_clean();
}

function invoice_pad_ui_panel(array $ui)
{
    ob_start(); ?>
<?php if($ui['editable']){ $recent_pads = invoice_pad_recent_files($ui['company_id'], $ui['kind']); ?>
<div class="inv-set" id="inv-set">
    <div class="inv-group">
        <span class="inv-group-head">Pad</span>
        <div class="inv-choices">
            <button type="button" class="inv-choice<?= $ui['pad']['file'] === '' ? ' chosen' : ''; ?>" data-file="" title="Normal header">H</button>
            <?php foreach($recent_pads as $recent){ ?>
            <button type="button" class="inv-choice<?= $ui['pad']['file'] === $recent['file'] ? ' chosen' : ''; ?>" data-file="<?= htmlspecialchars($recent['file']); ?>" title="<?= $ui['pad']['file'] === $recent['file'] ? 'In use' : 'Uploaded pad'; ?>"><img src="<?= htmlspecialchars($recent['url']); ?>" alt=""></button>
            <?php } ?>
        </div>
        <label class="inv-btn inv-upload" title="Upload a pad image (the paper size)">&#8679; Upload<input type="file" id="inv-pad-file" accept=".png,.jpg,.jpeg,.webp"></label>
    </div>
    <div class="inv-group">
        <span class="inv-group-head">Objects <span class="inv-count" id="inv-obj-count"><?= count($ui['pad']['objects']); ?></span></span>
        <label class="inv-btn inv-upload" title="Seal, signature, logo…">&#8679; Upload<input type="file" id="inv-obj-file" accept=".png,.jpg,.jpeg,.webp"></label>
        <button type="button" class="inv-btn" id="inv-arrange">&#10021; Move Objects</button>
    </div>
    <div class="inv-group">
        <span class="inv-group-head">Text</span>
        <button type="button" class="inv-btn inv-fmt" id="inv-add-box" title="Moveable text" style="font-family:Georgia,serif;font-weight:bold">T</button>
        <button type="button" class="inv-btn inv-fmt" data-cmd="bold" title="Bold"><b>B</b></button>
        <button type="button" class="inv-btn inv-fmt" data-cmd="italic" title="Italic"><i>I</i></button>
        <button type="button" class="inv-btn inv-fmt" data-cmd="underline" title="Underline"><u>U</u></button>
        <select class="inv-size" id="inv-size" title="Text size">
            <option value="2">Small</option>
            <option value="3" selected>Normal</option>
            <option value="4">Large</option>
            <option value="5">Larger</option>
            <option value="6">Heading</option>
        </select>
    </div>
    <?php // Page size: the paper printed on; the layout is scaled to fit it, keeping its proportions. ?>
    <?php $paper_on = !empty($ui['pad']['stamps']['paper']); $paper_now = $ui['paper']; $paper_sizes = ['210x297' => 'A4', '148x210' => 'A5', '216x279' => 'Letter', '216x356' => 'Legal', '182x257' => 'B5']; $paper_key = $paper_on ? rtrim(rtrim(number_format($paper_now['w'], 1, '.', ''), '0'), '.') . 'x' . rtrim(rtrim(number_format($paper_now['h'], 1, '.', ''), '0'), '.') : ''; ?>
    <div class="inv-group">
        <span class="inv-group-head">Page</span>
        <select class="inv-size" id="inv-paper" title="Page size: the invoice is scaled to fit it">
            <option value=""<?= !$paper_on ? ' selected' : ''; ?>>Default (<?= $ui['sheet']['w'] . '×' . $ui['sheet']['h']; ?> mm)</option>
            <?php foreach($paper_sizes as $size => $name){ ?><option value="<?= $size; ?>"<?= $paper_key === $size ? ' selected' : ''; ?>><?= $name; ?> (<?= str_replace('x', '×', $size); ?> mm)</option><?php } ?>
            <option value="custom"<?= $paper_on && !isset($paper_sizes[$paper_key]) ? ' selected' : ''; ?>>Custom…</option>
        </select>
        <span id="inv-paper-custom" style="<?= $paper_on && !isset($paper_sizes[$paper_key]) ? '' : 'display:none;'; ?>align-items:center;gap:4px">
            <input type="number" id="inv-paper-w" class="inv-size" style="width:70px" min="50" max="600" step="1" value="<?= $paper_now['w']; ?>" title="Width (mm)"> ×
            <input type="number" id="inv-paper-h" class="inv-size" style="width:70px" min="50" max="900" step="1" value="<?= $paper_now['h']; ?>" title="Height (mm)"> mm
            <button type="button" class="inv-btn" id="inv-paper-apply">Apply</button>
        </span>
    </div>
    <?php if($ui['kind'] === 'invoice'){ ?>
    <div class="inv-group">
        <label style="display:flex;align-items:center;gap:6px;margin:0;cursor:pointer;font-weight:bold;color:#1f2937" title="Print the invoice in the Traditional layout (Bill No, Buyer, Quantity / Description table, Transportation … Total Due)">
            <input type="checkbox" id="inv-bill-style"<?= !empty($ui['pad']['stamps']['bill_style']) ? ' checked' : ''; ?>> Traditional Style
        </label>
    </div>
    <div class="inv-group">
        <label style="display:flex;align-items:center;gap:6px;margin:0;cursor:pointer;font-weight:bold;color:#1f2937" title="Print only the Total Amount (the invoice total with VAT, discount and other charges): no Previous Due, Paid, Due or Paid / Due badge. The ledger and dues are not changed.">
            <input type="checkbox" id="inv-net-only"<?= !empty($ui['pad']['stamps']['net_only']) ? ' checked' : ''; ?>> Total Amount Only
        </label>
    </div>
    <div class="inv-group">
        <label style="display:flex;align-items:center;gap:6px;margin:0;cursor:pointer;font-weight:bold;color:#1f2937" title="A long invoice on fewer pages: from page 2 on only the normal top margin (no header room), and the signatures follow the totals instead of going to the foot of the last page.">
            <input type="checkbox" id="inv-save-paper"<?= !empty($ui['pad']['stamps']['save_paper']) ? ' checked' : ''; ?>> Save Paper
        </label>
    </div>
    <?php } ?>
    <span class="inv-status" id="inv-status"></span>
    <span style="position:relative;align-self:center;margin-left:auto">
        <button type="button" class="inv-btn" id="inv-reset" style="color:#dc2626;border-color:#fca5a5" title="Bring back saved settings or the default settings">&#8634; Reset</button>
        <div id="inv-reset-menu" style="display:none;position:absolute;right:0;top:calc(100% + 4px);z-index:1000;min-width:260px;max-height:320px;overflow:auto;background:#fff;border:1px solid #d1d5db;border-radius:6px;box-shadow:0 6px 18px rgba(0,0,0,.15);padding:4px 0;text-align:left"></div>
    </span>
    <button type="button" class="inv-btn inv-btn-primary" id="inv-save" style="align-self:center">&#128190; Save Settings</button>
</div>
<?php } ?>
<?php
    return ob_get_clean();
}

function invoice_pad_ui_layer(array $ui)
{
    ob_start(); ?>
<?php if($ui['on']){ ?>
    <div class="inv-pad-layer" id="inv-pad-layer">
        <?php if($ui['image']){ ?><img class="inv-pad-bg" src="<?= htmlspecialchars($ui['pad']['url']); ?>" alt=""><?php } ?>
        <div id="inv-pad-objs"><?php foreach($ui['pad']['objects'] as $i => $object){ ?><div class="inv-pad-obj" data-i="<?= $i; ?>" style="left:<?= $object['x']; ?>mm;top:<?= $object['y']; ?>mm;width:<?= $object['w']; ?>mm"><img src="<?= htmlspecialchars($object['url']); ?>" alt="" draggable="false"></div><?php } ?></div>
        <div id="inv-pad-boxes"><?php foreach($ui['pad']['boxes'] as $box){ ?><div class="inv-box" style="left:<?= $box['x']; ?>mm;top:<?= $box['y']; ?>mm;width:<?= $box['w']; ?>mm" data-x="<?= $box['x']; ?>" data-y="<?= $box['y']; ?>" data-w="<?= $box['w']; ?>"><div class="inv-box-text"><?= $box['html']; ?></div><?php if($ui['editable']){ ?><span class="inv-box-tool inv-box-move" title="Move">&#10021;</span><span class="inv-box-tool inv-box-remove" title="Remove">&times;</span><span class="inv-box-tool inv-box-resize" title="Width">&#8596;</span><?php } ?></div><?php } ?></div>
        <div id="inv-pad-stamps"><?php foreach($ui['layer_stamps'] as $stamp_key => $stamp_url){ $stamp = $ui['pad']['stamps'][$stamp_key]; ?><div class="inv-pad-obj" data-stamp="<?= $stamp_key; ?>" style="left:<?= $stamp['x']; ?>mm;top:<?= $stamp['y']; ?>mm;width:<?= $stamp['w']; ?>mm"><img src="<?= htmlspecialchars($stamp_url); ?>" alt="" draggable="false"><?php if($ui['editable']){ ?><span class="inv-tool inv-resize" title="Resize">&#8690;</span><?php } ?></div><?php } ?></div>
    </div>
<?php } ?>
<?php
    return ob_get_clean();
}

function invoice_pad_ui_script(array $ui)
{
    ob_start(); ?>
<style>
table[data-cols] .inv-col-off{display:none !important}
table[data-cols].inv-cols-fixed{table-layout:fixed}
table[data-cols].inv-cols-fixed th{white-space:normal !important;overflow-wrap:break-word}
table[data-cols].inv-cols-fixed td{overflow-wrap:break-word}
table[data-cols] th[data-col]{position:relative}
.inv-col-x,.inv-col-grip{display:none}
/* A removed column, while arranging: a narrow grey strip with only its ↺. */
.page.arranging table[data-cols] .inv-col-off{display:table-cell !important;font-size:0 !important;padding:0 !important;background:repeating-linear-gradient(45deg,#e5e7eb 0 4px,#f9fafb 4px 8px) !important}
.page.arranging table[data-cols] .inv-col-off > :not(.inv-col-x){display:none !important}
.page.arranging .inv-col-x{display:flex;position:absolute;top:-9px;right:2px;align-items:center;justify-content:center;width:18px;height:18px;border-radius:50%;background:#dc2626;color:#fff;font:bold 12px/1 Arial,sans-serif;cursor:pointer;z-index:6;opacity:1}
.page.arranging .inv-col-off .inv-col-x{background:#16a34a}
.page.arranging .inv-col-grip{display:block;position:absolute;top:0;bottom:0;right:-5px;width:10px;cursor:col-resize;z-index:5;touch-action:none}
.page.arranging .inv-col-grip:hover,.inv-col-grip.on{background:rgba(37,99,235,.35)}
@media print{.inv-col-x,.inv-col-grip{display:none !important}}
</style>
<script>
// Print table columns (Move Objects): removed ones hidden, saved widths applied. Spanning cells
// (Total row, "No items") lose the removed columns from their span.
(function () {
    var cfg = <?= json_encode((object)($ui['on'] ? ($ui['pad']['stamps']['cols'] ?? []) : [])); ?>;
    window.invPadColsCfg = cfg;
    window.invPadApplyCols = function () {
        var arranging = !!document.querySelector('.page.arranging');
        document.querySelectorAll('table[data-cols]').forEach(function (table) {
            var c = cfg[table.getAttribute('data-cols')] || {}, head = table.tHead ? table.tHead.rows[0] : table.rows[0];
            if (!head) return;
            var ths = Array.prototype.slice.call(head.cells), off = [], col = 0, anyW = false;
            ths.forEach(function (th) {
                var k = th.getAttribute('data-col'), s = (k && c[k]) || {}, span = th.colSpan || 1;
                for (var j = 0; j < span; j++) off.push(!!s.off);
                if (th.getAttribute('data-w0') === null) th.setAttribute('data-w0', th.style.width);
                th.style.width = (s.off && arranging) ? '22px' : (s.w ? s.w + '%' : th.getAttribute('data-w0'));
                if (s.w) anyW = true;
            });
            table.classList.toggle('inv-cols-fixed', anyW);
            Array.prototype.forEach.call(table.rows, function (tr) {
                col = 0;
                Array.prototype.forEach.call(tr.cells, function (td) {
                    if (!td.hasAttribute('data-span')) td.setAttribute('data-span', td.colSpan || 1);
                    var span = +td.getAttribute('data-span'), vis = 0;
                    for (var j = col; j < col + span; j++) if (!off[j]) vis++;
                    col += span;
                    td.classList.toggle('inv-col-off', vis === 0);
                    td.colSpan = arranging ? span : Math.max(1, vis);
                });
            });
        });
    };
    window.invPadApplyCols();
})();
</script>
<?php if($ui['editable']){ ?>
<script>
(function () {
    var sheetW = <?= json_encode($ui['sheet']['w']); ?>;
    var kind = <?= json_encode($ui['kind']); ?>, csrf = <?= json_encode($_SESSION['invoice_pad_csrf']); ?>, stockCsrf = <?= json_encode(function_exists('stock_csrf_token') ? stock_csrf_token() : ''); ?>;
    var objects = <?= json_encode($ui['pad']['objects'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var padOn = <?= $ui['on'] ? 'true' : 'false'; ?>;
    var stamps = <?= json_encode((object)$ui['pad']['stamps']); ?>;
    var panel = document.getElementById('inv-set'), btn = document.getElementById('inv-set-btn');
    var page = document.querySelector('.page'), layer = document.getElementById('inv-pad-objs'), sheetLayer = document.getElementById('inv-pad-layer');
    var status = document.getElementById('inv-status'), arrangeBtn = document.getElementById('inv-arrange');
    var say = function (msg, bad) { status.textContent = msg; status.className = 'inv-status' + (bad ? ' bad' : ''); };
    var openPanel = function (on) { panel.classList.toggle('show', on); btn.classList.toggle('on', on); if (!on) setArranging(false); };
    btn.addEventListener('click', function () { openPanel(!panel.classList.contains('show')); });
    var post = function (data) {
        data.append('csrf', csrf);
        data.append('kind', kind);
        data.append('stock_csrf', stockCsrf);
        return fetch(<?= json_encode(app_path('sales/invoice_pad_settings.php')); ?>, { method: 'POST', body: data, credentials: 'same-origin' }).then(function (r) { return r.json(); });
    };
    // Pad and new objects change the page's layout: the page reloads with the panel open.
    var reload = function (arrange) { location.hash = arrange ? 'invoice-settings-arrange' : 'invoice-settings'; location.reload(); };
    var send = function (data, msg, after) {
        say(msg);
        post(data).then(function (res) {
            if (!res.ok) { say(res.error || 'Could not save.', true); return; }
            after(res);
        }).catch(function () { say('Could not save. Check the connection.', true); });
    };
    document.querySelectorAll('.inv-choice').forEach(function (choice) {
        choice.addEventListener('click', function () {
            if (choice.classList.contains('chosen')) return;
            var data = new FormData();
            data.append('action', 'choose_pad');
            data.append('file', choice.getAttribute('data-file'));
            send(data, 'Saving…', function () { reload(false); });
        });
    });
    document.getElementById('inv-pad-file').addEventListener('change', function () {
        if (!this.files.length) return;
        var data = new FormData();
        data.append('action', 'upload_pad');
        data.append('pad_file', this.files[0]);
        this.value = '';
        send(data, 'Uploading…', function () { reload(false); });
    });
    document.getElementById('inv-obj-file').addEventListener('change', function () {
        if (!this.files.length) return;
        var data = new FormData();
        data.append('action', 'add_object');
        data.append('object_file', this.files[0]);
        this.value = '';
        send(data, 'Uploading…', function () { reload(true); });
    });
    var renderObjects = function () {
        if (!layer) return;
        layer.innerHTML = objects.map(function (o, i) {
            return '<div class="inv-pad-obj" data-i="' + i + '" style="left:' + o.x + 'mm;top:' + o.y + 'mm;width:' + o.w + 'mm">'
                + '<img src="' + String(o.url).replace(/&/g, '&amp;').replace(/"/g, '&quot;') + '" alt="" draggable="false">'
                + '<span class="inv-tool inv-remove" title="Remove">&times;</span><span class="inv-tool inv-resize" title="Resize">&#8690;</span></div>';
        }).join('');
        document.getElementById('inv-obj-count').textContent = objects.length;
        arrangeBtn.disabled = !objects.length && !document.querySelector('[data-stamp]') && !document.querySelector('.inv-box') && !document.querySelector('[data-move]');
    };
    var objectsData = function () {
        var data = new FormData();
        data.append('action', 'save_objects');
        data.append('objects', JSON.stringify(objects.map(function (o) { return { file: o.file, x: o.x, y: o.y, w: o.w }; })));
        data.append('stamps', JSON.stringify(stamps));
        data.append('boxes', JSON.stringify(boxesData()));
        return data;
    };
    var saveObjects = function () { send(objectsData(), 'Saving…', function () { say('Saved.'); }); };
    var setArranging = function (on) {
        if (!padOn) return;
        // Arranging: every text box back on the sheet to be moved; fixed again: placed after the totals if needed.
        if (on && window.invPadUnflowBoxes) window.invPadUnflowBoxes();
        page.classList.toggle('arranging', on);
        if (!on && window.invPadFlowBoxes) window.invPadFlowBoxes();
        document.querySelectorAll('.inv-box-text').forEach(function (t) { if (on) t.setAttribute('contenteditable', 'true'); else t.removeAttribute('contenteditable'); });
        arrangeBtn.innerHTML = on ? '&#128274; Fix Objects' : '&#10021; Move Objects';
        arrangeBtn.classList.toggle('on', on);
        if (on) say('Drag an object; its corner resizes it, × removes it.');
        window.invPadApplyCols && window.invPadApplyCols();
    };
    arrangeBtn.addEventListener('click', function () {
        // Seal / PAID still in their row: their present place (mm on the sheet) is kept, then the
        // page reloads with them on the sheet, ready to move.
        var rowStamps = document.querySelectorAll('.stamp-card img[data-stamp]');
        // Parts of the page that can be moved (Sales Invoice block, Paid badge) not moved yet.
        var rowParts = document.querySelectorAll('[data-move]:not([data-moved])');
        if (!page.classList.contains('arranging') && (rowStamps.length || rowParts.length)) {
            var p = page.getBoundingClientRect(), mm = p.width / sheetW, r = function (v) { return Math.round(v * 10) / 10; };
            rowStamps.forEach(function (img) {
                var b = img.getBoundingClientRect();
                stamps[img.getAttribute('data-stamp')] = { x: r((b.left - p.left) / mm), y: r((b.top - p.top) / mm), w: r(Math.max(5, b.width / mm)) };
            });
            // A page part starts where it is (no shift); dragging shifts it from there.
            rowParts.forEach(function (el) {
                var sized = el.getAttribute('data-resize') === 'img' && el.querySelector('img') ? el.querySelector('img').getBoundingClientRect().width : el.offsetWidth;
                stamps[el.getAttribute('data-move')] = { x: 0, y: 0, w: r(Math.max(5, sized / mm)) };
            });
            send(objectsData(), 'Saving…', function () { reload(true); });
            return;
        }
        setArranging(!page.classList.contains('arranging'));
    });
    // Save Settings: keeps the objects where they are now, locks them and keeps these settings in
    // the history. Reset: a list of the saved settings (newest first: Last saved settings) and
    // Default settings; the one chosen comes back (after a confirm), then the page reloads.
    // The settings in use go into the history first, so any reset can be undone the same way.
    var resetBtn = document.getElementById('inv-reset'), resetMenu = document.getElementById('inv-reset-menu');
    var menuItem = function (text, sub, color, onPick) {
        var item = document.createElement('button');
        item.type = 'button';
        item.style.cssText = 'display:block;width:100%;border:0;background:none;text-align:left;padding:7px 12px;cursor:pointer;font-size:13px;color:' + color;
        item.innerHTML = '<b></b>' + (sub ? '<br><small style="color:#6b7280"></small>' : '');
        item.querySelector('b').textContent = text;
        if (sub) item.querySelector('small').textContent = sub;
        item.addEventListener('mouseenter', function () { item.style.background = '#f3f4f6'; });
        item.addEventListener('mouseleave', function () { item.style.background = 'none'; });
        item.addEventListener('click', function () { resetMenu.style.display = 'none'; onPick(); });
        resetMenu.appendChild(item);
    };
    var labels = { saved: 'Saved settings', before_reset: 'Settings before a reset', before_restore: 'Settings before a reset' };
    var lastSavedSeen;
    resetBtn.addEventListener('click', function (e) {
        e.stopPropagation();
        if (resetMenu.style.display === 'block') { resetMenu.style.display = 'none'; return; }
        var data = new FormData();
        data.append('action', 'history');
        send(data, 'Loading…', function (res) {
            say('');
            resetMenu.innerHTML = '';
            lastSavedSeen = false;
            (res.history || []).forEach(function (h) {
                // The newest Save Settings is "Last saved settings"; the rest by what they were.
                var title = labels[h.label] || 'Saved settings';
                if (h.label === 'saved' && !lastSavedSeen) { title = 'Last saved settings'; lastSavedSeen = true; }
                menuItem(title, h.at, '#1f2937', function () {
                    if (!confirm('Bring back the settings of ' + h.at + '? The settings in use now are kept in this list.')) return;
                    setArranging(false);
                    var d = new FormData();
                    d.append('action', 'restore');
                    d.append('index', h.i);
                    send(d, 'Resetting…', function () { location.hash = 'invoice-settings'; location.reload(); });
                });
            });
            if (!(res.history || []).length) {
                var none = document.createElement('div');
                none.style.cssText = 'padding:7px 12px;font-size:12px;color:#6b7280';
                none.textContent = 'No saved settings yet: Save Settings keeps them here.';
                resetMenu.appendChild(none);
            }
            var hr = document.createElement('div');
            hr.style.cssText = 'border-top:1px solid #e5e7eb;margin:4px 0';
            resetMenu.appendChild(hr);
            menuItem('Default settings', 'Normal header, no objects or text, every part in its own place', '#dc2626', function () {
                if (!confirm('Reset to the default settings? The settings in use now are kept in this list, so they can be brought back.')) return;
                setArranging(false);
                var d = new FormData();
                d.append('action', 'reset');
                send(d, 'Resetting…', function () { location.hash = 'invoice-settings'; location.reload(); });
            });
            resetMenu.style.display = 'block';
        });
    });
    document.addEventListener('click', function (e) { if (!resetMenu.contains(e.target)) resetMenu.style.display = 'none'; });
    document.getElementById('inv-save').addEventListener('click', function () {
        setArranging(false);
        var data = objectsData();
        data.append('commit', '1');
        send(data, 'Saving…', function () { say('Settings saved.'); openPanel(false); });
    });
    // T: moveable text on the sheet. Written in place while Move Objects is on; dragged by the
    // top-left handle, widened from the right corner, × removes. Saved with the settings.
    var boxLayer = document.getElementById('inv-pad-boxes');
    var boxesData = function () {
        if (!boxLayer) return [];
        return Array.prototype.map.call(boxLayer.querySelectorAll('.inv-box'), function (box) {
            return { x: +box.dataset.x, y: +box.dataset.y, w: +box.dataset.w, html: box.querySelector('.inv-box-text').innerHTML };
        }).filter(function (b) { return b.html.replace(/<[^>]*>|&nbsp;|\s/g, '') !== ''; });
    };
    var addBox = function (b) {
        var box = document.createElement('div');
        box.className = 'inv-box';
        box.style.left = b.x + 'mm'; box.style.top = b.y + 'mm'; box.style.width = b.w + 'mm';
        box.dataset.x = b.x; box.dataset.y = b.y; box.dataset.w = b.w;
        box.innerHTML = '<div class="inv-box-text" contenteditable="true"></div><span class="inv-box-tool inv-box-move" title="Move">&#10021;</span>'
            + '<span class="inv-box-tool inv-box-remove" title="Remove">&times;</span><span class="inv-box-tool inv-box-resize" title="Width">&#8596;</span>';
        box.firstChild.textContent = b.html;
        boxLayer.appendChild(box);
        var inner = box.firstChild, range = document.createRange(), sel = window.getSelection();
        inner.focus();
        range.selectNodeContents(inner);
        sel.removeAllRanges();
        sel.addRange(range);
    };
    var addBoxBtn = document.getElementById('inv-add-box');
    addBoxBtn.addEventListener('mousedown', function (e) { e.preventDefault(); });
    addBoxBtn.addEventListener('click', function () {
        // A new text appears in the part of the sheet that is on screen.
        var rect = page.getBoundingClientRect(), mm = rect.width / sheetW, r = function (v) { return Math.round(v * 10) / 10; };
        var y = r(Math.max(10, Math.min(280, (Math.max(0, -rect.top) + 140) / mm)));
        if (!padOn || !boxLayer) {
            // The sheet layout is not on yet: save the text, then the page reloads with it.
            var data = objectsData(), list = boxesData();
            list.push({ x: 60, y: y, w: 70, html: 'Text' });
            data.set('boxes', JSON.stringify(list));
            send(data, 'Saving…', function () { reload(true); });
            return;
        }
        setArranging(true);
        var count = boxLayer.querySelectorAll('.inv-box').length % 6;
        addBox({ x: 60 + count * 5, y: r(y + count * 5), w: 70, html: 'Text' });
        arrangeBtn.disabled = false;
    });
    document.querySelectorAll('.inv-fmt[data-cmd]').forEach(function (b) {
        b.addEventListener('mousedown', function (e) { e.preventDefault(); });
        b.addEventListener('click', function () { document.execCommand(b.getAttribute('data-cmd'), false, null); });
    });
    // Text size: the list takes the focus, so the selection in the text is kept and put back first.
    var lastRange = null;
    document.addEventListener('selectionchange', function () {
        var sel = window.getSelection();
        if (sel.rangeCount && sel.anchorNode && sel.anchorNode.parentElement && sel.anchorNode.parentElement.closest('.inv-box-text')) lastRange = sel.getRangeAt(0).cloneRange();
        else if (sel.anchorNode && sel.anchorNode.nodeType === 1 && sel.anchorNode.closest && sel.anchorNode.closest('.inv-box-text')) lastRange = sel.getRangeAt(0).cloneRange();
    });
    document.getElementById('inv-size').addEventListener('change', function () {
        var size = this.value;
        this.value = '3';
        if (!lastRange || !document.body.contains(lastRange.startContainer)) { say('Select the text first, then choose its size.', true); return; }
        var sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(lastRange);
        document.execCommand('fontSize', false, size);
        saveObjects();
    });
    if (boxLayer) {
        boxLayer.addEventListener('focusout', function (e) { if (e.target.classList.contains('inv-box-text')) saveObjects(); });
        var boxDrag = null;
        boxLayer.addEventListener('pointerdown', function (e) {
            var tool = e.target.closest('.inv-box-tool');
            if (!tool || !page.classList.contains('arranging')) return;
            var box = tool.closest('.inv-box');
            e.preventDefault();
            if (tool.classList.contains('inv-box-remove')) {
                if (box.textContent.trim() !== '' && !confirm('Remove this text?')) return;
                box.remove();
                saveObjects();
                return;
            }
            boxDrag = { box: box, resize: tool.classList.contains('inv-box-resize'), sx: e.clientX, sy: e.clientY, x: +box.dataset.x, y: +box.dataset.y, w: +box.dataset.w, mm: page.getBoundingClientRect().width / sheetW };
            tool.setPointerCapture(e.pointerId);
        });
        boxLayer.addEventListener('pointermove', function (e) {
            if (!boxDrag) return;
            var b = boxDrag, dx = (e.clientX - b.sx) / b.mm, dy = (e.clientY - b.sy) / b.mm, r = function (v) { return Math.round(v * 10) / 10; };
            if (b.resize) {
                var w = r(Math.max(10, Math.min(sheetW, b.w + dx)));
                b.box.dataset.w = w; b.box.style.width = w + 'mm';
            } else {
                var x = r(Math.max(-5, Math.min(200, b.x + dx))), y = r(Math.max(-5, Math.min(290, b.y + dy)));
                b.box.dataset.x = x; b.box.dataset.y = y;
                b.box.style.left = x + 'mm'; b.box.style.top = y + 'mm';
            }
        });
        var endBoxDrag = function () { if (!boxDrag) return; boxDrag = null; saveObjects(); };
        boxLayer.addEventListener('pointerup', endBoxDrag);
        boxLayer.addEventListener('pointercancel', endBoxDrag);
    }
    // Moved page parts (Sales Invoice block, Paid badge): dragged in mm while Move Objects is on.
    var partDrag = null, pageBody = document.querySelector('.page-body');
    if (pageBody) {
        pageBody.addEventListener('pointerdown', function (e) {
            if (e.target.closest('.inv-heading-tool')) return;
            var el = e.target.closest('[data-moved]');
            if (!el || !page.classList.contains('arranging')) return;
            var o = stamps[el.getAttribute('data-move')];
            if (!o) return;
            e.preventDefault();
            partDrag = { el: el, o: o, resize: !!e.target.closest('.inv-part-resize'), img: el.querySelector('img'), sx: e.clientX, sy: e.clientY, x: o.x, y: o.y, w: o.w, k: o.k, h0: el.getBoundingClientRect().height, mm: page.getBoundingClientRect().width / sheetW };
            el.setPointerCapture(e.pointerId);
        });
        pageBody.addEventListener('pointermove', function (e) {
            if (!partDrag) return;
            var d = partDrag, r = function (v) { return Math.round(v * 10) / 10; };
            if (d.resize && d.el.getAttribute('data-resize') === 'rows') {
                // A table: shorter / taller from its corner (up / down); its rows and text are scaled
                // (k) until it is that tall, the width stays.
                var want = Math.max(10, d.h0 + e.clientY - d.sy), lo = 0.35, hi = 1.6;
                for (var i = 0; i < 14; i++) {
                    var k = (lo + hi) / 2;
                    d.el.style.setProperty('--rk', k.toFixed(4));
                    if (d.el.getBoundingClientRect().height > want) hi = k; else lo = k;
                }
                d.o.k = Math.round(lo * 1000) / 1000;
                d.el.style.setProperty('--rk', d.o.k);
                return;
            }
            if (d.resize) {
                // Banner: wider / narrower from its corner; the height follows the picture.
                // A block (title, status) is scaled to the new width.
                d.o.w = r(Math.max(5, Math.min(sheetW, d.w + (e.clientX - d.sx) / d.mm)));
                if (d.el.getAttribute('data-resize') === 'scale') { d.el.setAttribute('data-w', d.o.w); window.invPadScale && window.invPadScale(); return; }
                if (d.img) { d.img.style.width = d.o.w + 'mm'; d.img.style.height = 'auto'; d.img.style.maxWidth = 'none'; d.img.style.maxHeight = 'none'; }
                if (window.invPadPlaceHandles) window.invPadPlaceHandles();
                return;
            }
            d.o.x = r(Math.max(-200, Math.min(200, d.x + (e.clientX - d.sx) / d.mm)));
            d.o.y = r(Math.max(-300, Math.min(290, d.y + (e.clientY - d.sy) / d.mm)));
            d.el.style.left = d.o.x + 'mm';
            d.el.style.top = d.o.y + 'mm';
        });
        var endPartDrag = function () {
            if (!partDrag) return;
            var moved = partDrag.o.x !== partDrag.x || partDrag.o.y !== partDrag.y || partDrag.o.w !== partDrag.w || partDrag.o.k !== partDrag.k;
            partDrag = null;
            if (moved) saveObjects();
        };
        pageBody.addEventListener('pointerup', endPartDrag);
        // Resize handle on every moved page part (banner: at its picture's corner); no × on them.
        window.invPadPlaceHandles = function () {
            document.querySelectorAll('[data-moved][data-resize="img"]').forEach(function (el) {
                var img = el.querySelector('img'), h = el.querySelector('.inv-part-resize');
                if (!img || !h) return;
                h.style.left = (img.offsetLeft + img.offsetWidth - 9) + 'px';
                h.style.top = (img.offsetTop + img.offsetHeight - 9) + 'px';
                h.style.right = 'auto';
                h.style.bottom = 'auto';
            });
        };
        document.querySelectorAll('[data-moved][data-resize]').forEach(function (el) {
            var h = document.createElement('span');
            h.className = 'inv-part-resize';
            h.title = 'Resize';
            h.innerHTML = '&#8690;';
            el.appendChild(h);
        });
        window.addEventListener('load', window.invPadPlaceHandles);
        window.invPadPlaceHandles();
        pageBody.addEventListener('pointercancel', endPartDrag);
    }
    // Drag / resize in mm, so the place is the same on screen and on paper.
    var drag = null;
    if (sheetLayer) {
        layer = sheetLayer;
        layer.addEventListener('pointerdown', function (e) {
            if (!page.classList.contains('arranging')) return;
            var box = e.target.closest('.inv-pad-obj');
            if (!box) return;
            var key = box.getAttribute('data-stamp'), i = +box.getAttribute('data-i'), o = key ? stamps[key] : objects[i];
            if (!o) return;
            if (!key && e.target.closest('.inv-remove')) {
                if (!confirm('Remove this object from the invoice?')) return;
                objects.splice(i, 1);
                renderObjects();
                saveObjects();
                if (!objects.length) setArranging(false);
                return;
            }
            e.preventDefault();
            drag = { box: box, o: o, resize: !!e.target.closest('.inv-resize'), sx: e.clientX, sy: e.clientY, x: o.x, y: o.y, w: o.w, mm: page.getBoundingClientRect().width / sheetW };
            box.classList.add('moving');
            box.setPointerCapture(e.pointerId);
        });
        layer.addEventListener('pointermove', function (e) {
            if (!drag) return;
            var dx = (e.clientX - drag.sx) / drag.mm, dy = (e.clientY - drag.sy) / drag.mm, o = drag.o, r = function (v) { return Math.round(v * 10) / 10; };
            if (drag.resize) {
                o.w = r(Math.max(5, Math.min(sheetW, drag.w + dx)));
                drag.box.style.width = o.w + 'mm';
            } else {
                o.x = r(Math.max(5 - o.w, Math.min(205, drag.x + dx)));
                o.y = r(Math.max(-5, Math.min(290, drag.y + dy)));
                drag.box.style.left = o.x + 'mm';
                drag.box.style.top = o.y + 'mm';
            }
        });
        var endDrag = function () {
            if (!drag) return;
            drag.box.classList.remove('moving');
            var moved = drag.o.x !== drag.x || drag.o.y !== drag.y || drag.o.w !== drag.w;
            drag = null;
            if (moved) saveObjects();
        };
        layer.addEventListener('pointerup', endDrag);
        layer.addEventListener('pointercancel', endDrag);
        layer = document.getElementById('inv-pad-objs');
        renderObjects();
    }
    // Heading (Sales Invoice, Quotation, Purchase…): × removes it, ↺ brings it back; saved at once.
    document.querySelectorAll('[data-heading]').forEach(function (heading) {
        var tool = document.createElement('span');
        var paint = function () {
            var off = heading.classList.contains('inv-heading-off');
            tool.className = 'inv-heading-tool' + (off ? ' restore' : '');
            tool.innerHTML = off ? '&#8634;' : '&times;';
            tool.title = off ? 'Bring the heading, number and barcode back' : 'Remove the heading, number and barcode (the date stays)';
        };
        paint();
        heading.appendChild(tool);
        tool.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            var off = !heading.classList.contains('inv-heading-off');
            heading.classList.toggle('inv-heading-off', off);
            if (off) stamps.heading_off = 1; else delete stamps.heading_off;
            paint();
            saveObjects();
        });
    });
    // Page size: saved at once, then the page reloads with the sheet scaled to the new paper.
    var paperSel = document.getElementById('inv-paper'), paperCustom = document.getElementById('inv-paper-custom');
    if (paperSel) {
        var savePaper = function (w, h) {
            if (w && h) stamps.paper = {w: w, h: h}; else delete stamps.paper;
            send(objectsData(), 'Saving…', function () { reload(false); });
        };
        paperSel.addEventListener('change', function () {
            var v = paperSel.value;
            paperCustom.style.display = v === 'custom' ? 'inline-flex' : 'none';
            if (v === 'custom') return;
            if (!v) { savePaper(0, 0); return; }
            var p = v.split('x');
            savePaper(+p[0], +p[1]);
        });
        document.getElementById('inv-paper-apply').addEventListener('click', function () {
            var w = +document.getElementById('inv-paper-w').value, h = +document.getElementById('inv-paper-h').value;
            if (!(w >= 50 && w <= 600 && h >= 50 && h <= 900)) { alert('Enter a width of 50–600 mm and a height of 50–900 mm.'); return; }
            savePaper(w, h);
        });
    }
    // Traditional Style (Sales Invoice): saved at once, then the page reloads in the chosen layout.
    var billStyle = document.getElementById('inv-bill-style');
    if (billStyle) {
        billStyle.addEventListener('change', function () {
            if (billStyle.checked) stamps.bill_style = 1; else delete stamps.bill_style;
            send(objectsData(), 'Saving…', function () { reload(false); });
        });
    }
    // Total Amount Only (Sales Invoice): saved at once, then the page reloads with only the Total Amount.
    // Save Paper: saved at once (it only changes how a long invoice is split into pages).
    var savePaper = document.getElementById('inv-save-paper');
    if (savePaper) {
        savePaper.addEventListener('change', function () {
            if (savePaper.checked) stamps.save_paper = 1; else delete stamps.save_paper;
            send(objectsData(), 'Saving…', function () { say('Saved.'); });
            window.invPadSavePaper = savePaper.checked;
        });
    }
    var netOnly = document.getElementById('inv-net-only');
    if (netOnly) {
        netOnly.addEventListener('change', function () {
            if (netOnly.checked) stamps.net_only = 1; else delete stamps.net_only;
            send(objectsData(), 'Saving…', function () { reload(false); });
        });
    }
    // Removable parts (line under the header): × removes, ↺ brings back; saved at once.
    // Parts sharing a key (every "BDT ") go together: any one × removes them all.
    document.querySelectorAll('[data-remove]').forEach(function (part) {
        var name = part.getAttribute('data-remove'), key = name + '_off', tool = document.createElement('span');
        part.invPaint = function () {
            var off = part.hasAttribute('data-off');
            tool.className = 'inv-heading-tool' + (off ? ' restore' : '');
            tool.innerHTML = off ? '&#8634;' : '&times;';
            tool.title = off ? 'Bring it back' : 'Remove it';
        };
        part.invPaint();
        part.appendChild(tool);
        tool.addEventListener('pointerdown', function (e) { e.stopPropagation(); });
        tool.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            var off = !part.hasAttribute('data-off');
            document.querySelectorAll('[data-remove="' + name + '"]').forEach(function (same) {
                if (off) same.setAttribute('data-off', '1'); else same.removeAttribute('data-off');
                if (same.invPaint) same.invPaint();
            });
            if (off) stamps[key] = 1; else delete stamps[key];
            saveObjects();
        });
    });
    // Print table columns: × removes a column (↺ brings it back); a heading's right edge is dragged
    // to widen / narrow it (its right-hand neighbour gives / takes the room). Saved at once.
    var colsCfg = window.invPadColsCfg || {};
    var colsSave = function () {
        Object.keys(colsCfg).forEach(function (t) { if (!Object.keys(colsCfg[t]).length) delete colsCfg[t]; });
        if (Object.keys(colsCfg).length) stamps.cols = colsCfg; else delete stamps.cols;
        saveObjects();
    };
    document.querySelectorAll('table[data-cols]').forEach(function (table) {
        var tkey = table.getAttribute('data-cols'), head = table.tHead ? table.tHead.rows[0] : table.rows[0];
        if (!head) return;
        var set = function (k) { colsCfg[tkey] = colsCfg[tkey] || {}; colsCfg[tkey][k] = colsCfg[tkey][k] || {}; return colsCfg[tkey][k]; };
        var ths = Array.prototype.slice.call(head.querySelectorAll('th[data-col]'));
        ths.forEach(function (th) {
            var k = th.getAttribute('data-col');
            if (!th.hasAttribute('data-col-keep')) {
                var x = document.createElement('span');
                x.className = 'inv-col-x';
                var paint = function () { var off = !!(colsCfg[tkey] && colsCfg[tkey][k] && colsCfg[tkey][k].off); x.innerHTML = off ? '&#8634;' : '&times;'; x.title = off ? 'Bring the column back' : 'Remove the column'; };
                paint();
                th.appendChild(x);
                x.addEventListener('pointerdown', function (e) { e.stopPropagation(); });
                x.addEventListener('click', function (e) {
                    e.preventDefault(); e.stopPropagation();
                    var s = set(k);
                    if (s.off) delete s.off; else s.off = 1;
                    if (!Object.keys(s).length) delete colsCfg[tkey][k];
                    paint();
                    window.invPadApplyCols();
                    colsSave();
                });
            }
            var grip = document.createElement('span');
            grip.className = 'inv-col-grip';
            grip.title = 'Drag to widen / narrow';
            th.appendChild(grip);
            grip.addEventListener('pointerdown', function (e) {
                e.preventDefault(); e.stopPropagation();
                var shown = ths.filter(function (h) { return h.offsetWidth > 0 && !h.classList.contains('inv-col-off'); });
                var i = shown.indexOf(th), next = shown[i + 1];
                if (i < 0 || !next) return;
                // Widths in % of the shown columns together (a removed one, a grey strip now, is not printed).
                var px = shown.map(function (h) { return h.getBoundingClientRect().width; }), tw = px.reduce(function (a, b) { return a + b; }, 0);
                // Freeze every shown column at its width now, so only these two change.
                shown.forEach(function (h, j) { set(h.getAttribute('data-col')).w = Math.round(px[j] / tw * 10000) / 100; });
                window.invPadApplyCols();
                var d = { sx: e.clientX, a: px[i], b: px[i + 1], tw: tw };
                grip.classList.add('on');
                grip.setPointerCapture(e.pointerId);
                var move = function (ev) {
                    var dx = Math.max(24 - d.a, Math.min(d.b - 24, ev.clientX - d.sx));
                    set(k).w = Math.round((d.a + dx) / d.tw * 10000) / 100;
                    set(next.getAttribute('data-col')).w = Math.round((d.b - dx) / d.tw * 10000) / 100;
                    window.invPadApplyCols();
                };
                var up = function () {
                    grip.classList.remove('on');
                    grip.removeEventListener('pointermove', move);
                    grip.removeEventListener('pointerup', up);
                    grip.removeEventListener('pointercancel', up);
                    colsSave();
                };
                grip.addEventListener('pointermove', move);
                grip.addEventListener('pointerup', up);
                grip.addEventListener('pointercancel', up);
            });
        });
    });
    window.addEventListener('beforeprint', function () { setArranging(false); });
    if (location.hash.indexOf('#invoice-settings') === 0) {
        var arrange = location.hash === '#invoice-settings-arrange';
        history.replaceState(null, '', location.pathname + location.search);
        openPanel(true);
        if (arrange) setArranging(true);
    }
})();
</script>
<?php } ?>
<?php
    return ob_get_clean();
}
