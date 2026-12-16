<?php

require_once __DIR__ . '/manager_access_helper.php';
require_once __DIR__ . '/staff_attendance_helper.php';
require_once __DIR__ . '/company_settings_helper.php';

function complete_user_login($conn, $user, $account, $owner_id, $role)
{
    $role = trim((string)$role);

    $_SESSION['login_user_id'] = (int)$user['id'];
    $_SESSION['login_name'] = $user['name'];
    $_SESSION['login_avatar'] =
        !empty($user['avatar'])
        ? $user['avatar']
        : 'you2biz.png';

    $_SESSION['user_role'] = $role;
    $_SESSION['manager_type'] = $role === 'manager'
        ? normalize_manager_type($user['manager_type'] ?? 'manager')
        : 'admin';
    $_SESSION['staff_id'] = $role === 'manager'
        ? (int)($user['staff_id'] ?? 0)
        : 0;
    $_SESSION['access_permissions'] = $role === 'manager'
        ? normalize_manager_permissions(json_decode($user['access_permissions'] ?? '[]', true))
        : [];
    $_SESSION['permissions_configured'] = $role === 'manager'
        && array_key_exists('access_permissions', $user)
        && $user['access_permissions'] !== null;

    $_SESSION['user_id'] = (int)$owner_id;
    // Company groups: an admin can open the child companies of the company logged in to
    // (company_group_helper.php). A company switch sets this again to the mother company.
    $_SESSION['company_group_origin'] = $role === 'admin' ? (int)$owner_id : 0;
    // A dismissed bill notice stays dismissed only for this login. A new login
    // deliberately receives a fresh reminder when a bill is due.
    $_SESSION['bill_reminder_notice_pending'] = true;
    unset($_SESSION['bill_reminder_countdown_until']);
    $_SESSION['company_type'] = normalize_company_type($account['company_type'] ?? 'Housing');
    $_SESSION['stock_product_enabled'] = company_type_uses_stock_products($_SESSION['company_type']);
    $_SESSION['user_name'] = $account['name'];
    $_SESSION['avatar'] =
        !empty($account['avatar'])
        ? $account['avatar']
        : 'you2biz.png';

    $login_user_id = (int)$user['id'];
    mysqli_query(
        $conn,
        "UPDATE users
         SET last_login = NOW()
         WHERE id = {$login_user_id}"
    );

    // The first login on a new month creates the previous month's salary snapshots.
    staff_attendance_generate_monthly_salaries($conn, (int)$owner_id);

    // Only staff accounts logging in from a desktop create attendance records.
    staff_attendance_record_login($conn, $login_user_id, (int)$owner_id);
}
