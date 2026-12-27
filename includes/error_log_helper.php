<?php
/*
 * Error Log (Super Admin → Error Log): every page records its problems so they can be found at once.
 *  - error : PHP warnings / errors (a wrong query, a missing column or function …)
 *  - fatal : the page stopped (fatal error, uncaught exception)
 *  - slow  : the page took longer than EL_SLOW_SECONDS to make
 *  - js    : a JavaScript error in the browser (sent by the page, see error_log_js.php)
 * Each line: time, type, message, file:line, page, method, company, login user, IP, load time.
 * Files: storage/logs/errors-YYYY-MM-DD.php (one JSON entry a line). They start with a PHP exit,
 * so the web server never shows them (the live server ignores .htaccess). Kept 30 days.
 * Speed (thousands of users): the same problem is written at most EL_MAX_SAME times a day and a
 * day's file stops growing at EL_MAX_BYTES; after that it is only counted in stats-YYYY-MM-DD.php
 * (a small counter file), which also gives the menu badge without reading the log.
 * Loaded first on every page (includes/app_guard.php, from includes/db.php). Nothing secret is
 * written (no POST data, no passwords).
 */

if (defined('EL_LOADED')) return;
define('EL_LOADED', true);
date_default_timezone_set('Asia/Dhaka'); // same as includes/db.php, so every entry uses local time
define('EL_SLOW_SECONDS', 3.0);
define('EL_KEEP_DAYS', 30);
define('EL_FILE_HEAD', "<?php http_response_code(404); exit; ?>\n");
define('EL_MAX_SAME', 20);               // the same problem: full entries a day (the rest only counted)
define('EL_MAX_BYTES', 5 * 1024 * 1024);  // a day's log file stops growing here
define('EL_MAX_KEYS', 3000);              // different problems counted one by one a day

function el_dir()
{
    return dirname(__DIR__) . '/storage/logs';
}

function el_file($date = null)
{
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$date) ? $date : date('Y-m-d');
    return el_dir() . '/errors-' . $date . '.php';
}

function el_stats_file($date = null)
{
    return str_replace('/errors-', '/stats-', el_file($date));
}

// The same problem = type + message + place (a slow page: its path). Used by the writer and the viewer.
function el_group_key(array $entry)
{
    $type = (string)($entry['type'] ?? '');
    $key = $type === 'slow'
        ? $type . '|' . strtok((string)($entry['url'] ?? ''), '?')
        : $type . '|' . ($entry['msg'] ?? '') . '|' . ($entry['file'] ?? '') . '|' . (int)($entry['line'] ?? 0);
    return md5($key);
}

// A day's counters: ['total' => [type => n], 'keys' => [group key => n]].
function el_stats($date = null)
{
    $raw = @file_get_contents(el_stats_file($date));
    $data = $raw ? json_decode((string)substr($raw, strlen(EL_FILE_HEAD)), true) : null;
    return is_array($data) ? $data + ['total' => [], 'keys' => []] : ['total' => [], 'keys' => []];
}

// Counts the entry; true when it should also be written in full (under both limits).
function el_count(array $entry, $log_path)
{
    $handle = @fopen(el_stats_file(), 'c+');
    if (!$handle) return true;
    $write = true;
    if (flock($handle, LOCK_EX)) {
        $raw = stream_get_contents($handle);
        $data = $raw ? json_decode((string)substr($raw, strlen(EL_FILE_HEAD)), true) : null;
        if (!is_array($data)) $data = ['total' => [], 'keys' => []];
        $type = (string)$entry['type'];
        $data['total'][$type] = (int)($data['total'][$type] ?? 0) + 1;
        $key = el_group_key($entry);
        if (isset($data['keys'][$key]) || count($data['keys'] ?? []) < EL_MAX_KEYS) {
            // A problem seen for the first time today: one more different problem of its type.
            if (!isset($data['keys'][$key])) $data['groups'][$type] = (int)($data['groups'][$type] ?? 0) + 1;
            $data['keys'][$key] = (int)($data['keys'][$key] ?? 0) + 1;
            if ($data['keys'][$key] > EL_MAX_SAME) $write = false;
        }
        if ($write && is_file($log_path) && filesize($log_path) >= EL_MAX_BYTES) $write = false;
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, EL_FILE_HEAD . json_encode($data, JSON_UNESCAPED_SLASHES));
        fflush($handle);
        flock($handle, LOCK_UN);
    }
    fclose($handle);
    return $write;
}

// Short path inside the app (no server folders in the log).
function el_short_path($file)
{
    $root = str_replace('\\', '/', dirname(__DIR__)) . '/';
    $file = str_replace('\\', '/', (string)$file);
    return strpos($file, $root) === 0 ? substr($file, strlen($root)) : $file;
}

