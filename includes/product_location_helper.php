<?php
/*
 * Product Location (Super Admin → company product option "Product Location"; Inventory & Sales;
 * off by default). When on, Add / Edit Product has a "Product Location" switch under Sale Price:
 * switched on, the product's Rack No. can be written. The rack shows beside the product's name
 * where it is picked — Sale, Purchase, Quotation / Challan, My Stock, Partner Shop, DO — as
 * "Name [Rack no. A-12]", and on the Products list.
 * Column: products.rack_no (NULL = no location).
 */

require_once __DIR__ . '/product_purchase_details_helper.php';
// The company type check: loaded here, so a page that asks before loading it (Edit Product) still
// gets the right answer (the answer is kept for the request).
if (!function_exists('project_package_company_type')) require_once __DIR__ . '/project_package_helper.php';

function product_location_enabled($conn, $user_id)
{
    static $cache = [];
    $user_id = (int)$user_id;
    if (!isset($cache[$user_id])) {
        $cache[$user_id] = $user_id > 0
            && function_exists('project_package_company_type')
            && project_package_company_type($conn, $user_id) === 'Stock Product'
            && product_form_option_enabled($conn, $user_id, 'location');
    }
    return $cache[$user_id];
}

// The column. Never inside a transaction (ALTER TABLE would commit it).
function product_location_schema($conn)
{
    if (function_exists('schema_once') && !schema_once('product_location_rack_no')) return;
    $column = mysqli_query($conn, "SHOW COLUMNS FROM products LIKE 'rack_no'");
    if ($column && mysqli_num_rows($column) === 0) mysqli_query($conn, 'ALTER TABLE products ADD COLUMN rack_no VARCHAR(60) NULL DEFAULT NULL');
}

function product_location_clean($value)
{
    return mb_substr(trim(preg_replace('/\s+/', ' ', (string)$value)), 0, 60);
}

// " [Rack no. A-12]" ('' when there is none).
function product_location_label($rack)
{
    $rack = product_location_clean($rack);
    return $rack !== '' ? ' [Rack no. ' . $rack . ']' : '';
}

function product_location_get($conn, $user_id, $product_id)
{
    try {
        $result = mysqli_query($conn, 'SELECT rack_no FROM products WHERE id=' . (int)$product_id . ' AND user_id=' . (int)$user_id . ' LIMIT 1');
        $row = $result ? mysqli_fetch_row($result) : null;
        return product_location_clean($row[0] ?? '');
    } catch (Throwable $e) {
        return '';
    }
}

// Saves the switch and Rack No. posted by Add / Edit Product (switch off = no location).
function product_location_save($conn, $user_id, $product_id, array $post)
{
    if (empty($post['product_location_form'])) return true;
    $rack = !empty($post['product_location_on']) ? product_location_clean($post['rack_no'] ?? '') : '';
    $rack = $rack !== '' ? $rack : null;
    $stmt = mysqli_prepare($conn, 'UPDATE products SET rack_no=? WHERE id=? AND user_id=?');
    $product_id = (int)$product_id;
    $user_id = (int)$user_id;
    mysqli_stmt_bind_param($stmt, 'sii', $rack, $product_id, $user_id);
    return mysqli_stmt_execute($stmt);
}

// The switch and the Rack No. box (shown while the switch is on).
function product_location_field_html($rack)
{
    $rack = product_location_clean($rack);
    $on = $rack !== '';
    return '<input type="hidden" name="product_location_form" value="1">'
        . '<div class="d-flex align-items-center flex-wrap mt-1" style="gap:.5rem">'
        . '<div class="custom-control custom-switch"><input type="checkbox" class="custom-control-input" id="product_location_on" name="product_location_on" value="1"' . ($on ? ' checked' : '')
        . ' onchange="var b=document.getElementById(\'product-rack-box\');b.classList.toggle(\'d-none\',!this.checked);if(this.checked)b.querySelector(\'input\').focus();">'
        . '<label class="custom-control-label font-weight-bold" for="product_location_on">Product Location</label></div>'
        . '<div id="product-rack-box" class="' . ($on ? '' : 'd-none') . '" style="flex:1 1 140px"><input type="text" name="rack_no" maxlength="60" class="form-control form-control-sm" placeholder="Rack No." value="' . htmlspecialchars($rack, ENT_QUOTES, 'UTF-8') . '"></div>'
        . '</div>';
}

/*
 * Pages where products are picked: each product option (in any select whose name, id or class
 * says "product") gets " [Rack no. …]" after its name; Select2 shows and searches it too.
 * Put in by includes/footer.php on the sales, purchase, product and DO pages.
 */
function product_location_script($conn, $user_id)
{
    if (!product_location_enabled($conn, $user_id)) return '';
    $racks = [];
    try {
        $result = mysqli_query($conn, "SELECT id, rack_no FROM products WHERE user_id=" . (int)$user_id . " AND rack_no IS NOT NULL AND rack_no<>''");
        while ($result && ($row = mysqli_fetch_row($result))) $racks[(int)$row[0]] = product_location_clean($row[1]);
    } catch (Throwable $e) {
    }
    if (!$racks) return '';
    return '<script>window.PRODUCT_RACKS=' . json_encode((object)$racks, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>'
        . <<<'JS'
<script>
(function () {
    var racks = window.PRODUCT_RACKS || {};
    function isProductSelect(select) {
        return /product/i.test((select.name || '') + ' ' + (select.id || '') + ' ' + (select.className || ''));
    }
    function mark(root) {
        (root || document).querySelectorAll('select').forEach(function (select) {
            if (!isProductSelect(select)) return;
            var changed = false;
            Array.prototype.forEach.call(select.options, function (option) {
                var rack = racks[parseInt(option.value, 10)];
                if (!rack || option.dataset.rackMarked) return;
                option.dataset.rackMarked = '1';
                if (option.text.indexOf('[Rack no. ') !== -1) return; // copied from a marked option
                option.text = option.text + ' [Rack no. ' + rack + ']';
                changed = true;
            });
            // A Select2 box shows the picked product's new text at once.
            if (changed && window.jQuery && jQuery(select).data('select2')) jQuery(select).trigger('change.select2');
        });
    }
    mark();
    // Rows and options added later (Add Product, a product list filled by the page).
    var timer = null;
    new MutationObserver(function () { clearTimeout(timer); timer = setTimeout(function () { mark(); }, 150); }).observe(document.body, {childList: true, subtree: true});
})();
</script>
JS;
}
