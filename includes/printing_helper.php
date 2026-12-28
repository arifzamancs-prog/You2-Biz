<?php

require_once __DIR__ . '/schema_cache_helper.php';

require_once __DIR__ . '/app_config.php';
require_once __DIR__ . '/print_promo_helper.php';

require_once __DIR__ . '/branding_helper.php';
require_once __DIR__ . '/branch_context_helper.php';

function printing_branch_id($conn)
{
    if(is_super_admin_user() || !company_multi_branch_enabled($conn, (int)($_SESSION['user_id'] ?? 0))) return 0;
    return (int)($GLOBALS['printing_branch_context'] ?? selected_branch_id($conn, false));
}

// Multi-branch prints: the record's branch gives the address and phone (Branch Manage);
// company name, logo, email and website always stay the admin's own (My Profile).
// Null when the company is single-branch or the record has no branch.
function printing_branch_contact($conn, $branch_id = null)
{
    $company_id = (int)($_SESSION['user_id'] ?? 0);
    if(is_super_admin_user() || $company_id <= 0 || !company_multi_branch_enabled($conn, $company_id)) return null;

    $branch_id = $branch_id === null ? printing_branch_id($conn) : (int)$branch_id;
    if($branch_id <= 0) return null;

    $stmt = mysqli_prepare($conn, 'SELECT address, phone FROM branches WHERE id=? AND user_id=? LIMIT 1');
    if(!$stmt) return null;
    mysqli_stmt_bind_param($stmt, 'ii', $branch_id, $company_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);

    return $row ? ['address' => trim((string)$row['address']), 'phone' => trim((string)$row['phone'])] : null;
}

