<?php
/*
 * Product → Purchase Details (Add / Edit Product, under Purchase Price): a switch the admin turns
 * on for a product when wanted; then RMB, USD, BDT, Weight and SH Cost (shipping cost) can be
 * written for it. Kept for reference only: the purchase price and stock are not changed by them.
 * Switch off = the product's details are removed.
 */

// normalize_company_type(): also on public pages (a shared invoice link has no login, so auth.php
// and the company settings were not loaded there).
require_once __DIR__ . '/company_settings_helper.php';

// Only Inventory & Sales (Stock Product) companies have Purchase Details (not Fashion Retail,
// Restaurant…). Elsewhere the switch, fields and list lines are not shown and nothing is saved.
function product_purchase_details_enabled()
{
    return normalize_company_type($_SESSION['company_type'] ?? '') === 'Stock Product';
}

function product_purchase_details_fields()
{
    // Left to right as on the form: Origin, Model (text), then SH Cost, Weight, RMB, USD, BDT.
    return ['origin' => 'Origin', 'model' => 'Model', 'sh_cost' => 'SH Cost', 'weight' => 'Weight', 'rmb' => 'RMB', 'usd' => 'USD', 'bdt' => 'BDT'];
}

// The written (not number) fields.
function product_purchase_details_text_fields()
{
    return ['origin', 'model'];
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
    // Origin and Model (text), added later.
    foreach (['origin' => 'VARCHAR(120) NULL AFTER user_id', 'model' => 'VARCHAR(120) NULL AFTER origin'] as $column => $definition) {
        $exists = mysqli_query($conn, "SHOW COLUMNS FROM product_purchase_details LIKE '{$column}'");
        if ($exists && mysqli_num_rows($exists) === 0) mysqli_query($conn, "ALTER TABLE product_purchase_details ADD COLUMN {$column} {$definition}");
    }
}

// The product's details ['rmb' => …], or null when the switch is off for it.
function product_purchase_details_get($conn, $user_id, $product_id)
{
    product_purchase_details_schema($conn);
    $stmt = mysqli_prepare($conn, 'SELECT origin, model, rmb, usd, bdt, weight, sh_cost FROM product_purchase_details WHERE product_id=? AND user_id=? LIMIT 1');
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
    // purchase_details_form: the form had the switch (a form without it leaves the details as they are).
    if ($product_id <= 0 || !product_purchase_details_enabled() || empty($post['purchase_details_form'])) return;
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
        if (in_array($key, product_purchase_details_text_fields(), true)) {
            $values[$key] = $raw !== '' ? mb_substr($raw, 0, 120) : null;
            continue;
        }
        $values[$key] = $raw !== '' && is_numeric($raw) ? max(0, round((float)$raw, $key === 'weight' ? 3 : 2)) : null;
    }
    $stmt = mysqli_prepare($conn, 'INSERT INTO product_purchase_details (product_id, user_id, origin, model, rmb, usd, bdt, weight, sh_cost) VALUES (?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE user_id=VALUES(user_id), origin=VALUES(origin), model=VALUES(model), rmb=VALUES(rmb), usd=VALUES(usd), bdt=VALUES(bdt), weight=VALUES(weight), sh_cost=VALUES(sh_cost)');
    mysqli_stmt_bind_param($stmt, 'iissddddd', $product_id, $user_id, $values['origin'], $values['model'], $values['rmb'], $values['usd'], $values['bdt'], $values['weight'], $values['sh_cost']);
    mysqli_stmt_execute($stmt);
}

// The switch, shown under the Purchase Price box.
function product_purchase_details_switch_html($on)
{
    if (!product_purchase_details_enabled()) return '';
    return '<input type="hidden" name="purchase_details_form" value="1"><div class="custom-control custom-switch mt-1">'
        . '<input type="checkbox" class="custom-control-input" id="purchase_details_on" name="purchase_details_on" value="1"' . ($on ? ' checked' : '') . '>'
        . '<label class="custom-control-label font-weight-bold" for="purchase_details_on">Product Details</label>'
        . '</div>';
}

