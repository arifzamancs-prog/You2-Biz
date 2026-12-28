<?php
/*
 * Live Support (Super Admin → company card → Live Support): the Super Admin asks a logged-in user
 * of a company (admin or staff) for permission; after Accept, both work on the same pages and see
 * each other's pointer and clicks; either side can end it. The client only ever sees "Live Support".
 *
 * Built to stay light with thousands of users:
 *  - an open page asks "is there a request for me?" every LS_IDLE_POLL seconds (visible tabs only)
 *    through live_support/ping.php, which uses no database and no session: one file check;
 *  - only the two people in a session talk fast (live_support/sync.php, also file only);
 *  - the database is used only to start / answer / end a session and for its record.
 * Files: storage/live/ (inbox = waiting requests, presence = who is online, s = sessions).
 * This file is loaded on every request (includes/app_guard.php): functions only, no work.
 */

if (defined('LS_LOADED')) return;
define('LS_LOADED', true);
define('LS_IDLE_POLL', 20);        // seconds between "any request for me?" checks
define('LS_REQUEST_TTL', 120);     // a request waits this long for Accept / Reject
define('LS_ONLINE_SECONDS', 90);   // a login counts as online this long after its last check
define('LS_TIMEOUT', 120);         // a side silent this long ends the session
define('LS_KEEP_DAYS', 30);        // session records

function ls_dir($sub = '')
{
    return dirname(__DIR__) . '/storage/live' . ($sub !== '' ? '/' . $sub : '');
}

// Makes storage/live and its folders (each with a 404 index.php). False when it cannot be written.
function ls_prepare()
{
    foreach (['', 'inbox', 'presence', 's'] as $sub) {
        $dir = ls_dir($sub);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return false;
        if (!is_file($dir . '/index.php')) @file_put_contents($dir . '/index.php', "<?php http_response_code(404); exit;\n");
    }
    return is_writable(ls_dir('s'));
}

// A random key made once per server (storage/live/secret.php), used to sign the page tokens.
function ls_secret()
{
    static $secret = null;
    if ($secret !== null) return $secret;
    $file = ls_dir('secret.php');
    $value = is_file($file) ? (include $file) : '';
    if (!is_string($value) || strlen($value) < 32) {
        ls_prepare();
        $value = bin2hex(random_bytes(32));
        if (!@file_put_contents($file, "<?php return '" . $value . "';\n", LOCK_EX)) {
            // The folder cannot be written: a fixed key made from the server's Super Admin settings,
            // so every page and request still agree on it.
            if (!defined('SUPER_ADMIN_PASSWORD_HASH')) @include_once __DIR__ . '/super_admin_config.php';
            $value = hash('sha256', 'live-support|' . (defined('SUPER_ADMIN_PASSWORD_HASH') ? SUPER_ADMIN_PASSWORD_HASH : '') . '|' . __DIR__);
        }
    }
    return $secret = $value;
}

function ls_sign($text)
{
    return substr(hash_hmac('sha256', (string)$text, ls_secret()), 0, 32);
}

function ls_check($text, $token)
{
    return is_string($token) && $token !== '' && hash_equals(ls_sign($text), $token);
}

function ls_inbox_file($login_id)
{
    return ls_dir('inbox') . '/' . (int)$login_id . '.json';
}

function ls_presence_file($login_id)
{
    return ls_dir('presence') . '/' . (int)$login_id;
}

// s/<id>-agent.json, s/<id>-client.json (what each side shows), .alive (last contact), -end.json
function ls_session_file($session_id, $name)
{
    return ls_dir('s') . '/' . (int)$session_id . '-' . preg_replace('/[^a-z.]/', '', $name);
}

function ls_end_reason($session_id)
{
    $file = ls_session_file($session_id, 'end.json');
    if (!is_file($file)) return '';
    $data = json_decode((string)@file_get_contents($file), true);
    return (string)($data['by'] ?? 'ended');
}

function ls_mark_end($session_id, $by)
{
    $file = ls_session_file($session_id, 'end.json');
    if (!is_file($file)) @file_put_contents($file, json_encode(['by' => $by, 't' => time()]), LOCK_EX);
}

function ls_remove_session_files($session_id)
{
    foreach (['agent.json', 'client.json', 'agent.alive', 'client.alive', 'view.json', 'agent.view', 'client.view'] as $name) @unlink(ls_session_file($session_id, $name));
    // Files Support sent for upload fields (live_support/file.php).
    foreach (glob(ls_dir('s') . '/' . (int)$session_id . '-file.*') ?: [] as $file) @unlink($file);
}

// The session this browser is in (client or agent), while it is still running.
function ls_current()
{
    $live = $_SESSION['live_support'] ?? null;
    return is_array($live) && !empty($live['id']) ? $live : null;
}

// After a page: what the Live Support agent changed (any form sent) goes in the session record.
register_shutdown_function(function () {
    try {
        if (session_status() !== PHP_SESSION_ACTIVE || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
        $live = ls_current();
        if (!$live || ($live['side'] ?? '') !== 'agent') return;
        $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        // Live Support itself, the error reporter and look-ups (search / price history ...) are not changes.
        if (preg_match('~(live_support|error_log_js|search|lookup|history|suggest|autocomplete|_check|ping)~i', $path)) return;
        $conn = $GLOBALS['conn'] ?? null;
        if (!($conn instanceof mysqli)) return;
        ls_add_event($conn, (int)$live['id'], 'agent', 'change', (string)($_SERVER['REQUEST_URI'] ?? ''));
    } catch (Throwable $e) {
        // the record must never break the page
    }
});

function ls_add_event($conn, $session_id, $side, $kind, $uri)
{
    $uri = mb_substr(preg_replace('~^' . preg_quote(rtrim((string)(function_exists('app_path') ? app_path('') : '/'), '/'), '~') . '~', '', (string)$uri), 0, 500);
    $stmt = mysqli_prepare($conn, 'INSERT INTO live_support_events (session_id, side, kind, page) VALUES (?, ?, ?, ?)');
    if (!$stmt) return;
    mysqli_stmt_bind_param($stmt, 'isss', $session_id, $side, $kind, $uri);
    mysqli_stmt_execute($stmt);
}

// Header of every page: the page opened during a session goes in the record; an ended session
// is closed (the agent goes back to Super Admin).
function ls_header_hook($conn)
{
    // Any page opened by a real login keeps it "online" for the Live Support list (once a minute).
    $login_id = (int)($_SESSION['login_user_id'] ?? 0);
    if ($login_id > 0 && (int)($_SESSION['user_id'] ?? 0) > 0 && empty($_SESSION['super_admin']) && empty($_SESSION['admin_access'])
        && time() - (int)($_SESSION['ls_seen_at'] ?? 0) >= 60) {
        $_SESSION['ls_seen_at'] = time();
        if (!@touch(ls_presence_file($login_id)) && ls_prepare()) @touch(ls_presence_file($login_id));
    }
    $live = ls_current();
    if (!$live) return;
    if (ls_end_reason($live['id']) !== '') {
        if (($live['side'] ?? '') === 'agent') {
            header('Location: ' . app_path('live_support/end.php'));
            exit;
        }
        unset($_SESSION['live_support']);
        return;
    }
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || ($live['last_page'] ?? '') === $uri || !($conn instanceof mysqli)) return;
    $_SESSION['live_support']['last_page'] = $uri;
    try {
        ls_add_event($conn, (int)$live['id'], (string)$live['side'], 'page', $uri);
    } catch (Throwable $e) {
    }
}
