<?php
/*
 * Daily full database backup (server cron, command line only).
 *
 * Every day at 23:55 (Bangladesh time) the whole database is saved as one gzip-ed SQL file,
 * you2biz_YYYY-MM-DD.sql.gz, and backups older than 15 days are removed. A file can be put back
 * with Tools → Full DB Import (.sql.gz is accepted there).
 *
 * Folder: see db_backup_dir() in includes/db_backup_helper.php (now /home/youwalle/biz-sql-backup).
 *
 * cPanel → Cron Jobs, every 5 minutes (minute 0-59/5, every hour, every day):
 *   /usr/local/bin/php /home/youwalle/you2biz.com/tools/db_backup_cron.php >/dev/null
 * (no "2>&1": with the Cron Email set, a failed backup is then mailed, see below)
 * The server clock may be in any timezone: the script itself waits for 23:55 Asia/Dhaka and makes
 * only one backup a day. Before that it stops at once, without touching the database.
 *
 * Options: --now (make a backup now, e.g. to test), --dir=/path (another folder), --keep=15 (days).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Failure email: cPanel mails what a cron job prints, and the command ends with ">/dev/null" (not
// "2>&1"), so only the error output (STDERR) is mailed. A good run prints nothing; every failure,
// also a crash (out of memory / time), prints its reason to STDERR, so it comes by email.
ini_set('display_errors', '0');
register_shutdown_function(function () {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        fwrite(STDERR, "You2 Biz daily database backup FAILED (" . date('Y-m-d H:i:s') . ")\nReason: PHP stopped: {$error['message']} ({$error['file']}:{$error['line']})\n");
    }
});

require_once dirname(__DIR__) . '/includes/db_backup_helper.php';

$options = getopt('', ['now', 'dir:', 'keep:']);
$force = isset($options['now']);
$keep_days = max(1, min(365, (int)($options['keep'] ?? 15)));
$now = new DateTime('now', new DateTimeZone('Asia/Dhaka'));
$dir = isset($options['dir']) ? rtrim(str_replace('\\', '/', (string)$options['dir']), '/') : db_backup_dir();
$daily_file = $dir . '/you2biz_' . $now->format('Y-m-d') . '.sql.gz';

// The time check first: nothing else runs (no database connection) until it is time.
if (!$force && ($now->format('H:i') < '23:55' || is_file($daily_file))) {
    exit(0);
}

if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
    fwrite(STDERR, "You2 Biz daily database backup FAILED (" . $now->format('Y-m-d H:i:s') . ")\nReason: the backup folder could not be made: {$dir}\n");
    exit(1);
}
// One run at a time (a slow backup and the next cron run never overlap).
$lock = @fopen($dir . '/.backup.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);
if (!$force && is_file($daily_file)) exit(0);

require_once dirname(__DIR__) . '/includes/db.php';
date_default_timezone_set('Asia/Dhaka');

$target = $force ? $dir . '/you2biz_' . $now->format('Y-m-d') . '_manual_' . $now->format('His') . '.sql.gz' : $daily_file;
$started = microtime(true);
[$ok, $info] = isset($conn) && $conn instanceof mysqli ? db_backup_write($conn, $db, $target) : [false, 'no database connection'];
if (!$ok) {
    db_backup_log($dir, 'FAILED: ' . $info);
    // Also in Super Admin → Error Log.
    if (function_exists('el_write')) el_write('fatal', 'Daily database backup failed: ' . $info, __FILE__, 0);
    fwrite(STDERR, "You2 Biz daily database backup FAILED (" . $now->format('Y-m-d H:i:s') . ")\nReason: {$info}\nFolder: {$dir}\n");
    exit(1);
}
$removed = db_backup_cleanup($dir, $keep_days);
db_backup_log($dir, sprintf('OK %s  %s, %.1f s%s', basename($target), $info, microtime(true) - $started, $removed ? ", {$removed} old removed" : ''));
exit(0);
