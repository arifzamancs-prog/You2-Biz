<?php
/*
 * Live Support — database part (see includes/live_support_core.php for how it works).
 *  live_support_sessions : one row per request (who, when, answer, start / end, who ended)
 *  live_support_events   : pages opened by either side, and what the agent changed (forms sent)
 * Kept LS_KEEP_DAYS days. Only the Super Admin sees them (Super Admin → Live Support Log).
 */
require_once __DIR__ . '/live_support_core.php';

function ls_schema($conn)
{
    static $done = false;
    if ($done) return;
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS live_support_sessions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        company_id INT NOT NULL,
        company_name VARCHAR(190) NOT NULL DEFAULT '',
        target_user_id INT NOT NULL,
        target_name VARCHAR(190) NOT NULL DEFAULT '',
        target_role VARCHAR(20) NOT NULL DEFAULT '',
        target_branch VARCHAR(190) NOT NULL DEFAULT '',
        branch_id INT NOT NULL DEFAULT 0,
        status VARCHAR(20) NOT NULL DEFAULT 'requested',
        requested_at DATETIME NOT NULL,
        answered_at DATETIME NULL,
        ended_at DATETIME NULL,
        ended_by VARCHAR(20) NOT NULL DEFAULT '',
        agent_ip VARCHAR(64) NOT NULL DEFAULT '',
        client_ip VARCHAR(64) NOT NULL DEFAULT '',
        KEY idx_requested (requested_at),
        KEY idx_target (target_user_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS live_support_events (
        id INT AUTO_INCREMENT PRIMARY KEY,
        session_id INT NOT NULL,
        side VARCHAR(10) NOT NULL DEFAULT '',
        kind VARCHAR(10) NOT NULL DEFAULT '',
        page VARCHAR(500) NOT NULL DEFAULT '',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_session (session_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

function ls_session_row($conn, $id)
{
    $stmt = mysqli_prepare($conn, 'SELECT * FROM live_support_sessions WHERE id=? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    return mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: null;
}

// Records older than LS_KEEP_DAYS, and leftover files, are removed (when the log is opened).
function ls_cleanup($conn)
{
    $days = (int)LS_KEEP_DAYS;
    mysqli_query($conn, "DELETE e FROM live_support_events e JOIN live_support_sessions s ON s.id=e.session_id WHERE s.requested_at < DATE_SUB(NOW(), INTERVAL {$days} DAY)");
    mysqli_query($conn, "DELETE FROM live_support_sessions WHERE requested_at < DATE_SUB(NOW(), INTERVAL {$days} DAY)");
    // A running session whose two sides are both gone is closed here.
    $stale = mysqli_query($conn, "SELECT id FROM live_support_sessions WHERE status='active' AND answered_at < DATE_SUB(NOW(), INTERVAL " . (int)LS_TIMEOUT . " SECOND)");
    while ($stale && ($row = mysqli_fetch_assoc($stale))) {
        $id = (int)$row['id'];
        $last = max((int)@filemtime(ls_session_file($id, 'agent.alive')), (int)@filemtime(ls_session_file($id, 'client.alive')));
        if (ls_end_reason($id) !== '' || $last < time() - LS_TIMEOUT) {
            ls_mark_end($id, 'timeout');
            ls_close_record($conn, $id, ls_end_reason($id));
            ls_remove_session_files($id);
        }
    }
    foreach (glob(ls_dir('s') . '/*-end.json') ?: [] as $file) {
        if (filemtime($file) < time() - 86400) @unlink($file);
    }
    foreach (glob(ls_dir('inbox') . '/*.json') ?: [] as $file) {
        if (filemtime($file) < time() - LS_REQUEST_TTL) @unlink($file);
    }
}

function ls_close_record($conn, $id, $by)
{
    $stmt = mysqli_prepare($conn, "UPDATE live_support_sessions SET status='ended', ended_at=NOW(), ended_by=? WHERE id=? AND status='active'");
    mysqli_stmt_bind_param($stmt, 'si', $by, $id);
    mysqli_stmt_execute($stmt);
}

// What a page needs to run its side of a session.
function ls_session_cfg(array $live)
{
    $id = (int)$live['id'];
    $side = ($live['side'] ?? '') === 'agent' ? 'agent' : 'client';
    return [
        'id' => $id,
        'side' => $side,
        't' => ls_sign('sync|' . $id . '|' . $side),
        // The client only ever sees "Live Support"; the agent sees whom they are helping.
        'other' => $side === 'agent' ? (string)($live['target_name'] ?? 'User') : 'Live Support',
        'company' => $side === 'agent' ? (string)($live['company_name'] ?? '') : '',
        // The branch this page works in (0 = All Branches, -1 = the login's own fixed branch): the
        // agent always follows the user's branch, so both see the same stock and figures.
        'br' => array_key_exists('selected_branch_id', $_SESSION) ? max(0, (int)$_SESSION['selected_branch_id']) : -1,
    ];
}

function ls_csrf()
{
    if (empty($_SESSION['ls_csrf'])) $_SESSION['ls_csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['ls_csrf'];
}

// Footer of every page: the small Live Support script (request check, or the running session).
function ls_footer_script()
{
    if (session_status() !== PHP_SESSION_ACTIVE || !function_exists('app_path')) return '';
    $live = ls_current();
    if ($live && ls_end_reason($live['id']) !== '') $live = null;
    $is_super_admin = !empty($_SESSION['super_admin']) || ($_SESSION['user_role'] ?? '') === 'super_admin';
    $login_id = (int)($_SESSION['login_user_id'] ?? 0);
    $cfg = ['base' => app_path('live_support/'), 'csrf' => ls_csrf()];
    // A real login (not the Super Admin, not Admin Access) can receive a request.
    if (!$is_super_admin && empty($_SESSION['admin_access']) && $login_id > 0 && (int)($_SESSION['user_id'] ?? 0) > 0) {
        $cfg['idle'] = ['u' => $login_id, 't' => ls_sign('ping|' . $login_id), 'every' => LS_IDLE_POLL];
    }
    if ($live) $cfg['session'] = ls_session_cfg($live);
    if (empty($cfg['idle']) && empty($cfg['session'])) return '';
    $js = dirname(__DIR__) . '/assets/js/live_support.js';
    $src = app_path('assets/js/live_support.js') . '?v=' . (int)@filemtime($js);
    return '<script>window.LS_CFG=' . json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ';</script>'
        . '<script src="' . htmlspecialchars($src, ENT_QUOTES) . '" defer></script>';
}