function printing_ensure_branch_table($conn)
{
    if(!schema_once('printing_ensure_branch_table')) return true;
    static $ready = false;
    if($ready) return true;
    $ready = mysqli_query($conn, "CREATE TABLE IF NOT EXISTS branch_printing_settings (
        user_id BIGINT UNSIGNED NOT NULL,
        branch_id BIGINT UNSIGNED NOT NULL,
        settings_json LONGTEXT NOT NULL,
        PRIMARY KEY (user_id, branch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return $ready;
}

function printing_branch_settings($conn, $reset = false)
{
    static $cache = [];
    if($reset){ $cache = []; return []; }
    $branch_id = printing_branch_id($conn);
    if($branch_id <= 0) return [];
    $user_id = (int)($_SESSION['user_id'] ?? 0);
    $key = $user_id . ':' . $branch_id;
    if(!array_key_exists($key, $cache)){
        if(!printing_ensure_branch_table($conn)) return [];
        $stmt = mysqli_prepare($conn, 'SELECT s.settings_json FROM branch_printing_settings s INNER JOIN branches b ON b.id=s.branch_id AND b.user_id=s.user_id WHERE s.user_id=? AND s.branch_id=?');
        mysqli_stmt_bind_param($stmt, 'ii', $user_id, $branch_id);
        mysqli_stmt_execute($stmt);
        $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        $cache[$key] = json_decode($row['settings_json'] ?? '{}', true) ?: [];
        mysqli_stmt_close($stmt);
    }
    return $cache[$key];
}

function printing_ensure_column($conn)
{
    if(!schema_once('printing_ensure_column')) return true;
    static $checked = false;
    static $available = false;

    if($checked){
        return $available;
    }

    $checked = true;

    $result = mysqli_query(
        $conn,
        "SHOW COLUMNS FROM users LIKE 'printing_option'"
    );

    if(!$result || mysqli_num_rows($result) === 0){
        $available = mysqli_query(
            $conn,
            "ALTER TABLE users
             ADD printing_option VARCHAR(20) NOT NULL DEFAULT 'general'"
        ) ? true : false;
    }else{
        $available = true;
    }

    $width_result = mysqli_query(
        $conn,
        "SHOW COLUMNS FROM users LIKE 'printing_custom_width'"
    );

    if($available && (!$width_result || mysqli_num_rows($width_result) === 0)){
        $available = mysqli_query(
            $conn,
            "ALTER TABLE users
             ADD printing_custom_width DECIMAL(8,2) NOT NULL DEFAULT 8.27"
        ) ? true : false;
    }

    $height_result = mysqli_query(
        $conn,
        "SHOW COLUMNS FROM users LIKE 'printing_custom_height'"
    );

    if($available && (!$height_result || mysqli_num_rows($height_result) === 0)){
        $available = mysqli_query(
            $conn,
            "ALTER TABLE users
             ADD printing_custom_height DECIMAL(8,2) NOT NULL DEFAULT 11.69"
        ) ? true : false;
    }

    $top_margin_result = mysqli_query(
        $conn,
        "SHOW COLUMNS FROM users LIKE 'printing_custom_top_margin'"
    );

    if($available && (!$top_margin_result || mysqli_num_rows($top_margin_result) === 0)){
        $available = mysqli_query(
            $conn,
            "ALTER TABLE users
             ADD printing_custom_top_margin DECIMAL(8,2) NOT NULL DEFAULT 0.50"
        ) ? true : false;
    }

    $notes_result = mysqli_query(
        $conn,
        "SHOW COLUMNS FROM users LIKE 'print_invoice_notes'"
    );

    if($available && (!$notes_result || mysqli_num_rows($notes_result) === 0)){
        $available = mysqli_query(
            $conn,
            "ALTER TABLE users
             ADD print_invoice_notes VARCHAR(20) NOT NULL DEFAULT 'active'"
        ) ? true : false;
    }

    $created_by_result = mysqli_query(
        $conn,
        "SHOW COLUMNS FROM users LIKE 'print_invoice_created_by'"
    );

    if($available && (!$created_by_result || mysqli_num_rows($created_by_result) === 0)){
        $available = mysqli_query(
            $conn,
            "ALTER TABLE users
             ADD print_invoice_created_by VARCHAR(20) NOT NULL DEFAULT 'active'"
        ) ? true : false;
    }

    $company_seal_file_result = mysqli_query(
        $conn,
        "SHOW COLUMNS FROM users LIKE 'company_seal_file'"
    );

    if($available && (!$company_seal_file_result || mysqli_num_rows($company_seal_file_result) === 0)){
        $available = mysqli_query(
            $conn,
            "ALTER TABLE users
             ADD company_seal_file VARCHAR(255) NOT NULL DEFAULT ''"
        ) ? true : false;
    }

    $paid_seal_file_result = mysqli_query(
        $conn,
        "SHOW COLUMNS FROM users LIKE 'paid_seal_file'"
    );

    if($available && (!$paid_seal_file_result || mysqli_num_rows($paid_seal_file_result) === 0)){
        $available = mysqli_query(
            $conn,
            "ALTER TABLE users
             ADD paid_seal_file VARCHAR(255) NOT NULL DEFAULT ''"
        ) ? true : false;
    }

    $print_company_seal_result = mysqli_query(
        $conn,
        "SHOW COLUMNS FROM users LIKE 'print_company_seal'"
    );

    if($available && (!$print_company_seal_result || mysqli_num_rows($print_company_seal_result) === 0)){
        $available = mysqli_query(
            $conn,
            "ALTER TABLE users
             ADD print_company_seal VARCHAR(20) NOT NULL DEFAULT 'inactive'"
        ) ? true : false;
    }

    $print_paid_seal_result = mysqli_query(
        $conn,
        "SHOW COLUMNS FROM users LIKE 'print_paid_seal'"
    );

    if($available && (!$print_paid_seal_result || mysqli_num_rows($print_paid_seal_result) === 0)){
        $available = mysqli_query(
            $conn,
            "ALTER TABLE users
             ADD print_paid_seal VARCHAR(20) NOT NULL DEFAULT 'inactive'"
        ) ? true : false;
    }

    $print_company_logo_result = mysqli_query(
        $conn,
        "SHOW COLUMNS FROM users LIKE 'print_company_logo'"
    );

    if($available && (!$print_company_logo_result || mysqli_num_rows($print_company_logo_result) === 0)){
        $available = mysqli_query(
            $conn,
            "ALTER TABLE users
             ADD print_company_logo VARCHAR(20) NOT NULL DEFAULT 'inactive'"
        ) ? true : false;
    }

    $print_company_profile_result = mysqli_query(
        $conn,
        "SHOW COLUMNS FROM users LIKE 'print_company_profile'"
    );

    if($available && (!$print_company_profile_result || mysqli_num_rows($print_company_profile_result) === 0)){
        $available = mysqli_query(
            $conn,
            "ALTER TABLE users
             ADD print_company_profile VARCHAR(20) NOT NULL DEFAULT 'active'"
        ) ? true : false;
    }

    $general_top_margin_result = mysqli_query(
        $conn,
        "SHOW COLUMNS FROM users LIKE 'printing_general_top_margin'"
    );

    if($available && (!$general_top_margin_result || mysqli_num_rows($general_top_margin_result) === 0)){
        $available = mysqli_query(
            $conn,
            "ALTER TABLE users
             ADD printing_general_top_margin DECIMAL(8,2) NOT NULL DEFAULT 0.50"
        ) ? true : false;
    }

    $print_general_top_margin_result = mysqli_query(
        $conn,
        "SHOW COLUMNS FROM users LIKE 'print_general_top_margin'"
    );

    if($available && (!$print_general_top_margin_result || mysqli_num_rows($print_general_top_margin_result) === 0)){
        $available = mysqli_query(
            $conn,
            "ALTER TABLE users
             ADD print_general_top_margin VARCHAR(20) NOT NULL DEFAULT 'inactive'"
        ) ? true : false;
    }

    $print_invoice_barcode_result = mysqli_query(
        $conn,
        "SHOW COLUMNS FROM users LIKE 'print_invoice_barcode'"
    );

    if($available && (!$print_invoice_barcode_result || mysqli_num_rows($print_invoice_barcode_result) === 0)){
        $available = mysqli_query(
            $conn,
            "ALTER TABLE users
             ADD print_invoice_barcode VARCHAR(20) NOT NULL DEFAULT 'active'"
        ) ? true : false;
    }

    return $available;
}

function printing_upload_dir_path()
{
    return dirname(__DIR__) . '/uploads/printing';
}

function printing_upload_dir_url()
{
    return app_path('uploads/printing');
}

function printing_default_company_seal_filename()
{
    return 'default-company-seal.png';
}

function printing_default_paid_seal_filename()
{
    return 'default-paid-seal.png';
}

function printing_is_default_seal_filename($filename)
{
    return in_array(
        basename((string)$filename),
        [printing_default_company_seal_filename(), printing_default_paid_seal_filename()],
        true
    );
}

function ensure_printing_upload_dir()
{
    $dir = printing_upload_dir_path();

    if(!is_dir($dir)){
        return @mkdir($dir, 0777, true);
    }

    return is_writable($dir);
}

function printing_file_url($filename)
{
    $filename = basename((string)$filename);

    if($filename === ''){
        return '';
    }

    $path = printing_upload_dir_path() . '/' . $filename;

    if(!is_file($path)){
        return '';
    }

    return printing_upload_dir_url() . '/' . rawurlencode($filename);
}

function printing_upload_file($field_name, $current_filename, $prefix)
{
    if(
        !isset($_FILES[$field_name]) ||
        !is_array($_FILES[$field_name]) ||
        (int)($_FILES[$field_name]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE
    ){
        return [true, basename((string)$current_filename), false, ''];
    }

    $upload = $_FILES[$field_name];
    $error_code = (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE);

    if($error_code !== UPLOAD_ERR_OK){
        return [false, basename((string)$current_filename), false, 'Upload failed. Please try again.'];
    }

    $tmp_name = (string)($upload['tmp_name'] ?? '');

    if($tmp_name === '' || !is_uploaded_file($tmp_name)){
        return [false, basename((string)$current_filename), false, 'Uploaded file could not be verified.'];
    }

    $extension = strtolower((string)pathinfo((string)($upload['name'] ?? ''), PATHINFO_EXTENSION));
    $allowed_extensions = ['png', 'jpg', 'jpeg', 'webp'];

    if(!in_array($extension, $allowed_extensions, true)){
        return [false, basename((string)$current_filename), false, 'Please upload a PNG, JPG, JPEG, or WEBP image.'];
    }

    if(!ensure_printing_upload_dir()){
        return [false, basename((string)$current_filename), false, 'Printing upload directory is not writable.'];
    }

    $user_id = (int)($_SESSION['user_id'] ?? 0);
    $filename = $prefix . '-' . $user_id . '-' . time() . '-' . mt_rand(1000, 9999) . '.' . $extension;
    $destination = printing_upload_dir_path() . '/' . $filename;

    if(!move_uploaded_file($tmp_name, $destination)){
        return [false, basename((string)$current_filename), false, 'Uploaded file could not be saved.'];
    }

    $old_filename = basename((string)$current_filename);
    $old_path = printing_upload_dir_path() . '/' . $old_filename;

    if($old_filename !== '' && !printing_is_default_seal_filename($old_filename) && $old_filename !== $filename && is_file($old_path)){
        // Existing seals can be inherited by other branches; keep their files.
    }

    return [true, $filename, true, ''];
}

function normalize_printing_option($option)
{
    if($option === 'pos'){
        return 'pos';
    }

    if($option === 'custom'){
        return 'custom';
    }

    return 'general';
}

function normalize_printing_custom_size($width, $height)
{
    $width = (float)$width;
    $height = (float)$height;

    if($width <= 0){
        $width = 8.27;
    }

    if($height <= 0){
        $height = 11.69;
    }

    return [
        'width' => round($width, 2),
        'height' => round($height, 2),
    ];
}

function normalize_printing_custom_top_margin($top_margin)
{
    $top_margin = (float)$top_margin;

    if($top_margin < 0){
        $top_margin = 0;
    }

    return round($top_margin, 2);
}

function normalize_printing_yes_no_option($option)
{
    return $option === 'inactive' ? 'inactive' : 'active';
}

function printing_default_system_key($column)
{
    $map = [
        'printing_option' => 'default_printing_option',
        'printing_custom_width' => 'default_printing_custom_width',
        'printing_custom_height' => 'default_printing_custom_height',
        'printing_custom_top_margin' => 'default_printing_custom_top_margin',
        'print_invoice_notes' => 'default_print_invoice_notes',
        'print_invoice_created_by' => 'default_print_invoice_created_by',
        'company_seal_file' => 'default_company_seal_file',
        'paid_seal_file' => 'default_paid_seal_file',
        'print_company_seal' => 'default_print_company_seal',
        'print_paid_seal' => 'default_print_paid_seal',
        'print_company_logo' => 'default_print_company_logo',
        'print_company_profile' => 'default_print_company_profile',
        'printing_general_top_margin' => 'default_printing_general_top_margin',
        'print_general_top_margin' => 'default_print_general_top_margin',
        'print_invoice_barcode' => 'default_print_invoice_barcode',
        'pos_paper_width' => 'default_pos_paper_width',
        'pos_paper_margin' => 'default_pos_paper_margin',
    ];

    return $map[$column] ?? '';
}

function printing_default_user_value($conn, $column, $default = '')
{
    $system_key = printing_default_system_key($column);

    if($system_key === ''){
        return $default;
    }

    return system_setting($conn, $system_key, $default);
}

function printing_default_settings_payload(
    $option,
    $custom_width,
    $custom_height,
    $custom_top_margin,
    $print_invoice_notes,
    $print_invoice_created_by,
    $company_seal_file,
    $paid_seal_file,
    $print_company_seal,
    $print_paid_seal,
    $print_company_logo,
    $print_company_profile,
    $general_top_margin,
    $print_general_top_margin,
    $print_invoice_barcode
) {
    return [
        'default_printing_option' => $option,
        'default_printing_custom_width' => (string)$custom_width,
        'default_printing_custom_height' => (string)$custom_height,
        'default_printing_custom_top_margin' => (string)$custom_top_margin,
        'default_print_invoice_notes' => $print_invoice_notes,
        'default_print_invoice_created_by' => $print_invoice_created_by,
        'default_company_seal_file' => $company_seal_file,
        'default_paid_seal_file' => $paid_seal_file,
        'default_print_company_seal' => $print_company_seal,
        'default_print_paid_seal' => $print_paid_seal,
        'default_print_company_logo' => $print_company_logo,
        'default_print_company_profile' => $print_company_profile,
        'default_printing_general_top_margin' => (string)$general_top_margin,
        'default_print_general_top_margin' => $print_general_top_margin,
        'default_print_invoice_barcode' => $print_invoice_barcode,
    ];
}

function current_printing_user_value($conn, $column, $default = '')
{
    if(is_super_admin_user()){
        return $_SESSION[$column] ?? printing_default_user_value($conn, $column, $default);
    }

    if(!printing_ensure_column($conn)){
        return $default;
    }

    $branch_settings = printing_branch_settings($conn);
    if(array_key_exists($column, $branch_settings)) return $branch_settings[$column];

    $user_id = (int)($_SESSION['user_id'] ?? 0);

    if($user_id <= 0){
        return $default;
    }

    $allowed_columns = [
        'printing_option',
        'printing_custom_width',
        'printing_custom_height',
        'printing_custom_top_margin',
        'print_invoice_notes',
        'print_invoice_created_by',
        'company_seal_file',
        'paid_seal_file',
        'print_company_seal',
        'print_paid_seal',
        'print_company_logo',
        'print_company_profile',
        'printing_general_top_margin',
        'print_general_top_margin',
        'print_invoice_barcode',
        'pos_paper_width',
        'pos_paper_margin',
    ];

    if(!in_array($column, $allowed_columns, true)){
        return $default;
    }

    $stmt = mysqli_prepare(
        $conn,
        "SELECT {$column}
         FROM users
         WHERE id=?
         LIMIT 1"
    );

    if(!$stmt){
        return $default;
    }

    mysqli_stmt_bind_param($stmt, "i", $user_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    return $row[$column] ?? $default;
}

function current_printing_option($conn)
{
    return normalize_printing_option(
        current_printing_user_value($conn, 'printing_option', 'general')
    );
}

function is_pos_printing($conn)
{
    return current_printing_option($conn) === 'pos';
}

function is_custom_printing($conn)
{
    return current_printing_option($conn) === 'custom';
}

function current_printing_custom_size($conn)
{
    return normalize_printing_custom_size(
        current_printing_user_value($conn, 'printing_custom_width', 8.27),
        current_printing_user_value($conn, 'printing_custom_height', 11.69)
    );
}

function current_printing_custom_top_margin($conn)
{
    return normalize_printing_custom_top_margin(
        current_printing_user_value($conn, 'printing_custom_top_margin', 0.50)
    );
}

function current_printing_general_top_margin($conn)
{
    return normalize_printing_custom_top_margin(
        current_printing_user_value($conn, 'printing_general_top_margin', 0.50)
    );
}

function current_print_invoice_notes_option($conn)
{
    return normalize_printing_yes_no_option(
        current_printing_user_value($conn, 'print_invoice_notes', 'active')
    );
}

function current_print_invoice_created_by_option($conn)
{
    return normalize_printing_yes_no_option(
        current_printing_user_value($conn, 'print_invoice_created_by', 'active')
    );
}

function should_print_invoice_notes($conn)
{
    return current_print_invoice_notes_option($conn) === 'active';
}

function should_print_invoice_created_by($conn)
{
    return current_print_invoice_created_by_option($conn) === 'active';
}

function current_company_seal_file($conn)
{
    $filename = basename((string)current_printing_user_value(
        $conn,
        'company_seal_file',
        printing_default_company_seal_filename()
    ));

    if($filename === '' || !is_file(printing_upload_dir_path() . '/' . $filename)){
        return printing_default_company_seal_filename();
    }

    return $filename;
}

function current_paid_seal_file($conn)
{
    $filename = basename((string)current_printing_user_value(
        $conn,
        'paid_seal_file',
        printing_default_paid_seal_filename()
    ));

    if($filename === '' || !is_file(printing_upload_dir_path() . '/' . $filename)){
        return printing_default_paid_seal_filename();
    }

    return $filename;
}

function current_company_seal_url($conn)
{
    return printing_file_url(current_company_seal_file($conn));
}

function current_paid_seal_url($conn)
{
    return printing_file_url(current_paid_seal_file($conn));
}

function current_print_company_seal_option($conn)
{
    return normalize_printing_yes_no_option(
        current_printing_user_value($conn, 'print_company_seal', 'inactive')
    );
}

function current_print_paid_seal_option($conn)
{
    return normalize_printing_yes_no_option(
        current_printing_user_value($conn, 'print_paid_seal', 'inactive')
    );
}

function should_print_company_seal($conn)
{
    return current_print_company_seal_option($conn) === 'active';
}

function should_print_paid_seal($conn)
{
    return current_print_paid_seal_option($conn) === 'active';
}

function current_print_company_logo_option($conn)
{
    return normalize_printing_yes_no_option(
        current_printing_user_value($conn, 'print_company_logo', 'inactive')
    );
}

function should_print_company_logo($conn)
{
    return current_print_company_logo_option($conn) === 'active';
}

function printing_default_company_logo_url()
{
    return printing_file_url('default-company-logo.png');
}

function current_print_general_top_margin_option($conn)
{
    return normalize_printing_yes_no_option(
        current_printing_user_value($conn, 'print_general_top_margin', 'inactive')
    );
}

function should_use_general_top_margin($conn)
{
    return current_print_general_top_margin_option($conn) === 'active';
}

function current_print_company_profile_option($conn)
{
    return normalize_printing_yes_no_option(
        current_printing_user_value($conn, 'print_company_profile', 'active')
    );
}

function should_print_company_profile($conn)
{
    return current_print_company_profile_option($conn) === 'active';
}

function current_print_invoice_barcode_option($conn)
{
    return normalize_printing_yes_no_option(
        current_printing_user_value($conn, 'print_invoice_barcode', 'active')
    );
}

function should_print_invoice_barcode($conn)
{
    return current_print_invoice_barcode_option($conn) === 'active';
}

// Invoice No as a Code128 barcode, drawn by JsBarcode as soon as the markup is parsed.
function printing_invoice_barcode_html($invoice_no, $bar_width = 1.5, $bar_height = 40)
{
    $value = preg_replace('/[^\x20-\x7E]/', '', (string)$invoice_no);

    if($value === ''){
        return '';
    }

    $options = json_encode([
        'format' => 'CODE128',
        'width' => (float)$bar_width,
        'height' => (int)$bar_height,
        'margin' => 0,
        'displayValue' => false,
    ]);

    return '<svg class="invoice-barcode" style="display:block;max-width:100%;height:auto;"></svg>'
        . '<script src="' . htmlspecialchars(app_path('adminlte/plugins/jsbarcode/JsBarcode.code128.min.js')) . '"></script>'
        . '<script>(function(){'
        . 'var svg=document.querySelectorAll(".invoice-barcode");svg=svg[svg.length-1];'
        . 'try{JsBarcode(svg,' . json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ',' . $options . ');'
        // JsBarcode replaces the svg style attribute, so restore the block layout afterwards.
        . 'svg.style.display="block";svg.style.maxWidth="100%";svg.style.height="auto";}'
        . 'catch(e){svg.style.display="none";}'
        . '})();</script>';
}

// $mode: 'print' (A4 / Custom prints) or 'pos' (thermal receipt: the logo in solid black).
function current_print_company_logo_url($conn, $mode = 'print')
{
    $logo_url = branding_logo_url($conn);
    $default_logo_url = branding_default_logo_url();
    $company_default_avatar = basename((string)branding_company_default_avatar_filename($conn));
    // The admin's (company's) profile photo is the logo on every print, whichever staff or branch prints.
    $login_user_id = (int)($_SESSION['user_id'] ?? 0);
    $login_avatar = '';

    if($login_user_id > 0 && !is_super_admin_user()){
        $avatar_stmt = mysqli_prepare(
            $conn,
            "SELECT avatar
             FROM users
             WHERE id=?
             LIMIT 1"
        );

        if($avatar_stmt){
            mysqli_stmt_bind_param($avatar_stmt, "i", $login_user_id);
            mysqli_stmt_execute($avatar_stmt);
            $avatar_row = mysqli_fetch_assoc(mysqli_stmt_get_result($avatar_stmt));
            $login_avatar = basename(trim((string)($avatar_row['avatar'] ?? '')));
        }
    }elseif(is_super_admin_user()){
        $login_avatar = basename(trim((string)(defined('SUPER_ADMIN_PROFILE_AVATAR') ? SUPER_ADMIN_PROFILE_AVATAR : '')));
    }

    $use_custom_avatar_logo = $login_avatar !== '' &&
        $login_avatar !== 'default-avatar.png' &&
        $login_avatar !== $company_default_avatar;

    if($use_custom_avatar_logo){
        $logo_path = dirname(__DIR__) . '/uploads/avatars/' . $login_avatar;
        $logo_url = app_path('uploads/avatars/' . rawurlencode($login_avatar));
    }else{
        // Every company starts with the shared You2 Biz print logo. Once the
        // company changes its profile photo, the uploaded profile image is used.
        $default_company_logo_url = printing_default_company_logo_url();
        if($default_company_logo_url !== ''){
            return $default_company_logo_url;
        }

        if(trim((string)$logo_url) === ''){
            return '';
        }

        if($logo_url === $default_logo_url){
        $logo_path = dirname(__DIR__) . '/assets/you2biz-logo.png';
        }else{
            $site_logo_file = trim((string)system_setting($conn, 'site_logo_file', ''));

            if($site_logo_file === ''){
                return $logo_url;
            }

            $logo_path = branding_upload_dir_path() . '/' . basename($site_logo_file);
        }
    }

    if(!is_file($logo_path)){
        return $logo_url;
    }

    $extension = strtolower((string)pathinfo($logo_path, PATHINFO_EXTENSION));

    if(!in_array($extension, ['png', 'jpg', 'jpeg', 'webp'], true)){
        return $logo_url;
    }

    if(!ensure_printing_upload_dir()){
        return $logo_url;
    }

    $transparent_filename = 'print-logo-' . md5($logo_path . '|' . (string)@filemtime($logo_path)) . '.png';
    $transparent_path = printing_upload_dir_path() . '/' . $transparent_filename;
    $source_mtime = (int)@filemtime($logo_path);
    $target_mtime = is_file($transparent_path) ? (int)@filemtime($transparent_path) : 0;

    if(!is_file($transparent_path) || $source_mtime > $target_mtime){
        if(!branding_remove_background_from_favicon($logo_path, $transparent_path, $extension)){
            return $logo_url;
        }
    }

    if(!is_file($transparent_path)){
        return $logo_url;
    }

    // A logo made for a dark background (white / light parts on black): its background was taken
    // away above, so its light parts would vanish on white paper. The print copy makes them dark.
    $paper_path = printing_logo_paper_variant($logo_path, $extension, $transparent_path, $mode);

    return printing_upload_dir_url() . '/' . rawurlencode(basename($paper_path));
}

/*
 * Logo on paper. Only for a logo whose own background is dark (its corners): its white and grey
 * parts turn dark (white → black), coloured parts keep their colour; 'pos' (thermal receipt, one
 * colour) makes every part black. Any other logo is returned as it is. Made once, then reused.
 */
function printing_logo_paper_variant($source_path, $extension, $transparent_path, $mode)
{
    if(!function_exists('imagecreatefrompng') || !function_exists('imagecolorat')){
        return $transparent_path;
    }
    $mode = $mode === 'pos' ? 'pos' : 'print';
    $variant_path = printing_upload_dir_path() . '/print-logo-' . md5(basename($transparent_path) . '|' . $mode . '|paper-v1') . '.png';
    if(is_file($variant_path) && (int)@filemtime($variant_path) >= (int)@filemtime($transparent_path)){
        return $variant_path;
    }
    // Not a dark-background logo: a marker file keeps the answer, so the image is read only once.
    $plain_marker = $variant_path . '.plain';
    if(is_file($plain_marker) && (int)@filemtime($plain_marker) >= (int)@filemtime($transparent_path)){
        return $transparent_path;
    }

    $source = function_exists('branding_create_image_resource') ? branding_create_image_resource($source_path, $extension) : false;
    if(!$source){
        return $transparent_path;
    }
    $width = imagesx($source);
    $height = imagesy($source);
    $light = 0;
    foreach([[0, 0], [$width - 1, 0], [0, $height - 1], [$width - 1, $height - 1]] as $point){
        $rgb = imagecolorat($source, $point[0], $point[1]);
        $light += 0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF);
    }
    imagedestroy($source);
    if($light / 4 >= 90){
        @touch($plain_marker);
        return $transparent_path;
    }

    $image = @imagecreatefrompng($transparent_path);
    if(!$image){
        return $transparent_path;
    }
    imagepalettetotruecolor($image);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    $width = imagesx($image);
    $height = imagesy($image);
    for($x = 0; $x < $width; $x++){
        for($y = 0; $y < $height; $y++){
            $rgba = imagecolorat($image, $x, $y);
            $alpha = ($rgba >> 24) & 0x7F;
            if($alpha >= 127){
                continue;
            }
            $red = ($rgba >> 16) & 0xFF;
            $green = ($rgba >> 8) & 0xFF;
            $blue = $rgba & 0xFF;
            if($mode === 'pos'){
                $red = $green = $blue = 0;
            }elseif(max($red, $green, $blue) - min($red, $green, $blue) < 40){
                // White / grey: its lightness turned round (white → black).
                $red = $green = $blue = 255 - (int)round(0.299 * $red + 0.587 * $green + 0.114 * $blue);
            }else{
                continue;
            }
            imagesetpixel($image, $x, $y, imagecolorallocatealpha($image, $red, $green, $blue, $alpha));
        }
    }
    $saved = @imagepng($image, $variant_path);
    imagedestroy($image);
    return $saved ? $variant_path : $transparent_path;
}

// Company website from My Profile (empty when not set).
function company_profile_website($conn, $company_id)
{
    static $has_column = null;
    if($has_column === null){
        $column = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'website'");
        $has_column = $column && mysqli_num_rows($column) > 0;
    }
    if(!$has_column || (int)$company_id <= 0) return '';
    $row = mysqli_fetch_row(mysqli_query($conn, 'SELECT website FROM users WHERE id=' . (int)$company_id . ' LIMIT 1'));
    return trim((string)($row[0] ?? ''));
}

function printing_company_profile_data($conn)
{
    $default_profile = [
        'name' => trim((string)($_SESSION['user_name'] ?? 'Company')),
        'address' => 'None',
        'email' => 'None',
        'phone' => 'None',
    ];

    if(is_super_admin_user()){
        return [
            'name' => trim((string)(defined('SUPER_ADMIN_NAME') ? SUPER_ADMIN_NAME : ($default_profile['name'] ?: 'Super Admin'))),
            'address' => trim((string)(defined('SUPER_ADMIN_PROFILE_ADDRESS') ? SUPER_ADMIN_PROFILE_ADDRESS : 'None')),
            'email' => trim((string)(function_exists('super_admin_notify_email') ? super_admin_notify_email() : 'None')),
            'phone' => trim((string)(defined('SUPER_ADMIN_PROFILE_PHONE') ? SUPER_ADMIN_PROFILE_PHONE : 'None')),
        ];
    }

    $login_user_id = (int)($_SESSION['login_user_id'] ?? $_SESSION['user_id'] ?? 0);
    $target_user_id = $login_user_id;

    if($login_user_id > 0){
        $owner_stmt = mysqli_prepare(
            $conn,
            "SELECT
                CASE
                    WHEN owner_id IS NULL OR owner_id = 0 THEN id
                    ELSE owner_id
                END AS company_id
             FROM users
             WHERE id=?
             LIMIT 1"
        );

        if($owner_stmt){
            mysqli_stmt_bind_param($owner_stmt, "i", $login_user_id);
            mysqli_stmt_execute($owner_stmt);
            $owner_row = mysqli_fetch_assoc(mysqli_stmt_get_result($owner_stmt));

            if((int)($owner_row['company_id'] ?? 0) > 0){
                $target_user_id = (int)$owner_row['company_id'];
            }
        }
    }

    if($target_user_id <= 0){
        $target_user_id = (int)($_SESSION['user_id'] ?? 0);
    }

    if($target_user_id <= 0){
        return $default_profile;
    }

    $stmt = mysqli_prepare(
        $conn,
        "SELECT name, address, email, phone
         FROM users
         WHERE id=?
         LIMIT 1"
    );

    if(!$stmt){
        return $default_profile;
    }

    mysqli_stmt_bind_param($stmt, "i", $target_user_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    if(!$row){
        return $default_profile;
    }

    $profile = [
        'name' => trim((string)($row['name'] ?? '')),
        'address' => trim((string)($row['address'] ?? '')),
        'email' => trim((string)($row['email'] ?? '')),
        'phone' => trim((string)($row['phone'] ?? '')),
    ];

    foreach($profile as $key => $value){
        if($value === ''){
            $profile[$key] = 'None';
        }
    }
    $profile['website'] = company_profile_website($conn, $target_user_id);

    if(
        preg_match('/\.manager\.\d+@you2-wallet\.local$/', (string)$profile['email']) ||
        strcasecmp($profile['email'], 'none') === 0
    ){
        $profile['email'] = 'None';
    }

    if(
        str_starts_with((string)$profile['phone'], 'MGR') ||
        strcasecmp($profile['phone'], 'none') === 0
    ){
        $profile['phone'] = 'None';
    }

    if($profile['name'] === ''){
        $profile['name'] = $default_profile['name'];
    }

    return $profile;
}

function save_printing_option(
    $conn,
    $option,
    $custom_width = 8.27,
    $custom_height = 11.69,
    $custom_top_margin = 0.50,
    $print_invoice_notes = 'active',
    $print_invoice_created_by = 'active',
    $company_seal_file = '',
    $paid_seal_file = '',
    $print_company_seal = 'inactive',
    $print_paid_seal = 'inactive',
    $print_company_logo = 'inactive',
    $print_company_profile = 'active',
    $general_top_margin = 0.50,
    $print_general_top_margin = 'inactive',
    $print_invoice_barcode = 'active'
) 
{
    $option = normalize_printing_option($option);
    $custom_size = normalize_printing_custom_size($custom_width, $custom_height);
    $custom_top_margin = normalize_printing_custom_top_margin($custom_top_margin);
    $print_invoice_notes = normalize_printing_yes_no_option($print_invoice_notes);
    $print_invoice_created_by = normalize_printing_yes_no_option($print_invoice_created_by);
    $company_seal_file = basename((string)$company_seal_file);
    $paid_seal_file = basename((string)$paid_seal_file);
    $print_company_seal = normalize_printing_yes_no_option($print_company_seal);
    $print_paid_seal = normalize_printing_yes_no_option($print_paid_seal);
    $print_company_logo = normalize_printing_yes_no_option($print_company_logo);
    $print_company_profile = normalize_printing_yes_no_option($print_company_profile);
    $general_top_margin = normalize_printing_custom_top_margin($general_top_margin);
    $print_general_top_margin = normalize_printing_yes_no_option($print_general_top_margin);
    $print_invoice_barcode = normalize_printing_yes_no_option($print_invoice_barcode);

    if(is_super_admin_user()){
        $_SESSION['printing_option'] = $option;
        $_SESSION['printing_custom_width'] = $custom_size['width'];
        $_SESSION['printing_custom_height'] = $custom_size['height'];
        $_SESSION['printing_custom_top_margin'] = $custom_top_margin;
        $_SESSION['print_invoice_notes'] = $print_invoice_notes;
        $_SESSION['print_invoice_created_by'] = $print_invoice_created_by;
        $_SESSION['company_seal_file'] = $company_seal_file;
        $_SESSION['paid_seal_file'] = $paid_seal_file;
        $_SESSION['print_company_seal'] = $print_company_seal;
        $_SESSION['print_paid_seal'] = $print_paid_seal;
        $_SESSION['print_company_logo'] = $print_company_logo;
        $_SESSION['print_company_profile'] = $print_company_profile;
        $_SESSION['printing_general_top_margin'] = $general_top_margin;
        $_SESSION['print_general_top_margin'] = $print_general_top_margin;
        $_SESSION['print_invoice_barcode'] = $print_invoice_barcode;

        return system_settings_save_many(
            $conn,
            printing_default_settings_payload(
                $option,
                $custom_size['width'],
                $custom_size['height'],
                $custom_top_margin,
                $print_invoice_notes,
                $print_invoice_created_by,
                $company_seal_file,
                $paid_seal_file,
                $print_company_seal,
                $print_paid_seal,
                $print_company_logo,
                $print_company_profile,
                $general_top_margin,
                $print_general_top_margin,
                $print_invoice_barcode
            )
        );
    }

    if(!printing_ensure_column($conn)){
        return false;
    }

    $user_id = (int)($_SESSION['user_id'] ?? 0);

    if($user_id <= 0){
        return false;
    }

    $branch_id = printing_branch_id($conn);
    if($branch_id > 0){
        if(!printing_ensure_branch_table($conn)) return false;
        $payload = printing_default_settings_payload($option, $custom_size['width'], $custom_size['height'], $custom_top_margin, $print_invoice_notes, $print_invoice_created_by, $company_seal_file, $paid_seal_file, $print_company_seal, $print_paid_seal, $print_company_logo, $print_company_profile, $general_top_margin, $print_general_top_margin, $print_invoice_barcode);
        $settings = [];
        foreach($payload as $key => $value) $settings[substr($key, 8)] = $value;
        // Keep the branch's other saved values (POS paper size) that this form part does not send.
        $settings = array_merge(printing_branch_settings($conn), $settings);
        $json = json_encode($settings, JSON_THROW_ON_ERROR);
        $stmt = mysqli_prepare($conn, 'INSERT INTO branch_printing_settings (user_id,branch_id,settings_json) SELECT user_id,id,? FROM branches WHERE user_id=? AND id=? ON DUPLICATE KEY UPDATE settings_json=VALUES(settings_json)');
        mysqli_stmt_bind_param($stmt, 'sii', $json, $user_id, $branch_id);
        $ok = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        printing_branch_settings($conn, true);
        return $ok;
    }

    $stmt = mysqli_prepare(
        $conn,
        "UPDATE users
         SET printing_option=?,
             printing_custom_width=?,
             printing_custom_height=?,
             printing_custom_top_margin=?,
             print_invoice_notes=?,
             print_invoice_created_by=?,
             company_seal_file=?,
             paid_seal_file=?,
             print_company_seal=?,
             print_paid_seal=?,
             print_company_logo=?,
             print_company_profile=?,
             printing_general_top_margin=?,
             print_general_top_margin=?,
             print_invoice_barcode=?
         WHERE id=?"
    );

    if(!$stmt){
        return false;
    }

    mysqli_stmt_bind_param(
        $stmt,
        "sdddssssssssdssi",
        $option,
        $custom_size['width'],
        $custom_size['height'],
        $custom_top_margin,
        $print_invoice_notes,
        $print_invoice_created_by,
        $company_seal_file,
        $paid_seal_file,
        $print_company_seal,
        $print_paid_seal,
        $print_company_logo,
        $print_company_profile,
        $general_top_margin,
        $print_general_top_margin,
        $print_invoice_barcode,
        $user_id
    );

    return mysqli_stmt_execute($stmt);
}

// POS receipt paper: the roll width (58mm = 2 inch, 80mm = 3 inch) and the blank edge on each side.
// Saved per company, or per branch on multi-branch companies, like the other printing settings.
function printing_pos_ensure_columns($conn)
{
    if(!schema_once('printing_pos_ensure_columns')) return true;
    $columns = ['pos_paper_width' => 'INT NOT NULL DEFAULT 80', 'pos_paper_margin' => 'DECIMAL(4,1) NOT NULL DEFAULT 4.0'];
    foreach($columns as $column => $definition){
        $result = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE '{$column}'");
        if($result && mysqli_num_rows($result) === 0){
            mysqli_query($conn, "ALTER TABLE users ADD {$column} {$definition}");
        }
    }
    return true;
}

function normalize_pos_paper_width($width)
{
    return (int)$width === 58 ? 58 : 80;
}

function normalize_pos_paper_margin($margin)
{
    $margin = is_numeric($margin) ? (float)$margin : 4.0;
    return round(min(10, max(0, $margin)) * 2) / 2;
}

function current_pos_paper_width($conn)
{
    printing_pos_ensure_columns($conn);
    return normalize_pos_paper_width(current_printing_user_value($conn, 'pos_paper_width', 80));
}

function current_pos_paper_margin($conn)
{
    printing_pos_ensure_columns($conn);
    return normalize_pos_paper_margin(current_printing_user_value($conn, 'pos_paper_margin', 4.0));
}

// CSS lengths for POS print pages, e.g. "80mm" and "4mm".
function printing_pos_width_css($conn)
{
    return current_pos_paper_width($conn) . 'mm';
}

function printing_pos_margin_css($conn)
{
    $margin = current_pos_paper_margin($conn);
    return rtrim(rtrim(number_format($margin, 1, '.', ''), '0'), '.') . 'mm';
}

// A narrow 58mm roll gets slightly smaller text and tighter number columns so the lines still fit.
// $bump: px added to both sizes (the POS sales invoice prints one size larger).
function printing_pos_narrow_css($conn, $selector = 'body', $bump = 0)
{
    if(current_pos_paper_width($conn) !== 58) return '';
    return $selector . '{font-size:' . (10 + (int)$bump) . 'px}'
        . '.pos-items th.num,.pos-items td.num{padding-left:4px !important}'
        . 'h1{font-size:' . (13 + (int)$bump) . 'px !important}';
}

// Reports: with POS Print on, a report's Print button (posReportPrint()) prints on the POS roll;
// otherwise it is the normal A4 print. Put this in the report's $page_script.
function printing_pos_report_script($conn)
{
    $config = [
        'enabled' => is_pos_printing($conn),
        'width' => printing_pos_width_css($conn),
        'margin' => printing_pos_margin_css($conn),
        'narrow' => current_pos_paper_width($conn) === 58,
    ];
    $file = dirname(__DIR__) . '/assets/js/pos_report_print.js';
    return '<script>window.POS_REPORT=' . json_encode($config) . ';</script>'
        . '<script src="' . htmlspecialchars(app_path('assets/js/pos_report_print.js') . '?v=' . (int)@filemtime($file)) . '"></script>';
}

function save_pos_paper_settings($conn, $width, $margin)
{
    $width = normalize_pos_paper_width($width);
    $margin = normalize_pos_paper_margin($margin);

    if(is_super_admin_user()){
        $_SESSION['pos_paper_width'] = $width;
        $_SESSION['pos_paper_margin'] = $margin;
        return system_settings_save_many($conn, [
            'default_pos_paper_width' => (string)$width,
            'default_pos_paper_margin' => (string)$margin,
        ]);
    }

    $user_id = (int)($_SESSION['user_id'] ?? 0);
    if($user_id <= 0) return false;
    printing_pos_ensure_columns($conn);

    $branch_id = printing_branch_id($conn);
    if($branch_id > 0){
        if(!printing_ensure_branch_table($conn)) return false;
        $settings = array_merge(printing_branch_settings($conn), ['pos_paper_width' => $width, 'pos_paper_margin' => $margin]);
        $json = json_encode($settings, JSON_THROW_ON_ERROR);
        $stmt = mysqli_prepare($conn, 'INSERT INTO branch_printing_settings (user_id,branch_id,settings_json) SELECT user_id,id,? FROM branches WHERE user_id=? AND id=? ON DUPLICATE KEY UPDATE settings_json=VALUES(settings_json)');
        mysqli_stmt_bind_param($stmt, 'sii', $json, $user_id, $branch_id);
        $ok = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        printing_branch_settings($conn, true);
        return $ok;
    }

    $stmt = mysqli_prepare($conn, 'UPDATE users SET pos_paper_width=?, pos_paper_margin=? WHERE id=?');
    if(!$stmt) return false;
    mysqli_stmt_bind_param($stmt, 'idi', $width, $margin, $user_id);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    return $ok;
}

// Shown at the very bottom of every printed document, POS and general layouts alike.
function printing_powered_by_html()
{
    return '<div class="powered-by" style="clear:both;text-align:center;font-size:10px;color:#555;margin-top:4px;break-inside:avoid;page-break-inside:avoid;">Powered by You2technologies.com</div>';
}

// Printable area (mm) of general/custom paper. Non-custom paper uses the shorter of
// A4 and Letter, so a phone that defaults to Letter paper still fits on one page.
function printing_fit_area_mm($conn, $page_margins = true)
{
    if(is_custom_printing($conn)){
        $size = current_printing_custom_size($conn);
        $width = (float)$size['width'] * 25.4;
        $height = (float)$size['height'] * 25.4;
        $top = (float)current_printing_custom_top_margin($conn) * 25.4;
    }else{
        $width = 210;
        $height = 279.4;
        $top = should_use_general_top_margin($conn) ? (float)current_printing_general_top_margin($conn) * 25.4 : 12;
    }

    $side = $page_margins ? 12 : 0;
    $top = $page_margins ? $top : 0;

    return [
        'width' => max(10, $width - 2 * $side),
        'height' => max(10, $height - $top - $side),
    ];
}

// When a print is only slightly longer than one page, shrink it (down to $min_scale)
// so it prints on one page. Longer documents are left alone and flow onto more pages.
function printing_fit_one_page_html($selector, $area, $use_area_width = true, $min_scale = 0.85)
{
    $config = json_encode([
        'selector' => (string)$selector,
        'width' => (float)$area['width'],
        'height' => (float)$area['height'],
        'useAreaWidth' => (bool)$use_area_width,
        'minScale' => (float)$min_scale,
    ]);

    return '<style>@media print{' . $selector . '{zoom:var(--print-fit-scale,1);}}</style>'
        . '<script>(function(){'
        . 'var c=' . $config . ';'
        . 'function fit(){'
        . 'var page=document.querySelector(c.selector);if(!page){return;}'
        . 'var root=document.documentElement;root.style.removeProperty("--print-fit-scale");'
        . 'var probe=document.createElement("div");probe.style.cssText="position:absolute;visibility:hidden;width:100mm;height:1px;";'
        . 'document.body.appendChild(probe);var pxPerMm=probe.getBoundingClientRect().width/100;probe.parentNode.removeChild(probe);'
        . 'var saved=page.getAttribute("style");'
        . 'page.style.minHeight="0";page.style.margin="0";page.style.boxShadow="none";page.style.flex="none";'
        . 'if(c.useAreaWidth){page.style.width=c.width+"mm";page.style.maxWidth="none";page.style.padding="0";}'
        . 'var width=page.getBoundingClientRect().width,height=page.scrollHeight;'
        . 'if(saved===null){page.removeAttribute("style");}else{page.setAttribute("style",saved);}'
        . 'if(!width||!height){return;}'
        . 'var normal=Math.min(1,(c.width*pxPerMm)/width);'
        . 'var needed=(c.height*pxPerMm)/height;'
        . 'if(needed<normal&&needed>=normal*c.minScale){root.style.setProperty("--print-fit-scale",(Math.floor(needed*100)/100-0.01).toFixed(2));}'
        . '}'
        . 'window.addEventListener("load",fit);window.addEventListener("beforeprint",fit);'
        . '})();</script>';
}

// Company admin can hide Email / Website from invoices (My Profile switches). Both shown by default.
function company_invoice_contact_visibility($conn, $company_id)
{
    static $ready = false;
    if(!$ready){
        $ready = true;
        foreach(['show_email_on_invoice', 'show_website_on_invoice'] as $column){
            $result = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE '{$column}'");
            if($result && mysqli_num_rows($result) === 0){
                mysqli_query($conn, "ALTER TABLE users ADD COLUMN {$column} TINYINT(1) NOT NULL DEFAULT 1");
            }
        }
    }
    $visibility = ['email' => true, 'website' => true];
    if((int)$company_id <= 0) return $visibility;
    $row = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT show_email_on_invoice, show_website_on_invoice FROM users WHERE id=' . (int)$company_id . ' LIMIT 1'));
    if($row){
        $visibility['email'] = (int)$row['show_email_on_invoice'] === 1;
        $visibility['website'] = (int)$row['show_website_on_invoice'] === 1;
    }
    return $visibility;
}

// POS receipt page size: `80mm auto` is not valid in Chrome (it falls back to A4 / a long sheet),
// so the page starts at 120mm and is set to the measured height of $selector before printing.
function printing_pos_page_size_css($conn)
{
    return printing_pos_width_css($conn) . ' 120mm';
}

function printing_pos_fit_script($conn, $selector, $margin_css = null)
{
    $margin_css = $margin_css === null ? printing_pos_margin_css($conn) : (string)$margin_css;
    return '<script>(function(){function fit(){var r=document.querySelector(' . json_encode((string)$selector) . ');if(!r)return;'
        . 'var h=Math.max(65,Math.ceil(r.scrollHeight*25.4/96)+12);var s=document.getElementById("pos-print-page-size");'
        . 'if(!s){s=document.createElement("style");s.id="pos-print-page-size";document.head.appendChild(s);}'
        . 's.textContent="@page { size: "+' . json_encode(printing_pos_width_css($conn)) . '+" "+h+"mm; margin: "+' . json_encode($margin_css) . '+"; }";}'
        . 'window.addEventListener("load",fit);window.addEventListener("beforeprint",fit);})();</script>';
}
