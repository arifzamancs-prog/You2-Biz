<?php

/*
 * Sell by Pcs/Pair/Set (Super Admin -> company setting; Inventory & Sales and Fashion Retail; off
 * by default). When on, each product has a unit (Pcs, Pair or Set; Pcs unless chosen) on Add /
 * Edit Product. The unit is a name only (1 Pair is one quantity, nothing is converted): it shows
 * beside the quantity on the entry forms (Create / Edit Invoice, My Stock, Quotation / Challan,
 * Purchase / Edit Purchase) and on their prints ("7 Pair").
 * Columns: users.qty_unit_enabled (the setting), products.qty_unit ('' or 'pcs' = Pcs, 'pair', 'set').
 */

const QTY_UNITS = ['pcs' => 'Pcs', 'pair' => 'Pair', 'set' => 'Set'];

// Makes the two columns. Called by the Super Admin page and Add / Edit Product (never inside a
// transaction: an ALTER would commit it).
function qty_unit_ensure_columns($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    $column = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'qty_unit_enabled'");
    if ($column && mysqli_num_rows($column) === 0) {
        mysqli_query($conn, "ALTER TABLE users ADD COLUMN qty_unit_enabled TINYINT(1) NOT NULL DEFAULT 0");
    }
    $column = mysqli_query($conn, "SHOW COLUMNS FROM products LIKE 'qty_unit'");
    if ($column && mysqli_num_rows($column) === 0) {
        mysqli_query($conn, "ALTER TABLE products ADD COLUMN qty_unit VARCHAR(10) NOT NULL DEFAULT ''");
    }
}

// Is Sell by Pcs/Pair/Set on for this company? A database without the column yet = off.
function qty_unit_enabled($conn, $user_id)
{
    static $cache = [];
    $user_id = (int)$user_id;
    if ($user_id <= 0) return false;
    if (array_key_exists($user_id, $cache)) return $cache[$user_id];
    try {
        $result = mysqli_query($conn, "SELECT qty_unit_enabled FROM users WHERE id={$user_id} LIMIT 1");
        $row = $result ? mysqli_fetch_row($result) : null;
        return $cache[$user_id] = $row && (int)$row[0] === 1;
    } catch (Throwable $e) {
        return $cache[$user_id] = false;
    }
}

// 'pair' -> 'Pair'; anything else (also '') -> 'Pcs'.
function qty_unit_label($unit)
{
    $unit = strtolower(trim((string)$unit));
    return QTY_UNITS[$unit] ?? 'Pcs';
}

function qty_unit_normalize($unit)
{
    $unit = strtolower(trim((string)$unit));
    return isset(QTY_UNITS[$unit]) ? $unit : 'pcs';
}

function qty_unit_of_product($conn, $user_id, $product_id)
{
    try {
        $result = mysqli_query($conn, 'SELECT qty_unit FROM products WHERE id=' . (int)$product_id . ' AND user_id=' . (int)$user_id . ' LIMIT 1');
        $row = $result ? mysqli_fetch_row($result) : null;
        return qty_unit_normalize($row[0] ?? '');
    } catch (Throwable $e) {
        return 'pcs';
    }
}

// Runs inside the product save transaction: the column is already made (qty_unit_ensure_columns()
// at the top of Add / Edit Product and on the Super Admin page).
function qty_unit_save($conn, $user_id, $product_id, $unit)
{
    $unit = qty_unit_normalize($unit);
    $stmt = mysqli_prepare($conn, 'UPDATE products SET qty_unit=? WHERE id=? AND user_id=?');
    $product_id = (int)$product_id;
    $user_id = (int)$user_id;
    mysqli_stmt_bind_param($stmt, 'sii', $unit, $product_id, $user_id);
    return mysqli_stmt_execute($stmt);
}

// The Unit select of Add / Edit Product (only when the setting is on).
function qty_unit_select_html($conn, $user_id, $selected = 'pcs')
{
    if (!qty_unit_enabled($conn, $user_id)) return '';
    $selected = qty_unit_normalize($selected);
    $html = '<div class="form-group"><label>Unit</label><select name="qty_unit" class="form-control">';
    foreach (QTY_UNITS as $key => $label) {
        $html .= '<option value="' . $key . '"' . ($key === $selected ? ' selected' : '') . '>' . $label . '</option>';
    }
    return $html . '</select></div>';
}

