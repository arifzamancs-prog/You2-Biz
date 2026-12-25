<?php
/*
 * Live Support: "is there a request for me?" — asked by every open (visible) page every
 * LS_IDLE_POLL seconds. No database, no session (so it never waits for the page's session lock):
 * the page carries a signed token for its login. Also keeps the login "online" for the list
 * the Super Admin chooses from.
 */
require_once __DIR__ . '/../includes/live_support_core.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$login_id = (int)($_GET['u'] ?? 0);
if ($login_id <= 0 || !ls_check('ping|' . $login_id, (string)($_GET['t'] ?? ''))) {
    http_response_code(403);
    exit('{}');
}

$presence = ls_presence_file($login_id);
$seen = @filemtime($presence);
if ($seen === false || $seen < time() - 60) {
    if (!@touch($presence) && ls_prepare()) @touch($presence);
}

$inbox = ls_inbox_file($login_id);
if (is_file($inbox) && filemtime($inbox) >= time() - LS_REQUEST_TTL) {
    $request = json_decode((string)@file_get_contents($inbox), true);
    if (is_array($request) && !empty($request['id'])) {
        exit(json_encode(['request' => (int)$request['id']]));
    }
}
echo '{}';