// The fields row (shown while the switch is on) and its script. $values: saved / posted values.
function product_purchase_details_fields_html($on, $values)
{
    if (!product_purchase_details_enabled()) return '';
    $values = is_array($values) ? $values : [];
    $html = '<div class="row' . ($on ? '' : ' d-none') . '" id="purchase-details-wrap">';
    foreach (product_purchase_details_fields() as $key => $label) {
        $value = $values[$key] ?? '';
        $is_text = in_array($key, product_purchase_details_text_fields(), true);
        if (!$is_text && $value !== '' && $value !== null && is_numeric($value)) {
            $value = rtrim(rtrim(number_format((float)$value, $key === 'weight' ? 3 : 2, '.', ''), '0'), '.');
        }
        $html .= '<div class="col-6 col-md"><div class="form-group">'
            . '<label for="purchase_details_' . $key . '">' . htmlspecialchars($label) . '</label>'
            . ($is_text ? '<input type="text" maxlength="120" class="form-control"' : '<input type="number" step="any" min="0" class="form-control"') . ' id="purchase_details_' . $key . '" name="purchase_details[' . $key . ']" value="' . htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8') . '">'
            . '</div></div>';
    }
    $html .= '</div>';
    $html .= '<script>(function(){var sw=document.getElementById("purchase_details_on"),wrap=document.getElementById("purchase-details-wrap");if(!sw||!wrap)return;'
        . 'var sync=function(){wrap.classList.toggle("d-none",!sw.checked);};sw.addEventListener("change",sync);'
        . 'window.productPurchaseDetailsReset=function(){wrap.querySelectorAll("input").forEach(function(i){i.value="";});sync();};sync();'
        // SH Cost + BDT = Purchase Price: typing either one fills Purchase Price (it can still be changed by hand).
        . 'var sh=document.getElementById("purchase_details_sh_cost"),bdt=document.getElementById("purchase_details_bdt"),form=wrap.closest("form");'
        . 'var price=form?form.querySelector("[name=purchase_price]"):null;'
        . 'var fill=function(){if(!sw.checked||!price||price.readOnly)return;if(sh.value.trim()===""&&bdt.value.trim()==="")return;'
        . 'var total=(parseFloat(sh.value)||0)+(parseFloat(bdt.value)||0);price.value=String(Math.round(total*100)/100);'
        . 'price.dispatchEvent(new Event("input",{bubbles:true}));price.dispatchEvent(new Event("change",{bubbles:true}));};'
        . 'if(sh&&bdt){sh.addEventListener("input",fill);bdt.addEventListener("input",fill);}'
        . '})();</script>';
    return $html;
}

// Products list: the details of these products [product_id => row], one query.
function product_purchase_details_map($conn, $user_id, array $product_ids)
{
    $ids = array_values(array_filter(array_map('intval', $product_ids)));
    if (!$ids || !product_purchase_details_enabled()) return [];
    product_purchase_details_schema($conn);
    $map = [];
    $result = mysqli_query($conn, 'SELECT product_id, origin, model, rmb, usd, bdt, weight, sh_cost FROM product_purchase_details WHERE user_id=' . (int)$user_id . ' AND product_id IN (' . implode(',', $ids) . ')');
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $map[(int)$row['product_id']] = $row;
    }
    return $map;
}

