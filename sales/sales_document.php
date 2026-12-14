<?php

// New / Edit Quotation or Delivery Challan (like Create Invoice, but only saved for printing).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/sales_document_helper.php';
require_once '../includes/product_category_helper.php';
require_once '../includes/barcode_helper.php';

$user_id = (int)$_SESSION['user_id'];
if (!sales_documents_enabled($conn, $user_id)) {
    header('Location: ' . app_path('dashboard.php'));
    exit;
}
if (!manager_can_modify()) {
    header('Location: quotation_challan.php');
    exit;
}
ensure_sales_document_tables($conn);

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$doc = $id > 0 ? sales_document_get($conn, $user_id, $id) : null;
if ($id > 0 && !$doc) {
    header('Location: quotation_challan.php');
    exit;
}
// Invoice List → Challan: the invoice's customer and lines.
$from_invoice = $doc ? null : sales_document_from_invoice($conn, $user_id, (int)($_GET['from_invoice'] ?? 0));
$type = sales_document_type($doc['doc_type'] ?? ($from_invoice['doc_type'] ?? ($_GET['type'] ?? $_POST['doc_type'] ?? 'quotation')));
$is_quotation = $type === 'quotation';
$title = sales_document_types()[$type];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $items = [];
    foreach ((array)($_POST['product_id'] ?? []) as $i => $product_id) {
        $items[] = [
            'product_id' => $product_id,
            'variant_name' => $_POST['variant_name'][$i] ?? '',
            'quantity' => $_POST['qty'][$i] ?? 0,
            'unit_price' => $_POST['price'][$i] ?? 0,
            'discount' => $_POST['discount'][$i] ?? 0,
        ];
    }
    $data = [
        'doc_type' => $type,
        'doc_date' => $_POST['doc_date'] ?? '',
        'customer_id' => ($_POST['customer_type'] ?? 'instant') === 'existing' ? (int)($_POST['customer_id'] ?? 0) : 0,
        'customer_name' => $_POST['customer_name'] ?? '',
        'customer_phone' => $_POST['customer_phone'] ?? '',
        'customer_address' => $_POST['customer_address'] ?? '',
        'delivery_address' => $_POST['delivery_address'] ?? '',
        'valid_until' => $_POST['valid_until'] ?? '',
        'vehicle' => $_POST['vehicle'] ?? '',
        'po_name' => $_POST['po_name'] ?? '',
        'po_no' => $_POST['po_no'] ?? '',
        'pr_no' => $_POST['pr_no'] ?? '',
        'notes' => $_POST['notes'] ?? '',
        'invoice_id' => (int)($_POST['invoice_id'] ?? 0),
        'items' => $items,
        'charges' => array_map(fn($charge_id, $value) => ['charge_id' => $charge_id, 'value' => $value], (array)($_POST['charge_id'] ?? []), (array)($_POST['charge_value'] ?? [])),
    ];
    try {
        $saved_id = sales_document_save($conn, $user_id, function_exists('selected_branch_id') ? selected_branch_id($conn, true) : 0, $id, $data);
        $_SESSION['sales_document_flash'] = $title . ' saved.';
        if (($_POST['after'] ?? '') === 'print') {
            header('Location: sales_document_print.php?id=' . $saved_id);
        } else {
            header('Location: quotation_challan.php?type=' . $type);
        }
        exit;
    } catch (Throwable $e) {
        $error = $e->getMessage();
        $doc = $data + ['id' => $id, 'doc_no' => $doc['doc_no'] ?? ''];
    }
}

$form = $doc ?? $from_invoice ?? [];
$form_items = $form['items'] ?? [];

