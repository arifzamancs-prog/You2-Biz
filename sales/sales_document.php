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
            // "Each Product" invoice charges of the line: [charge id => value].
            'charges' => array_map(fn($values) => is_array($values) ? ($values[$i] ?? 0) : 0, (array)($_POST['item_charge'] ?? [])),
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
        'contact_name' => $_POST['contact_name'] ?? '',
        'notes' => $_POST['notes'] ?? '',
        'doc_no' => $_POST['doc_no'] ?? '',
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
// "Use customized Bill No." Active: a Quotation No. / Challan No. box beside Scan (empty: auto number).
require_once '../includes/custom_doc_no_helper.php';
$custom_no_on = custom_doc_no_enabled($conn, $user_id);
$custom_no_value = (string)($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['doc_no'] ?? '') : ($doc['doc_no'] ?? ''));
// A new one starts with the number that comes next (one more than the last written), if any;
// emptied, the auto number.
$custom_no_next = $custom_no_on && !$doc ? custom_doc_no_next_document($conn, $user_id, $type) : '';
if ($custom_no_value === '' && $_SERVER['REQUEST_METHOD'] !== 'POST') $custom_no_value = $custom_no_next;
$custom_no_box = '<div class="form-group col-md-' . ($is_quotation ? '3' : '2') . '"><label>' . ($is_quotation ? 'Quotation No.' : 'Challan No.') . '</label>'
    . '<style>.cdn-input::placeholder{text-transform:none}</style><input type="text" name="doc_no" maxlength="40" class="form-control text-uppercase cdn-input" placeholder="Optional" autocomplete="off" pattern="[A-Za-z0-9][A-Za-z0-9_\/.\-]*" title="Letters, numbers, - _ / ." value="' . htmlspecialchars($custom_no_value) . '"></div>';
$form_items = $form['items'] ?? [];

$customers = mysqli_query($conn, "SELECT id, customer_name, phone, address FROM customers WHERE user_id={$user_id} AND status='active' ORDER BY customer_name");
$product_rows = mysqli_fetch_all(mysqli_query($conn, "SELECT p.id, p.product_name, p.sku, p.sub_category, p.sale_price, p.current_stock FROM products p WHERE p.user_id={$user_id} AND p.status='active' ORDER BY p.product_name"), MYSQLI_ASSOC);
$variant_map = product_variant_names_by_product($conn, $user_id);
$products = [];
foreach ($product_rows as $p) {
    $products[(int)$p['id']] = [
        'name' => (string)$p['product_name'], 'code' => (string)($p['sku'] ?? ''),
        // Brand = the product's Sub Cat. (shown beside the name when it has one, as on Create Invoice).
        'brand' => trim((string)($p['sub_category'] ?? '')),
        'price' => round((float)$p['sale_price'], 2), 'stock' => (float)$p['current_stock'],
        'variants' => array_values($variant_map[(int)$p['id']] ?? []),
    ];
}
$barcodes = product_barcode_lookup_map($conn, $user_id, $product_rows, $variant_map);
// Sale by Model (Super Admin): a Model box left of Product; picking a model lists only its products
// (as on Create Invoice).
require_once '../includes/sale_by_model_helper.php';
$sale_by_model_on = sale_by_model_enabled($conn, (int)$user_id);
$sale_by_model_map = $sale_by_model_on ? array_intersect_key(sale_by_model_map($conn, (int)$user_id), $products) : [];
$customer_type = (int)($form['customer_id'] ?? 0) > 0 ? 'existing' : 'instant';
// Quotation: the invoice charges, with what this quotation saved (or each charge's default percent).
$charge_types = $is_quotation ? sales_document_charge_types($conn, $user_id) : [];
// Quotation: the "Each Product" invoice charges (Admin → Invoice Settings) as columns between
// Price and Qty, as on Create Invoice.
$product_charges = $is_quotation ? invoice_product_charge_types($conn, $user_id) : [];
// No Dis column of its own: a discount is an "Each Product" charge set in Invoice Settings (shown
// only when it is turned on there). Kept only for an older quotation saved with a discount.
$show_dis_col = $is_quotation && array_filter($form_items, fn($item) => (float)($item['discount'] ?? 0) > 0) !== [];
$saved_charges = [];
foreach (($form['charges'] ?? []) as $saved_charge) $saved_charges[(int)$saved_charge['charge_id']] = (float)($saved_charge['input_value'] ?? ($saved_charge['value'] ?? 0));

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>

