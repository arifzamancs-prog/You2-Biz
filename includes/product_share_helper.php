<?php

/*
 * Share List (Products): a public link to the company's product list (photo, name, code,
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
    // Short link: an 8-letter code (you2biz.com/l/Ab3dE9xQ) next to the long key, which keeps working.
    $column = mysqli_query($conn, "SHOW COLUMNS FROM product_list_shares LIKE 'short_code'");
    if ($column && mysqli_num_rows($column) === 0) {
        mysqli_query($conn, "ALTER TABLE product_list_shares ADD COLUMN short_code VARCHAR(12) NULL DEFAULT NULL, ADD UNIQUE KEY uq_product_share_short (short_code)");
    }
    // Price column on the public list: chosen when a New Link is made (hidden by default).
    $column = mysqli_query($conn, "SHOW COLUMNS FROM product_list_shares LIKE 'show_price'");
    if ($column && mysqli_num_rows($column) === 0) {
        mysqli_query($conn, "ALTER TABLE product_list_shares ADD COLUMN show_price TINYINT(1) NOT NULL DEFAULT 0");
    }
}

// Whether the company's public list shows the Sale Price column.
function product_share_shows_price($conn, $user_id)
{
    ensure_product_share_table($conn);
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT show_price FROM product_list_shares WHERE user_id=" . (int)$user_id . " LIMIT 1"));
    return (int)($row['show_price'] ?? 0) === 1;
}

function product_share_set_show_price($conn, $user_id, $show)
{
    ensure_product_share_table($conn);
    $show = $show ? 1 : 0;
    $user_id = (int)$user_id;
    mysqli_query($conn, "UPDATE product_list_shares SET show_price={$show} WHERE user_id={$user_id}");
}

// A random code of letters and digits (no look-alikes such as 0/O or 1/l/I).
function product_share_random_code($length = 8)
{
    $alphabet = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $code = '';
    for ($i = 0; $i < $length; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    return $code;
}

// The short public link of the company's list (made the first time it is asked for).
function product_share_short_url($conn, $user_id)
{
    $user_id = (int)$user_id;
    if (product_share_token($conn, $user_id) === '') return '';
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT short_code FROM product_list_shares WHERE user_id={$user_id} LIMIT 1"));
    $code = (string)($row['short_code'] ?? '');
    for ($attempt = 0; $code === '' && $attempt < 10; $attempt++) {
        $try = product_share_random_code();
        $stmt = mysqli_prepare($conn, 'UPDATE product_list_shares SET short_code=? WHERE user_id=? AND short_code IS NULL');
        mysqli_stmt_bind_param($stmt, 'si', $try, $user_id);
        try {
            if (mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) === 1) $code = $try;
        } catch (mysqli_sql_exception $e) {
            // The code is taken by another company: try another one.
        }
    }
    return $code !== '' ? app_url('l/' . $code) : product_share_url(product_share_token($conn, $user_id));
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
    // A new key also drops the short code, so the old short link stops opening as well.
    $stmt = mysqli_prepare($conn, 'INSERT INTO product_list_shares (user_id, token, created_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE token=VALUES(token), created_at=VALUES(created_at), short_code=NULL');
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
    // The long key (32 hex) or the short code (8 letters / digits).
    $short = (bool)preg_match('/\A[A-Za-z0-9]{8}\z/', $token);
    if (!$short && !preg_match('/\A[a-f0-9]{32}\z/', $token)) return 0;
    $table = mysqli_query($conn, "SHOW TABLES LIKE 'product_list_shares'");
    if (!$table || mysqli_num_rows($table) === 0) return 0;
    if ($short) {
        $column = mysqli_query($conn, "SHOW COLUMNS FROM product_list_shares LIKE 'short_code'");
        if (!$column || mysqli_num_rows($column) === 0) return 0;
    }
    $stmt = mysqli_prepare($conn, $short ? 'SELECT user_id FROM product_list_shares WHERE short_code=? LIMIT 1' : 'SELECT user_id FROM product_list_shares WHERE token=? LIMIT 1');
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
    $result = mysqli_query($conn, "SELECT p.id, p.product_name, p.sku, p.sale_price, p.photo_path, p.share_tag, c.category_name, c.category_type,
            (SELECT COALESCE(SUM(sb.remaining_quantity),0) FROM stock_batches sb WHERE sb.product_id=p.id AND sb.user_id=p.user_id) AS stock
        FROM products p
        LEFT JOIN product_categories c ON c.id=p.category_id AND c.user_id=p.user_id
        WHERE p.user_id={$user_id} AND p.status='active'{$hidden_sql}
        ORDER BY FIND_IN_SET('hot', p.share_tag) > 0 DESC, FIND_IN_SET('offer', p.share_tag) > 0 DESC, FIND_IN_SET('best', p.share_tag) > 0 DESC, FIND_IN_SET('new', p.share_tag) > 0 DESC, FIND_IN_SET('soon', p.share_tag) > 0 DESC, p.product_name ASC");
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
    // Offered ('offer'), New Arrival ('new') and Hot Sale ('hot') products lead the shared list, in that order.
    $column = mysqli_query($conn, "SHOW COLUMNS FROM products LIKE 'share_tag'");
    if ($column && mysqli_num_rows($column) === 0) {
        mysqli_query($conn, "ALTER TABLE products ADD COLUMN share_tag VARCHAR(40) NOT NULL DEFAULT ''");
    } elseif ($column && ($tag_column = mysqli_fetch_assoc($column)) && stripos((string)$tag_column['Type'], 'varchar(10)') !== false) {
        // Several tags at once ("offer,hot"): room for all four.
        mysqli_query($conn, "ALTER TABLE products MODIFY share_tag VARCHAR(40) NOT NULL DEFAULT ''");
    }
}

// The tags of a product, in list order: hot, offer, best, new, soon.
function product_share_tags($value)
{
    $tags = array_map('trim', explode(',', (string)$value));
    return array_values(array_intersect(['hot', 'offer', 'best', 'new', 'soon'], $tags));
}

/*
 * Status of an Active product on the shared list: 'active' (shown), 'hide', or one or more tags
 * shown together ("offer,hot"): 'hot' (Hot Sale), 'new' (New Arrival), 'offer' (Offered),
 * 'best' (Best Selling), 'soon' (Coming Soon); tagged products lead the list. False when there is no such Active product.
 */
