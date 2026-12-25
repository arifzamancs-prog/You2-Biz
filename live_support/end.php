<?php
/*
 * Live Support: ends the session (either side presses End, or the other side already ended it /
 * the connection was lost). The agent goes back to Super Admin; the user stays on their page.
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/live_support_helper.php';

$live = ls_current();
$is_post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$side = (($live['side'] ?? '') === 'agent' || !empty($_SESSION['admin_access']['live_support'])) ? 'agent' : 'client';
$already = $live ? ls_end_reason($live['id']) : '';

// Ending it yourself needs the page's token; following an end that already happened does not.
if ($live && $already === '' && !($is_post && hash_equals(ls_csrf(), (string)($_POST['csrf'] ?? '')))) {
    $live = null;
}

if ($live) {
    $id = (int)$live['id'];
    $by = $already !== '' ? $already : $side;
    ls_mark_end($id, $by);
    ls_schema($conn);
    ls_close_record($conn, $id, $by);
    ls_remove_session_files($id);
}

if ($side === 'agent' && !empty($_SESSION['admin_access']['live_support']) && is_array($_SESSION['super_admin_backup'] ?? null)) {
    // Back to the Super Admin session kept aside when joining.
    $backup = $_SESSION['super_admin_backup'];
    session_regenerate_id(true);
    $_SESSION = $backup;
    header('Location: ' . app_path('super_admin/live_support_log.php'));
    exit;
}

unset($_SESSION['live_support']);
if ($is_post) {
    header('Content-Type: application/json');
    exit('{"ok":1}');
}
header('Location: ' . app_path('dashboard.php'));
exit;