<?php // Compact (fits one screen) and coloured: Quotation a light sky, Delivery Challan a light pink. ?>
<style>
/* Variants as tick boxes with their stock (same look as Create Invoice). */
.variant-choice-list{min-width:150px}
.variant-choice{display:flex;align-items:center;gap:7px;margin:0;padding:6px 8px;border:1px solid #ced4da;border-radius:4px;background:#fff;cursor:pointer;font-weight:400}
.variant-choice:hover{border-color:#78a8f8;background:#f4f8ff}
.variant-choice-input{width:15px;height:15px;margin:0;accent-color:#0d6efd}
.variant-choice-input:checked+span{font-weight:700;color:#0d6efd}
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
                <?php if ($is_quotation) { // Quotation: Company, Company Name, PR No, Phone, Company Address; then Date, Valid Till, Scan. ?>
                <div class="col-md-2 form-group">
                    <label>PR No</label>
                    <input type="text" name="pr_no" class="form-control" maxlength="100" value="<?= htmlspecialchars((string)($form['pr_no'] ?? '')); ?>">
                </div>
                <div class="col-md-2 form-group">
                    <label>Phone</label>
                    <input type="text" name="customer_phone" id="sd-phone" class="form-control" value="<?= htmlspecialchars((string)($form['customer_phone'] ?? '')); ?>">
                </div>
                <div class="col-md-3 form-group">
                    <label>Company Address</label>
                    <textarea name="customer_address" id="sd-address" class="form-control" rows="1"><?= htmlspecialchars((string)($form['customer_address'] ?? '')); ?></textarea>
                </div>
            </div>
            <div class="row">
                <div class="col-md-3 form-group">
                    <label>Date</label>
                    <input type="date" name="doc_date" class="form-control" value="<?= htmlspecialchars((string)($form['doc_date'] ?? date('Y-m-d'))); ?>" required>
                </div>
                <div class="col-md-3 form-group">
                    <label>Valid Till</label>
                    <input type="date" name="valid_until" class="form-control" value="<?= htmlspecialchars((string)($form['valid_until'] ?? date('Y-m-d', strtotime('+7 days')))); ?>">
                </div>
                <div class="col-md-<?= $custom_no_on ? '3' : '6'; ?> form-group">
                    <label>Scan</label>
                    <div class="input-group">
                        <div class="input-group-prepend"><span class="input-group-text"><i class="fas fa-barcode"></i></span></div>
                        <input type="text" id="sd-scan" class="form-control" placeholder="Scan barcode or type code and press Enter">
                    </div>
                </div>
                <?= $custom_no_on ? $custom_no_box : ''; ?>
            </div>
                <?php } else { // Challan: Company, Company Name, Company Address, PO Name, PO No, PR No; then Delivery Address, Name, Phone, SCM Name, Date, Scan. ?>
                <div class="col-md-4 form-group">
                    <label>Company Address</label>
                    <textarea name="customer_address" id="sd-address" class="form-control" rows="1"><?= htmlspecialchars((string)($form['customer_address'] ?? '')); ?></textarea>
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
            </div>
            <div class="row">
                <div class="col-md-2 form-group">
                    <label>Delivery Address</label>
                    <textarea name="delivery_address" class="form-control" rows="1" placeholder="Same as company address if empty"><?= htmlspecialchars((string)($form['delivery_address'] ?? '')); ?></textarea>
                </div>
                <div class="col-md-2 form-group">
                    <label>Name</label>
                    <input type="text" name="contact_name" class="form-control" maxlength="190" value="<?= htmlspecialchars((string)($form['contact_name'] ?? '')); ?>">
                </div>
                <div class="col-md-2 form-group">
                    <label>Phone</label>
                    <input type="text" name="customer_phone" id="sd-phone" class="form-control" value="<?= htmlspecialchars((string)($form['customer_phone'] ?? '')); ?>">
                </div>
                <div class="col-md-<?= $custom_no_on ? '1' : '2'; ?> form-group">
                    <label>SCM Name</label>
                    <input type="text" name="vehicle" class="form-control" value="<?= htmlspecialchars((string)($form['vehicle'] ?? '')); ?>" placeholder="Optional">
                </div>
                <div class="col-md-2 form-group">
                    <label>Date</label>
                    <input type="date" name="doc_date" class="form-control" value="<?= htmlspecialchars((string)($form['doc_date'] ?? date('Y-m-d'))); ?>" required>
                </div>
                <div class="col-md-<?= $custom_no_on ? '1' : '2'; ?> form-group">
                    <label>Scan</label>
                    <div class="input-group">
                        <div class="input-group-prepend"><span class="input-group-text"><i class="fas fa-barcode"></i></span></div>
                        <input type="text" id="sd-scan" class="form-control" placeholder="Scan barcode or type code and press Enter">
                    </div>
                </div>
                <?= $custom_no_on ? $custom_no_box : ''; ?>
            </div>
                <?php } ?>

            <div class="table-responsive">
                <table class="table table-bordered mb-2" id="sd-lines">
                    <thead>
                        <tr>
                            <?php // Balanced columns: Product the widest, the number boxes wide enough to read. ?>
                            <?= $sale_by_model_on ? sale_by_model_th('13%') : ''; ?>
                            <th style="width:<?= $is_quotation ? '30' : '50'; ?>%;min-width:200px">Product</th>
                            <th class="sd-variant-col" style="width:<?= $is_quotation ? '12' : '16'; ?>%">Variant</th>
                            <th style="width:<?= $is_quotation ? '10' : '15'; ?>%;min-width:90px">Stock</th>
                            <?php if ($is_quotation) { ?><th style="width:13%;min-width:110px">Price</th>
                            <?php foreach ($product_charges as $product_charge) { ?><th style="width:9%;min-width:90px"><?= htmlspecialchars($product_charge['charge_name']); ?> <small class="text-muted">(<?= $product_charge['charge_type'] === 'less' ? '-' : '+'; ?><?= $product_charge['charge_value_type'] === 'percent' ? '%' : ''; ?>)</small></th><?php } ?>
                            <th style="width:10%;min-width:90px<?= $show_dis_col ? '' : ';display:none'; ?>">Dis <small class="text-muted">(-)</small></th><?php } ?>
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
                </div>
                <div class="col-md-5 d-flex flex-column justify-content-end">
                    <?php if ($is_quotation) { ?>
                    <div class="d-flex justify-content-between border rounded px-3 py-1 mb-2 sd-total-box">
                        <strong>Grand Total</strong><strong id="sd-grand">0.00</strong>
                    </div>
                    <?php } ?>
                    <?php // Notes under the Grand Total; its name written inside the box. ?>
                    <textarea name="notes" class="form-control mb-2" rows="2" placeholder="Notes<?= $is_quotation ? ' / Terms' : ''; ?>" aria-label="Notes<?= $is_quotation ? ' / Terms' : ''; ?>"><?= htmlspecialchars((string)($form['notes'] ?? '')); ?></textarea>
                    <div class="d-flex flex-column flex-sm-row">
                        <button type="submit" name="after" value="print" class="btn btn-success flex-fill text-nowrap mb-2 mb-sm-0"><i class="fas fa-print"></i> Save &amp; Print</button>
                        <button type="submit" name="after" value="save" class="btn btn-primary flex-fill text-nowrap ml-sm-2"><i class="fas fa-save"></i> Save</button>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<?php
// The last 7 quotations / challans (this type, this branch's scope), as on the list page.
$recent_branch_sql = function_exists('branch_scope_sql') ? branch_scope_sql($conn, 'sales_documents') : '';
$recent_stmt = mysqli_prepare($conn, "SELECT id, doc_no, doc_date, customer_name, customer_phone, grand_total, valid_until, created_by_name, COALESCE((SELECT inv.id FROM invoices inv WHERE inv.id=sales_documents.invoice_id AND inv.user_id=sales_documents.user_id), 0) AS invoice_id, (SELECT COUNT(*) FROM sales_document_items i WHERE i.document_id=sales_documents.id) AS item_count, (SELECT COALESCE(SUM(quantity),0) FROM sales_document_items i WHERE i.document_id=sales_documents.id) AS qty_total FROM sales_documents WHERE user_id=? AND doc_type=? {$recent_branch_sql} ORDER BY id DESC LIMIT 7");
mysqli_stmt_bind_param($recent_stmt, 'is', $user_id, $type);
mysqli_stmt_execute($recent_stmt);
$recent_docs = mysqli_fetch_all(mysqli_stmt_get_result($recent_stmt), MYSQLI_ASSOC);
$recent_qty = fn($v) => rtrim(rtrim(number_format((float)$v, 3, '.', ','), '0'), '.');
// Del: the list page's delete (same token), which then shows the list.
if (empty($_SESSION['sales_document_csrf'])) $_SESSION['sales_document_csrf'] = bin2hex(random_bytes(32));
?>
<div class="card" id="sd-recent-card">
    <div class="card-header d-flex align-items-center">
        <h3 class="card-title"><i class="fas fa-history mr-2"></i>Last 7 <?= $is_quotation ? 'Quotations' : 'Delivery Challans'; ?></h3>
        <a href="quotation_challan.php?type=<?= htmlspecialchars($type); ?>" class="ml-auto small">View all</a>
    </div>
    <div class="card-body table-responsive p-0">
        <table class="table table-bordered table-striped mb-0">
            <thead>
                <tr>
                    <th><?= $is_quotation ? 'Quotation No' : 'Challan No'; ?></th>
                    <th>Date</th>
                    <th>Company</th>
                    <?php if ($is_quotation) { ?><th class="text-right">Total</th><th>Valid Till</th><?php } else { ?><th class="text-right">Items / Qty</th><th>Invoice</th><?php } ?>
                    <th>By</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$recent_docs) { ?>
                <tr><td colspan="7" class="text-center text-muted">No <?= $is_quotation ? 'quotation' : 'challan'; ?> yet.</td></tr>
            <?php } ?>
            <?php foreach ($recent_docs as $recent_doc) { ?>
                <tr<?= (int)$recent_doc['id'] === (int)$id ? ' class="table-info"' : ''; ?>>
                    <td><?= htmlspecialchars($recent_doc['doc_no']); ?></td>
                    <td><?= htmlspecialchars(function_exists('app_date') ? app_date($recent_doc['doc_date']) : (string)$recent_doc['doc_date']); ?></td>
                    <td><?= htmlspecialchars($recent_doc['customer_name']); ?><?php if ((string)$recent_doc['customer_phone'] !== '') { ?><div class="small text-muted"><?= htmlspecialchars($recent_doc['customer_phone']); ?></div><?php } ?></td>
                    <?php if ($is_quotation) { ?>
                    <td class="text-right">BDT <?= number_format((float)$recent_doc['grand_total'], 2); ?></td>
                    <td><?= $recent_doc['valid_until'] ? htmlspecialchars(function_exists('app_date') ? app_date($recent_doc['valid_until']) : (string)$recent_doc['valid_until']) : '-'; ?></td>
                    <?php } else { ?>
                    <td class="text-right"><?= (int)$recent_doc['item_count']; ?> / <?= $recent_qty($recent_doc['qty_total']); ?></td>
                    <td><?php if ((int)$recent_doc['invoice_id'] > 0) { ?><a href="print_invoice.php?id=<?= (int)$recent_doc['invoice_id']; ?>" target="_blank">View</a><?php } else { ?>-<?php } ?></td>
                    <?php } ?>
                    <td><?= htmlspecialchars((string)($recent_doc['created_by_name'] ?? '')); ?></td>
                    <td class="text-nowrap">
                        <a href="sales_document_print.php?id=<?= (int)$recent_doc['id']; ?>" target="_blank" class="btn btn-success btn-sm"><i class="fas fa-print"></i> Print</a>
                        <?php if (!is_agent_user() && ($is_quotation || (int)$recent_doc['invoice_id'] <= 0)) { ?>
                        <a href="create_invoice.php?<?= $is_quotation ? 'from_quotation' : 'from_challan'; ?>=<?= (int)$recent_doc['id']; ?>" class="btn btn-primary btn-sm"><i class="fas fa-file-invoice"></i> Invoice</a>
                        <?php } ?>
                        <a href="sales_document.php?id=<?= (int)$recent_doc['id']; ?>" class="btn btn-warning btn-sm">Edit</a>
                        <form method="post" action="quotation_challan.php?type=<?= htmlspecialchars($type); ?>" class="d-inline" onsubmit="return confirm('Delete <?= htmlspecialchars($recent_doc['doc_no'], ENT_QUOTES); ?>?');">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= (int)$recent_doc['id']; ?>">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['sales_document_csrf']); ?>">
                            <button type="submit" class="btn btn-danger btn-sm">Del</button>
                        </form>
                    </td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
</div>

<?php ob_start(); // runs after jQuery and select2 (footer) ?>
<script>
(function () {
    var products = <?= json_encode($products, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var barcodes = <?= json_encode($barcodes ?: new stdClass(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var saved = <?= json_encode(array_map(function ($i) {
        $charged = json_decode((string)($i['item_charges'] ?? ''), true);
        $charged = is_array($charged) ? $charged : null;
        return ['product_id' => (int)$i['product_id'], 'variant_name' => (string)($i['variant_name'] ?? ''), 'quantity' => (float)($i['quantity'] ?? 0),
            'unit_price' => (float)($charged['base'] ?? ($i['unit_price'] ?? 0)), 'discount' => (float)($i['discount'] ?? 0),
            'charges' => (object)($charged['inputs'] ?? (is_array($i['charges'] ?? null) ? $i['charges'] : []))];
    }, $form_items)); ?>;
    // "Each Product" charges: id, effect (add / less), percent or fixed, default value.
    var productCharges = <?= json_encode(array_values(array_map(fn($c) => ['id' => (int)$c['id'], 'less' => $c['charge_type'] === 'less', 'percent' => $c['charge_value_type'] === 'percent', 'default' => round((float)$c['default_value'], 2)], $product_charges))); ?>;
    var showDis = <?= $show_dis_col ? 'true' : 'false'; ?>;
    var isQuotation = <?= $is_quotation ? 'true' : 'false'; ?>;
    var body = document.querySelector('#sd-lines tbody');
    var esc = function (s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; };
    var num = function (v) { var n = parseFloat(v); return isFinite(n) ? n : 0; };
    // Sale by Model: [product id => model]; a model narrows a line's Product list ("" = all products).
    var sbmOn = <?= $sale_by_model_on ? 'true' : 'false'; ?>, sbmMap = <?= json_encode((object)$sale_by_model_map, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var sbmModels = Object.keys(sbmMap).map(function (id) { return sbmMap[id]; }).filter(function (m, i, all) { return m !== '' && all.indexOf(m) === i; })
        .sort(function (a, b) { return a.localeCompare(b, undefined, {numeric: true, sensitivity: 'base'}); });
    function productOptionsFor(model) {
        return '<option value="">Select Product</option>' + Object.keys(products).filter(function (id) { return !model || (sbmMap[id] || '') === model; }).map(function (id) {
            var p = products[id];
            return '<option value="' + id + '">' + esc(p.name + (p.code ? ' [Code: ' + p.code + ']' : '') + (p.brand ? ' [Brand: ' + p.brand + ']' : '')) + '</option>';
        }).join('');
    }
    var productOptions = productOptionsFor('');
    function initProductSelect(row, select) {
        if (!window.jQuery || !jQuery.fn.select2) return;
        jQuery(select).off('select2:select select2:clear').select2({theme: 'bootstrap4', width: '100%', placeholder: 'Select Product'})
            .on('select2:select select2:clear', function () { setProduct(row, select.value, '', false); });
    }
    // The line's Product box with this model's products; a product of another model is cleared.
    function filterByModel(row, model) {
        var select = row.querySelector('.sd-product'), current = select.value;
        if (window.jQuery && jQuery(select).hasClass('select2-hidden-accessible')) jQuery(select).select2('destroy');
        select.innerHTML = productOptionsFor(model);
        var keep = current && Array.prototype.some.call(select.options, function (o) { return o.value === current; });
        select.value = keep ? current : '';
        initProductSelect(row, select);
        if (!keep && current) setProduct(row, '', '', false);
    }

    function hasVariants() { return Array.prototype.some.call(body.querySelectorAll('.sd-variant'), function (s) { return s.options.length > 1; }); }
    function syncVariantColumn() {
        var show = hasVariants();
        document.querySelectorAll('.sd-variant-col').forEach(function (c) { c.style.display = show ? '' : 'none'; });
    }
    // Price after the product charges (same rounding as the invoice): a percent is of the price.
    function chargedPrice(row) {
        var base = num(row.querySelector('.sd-price').value), price = base;
        row.querySelectorAll('.sd-item-charge').forEach(function (input) {
            var value = num(input.value);
            if (value <= 0) return;
            var perUnit = Math.round((input.getAttribute('data-percent') === '1' ? base * value / 100 : value) * 100) / 100;
            price += input.getAttribute('data-effect') === 'less' ? -perUnit : perUnit;
        });
        return Math.round(price * 100) / 100;
    }
    function total() {
        if (!isQuotation) return;
        var grand = 0;
        body.querySelectorAll('tr').forEach(function (row) {
            var qty = num(row.querySelector('.sd-qty').value), price = chargedPrice(row), dis = Math.min(num(row.querySelector('.sd-dis').value), price);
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
    // Stock box: the ticked variant's stock; with none ticked, the stock of all its variants
    // (as on Create Invoice). Without variants, the product's stock.
    function showStock(row) {
        var p = products[row.querySelector('.sd-product').value] || null, box = row.querySelector('.sd-stock');
        if (!p) { box.value = ''; return; }
        var info = row._stock;
        if (!info) { box.value = p.stock; return; }
        if (!info.isStock) { box.value = 'Unlimited'; return; }
        if (!p.variants.length) { box.value = info.available; return; }
        var picked = row.querySelector('.sd-variant').value;
        if (picked) { box.value = num(info.variants[picked]); return; }
        box.value = Object.keys(info.variants).reduce(function (sum, name) { return sum + num(info.variants[name]); }, 0);
    }
    var variantSequence = 0;
    // Variants as tick boxes, each with its own stock; ticking one hides the others, unticking shows all.
    function renderVariantChoices(row, p, variant) {
        var list = row.querySelector('.sd-variant-list'), sel = row.querySelector('.sd-variant'), group = 'sd_variant_' + (++variantSequence);
        list.innerHTML = '';
        if (!p || !p.variants.length) return;
        p.variants.forEach(function (name, i) {
            var label = document.createElement('label'), input = document.createElement('input'), text = document.createElement('span'), stock = document.createElement('small');
            label.className = 'variant-choice mb-1'; label.htmlFor = group + '_' + i;
            input.type = 'checkbox'; input.id = group + '_' + i; input.value = name; input.className = 'variant-choice-input';
            text.textContent = name;
            stock.className = 'text-muted ml-auto sd-variant-stock'; stock.setAttribute('data-variant', name);
            label.appendChild(input); label.appendChild(text); label.appendChild(stock);
            list.appendChild(label);
            input.addEventListener('change', function () {
                var ticked = input.checked;
                list.querySelectorAll('.variant-choice-input').forEach(function (other) { if (other !== input) other.checked = false; });
                list.querySelectorAll('.variant-choice').forEach(function (other) { other.classList.toggle('d-none', ticked && other !== label); });
                sel.value = ticked ? name : '';
                showStock(row);
            });
            if (name === variant) { input.checked = true; sel.value = name; }
        });
        if (variant && sel.value === variant) {
            list.querySelectorAll('.variant-choice').forEach(function (other) { other.classList.toggle('d-none', other.querySelector('input').value !== variant); });
        }
    }
    // Available stock of the product and each variant (same rules as Create Invoice).
    function loadStock(row, id) {
        row._stock = null;
        if (!id || !window.jQuery) return;
        jQuery.ajax({url: 'get_product.php', type: 'POST', data: {product_id: id}, dataType: 'json', success: function (res) {
            if (!res || !res.success || row.querySelector('.sd-product').value !== String(id)) return;
            row._stock = {isStock: !!res.product.is_stock_product, available: num(res.product.available_stock), variants: res.product.variant_stock || {}};
            row.querySelectorAll('.sd-variant-stock').forEach(function (el) {
                el.textContent = row._stock.isStock ? num(row._stock.variants[el.getAttribute('data-variant')]) : '';
            });
            showStock(row);
        }});
    }
    function setProduct(row, id, variant, keepPrice) {
        var p = products[id] || null, sel = row.querySelector('.sd-variant');
        sel.innerHTML = '<option value="">' + (p && p.variants.length ? 'Select variant' : '-') + '</option>' + (p ? p.variants.map(function (v) { return '<option' + (v === variant ? ' selected' : '') + '>' + esc(v) + '</option>'; }).join('') : '');
        renderVariantChoices(row, p, variant);
        loadStock(row, id);
        showStock(row);
        if (isQuotation && !keepPrice) row.querySelector('.sd-price').value = p ? p.price.toFixed(2) : '';
        syncVariantColumn();
        total();
    }
    function addRow(item) {
        item = item || {};
        var row = document.createElement('tr');
        row.innerHTML = (sbmOn ? '<td class="sbm-model-column"><select class="form-control sd-model" aria-label="Model"><option value="">All models</option>'
                + sbmModels.map(function (m) { return '<option value="' + esc(m) + '">' + esc(m) + '</option>'; }).join('') + '</select></td>' : '')
            + '<td><select name="product_id[]" class="form-control sd-product">' + productOptions + '</select></td>'
            + '<td class="sd-variant-col"><select name="variant_name[]" class="sd-variant d-none"></select><div class="variant-choice-list sd-variant-list"></div></td>'
            + '<td><input type="text" class="form-control sd-stock" readonly tabindex="-1"></td>'
            + (isQuotation ? '<td><input type="number" step="0.01" min="0" name="price[]" class="form-control sd-price"></td>'
                + productCharges.map(function (c) {
                    var value = item.product_id ? num((item.charges || {})[c.id]) : c.default;
                    return '<td><input type="number" step="0.01" min="0"' + (c.percent ? ' max="100"' : '') + ' name="item_charge[' + c.id + '][]" class="form-control sd-item-charge" data-effect="' + (c.less ? 'less' : 'add') + '" data-percent="' + (c.percent ? '1' : '0') + '" value="' + value.toFixed(2) + '" placeholder="' + (c.percent ? '%' : 'Amount') + '"></td>';
                }).join('')
                + '<td' + (showDis ? '' : ' style="display:none"') + '><input type="number" step="0.01" min="0" name="discount[]" class="form-control sd-dis" value="0"></td>' : '')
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
        initProductSelect(row, select);
        if (sbmOn) {
            // A line that already has a product (edit, scan): its model is picked and the list narrowed.
            var model = row.querySelector('.sd-model');
            if (item.product_id && sbmMap[item.product_id]) { model.value = sbmMap[item.product_id]; filterByModel(row, model.value); }
            if (window.jQuery && jQuery.fn.select2) jQuery(model).select2({theme: 'bootstrap4', width: '100%', placeholder: 'All models'}).on('change', function () { filterByModel(row, model.value); });
            else model.addEventListener('change', function () { filterByModel(row, model.value); });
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
