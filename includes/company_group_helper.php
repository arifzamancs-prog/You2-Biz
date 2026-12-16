<?php

/*
 * Company groups (mother / child companies).
 *
 * Super Admin links one or more child companies to a mother company. The admin who logs in to
 * the mother company can open any of its child companies with one click (no username or
 * password) and come back to the mother, from the company name at the top of the sidebar.
 *
 * - One level only: a mother is never a child, a child never has children, a child has one mother.
 * - Only the mother's admin switches. Someone who logs in straight to a child company cannot
 *   switch anywhere (the switch rights come from the company that was logged in to).
 * - Every switch is checked again on the server and written to company_switch_log.
 */

require_once __DIR__ . '/schema_cache_helper.php';

function company_group_ensure($conn)
{
    if (!schema_once('company_group_tables')) {
        return;
    }
    $column = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'mother_company_id'");
    if ($column && mysqli_num_rows($column) === 0) {
        mysqli_query($conn, 'ALTER TABLE users ADD COLUMN mother_company_id INT NULL DEFAULT NULL, ADD KEY idx_users_mother_company (mother_company_id)');
    }
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS company_switch_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        origin_company_id INT NOT NULL,
        from_company_id INT NOT NULL,
        to_company_id INT NOT NULL,
        ip_address VARCHAR(64) NOT NULL DEFAULT '',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_company_switch_origin (origin_company_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function company_group_company($conn, $company_id)
{
    company_group_ensure($conn);
    $company_id = (int)$company_id;
    if ($company_id <= 0) {
        return null;
    }
    $stmt = mysqli_prepare($conn, "SELECT * FROM users WHERE id=? AND role='admin' LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'i', $company_id);
    mysqli_stmt_execute($stmt);
    return mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: null;
}

// The child companies of a mother, by name.
function company_group_children($conn, $mother_id)
{
    company_group_ensure($conn);
    $mother_id = (int)$mother_id;
    if ($mother_id <= 0) {
        return [];
    }
    $result = mysqli_query($conn, "SELECT id, name, email, phone, avatar, company_type, status, subscription_status
        FROM users WHERE mother_company_id={$mother_id} AND role='admin' AND id<>{$mother_id} ORDER BY name, id");
    return $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
}

// All mother => children links, for the Super Admin list (one query).
function company_group_map($conn)
{
    company_group_ensure($conn);
    $map = ['children' => [], 'mother' => []];
    $result = mysqli_query($conn, "SELECT id, name, mother_company_id FROM users WHERE role='admin' AND mother_company_id IS NOT NULL AND mother_company_id>0 ORDER BY name, id");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $mother = (int)$row['mother_company_id'];
        $map['children'][$mother][] = ['id' => (int)$row['id'], 'name' => (string)$row['name']];
        $map['mother'][(int)$row['id']] = $mother;
    }
    return $map;
}

// Super Admin: add a child company to a mother. Returns [ok, message].
function company_group_add($conn, $mother_id, $child_id)
{
    $mother = company_group_company($conn, $mother_id);
    $child = company_group_company($conn, $child_id);
    if (!$mother || !$child) {
        return [false, 'Company not found.'];
    }
    if ((int)$mother['id'] === (int)$child['id']) {
        return [false, 'A company cannot be its own child.'];
    }
    if ((int)($mother['mother_company_id'] ?? 0) > 0) {
        return [false, $mother['name'] . ' is already a child company, so it cannot have child companies.'];
    }
    if (company_group_children($conn, (int)$child['id'])) {
        return [false, $child['name'] . ' is a mother company itself, so it cannot be a child.'];
    }
    $current_mother = (int)($child['mother_company_id'] ?? 0);
    if ($current_mother === (int)$mother['id']) {
        return [true, $child['name'] . ' is already a child of ' . $mother['name'] . '.'];
    }
    if ($current_mother > 0) {
        $other = company_group_company($conn, $current_mother);
        return [false, $child['name'] . ' already belongs to ' . ($other['name'] ?? 'another company') . '. Remove it there first.'];
    }
    $mother_id = (int)$mother['id'];
    $child_id = (int)$child['id'];
    $stmt = mysqli_prepare($conn, "UPDATE users SET mother_company_id=? WHERE id=? AND role='admin' LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'ii', $mother_id, $child_id);
    return mysqli_stmt_execute($stmt)
        ? [true, $child['name'] . ' added as a child company of ' . $mother['name'] . '.']
        : [false, 'Could not add the child company.'];
}

// Super Admin: take a child company out of its group.
function company_group_remove($conn, $child_id)
{
    company_group_ensure($conn);
    $child_id = (int)$child_id;
    $stmt = mysqli_prepare($conn, "UPDATE users SET mother_company_id=NULL WHERE id=? AND role='admin' LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'i', $child_id);
    return mysqli_stmt_execute($stmt);
}

// The company this login started from (set at login); 0 when switching is not possible.
function company_group_origin()
{
    if (!function_exists('is_admin_user') || !is_admin_user() || is_super_admin_user() || is_manager_user()) {
        return 0;
    }
    // A login made before company groups existed: it started from the company it is in now.
    // (A child company has no children, so a direct child login still cannot switch.)
    if (!isset($_SESSION['company_group_origin'])) {
        $_SESSION['company_group_origin'] = (int)($_SESSION['user_id'] ?? 0);
    }
    return (int)$_SESSION['company_group_origin'];
}

/*
 * Where the logged-in admin can go: ['mother' => row, 'children' => rows, 'current' => id],
 * or null when the login did not start from a mother company that has children.
 */
function company_group_switch_targets($conn)
{
    static $cache = [];
    $origin = company_group_origin();
    if ($origin <= 0 || !($conn instanceof mysqli)) {
        return null;
    }
    if (!array_key_exists($origin, $cache)) {
        $children = company_group_children($conn, $origin);
        $mother = $children ? company_group_company($conn, $origin) : null;
        $cache[$origin] = $mother ? ['mother' => $mother, 'children' => $children] : null;
    }
    if ($cache[$origin] === null) {
        return null;
    }
    return $cache[$origin] + ['current' => (int)($_SESSION['user_id'] ?? 0)];
}

function company_group_switch_csrf()
{
    if (empty($_SESSION['company_switch_csrf'])) {
        $_SESSION['company_switch_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['company_switch_csrf'];
}

// Why a company cannot be opened right now ('' when it can).
function company_group_blocked_reason($conn, $company)
{
    if (($company['status'] ?? '') !== 'active') {
        return ($company['name'] ?? 'This company') . ' is not active.';
    }
    if (in_array($company['subscription_status'] ?? 'active', ['blocked', 'expired'], true)) {
        return ($company['name'] ?? 'This company') . ' subscription is ' . $company['subscription_status'] . '.';
    }
    if (function_exists('single_user_license_company_id')) {
        $licensed = (int)single_user_license_company_id($conn);
        if ($licensed > 0 && $licensed !== (int)$company['id']) {
            return 'This licence is assigned to another company.';
        }
    }
    return '';
}

/*
 * Opens another company of the group: the mother, or one of its children. The session is
 * rebuilt as a fresh login of that company's admin, so nothing of the previous company
 * (branch, caches, permissions) is carried over. Returns [ok, message].
 */
function company_group_switch($conn, $target_id)
{
    $targets = company_group_switch_targets($conn);
    $target_id = (int)$target_id;
    if (!$targets) {
        return [false, 'Switching company is not available for this login.'];
    }
    $allowed = array_map('intval', array_column($targets['children'], 'id'));
    $allowed[] = (int)$targets['mother']['id'];
    if (!in_array($target_id, $allowed, true)) {
        return [false, 'That company is not in your group.'];
    }
    if ($target_id === (int)$targets['current']) {
        return [true, ''];
    }
    $company = company_group_company($conn, $target_id);
    if (!$company) {
        return [false, 'Company not found.'];
    }
    $reason = company_group_blocked_reason($conn, $company);
    if ($reason !== '') {
        return [false, $reason];
    }

    $origin = (int)$targets['mother']['id'];
    $from = (int)$targets['current'];
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
    $log = mysqli_prepare($conn, 'INSERT INTO company_switch_log (origin_company_id, from_company_id, to_company_id, ip_address) VALUES (?,?,?,?)');
    mysqli_stmt_bind_param($log, 'iiis', $origin, $from, $target_id, $ip);
    mysqli_stmt_execute($log);

    require_once __DIR__ . '/login_session_helper.php';
    session_regenerate_id(true);
    $_SESSION = [];
    complete_user_login($conn, $company, $company, $target_id, 'admin');
    $_SESSION['company_group_origin'] = $origin;
    return [true, ''];
}

// The group's companies as switch buttons (sidebar company name and the navbar menu).
if (!function_exists('company_group_menu_items')) {
function company_group_menu_items($conn, $group, $item_class = 'company-switch-item')
{
    if (!$group) return '';
    $csrf = company_group_switch_csrf();
    $action = app_path('company_switch.php');
    $rows = array_merge([$group['mother'] + ['_mother' => true]], $group['children']);
    $html = '';
    foreach ($rows as $company) {
        $id = (int)$company['id'];
        $current = $id === (int)$group['current'];
        $reason = $current ? '' : company_group_blocked_reason($conn, $company);
        $type = function_exists('company_type_label') ? company_type_label($company['company_type'] ?? '') : (string)($company['company_type'] ?? '');
        $label = '<span class="company-switch-name">' . htmlspecialchars((string)$company['name']) . '</span>'
            . '<small class="company-switch-meta">' . htmlspecialchars(!empty($company['_mother']) ? 'Mother company' : ($type !== '' ? $type : 'Company')) . ($reason !== '' ? ' · ' . htmlspecialchars($reason) : '') . '</small>';
        $icon = $current ? 'fas fa-check-circle' : (!empty($company['_mother']) ? 'fas fa-home' : 'far fa-building');
        if ($current || $reason !== '') {
            $html .= '<div class="' . $item_class . ($current ? ' is-current' : ' is-blocked') . '"><i class="' . $icon . '"></i><span class="company-switch-text">' . $label . '</span></div>';
            continue;
        }
        $html .= '<form method="post" action="' . htmlspecialchars($action) . '" class="m-0">'
            . '<input type="hidden" name="csrf" value="' . htmlspecialchars($csrf) . '">'
            . '<input type="hidden" name="company_id" value="' . $id . '">'
            . '<button type="submit" class="' . $item_class . '"><i class="' . $icon . '"></i><span class="company-switch-text">' . $label . '</span></button></form>';
    }
    return $html;
}
}
