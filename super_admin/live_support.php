<?php
/*
 * Super Admin → company card → Live Support (see includes/live_support_core.php).
 *  ?action=users&company=ID   logins of the company (admin + staff), online ones first
 *  POST action=request        sends the request to one online login
 *  ?action=status&id=ID       waiting → accepted / rejected / no answer
 *  POST action=cancel         takes a waiting request back
 *  POST action=join           after Accept: opens the company as that login (their permissions)
 */
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/company_settings_helper.php';
require_once '../includes/live_support_helper.php';

if (!is_super_admin_user()) {
    http_response_code(403);
    exit('Not allowed');
}
ls_schema($conn);
$action = (string)($_REQUEST['action'] ?? '');
$is_post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

function lsa_reply(array $data)
{
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    exit(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

if ($is_post && !hash_equals((string)($_SESSION['admin_access_csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) {
    if ($action === 'join') exit('This page expired. Reload Super Admin and try again.');
    lsa_reply(['error' => 'This page expired. Reload Super Admin and try again.']);
}

// The logins of a company: the admin and active staff, with their branch and whether they are online.
function lsa_company_logins($conn, $company_id)
{
    $stmt = mysqli_prepare($conn, "SELECT id, name, role, staff_id, last_seen_at FROM users
        WHERE (id=? AND role='admin') OR (owner_id=? AND role='manager' AND status='active') ORDER BY role='admin' DESC, name");
    mysqli_stmt_bind_param($stmt, 'ii', $company_id, $company_id);
    mysqli_stmt_execute($stmt);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    $branches = [];
    try {
        $res = mysqli_query($conn, 'SELECT s.id, b.branch_name FROM staff s JOIN branches b ON b.id=s.branch_id WHERE s.user_id=' . (int)$company_id);
        while ($res && ($b = mysqli_fetch_assoc($res))) $branches[(int)$b['id']] = (string)$b['branch_name'];
    } catch (Throwable $e) {
        // single-branch companies have no branches table
    }
    $list = [];
    foreach ($rows as $row) {
        // Online: its pages checked in lately (Live Support), or it used the software in the last
        // few minutes (the app's own online record, users.last_seen_at).
        $file_seen = (int)@filemtime(ls_presence_file((int)$row['id']));
        $db_seen = !empty($row['last_seen_at']) ? (int)strtotime((string)$row['last_seen_at']) : 0;
        $seen = max($file_seen, $db_seen);
        $list[] = [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'role' => $row['role'] === 'admin' ? 'Admin' : 'Staff',
            'branch' => $branches[(int)$row['staff_id']] ?? '',
            'online' => $file_seen >= time() - LS_ONLINE_SECONDS || $db_seen >= time() - 5 * 60,
            'seen' => $seen,
        ];
    }
    usort($list, fn($a, $b) => [$b['online'], $b['seen']] <=> [$a['online'], $a['seen']]);
    return $list;
}

function lsa_ago($time)
{
    if ($time <= 0) return 'Not seen yet';
    $minutes = max(1, (int)floor((time() - $time) / 60));
    if ($minutes < 60) return $minutes . ' min ago';
    if ($minutes < 1440) return floor($minutes / 60) . ' h ago';
    return date('d-m-Y', $time);
}

if ($action === 'users') {
    $company_id = (int)($_GET['company'] ?? 0);
    $list = lsa_company_logins($conn, $company_id);
    foreach ($list as &$item) $item['seen_text'] = $item['online'] ? 'Online now' : lsa_ago($item['seen']);
    unset($item);
    // The files Live Support needs must be writable on the server, or nothing can be sent.
    lsa_reply(['users' => $list, 'storage_ok' => ls_prepare()]);
}

if ($action === 'request' && $is_post) {
    $company_id = (int)($_POST['company'] ?? 0);
    $login_id = (int)($_POST['user'] ?? 0);
    $target = null;
    foreach (lsa_company_logins($conn, $company_id) as $item) if ($item['id'] === $login_id) $target = $item;
    if (!$target) lsa_reply(['error' => 'This login is not in the company.']);
    if (!$target['online']) lsa_reply(['error' => $target['name'] . ' is not online now.']);
    if (!ls_prepare()) lsa_reply(['error' => 'The storage/live folder cannot be written on this server.']);
    $company = mysqli_fetch_assoc(mysqli_query($conn, "SELECT name FROM users WHERE id=" . $company_id . " AND role='admin' LIMIT 1"));
    $company_name = (string)($company['name'] ?? '');
    $role = strtolower($target['role']);
    $ip = mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
    // An older request to the same login that is still waiting is replaced.
    mysqli_query($conn, "UPDATE live_support_sessions SET status='cancelled' WHERE target_user_id=" . $login_id . " AND status='requested'");
    $stmt = mysqli_prepare($conn, "INSERT INTO live_support_sessions (company_id, company_name, target_user_id, target_name, target_role, target_branch, status, requested_at, agent_ip) VALUES (?, ?, ?, ?, ?, ?, 'requested', NOW(), ?)");
    mysqli_stmt_bind_param($stmt, 'isissss', $company_id, $company_name, $login_id, $target['name'], $role, $target['branch'], $ip);
    mysqli_stmt_execute($stmt);
    $id = (int)mysqli_insert_id($conn);
    @file_put_contents(ls_inbox_file($login_id), json_encode(['id' => $id]), LOCK_EX);
    lsa_reply(['id' => $id, 'name' => $target['name']]);
}

if ($action === 'status') {
    $row = ls_session_row($conn, (int)($_GET['id'] ?? 0));
    if (!$row) lsa_reply(['status' => 'missing']);
    if ($row['status'] === 'requested' && strtotime((string)$row['requested_at']) < time() - LS_REQUEST_TTL) {
        mysqli_query($conn, "UPDATE live_support_sessions SET status='no_answer' WHERE id=" . (int)$row['id'] . " AND status='requested'");
        @unlink(ls_inbox_file((int)$row['target_user_id']));
        $row['status'] = 'no_answer';
    }
    lsa_reply(['status' => $row['status']]);
}

if ($action === 'cancel' && $is_post) {
    $row = ls_session_row($conn, (int)($_POST['id'] ?? 0));
    if ($row && $row['status'] === 'requested') {
        mysqli_query($conn, "UPDATE live_support_sessions SET status='cancelled' WHERE id=" . (int)$row['id'] . " AND status='requested'");
        @unlink(ls_inbox_file((int)$row['target_user_id']));
    }
    lsa_reply(['ok' => 1]);
}

if ($action === 'join' && $is_post) {
    $row = ls_session_row($conn, (int)($_POST['id'] ?? 0));
    if (!$row || $row['status'] !== 'active' || ls_end_reason((int)$row['id']) !== '') {
        exit('This Live Support session is not running any more.');
    }
    $id = (int)$row['id'];
    $company_id = (int)$row['company_id'];
    $stmt = mysqli_prepare($conn, "SELECT * FROM users WHERE id=? AND ((id=? AND role='admin') OR (owner_id=? AND role='manager')) LIMIT 1");
    $login_id = (int)$row['target_user_id'];
    mysqli_stmt_bind_param($stmt, 'iii', $login_id, $company_id, $company_id);
    mysqli_stmt_execute($stmt);
    $user = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    $company = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM users WHERE id=" . $company_id . " AND role='admin' LIMIT 1"));
    if (!$user || !$company) exit('This login no longer exists.');

    // The page the user is on now (the agent starts there).
    $client = json_decode((string)@file_get_contents(ls_session_file($id, 'client.json')), true);
    $start = (string)($client['url'] ?? '');
    $root = rtrim(app_path(''), '/') . '/';
    if ($start === '' || strpos($start, $root) !== 0 || strpos($start, '//') !== false) $start = app_path('dashboard.php');

    // Like Admin Access: the Super Admin session is kept aside; the company opens as this login,
    // with this login's own permissions (staff see only what that staff member sees).
    $super_admin_session = $_SESSION['super_admin_backup'] ?? $_SESSION;
    unset($super_admin_session['super_admin_backup'], $super_admin_session['admin_access'], $super_admin_session['live_support']);
    session_regenerate_id(true);
    $_SESSION = [];
    $_SESSION['super_admin_backup'] = $super_admin_session;
    $_SESSION['admin_access'] = ['company_id' => $company_id, 'company_name' => (string)$company['name'], 'started_at' => date('Y-m-d H:i:s'), 'live_support' => $id];
    $_SESSION['live_support'] = ['id' => $id, 'side' => 'agent', 'last_page' => '', 'target_name' => (string)$user['name'], 'company_name' => (string)$company['name']];

    $is_manager = $user['role'] === 'manager';
    $_SESSION['login_user_id'] = $login_id;
    $_SESSION['login_name'] = (string)$user['name'];
    $_SESSION['login_avatar'] = !empty($user['avatar']) ? $user['avatar'] : 'you2biz.png';
    $_SESSION['user_role'] = $is_manager ? 'manager' : 'admin';
    $_SESSION['manager_type'] = $is_manager ? normalize_manager_type($user['manager_type'] ?? 'manager') : 'admin';
    $_SESSION['staff_id'] = $is_manager ? (int)($user['staff_id'] ?? 0) : 0;
    $_SESSION['access_permissions'] = $is_manager ? normalize_manager_permissions(json_decode($user['access_permissions'] ?? '[]', true)) : [];
    $_SESSION['permissions_configured'] = $is_manager && array_key_exists('access_permissions', $user) && $user['access_permissions'] !== null;
    $_SESSION['user_id'] = $company_id;
    $_SESSION['company_type'] = normalize_company_type($company['company_type'] ?? 'Housing');
    $_SESSION['stock_product_enabled'] = company_type_uses_stock_products($_SESSION['company_type']);
    $_SESSION['user_name'] = (string)$company['name'];
    $_SESSION['avatar'] = !empty($company['avatar']) ? $company['avatar'] : 'you2biz.png';
    if (array_key_exists('fifo_enabled', $company)) $_SESSION['fifo_enabled'] = (int)$company['fifo_enabled'];
    // The same branch as the user, "All Branches" (0) included.
    if ((int)$row['branch_id'] >= 0) $_SESSION['selected_branch_id'] = (int)$row['branch_id'];

    header('Location: ' . $start);
    exit;
}

lsa_reply(['error' => 'Unknown action']);
