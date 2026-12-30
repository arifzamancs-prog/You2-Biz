<?php
/*
 * Associate Company (Super Admin → Settings): the company the Super Admin works for from the
 * Super Admin panel (live: You2 Technologies, ID 35). Its staff may get small Super Admin jobs later.
 *
 * Super Admin → a company → Create Invoice: the company becomes a customer of the Associate
 * Company (Customer ID = the company ID), then the Associate Company's Create Invoice page opens
 * in a popup (super_admin/associate_invoice.php) and the saved invoice downloads as a PDF.
 */

if (!function_exists('system_setting')) require_once __DIR__ . '/system_settings_helper.php';

const ASSOCIATE_COMPANY_DEFAULT_ID = 35;

function associate_company_id($conn)
{
    return max(0, (int)system_setting($conn, 'associate_company_id', (string)ASSOCIATE_COMPANY_DEFAULT_ID));
}

// The company row (id, name, company_type …) or null when the ID is not a company.
function associate_company_row($conn, $company_id = null)
{
    $company_id = $company_id === null ? associate_company_id($conn) : (int)$company_id;
    if ($company_id <= 0) return null;
    $stmt = mysqli_prepare($conn, "SELECT * FROM users WHERE id=? AND role='admin' LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'i', $company_id);
    mysqli_stmt_execute($stmt);
    return mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: null;
}

// The session values an admin login of the company has (as Super Admin → Admin Access sets them).
// admin_access keeps the page from counting as the company being online / taking Live Support.
function associate_company_session(array $company)
{
    require_once __DIR__ . '/company_settings_helper.php';
    $type = normalize_company_type($company['company_type'] ?? 'Housing');
    $avatar = !empty($company['avatar']) ? $company['avatar'] : 'you2biz.png';
    return [
        'admin_access' => ['company_id' => (int)$company['id'], 'company_name' => (string)$company['name'], 'associate_frame' => true, 'started_at' => date('Y-m-d H:i:s')],
        'login_user_id' => (int)$company['id'],
        'login_name' => (string)$company['name'],
        'login_avatar' => $avatar,
        'user_role' => 'admin',
        'manager_type' => 'admin',
        'staff_id' => 0,
        'access_permissions' => [],
        'permissions_configured' => false,
        'user_id' => (int)$company['id'],
        'company_type' => $type,
        'stock_product_enabled' => company_type_uses_stock_products($type),
        'user_name' => (string)$company['name'],
        'avatar' => $avatar,
        'fifo_enabled' => (int)($company['fifo_enabled'] ?? 0),
    ];
}

// The company's own profile photo file in uploads/avatars, or '' (none, or the default logo).
function associate_company_photo_file($conn, array $company)
{
    $file = basename(trim((string)($company['avatar'] ?? '')));
    if ($file === '' || $file === 'you2biz.png') return '';
    if ($file === basename((string)system_setting($conn, 'company_default_avatar_file', 'you2biz.png'))) return '';
    return is_file(dirname(__DIR__) . '/uploads/avatars/' . $file) ? $file : '';
}

// A copy of that photo as a customer photo (uploads/customer_form, as Create Customer saves it):
// its path, or '' when the company has no photo of its own.
function associate_company_copy_photo($conn, array $company, $associate_id)
{
    $file = associate_company_photo_file($conn, $company);
    if ($file === '') return '';
    $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) return '';
    $dir = dirname(__DIR__) . '/uploads/customer_form';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $name = 'customer_' . (int)$associate_id . '_photo_' . time() . '_' . mt_rand(1000, 9999) . '.' . $extension;
    return @copy(dirname(__DIR__) . '/uploads/avatars/' . $file, $dir . '/' . $name) ? 'uploads/customer_form/' . $name : '';
}

// The Associate Company's active staff (the Ref. list): [id => name].
function associate_company_staff($conn, $associate_id)
{
    $staff = [];
    $associate_id = (int)$associate_id;
    if ($associate_id <= 0) return $staff;
    $result = mysqli_query($conn, "SELECT id, name FROM staff WHERE user_id={$associate_id} AND status='active' ORDER BY name");
    while ($result && ($row = mysqli_fetch_assoc($result))) $staff[(int)$row['id']] = (string)$row['name'];
    return $staff;
}

