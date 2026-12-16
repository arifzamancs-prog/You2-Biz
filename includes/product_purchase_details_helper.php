<?php
/*
 * Product → Purchase Details (Add / Edit Product, under Purchase Price): a switch the admin turns
 * on for a product when wanted; then RMB, USD, BDT, Weight and SH Cost (shipping cost) can be
 * written for it. Kept for reference only: the purchase price and stock are not changed by them.
 * Switch off = the product's details are removed.
 */

function product_purchase_details_fields()
{
    return ['rmb' => 'RMB', 'usd' => 'USD', 'bdt' => 'BDT', 'sh_cost' => 'SH Cost', 'weight' => 'Weight'];
}

function product_purchase_details_schema($conn)
{
    if (!schema_once('product_purchase_details')) return;
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS product_purchase_details (
        product_id INT NOT NULL PRIMARY KEY,
        user_id INT NOT NULL,
        rmb DECIMAL(15,2) NULL,
        usd DECIMAL(15,2) NULL,
        bdt DECIMAL(15,2) NULL,
        weight DECIMAL(15,3) NULL,
        sh_cost DECIMAL(15,2) NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY user_id (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// The product's details ['rmb' => …], or null when the switch is off for it.
function product_purchase_details_get($conn, $user_id, $product_id)
{
    product_purchase_details_schema($conn);
    $stmt = mysqli_prepare($conn, 'SELECT rmb, usd, bdt, weight, sh_cost FROM product_purchase_details WHERE product_id=? AND user_id=? LIMIT 1');
    $product_id = (int)$product_id;
    $user_id = (int)$user_id;
    mysqli_stmt_bind_param($stmt, 'ii', $product_id, $user_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    return $row ?: null;
}

// Saves from the form ($post['purchase_details_on'], $post['purchase_details'][key]); off removes them.
function product_purchase_details_save($conn, $user_id, $product_id, array $post)
{
    product_purchase_details_schema($conn);
    $product_id = (int)$product_id;
    $user_id = (int)$user_id;
    if ($product_id <= 0) return;
    if (empty($post['purchase_details_on'])) {
        $stmt = mysqli_prepare($conn, 'DELETE FROM product_purchase_details WHERE product_id=? AND user_id=?');
        mysqli_stmt_bind_param($stmt, 'ii', $product_id, $user_id);
        mysqli_stmt_execute($stmt);
        return;
    }
    $input = is_array($post['purchase_details'] ?? null) ? $post['purchase_details'] : [];
    $values = [];
    foreach (array_keys(product_purchase_details_fields()) as $key) {
        $raw = trim((string)($input[$key] ?? ''));
        $values[$key] = $raw !== '' && is_numeric($raw) ? max(0, round((float)$raw, $key === 'weight' ? 3 : 2)) : null;
    }
    $stmt = mysqli_prepare($conn, 'INSERT INTO product_purchase_details (product_id, user_id, rmb, usd, bdt, weight, sh_cost) VALUES (?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE user_id=VALUES(user_id), rmb=VALUES(rmb), usd=VALUES(usd), bdt=VALUES(bdt), weight=VALUES(weight), sh_cost=VALUES(sh_cost)');
    mysqli_stmt_bind_param($stmt, 'iiddddd', $product_id, $user_id, $values['rmb'], $values['usd'], $values['bdt'], $values['weight'], $values['sh_cost']);
    mysqli_stmt_execute($stmt);
}

// The switch, shown under the Purchase Price box.
function product_purchase_details_switch_html($on)
{
    return '<div class="custom-control custom-switch mt-1">'
        . '<input type="checkbox" class="custom-control-input" id="purchase_details_on" name="purchase_details_on" value="1"' . ($on ? ' checked' : '') . '>'
        . '<label class="custom-control-label font-weight-bold" for="purchase_details_on">Purchase Details</label>'
        . '</div>';
}

// The fields row (shown while the switch is on) and its script. $values: saved / posted values.
function product_purchase_details_fields_html($on, $values)
{
    $values = is_array($values) ? $values : [];
    $html = '<div class="row' . ($on ? '' : ' d-none') . '" id="purchase-details-wrap">';
    foreach (product_purchase_details_fields() as $key => $label) {
        $value = $values[$key] ?? '';
        if ($value !== '' && $value !== null && is_numeric($value)) {
            $value = rtrim(rtrim(number_format((float)$value, $key === 'weight' ? 3 : 2, '.', ''), '0'), '.');
        }
        $html .= '<div class="col-6 col-md"><div class="form-group">'
            . '<label for="purchase_details_' . $key . '">' . htmlspecialchars($label) . '</label>'
            . '<input type="number" step="any" min="0" class="form-control" id="purchase_details_' . $key . '" name="purchase_details[' . $key . ']" value="' . htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8') . '">'
            . '</div></div>';
    }
    $html .= '</div>';
    $html .= '<script>(function(){var sw=document.getElementById("purchase_details_on"),wrap=document.getElementById("purchase-details-wrap");if(!sw||!wrap)return;'
        . 'var sync=function(){wrap.classList.toggle("d-none",!sw.checked);};sw.addEventListener("change",sync);'
        . 'window.productPurchaseDetailsReset=function(){wrap.querySelectorAll("input").forEach(function(i){i.value="";});sync();};sync();})();</script>';
    return $html;
}

// Products list: the details of these products [product_id => row], one query.
function product_purchase_details_map($conn, $user_id, array $product_ids)
{
    $ids = array_values(array_filter(array_map('intval', $product_ids)));
    if (!$ids) return [];
    product_purchase_details_schema($conn);
    $map = [];
    $result = mysqli_query($conn, 'SELECT product_id, rmb, usd, bdt, weight, sh_cost FROM product_purchase_details WHERE user_id=' . (int)$user_id . ' AND product_id IN (' . implode(',', $ids) . ')');
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $map[(int)$row['product_id']] = $row;
    }
    return $map;
}

// Small lines under the purchase price on the Products list: "RMB: 12.5", "USD: …", "SH Cost: …",
// "Weight: …" — only the ones written (BDT is the price shown above them).
function product_purchase_details_list_html($row)
{
    if (!$row) return '';
    $lines = [];
    foreach (['rmb' => 'RMB', 'usd' => 'USD', 'sh_cost' => 'SH Cost', 'weight' => 'Weight'] as $key => $label) {
        if (!isset($row[$key]) || $row[$key] === null || $row[$key] === '') continue;
        $value = rtrim(rtrim(number_format((float)$row[$key], $key === 'weight' ? 3 : 2, '.', ','), '0'), '.');
        $lines[] = '<div>' . htmlspecialchars($label) . ': ' . htmlspecialchars($value) . '</div>';
    }
    return $lines ? '<div class="text-muted small" style="line-height:1.35;margin-top:2px">' . implode('', $lines) . '</div>' : '';
}

/*
 * Add / Edit Product: the Purchase Details and Product Serial / Warranty switches are remembered
 * (this browser, per company) and open as they were last left. $mode 'add': both switches.
 * 'edit': only Purchase Details, and only turned on (a product's saved details never hide; its
 * serial switch stays its own, as turning serials on needs the serials of its stock). false: only
 * remember changes. A change on either page is remembered.
 */
function product_form_switch_memory_script($company_id, $mode)
{
    $apply = $mode === 'add'
        ? 'if(Object.prototype.hasOwnProperty.call(saved,id)&&sw.checked!==!!saved[id]){sw.checked=!!saved[id];sw.dispatchEvent(new Event("change"));}'
        : ($mode === 'edit' ? 'if(id==="purchase_details_on"&&saved[id]&&!sw.checked){sw.checked=true;sw.dispatchEvent(new Event("change"));}' : '');
    return '<script>(function(){var key="productFormSwitches:' . (int)$company_id . '",saved={};'
        . 'try{saved=JSON.parse(localStorage.getItem(key)||"{}")||{};}catch(e){}'
        . '["purchase_details_on","serial_enabled"].forEach(function(id){var sw=document.getElementById(id);if(!sw)return;'
        . $apply
        . 'sw.addEventListener("change",function(){saved[id]=sw.checked;try{localStorage.setItem(key,JSON.stringify(saved));}catch(e){}});});})();</script>';
}