/*
 * Units of the given products for a print: [product_id => 'Pair', ...], or [] when the setting is
 * off (then qty_unit_suffix() adds nothing). One query per print.
 */
function qty_unit_print_map($conn, $user_id, array $product_ids)
{
    if (!qty_unit_enabled($conn, $user_id)) return [];
    $ids = array_values(array_unique(array_filter(array_map('intval', $product_ids), fn($id) => $id > 0)));
    if (!$ids) return ['_on' => true];
    $map = ['_on' => true];
    try {
        $result = mysqli_query($conn, 'SELECT id, qty_unit FROM products WHERE user_id=' . (int)$user_id . ' AND id IN (' . implode(',', $ids) . ')');
        while ($result && ($row = mysqli_fetch_row($result))) $map[(int)$row[0]] = qty_unit_label($row[1]);
    } catch (Throwable $e) {
    }
    return $map;
}

// " Pair" after a printed quantity (nothing when the setting is off or the line is no product).
function qty_unit_suffix(array $map, $product_id)
{
    if (empty($map['_on']) || (int)$product_id <= 0) return '';
    return ' ' . ($map[(int)$product_id] ?? 'Pcs');
}

/*
 * Entry forms: the product's unit shows inside the Qty box, on the right ("Pair"). Every product
 * not listed here is Pcs. Put in by includes/footer.php on the entry pages when the setting is on.
 */
function qty_unit_form_script($conn, $user_id)
{
    if (!qty_unit_enabled($conn, $user_id)) return '';
    $units = [];
    try {
        $result = mysqli_query($conn, "SELECT id, qty_unit FROM products WHERE user_id=" . (int)$user_id . " AND qty_unit IN ('pair','set')");
        while ($result && ($row = mysqli_fetch_row($result))) $units[(int)$row[0]] = qty_unit_label($row[1]);
    } catch (Throwable $e) {
    }
    return '<style>.qty-unit-wrap{position:relative;display:block;width:100%}.qty-unit-wrap>input{padding-right:58px !important}'
        . '.qty-unit-tag{position:absolute;top:50%;transform:translateY(-50%);font-size:12px;font-weight:600;color:#6c757d;pointer-events:none;line-height:1}</style>'
        . '<script>window.QTY_UNIT_MAP=' . json_encode((object)$units) . ';</script>'
        . <<<'JS'
<script>
(function ($) {
    if (!$) return;
    // The product select and the quantity box(es) of an item row on the entry pages.
    var PRODUCT = 'select[name="product_id[]"], select.adjust-product, select.sd-product';
    var QTY = 'input[name="qty[]"], input.adjust-qty, input.variant-qty';
    function unitOf(id) { id = parseInt(id, 10); return id > 0 ? (window.QTY_UNIT_MAP[id] || 'Pcs') : ''; }
    function apply(row) {
        var select = row.querySelector(PRODUCT);
        if (!select) return;
        var unit = unitOf(select.value);
        row.querySelectorAll(QTY).forEach(function (input) {
            var wrap = input.parentNode;
            if (!wrap.classList.contains('qty-unit-wrap')) {
                if (!unit) return;
                wrap = document.createElement('span');
                wrap.className = 'qty-unit-wrap';
                // A box with its own max width keeps it (the tag stays inside the box).
                var max = getComputedStyle(input).maxWidth;
                if (max && max !== 'none') wrap.style.maxWidth = max;
                input.parentNode.insertBefore(wrap, input);
                wrap.appendChild(input);
            }
            var tag = wrap.querySelector('.qty-unit-tag');
            if (!tag) {
                tag = document.createElement('span');
                tag.className = 'qty-unit-tag';
                tag.style.right = (input.type === 'number' ? 24 : 9) + 'px';
                wrap.appendChild(tag);
            }
            if (tag.textContent !== unit) tag.textContent = unit;
            tag.style.display = unit ? '' : 'none';
        });
    }
    function applyAll() {
        document.querySelectorAll(PRODUCT).forEach(function (select) {
            var row = select.closest('tr') || select.parentNode;
            if (row) apply(row);
        });
    }
    // A product chosen (also by Select2 or a barcode scan), and rows added or filled by the page.
    $(document).on('change', PRODUCT, function () { var row = this.closest('tr'); if (row) apply(row); });
    var timer = null;
    new MutationObserver(function () { clearTimeout(timer); timer = setTimeout(applyAll, 120); }).observe(document.body, {childList: true, subtree: true});
    $(applyAll);
})(window.jQuery);
</script>
JS;
}
