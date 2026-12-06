<?php

/*
 * Partner Shop on/off for one company. Off by default; Super Admin turns it on per company,
 * and only an Inventory & Sales ('Stock Product') company can use it.
 */

require_once __DIR__ . '/project_package_helper.php';

function ensure_partner_shop_flag_column($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    $column = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'partner_shop_enabled'");
    if ($column && mysqli_num_rows($column) === 0) {
        mysqli_query($conn, "ALTER TABLE users ADD COLUMN partner_shop_enabled TINYINT(1) NOT NULL DEFAULT 0");
    }
}

function partner_shop_enabled($conn, $user_id)
{
    static $cache = [];
    $user_id = (int)$user_id;
    if ($user_id <= 0) return false;
    if (array_key_exists($user_id, $cache)) return $cache[$user_id];
    if (project_package_company_type($conn, $user_id) !== 'Stock Product') return $cache[$user_id] = false;
    ensure_partner_shop_flag_column($conn);
    $row = mysqli_fetch_row(mysqli_query($conn, "SELECT partner_shop_enabled FROM users WHERE id={$user_id} LIMIT 1"));
    return $cache[$user_id] = (int)($row[0] ?? 0) === 1;
}
