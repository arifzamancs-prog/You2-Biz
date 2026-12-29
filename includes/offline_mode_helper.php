<?php
/*
 * Offline version (one company's copy on its own PC, no internet needed).
 * It is on ONLY when includes/offline_config.php exists. That file comes with the offline program
 * package (Super Admin → company Tools → Offline Program) and is never on the live site, so on live
 * every check below is false and nothing changes there.
 * In the offline version:
 *   - no Super Admin login (only the company's own admin and managers);
 *   - no login OTP / email, SMS, installation report, Live Support, E-shop (all need the internet);
 *   - a backup of the whole database every day (kept 15 days) and Admin → Backup (Backup now,
 *     download to a USB stick).
 */

function you2biz_offline_mode()
{
    static $on = null;
    if ($on === null) {
        $file = __DIR__ . '/offline_config.php';
        $config = is_file($file) ? (require $file) : null;
        $on = is_array($config) && !empty($config['enabled']);
    }
    return $on;
}

// The offline copy's settings (company id, …) or [] on live.
function you2biz_offline_config()
{
    static $config = null;
    if ($config === null) {
        $file = __DIR__ . '/offline_config.php';
        $config = you2biz_offline_mode() && is_file($file) ? (array)(require $file) : [];
    }
    return $config;
}

function you2biz_offline_message()
{
    return 'Not available in the offline version (no internet).';
}

/* ---- Backup (offline only) ---- */

function you2biz_offline_backup_dir()
{
    require_once __DIR__ . '/db_backup_helper.php';
    return db_backup_dir();
}

// Backup files, newest first: [['name', 'path', 'size', 'time'], …]
function you2biz_offline_backups()
{
    $files = [];
    foreach (glob(you2biz_offline_backup_dir() . '/you2biz_*.sql.gz') ?: [] as $path) {
        $files[] = ['name' => basename($path), 'path' => $path, 'size' => (int)@filesize($path), 'time' => (int)@filemtime($path)];
    }
    usort($files, fn($a, $b) => $b['time'] <=> $a['time']);
    return $files;
}

// Makes a backup now. Returns [true, file name] or [false, why].
function you2biz_offline_backup_now($conn, $label = 'manual')
{
    require_once __DIR__ . '/db_backup_helper.php';
    $db_name = (string)(mysqli_fetch_row(mysqli_query($conn, 'SELECT DATABASE()'))[0] ?? '');
    if ($db_name === '') return [false, 'database not found'];
    $name = 'you2biz_' . date('Y-m-d_His') . '_' . preg_replace('/[^a-z]/', '', $label) . '.sql.gz';
    $dir = you2biz_offline_backup_dir();
    [$ok, $info] = db_backup_write($conn, $db_name, $dir . '/' . $name);
    if ($ok) db_backup_cleanup($dir, 15);
    return $ok ? [true, $name] : [false, $info];
}

// Once a day (the first page opened that day), after the page is sent: a backup of the day.
function you2biz_offline_daily_backup($conn)
{
    if (!you2biz_offline_mode() || !($conn instanceof mysqli)) return;
    $dir = you2biz_offline_backup_dir();
    if (glob($dir . '/you2biz_' . date('Y-m-d') . '_*.sql.gz')) return;
    $lock = $dir . '/.daily-' . date('Y-m-d');
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    if (is_file($lock) || @file_put_contents($lock, '1') === false) return;
    register_shutdown_function(static function () use ($conn, $lock) {
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        you2biz_offline_backup_now($conn, 'daily');
        @unlink($lock);
        foreach (glob(dirname($lock) . '/.daily-*') ?: [] as $old) if ($old !== $lock) @unlink($old);
    });
}
