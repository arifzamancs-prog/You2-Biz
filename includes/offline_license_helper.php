<?php
/*
 * Offline version — license key and expiry (step 3).
 *   PC ID   : worked out from the PC itself (machine UUID + drive C serial), shown on Admin → License
 *             of the offline copy. A copy on another PC gets another PC ID.
 *   Key     : made on live by the Super Admin (Super Admin → company Tools → Offline License) for
 *             company + PC ID + expiry date, signed with the PRIVATE key. The private key stays on the
 *             live server, outside the website (you2biz-license folder next to biz-sql-backup); the
 *             offline program carries only the PUBLIC key (includes/offline_license_public.pem), which
 *             can check a key but never make one.
 *   Checked : on every page of the offline copy (includes/auth.php): a valid signature, this company,
 *             this PC, not expired and the PC date not turned back. Otherwise only Admin → License
 *             opens. On live nothing here runs (offline mode is off there).
 * Keep a copy of the private key file: without it no new key can be made for copies already given.
 */

require_once __DIR__ . '/offline_mode_helper.php';

/* ---- Live side: the key pair ---- */

function you2biz_license_key_dir()
{
    return rtrim(str_replace('\\', '/', dirname(__DIR__, 2)), '/') . '/you2biz-license';
}

// The OpenSSL settings file PHP needs on Windows to make keys (Linux finds its own).
function you2biz_license_openssl_config()
{
    foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/openssl/openssl.cnf', 'C:/xampp/php/extras/openssl/openssl.cnf', 'C:/xampp/apache/conf/openssl.cnf'] as $file) {
        if ($file !== '' && is_file($file)) return ['config' => $file];
    }
    return [];
}

// [private key PEM, public key PEM], made once (2048-bit RSA) and kept in the key folder.
function you2biz_license_keys()
{
    $dir = you2biz_license_key_dir();
    $private_file = $dir . '/offline_license_private.pem';
    $public_file = $dir . '/offline_license_public.pem';
    if (is_file($private_file) && is_file($public_file)) return [file_get_contents($private_file), file_get_contents($public_file)];
    if (!extension_loaded('openssl')) throw new RuntimeException('The PHP OpenSSL extension is needed for license keys.');
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) throw new RuntimeException('The license key folder could not be made: ' . $dir);
    $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $key = @openssl_pkey_new($options) ?: @openssl_pkey_new($options + you2biz_license_openssl_config());
    if (!$key) throw new RuntimeException('The license key pair could not be made.');
    $private = '';
    if (!@openssl_pkey_export($key, $private) && !@openssl_pkey_export($key, $private, null, you2biz_license_openssl_config())) throw new RuntimeException('The private key could not be saved.');
    $public = (string)(openssl_pkey_get_details($key)['key'] ?? '');
    if ($public === '') throw new RuntimeException('The public key could not be read.');
    file_put_contents($private_file, $private, LOCK_EX);
    @chmod($private_file, 0600);
    file_put_contents($public_file, $public, LOCK_EX);
    @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    return [$private, $public];
}