$customers = mysqli_query($conn, "SELECT id, customer_name, phone, address FROM customers WHERE user_id={$user_id} AND status='active' ORDER BY customer_name");
$product_rows = mysqli_fetch_all(mysqli_query($conn, "SELECT p.id, p.product_name, p.sku, p.sale_price, p.current_stock FROM products p WHERE p.user_id={$user_id} AND p.status='active' ORDER BY p.product_name"), MYSQLI_ASSOC);
$variant_map = product_variant_names_by_product($conn, $user_id);
$products = [];
foreach ($product_rows as $p) {
    $products[(int)$p['id']] = [
        'name' => (string)$p['product_name'], 'code' => (string)($p['sku'] ?? ''),
        'price' => round((float)$p['sale_price'], 2), 'stock' => (float)$p['current_stock'],
        'variants' => array_values($variant_map[(int)$p['id']] ?? []),
    ];
}
$barcodes = product_barcode_lookup_map($conn, $user_id, $product_rows, $variant_map);
$customer_type = (int)($form['customer_id'] ?? 0) > 0 ? 'existing' : 'instant';
// Quotation: the invoice charges, with what this quotation saved (or each charge's default percent).
$charge_types = $is_quotation ? sales_document_charge_types($conn, $user_id) : [];
$saved_charges = [];
foreach (($form['charges'] ?? []) as $saved_charge) $saved_charges[(int)$saved_charge['charge_id']] = (float)($saved_charge['input_value'] ?? ($saved_charge['value'] ?? 0));

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>

