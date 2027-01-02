<?php
/*
 * Sales Invoice in the Bill layout (Invoice Settings → Traditional Style), included by print_invoice.php
 * inside .page-body after the header (the company's own pad / header banner / profile).
 * Bill No is the invoice's serial number in the company (10 invoices before it = Bill No 11).
 * Every title prints whether its data exists or not; amounts print as 0.00 when there are none.
 *   Total          = the products' total
 *   Transportation = added charges named "Transport…"; Discount = deducted charges
 *   NIT Amount     = Total + Transportation − Discount
 *   Total Amount   = the invoice amount (with any other charge, e.g. VAT)
 *   Previous Due   = the customer's balance before this invoice (minus = advance)
 *   Total Due      = Total Amount + Previous Due; Payment = paid now; last Total Due = after payment
 */

if (!defined('BILL_STYLE_NUMBER')) {
    define('BILL_STYLE_NUMBER', 1);
    function bill_style_amount($value)
    {
        $value = round((float)$value, 2);
        return ($value < 0 ? '-' : '') . number_format(abs($value), 2);
    }
}

$bill_items_total = 0.0;
foreach ($items as $bill_item) {
    $bill_items_total += (float)$bill_item['total_price'];
}
$bill_transport = 0.0;
$bill_discount = 0.0;
foreach ($charges as $bill_charge) {
    $bill_charge_amount = (float)$bill_charge['amount'];
    if (($bill_charge['charge_type'] ?? '') === 'less') {
        $bill_discount += $bill_charge_amount;
    } elseif (stripos((string)($bill_charge['charge_name'] ?? ''), 'transport') !== false) {
        $bill_transport += $bill_charge_amount;
    }
}
$bill_net = $bill_items_total + $bill_transport - $bill_discount;
$bill_previous_due = $is_existing_customer_invoice ? (float)$customer_balance_display_base : 0.0;
$bill_due_before_payment = $sale_amount + $bill_previous_due;
$bill_due_after_payment = $bill_due_before_payment - $cash_paid_amount;
// Bill No: the company's invoice count up to this one (its 1st invoice = 1, 11th = 11).
// A preview (POST, no saved invoice yet) has no number: the next one is shown.
$bill_no = (int)$invoice_id > 0 ? invoice_bill_no_map($conn, $user_id, $invoice_id) : count(invoice_bill_no_map($conn, $user_id)) + 1;
$bill_date = !empty($invoice['invoice_date']) ? date('d-M-Y', strtotime((string)$invoice['invoice_date'])) : '';
$bill_cheque = function_exists('cheque_print_details') ? cheque_print_details($conn, $user_id, 'invoice', $invoice_id) : null;
$bill_lines = [
    ['Transportation', $bill_transport],
    ['Discount', $bill_discount],
    ['NIT Amount', $bill_net],
    ['Total Amount', $sale_amount],
    ['Previous Due', $bill_previous_due],
    ['Total Due', $bill_due_before_payment],
    ['Payment', $cash_paid_amount],
    ['Total Due', $bill_due_after_payment],
];
// Total Amount Only (Invoice Settings): up to Total Amount; no Previous Due, Total Due or Payment.
if (!empty($net_only)) {
    $bill_lines = array_slice($bill_lines, 0, 4);
}
?>
<style>
.page-body{font-size:15px;color:#111;line-height:1.4}
.bill-head{display:flex;justify-content:space-between;align-items:flex-end;gap:20px;margin-top:6px}
.bill-buyer td,.bill-no td{border:0;padding:2px 0;vertical-align:top}
.bill-buyer td:first-child,.bill-no td:first-child{white-space:nowrap}
.bill-buyer td.colon,.bill-no td.colon{padding:2px 8px;width:1%}
.bill-buyer{width:auto}
.bill-no{width:auto;align-self:flex-start}
/* --rk: the table made shorter / taller (Move Objects): rows and text scale, the width stays. */
.bill-grid-wrap{--rk:1}
.bill-grid{width:100%;border-collapse:collapse;margin-top:12px}
.bill-grid th{background:none;color:#111;border:1px solid #111;font-size:calc(15px * var(--rk));font-weight:bold;letter-spacing:0;text-transform:none;text-align:center;padding:calc(8px * var(--rk)) 6px;white-space:nowrap}
.bill-grid td{border:1px solid #111;padding:calc(6px * var(--rk)) 8px;vertical-align:top;font-size:calc(15px * var(--rk))}
.bill-grid td.num{text-align:right;white-space:nowrap}
.bill-grid td.qty{text-align:center}
.bill-grid tr.bill-empty td{height:calc(30px * var(--rk))}
.bill-grid tr.bill-total td{text-align:center;font-weight:bold}
.bill-grid tr.bill-total td.num{text-align:right}
.bill-sum{width:100%;border-collapse:collapse}
/* Summary lines: compact rows; the amount column is set to the width of the Total (BDT) column
   above (script below), so the two line up. */
.bill-sum td{border:0;padding:1px 8px;line-height:1.25;vertical-align:top}
.bill-sum td.bill-label{text-align:right;white-space:nowrap;width:24%}
.bill-sum td.bill-value{width:1%;text-align:right;white-space:nowrap;border-left:1px solid #111;border-right:1px solid #111}
.bill-sum tr:last-child td.bill-value{border-bottom:1px solid #111}
.bill-sum tr:last-child td{font-weight:bold}
.bill-side{font-size:13px;padding:10px 12px 0 0 !important}
.bill-side .cheque-box{width:auto;margin-bottom:10px}
.bill-side .cheque-box td{border:0;padding:1px 0}
.bill-side .cheque-box td:first-child{color:#555;width:42%}
.bill-note{margin-bottom:6px}
/* Default place of the signatures: about 22 mm above Powered by, which sits 15 mm above the foot of the sheet. Move
   Objects shifts them from here. */
.bill-sign{display:flex;justify-content:space-between;align-items:flex-start;gap:40px;margin-top:70px}
.bill-sign div{border-top:1px solid #111;padding-top:6px;font-weight:bold;font-size:16px}
.bill-sign .bill-sign-left{width:32%;margin-left:7mm;margin-top:.5mm}
.bill-sign .bill-sign-right{width:50%;text-align:center;margin-right:2.7mm}
.bill-powered{width:max-content;margin:calc(4px + 21.6mm) auto 15mm;padding-left:9.8mm}
</style>

<section class="bill-head">
    <table class="bill-buyer"<?= invoice_pad_ui_part_attr($invoice_pad_ui, 'billto'); ?>>
        <tr><td>Buyer Code</td><td class="colon">:</td><td><?= htmlspecialchars((string)($invoice['customer_code'] ?? '')); ?></td></tr>
        <tr><td>Buyer Name</td><td class="colon">:</td><td><?= htmlspecialchars((string)($invoice['customer_name'] ?? '')); ?></td></tr>
        <?php
        // Made from a challan: PO Name, PO No, PR No under the name; SCM Name last.
        $bill_challan_lines = function_exists('sales_document_challan_extra_lines') ? sales_document_challan_extra_lines(sales_document_invoice_challan($conn, $user_id, $invoice_id)) : [];
        $bill_challan_after = array_diff_key($bill_challan_lines, array_flip(['PO Name', 'PO No', 'PR No']));
        foreach(array_diff_key($bill_challan_lines, $bill_challan_after) as $challan_label => $challan_value){ ?>
        <tr><td><?= htmlspecialchars($challan_label); ?></td><td class="colon">:</td><td><?= htmlspecialchars($challan_value); ?></td></tr>
        <?php } ?>
        <tr><td>Address</td><td class="colon">:</td><td><?= htmlspecialchars((string)($invoice['address'] ?? '')); ?></td></tr>
        <tr><td>Phone</td><td class="colon">:</td><td><?= htmlspecialchars((string)($invoice['phone'] ?? '')); ?></td></tr>
        <?php foreach($bill_challan_after as $challan_label => $challan_value){ ?>
        <tr><td><?= htmlspecialchars($challan_label); ?></td><td class="colon">:</td><td><?= htmlspecialchars($challan_value); ?></td></tr>
        <?php } ?>
    </table>
    <table class="bill-no"<?= $invoice_part_style('title'); ?>>
        <tr><td>Bill No</td><td class="colon">:</td><td><?= $bill_no; ?></td></tr>
        <tr><td>Bill Date</td><td class="colon">:</td><td><?= htmlspecialchars($bill_date); ?></td></tr>
        <?php // Create Invoice(DO): the DO No.s sold on this invoice, highlighted. ?>
        <?php require_once __DIR__ . '/../includes/do_sales_helper.php'; $bill_do_nos = do_sales_invoice_do_nos($conn, $invoice_id); if ($bill_do_nos !== '') { ?><tr><td>DO No</td><td class="colon">:</td><td><strong style="background:#fff3cd;border:1px solid #f0c36d;border-radius:3px;padding:0 5px;-webkit-print-color-adjust:exact;print-color-adjust:exact"><?= htmlspecialchars($bill_do_nos); ?></strong></td></tr><?php } ?>
    </table>
</section>

<?php // The products table: Move Objects moves it whole; its corner makes it shorter / taller (rows and text), its width stays. ?>
<div class="bill-grid-wrap"<?= invoice_pad_ui_part_attr($invoice_pad_ui, 'billgrid', 'rows'); ?>>
<table class="bill-grid"<?= invoice_pad_ui_cols_attr($invoice_pad_ui, 'bill'); ?>>
    <thead>
    <tr>
        <th<?= invoice_pad_ui_col('qty'); ?> style="width:13%">Quantity</th>
        <th<?= invoice_pad_ui_col('desc', true); ?>>Description</th>
        <th<?= invoice_pad_ui_col('rate'); ?> style="width:<?= $pos_show_discount ? 14 : 18; ?>%">Unit Rate(BDT)</th>
        <?php // A product discount: the rate before it, then after it. ?>
        <?php if ($pos_show_discount) { ?><th<?= invoice_pad_ui_col('after'); ?> style="width:14%">After Dis.(BDT)</th><?php } ?>
        <th<?= invoice_pad_ui_col('total'); ?> style="width:18%">Total (BDT)</th>
    </tr>
    </thead>
    <tbody>
    <?php if (empty($items)) { ?>
    <tr class="bill-empty"><td></td><td></td><td></td><td></td><?php if ($pos_show_discount) { ?><td></td><?php } ?></tr>
    <?php } ?>
    <?php foreach ($items as $item) { ?>
    <tr>
        <td class="qty"><?= htmlspecialchars(invoice_qty_display($item['quantity'], $item['unit_price']) . qty_unit_suffix($qty_units ?? [], $item['product_id'] ?? 0)); ?></td>
        <td>
            <?= invoice_print_item_name_html($item); ?><?php $bill_item_code = trim((string)($item['sku'] ?? '')); if ($bill_item_code !== '') { // The product's Code after its name. ?> [Code: <?= htmlspecialchars($bill_item_code); ?>]<?php } ?>
            <?php $iw_text = function_exists('invoice_item_warranty_text') ? invoice_item_warranty_text($item, $invoice['invoice_date']) : ''; if ($iw_text !== '') { ?><br><small><?= htmlspecialchars($iw_text); ?></small><?php } ?>
        </td>
        <?php if ($pos_show_discount) { $bill_before = (float)($item['pos_price'] ?? $item['unit_price']); ?>
        <td class="num"><?= number_format($bill_before, 2); ?></td>
        <td class="num"><?= abs($bill_before - (float)$item['unit_price']) > 0.004 ? number_format((float)$item['unit_price'], 2) : '-'; ?></td>
        <?php } else { ?>
        <td class="num"><?= number_format((float)$item['unit_price'], 2); ?></td>
        <?php } ?>
        <td class="num"><?= number_format((float)$item['total_price'], 2); ?></td>
    </tr>
    <?php } ?>
    <tr class="bill-total">
        <td colspan="2">Total</td>
        <td colspan="<?= $pos_show_discount ? 3 : 2; ?>" class="num"><?= bill_style_amount($bill_items_total); ?></td>
    </tr>
    </tbody>
</table>
</div>

<?php // The totals block: Move Objects moves it and scales it (width and height together) from its corner. ?>
<div class="bill-sum-wrap"<?= invoice_pad_ui_part_attr($invoice_pad_ui, 'billsum'); ?>>
<table class="bill-sum">
    <?php foreach ($bill_lines as $bill_index => $bill_line) { ?>
    <tr>
        <?php if ($bill_index === 0) { ?>
        <td class="bill-side" rowspan="<?= count($bill_lines); ?>">
            <?php if ($bill_cheque) { ?>
            <div class="cheque-box">
                <div class="cheque-box-title">Cheque Payment</div>
                <table>
                    <tr><td>Cheque No.</td><td><?= htmlspecialchars($bill_cheque['cheque_no']); ?></td></tr>
                    <tr><td>Cheque Date</td><td><?= htmlspecialchars($bill_cheque['cheque_date']); ?></td></tr>
                    <?php if ($bill_cheque['bank_name'] !== '') { ?><tr><td>Bank</td><td><?= htmlspecialchars($bill_cheque['bank_name']); ?></td></tr><?php } ?>
                    <?php if ($bill_cheque['amount'] !== null) { ?><tr><td>Amount</td><td>BDT <?= number_format($bill_cheque['amount'], 2); ?></td></tr><?php } ?>
                </table>
            </div>
            <?php } ?>
            <?php if (!$hide_invoice_notes && !empty($invoice['notes'])) { ?>
            <div class="bill-note"><strong>Notes:</strong> <?= nl2br(htmlspecialchars($invoice['notes'])); ?></div>
            <?php } ?>
            <?php if ($invoice_created_by_text !== '') { ?>
            <div class="bill-note"><?= htmlspecialchars($invoice_created_by_text); ?></div>
            <?php } ?>
        </td>
        <?php } ?>
        <td class="bill-label"><?= htmlspecialchars($bill_line[0]); ?></td>
        <td class="bill-value"><?= bill_style_amount($bill_line[1]); ?></td>
    </tr>
    <?php } ?>
</table>
</div>
<script>
// The summary's amount column takes the exact width of the Total (BDT) column above.
(function () {
    function fit() {
        // The last column on the sheet (one removed in Move Objects is skipped).
        var heads = Array.prototype.filter.call(document.querySelectorAll('.bill-grid thead th'), function (th) {
            return !th.classList.contains('inv-col-off') && th.getBoundingClientRect().width > 0;
        });
        var last = heads.length ? heads[heads.length - 1] : null;
        if (!last) return;
        var width = last.getBoundingClientRect().width;
        if (width <= 0) return;
        document.querySelectorAll('.bill-sum td.bill-value').forEach(function (cell) {
            cell.style.boxSizing = 'border-box';
            cell.style.width = width + 'px';
        });
    }
    fit();
    window.addEventListener('load', fit);
    window.addEventListener('resize', fit);
    window.addEventListener('beforeprint', fit);
    // A column widened / narrowed or removed in Move Objects: fit again.
    if (window.ResizeObserver) {
        var watch = new ResizeObserver(fit);
        document.querySelectorAll('.bill-grid thead th').forEach(function (th) { watch.observe(th); });
    }
})();
</script>

<?php if ($grid_company_seal || $grid_paid_seal) { ?>
<section class="stamp-grid">
    <?php if ($grid_company_seal) { ?>
    <div class="stamp-card"><img src="<?= htmlspecialchars($company_seal_url); ?>" alt="Company Seal" data-stamp="seal"></div>
    <?php } ?>
    <?php if ($grid_paid_seal) { ?>
    <div class="stamp-card paid"><img src="<?= htmlspecialchars($paid_seal_url); ?>" alt="Paid Seal" data-stamp="paid"></div>
    <?php } ?>
</section>
<?php } ?>

<div class="print-end">
    <section class="bill-sign">
        <div class="bill-sign-left"<?= invoice_pad_ui_part_attr($invoice_pad_ui, 'sign1'); ?><?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'sign1'); ?>>Received By</div>
        <div class="bill-sign-right"<?= invoice_pad_ui_part_attr($invoice_pad_ui, 'sign2'); ?><?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'sign2'); ?>>Authorised Signature and Company Seal</div>
    </section>
    <div class="bill-powered"<?= invoice_pad_ui_part_attr($invoice_pad_ui, 'powered'); ?>><?= printing_powered_by_html(); ?></div>
</div>
