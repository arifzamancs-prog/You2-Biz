<?php

require_once __DIR__ . '/schema_cache_helper.php';

require_once __DIR__ . '/multi_branch_helper.php';

// Exclude the reserved stock location from restaurant branch selectors and writes.
function warehouse_branch_filter_sql()
{
    return ($_SESSION['company_type'] ?? '') === 'Restaurant & Cafe'
        ? " AND LOWER(TRIM(branch_name))<>'main warehouse'"
        : '';
}

function ensure_branches_table($conn)
{
    if(!schema_once('ensure_branches_table')) return;
    static $checked = false;

    if ($checked || !($conn instanceof mysqli)) {
        return;
    }

    $checked = true;

    mysqli_query(
        $conn,
        "CREATE TABLE IF NOT EXISTS branches (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            branch_name VARCHAR(150) NOT NULL,
            address VARCHAR(255) NULL,
            phone VARCHAR(50) NULL,
            is_head_office TINYINT(1) NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_branch_name_per_company (user_id, branch_name),
            KEY idx_branches_user_status (user_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    $brand_column = mysqli_query($conn, "SHOW COLUMNS FROM branches LIKE 'brand_id'");
    if ($brand_column && mysqli_num_rows($brand_column) === 0) {
        mysqli_query($conn, 'ALTER TABLE branches ADD COLUMN brand_id BIGINT UNSIGNED NULL AFTER user_id, ADD KEY idx_branches_brand (user_id, brand_id)');
    }

    $code_column = mysqli_query($conn, "SHOW COLUMNS FROM branches LIKE 'branch_code'");
    if ($code_column && mysqli_num_rows($code_column) === 0) {
        mysqli_query($conn, 'ALTER TABLE branches ADD COLUMN branch_code VARCHAR(50) NULL AFTER branch_name');
        mysqli_query($conn, "UPDATE branches SET branch_code=CASE WHEN is_head_office=1 THEN 'HO' WHEN LOWER(TRIM(branch_name))='main warehouse' THEN 'MWH' ELSE CONCAT('BR-',id) END WHERE branch_code IS NULL OR branch_code=''");
    }
    // Older databases may already have the column but lack its unique index.
    $code_index = mysqli_query($conn, "SHOW INDEX FROM branches WHERE Key_name='uniq_branch_code_per_company'");
    if ($code_index && mysqli_num_rows($code_index) === 0) {
        mysqli_query($conn, 'ALTER TABLE branches ADD UNIQUE KEY uniq_branch_code_per_company (user_id, branch_code)');
    }
}

function ensure_branch_brand_tables($conn)
{
    static $checked = false;
    if ($checked || !($conn instanceof mysqli)) return;
    $checked = true;
    ensure_branches_table($conn);
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS branch_brands (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        brand_name VARCHAR(150) NOT NULL,
        logo_path VARCHAR(255) NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'active',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_branch_brand_name (user_id, brand_name),
        KEY idx_branch_brands_user_status (user_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS company_branch_brand_settings (
        user_id BIGINT UNSIGNED PRIMARY KEY,
        is_enabled TINYINT(1) NOT NULL DEFAULT 0,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// Brands for branches: only Inventory & Sales and Fashion retail companies with Multi Branch
// can have them, and Super Admin turns them on per company (off by default).
function branch_brands_available($conn, $user_id)
{
    $user_id = (int)$user_id;
    if ($user_id <= 0) return false;
    require_once __DIR__ . '/project_package_helper.php';
    return in_array(project_package_company_type($conn, $user_id), ['Stock Product', 'Fashion house'], true)
        && company_multi_branch_enabled($conn, $user_id);
}

function branch_brands_enabled($conn, $user_id)
{
    if (!branch_brands_available($conn, $user_id)) return false;
    ensure_branch_brand_tables($conn);
    $stmt = mysqli_prepare($conn, 'SELECT is_enabled FROM company_branch_brand_settings WHERE user_id=? LIMIT 1');
    if (!$stmt) return false;
    $user_id = (int)$user_id;
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    return (int)($row['is_enabled'] ?? 0) === 1;
}

// Super Admin's switch (the setting only; availability is checked when it is read).
function branch_brands_set_enabled($conn, $user_id, $enabled)
{
    ensure_branch_brand_tables($conn);
    $user_id = (int)$user_id;
    $enabled = $enabled ? 1 : 0;
    $stmt = mysqli_prepare($conn, 'INSERT INTO company_branch_brand_settings (user_id, is_enabled) VALUES (?, ?) ON DUPLICATE KEY UPDATE is_enabled=VALUES(is_enabled)');
    mysqli_stmt_bind_param($stmt, 'ii', $user_id, $enabled);
    return mysqli_stmt_execute($stmt);
}

function branch_brands_setting_on($conn, $user_id)
{
    ensure_branch_brand_tables($conn);
    $row = mysqli_fetch_row(mysqli_query($conn, 'SELECT is_enabled FROM company_branch_brand_settings WHERE user_id=' . (int)$user_id . ' LIMIT 1'));
    return (int)($row[0] ?? 0) === 1;
}

/*
 * Name and logo printed on a document of this branch when brands are on and the branch has
 * a brand: ['name' => brand name, 'logo_url' => web URL or '', 'logo_file' => file path or ''].
 * null keeps the company's own name and logo (Head Office, Main Warehouse, no brand).
 */
function branch_brand_print_identity($conn, $user_id, $branch_id)
{
    $branch_id = (int)$branch_id;
    if ($branch_id <= 0 || !branch_brands_enabled($conn, $user_id)) return null;
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT bb.brand_name, bb.logo_path FROM branches b INNER JOIN branch_brands bb ON bb.id=b.brand_id AND bb.user_id=b.user_id AND bb.status='active' WHERE b.id={$branch_id} AND b.user_id=" . (int)$user_id . " LIMIT 1"));
    if (!$row || trim((string)$row['brand_name']) === '') return null;
    $logo_path = trim((string)($row['logo_path'] ?? ''));
    $logo_file = $logo_path !== '' ? dirname(__DIR__) . '/' . $logo_path : '';
    if ($logo_file !== '' && !is_file($logo_file)) $logo_file = '';
    return [
        'name' => (string)$row['brand_name'],
        'logo_url' => $logo_file !== '' && function_exists('app_path') ? app_path($logo_path) : '',
        'logo_file' => $logo_file,
    ];
}

function ensure_head_office_branch($conn, $user_id)
{
    ensure_branches_table($conn);
    $user_id = (int)$user_id;

    if ($user_id <= 0) {
        return;
    }

    $profile_stmt = mysqli_prepare($conn, 'SELECT address, phone FROM users WHERE id=? LIMIT 1');
    $profile = ['address' => '', 'phone' => ''];
    if ($profile_stmt) {
        mysqli_stmt_bind_param($profile_stmt, 'i', $user_id);
        mysqli_stmt_execute($profile_stmt);
        $profile = mysqli_fetch_assoc(mysqli_stmt_get_result($profile_stmt)) ?: $profile;
    }

    $check = mysqli_prepare($conn, 'SELECT id, address, phone FROM branches WHERE user_id=? AND is_head_office=1 LIMIT 1');
    if (!$check) {
        return;
    }

    mysqli_stmt_bind_param($check, 'i', $user_id);
    mysqli_stmt_execute($check);
    $existing = mysqli_fetch_assoc(mysqli_stmt_get_result($check));

    if (!$existing) {
        $name = 'Head Office';
        $insert = mysqli_prepare(
            $conn,
            "INSERT INTO branches (user_id, branch_name, branch_code, address, phone, is_head_office, status)
             VALUES (?, ?, 'HO', ?, ?, 1, 'active')"
        );

        if ($insert) {
            $address = trim((string)($profile['address'] ?? ''));
            $phone = trim((string)($profile['phone'] ?? ''));
            mysqli_stmt_bind_param($insert, 'isss', $user_id, $name, $address, $phone);
            mysqli_stmt_execute($insert);
        }

        mysqli_stmt_execute($check);
        $existing = mysqli_fetch_assoc(mysqli_stmt_get_result($check));
    } else {
        // One-time migration for companies that already had a profile before branches existed.
        // Later changes are kept in sync explicitly from either edit screen.
        $address = trim((string)($profile['address'] ?? ''));
        $phone = trim((string)($profile['phone'] ?? ''));
        $branch_address = trim((string)($existing['address'] ?? ''));
        $branch_phone = trim((string)($existing['phone'] ?? ''));
        if (($branch_address === '' && $address !== '') || ($branch_phone === '' && $phone !== '')) {
            $new_address = $branch_address === '' ? $address : $branch_address;
            $new_phone = $branch_phone === '' ? $phone : $branch_phone;
            $sync = mysqli_prepare($conn, 'UPDATE branches SET address=?, phone=? WHERE id=? AND user_id=?');
            if ($sync) {
                $head_office_id = (int)$existing['id'];
                mysqli_stmt_bind_param($sync, 'ssii', $new_address, $new_phone, $head_office_id, $user_id);
                mysqli_stmt_execute($sync);
            }
        }
    }

    $head_office_id = (int)($existing['id'] ?? 0);
    // Head Office always carries the fixed code HO.
    if ($head_office_id > 0) {
        mysqli_query($conn, "UPDATE branches SET branch_code='HO' WHERE id={$head_office_id} AND user_id={$user_id} AND (branch_code IS NULL OR branch_code<>'HO') AND NOT EXISTS (SELECT 1 FROM (SELECT id FROM branches WHERE user_id={$user_id} AND branch_code='HO' AND id<>{$head_office_id}) taken)");
    }
    $staff_branch_column = mysqli_query($conn, "SHOW COLUMNS FROM staff LIKE 'branch_id'");
    if ($head_office_id > 0 && $staff_branch_column && mysqli_num_rows($staff_branch_column) > 0) {
        $assign_staff = mysqli_prepare(
            $conn,
            'UPDATE staff SET branch_id=? WHERE user_id=? AND (branch_id IS NULL OR branch_id=0)'
        );
        if ($assign_staff) {
            mysqli_stmt_bind_param($assign_staff, 'ii', $head_office_id, $user_id);
            mysqli_stmt_execute($assign_staff);
        }
    }
}

function branch_name_is_reserved($branch_name)
{
    return strtolower(trim((string)$branch_name)) === 'main warehouse';
}

function branch_is_fixed_location($branch)
{
    return (int)($branch['is_head_office'] ?? 0) === 1 || branch_name_is_reserved($branch['branch_name'] ?? '');
}

/** Remove only empty legacy branches accidentally created as "Main Warehouse".
 * The warehouse is a Head Office stock location, not a customer branch. */
function remove_empty_reserved_warehouse_branches($conn, $user_id)
{
    $user_id = (int)$user_id;
    if ($user_id <= 0) return;

    $stmt = mysqli_prepare($conn, "SELECT id FROM branches WHERE user_id=? AND is_head_office=0 AND LOWER(TRIM(branch_name))='main warehouse'");
    if (!$stmt) return;
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);

    while ($row = mysqli_fetch_assoc($result)) {
        $branch_id = (int)$row['id'];
        $used = false;
        foreach (['staff', 'wallets', 'invoices', 'booking_invoices', 'expenses', 'money_ins', 'transfers', 'transactions', 'customer_payments', 'staff_ledger_entries', 'purchases', 'supplier_payments', 'stock_batches', 'stock_distributions'] as $table) {
            $table_exists = mysqli_query($conn, "SHOW TABLES LIKE '" . mysqli_real_escape_string($conn, $table) . "'");
            if (!$table_exists || mysqli_num_rows($table_exists) === 0) continue;
            $column_result = mysqli_query($conn, "SHOW COLUMNS FROM `{$table}` LIKE 'branch_id'");
            if (!$column_result || mysqli_num_rows($column_result) === 0) continue;
            $check = mysqli_prepare($conn, "SELECT 1 FROM `{$table}` WHERE user_id=? AND branch_id=? LIMIT 1");
            if (!$check) continue;
            mysqli_stmt_bind_param($check, 'ii', $user_id, $branch_id);
            mysqli_stmt_execute($check);
            if (mysqli_fetch_assoc(mysqli_stmt_get_result($check))) { $used = true; break; }
        }
        if (!$used) {
            $delete = mysqli_prepare($conn, 'DELETE FROM branches WHERE id=? AND user_id=?');
            if ($delete) { mysqli_stmt_bind_param($delete, 'ii', $branch_id, $user_id); mysqli_stmt_execute($delete); }
        }
    }
    mysqli_stmt_close($stmt);
}
