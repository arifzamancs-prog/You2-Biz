<?php
// Login as a staff member (includes/staff_login_helper.php): Super Admin without a password; the
// company admin with the staff member's Login ID and password. The staff login or profile may be
// inactive (user, 2026-12-31).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/staff_login_helper.php';
require_once '../includes/manager_access_helper.php';
require_once '../includes/company_settings_helper.php';

$back = app_path('user_management/index.php');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !staff_login_allowed()) {
    header('Location: ' . app_path('dashboard.php?error=Permission denied'));
    exit;
}
if (!hash_equals((string)($_SESSION['staff_login_csrf'] ?? ''), (string)($_POST['token'] ?? ''))) {
    header('Location: ' . $back . '?error=' . urlencode('This page expired. Reload it and try again.'));
    exit;
}

$company_id = (int)$_SESSION['user_id'];
$manager_id = (int)($_POST['manager_id'] ?? 0);
$stmt = mysqli_prepare($conn, "SELECT u.*, s.status AS staff_status FROM users u LEFT JOIN staff s ON s.id=u.staff_id AND s.user_id=u.owner_id WHERE u.id=? AND u.owner_id=? AND u.role='manager' LIMIT 1");
mysqli_stmt_bind_param($stmt, 'ii', $manager_id, $company_id);
mysqli_stmt_execute($stmt);
$manager = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
if (!$manager) {
    header('Location: ' . $back . '?error=' . urlencode('Staff login not found.'));
    exit;
}
// The company admin's own login must give the staff Login ID ("name" or "name@company") and
// password; Super Admin does not.
$typed_id = strtolower(trim((string)($_POST['staff_username'] ?? '')));
if ($typed_id !== '' && strpos($typed_id, '@') === false) $typed_id .= '@' . $company_id;
$pass_ok = !staff_login_needs_password()
    || ($typed_id === strtolower(trim((string)($manager['username'] ?? ''))) && password_verify((string)($_POST['staff_password'] ?? ''), (string)($manager['password'] ?? '')));
// The password box checks first (check_only), so a wrong password is shown right in the box.
if (!empty($_POST['check_only'])) {
    header('Content-Type: application/json');
    echo json_encode(['ok' => $pass_ok, 'message' => $pass_ok ? '' : 'Wrong Login ID or password.']);
    exit;
}
if (!$pass_ok) {
    $wrong_back = strpos((string)parse_url((string)($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_PATH), '/staff/index.php') !== false ? app_path('staff/index.php') : $back;
    header('Location: ' . $wrong_back . '?error=' . urlencode('Wrong Login ID or password for ' . $manager['name'] . '.'));
    exit;
}
$company = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM users WHERE id={$company_id} LIMIT 1")) ?: [];

// Keep the admin session (with a Super Admin backup inside it, if any), start a clean staff session.
$admin_session = $_SESSION;
$return_to = (string)($_SERVER['HTTP_REFERER'] ?? '');
session_regenerate_id(true);
$_SESSION = [];
$_SESSION['staff_login_backup'] = $admin_session;
$_SESSION['staff_login'] = [
    'name' => (string)$manager['name'],
    'manager_id' => $manager_id,
    // Back to the page the Login button was on (Staff List or Access Management).
    'return_to' => strpos((string)parse_url($return_to, PHP_URL_PATH), '/staff/index.php') !== false ? app_path('staff/index.php') : $back,
    'started_at' => date('Y-m-d H:i:s'),
];
// The values a staff login sets (complete_user_login), without its side effects.
$_SESSION['login_user_id'] = $manager_id;
$_SESSION['login_name'] = (string)$manager['name'];
$_SESSION['login_avatar'] = !empty($manager['avatar']) ? $manager['avatar'] : 'you2biz.png';
$_SESSION['user_role'] = 'manager';
$_SESSION['manager_type'] = normalize_manager_type($manager['manager_type'] ?? 'manager');
$_SESSION['staff_id'] = (int)$manager['staff_id'];
$_SESSION['access_permissions'] = normalize_manager_permissions(json_decode($manager['access_permissions'] ?? '[]', true));
$_SESSION['permissions_configured'] = array_key_exists('access_permissions', $manager) && $manager['access_permissions'] !== null;
$_SESSION['user_id'] = $company_id;
$_SESSION['company_group_origin'] = 0;
$_SESSION['company_type'] = normalize_company_type($company['company_type'] ?? 'Housing');
$_SESSION['stock_product_enabled'] = company_type_uses_stock_products($_SESSION['company_type']);
$_SESSION['user_name'] = (string)($company['name'] ?? '');
$_SESSION['avatar'] = !empty($company['avatar']) ? $company['avatar'] : 'you2biz.png';

header('Location: ' . app_path('dashboard.php'));
exit;
