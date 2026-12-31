<?php
/*
 * Admin → one-click login as a staff member (no password): Access Management and Staff List have a
 * Login button in Action. The admin session is kept aside (staff_login_backup) and comes back
 * with "Return to Admin" (user_management/end_staff_login.php).
 * Like Super Admin → Admin Access it has no login side effects: the staff member's last login,
 * attendance and salary runs stay untouched.
 */

// Only the company admin (not a staff login, not while already working as a staff member).
function staff_login_allowed()
{
    return ($_SESSION['user_role'] ?? '') === 'admin' && empty($_SESSION['staff_login']) && (int)($_SESSION['user_id'] ?? 0) > 0;
}

function staff_login_token()
{
    if (empty($_SESSION['staff_login_csrf'])) $_SESSION['staff_login_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['staff_login_csrf'];
}

// The Login button for one staff login (users.id of the manager account); '' when not allowed.
// It works for an inactive login or staff profile too (user, 2026-12-31); $active only marks it.
function staff_login_button_html($manager_id, $name, $active = true)
{
    $manager_id = (int)$manager_id;
    if ($manager_id <= 0 || !staff_login_allowed()) return '';
    $e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    $class = $active ? 'btn-primary' : 'btn-outline-primary';
    $title = 'Login as ' . $name . ($active ? '' : ' (inactive)');
    return '<form method="post" action="' . $e(app_path('user_management/staff_login.php')) . '" class="d-inline" onsubmit="return confirm(' . $e(json_encode('Log in as ' . $name . '?')) . ');">'
        . '<input type="hidden" name="token" value="' . $e(staff_login_token()) . '">'
        . '<input type="hidden" name="manager_id" value="' . $manager_id . '">'
        . '<button type="submit" class="btn btn-sm ' . $class . '" title="' . $e($title) . '" aria-label="' . $e($title) . '"><i class="fas fa-sign-in-alt"></i></button></form>';
}
