<?php
/*
 * Live Support: the user answers a request (Accept / Reject). Only the login the request was
 * sent to, inside its own company, while the request is fresh.
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/live_support_helper.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function ls_reply(array $data)
{
    exit(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !hash_equals(ls_csrf(), (string)($_POST['csrf'] ?? ''))) {
    ls_reply(['error' => 'This page expired. Reload the page and try again.']);
}
ls_schema($conn);

$id = (int)($_POST['id'] ?? 0);
$answer = ($_POST['answer'] ?? '') === 'accept' ? 'accept' : 'reject';
$login_id = (int)($_SESSION['login_user_id'] ?? 0);
$company_id = (int)($_SESSION['user_id'] ?? 0);
$row = ls_session_row($conn, $id);

if (!$row || (int)$row['target_user_id'] !== $login_id || (int)$row['company_id'] !== $company_id) {
    ls_reply(['error' => 'This request is not for you.']);
}
if ($row['status'] !== 'requested' || strtotime((string)$row['requested_at']) < time() - LS_REQUEST_TTL) {
    @unlink(ls_inbox_file($login_id));
    ls_reply(['error' => 'This request has expired.']);
}

$ip = mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
@unlink(ls_inbox_file($login_id));

if ($answer === 'reject') {
    $stmt = mysqli_prepare($conn, "UPDATE live_support_sessions SET status='rejected', answered_at=NOW(), client_ip=? WHERE id=? AND status='requested'");
    mysqli_stmt_bind_param($stmt, 'si', $ip, $id);
    mysqli_stmt_execute($stmt);
    ls_reply(['ok' => 1]);
}

// Accept: the agent works in the branch the user is in now.
// 0 = All Branches; -1 = none chosen (the login's own branch).
$branch_id = array_key_exists('selected_branch_id', $_SESSION) ? max(0, (int)$_SESSION['selected_branch_id']) : -1;
$stmt = mysqli_prepare($conn, "UPDATE live_support_sessions SET status='active', answered_at=NOW(), client_ip=?, branch_id=? WHERE id=? AND status='requested'");
mysqli_stmt_bind_param($stmt, 'sii', $ip, $branch_id, $id);
mysqli_stmt_execute($stmt);
if (mysqli_stmt_affected_rows($stmt) !== 1) ls_reply(['error' => 'This request has expired.']);

ls_prepare();
ls_remove_session_files($id);
// Both sides start "alive": the agent has LS_TIMEOUT seconds to join.
@touch(ls_session_file($id, 'client.alive'));
@touch(ls_session_file($id, 'agent.alive'));

$_SESSION['live_support'] = ['id' => $id, 'side' => 'client', 'last_page' => ''];
ls_reply(['ok' => 1, 'session' => ls_session_cfg($_SESSION['live_support'])]);