// Small lines under the purchase price on the Products list, in the form's order: "Origin: …",
// "Model: …", "SH Cost: …", "Weight: …", "RMB: 12.5", "USD: …" — only the ones written (BDT is the
// price shown above them).
// $skip: keys shown elsewhere (the Model column).
function product_purchase_details_list_html($row, array $skip = [])
{
    if (!$row) return '';
    $lines = [];
    foreach (['origin' => 'Origin', 'model' => 'Model', 'sh_cost' => 'SH Cost', 'weight' => 'Weight', 'rmb' => 'RMB', 'usd' => 'USD'] as $key => $label) {
        if (in_array($key, $skip, true)) continue;
        if (!isset($row[$key]) || $row[$key] === null || $row[$key] === '') continue;
        if (in_array($key, product_purchase_details_text_fields(), true)) {
            $lines[] = '<div>' . htmlspecialchars($label) . ': ' . htmlspecialchars((string)$row[$key]) . '</div>';
            continue;
        }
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

/*
 * Product Settings (products/expired.php): show the Purchase Details and Product Serial /
 * Warranty switches on Add / Edit Product. Hidden by default. Edit still shows a switch for a
 * product that already uses it, so turning the option off never clears its data.
 * Stored for the company in users.product_form_options (JSON: {"purchase_details":1,"serial":1}).
 */
function product_form_options($conn, $company_id)
{
    static $cache = [];
    $company_id = (int)$company_id;
    if (isset($cache[$company_id])) return $cache[$company_id];
    if (schema_once('product_form_options_column')) {
        $column = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'product_form_options'");
        if ($column && mysqli_num_rows($column) === 0) mysqli_query($conn, 'ALTER TABLE users ADD COLUMN product_form_options TEXT NULL');
        // Once (2026-12-27, Service Center / Warranty now need Product Serial/Warranty/Service): a company
        // that already has service jobs or warranty claims gets that option Active, so it keeps its menus.
        if (function_exists('app_run_once') && app_run_once($conn, 'serial_option_for_service_users_2026_12_27')) {
            $ids = [];
            foreach (['service_jobs', 'warranty_claims'] as $table) {
                $exists = mysqli_query($conn, "SHOW TABLES LIKE '{$table}'");
                if (!$exists || mysqli_num_rows($exists) === 0) continue;
                $result = mysqli_query($conn, "SELECT DISTINCT user_id FROM {$table}");
                while ($result && ($row = mysqli_fetch_row($result))) $ids[(int)$row[0]] = (int)$row[0];
            }
            foreach ($ids as $id) {
                $current = mysqli_fetch_row(mysqli_query($conn, 'SELECT product_form_options FROM users WHERE id=' . $id . ' LIMIT 1'));
                $options = json_decode((string)($current[0] ?? ''), true);
                $options = is_array($options) ? $options : [];
                if (!empty($options['serial'])) continue;
                $options = ['purchase_details' => !empty($options['purchase_details']) ? 1 : 0, 'serial' => 1];
                $json = json_encode($options);
                $stmt = mysqli_prepare($conn, 'UPDATE users SET product_form_options=? WHERE id=?');
                mysqli_stmt_bind_param($stmt, 'si', $json, $id);
                mysqli_stmt_execute($stmt);
            }
        }
    }
    // Product Details and Sale by Model are one option (Super Admin → "Sale by Model", 2026-12-27):
    // either saved as on means both are on.
    if (schema_once('sale_by_model_column')) {
        $column = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'sale_by_model'");
        if ($column && mysqli_num_rows($column) === 0) mysqli_query($conn, 'ALTER TABLE users ADD COLUMN sale_by_model TINYINT(1) NOT NULL DEFAULT 0');
    }
    $row = $company_id > 0 ? mysqli_fetch_row(mysqli_query($conn, "SELECT product_form_options, sale_by_model FROM users WHERE id={$company_id} LIMIT 1")) : null;
    $saved = json_decode((string)($row[0] ?? ''), true);
    $saved = is_array($saved) ? $saved : [];
    return $cache[$company_id] = ['purchase_details' => !empty($saved['purchase_details']) || (int)($row[1] ?? 0) === 1, 'serial' => !empty($saved['serial']), 'location' => !empty($saved['location'])];
}

function product_form_option_enabled($conn, $company_id, $key)
{
    return !empty(product_form_options($conn, $company_id)[$key]);
}

function product_form_options_save($conn, $company_id, array $options)
{
    // Only the keys given change; the others keep their saved value (Super Admin saves one at a time).
    $current = product_form_options($conn, $company_id);
    $merged = [];
    foreach (['purchase_details', 'serial', 'location'] as $key) {
        $merged[$key] = array_key_exists($key, $options) ? (!empty($options[$key]) ? 1 : 0) : (!empty($current[$key]) ? 1 : 0);
    }
    $json = json_encode($merged);
    $company_id = (int)$company_id;
    $stmt = mysqli_prepare($conn, 'UPDATE users SET product_form_options=? WHERE id=?');
    mysqli_stmt_bind_param($stmt, 'si', $json, $company_id);
    return mysqli_stmt_execute($stmt);
}