// Writes one entry. Never throws: a logging problem must not break the page.
function el_write($type, $message, $file = '', $line = 0, array $extra = [])
{
    static $seen = [];
    try {
        $message = trim(preg_replace('/\s+/', ' ', (string)$message));
        if ($message === '') return;
        $key = $type . '|' . $message . '|' . $file . '|' . $line;
        if (isset($seen[$key])) return; // once per page load
        $seen[$key] = true;
        if (count($seen) > 50) return;  // a page full of the same kind of warning: enough

        $dir = el_dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
            @file_put_contents($dir . '/index.php', "<?php http_response_code(404); exit;\n");
        }
        $path = el_file();
        $new_day = !is_file($path);
        $uri = (string)($_SERVER['REQUEST_URI'] ?? (PHP_SAPI === 'cli' ? 'cli' : ''));
        $start = (float)($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
        $entry = [
            't' => date('Y-m-d H:i:s'),
            'type' => $type,
            // the app folder is cut from paths inside the message too (shorter, and it hides the server path)
            'msg' => mb_substr(str_replace([str_replace('/', '\\', dirname(__DIR__)) . '\\', dirname(__DIR__) . '/'], '', (string)$message), 0, 2000),
            'file' => el_short_path($file),
            'line' => (int)$line,
            'url' => mb_substr($uri, 0, 500),
            'method' => (string)($_SERVER['REQUEST_METHOD'] ?? ''),
            'company_id' => (int)($_SESSION['user_id'] ?? 0),
            'company' => mb_substr((string)($_SESSION['user_name'] ?? ''), 0, 120),
            'user' => mb_substr((string)($_SESSION['login_name'] ?? ($_SESSION['super_admin'] ?? false ? 'Super Admin' : '')), 0, 120),
            'ip' => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            'ms' => (int)round((microtime(true) - $start) * 1000),
        ] + $extra;
        $json = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) return;
        if (!el_count($entry, $path)) return; // counted only (limits above)
        clearstatcache(true, $path);
        @file_put_contents($path, ($new_day ? EL_FILE_HEAD : '') . $json . "\n", FILE_APPEND | LOCK_EX);
        if ($new_day) el_cleanup();
    } catch (Throwable $e) {
        // ignore
    }
}

// Log files older than EL_KEEP_DAYS are removed (checked once a day, with the first entry).
function el_cleanup()
{
    $limit = strtotime('-' . EL_KEEP_DAYS . ' days');
    foreach (array_merge(glob(el_dir() . '/errors-*.php') ?: [], glob(el_dir() . '/stats-*.php') ?: []) as $old) {
        if (preg_match('/(?:errors|stats)-(\d{4}-\d{2}-\d{2})\.php$/', $old, $m) && strtotime($m[1]) < $limit) @unlink($old);
    }
}

// Reads a day's entries (newest first).
function el_read($date)
{
    $path = el_file($date);
    if (!is_file($path)) return [];
    $rows = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if ($line === '' || $line[0] !== '{') continue;
        $row = json_decode($line, true);
        if (is_array($row)) $rows[] = $row;
    }
    return array_reverse($rows);
}

// Days that have a log, newest first.
function el_days()
{
    $days = [];
    foreach (glob(el_dir() . '/errors-*.php') ?: [] as $file) {
        if (preg_match('/errors-(\d{4}-\d{2}-\d{2})\.php$/', $file, $m)) $days[] = $m[1];
    }
    rsort($days);
    return $days;
}

// Today's different fatal + error problems (the red badge on the Super Admin menu; the same problem
// happening again does not raise it): the small counter file only.
function el_today_problem_count()
{
    if (!is_file(el_stats_file())) return 0;
    $stats = el_stats();
    $count = isset($stats['groups']) ? $stats['groups'] : $stats['total']; // older counter files: times
    return (int)($count['fatal'] ?? 0) + (int)($count['error'] ?? 0);
}

// "Seen" marks: how many different fatal + error problems each day had when the Super Admin last
// opened that day in Error Log. The menu badge shows only what came after that (new problems).
function el_seen_file()
{
    return el_dir() . '/seen.php';
}
function el_seen()
{
    $raw = @file_get_contents(el_seen_file());
    $data = $raw ? json_decode((string)substr($raw, strlen(EL_FILE_HEAD)), true) : null;
    return is_array($data) ? $data : [];
}
function el_seen_save(array $seen)
{
    $limit = date('Y-m-d', strtotime('-' . EL_KEEP_DAYS . ' days'));
    foreach (array_keys($seen) as $day) if ($day < $limit) unset($seen[$day]);
    if (!is_dir(el_dir())) @mkdir(el_dir(), 0775, true);
    @file_put_contents(el_seen_file(), EL_FILE_HEAD . json_encode($seen), LOCK_EX);
}
function el_day_problem_count($date)
{
    if (!is_file(el_stats_file($date))) return 0;
    $stats = el_stats($date);
    $count = isset($stats['groups']) ? $stats['groups'] : $stats['total'];
    return (int)($count['fatal'] ?? 0) + (int)($count['error'] ?? 0);
}
// Error Log was opened: every problem so far (all kept days) is seen.
function el_mark_seen($date = null)
{
    $seen = el_seen();
    $changed = false;
    foreach (glob(el_dir() . '/stats-*.php') ?: [] as $file) {
        if (!preg_match('/stats-(\d{4}-\d{2}-\d{2})\.php$/', $file, $m)) continue;
        $count = el_day_problem_count($m[1]);
        if ((int)($seen[$m[1]] ?? -1) !== $count) { $seen[$m[1]] = $count; $changed = true; }
    }
    if ($changed) el_seen_save($seen);
}
// A day's log was cleared: start counting that day again from nothing.
function el_forget_seen($date = null)
{
    $seen = el_seen();
    if ($date === null) $seen = []; else unset($seen[$date]);
    el_seen_save($seen);
}
// New problems not yet seen, over the last EL_KEEP_DAYS (30) days (the red badge on the Super Admin menu).
function el_new_problem_count()
{
    $seen = el_seen();
    $total = 0;
    // Only days that have a counter file (no file: nothing happened that day).
    foreach (glob(el_dir() . '/stats-*.php') ?: [] as $file) {
        if (!preg_match('/stats-(\d{4}-\d{2}-\d{2})\.php$/', $file, $m)) continue;
        $day = $m[1];
        if ($day < date('Y-m-d', strtotime('-' . EL_KEEP_DAYS . ' days'))) continue;
        $total += max(0, el_day_problem_count($day) - (int)($seen[$day] ?? 0));
    }
    return $total;
}