function product_share_set_status($conn, $user_id, $product_id, $status)
{
    $status = (string)$status;
    $tags = product_share_tags($status);
    if (!in_array($status, ['active', 'hide'], true) && !$tags) return false;
    product_share_ensure_hidden_column($conn);
    $user_id = (int)$user_id;
    $product_id = (int)$product_id;
    $hidden = $status === 'hide' ? 1 : 0;
    $tag = $hidden ? '' : implode(',', $tags);
    $stmt = mysqli_prepare($conn, "UPDATE products SET share_hidden=?, share_tag=? WHERE id=? AND user_id=? AND status='active'");
    mysqli_stmt_bind_param($stmt, 'isii', $hidden, $tag, $product_id, $user_id);
    if (!mysqli_stmt_execute($stmt)) return false;
    $found = mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM products WHERE id={$product_id} AND user_id={$user_id} AND status='active'"));
    return (int)($found[0] ?? 0) === 1;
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


/*
 * Several links side by side: each New Link adds one more (with or without the Price column)
 * and the earlier ones keep working until Stopped. Each link is an 8-letter code
 * (you2biz.com/l/<code>). The company's first, older link is taken in as the first one.
 */
function ensure_product_share_links_table($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    ensure_product_share_table($conn);
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS product_share_links (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        code VARCHAR(12) NOT NULL,
        show_price TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        UNIQUE KEY uq_product_share_link_code (code),
        KEY idx_product_share_link_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function product_share_link_create($conn, $user_id, $show_price)
{
    ensure_product_share_links_table($conn);
    $user_id = (int)$user_id;
    $show = $show_price ? 1 : 0;
    $now = date('Y-m-d H:i:s');
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $code = product_share_random_code();
        $taken = mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM product_list_shares WHERE short_code='" . mysqli_real_escape_string($conn, $code) . "'"));
        if ((int)($taken[0] ?? 0) > 0) continue;
        $stmt = mysqli_prepare($conn, 'INSERT INTO product_share_links (user_id, code, show_price, created_at) VALUES (?,?,?,?)');
        mysqli_stmt_bind_param($stmt, 'isis', $user_id, $code, $show, $now);
        try {
            if (mysqli_stmt_execute($stmt)) return $code;
        } catch (mysqli_sql_exception $e) {
            // Code taken: try another one.
        }
    }
    return '';
}

// The company's links, oldest first: id, code, show_price, url. Makes the first one if needed.
function product_share_links($conn, $user_id)
{
    ensure_product_share_links_table($conn);
    $user_id = (int)$user_id;
    $count = (int)(mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM product_share_links WHERE user_id={$user_id}"))[0] ?? 0);
    if ($count === 0) {
        // Take the older single link in (same short code, same price choice) so it keeps working.
        $legacy = mysqli_fetch_assoc(mysqli_query($conn, "SELECT short_code, show_price FROM product_list_shares WHERE user_id={$user_id} LIMIT 1"));
        $legacy_code = (string)($legacy['short_code'] ?? '');
        if ($legacy_code !== '') {
            $show = (int)($legacy['show_price'] ?? 0) === 1 ? 1 : 0;
            $now = date('Y-m-d H:i:s');
            $stmt = mysqli_prepare($conn, 'INSERT IGNORE INTO product_share_links (user_id, code, show_price, created_at) VALUES (?,?,?,?)');
            mysqli_stmt_bind_param($stmt, 'isis', $user_id, $legacy_code, $show, $now);
            mysqli_stmt_execute($stmt);
        } else {
            product_share_link_create($conn, $user_id, false);
        }
    }
    $links = [];
    $result = mysqli_query($conn, "SELECT id, code, show_price FROM product_share_links WHERE user_id={$user_id} ORDER BY id");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $row['show_price'] = (int)$row['show_price'] === 1;
        $row['url'] = app_url('l/' . $row['code']);
        $links[] = $row;
    }
    return $links;
}

// Stop one link: it no longer opens. Stopping the older link also stops its long address.
function product_share_link_delete($conn, $user_id, $link_id)
{
    ensure_product_share_links_table($conn);
    $user_id = (int)$user_id;
    $link_id = (int)$link_id;
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT code FROM product_share_links WHERE id={$link_id} AND user_id={$user_id} LIMIT 1"));
    if (!$row) return false;
    mysqli_query($conn, "DELETE FROM product_share_links WHERE id={$link_id} AND user_id={$user_id}");
    $legacy = mysqli_fetch_assoc(mysqli_query($conn, "SELECT short_code FROM product_list_shares WHERE user_id={$user_id} LIMIT 1"));
    if ($legacy && (string)$legacy['short_code'] === (string)$row['code']) product_share_token($conn, $user_id, true);
    return true;
}

/*
 * The company and the price choice of a public link: ['user_id' => .., 'show_price' => ..] or
 * null. A link of the list above, or the older address (long key or its short code).
 */
function product_share_resolve($conn, $token)
{
    $token = (string)$token;
    if (preg_match('/\A[A-Za-z0-9]{8}\z/', $token)) {
        $table = mysqli_query($conn, "SHOW TABLES LIKE 'product_share_links'");
        if ($table && mysqli_num_rows($table) > 0) {
            $stmt = mysqli_prepare($conn, 'SELECT user_id, show_price FROM product_share_links WHERE code=? LIMIT 1');
            mysqli_stmt_bind_param($stmt, 's', $token);
            mysqli_stmt_execute($stmt);
            $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            if ($row) return ['user_id' => (int)$row['user_id'], 'show_price' => (int)$row['show_price'] === 1];
        }
    }
    $user_id = product_share_company($conn, $token);
    if ($user_id <= 0) return null;
    // An older address whose link was stopped from the list does not open.
    $table = mysqli_query($conn, "SHOW TABLES LIKE 'product_share_links'");
    if ($table && mysqli_num_rows($table) > 0) {
        $legacy = mysqli_fetch_assoc(mysqli_query($conn, "SELECT short_code FROM product_list_shares WHERE user_id={$user_id} LIMIT 1"));
        $code = (string)($legacy['short_code'] ?? '');
        $migrated = (int)(mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM product_share_links WHERE user_id={$user_id}"))[0] ?? 0) > 0;
        if ($migrated && ($code === '' || (int)(mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM product_share_links WHERE user_id={$user_id} AND code='" . mysqli_real_escape_string($conn, $code) . "'"))[0] ?? 0) === 0)) return null;
    }
    return ['user_id' => $user_id, 'show_price' => product_share_shows_price($conn, $user_id)];
}
