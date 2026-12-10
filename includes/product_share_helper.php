<?php

/*
 * Share List (Products): a public link to the company's product list (photo, name, code, price,
 * stock) that a customer opens without a login. The link carries a random 32-character key,
 * one per company; New Link makes a new key and the old link stops opening.
 */

require_once __DIR__ . '/app_config.php';
require_once __DIR__ . '/partner_shop_flag_helper.php';

// Runs before any transaction (CREATE TABLE would commit it).
function ensure_product_share_table($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS product_list_shares (
        user_id INT NOT NULL PRIMARY KEY,
        token CHAR(32) NOT NULL,
        created_at DATETIME NOT NULL,
        UNIQUE KEY uq_product_share_token (token)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function product_share_token($conn, $user_id, $renew = false)
{
    ensure_product_share_table($conn);
    $user_id = (int)$user_id;
    if ($user_id <= 0) return '';
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT token FROM product_list_shares WHERE user_id={$user_id} LIMIT 1"));
    $token = (string)($row['token'] ?? '');
    if (!$renew && preg_match('/\A[a-f0-9]{32}\z/', $token)) return $token;
    $token = bin2hex(random_bytes(16));
    $now = date('Y-m-d H:i:s');
    $stmt = mysqli_prepare($conn, 'INSERT INTO product_list_shares (user_id, token, created_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE token=VALUES(token), created_at=VALUES(created_at)');
    mysqli_stmt_bind_param($stmt, 'iss', $user_id, $token, $now);
    return mysqli_stmt_execute($stmt) ? $token : '';
}

function product_share_url($token)
{
    return app_url('products/share_list.php?t=' . rawurlencode((string)$token));
}

// The company a public link belongs to; 0 for an unknown or stopped link.
function product_share_company($conn, $token)
{
    $token = (string)$token;
    if (!preg_match('/\A[a-f0-9]{32}\z/', $token)) return 0;
    $table = mysqli_query($conn, "SHOW TABLES LIKE 'product_list_shares'");
    if (!$table || mysqli_num_rows($table) === 0) return 0;
    $stmt = mysqli_prepare($conn, 'SELECT user_id FROM product_list_shares WHERE token=? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 's', $token);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    return (int)($row['user_id'] ?? 0);
}

/*
 * Active products for the public list: id, name, code, sale price, photo, category, and the
 * stock of all branches together (null for products that keep no stock), with each variant's.
 */
function product_share_rows($conn, $user_id)
{
    $user_id = (int)$user_id;
    $rows = [];
    product_share_ensure_hidden_column($conn);
    $hidden_sql = product_share_hide_enabled($conn, $user_id) ? ' AND p.share_hidden=0' : '';
    $result = mysqli_query($conn, "SELECT p.id, p.product_name, p.sku, p.sale_price, p.photo_path, c.category_name, c.category_type,
            (SELECT COALESCE(SUM(sb.remaining_quantity),0) FROM stock_batches sb WHERE sb.product_id=p.id AND sb.user_id=p.user_id) AS stock
        FROM products p
        LEFT JOIN product_categories c ON c.id=p.category_id AND c.user_id=p.user_id
        WHERE p.user_id={$user_id} AND p.status='active'{$hidden_sql}
        ORDER BY p.product_name ASC");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $row['tracks_stock'] = ($row['category_type'] ?? '') !== 'non_stock';
        $row['variants'] = [];
        $rows[(int)$row['id']] = $row;
    }
    if ($rows) {
        $ids = implode(',', array_keys($rows));
        $result = mysqli_query($conn, "SELECT product_id, variant_name, COALESCE(SUM(remaining_quantity),0) AS qty FROM stock_batches WHERE user_id={$user_id} AND product_id IN ({$ids}) AND variant_name<>'' GROUP BY product_id, variant_name ORDER BY variant_name");
        while ($result && ($row = mysqli_fetch_assoc($result))) {
            $rows[(int)$row['product_id']]['variants'][$row['variant_name']] = (float)$row['qty'];
        }
    }
    return array_values($rows);
}

/*
 * Hide a product from the public list (Products → Status, Partner Shop companies only): the
 * product stays Active everywhere in the app; only the shared Product List leaves it out.
 * With Partner Shop off, every Active product is listed again.
 */
function product_share_ensure_hidden_column($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    $column = mysqli_query($conn, "SHOW COLUMNS FROM products LIKE 'share_hidden'");
    if ($column && mysqli_num_rows($column) === 0) {
        mysqli_query($conn, "ALTER TABLE products ADD COLUMN share_hidden TINYINT(1) NOT NULL DEFAULT 0");
    }
}

function product_share_hide_enabled($conn, $user_id)
{
    return partner_shop_enabled($conn, (int)$user_id);
}

// Hides (true) or shows (false) one Active product of the company; false when there is none.
function product_share_set_hidden($conn, $user_id, $product_id, $hidden)
{
    product_share_ensure_hidden_column($conn);
    $hidden = $hidden ? 1 : 0;
    $user_id = (int)$user_id;
    $product_id = (int)$product_id;
    $stmt = mysqli_prepare($conn, "SELECT id FROM products WHERE id=? AND user_id=? AND status='active' LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'ii', $product_id, $user_id);
    mysqli_stmt_execute($stmt);
    $found = mysqli_fetch_row(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$found) return false;
    $stmt = mysqli_prepare($conn, 'UPDATE products SET share_hidden=? WHERE id=? AND user_id=?');
    mysqli_stmt_bind_param($stmt, 'iii', $hidden, $product_id, $user_id);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    return $ok;
}
