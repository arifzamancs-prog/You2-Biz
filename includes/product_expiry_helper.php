<?php

require_once __DIR__ . '/schema_cache_helper.php';

require_once __DIR__ . '/company_settings_helper.php';

function ensure_product_expiry_column($conn)
{
    if(!schema_once('ensure_product_expiry_column')) return;
    $result = mysqli_query($conn, "SHOW COLUMNS FROM products LIKE 'expired_on'");

    if($result && mysqli_num_rows($result) === 0){
        mysqli_query(
            $conn,
            "ALTER TABLE products
             ADD COLUMN expired_on DATE NULL AFTER sale_price"
        );
    }
}

function ensure_product_management_columns($conn)
{
    if(!schema_once('ensure_product_management_columns')) return;
    ensure_product_expiry_column($conn);

    $result = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'product_expiry_option'");
    $column = $result ? mysqli_fetch_assoc($result) : null;

    // New companies start with the expiry option Inactive; companies that already exist keep their saved choice.
    if($result && !$column){
        mysqli_query(
            $conn,
            "ALTER TABLE users
             ADD COLUMN product_expiry_option VARCHAR(20) NOT NULL DEFAULT 'inactive'"
        );
    }elseif($column && ($column['Default'] ?? '') !== 'inactive'){
        mysqli_query(
            $conn,
            "ALTER TABLE users
             ALTER COLUMN product_expiry_option SET DEFAULT 'inactive'"
        );
    }
}

function normalize_product_expiry_option($option)
{
    return $option === 'active' ? 'active' : 'inactive';
}

function current_product_expiry_option($conn)
{
    if(is_super_admin_user()){
        return normalize_product_expiry_option(
            $_SESSION['product_expiry_option'] ?? 'inactive'
        );
    }

    ensure_product_management_columns($conn);
    ensure_company_setting_columns($conn);

    $user_id = (int)($_SESSION['user_id'] ?? 0);

    if($user_id <= 0){
        return 'inactive';
    }

    $stmt = mysqli_prepare(
        $conn,
        "SELECT product_expiry_option,company_type
         FROM users
         WHERE id=?
         LIMIT 1"
    );

    if(!$stmt){
        return 'inactive';
    }

    mysqli_stmt_bind_param($stmt, "i", $user_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    if(normalize_company_type($row['company_type'] ?? 'Housing') === 'Fashion house'){
        return 'inactive';
    }

    return normalize_product_expiry_option($row['product_expiry_option'] ?? 'inactive');
}

// Product Settings (Products menu) is there for every company with products except Fashion Retail,
// whose products have no expiry.
function product_settings_available($conn)
{
    if(is_super_admin_user()) return true;
    $user_id = (int)($_SESSION['user_id'] ?? 0);
    if($user_id <= 0) return false;
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT company_type FROM users WHERE id={$user_id} LIMIT 1"));
    return normalize_company_type($row['company_type'] ?? 'Housing') !== 'Fashion house';
}

function is_product_expiry_enabled($conn)
{
    // Read once per request (the sidebar, the menu settings and the page all ask).
    static $cache = [];
    $key = is_super_admin_user() ? 'sa' : (int)($_SESSION['user_id'] ?? 0);
    if(!array_key_exists($key, $cache)) $cache[$key] = current_product_expiry_option($conn) === 'active';
    return $cache[$key];
}

function save_product_expiry_option($conn, $option)
{
    $option = normalize_product_expiry_option($option);

    if(is_super_admin_user()){
        $_SESSION['product_expiry_option'] = $option;
        return true;
    }

    ensure_product_management_columns($conn);

    $user_id = (int)($_SESSION['user_id'] ?? 0);

    if($user_id <= 0){
        return false;
    }

    $stmt = mysqli_prepare(
        $conn,
        "UPDATE users
         SET product_expiry_option=?
         WHERE id=?"
    );

    if(!$stmt){
        return false;
    }

    mysqli_stmt_bind_param($stmt, "si", $option, $user_id);

    return mysqli_stmt_execute($stmt);
}