<?php // Compact (fits one screen) and coloured: Quotation a light sky, Delivery Challan a light pink. ?>
<style>
.sd-card .card-body{padding:.7rem 1rem}
.sd-card .form-group{margin-bottom:.45rem}
.sd-card label{font-size:.85rem;margin-bottom:.1rem;font-weight:600}
.sd-card .form-control{height:calc(1.9rem + 2px);padding:.2rem .55rem;font-size:.92rem}
.sd-card textarea.form-control{min-height:calc(1.9rem + 2px);resize:vertical}
.sd-card .input-group-text{padding:.2rem .55rem}
.sd-card .btn{padding:.3rem .7rem}
.sd-card #sd-lines th,.sd-card #sd-lines td{padding:.3rem .45rem;vertical-align:middle}
.sd-card #sd-lines th{font-size:.85rem}
.sd-card .select2-container--bootstrap4 .select2-selection--single{height:calc(1.9rem + 2px)!important}
.sd-card .select2-container--bootstrap4 .select2-selection--single .select2-selection__rendered{line-height:1.9rem;font-size:.92rem}
.sd-card .alert{padding:.35rem .75rem;margin-bottom:.5rem}
.sd-charges{display:flex;flex-wrap:wrap;gap:6px 12px;align-items:center}
.sd-charges .sd-charge-item{display:flex;align-items:center;gap:6px}
.sd-charges label{margin:0;white-space:nowrap}
.sd-charges .form-control{width:100px}
.sd-quotation{background:#f0f9ff;border-top:4px solid #38bdf8}
.sd-quotation .card-header{background:#e0f2fe}
.sd-quotation #sd-lines thead th{background:#bae6fd}
.sd-quotation .sd-total-box{background:#e0f2fe;border-color:#7dd3fc!important}
.sd-challan{background:#fdf2f8;border-top:4px solid #f472b6}
.sd-challan .card-header{background:#fce7f3}
.sd-challan #sd-lines thead th{background:#fbcfe8}
.sd-card #sd-lines tbody td{background:#fff}
</style>

<div class="card sd-card sd-<?= htmlspecialchars($type); ?>">
    <div class="card-header py-2">
        <h3 class="card-title"><i class="fas fa-file-signature mr-2"></i><?= $doc && !empty($doc['doc_no']) ? 'Edit ' . htmlspecialchars($title) . ' ' . htmlspecialchars($doc['doc_no']) : 'New ' . htmlspecialchars($title); ?></h3>
    </div>
    <div class="card-body">
        <?php if ($error !== '') { ?><div class="alert alert-danger"><?= htmlspecialchars($error); ?></div><?php } ?>
        <?php if (!empty($from_invoice['invoice_no'])) { ?><div class="alert alert-info">Filled from invoice <?= htmlspecialchars($from_invoice['invoice_no']); ?>. Change anything before saving.</div><?php } ?>

        <form method="post" id="sales-document-form" autocomplete="off">
            <input type="hidden" name="id" value="<?= (int)$id; ?>">
            <input type="hidden" name="doc_type" value="<?= htmlspecialchars($type); ?>">
            <input type="hidden" name="invoice_id" value="<?= (int)($form['invoice_id'] ?? 0); ?>">

            <div class="row">
                <div class="col-md-2 form-group">
                    <label>Company</label>
                    <select name="customer_type" id="sd-customer-type" class="form-control">
                        <option value="instant" <?= $customer_type === 'instant' ? 'selected' : ''; ?>>Instant Company</option>
                        <option value="existing" <?= $customer_type === 'existing' ? 'selected' : ''; ?>>Existing Company</option>
                    </select>
                </div>
                <div class="col-md-3 form-group sd-existing" style="<?= $customer_type === 'existing' ? '' : 'display:none'; ?>">
                    <label>Select Company</label>
                    <select name="customer_id" id="sd-customer" class="form-control">
                        <option value="">Select Company</option>
                        <?php while ($c = mysqli_fetch_assoc($customers)) { ?>
                            <option value="<?= (int)$c['id']; ?>" data-phone="<?= htmlspecialchars((string)$c['phone']); ?>" data-address="<?= htmlspecialchars((string)$c['address']); ?>" <?= (int)($form['customer_id'] ?? 0) === (int)$c['id'] ? 'selected' : ''; ?>><?= htmlspecialchars($c['customer_name'] . ($c['phone'] ? ' (Ph. ' . $c['phone'] . ')' : '')); ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="col-md-3 form-group sd-instant" style="<?= $customer_type === 'instant' ? '' : 'display:none'; ?>">
                    <label>Company Name</label>
                    <input type="text" name="customer_name" class="form-control" value="<?= htmlspecialchars((string)($form['customer_name'] ?? '')); ?>" placeholder="Instant Company">
                </div>
                <div class="col-md-2 form-group">
                    <label>Phone</label>
                    <input type="text" name="customer_phone" id="sd-phone" class="form-control" value="<?= htmlspecialchars((string)($form['customer_phone'] ?? '')); ?>">
                </div>
                <div class="col-md-2 form-group">
                    <label>Date</label>
                    <input type="date" name="doc_date" class="form-control" value="<?= htmlspecialchars((string)($form['doc_date'] ?? date('Y-m-d'))); ?>" required>
                </div>
                <?php if ($is_quotation) { ?>
                <div class="col-md-3 form-group">
                    <label>Valid Till</label>
                    <input type="date" name="valid_until" class="form-control" value="<?= htmlspecialchars((string)($form['valid_until'] ?? date('Y-m-d', strtotime('+7 days')))); ?>">
                </div>
                <?php } else { ?>
                <div class="col-md-3 form-group">
                    <label>SCM Name</label>
                    <input type="text" name="vehicle" class="form-control" value="<?= htmlspecialchars((string)($form['vehicle'] ?? '')); ?>" placeholder="Optional">
                </div>
                <?php } ?>
            </div>

            <div class="row">
                <div class="col-md-<?= $is_quotation ? '6' : '3'; ?> form-group">
                    <label>Company Address</label>
                    <textarea name="customer_address" id="sd-address" class="form-control" rows="1"><?= htmlspecialchars((string)($form['customer_address'] ?? '')); ?></textarea>
                </div>
                <?php if (!$is_quotation) { ?>
                <div class="col-md-3 form-group">
                    <label>Delivery Address</label>
                    <textarea name="delivery_address" class="form-control" rows="1" placeholder="Same as company address if empty"><?= htmlspecialchars((string)($form['delivery_address'] ?? '')); ?></textarea>
                </div>
                <div class="col-md-1 form-group">
                    <label>PO Name</label>
                    <input type="text" name="po_name" class="form-control" maxlength="100" value="<?= htmlspecialchars((string)($form['po_name'] ?? '')); ?>">
                </div>
                <div class="col-md-1 form-group">
                    <label>PO No</label>
                    <input type="text" name="po_no" class="form-control" maxlength="100" value="<?= htmlspecialchars((string)($form['po_no'] ?? '')); ?>">
                </div>
                <div class="col-md-1 form-group">
                    <label>PR No</label>
                    <input type="text" name="pr_no" class="form-control" maxlength="100" value="<?= htmlspecialchars((string)($form['pr_no'] ?? '')); ?>">
                </div>
                <?php } ?>
                <div class="col-md-<?= $is_quotation ? '6' : '3'; ?> form-group">
                    <label>Scan</label>
                    <div class="input-group">
                        <div class="input-group-prepend"><span class="input-group-text"><i class="fas fa-barcode"></i></span></div>
                        <input type="text" id="sd-scan" class="form-control" placeholder="Scan barcode or type code and press Enter">
                    </div>
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-bordered mb-2" id="sd-lines">
                    <thead>
                        <tr>
                            <?php // Balanced columns: Product the widest, the number boxes wide enough to read. ?>
                            <th style="width:<?= $is_quotation ? '30' : '50'; ?>%;min-width:200px">Product</th>
                            <th class="sd-variant-col" style="width:<?= $is_quotation ? '12' : '16'; ?>%">Variant</th>
                            <th style="width:<?= $is_quotation ? '10' : '15'; ?>%;min-width:90px">Stock</th>
                            <?php if ($is_quotation) { ?><th style="width:13%;min-width:110px">Price</th><th style="width:10%;min-width:90px">Dis <small class="text-muted">(-)</small></th><?php } ?>
                            <th style="width:<?= $is_quotation ? '10' : '15'; ?>%;min-width:90px">Qty</th>
                            <?php if ($is_quotation) { ?><th style="width:13%;min-width:110px">Total</th><?php } ?>
                            <th style="width:1%"></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>

            <div class="row">
                <div class="col-md-7">
                    <div class="sd-charges mb-2">
                        <button type="button" class="btn btn-success" id="sd-add"><i class="fas fa-plus mr-1"></i>Add Product</button>
                        <?php // Invoice charges (Admin → Invoice Charges), as on Create Invoice. ?>
                        <?php foreach ($charge_types as $charge) { $percent = $charge['charge_value_type'] === 'percent'; ?>
                        <div class="sd-charge-item">
                            <label><?= htmlspecialchars($charge['charge_name']); ?> <small class="text-muted">(<?= $charge['charge_type'] === 'less' ? '-' : '+'; ?><?= $percent ? ' %' : ''; ?>)</small></label>
                            <input type="hidden" name="charge_id[]" value="<?= (int)$charge['id']; ?>">
                            <input type="number" step="0.01" min="0" name="charge_value[]" class="form-control sd-charge" data-effect="<?= $charge['charge_type'] === 'less' ? 'less' : 'add'; ?>" data-percent="<?= $percent ? '1' : '0'; ?>" value="<?= number_format($saved_charges[(int)$charge['id']] ?? ($doc ? 0 : ($percent ? (float)$charge['default_value'] : 0)), 2, '.', ''); ?>" placeholder="<?= $percent ? '%' : 'Amount'; ?>">
                        </div>
                        <?php } ?>
                    </div>
                    <div class="form-group mb-0">
                        <label>Notes<?= $is_quotation ? ' / Terms' : ''; ?></label>
                        <textarea name="notes" class="form-control" rows="1"><?= htmlspecialchars((string)($form['notes'] ?? '')); ?></textarea>
                    </div>
                </div>
                <div class="col-md-5 d-flex flex-column justify-content-end">
                    <?php if ($is_quotation) { ?>
                    <div class="d-flex justify-content-between border rounded px-3 py-1 mb-2 sd-total-box">
                        <strong>Grand Total</strong><strong id="sd-grand">0.00</strong>
                    </div>
                    <?php } ?>
                    <div class="d-flex flex-column flex-sm-row">
                        <button type="submit" name="after" value="print" class="btn btn-success flex-fill text-nowrap mb-2 mb-sm-0"><i class="fas fa-print"></i> Save &amp; Print</button>
                        <button type="submit" name="after" value="save" class="btn btn-primary flex-fill text-nowrap ml-sm-2"><i class="fas fa-save"></i> Save</button>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<?php ob_start(); // runs after jQuery and select2 (footer) ?>
<script>
(function () {
    var products = <?= json_encode($products, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var barcodes = <?= json_encode($barcodes ?: new stdClass(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var saved = <?= json_encode(array_map(fn($i) => ['product_id' => (int)$i['product_id'], 'variant_name' => (string)($i['variant_name'] ?? ''), 'quantity' => (float)($i['quantity'] ?? 0), 'unit_price' => (float)($i['unit_price'] ?? 0), 'discount' => (float)($i['discount'] ?? 0)], $form_items)); ?>;
    var isQuotation = <?= $is_quotation ? 'true' : 'false'; ?>;
    var body = document.querySelector('#sd-lines tbody');
    var esc = function (s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; };
    var num = function (v) { var n = parseFloat(v); return isFinite(n) ? n : 0; };
    var productOptions = '<option value="">Select Product</option>' + Object.keys(products).map(function (id) {
        var p = products[id];
        return '<option value="' + id + '">' + esc(p.name + (p.code ? ' [Code: ' + p.code + ']' : '')) + '</option>';
    }).join('');

    function hasVariants() { return Array.prototype.some.call(body.querySelectorAll('.sd-variant'), function (s) { return s.options.length > 1; }); }
    function syncVariantColumn() {
        var show = hasVariants();
        document.querySelectorAll('.sd-variant-col').forEach(function (c) { c.style.display = show ? '' : 'none'; });
    }
    function total() {
        if (!isQuotation) return;
        var grand = 0;
        body.querySelectorAll('tr').forEach(function (row) {
            var qty = num(row.querySelector('.sd-qty').value), price = num(row.querySelector('.sd-price').value), dis = Math.min(num(row.querySelector('.sd-dis').value), price);
            var line = Math.max(0, (price - dis) * qty);
            row.querySelector('.sd-total').value = line.toFixed(2);
            grand += line;
        });
        // Charges: a percent is of the products' total; Less takes away, Add adds.
        var net = grand;
        document.querySelectorAll('.sd-charge').forEach(function (input) {
            var value = num(input.value), amount = input.getAttribute('data-percent') === '1' ? net * value / 100 : value;
            grand += input.getAttribute('data-effect') === 'less' ? -amount : amount;
        });
        document.getElementById('sd-grand').textContent = grand.toFixed(2);
    }
    function setProduct(row, id, variant, keepPrice) {
        var p = products[id] || null, sel = row.querySelector('.sd-variant');
        sel.innerHTML = '<option value="">' + (p && p.variants.length ? 'Select variant' : '-') + '</option>' + (p ? p.variants.map(function (v) { return '<option' + (v === variant ? ' selected' : '') + '>' + esc(v) + '</option>'; }).join('') : '');
        sel.style.display = p && p.variants.length ? '' : 'none';
        row.querySelector('.sd-stock').value = p ? p.stock : '';
        if (isQuotation && !keepPrice) row.querySelector('.sd-price').value = p ? p.price.toFixed(2) : '';
        syncVariantColumn();
        total();
    }
    function addRow(item) {
        item = item || {};
        var row = document.createElement('tr');
        row.innerHTML = '<td><select name="product_id[]" class="form-control sd-product">' + productOptions + '</select></td>'
            + '<td class="sd-variant-col"><select name="variant_name[]" class="form-control sd-variant" style="display:none"></select></td>'
            + '<td><input type="text" class="form-control sd-stock" readonly tabindex="-1"></td>'
            + (isQuotation ? '<td><input type="number" step="0.01" min="0" name="price[]" class="form-control sd-price"></td><td><input type="number" step="0.01" min="0" name="discount[]" class="form-control sd-dis" value="0"></td>' : '')
            + '<td><input type="number" step="any" min="0.001" name="qty[]" class="form-control sd-qty" value="1"></td>'
            + (isQuotation ? '<td><input type="text" class="form-control sd-total" readonly tabindex="-1"></td>' : '')
            + '<td><button type="button" class="btn btn-danger sd-remove" title="Remove">X</button></td>';
        body.appendChild(row);
        var select = row.querySelector('.sd-product');
        if (item.product_id) select.value = String(item.product_id);
        setProduct(row, select.value, item.variant_name || '', false);
        if (item.quantity) row.querySelector('.sd-qty').value = item.quantity;
        if (isQuotation && item.product_id && item.unit_price !== undefined) row.querySelector('.sd-price').value = num(item.unit_price).toFixed(2);
        if (isQuotation && item.discount) row.querySelector('.sd-dis').value = num(item.discount).toFixed(2);
        if (window.jQuery && jQuery.fn.select2) {
            jQuery(select).select2({theme: 'bootstrap4', width: '100%', placeholder: 'Select Product'}).on('select2:select select2:clear', function () { setProduct(row, select.value, '', false); });
        }
        select.addEventListener('change', function () { setProduct(row, select.value, '', false); });
        total();
        return row;
    }

    body.addEventListener('input', total);
    document.querySelectorAll('.sd-charge').forEach(function (input) { input.addEventListener('input', total); });
    body.addEventListener('click', function (e) {
        if (!e.target.classList.contains('sd-remove')) return;
        e.target.closest('tr').remove();
        if (!body.querySelector('tr')) addRow();
        syncVariantColumn();
        total();
    });
    document.getElementById('sd-add').addEventListener('click', function () { addRow(); });

    // Barcode / code: the product (and variant) goes into an empty line or a new one.
    document.getElementById('sd-scan').addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') return;
        e.preventDefault();
        var code = this.value.trim().toUpperCase(), hit = barcodes[code];
        if (!hit) {
            Object.keys(products).some(function (id) { if ((products[id].code || '').toUpperCase() === code) { hit = [parseInt(id, 10), null]; return true; } return false; });
        }
        if (!hit || !products[hit[0]]) { alert('No product with this code.'); return; }
        var empty = Array.prototype.find.call(body.querySelectorAll('tr'), function (r) { return !r.querySelector('.sd-product').value; });
        if (empty) empty.remove();
        addRow({product_id: hit[0], variant_name: hit[1] || ''});
        this.value = '';
    });

    // Customer: existing (its phone and address) or instant.
    var type = document.getElementById('sd-customer-type'), customer = document.getElementById('sd-customer');
    function syncCustomer() {
        var existing = type.value === 'existing';
        document.querySelectorAll('.sd-existing').forEach(function (el) { el.style.display = existing ? '' : 'none'; });
        document.querySelectorAll('.sd-instant').forEach(function (el) { el.style.display = existing ? 'none' : ''; });
    }
    type.addEventListener('change', syncCustomer);
    function fillCustomer() {
        var option = customer.options[customer.selectedIndex];
        if (!option || !option.value) return;
        document.getElementById('sd-phone').value = option.getAttribute('data-phone') || '';
        document.getElementById('sd-address').value = option.getAttribute('data-address') || '';
    }
    customer.addEventListener('change', fillCustomer);
    if (window.jQuery && jQuery.fn.select2) jQuery(customer).select2({theme: 'bootstrap4', width: '100%', placeholder: 'Select Company'}).on('select2:select', fillCustomer);

    (saved.length ? saved : [{}]).forEach(addRow);
    syncVariantColumn();

    document.getElementById('sales-document-form').addEventListener('submit', function (e) {
        var ok = Array.prototype.some.call(body.querySelectorAll('tr'), function (r) { return r.querySelector('.sd-product').value && num(r.querySelector('.sd-qty').value) > 0; });
        if (!ok) { e.preventDefault(); alert('Add at least one product with a quantity.'); }
    });
})();
</script>
<?php $page_script = ob_get_clean(); ?>

<?php require_once '../includes/footer.php'; ?>