// Called by the live super_admin/error_log.php (a newer copy made outside this repo: "seen" marks
// for the red badge). Kept here so the page never stops; they do nothing until the live version of
// that feature is brought into this repo.
if (!function_exists('el_mark_seen')) {
    function el_mark_seen(...$args) { return null; }
}
if (!function_exists('el_forget_seen')) {
    function el_forget_seen(...$args) { return null; }
}

// PHP warnings and errors (not notices / deprecations; not ones silenced with @).
set_error_handler(function ($no, $str, $file, $line) {
    if (!(error_reporting() & $no)) return false;
    if (in_array($no, [E_WARNING, E_USER_WARNING, E_USER_ERROR, E_RECOVERABLE_ERROR, E_CORE_WARNING, E_COMPILE_WARNING], true)) {
        el_write('error', $str, $file, $line);
    }
    return false; // PHP goes on as before (its own message / log)
});

// The database could not be reached (the MySQL server full: "Too many connections", or down):
// instead of a broken page, a short "server busy" page that tries again by itself after a few
// seconds (a plain page view only; a form is never sent again by itself), or a JSON answer for
// AJAX. Logged once. Every other uncaught exception goes on exactly as before.
set_exception_handler(function ($e) {
    $busy = $e instanceof mysqli_sql_exception && in_array((int)$e->getCode(), [1040, 1203, 2002, 2006, 2013], true);
    if (!$busy) throw $e;
    el_write('fatal', 'Database busy / not reachable (' . $e->getCode() . '): ' . $e->getMessage(), $e->getFile(), $e->getLine());
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'Database not reachable: ' . $e->getMessage() . "\n");
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(503);
        header('Retry-After: 5');
        header('Cache-Control: no-store');
    }
    $ajax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
        || stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
    if ($ajax) {
        if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'The server is busy. Please try again in a few seconds.']);
        exit;
    }
    $get = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET';
    if (!headers_sent()) header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . ($get ? '<meta http-equiv="refresh" content="5">' : '') . '<title>Server busy</title></head>'
        . '<body style="margin:0;font-family:Arial,sans-serif;background:#f4f6f9;color:#343a40;display:flex;align-items:center;justify-content:center;min-height:100vh">'
        . '<div style="background:#fff;border-radius:10px;box-shadow:0 2px 14px rgba(0,0,0,.08);padding:28px 32px;max-width:420px;text-align:center">'
        . '<div style="font-size:40px;line-height:1">&#9203;</div><h2 style="margin:12px 0 8px;font-size:20px">The server is busy</h2>'
        . ($get ? '<p style="margin:0;color:#6c757d">Too many people at this moment. The page will try again by itself in <b>5 seconds</b>.</p>'
                : '<p style="margin:0 0 14px;color:#6c757d">Too many people at this moment, so this was <b>not saved</b>. Please wait a few seconds and send it again.</p>'
                  . '<button onclick="history.back()" style="padding:8px 18px;border:0;border-radius:6px;background:#007bff;color:#fff;cursor:pointer">Go back</button>')
        . '</div></body></html>';
    exit;
});

// End of the page: a fatal error (also an uncaught exception), or a slow page.
register_shutdown_function(function () {
    $last = error_get_last();
    if ($last && in_array($last['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        el_write('fatal', $last['message'], $last['file'], $last['line']);
    }
    if (PHP_SAPI === 'cli') return;
    $seconds = microtime(true) - (float)($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
    // Downloads, backups, imports and updates are long on purpose.
    if ($seconds >= EL_SLOW_SECONDS && !preg_match('~(export|backup|import|download|system_update|restore|error_log_js)~i', $uri)) {
        el_write('slow', 'Page took ' . number_format($seconds, 1) . ' s', '', 0);
    }
});