// Which of these companies are customers of the Associate Company (Customer ID = company ID), in
// one query: [company_id => ['customer_id', 'ref_staff_id', 'ref_name']].
function associate_company_customer_map($conn, $associate_id, array $company_ids)
{
    $map = [];
    $associate_id = (int)$associate_id;
    $codes = array_values(array_unique(array_filter(array_map('intval', $company_ids))));
    if ($associate_id <= 0 || !$codes) return $map;
    $in = "'" . implode("','", $codes) . "'";
    $result = mysqli_query($conn, "SELECT c.id, c.customer_code, c.ref_staff_id, s.name AS ref_name FROM customers c
        LEFT JOIN staff s ON s.id=c.ref_staff_id AND s.user_id=c.user_id
        WHERE c.user_id={$associate_id} AND c.customer_code IN ({$in})");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $map[(int)$row['customer_code']] = ['customer_id' => (int)$row['id'], 'ref_staff_id' => (int)$row['ref_staff_id'], 'ref_name' => (string)($row['ref_name'] ?? '')];
    }
    return $map;
}

/*
 * The company's profile (name, phone, email, address) copied to its customer in the Associate
 * Company, and the Ref. when one is given (a staff member of the Associate Company).
 * Returns '' when done or when the company is not a customer there, else what was not copied.
 */
function associate_company_sync_customer($conn, $company_id, $ref_staff_id = null)
{
    $associate_id = associate_company_id($conn);
    $company = associate_company_row($conn, (int)$company_id);
    if (!$company || $associate_id <= 0 || (int)$company['id'] === $associate_id) return '';
    $code = (string)(int)$company['id'];
    $stmt = mysqli_prepare($conn, 'SELECT id FROM customers WHERE user_id=? AND customer_code=? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 'is', $associate_id, $code);
    mysqli_stmt_execute($stmt);
    $customer_id = (int)(mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0] ?? 0);
    if ($customer_id <= 0) return '';

    if (!function_exists('contact_duplicate_message_in_table')) require_once __DIR__ . '/contact_unique_helper.php';
    $name = trim((string)$company['name']);
    $phone = trim((string)$company['phone']);
    $email = trim((string)$company['email']);
    $address = trim((string)$company['address']) !== '' && trim((string)$company['address']) !== 'None' ? trim((string)$company['address']) : '-';
    // Another customer there with the same phone / email: that field is left as it was.
    $warning = '';
    foreach (['phone' => $phone, 'email' => $email] as $field => $value) {
        if ($value !== '' && contact_duplicate_message_in_table($conn, 'customers', 'Customer', $field, $value, $customer_id, $associate_id) !== '') {
            $warning .= ($warning === '' ? '' : ' ') . 'The ' . $field . ' is used by another customer of the Associate Company, so it was not changed there.';
            if ($field === 'phone') $phone = null; else $email = null;
        }
    }
    $stmt = mysqli_prepare($conn, 'UPDATE customers SET customer_name=?, phone=COALESCE(?, phone), email=COALESCE(?, email), address=? WHERE id=? AND user_id=?');
    mysqli_stmt_bind_param($stmt, 'ssssii', $name, $phone, $email, $address, $customer_id, $associate_id);
    mysqli_stmt_execute($stmt);

    if ($ref_staff_id !== null && (int)$ref_staff_id > 0) {
        if (isset(associate_company_staff($conn, $associate_id)[(int)$ref_staff_id])) {
            $ref = (int)$ref_staff_id;
            $stmt = mysqli_prepare($conn, 'UPDATE customers SET ref_staff_id=? WHERE id=? AND user_id=?');
            mysqli_stmt_bind_param($stmt, 'iii', $ref, $customer_id, $associate_id);
            mysqli_stmt_execute($stmt);
        } else {
            $warning .= ($warning === '' ? '' : ' ') . 'The selected Ref. is not a staff member of the Associate Company.';
        }
    }
    return $warning;
}