function you2biz_license_b64($data)
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function you2biz_license_unb64($text)
{
    $text = strtr(preg_replace('/\s+/', '', (string)$text), '-_', '+/');
    return base64_decode($text . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
}

function you2biz_license_clean_pc_id($pc_id)
{
    $pc_id = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', (string)$pc_id));
    return strlen($pc_id) === 16 ? implode('-', str_split($pc_id, 4)) : '';
}

// A signed key for company + PC + expiry (Y-m-d).
function you2biz_license_make($company_id, $company_name, $pc_id, $expiry)
{
    [$private] = you2biz_license_keys();
    $payload = json_encode(['c' => (int)$company_id, 'n' => (string)$company_name, 'p' => you2biz_license_clean_pc_id($pc_id), 'e' => (string)$expiry, 'i' => date('Y-m-d')], JSON_UNESCAPED_UNICODE);
    $signature = '';
    if (!openssl_sign($payload, $signature, $private, OPENSSL_ALGO_SHA256)) throw new RuntimeException('The key could not be signed.');
    return 'Y2B1.' . you2biz_license_b64($payload) . '.' . you2biz_license_b64($signature);
}

/* ---- Offline side ---- */

// This PC's ID (XXXX-XXXX-XXXX-XXXX), from its machine UUID and drive C serial. Worked out once a
// login session (it asks Windows, which takes a moment).
function you2biz_license_pc_id()
{
    if (!empty($_SESSION['you2biz_pc_id'])) return $_SESSION['you2biz_pc_id'];
    $parts = [];
    $run = static fn($command) => function_exists('shell_exec') ? (string)@shell_exec($command) : '';
    if (stripos(PHP_OS, 'WIN') === 0) {
        if (preg_match('/[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}/i', $run('wmic csproduct get uuid 2>NUL'), $m)
            || preg_match('/[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}/i', $run('powershell -NoProfile -Command "(Get-CimInstance Win32_ComputerSystemProduct).UUID" 2>NUL'), $m)) {
            $parts[] = strtoupper($m[0]);
        }
        if (preg_match('/\b([0-9A-F]{4}-[0-9A-F]{4})\b/i', $run('vol C: 2>NUL'), $m)) $parts[] = strtoupper($m[1]);
    } else {
        foreach (['/etc/machine-id', '/var/lib/dbus/machine-id'] as $file) if (is_readable($file)) { $parts[] = trim((string)file_get_contents($file)); break; }
    }
    if (!$parts) $parts[] = strtoupper(php_uname('n'));
    $hash = strtoupper(substr(hash('sha256', 'you2biz-pc|' . implode('|', $parts)), 0, 16));
    return $_SESSION['you2biz_pc_id'] = implode('-', str_split($hash, 4));
}

function you2biz_license_public_key()
{
    $file = __DIR__ . '/offline_license_public.pem';
    return is_file($file) ? (string)file_get_contents($file) : '';
}

// The key saved in this offline copy.
function you2biz_license_saved_key($conn)
{
    $row = mysqli_fetch_row(mysqli_query($conn, "SELECT setting_value FROM system_settings WHERE setting_key='offline_license_key' LIMIT 1"));
    return trim((string)($row[0] ?? ''));
}

function you2biz_license_save_key($conn, $key)
{
    $key = trim(preg_replace('/\s+/', '', (string)$key));
    $stmt = mysqli_prepare($conn, "DELETE FROM system_settings WHERE setting_key='offline_license_key'");
    mysqli_stmt_execute($stmt);
    $stmt = mysqli_prepare($conn, "INSERT INTO system_settings (setting_key, setting_value) VALUES ('offline_license_key', ?)");
    mysqli_stmt_bind_param($stmt, 's', $key);
    return mysqli_stmt_execute($stmt);
}

/*
 * The state of a key on this PC: ['ok' => bool, 'reason' => '', 'expiry' => 'Y-m-d', 'days_left' => n,
 * 'company' => name]. $touch_date: remember today's date (to notice a PC date turned back).
 */
function you2biz_license_check($conn, $key = null, $touch_date = false)
{
    $state = ['ok' => false, 'reason' => '', 'expiry' => '', 'days_left' => 0, 'company' => ''];
    $key = $key === null ? you2biz_license_saved_key($conn) : trim(preg_replace('/\s+/', '', (string)$key));
    if ($key === '') { $state['reason'] = 'No license key yet.'; return $state; }
    $public = you2biz_license_public_key();
    if ($public === '' || !extension_loaded('openssl')) { $state['reason'] = 'This copy cannot check keys (public key or OpenSSL missing).'; return $state; }
    $parts = explode('.', $key);
    $payload = count($parts) === 3 && $parts[0] === 'Y2B1' ? you2biz_license_unb64($parts[1]) : false;
    $signature = count($parts) === 3 ? you2biz_license_unb64($parts[2]) : false;
    if ($payload === false || $signature === false || openssl_verify($payload, $signature, $public, OPENSSL_ALGO_SHA256) !== 1) { $state['reason'] = 'This license key is not valid.'; return $state; }
    $data = json_decode($payload, true);
    if (!is_array($data)) { $state['reason'] = 'This license key is not valid.'; return $state; }
    $state['expiry'] = (string)($data['e'] ?? '');
    $state['company'] = (string)($data['n'] ?? '');
    $company_id = (int)(you2biz_offline_config()['company_id'] ?? 0);
    if ($company_id > 0 && (int)($data['c'] ?? 0) !== $company_id) { $state['reason'] = 'This license key is for another company.'; return $state; }
    if (you2biz_license_clean_pc_id($data['p'] ?? '') !== you2biz_license_pc_id()) { $state['reason'] = 'This license key is for another PC.'; return $state; }

    // The PC date may not go back before the last day You2 Biz was used.
    $today = date('Y-m-d');
    $last = (string)(mysqli_fetch_row(mysqli_query($conn, "SELECT setting_value FROM system_settings WHERE setting_key='offline_last_used' LIMIT 1"))[0] ?? '');
    if ($last !== '' && $today < date('Y-m-d', strtotime($last . ' -1 day'))) { $state['reason'] = 'The PC date is wrong (before ' . date('d-m-Y', strtotime($last)) . '). Set the correct date.'; return $state; }
    if ($touch_date && $today > $last) {
        mysqli_query($conn, "DELETE FROM system_settings WHERE setting_key='offline_last_used'");
        mysqli_query($conn, "INSERT INTO system_settings (setting_key, setting_value) VALUES ('offline_last_used', '" . mysqli_real_escape_string($conn, $today) . "')");
    }
    $days = (int)floor((strtotime($state['expiry']) - strtotime($today)) / 86400);
    $state['days_left'] = $days;
    if ($state['expiry'] === '' || $days < 0) { $state['reason'] = 'The license expired on ' . ($state['expiry'] !== '' ? date('d-m-Y', strtotime($state['expiry'])) : '-') . '.'; return $state; }
    $state['ok'] = true;
    return $state;
}

// Every page of the offline copy (includes/auth.php): without a good key only Admin → License opens.
function you2biz_license_require($conn)
{
    if (!you2biz_offline_mode() || !($conn instanceof mysqli)) return;
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $dir = basename(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '')));
    if (($dir === 'offline' && $script === 'license.php') || $script === 'logout.php') return;
    $state = you2biz_license_check($conn, null, true);
    $GLOBALS['you2biz_license_state'] = $state;
    if ($state['ok']) return;
    header('Location: ' . app_path('offline/license.php'));
    exit;
}
