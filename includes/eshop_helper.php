<?php

function ensure_eshop_table($conn)
{
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS eshop_settings (
        company_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        slug VARCHAR(64) NOT NULL,
        enabled TINYINT(1) NOT NULL DEFAULT 0,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_eshop_slug (slug)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// Custom domain: a client's own domain (clientshop.com) opens that client's shop directly.
// Set by Super Admin next to the Shop URL; one domain belongs to one shop only.
function eshop_ensure_custom_domain_column($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $table = mysqli_query($conn, "SHOW TABLES LIKE 'eshop_settings'");
        if (!$table || mysqli_num_rows($table) === 0) return;
        $column = mysqli_query($conn, "SHOW COLUMNS FROM eshop_settings LIKE 'custom_domain'");
        if ($column && mysqli_num_rows($column) === 0) {
            mysqli_query($conn, 'ALTER TABLE eshop_settings ADD COLUMN custom_domain VARCHAR(190) NULL DEFAULT NULL, ADD UNIQUE KEY uniq_eshop_custom_domain (custom_domain)');
        }
    } catch (Throwable $e) {
        // The shop keeps working on its you2biz.com address.
    }
}

// "https://www.ClientShop.com/" -> "clientshop.com"; '' for an empty value, null when it is not a domain.
function eshop_normalize_domain($value)
{
    $value = strtolower(trim((string)$value));
    if ($value === '') return '';
    $value = preg_replace('#\A[a-z][a-z0-9+.-]*://#', '', $value);
    $value = preg_replace('#[/?\#].*\z#s', '', $value);
    $value = preg_replace('#:\d+\z#', '', $value);
    $value = rtrim($value, '.');
    if (strpos($value, 'www.') === 0) $value = substr($value, 4);
    if (strlen($value) > 190 || !preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/', $value)) return null;
    return $value;
}

// The host of this request, normalized the same way ('' when unknown).
function eshop_request_host()
{
    $host = eshop_normalize_domain($_SERVER['HTTP_HOST'] ?? '');
    return is_string($host) ? $host : '';
}

// The active shop whose custom domain is this request's host, or null.
function eshop_shop_for_host($conn, $host = null)
{
    static $cache = [];
    $host = $host === null ? eshop_request_host() : (string)eshop_normalize_domain($host);
    if ($host === '' || $host === 'localhost') return null;
    if (array_key_exists($host, $cache)) return $cache[$host];
    $cache[$host] = null;
    try {
        $stmt = mysqli_prepare($conn, "SELECT e.company_id, e.slug FROM eshop_settings e JOIN users u ON u.id=e.company_id WHERE e.custom_domain=? AND e.enabled=1 AND u.status='active' LIMIT 1");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 's', $host);
            mysqli_stmt_execute($stmt);
            $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);
            if ($row && eshop_valid_slug($row['slug'])) $cache[$host] = $row;
        }
    } catch (Throwable $e) {
        // No custom_domain column yet: no shop has a custom domain.
    }
    return $cache[$host];
}

// List of every client domain linked to a shop (on or off), kept in a small file so the very first step of
// every request (app_guard.php → custom_domain_guard.php) can check it without the database.
// Super Admin → E-shop → Save rewrites it.
function eshop_custom_domain_cache_file()
{
    return dirname(__DIR__) . '/uploads/eshop_custom_domains.php';
}

function eshop_custom_domain_cache_write($conn)
{
    $domains = [];
    try {
        // A switched-off shop keeps its domain listed: the domain then shows "unavailable",
        // never the You2 Biz login page.
        $result = mysqli_query($conn, "SELECT custom_domain FROM eshop_settings WHERE custom_domain IS NOT NULL AND custom_domain<>''");
        while ($result && ($row = mysqli_fetch_row($result))) {
            $domain = eshop_normalize_domain($row[0]);
            if (is_string($domain) && $domain !== '') $domains[] = $domain;
        }
    } catch (Throwable $e) {
        return false;
    }
    $file = eshop_custom_domain_cache_file();
    $content = "<?php\n// Written by Super Admin → E-shop (eshop_custom_domain_cache_write). Do not edit.\nreturn "
        . var_export(array_values(array_unique($domains)), true) . ";\n";
    $temp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($temp, $content) === false) return false;
    if (!@rename($temp, $file)) { @unlink($temp); return false; }
    if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true);
    return true;
}

// Whether this request's host is listed as a shop's custom domain.
function eshop_custom_domain_listed()
{
    static $listed = null;
    if ($listed !== null) return $listed;
    $listed = false;
    $file = eshop_custom_domain_cache_file();
    if (!is_file($file)) return $listed;
    $domains = include $file;
    $host = eshop_request_host();
    $listed = $host !== '' && is_array($domains) && in_array($host, $domains, true);
    return $listed;
}

// The address to share for a shop: its custom domain when it has one.
function eshop_public_url($settings)
{
    $domain = (string)($settings['custom_domain'] ?? '');
    return $domain !== '' ? 'https://' . $domain : eshop_reserved_url((string)($settings['slug'] ?? ''));
}

function eshop_valid_slug($slug)
{
    return is_string($slug) && preg_match('/\A[a-z0-9][a-z0-9-]{1,62}[a-z0-9]\z/D', $slug) === 1;
}

function eshop_company_settings($conn, $company_id)
{
    // Existing pages remain usable before the optional module is provisioned.
    static $available = null;
    if($available === null){
        $result = mysqli_query($conn, "SHOW TABLES LIKE 'eshop_settings'");
        $available = $result && mysqli_num_rows($result) > 0;
    }
    if(!$available) return null;
    eshop_ensure_custom_domain_column($conn);
    $stmt = mysqli_prepare($conn, 'SELECT * FROM eshop_settings WHERE company_id=?');
    mysqli_stmt_bind_param($stmt, 'i', $company_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row;
}

// Public shop address: https://you2biz.com/<slug> (old /shop/<slug> links redirect here).
function eshop_reserved_url($slug)
{
    return app_url(rawurlencode($slug));
}

// The shop name sits at the site root, so it cannot be the name of a folder or file
// of the application (sales, travel, login…) or a common system address.
function eshop_slug_is_reserved($slug)
{
    $slug = strtolower((string)$slug);
    $system = ['shop', 'eshop', 'admin', 'api', 'app', 'www', 'mail', 'webmail', 'cpanel', 'whm', 'ftp', 'index', 'login', 'logout', 'register', 'dashboard', 'assets', 'uploads', 'static', 'cdn', 'help', 'support', 'blog', 'robots', 'sitemap', 'favicon'];
    if (in_array($slug, $system, true)) {
        return true;
    }
    $root = dirname(__DIR__);
    return is_dir($root . '/' . $slug) || is_file($root . '/' . $slug) || is_file($root . '/' . $slug . '.php');
}
