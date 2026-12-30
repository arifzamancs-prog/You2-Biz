<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/online_presence_helper.php';
require_once '../includes/invoice_charge_helper.php';
require_once '../includes/company_settings_helper.php';
require_once '../includes/super_admin_config.php';
require_once '../includes/sms_helper.php';
require_once '../includes/branding_helper.php';
require_once '../includes/company_backup_helper.php';
require_once '../includes/company_file_cleanup_helper.php';
require_once '../includes/smtp_mailer.php';
require_once '../includes/app_config.php';
require_once '../includes/email_verification_helper.php';
require_once '../includes/signup_message_helper.php';
require_once '../includes/contact_unique_helper.php';
require_once '../includes/restaurant_table_helper.php';
require_once '../includes/wallet_helper.php';
require_once '../includes/printing_helper.php';
require_once '../includes/pricing_plan_visibility_helper.php';
require_once '../includes/product_category_helper.php';
require_once '../includes/associate_company_helper.php';
$associate_company_id = associate_company_id($conn);
require_once '../includes/company_group_helper.php';
require_once '../includes/multi_branch_helper.php';
require_once '../includes/air_ticket_helper.php';
require_once '../includes/stock_module_helper.php';
require_once '../includes/lead_management_helper.php';
require_once '../includes/bill_reminder_helper.php';
require_once '../includes/partner_shop_flag_helper.php';
require_once '../includes/negative_stock_helper.php';
require_once '../includes/qty_unit_helper.php';
require_once '../includes/do_sales_helper.php';
require_once '../includes/product_location_helper.php';
require_once '../includes/route_sales_helper.php';
require_once '../includes/ledger_document_helper.php';
require_once '../includes/branch_helper.php';

require_super_admin_user();
bill_reminder_ensure_columns($conn);
ensure_company_bill_payment_references_table($conn);
require_once '../includes/eshop_helper.php';
ensure_eshop_table($conn);
if(empty($_SESSION['eshop_csrf'])) $_SESSION['eshop_csrf'] = bin2hex(random_bytes(32));
ensure_multi_branch_column($conn);
ensure_partner_shop_flag_column($conn);
ensure_negative_stock_column($conn);
qty_unit_ensure_columns($conn);
do_sales_schema($conn);
product_location_schema($conn);
route_sales_schema($conn);
require_once '../includes/invoice_edit_any_helper.php';
require_once '../includes/product_expiry_helper.php';
require_once '../includes/product_purchase_details_helper.php';
// Product options (Expired Product, Purchase Details, Product Serial / Warranty): the company list reads their columns.
ensure_product_management_columns($conn);
product_form_options($conn, 0);
// Invoice options (Sale by Model, Bill No. as Invoice No., Sale from any Branch): their columns too.
require_once '../includes/sale_by_model_helper.php';
require_once '../includes/custom_doc_no_helper.php';
require_once '../includes/sale_any_branch_helper.php';
sale_by_model_schema($conn);
custom_doc_no_schema($conn);
sale_any_branch_schema($conn);
// Create Invoice(CB): its column too.
require_once '../includes/invoice_cash_box_helper.php';
invoice_cash_box_menu_schema($conn);
invoice_edit_any_schema($conn);
// Company profile website (also made by the company's Profile page).
$sa_website_column = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'website'");
if ($sa_website_column && mysqli_num_rows($sa_website_column) === 0) mysqli_query($conn, "ALTER TABLE users ADD COLUMN website VARCHAR(255) NOT NULL DEFAULT ''");
// Ledger Documents: checked here every time (not cached), as the company list reads the column.
$ld_column = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'ledger_documents_enabled'");
if ($ld_column && mysqli_num_rows($ld_column) === 0) {
    mysqli_query($conn, "ALTER TABLE users ADD COLUMN ledger_documents_enabled TINYINT(1) NOT NULL DEFAULT 0");
}
ensure_air_ticket_column($conn);
ensure_stock_module_feature_column($conn);
if (empty($_SESSION['multi_branch_csrf'])) {
    $_SESSION['multi_branch_csrf'] = bin2hex(random_bytes(32));
}
if (empty($_SESSION['admin_access_csrf'])) {
    $_SESSION['admin_access_csrf'] = bin2hex(random_bytes(32));
}
ensure_all_admin_invoice_charges($conn);
ensure_company_setting_columns($conn);
ensure_sms_marketing_columns($conn);
ensure_email_verification_columns($conn);
ensure_signup_message_settings_table($conn);
ensure_restaurant_tables_table($conn);
printing_ensure_column($conn);
ensure_pricing_plan_visibility_column($conn);

function ensure_super_admin_company_type_column($conn)
{
    ensure_company_setting_columns($conn);
}

ensure_super_admin_company_type_column($conn);
// Index for counting each company's managers (and their logins) as companies grow.
if(schema_once('super_admin_users_owner_index')){
    try{
        $sa_owner_index = mysqli_query($conn, "SHOW INDEX FROM users WHERE Column_name='owner_id'");
        if($sa_owner_index && mysqli_num_rows($sa_owner_index) === 0){
            mysqli_query($conn, "ALTER TABLE users ADD INDEX idx_users_owner_id (owner_id)");
        }
    }catch(Throwable $e){
    }
}

if(isset($_GET['download_leads'])){
    $company_id = (int)$_GET['download_leads'];
    if($company_id <= 0){
        header('Location: ' . app_path('super_admin/index.php'));
        exit;
    }

    ensure_lead_management_table($conn);
    $company_stmt = mysqli_prepare($conn, "SELECT name FROM users WHERE id=? AND role='admin' LIMIT 1");
    mysqli_stmt_bind_param($company_stmt, 'i', $company_id);
    mysqli_stmt_execute($company_stmt);
    $company = mysqli_fetch_assoc(mysqli_stmt_get_result($company_stmt));
    if(!$company){
        header('Location: ' . app_path('super_admin/index.php'));
        exit;
    }

    $leads_stmt = mysqli_prepare($conn, "SELECT id, name, phone FROM leads WHERE user_id=? ORDER BY id ASC");
    mysqli_stmt_bind_param($leads_stmt, 'i', $company_id);
    mysqli_stmt_execute($leads_stmt);
    $leads = mysqli_stmt_get_result($leads_stmt);
    $filename = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)$company['name']);
    $filename = trim($filename, '-') ?: 'company';

    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '-leads.xls"');
    header('Cache-Control: max-age=0');
    echo "\xEF\xBB\xBF";
    echo '<table border="1"><thead><tr><th>Lead Id</th><th>Name</th><th>Phone</th></tr></thead><tbody>';
    while($lead = mysqli_fetch_assoc($leads)){
        echo '<tr><td>' . (int)$lead['id'] . '</td><td>' . htmlspecialchars((string)$lead['name'], ENT_QUOTES, 'UTF-8') . '</td><td style="mso-number-format:\\@;">' . htmlspecialchars((string)$lead['phone'], ENT_QUOTES, 'UTF-8') . '</td></tr>';
    }
    echo '</tbody></table>';
    exit;
}

function ensure_pricing_plan_request_table($conn)
{
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS pricing_plan_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        plan_id INT NOT NULL,
        admin_user_id INT NOT NULL,
        admin_name VARCHAR(255) NOT NULL DEFAULT '',
        admin_email VARCHAR(255) NOT NULL DEFAULT '',
        admin_phone VARCHAR(100) NOT NULL DEFAULT '',
        request_status ENUM('waiting','approved','rejected') NOT NULL DEFAULT 'waiting',
        requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_pricing_request_plan (plan_id),
        INDEX idx_pricing_request_admin (admin_user_id),
        INDEX idx_pricing_request_status (request_status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

ensure_pricing_plan_request_table($conn);
ensure_company_delete_backups_table($conn);

$trial_manager_limit = 2;
$trial_product_limit = 15;
$trial_invoice_limit = 150;
$trial_sms_quota = 5;
$trial_date_format = 'd-m-Y';
$unlimited_limit_value = 999999999;

$message = '';
$message_type = '';

if(isset($_SESSION['super_admin_flash_message'])){
    $message = (string)$_SESSION['super_admin_flash_message'];
    $message_type = (string)($_SESSION['super_admin_flash_type'] ?? 'success');
    unset($_SESSION['super_admin_flash_message'], $_SESSION['super_admin_flash_type']);
}

function super_admin_redirect_self()
{
    // Back to the same list page, search and filters the save was made from.
    parse_str((string)($_SERVER['QUERY_STRING'] ?? ''), $query);
    $keep = array_intersect_key($query, array_flip(['card', 'type', 'mb', 'br', 'eshop', 'q', 'per', 'pg']));
    header("Location: " . app_path('super_admin/index.php') . ($keep ? '?' . http_build_query($keep) : ''));
    exit;
}

function super_admin_flash_and_redirect($message, $type = 'success')
{
    $_SESSION['super_admin_flash_message'] = (string)$message;
    $_SESSION['super_admin_flash_type'] = (string)$type;
    super_admin_redirect_self();
}

function super_admin_send_company_verify_email($conn, $company_row)
{
    if(!is_array($company_row)){
        return [false, 'Company not found.'];
    }

    $company_id = (int)($company_row['id'] ?? 0);
    $company_name = trim((string)($company_row['name'] ?? ''));
    $company_email = trim((string)($company_row['email'] ?? ''));

    if($company_id <= 0 || $company_name === '' || $company_email === ''){
        return [false, 'Company information is incomplete.'];
    }

    if(!filter_var($company_email, FILTER_VALIDATE_EMAIL)){
        return [false, 'Valid email is required before sending verify link.'];
    }

    $verification_token = email_verification_create_token();
    $verification_token_hash = email_verification_hash($verification_token);
    $verification_expires_at = email_verification_expiry();

    $update_stmt = mysqli_prepare(
        $conn,
        "UPDATE users
         SET email_verified=0,
             email_verified_at=NULL,
             email_verification_token_hash=?,
             email_verification_expires_at=?,
             status='pending_verification'
         WHERE id=?
         AND role='admin'
         LIMIT 1"
    );

    if(!$update_stmt){
        return [false, 'Verification link could not be prepared.'];
    }

    mysqli_stmt_bind_param(
        $update_stmt,
        "ssi",
        $verification_token_hash,
        $verification_expires_at,
        $company_id
    );

    if(!mysqli_stmt_execute($update_stmt)){
        return [false, 'Verification link could not be prepared.'];
    }

    $signup_settings = signup_message_settings($conn);
    $verification_url = app_url('verify_email.php?token=' . urlencode($verification_token));
    $placeholders = [
        'name' => $company_name,
        'company' => $company_name,
        'email' => $company_email,
        'phone' => trim((string)($company_row['phone'] ?? '')),
        'verification_link' => $verification_url,
        'login_link' => app_url('login.php'),
        'customer_service' => '+8801977592783',
    ];

    $subject = signup_message_apply_placeholders(
        $signup_settings['email_subject'] ?? 'Verify your You2 Biz email',
        $placeholders
    );
    $body = signup_message_apply_placeholders(
        $signup_settings['email_message'] ?? '',
        $placeholders
    );

    $send_result = smtp_send_mail(
        $company_email,
        $company_name,
        $subject,
        signup_message_email_html($body)
    );

    if(!is_array($send_result) || empty($send_result[0])){
        return [false, 'Verify email could not be sent.'];
    }

    return [true, 'Verification link sent successfully.'];
}

function super_admin_valid_table_name($table)
{
    return preg_match('/^[A-Za-z0-9_]+$/', $table) === 1;
}

function super_admin_table_has_column($conn, $table, $column)
{
    if(!super_admin_valid_table_name($table) || !super_admin_valid_table_name($column)){
        return false;
    }

    $column = mysqli_real_escape_string($conn, $column);
    $result = mysqli_query($conn, "SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");

    return $result && mysqli_num_rows($result) > 0;
}

function super_admin_delete_by_ids($conn, $table, $column, $ids)
{
    if(!super_admin_valid_table_name($table) || !super_admin_valid_table_name($column)){
        return false;
    }

    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

    if(empty($ids) || !super_admin_table_has_column($conn, $table, $column)){
        return true;
    }

    $id_list = implode(',', $ids);

    return mysqli_query($conn, "DELETE FROM `{$table}` WHERE `{$column}` IN ({$id_list})");
}

function super_admin_delete_by_value($conn, $table, $column, $value)
{
    if(!super_admin_valid_table_name($table) || !super_admin_valid_table_name($column)){
        return false;
    }

    if(!super_admin_table_has_column($conn, $table, $column)){
        return true;
    }

    $value = (int)$value;

    return mysqli_query($conn, "DELETE FROM `{$table}` WHERE `{$column}`={$value}");
}

function super_admin_delete_company($conn, $company_id)
{
    $company_id = (int)$company_id;

    if($company_id <= 0){
        return [false, 'Invalid company selected.'];
    }

    $company_stmt = mysqli_prepare(
        $conn,
        "SELECT id
         FROM users
         WHERE id=?
         AND role='admin'
         LIMIT 1"
    );

    if(!$company_stmt){
        return [false, 'Delete failed.'];
    }

    mysqli_stmt_bind_param($company_stmt, "i", $company_id);
    mysqli_stmt_execute($company_stmt);
    $company_result = mysqli_stmt_get_result($company_stmt);

    if(!$company_result || mysqli_num_rows($company_result) === 0){
        return [false, 'Company not found.'];
    }

    $user_ids = [$company_id];
    $manager_result = mysqli_query(
        $conn,
        "SELECT id
         FROM users
         WHERE owner_id={$company_id}
         AND role='manager'"
    );

    while($manager_result && $manager = mysqli_fetch_assoc($manager_result)){
        $user_ids[] = (int)$manager['id'];
    }

    @set_time_limit(300);

    // Every uploaded file of the company (photos, logos, banners, seals...), found before
    // its rows disappear and removed from disk once the delete is committed.
    $company_files = company_files_collect($conn, $company_id, $user_ids);
    $id_list = implode(',', array_map('intval', $user_ids));

    mysqli_begin_transaction($conn);

    try{
        $child_deletes = [
            "DELETE FROM invoice_item_allocations
             WHERE invoice_item_id IN (
                SELECT id
                FROM invoice_items
                WHERE invoice_id IN (SELECT id FROM invoices WHERE user_id={$company_id})
             )",
            "DELETE FROM invoice_charges
             WHERE invoice_id IN (SELECT id FROM invoices WHERE user_id={$company_id})",
            "DELETE FROM invoice_items
             WHERE invoice_id IN (SELECT id FROM invoices WHERE user_id={$company_id})",
            "DELETE FROM purchase_items
             WHERE purchase_id IN (SELECT id FROM purchases WHERE user_id={$company_id})",
            "DELETE FROM support_ticket_replies
             WHERE ticket_id IN (
                SELECT id
                FROM support_tickets
                WHERE admin_user_id={$company_id}
             )",
        ];

        foreach($child_deletes as $sql){
            if(!mysqli_query($conn, $sql)){
                throw new Exception(mysqli_error($conn));
            }
        }

        // Child rows that carry no owner column of their own: [child, link column, parent, parent owner filter].
        $optional_child_deletes = [
            ['activity_notification_reads', 'notification_id', 'activity_notifications', "user_id IN ({$id_list})"],
            ['booking_invoice_charges', 'booking_invoice_id', 'booking_invoices', "user_id IN ({$id_list})"],
            ['eshop_cancellations', 'order_id', 'eshop_orders', "company_id={$company_id}"],
            ['eshop_delivery_history', 'order_id', 'eshop_orders', "company_id={$company_id}"],
            ['eshop_delivery', 'order_id', 'eshop_orders', "company_id={$company_id}"],
            ['purchase_return_items', 'return_id', 'purchase_returns', "user_id IN ({$id_list})"],
            ['sales_refund_items', 'refund_id', 'sales_refunds', "user_id IN ({$id_list})"],
            ['stock_damage_return_items', 'damage_return_id', 'stock_damage_returns', "user_id IN ({$id_list})"],
            ['stock_distribution_items', 'distribution_id', 'stock_distributions', "user_id IN ({$id_list})"],
        ];

        foreach($optional_child_deletes as [$child_table, $link_column, $parent_table, $owner_filter]){
            if(!super_admin_table_has_column($conn, $child_table, $link_column) || !super_admin_table_has_column($conn, $parent_table, 'id')){
                continue;
            }

            if(!mysqli_query($conn, "DELETE FROM `{$child_table}` WHERE `{$link_column}` IN (SELECT id FROM `{$parent_table}` WHERE {$owner_filter})")){
                throw new Exception(mysqli_error($conn));
            }
        }

        $tables_result = mysqli_query($conn, "SHOW TABLES");

        while($tables_result && $table_row = mysqli_fetch_row($tables_result)){
            $table = $table_row[0];

            // The safety backup list and the Admin Access log are kept on purpose.
            if(in_array($table, ['users', 'company_delete_backups', 'super_admin_access_log'], true) || !super_admin_valid_table_name($table)){
                continue;
            }

            if(super_admin_table_has_column($conn, $table, 'user_id')){
                if(!super_admin_delete_by_ids($conn, $table, 'user_id', $user_ids)){
                    throw new Exception(mysqli_error($conn));
                }
            }

            // E-shop, Parking and bill references are owned through company_id.
            if(super_admin_table_has_column($conn, $table, 'company_id')){
                if(!super_admin_delete_by_value($conn, $table, 'company_id', $company_id)){
                    throw new Exception(mysqli_error($conn));
                }
            }
        }

        $admin_id_tables = [
            'pricing_plan_requests',
            'support_tickets',
        ];

        foreach($admin_id_tables as $table){
            if(!super_admin_delete_by_value($conn, $table, 'admin_user_id', $company_id)){
                throw new Exception(mysqli_error($conn));
            }
        }

        if(!mysqli_query($conn, "DELETE FROM users WHERE owner_id={$company_id} AND role='manager'")){
            throw new Exception(mysqli_error($conn));
        }

        if(!mysqli_query($conn, "DELETE FROM users WHERE id={$company_id} AND role='admin'")){
            throw new Exception(mysqli_error($conn));
        }

        mysqli_commit($conn);

        [$files_removed, $bytes_freed, $files_kept, $files_failed] = company_files_remove($conn, $company_files, $company_id);
        $message = 'Company and all related data deleted. '
            . number_format($files_removed) . ' uploaded file(s) removed, '
            . company_files_format_bytes($bytes_freed) . ' disk space freed.';

        if($files_kept > 0){
            $message .= ' ' . number_format($files_kept) . ' file(s) kept because another company still uses them.';
        }

        if($files_failed > 0){
            $message .= ' ' . number_format($files_failed) . ' file(s) could not be removed (check folder permissions).';
        }

        return [true, $message];
    }catch(Exception $e){
        mysqli_rollback($conn);

        return [false, 'Delete failed: ' . $e->getMessage()];
    }
}

function super_admin_activate_requested_plan($conn, $request_id, $unlimited_limit_value)
{
    $request_id = (int)$request_id;

    if($request_id <= 0){
        return [false, 'Invalid subscription request.'];
    }

    $stmt = mysqli_prepare(
        $conn,
        "SELECT pricing_plan_requests.id,
                pricing_plan_requests.admin_user_id,
                pricing_plan_requests.plan_id,
                pricing_plan_requests.request_status,
                pricing_plans.plan_name
         FROM pricing_plan_requests
         LEFT JOIN pricing_plans
            ON pricing_plans.id = pricing_plan_requests.plan_id
         WHERE pricing_plan_requests.id=?
         LIMIT 1"
    );

    if(!$stmt){
        return [false, 'Subscription request could not be loaded.'];
    }

    mysqli_stmt_bind_param($stmt, "i", $request_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $request = $result ? mysqli_fetch_assoc($result) : null;
    mysqli_stmt_close($stmt);

    if(!$request){
        return [false, 'Subscription request not found.'];
    }

    if(($request['request_status'] ?? '') === 'approved'){
        return [true, 'Requested package is already active.'];
    }

    $company_id = (int)($request['admin_user_id'] ?? 0);
    $plan_name = trim((string)($request['plan_name'] ?? ''));

    if($company_id <= 0 || $plan_name === ''){
        return [false, 'Requested package information is incomplete.'];
    }

    mysqli_begin_transaction($conn);

    try{
        $subscription_status = 'active';
        $company_status = 'active';
        $subscription_expires_at = null;

        $update_stmt = mysqli_prepare(
            $conn,
            "UPDATE users
             SET status=?,
                 subscription_plan=?,
                 subscription_status=?,
                 max_managers=?,
                 max_products=?,
                 max_invoices_monthly=?,
                 subscription_expires_at=?
             WHERE id=?
             AND role='admin'
             LIMIT 1"
        );

        if(!$update_stmt){
            throw new Exception(mysqli_error($conn));
        }

        mysqli_stmt_bind_param(
            $update_stmt,
            "sssiiisi",
            $company_status,
            $plan_name,
            $subscription_status,
            $unlimited_limit_value,
            $unlimited_limit_value,
            $unlimited_limit_value,
            $subscription_expires_at,
            $company_id
        );

        if(!mysqli_stmt_execute($update_stmt)){
            throw new Exception(mysqli_stmt_error($update_stmt));
        }

        mysqli_stmt_close($update_stmt);

        if(!mysqli_query(
            $conn,
            "UPDATE pricing_plan_requests
             SET request_status='rejected'
             WHERE admin_user_id={$company_id}
             AND request_status='waiting'
             AND id<>{$request_id}"
        )){
            throw new Exception(mysqli_error($conn));
        }

        if(!mysqli_query(
            $conn,
            "UPDATE pricing_plan_requests
             SET request_status='approved'
             WHERE id={$request_id}
             LIMIT 1"
        )){
            throw new Exception(mysqli_error($conn));
        }

        mysqli_commit($conn);

        return [true, 'Requested package activated successfully.'];
    }catch(Exception $e){
        mysqli_rollback($conn);

        return [false, 'Package activation failed. ' . $e->getMessage()];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $company_id = (int)($_POST['company_id'] ?? 0);
    $form_action = $_POST['form_action'] ?? 'update_company';

    if ($form_action === 'update_multi_branch') {
        if (!hash_equals($_SESSION['multi_branch_csrf'], (string)($_POST['csrf_token'] ?? ''))) {
            super_admin_flash_and_redirect('Invalid request. Please try again.', 'danger');
        }
        $enabled = (string)($_POST['multi_branch_enabled'] ?? '');
        if ($company_id <= 0 || !in_array($enabled, ['0', '1'], true)) {
            super_admin_flash_and_redirect('Invalid company or Multi Branch status.', 'danger');
        }
        $enabled = (int)$enabled;
        $stmt = mysqli_prepare($conn, "UPDATE users SET multi_branch_enabled=? WHERE id=? AND role='admin' LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'ii', $enabled, $company_id);
        if (!mysqli_stmt_execute($stmt)) {
            super_admin_flash_and_redirect('Unable to update Multi Branch.', 'danger');
        }
        super_admin_flash_and_redirect('Multi Branch is now ' . ($enabled ? 'Active.' : 'Inactive.'));
    }

    // Partner Shop: off by default; only an Inventory & Sales or Fashion Retail company can have it on.
    if ($form_action === 'update_partner_shop') {
        if (!hash_equals($_SESSION['multi_branch_csrf'], (string)($_POST['csrf_token'] ?? ''))) {
            super_admin_flash_and_redirect('Invalid request. Please try again.', 'danger');
        }
        $enabled = (string)($_POST['partner_shop_enabled'] ?? '');
        if ($company_id <= 0 || !in_array($enabled, ['0', '1'], true)) {
            super_admin_flash_and_redirect('Invalid company or Partner Shop status.', 'danger');
        }
        $enabled = (int)$enabled;
        $type_stmt = mysqli_prepare($conn, "SELECT company_type FROM users WHERE id=? AND role='admin' LIMIT 1");
        mysqli_stmt_bind_param($type_stmt, 'i', $company_id);
        mysqli_stmt_execute($type_stmt);
        $type_row = mysqli_fetch_assoc(mysqli_stmt_get_result($type_stmt));
        if (!$type_row) {
            super_admin_flash_and_redirect('Company not found.', 'danger');
        }
        if ($enabled && !in_array(normalize_company_type($type_row['company_type'] ?? ''), ['Stock Product', 'Fashion house'], true)) {
            super_admin_flash_and_redirect('Partner Shop is only for Inventory & Sales and Fashion Retail companies.', 'danger');
        }
        $stmt = mysqli_prepare($conn, "UPDATE users SET partner_shop_enabled=? WHERE id=? AND role='admin' LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'ii', $enabled, $company_id);
        if (!mysqli_stmt_execute($stmt)) {
            super_admin_flash_and_redirect('Unable to update Partner Shop.', 'danger');
        }
        super_admin_flash_and_redirect('Partner Shop is now ' . ($enabled ? 'Active.' : 'Inactive.'));
    }

    // Route Sales (wholesale van / route sheets): off by default; Inventory & Sales only.
    if ($form_action === 'update_route_sales') {
        if (!hash_equals($_SESSION['multi_branch_csrf'], (string)($_POST['csrf_token'] ?? ''))) {
            super_admin_flash_and_redirect('Invalid request. Please try again.', 'danger');
        }
        $enabled = (string)($_POST['route_sales_enabled'] ?? '');
        if ($company_id <= 0 || !in_array($enabled, ['0', '1'], true)) {
            super_admin_flash_and_redirect('Invalid company or Wholesale Distribution status.', 'danger');
        }
        $enabled = (int)$enabled;
        $type_row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT company_type FROM users WHERE id=" . (int)$company_id . " AND role='admin' LIMIT 1"));
        if (!$type_row) super_admin_flash_and_redirect('Company not found.', 'danger');
        if ($enabled && normalize_company_type($type_row['company_type'] ?? '') !== 'Stock Product') {
            super_admin_flash_and_redirect('Wholesale Distribution is only for Inventory & Sales companies.', 'danger');
        }
        mysqli_query($conn, 'UPDATE users SET route_sales_enabled=' . $enabled . ' WHERE id=' . (int)$company_id . " AND role='admin' LIMIT 1");
        super_admin_flash_and_redirect('Wholesale Distribution is now ' . ($enabled ? 'Active.' : 'Inactive.'));
    }

    // Sell at Zero Stock: off by default; only an Inventory & Sales or Fashion Retail company can have it on.
    if ($form_action === 'update_negative_stock') {
        if (!hash_equals($_SESSION['multi_branch_csrf'], (string)($_POST['csrf_token'] ?? ''))) {
            super_admin_flash_and_redirect('Invalid request. Please try again.', 'danger');
        }
        $enabled = (string)($_POST['negative_stock_enabled'] ?? '');
        if ($company_id <= 0 || !in_array($enabled, ['0', '1'], true)) {
            super_admin_flash_and_redirect('Invalid company or Sell at Zero Stock status.', 'danger');
        }
        $enabled = (int)$enabled;
        $type_stmt = mysqli_prepare($conn, "SELECT company_type FROM users WHERE id=? AND role='admin' LIMIT 1");
        mysqli_stmt_bind_param($type_stmt, 'i', $company_id);
        mysqli_stmt_execute($type_stmt);
        $type_row = mysqli_fetch_assoc(mysqli_stmt_get_result($type_stmt));
        if (!$type_row) {
            super_admin_flash_and_redirect('Company not found.', 'danger');
        }
        if ($enabled && !in_array(normalize_company_type($type_row['company_type'] ?? ''), ['Stock Product', 'Fashion house'], true)) {
            super_admin_flash_and_redirect('Sell at Zero Stock is only for Inventory & Sales and Fashion Retail companies.', 'danger');
        }
        $stmt = mysqli_prepare($conn, "UPDATE users SET negative_stock_enabled=? WHERE id=? AND role='admin' LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'ii', $enabled, $company_id);
        if (!mysqli_stmt_execute($stmt)) {
            super_admin_flash_and_redirect('Unable to update Sell at Zero Stock.', 'danger');
        }
        super_admin_flash_and_redirect('Sell at Zero Stock is now ' . ($enabled ? 'Active.' : 'Inactive.'));
    }

    // Sell by Pcs/Pair/Set: off by default; only an Inventory & Sales or Fashion Retail company can have it on.
    if ($form_action === 'update_qty_unit') {
        if (!hash_equals($_SESSION['multi_branch_csrf'], (string)($_POST['csrf_token'] ?? ''))) {
            super_admin_flash_and_redirect('Invalid request. Please try again.', 'danger');
        }
        $enabled = (string)($_POST['qty_unit_enabled'] ?? '');
        if ($company_id <= 0 || !in_array($enabled, ['0', '1'], true)) {
            super_admin_flash_and_redirect('Invalid company or Sell by Pcs/Pair/Set status.', 'danger');
        }
        $enabled = (int)$enabled;
        $type_stmt = mysqli_prepare($conn, "SELECT company_type FROM users WHERE id=? AND role='admin' LIMIT 1");
        mysqli_stmt_bind_param($type_stmt, 'i', $company_id);
        mysqli_stmt_execute($type_stmt);
        $type_row = mysqli_fetch_assoc(mysqli_stmt_get_result($type_stmt));
        if (!$type_row) {
            super_admin_flash_and_redirect('Company not found.', 'danger');
        }
        if ($enabled && !in_array(normalize_company_type($type_row['company_type'] ?? ''), ['Stock Product', 'Fashion house'], true)) {
            super_admin_flash_and_redirect('Sell by Pcs/Pair/Set is only for Inventory & Sales and Fashion Retail companies.', 'danger');
        }
        $stmt = mysqli_prepare($conn, "UPDATE users SET qty_unit_enabled=? WHERE id=? AND role='admin' LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'ii', $enabled, $company_id);
        if (!mysqli_stmt_execute($stmt)) {
            super_admin_flash_and_redirect('Unable to update Sell by Pcs/Pair/Set.', 'danger');
        }
        super_admin_flash_and_redirect('Sell by Pcs/Pair/Set is now ' . ($enabled ? 'Active.' : 'Inactive.'));
    }

    // Create Invoice(DO): off by default; only an Inventory & Sales company can have it on.
    if ($form_action === 'update_do_sales') {
        if (!hash_equals($_SESSION['multi_branch_csrf'], (string)($_POST['csrf_token'] ?? ''))) {
            super_admin_flash_and_redirect('Invalid request. Please try again.', 'danger');
        }
        $enabled = (string)($_POST['do_sales_enabled'] ?? '');
        if ($company_id <= 0 || !in_array($enabled, ['0', '1'], true)) {
            super_admin_flash_and_redirect('Invalid company or Create Invoice(DO) status.', 'danger');
        }
        $enabled = (int)$enabled;
        $type_stmt = mysqli_prepare($conn, "SELECT company_type FROM users WHERE id=? AND role='admin' LIMIT 1");
        mysqli_stmt_bind_param($type_stmt, 'i', $company_id);
        mysqli_stmt_execute($type_stmt);
        $type_row = mysqli_fetch_assoc(mysqli_stmt_get_result($type_stmt));
        if (!$type_row) {
            super_admin_flash_and_redirect('Company not found.', 'danger');
        }
        if ($enabled && normalize_company_type($type_row['company_type'] ?? '') !== 'Stock Product') {
            super_admin_flash_and_redirect('Create Invoice(DO) is only for Inventory & Sales companies.', 'danger');
        }
        $stmt = mysqli_prepare($conn, "UPDATE users SET do_sales_enabled=? WHERE id=? AND role='admin' LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'ii', $enabled, $company_id);
        if (!mysqli_stmt_execute($stmt)) {
            super_admin_flash_and_redirect('Unable to update Create Invoice(DO).', 'danger');
        }
        super_admin_flash_and_redirect('Create Invoice(DO) is now ' . ($enabled ? 'Active.' : 'Inactive.'));
    }

    // (Edit Any Invoice: removed 2026-12-27.)

    // Product options for Inventory & Sales: Expired Product, Purchase Details, Product Serial / Warranty.
    // Inactive by default; a company that already turned one on keeps it (same saved values as its Product Settings page).
    // Invoice options for Inventory & Sales: Sale by Model, Bill No. as Invoice No., Sale from any Branch.
    // Inactive by default; a company that already turned one on keeps it (same saved columns as before).
    if ($form_action === 'update_invoice_option') {
        if (!hash_equals($_SESSION['multi_branch_csrf'], (string)($_POST['csrf_token'] ?? ''))) {
            super_admin_flash_and_redirect('Invalid request. Please try again.', 'danger');
        }
        $labels = ['sale_by_model' => 'Sale by Model', 'custom_doc_no' => 'Bill No. as Invoice No.', 'sale_any_branch' => 'Sale from any Branch'];
        $option = (string)($_POST['invoice_option'] ?? '');
        $enabled = (string)($_POST['invoice_option_enabled'] ?? '');
        if ($company_id <= 0 || !isset($labels[$option]) || !in_array($enabled, ['0', '1'], true)) {
            super_admin_flash_and_redirect('Invalid company or invoice option.', 'danger');
        }
        $enabled = (int)$enabled;
        $type_row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT company_type FROM users WHERE id=" . (int)$company_id . " AND role='admin' LIMIT 1"));
        if (!$type_row) super_admin_flash_and_redirect('Company not found.', 'danger');
        if ($enabled && normalize_company_type($type_row['company_type'] ?? '') !== 'Stock Product') {
            super_admin_flash_and_redirect($labels[$option] . ' is only for Inventory & Sales companies.', 'danger');
        }
        // $option is one of the three keys above (also the column name).
        $stmt = mysqli_prepare($conn, "UPDATE users SET {$option}=? WHERE id=? AND role='admin' LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'ii', $enabled, $company_id);
        if (!mysqli_stmt_execute($stmt)) super_admin_flash_and_redirect('Unable to update ' . $labels[$option] . '.', 'danger');
        // Sale by Model is also Product Details (one switch): both are set together.
        if ($option === 'sale_by_model' && !product_form_options_save($conn, $company_id, ['purchase_details' => $enabled])) {
            super_admin_flash_and_redirect('Unable to update ' . $labels[$option] . '.', 'danger');
        }
        super_admin_flash_and_redirect($labels[$option] . ' is now ' . ($enabled ? 'Active.' : 'Inactive.'));
    }

    if ($form_action === 'update_product_option') {
        if (!hash_equals($_SESSION['multi_branch_csrf'], (string)($_POST['csrf_token'] ?? ''))) {
            super_admin_flash_and_redirect('Invalid request. Please try again.', 'danger');
        }
        $labels = ['expiry' => 'Expired Product', 'serial' => 'Product Serial/Warranty/Service', 'location' => 'Product Location']; // Product Details: part of Sale by Model
        $option = (string)($_POST['product_option'] ?? '');
        $enabled = (string)($_POST['product_option_enabled'] ?? '');
        if ($company_id <= 0 || !isset($labels[$option]) || !in_array($enabled, ['0', '1'], true)) {
            super_admin_flash_and_redirect('Invalid company or product option.', 'danger');
        }
        $enabled = (int)$enabled;
        $type_row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT company_type FROM users WHERE id=" . (int)$company_id . " AND role='admin' LIMIT 1"));
        if (!$type_row) super_admin_flash_and_redirect('Company not found.', 'danger');
        if ($enabled && normalize_company_type($type_row['company_type'] ?? '') !== 'Stock Product') {
            super_admin_flash_and_redirect($labels[$option] . ' is only for Inventory & Sales companies.', 'danger');
        }
        if ($option === 'expiry') {
            $value = $enabled ? 'active' : 'inactive';
            $stmt = mysqli_prepare($conn, "UPDATE users SET product_expiry_option=? WHERE id=? AND role='admin' LIMIT 1");
            mysqli_stmt_bind_param($stmt, 'si', $value, $company_id);
            $saved = mysqli_stmt_execute($stmt);
        } else {
            $saved = product_form_options_save($conn, $company_id, [$option => $enabled]);
        }
        if (!$saved) super_admin_flash_and_redirect('Unable to update ' . $labels[$option] . '.', 'danger');
        super_admin_flash_and_redirect($labels[$option] . ' is now ' . ($enabled ? 'Active.' : 'Inactive.'));
    }

    // Create Invoice(CB): the Sales menu has Create Invoice(CB) in place of Create Invoice. Off by default.
    if ($form_action === 'update_cash_box_invoice') {
        if (!hash_equals($_SESSION['multi_branch_csrf'], (string)($_POST['csrf_token'] ?? ''))) {
            super_admin_flash_and_redirect('Invalid request. Please try again.', 'danger');
        }
        $enabled = (string)($_POST['invoice_cash_box_enabled'] ?? '');
        if ($company_id <= 0 || !in_array($enabled, ['0', '1'], true)) {
            super_admin_flash_and_redirect('Invalid company or Create Invoice(CB) status.', 'danger');
        }
        $enabled = (int)$enabled;
        $stmt = mysqli_prepare($conn, "UPDATE users SET invoice_cash_box_enabled=? WHERE id=? AND role='admin' LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'ii', $enabled, $company_id);
        if (!mysqli_stmt_execute($stmt)) super_admin_flash_and_redirect('Unable to update Create Invoice(CB).', 'danger');
        super_admin_flash_and_redirect('Create Invoice(CB) is now ' . ($enabled ? 'Active.' : 'Inactive.'));
    }

    // Ledger Documents (customer, vendor and staff ledger files): off until turned on here.
    if ($form_action === 'update_ledger_documents') {
        if (!hash_equals($_SESSION['multi_branch_csrf'], (string)($_POST['csrf_token'] ?? ''))) {
            super_admin_flash_and_redirect('Invalid request. Please try again.', 'danger');
        }
        $enabled = (string)($_POST['ledger_documents_enabled'] ?? '');
        if ($company_id <= 0 || !in_array($enabled, ['0', '1'], true)) {
            super_admin_flash_and_redirect('Invalid company or Ledger Documents status.', 'danger');
        }
        $enabled = (int)$enabled;
        $stmt = mysqli_prepare($conn, "UPDATE users SET ledger_documents_enabled=? WHERE id=? AND role='admin' LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'ii', $enabled, $company_id);
        if (!mysqli_stmt_execute($stmt)) {
            super_admin_flash_and_redirect('Unable to update Ledger Documents.', 'danger');
        }
        super_admin_flash_and_redirect('Ledger Documents is now ' . ($enabled ? 'Active.' : 'Inactive.'));
    }

    // Branch Brands: off by default; only Inventory & Sales / Fashion retail with Multi Branch.
    if ($form_action === 'update_branch_brands') {
        if (!hash_equals($_SESSION['multi_branch_csrf'], (string)($_POST['csrf_token'] ?? ''))) {
            super_admin_flash_and_redirect('Invalid request. Please try again.', 'danger');
        }
        $enabled = (string)($_POST['branch_brands_enabled'] ?? '');
        if ($company_id <= 0 || !in_array($enabled, ['0', '1'], true)) {
            super_admin_flash_and_redirect('Invalid company or Brand status.', 'danger');
        }
        $enabled = (int)$enabled;
        $type_stmt = mysqli_prepare($conn, "SELECT id FROM users WHERE id=? AND role='admin' LIMIT 1");
        mysqli_stmt_bind_param($type_stmt, 'i', $company_id);
        mysqli_stmt_execute($type_stmt);
        if (!mysqli_fetch_assoc(mysqli_stmt_get_result($type_stmt))) {
            super_admin_flash_and_redirect('Company not found.', 'danger');
        }
        if ($enabled && !branch_brands_available($conn, $company_id)) {
            super_admin_flash_and_redirect('Brands are only for Inventory & Sales or Fashion companies with Multi Branch active.', 'danger');
        }
        if (!branch_brands_set_enabled($conn, $company_id, $enabled)) {
            super_admin_flash_and_redirect('Unable to update Brands.', 'danger');
        }
        super_admin_flash_and_redirect('Branch Brands are now ' . ($enabled ? 'Active.' : 'Inactive.'));
    }


    if ($form_action === 'update_bill_reminder') {
        $bill_reminder_enabled = isset($_POST['bill_reminder_enabled']) ? 1 : 0;
        $bill_reminder_date_input = trim((string)($_POST['bill_reminder_start_date'] ?? ''));
        $service_charge_amount = max(0, (float)($_POST['service_charge_amount'] ?? 0));

        if ($company_id <= 0) {
            super_admin_flash_and_redirect('Invalid company selected.', 'danger');
        }

        if ($bill_reminder_date_input !== '' && !DateTimeImmutable::createFromFormat('!Y-m-d', $bill_reminder_date_input)) {
            super_admin_flash_and_redirect('Please select a valid bill date.', 'danger');
        }

        // The calendar date is the first bill; its day repeats every month.
        [$bill_reminder_day, $bill_reminder_start_date] = bill_reminder_resolve_start($conn, $company_id, $bill_reminder_date_input);

        if ($bill_reminder_enabled && !$bill_reminder_start_date) {
            super_admin_flash_and_redirect('Please select the bill date.', 'danger');
        }
        $stmt = mysqli_prepare(
            $conn,
            "UPDATE users
             SET bill_reminder_enabled=?,
                 bill_reminder_day=?,
                 service_charge_amount=?,
                 bill_reminder_start_date=?
             WHERE id=?
             AND role='admin'
             LIMIT 1"
        );
        mysqli_stmt_bind_param($stmt, 'iidsi', $bill_reminder_enabled, $bill_reminder_day, $service_charge_amount, $bill_reminder_start_date, $company_id);

        if (!mysqli_stmt_execute($stmt)) {
            super_admin_flash_and_redirect('Bill reminder settings could not be updated.', 'danger');
        }

        $saved_message = 'Bill reminder settings updated successfully.';

        if ($bill_reminder_date_input !== '' && $bill_reminder_start_date !== $bill_reminder_date_input) {
            $saved_message .= ' That month is already paid, so the first bill is ' . date('d-m-Y', strtotime($bill_reminder_start_date)) . '.';
        }

        super_admin_flash_and_redirect($saved_message);
    }

    if($form_action === 'update_company_type'){
        $company_type = trim((string)($_POST['company_type'] ?? ''));

        if($company_id <= 0){
            super_admin_flash_and_redirect('Invalid company selected.', 'danger');
        }

        if(!valid_company_type($company_type)){
            super_admin_flash_and_redirect('Please select company type.', 'danger');
        }

        $company_type = normalize_company_type($company_type);

        $stock_enabled = company_type_uses_stock_products($company_type) ? 1 : 0;
        $table_enabled = $company_type === 'Restaurant & Cafe' ? 1 : 0;
        $type_stmt = mysqli_prepare(
            $conn,
            "UPDATE users
             SET company_type=?, fifo_enabled=?, table_system_enabled=?
             WHERE id=?
             AND role='admin'
             LIMIT 1"
        );

        if(!$type_stmt){
            super_admin_flash_and_redirect('Company type update failed.', 'danger');
        }

        mysqli_stmt_bind_param($type_stmt, 'siii', $company_type, $stock_enabled, $table_enabled, $company_id);

        if(mysqli_stmt_execute($type_stmt)){
            if($company_type === 'Travel Agency'){
                // Service types, client passport fields and Dummy Air Ticket, once per company.
                require_once '../includes/travel_agency_helper.php';
                travel_agency_setup_company($conn, $company_id);
            }
            super_admin_flash_and_redirect('Company type updated successfully.', 'success');
        }

        super_admin_flash_and_redirect('Company type update failed.', 'danger');
    }elseif($form_action === 'update_single_user_license'){
        $license_status = strtolower(trim((string)($_POST['license_status'] ?? 'inactive'))) === 'active'
            ? 'active'
            : 'inactive';
        $license_company_id = (int)($_POST['license_company_id'] ?? 0);
        $license_site_title = trim((string)($_POST['license_site_title'] ?? ''));
        $license_slogan = trim((string)($_POST['license_slogan'] ?? ''));

        if($license_status === 'active'){
            if($license_company_id <= 0){
                super_admin_flash_and_redirect('Please select a company for single user licence.', 'danger');
            }

            $company_check_stmt = mysqli_prepare(
                $conn,
                "SELECT id FROM users WHERE id=? AND role='admin' LIMIT 1"
            );

            mysqli_stmt_bind_param($company_check_stmt, 'i', $license_company_id);
            mysqli_stmt_execute($company_check_stmt);
            $company_check = mysqli_fetch_assoc(mysqli_stmt_get_result($company_check_stmt));

            if(!$company_check){
                super_admin_flash_and_redirect('Selected company was not found.', 'danger');
            }

            if($license_site_title === ''){
                super_admin_flash_and_redirect('Site title is required.', 'danger');
            }

            if($license_slogan === ''){
                super_admin_flash_and_redirect('Company slogan is required.', 'danger');
            }
        }

        [$logo_ok, $logo_file, $logo_uploaded, $logo_error] = branding_upload_file(
            $conn,
            'license_logo',
            'single_user_license_logo_file',
            'single-user-logo',
            false
        );

        if(!$logo_ok){
            super_admin_flash_and_redirect($logo_error ?: 'Logo could not be uploaded.', 'danger');
        }

        if($license_status === 'active' && trim((string)$logo_file) === ''){
            super_admin_flash_and_redirect('Logo is required for single user licence.', 'danger');
        }

        system_settings_save_many($conn, [
            'single_user_license_status' => $license_status,
            'single_user_license_company_id' => (string)$license_company_id,
            'single_user_license_site_title' => $license_site_title,
            'single_user_license_slogan' => $license_slogan,
        ]);

        if($license_status === 'active'){
            $subscription_plan = 'Basic';
            $subscription_status = 'active';
            $company_status = 'active';
            $subscription_expires_at = null;

            $license_subscription_stmt = mysqli_prepare(
                $conn,
                "UPDATE users
                 SET status=?,
                     subscription_plan=?,
                     subscription_status=?,
                     max_managers=?,
                     max_products=?,
                     max_invoices_monthly=?,
                     subscription_expires_at=?,
                     table_system_enabled=1
                 WHERE id=?
                 AND role='admin'
                 LIMIT 1"
            );

            if($license_subscription_stmt){
                mysqli_stmt_bind_param(
                    $license_subscription_stmt,
                    'sssiiisi',
                    $company_status,
                    $subscription_plan,
                    $subscription_status,
                    $unlimited_limit_value,
                    $unlimited_limit_value,
                    $unlimited_limit_value,
                    $subscription_expires_at,
                    $license_company_id
                );
                mysqli_stmt_execute($license_subscription_stmt);
            }

            mysqli_query(
                $conn,
                "UPDATE pricing_plan_requests
                 SET request_status='approved'
                 WHERE admin_user_id={$license_company_id}
                 AND request_status='waiting'"
            );
        }

        super_admin_flash_and_redirect(
            $license_status === 'active'
                ? 'Single user licence activated successfully.'
                : 'Single user licence inactive. Default public branding restored.',
            'success'
        );
    }elseif($form_action === 'create_company'){
        $company_name = trim((string)($_POST['company_name'] ?? ''));
        $company_type = trim((string)($_POST['company_type'] ?? ''));
        $company_email = trim((string)($_POST['company_email'] ?? ''));
        $company_phone = trim((string)($_POST['company_phone'] ?? ''));
        $company_password = (string)($_POST['company_password'] ?? '');

        if($company_name === ''){
            super_admin_flash_and_redirect('Company or account name is required.', 'danger');
        }

        if(!valid_company_type($company_type)){
            super_admin_flash_and_redirect('Please select company type.', 'danger');
        }

        if(!filter_var($company_email, FILTER_VALIDATE_EMAIL)){
            super_admin_flash_and_redirect('Please enter a valid company email address.', 'danger');
        }

        if($company_phone === ''){
            super_admin_flash_and_redirect('Company phone number is required.', 'danger');
        }

        if(strlen($company_password) < 6){
            super_admin_flash_and_redirect('Password must contain at least 6 characters.', 'danger');
        }

        $duplicate_message = contact_duplicate_message_in_table(
            $conn,
            'users',
            'Company',
            'email',
            $company_email,
            0,
            0
        );
        if($duplicate_message === ''){
            $duplicate_message = contact_duplicate_message_in_table(
                $conn,
                'users',
                'Company',
                'phone',
                $company_phone,
                0,
                0
            );
        }

        if($duplicate_message !== ''){
            super_admin_flash_and_redirect($duplicate_message, 'danger');
        }

        $company_type = normalize_company_type($company_type);
        $stock_enabled = company_type_uses_stock_products($company_type) ? 1 : 0;
        $password_hash = password_hash($company_password, PASSWORD_DEFAULT);
        $avatar = branding_company_default_avatar_filename($conn);
        $create_stmt = mysqli_prepare(
            $conn,
            "INSERT INTO users
                (name, company_type, fifo_enabled, email, phone, password, role, status, avatar, email_verified, email_verified_at)
             VALUES (?, ?, ?, ?, ?, ?, 'admin', 'active', ?, 1, NOW())"
        );

        if(!$create_stmt){
            super_admin_flash_and_redirect('Company could not be created.', 'danger');
        }

        mysqli_stmt_bind_param(
            $create_stmt,
            'ssissss',
            $company_name,
            $company_type,
            $stock_enabled,
            $company_email,
            $company_phone,
            $password_hash,
            $avatar
        );

        if(!mysqli_stmt_execute($create_stmt)){
            mysqli_stmt_close($create_stmt);
            super_admin_flash_and_redirect('Company could not be created.', 'danger');
        }

        $new_company_id = (int)mysqli_insert_id($conn);
        mysqli_stmt_close($create_stmt);

        $safe_avatar = mysqli_real_escape_string($conn, $avatar);
        $default_printing_option = mysqli_real_escape_string($conn, printing_default_user_value($conn, 'printing_option', 'general'));
        $default_seal = mysqli_real_escape_string($conn, basename((string)printing_default_user_value($conn, 'company_seal_file', printing_default_company_seal_filename())));
        $default_paid_seal = mysqli_real_escape_string($conn, basename((string)printing_default_user_value($conn, 'paid_seal_file', printing_default_paid_seal_filename())));

        mysqli_query($conn, "UPDATE users SET
            owner_id={$new_company_id},
            avatar='{$safe_avatar}',
            printing_option='{$default_printing_option}',
            company_seal_file='{$default_seal}',
            paid_seal_file='{$default_paid_seal}',
            subscription_plan='Trial',
            subscription_status='trial',
            max_managers={$trial_manager_limit},
            max_products={$trial_product_limit},
            max_invoices_monthly={$trial_invoice_limit},
            subscription_expires_at=DATE_ADD(created_at, INTERVAL 30 DAY),
            date_format='{$trial_date_format}'
            WHERE id={$new_company_id} LIMIT 1");

        ensure_default_product_categories($conn, $new_company_id);
        ensure_default_invoice_charges($conn, $new_company_id);
        ensure_default_cash_wallet($conn, $new_company_id);
        if (normalize_company_type($company_type) === 'Travel Agency') {
            // Default service types, packages and client passport fields.
            require_once '../includes/travel_agency_helper.php';
            travel_agency_setup_company($conn, $new_company_id);
        }

        super_admin_flash_and_redirect('Company created and verified successfully.', 'success');
    }elseif($form_action === 'approve_request'){
        $request_id = (int)($_POST['request_id'] ?? 0);
        [$approved, $approve_message] = super_admin_activate_requested_plan($conn, $request_id, $unlimited_limit_value);
        super_admin_flash_and_redirect($approve_message, $approved ? 'success' : 'danger');
    }elseif($form_action === 'delete_request'){
        $request_id = (int)($_POST['request_id'] ?? 0);

        if($request_id <= 0){
            super_admin_flash_and_redirect('Invalid subscription request.', 'danger');
        }else{
            $request_stmt = mysqli_prepare(
                $conn,
                "DELETE FROM pricing_plan_requests
                 WHERE id=?
                 LIMIT 1"
            );

            if($request_stmt){
                mysqli_stmt_bind_param($request_stmt, "i", $request_id);

                if(mysqli_stmt_execute($request_stmt) && mysqli_stmt_affected_rows($request_stmt) > 0){
                    super_admin_flash_and_redirect('Subscription request deleted successfully.', 'success');
                }else{
                    super_admin_flash_and_redirect('Subscription request could not be deleted.', 'danger');
                }

                mysqli_stmt_close($request_stmt);
            }else{
                super_admin_flash_and_redirect('Subscription request could not be deleted.', 'danger');
            }
        }
    }elseif($form_action === 'update_contact'){
        $company_name = trim((string)($_POST['company_name'] ?? ''));
        $company_email = trim((string)($_POST['company_email'] ?? ''));
        $company_phone = trim((string)($_POST['company_phone'] ?? ''));
        $company_password = (string)($_POST['company_password'] ?? '');
        $company_password_confirm = (string)($_POST['company_password_confirm'] ?? '');
        $password_reset_requested = $company_password !== '' || $company_password_confirm !== '';

        if($company_id <= 0){
            super_admin_flash_and_redirect('Invalid company selected.', 'danger');
        }

        if($company_name === ''){
            super_admin_flash_and_redirect('Company name is required.', 'danger');
        }

        if($company_email === '' || !filter_var($company_email, FILTER_VALIDATE_EMAIL)){
            super_admin_flash_and_redirect('Please enter a valid email address.', 'danger');
        }

        if($company_phone === ''){
            super_admin_flash_and_redirect('Company phone number is required.', 'danger');
        }

        if($password_reset_requested && strlen($company_password) < 6){
            super_admin_flash_and_redirect('New password must be at least 6 characters.', 'danger');
        }

        if($password_reset_requested && !hash_equals($company_password, $company_password_confirm)){
            super_admin_flash_and_redirect('New password and confirmation do not match.', 'danger');
        }

        $company_check_stmt = mysqli_prepare(
            $conn,
            "SELECT id, role
             FROM users
             WHERE id=?
             LIMIT 1"
        );

        if(!$company_check_stmt){
            super_admin_flash_and_redirect('Company check failed.', 'danger');
        }

        mysqli_stmt_bind_param($company_check_stmt, "i", $company_id);
        mysqli_stmt_execute($company_check_stmt);
        $company_check_result = mysqli_stmt_get_result($company_check_stmt);
        $company_check_row = $company_check_result ? mysqli_fetch_assoc($company_check_result) : null;

        if(!$company_check_row || ($company_check_row['role'] ?? '') !== 'admin'){
            super_admin_flash_and_redirect('Only admin company profile can be updated here.', 'danger');
        }

        $duplicate_message = contact_duplicate_message_in_table(
            $conn,
            'users',
            'User',
            'email',
            $company_email,
            $company_id
        );

        if($duplicate_message !== ''){
            super_admin_flash_and_redirect($duplicate_message, 'danger');
        }

        $duplicate_message = contact_duplicate_message_in_table(
            $conn,
            'users',
            'User',
            'phone',
            $company_phone,
            $company_id
        );

        if($duplicate_message !== ''){
            super_admin_flash_and_redirect($duplicate_message, 'danger');
        }

        $contact_sql = "UPDATE users
                        SET name=?,
                            email=?,
                            phone=?";

        if($password_reset_requested){
            $contact_sql .= ", password=?";
        }

        $contact_sql .= ", status='active',
                           email_verified=1,
                           email_verified_at=NOW(),
                           email_verification_token_hash=NULL,
                           email_verification_expires_at=NULL
                         WHERE id=?
                         AND role='admin'
                         LIMIT 1";

        $contact_stmt = mysqli_prepare($conn, $contact_sql);

        if(!$contact_stmt){
            super_admin_flash_and_redirect('Contact update failed.', 'danger');
        }

        if($password_reset_requested){
            $company_password_hash = password_hash($company_password, PASSWORD_DEFAULT);
            mysqli_stmt_bind_param($contact_stmt, "ssssi", $company_name, $company_email, $company_phone, $company_password_hash, $company_id);
        }else{
            mysqli_stmt_bind_param($contact_stmt, "sssi", $company_name, $company_email, $company_phone, $company_id);
        }

        if(mysqli_stmt_execute($contact_stmt)){
            // Company profile: address and website.
            if(isset($_POST['company_address']) || isset($_POST['company_website'])){
                $company_address = mb_substr(trim((string)($_POST['company_address'] ?? '')), 0, 500);
                $company_website = substr(trim((string)($_POST['company_website'] ?? '')), 0, 255);
                $profile_stmt = mysqli_prepare($conn, "UPDATE users SET address=?, website=? WHERE id=? AND role='admin' LIMIT 1");
                if($profile_stmt){
                    mysqli_stmt_bind_param($profile_stmt, 'ssi', $company_address, $company_website, $company_id);
                    mysqli_stmt_execute($profile_stmt);
                }
            }
            // A customer of the Associate Company: that customer follows the profile (and the Ref.).
            $associate_warning = associate_company_sync_customer($conn, $company_id, isset($_POST['associate_ref_staff_id']) ? (int)$_POST['associate_ref_staff_id'] : null);
            super_admin_flash_and_redirect(
                ($password_reset_requested
                    ? 'Company profile updated and password changed successfully.'
                    : 'Company profile updated and verified successfully.') . ($associate_warning !== '' ? ' ' . $associate_warning : ''),
                $associate_warning !== '' ? 'warning' : 'success'
            );
        }

        super_admin_flash_and_redirect('Contact update failed.', 'danger');
    }elseif($form_action === 'force_verify_company'){
        if($company_id <= 0){
            super_admin_flash_and_redirect('Invalid company selected.', 'danger');
        }

        $verify_stmt = mysqli_prepare(
            $conn,
            "UPDATE users
             SET email_verified=1,
                 email_verified_at=NOW(),
                 email_verification_token_hash=NULL,
                 email_verification_expires_at=NULL,
                 status='active'
             WHERE id=?
             AND role='admin'
             LIMIT 1"
        );

        if(!$verify_stmt){
            super_admin_flash_and_redirect('Forced verification failed.', 'danger');
        }

        mysqli_stmt_bind_param($verify_stmt, 'i', $company_id);

        if(mysqli_stmt_execute($verify_stmt) && mysqli_stmt_affected_rows($verify_stmt) > 0){
            super_admin_flash_and_redirect('Company forced verified successfully.', 'success');
        }

        super_admin_flash_and_redirect('Company forced verification failed.', 'danger');
    }elseif($form_action === 'send_verify_link'){
        if($company_id <= 0){
            super_admin_flash_and_redirect('Invalid company selected.', 'danger');
        }

        $company_stmt = mysqli_prepare(
            $conn,
            "SELECT id, name, email, phone
             FROM users
             WHERE id=?
             AND role='admin'
             LIMIT 1"
        );

        if(!$company_stmt){
            super_admin_flash_and_redirect('Company not found.', 'danger');
        }

        mysqli_stmt_bind_param($company_stmt, "i", $company_id);
        mysqli_stmt_execute($company_stmt);
        $company_result = mysqli_stmt_get_result($company_stmt);
        $company_row = $company_result ? mysqli_fetch_assoc($company_result) : null;

        [$sent, $verify_message] = super_admin_send_company_verify_email($conn, $company_row);
        super_admin_flash_and_redirect($verify_message, $sent ? 'success' : 'danger');
    }elseif($form_action === 'delete_company'){
        $delete_password = $_POST['super_admin_password'] ?? '';

        if(!is_super_admin_login(super_admin_notify_email(), $delete_password)){
            super_admin_flash_and_redirect('Super Admin password is incorrect.', 'danger');
        }else{
            [$backup_saved, $backup_error, $backup_info] = company_backup_create_and_store(
                $conn,
                $company_id,
                'company_delete',
                (int)($_SESSION['login_user_id'] ?? 0),
                (string)($_SESSION['user_role'] ?? 'super_admin'),
                true
            );

            if(!$backup_saved){
                super_admin_flash_and_redirect('Backup could not be created. Delete was stopped. ' . $backup_error, 'danger');
            }else{
                [$deleted, $delete_message] = super_admin_delete_company($conn, $company_id);
                super_admin_flash_and_redirect($delete_message, $deleted ? 'success' : 'danger');
            }
        }
    }else{
    $subscription_status = $_POST['subscription_status'] ?? 'trial';
    $table_system_enabled = isset($_POST['table_system_enabled']) && (int)$_POST['table_system_enabled'] === 0 ? 0 : 1;
    $allowed_subscription_status = ['trial','active','expired','blocked'];
    $max_managers = max(0, (int)($_POST['max_managers'] ?? 1));
    $max_products = max(0, (int)($_POST['max_products'] ?? 100));
    $max_invoices_monthly = max(0, (int)($_POST['max_invoices_monthly'] ?? 300));
    $sms_quota_total = max(0, (int)($_POST['sms_quota_total'] ?? $trial_sms_quota));
    $subscription_expires_at = trim($_POST['subscription_expires_at'] ?? '');
    $currency_code = normalize_company_currency($_POST['currency_code'] ?? 'BDT');
    $timezone_name = normalize_company_timezone($_POST['timezone_name'] ?? 'Asia/Dhaka');
    $date_format = normalize_company_date_format($_POST['date_format'] ?? 'Y-m-d');

    if(!in_array($subscription_status, $allowed_subscription_status, true)){
        $subscription_status = 'trial';
    }

    $status = in_array($subscription_status, ['expired', 'blocked'], true)
        ? 'inactive'
        : 'active';
    $subscription_plan = ucfirst($subscription_status);

    if($subscription_status === 'trial'){
        $subscription_plan = 'Trial';
        $subscription_status = 'trial';

        // Super Admin can give a trial company its own limits. A blank or
        // non-number value (e.g. "Unlimited" left from Active) uses the trial default.
        $trial_limit_value = function($field, $default){
            $value = trim((string)($_POST[$field] ?? ''));
            return ctype_digit($value) ? (int)$value : $default;
        };
        $max_managers = $trial_limit_value('max_managers', $trial_manager_limit);
        $max_products = $trial_limit_value('max_products', $trial_product_limit);
        $max_invoices_monthly = $trial_limit_value('max_invoices_monthly', $trial_invoice_limit);

        $posted_expiry = DateTime::createFromFormat('!Y-m-d', $subscription_expires_at);
        $posted_expiry_ok = $posted_expiry && $posted_expiry->format('Y-m-d') === $subscription_expires_at;

        $created_stmt = $posted_expiry_ok ? false : mysqli_prepare(
            $conn,
            "SELECT DATE(DATE_ADD(created_at, INTERVAL 30 DAY)) AS trial_expiry
             FROM users
             WHERE id=?
             AND role='admin'
             LIMIT 1"
        );

        if($created_stmt){
            mysqli_stmt_bind_param($created_stmt, "i", $company_id);
            mysqli_stmt_execute($created_stmt);
            $created_result = mysqli_stmt_get_result($created_stmt);
            $created_row = $created_result ? mysqli_fetch_assoc($created_result) : null;
            $subscription_expires_at = $created_row['trial_expiry'] ?? date('Y-m-d', strtotime('+30 days'));
        }
    }elseif($subscription_status === 'active'){
        // Direct Super Admin activation has no plan request to identify a
        // selected package, so it activates the default Basic package.
        $subscription_plan = 'Basic';
        $subscription_expires_at = null;
        $max_managers = $unlimited_limit_value;
        $max_products = $unlimited_limit_value;
        $max_invoices_monthly = $unlimited_limit_value;
    }elseif(in_array($subscription_status, ['expired', 'blocked'], true)){
        $subscription_expires_at = date('Y-m-d');
    }

    if($subscription_expires_at === ''){
        $subscription_expires_at = null;
    }

    $sql = "UPDATE users
            SET status=?,
                subscription_plan=?,
                subscription_status=?,
                max_managers=?,
                max_products=?,
                max_invoices_monthly=?,
                sms_quota_total=GREATEST(?, sms_quota_used),
                subscription_expires_at=?,
                currency_code=?,
                timezone_name=?,
                date_format=?,
                table_system_enabled=IF(company_type='Restaurant & Cafe', ?, 0)
            WHERE id=?
            AND role='admin'";

    $stmt = mysqli_prepare($conn, $sql);

    mysqli_stmt_bind_param(
        $stmt,
        "sssiiiissssii",
        $status,
        $subscription_plan,
        $subscription_status,
        $max_managers,
        $max_products,
        $max_invoices_monthly,
        $sms_quota_total,
        $subscription_expires_at,
        $currency_code,
        $timezone_name,
        $date_format,
        $table_system_enabled,
        $company_id
    );

    if(mysqli_stmt_execute($stmt)){
        if($subscription_status === 'active'){
            mysqli_query(
                $conn,
                "UPDATE pricing_plan_requests
                 SET request_status='approved'
                 WHERE admin_user_id={$company_id}
                 AND request_status='waiting'"
            );
        }

        super_admin_flash_and_redirect("Company subscription updated.", "success");
    }else{
        super_admin_flash_and_redirect("Update failed.", "danger");
    }
    }
}

// Trial companies keep the limits, expiry and date format Super Admin saved;
// only missing values are filled with the trial defaults.
mysqli_query(
    $conn,
    "UPDATE users
     SET subscription_plan='Trial',
         max_managers=IF(max_managers IS NULL, {$trial_manager_limit}, max_managers),
         max_products=IF(max_products IS NULL OR max_products<=0, {$trial_product_limit}, max_products),
         max_invoices_monthly=IF(max_invoices_monthly IS NULL OR max_invoices_monthly<=0, {$trial_invoice_limit}, max_invoices_monthly),
         subscription_expires_at=IFNULL(subscription_expires_at, DATE(DATE_ADD(created_at, INTERVAL 30 DAY))),
         date_format=IF(date_format IS NULL OR date_format='', '{$trial_date_format}', date_format)
     WHERE role='admin'
     AND (
        LOWER(subscription_plan)='trial'
        OR subscription_status='trial'
     )
     AND (
        subscription_plan<>'Trial'
        OR max_managers IS NULL
        OR max_products IS NULL OR max_products<=0
        OR max_invoices_monthly IS NULL OR max_invoices_monthly<=0
        OR subscription_expires_at IS NULL
        OR date_format IS NULL OR date_format=''
     )"
);

// Online now: companies with any login active in the last few minutes (online_presence_helper.php).
online_presence_schema($conn);
$summary_sql = "SELECT
                    COUNT(*) AS total_companies,
                    SUM(status='active') AS active_companies,
                    SUM(status='inactive') AS inactive_companies,
                    SUM(LOWER(COALESCE(subscription_status,''))='active') AS plan_active_companies,
                    SUM(LOWER(COALESCE(subscription_status,''))='blocked') AS blocked_companies,
                    SUM(COALESCE(NULLIF(LOWER(subscription_status),''),'trial')='trial' AND (subscription_expires_at IS NULL OR DATE(subscription_expires_at)>=CURDATE())) AS trial_companies,
                    SUM(LOWER(COALESCE(subscription_status,''))='expired' OR (COALESCE(NULLIF(LOWER(subscription_status),''),'trial')='trial' AND DATE(subscription_expires_at)<CURDATE())) AS expired_companies,
                    COALESCE(SUM(" . online_presence_sql('users') . "), 0) AS online_companies,
                    -- Bill Reminder switched on.
                    COALESCE(SUM(COALESCE(bill_reminder_enabled, 0)=1), 0) AS bill_companies,
                    -- Login or any activity (users.last_seen_at / last_login) today (since midnight).
                    COALESCE(SUM(((users.last_seen_at IS NOT NULL AND users.last_seen_at >= CURDATE()) OR (users.last_login IS NOT NULL AND users.last_login >= CURDATE()))), 0) AS recent_companies,
                    -- Login or any activity in the last 30 days.
                    COALESCE(SUM(((users.last_seen_at IS NOT NULL AND users.last_seen_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)) OR (users.last_login IS NOT NULL AND users.last_login >= DATE_SUB(NOW(), INTERVAL 30 DAY)))), 0) AS idle_companies,
                    -- Login or any activity in the last 7 days.
                    COALESCE(SUM(((users.last_seen_at IS NOT NULL AND users.last_seen_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)) OR (users.last_login IS NOT NULL AND users.last_login >= DATE_SUB(NOW(), INTERVAL 7 DAY)))), 0) AS idle3_companies
                FROM users
                WHERE role='admin'";

$summary_result = mysqli_query($conn, $summary_sql);
$summary = mysqli_fetch_assoc($summary_result);

$waiting_pricing_requests = [];
$waiting_pricing_requests_result = mysqli_query(
    $conn,
    "SELECT pricing_plan_requests.*, pricing_plans.plan_name
     FROM pricing_plan_requests
     LEFT JOIN pricing_plans
        ON pricing_plans.id = pricing_plan_requests.plan_id
     WHERE pricing_plan_requests.request_status IN ('waiting','approved')
     ORDER BY pricing_plan_requests.requested_at DESC, pricing_plan_requests.id DESC"
);

if($waiting_pricing_requests_result){
    while($waiting_row = mysqli_fetch_assoc($waiting_pricing_requests_result)){
        $waiting_pricing_requests[] = $waiting_row;
    }
}

// Company list: search, card / drop-down filters and paging are worked out on a light
// list of every company; the heavy part (counts, usage, the settings forms) is built only
// for the companies on the page shown, so the page stays fast as companies grow.
$sa_card_filters = ['all', 'active', 'blocked', 'trial', 'expired', 'online', 'recent', 'idle', 'idle3', 'bill'];
$sa_list = [
    'card' => in_array((string)($_GET['card'] ?? ''), $sa_card_filters, true) ? (string)$_GET['card'] : 'all',
    'type' => trim((string)($_GET['type'] ?? '')),
    'mb' => in_array((string)($_GET['mb'] ?? ''), ['0', '1'], true) ? (string)$_GET['mb'] : '',
    'br' => in_array((string)($_GET['br'] ?? ''), ['0', '1'], true) ? (string)$_GET['br'] : '',
    'eshop' => in_array((string)($_GET['eshop'] ?? ''), ['0', '1'], true) ? (string)$_GET['eshop'] : '',
    'q' => trim((string)($_GET['q'] ?? '')),
    'per' => 1, // set below: 1 company with no filter (fast page), 10 a page once filtered / searched
    'pg' => max(1, (int)($_GET['pg'] ?? 1)),
];
// Filtered (a summary card, a drop-down or a search): 10 companies a page with Previous / pages / Next;
// otherwise one company and no paging (the fastest dashboard).
$sa_filtered = $sa_list['card'] !== 'all' || $sa_list['type'] !== '' || $sa_list['mb'] !== '' || $sa_list['br'] !== '' || $sa_list['eshop'] !== '' || $sa_list['q'] !== '';
$sa_list['per'] = $sa_filtered ? 10 : 1;
if (!$sa_filtered) $sa_list['pg'] = 1;
$sa_eshop_join = '';
$sa_eshop_col = '0';
try{
    $sa_eshop_table = mysqli_query($conn, "SHOW TABLES LIKE 'eshop_settings'");
    if($sa_eshop_table && mysqli_num_rows($sa_eshop_table) > 0){
        $sa_eshop_join = 'LEFT JOIN eshop_settings es ON es.company_id = u.id';
        $sa_eshop_col = 'MAX(COALESCE(es.enabled, 0))';
    }
}catch(Throwable $e){
}
$single_user_license_status_early = system_setting($conn, 'single_user_license_status', 'inactive');
$single_user_license_company_id_early = (int)system_setting($conn, 'single_user_license_company_id', '0');
$sa_light = mysqli_query($conn, "SELECT u.id, u.name, u.email, u.phone, u.company_type, u.multi_branch_enabled, u.bill_reminder_enabled,
        u.subscription_status, u.subscription_expires_at,
        (" . online_presence_sql('u') . ") AS is_online,
        (((u.last_seen_at IS NOT NULL AND u.last_seen_at >= CURDATE()) OR (u.last_login IS NOT NULL AND u.last_login >= CURDATE()))) AS is_recent,
        (((u.last_seen_at IS NOT NULL AND u.last_seen_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)) OR (u.last_login IS NOT NULL AND u.last_login >= DATE_SUB(NOW(), INTERVAL 30 DAY)))) AS is_idle,
        (((u.last_seen_at IS NOT NULL AND u.last_seen_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)) OR (u.last_login IS NOT NULL AND u.last_login >= DATE_SUB(NOW(), INTERVAL 7 DAY)))) AS is_idle3,
        {$sa_eshop_col} AS eshop_on
    FROM users u
    {$sa_eshop_join}
    WHERE u.role='admin'
    GROUP BY u.id
    ORDER BY u.id DESC");
$sa_q = function_exists('mb_strtolower') ? mb_strtolower($sa_list['q']) : strtolower($sa_list['q']);
$sa_matched_ids = [];
while($sa_light && ($sa_item = mysqli_fetch_assoc($sa_light))){
    if($single_user_license_status_early === 'active' && (int)$sa_item['id'] !== $single_user_license_company_id_early) continue;
    $sa_card = $sa_list['card'];
    if(in_array($sa_card, ['online', 'recent', 'idle', 'idle3'], true)){
        if(empty($sa_item['is_' . $sa_card])) continue;
    }elseif($sa_card === 'bill'){
        if(empty($sa_item['bill_reminder_enabled'])) continue;
    }elseif($sa_card !== 'all' && sa_subscription_state($sa_item) !== $sa_card){
        continue;
    }
    if($sa_list['type'] !== '' && $sa_list['type'] !== 'all' && normalize_company_type($sa_item['company_type'] ?? 'Housing') !== $sa_list['type']) continue;
    if($sa_list['mb'] !== '' && (!empty($sa_item['multi_branch_enabled']) ? '1' : '0') !== $sa_list['mb']) continue;
    if($sa_list['br'] !== '' && (!empty($sa_item['bill_reminder_enabled']) ? '1' : '0') !== $sa_list['br']) continue;
    if($sa_list['eshop'] !== '' && (!empty($sa_item['eshop_on']) ? '1' : '0') !== $sa_list['eshop']) continue;
    if($sa_q !== ''){
        $sa_hay = $sa_item['id'] . ' ' . $sa_item['name'] . ' ' . $sa_item['email'] . ' ' . $sa_item['phone'];
        $sa_hay = function_exists('mb_strtolower') ? mb_strtolower($sa_hay) : strtolower($sa_hay);
        if(strpos($sa_hay, $sa_q) === false) continue;
    }
    $sa_matched_ids[] = (int)$sa_item['id'];
}
$sa_list['total'] = count($sa_matched_ids);
$sa_list['pages'] = max(1, (int)ceil($sa_list['total'] / $sa_list['per']));
$sa_list['pg'] = min($sa_list['pg'], $sa_list['pages']);
$sa_page_ids = array_slice($sa_matched_ids, ($sa_list['pg'] - 1) * $sa_list['per'], $sa_list['per']);
$sa_ids_sql = $sa_page_ids ? implode(',', $sa_page_ids) : '0';
// A link to this list with some parameters changed (defaults left out).
$sa_list_url = function(array $change) use ($sa_list){
    $params = array_merge($sa_list, $change);
    $query = [];
    foreach(['card' => 'all', 'type' => '', 'mb' => '', 'br' => '', 'eshop' => '', 'q' => '', 'pg' => 1] as $key => $default){
        if((string)$params[$key] !== (string)$default) $query[$key] = $params[$key];
    }
    return app_path('super_admin/index.php') . ($query ? '?' . http_build_query($query) : '');
};

$sql = "SELECT
            u.id,
            u.name,
            u.company_type,
            u.multi_branch_enabled,
            u.partner_shop_enabled,
            u.negative_stock_enabled,
            u.qty_unit_enabled,
            u.do_sales_enabled,
            u.invoice_edit_any_enabled,
            u.route_sales_enabled,
            u.ledger_documents_enabled,
            u.product_expiry_option,
            u.product_form_options,
            u.sale_by_model,
            u.custom_doc_no,
            u.sale_any_branch,
            u.invoice_cash_box_enabled,
            u.air_ticket_enabled,
            u.email,
            u.address AS company_address,
            u.website AS company_website,
            u.phone,
            u.email_verified,
            u.bill_reminder_enabled,
            u.bill_reminder_day,
            u.bill_reminder_start_date,
            u.service_charge_amount,
            u.status,
            u.subscription_plan,
            u.subscription_status,
            u.max_managers,
            u.max_products,
            u.max_invoices_monthly,
            u.sms_quota_total,
            u.sms_quota_used,
            u.subscription_expires_at,
            u.currency_code,
            u.timezone_name,
            u.date_format,
            u.table_system_enabled,
            u.show_pricing_plan,
            u.avatar,
            u.created_at,
            u.last_login,
            u.last_seen_at,
            (" . online_presence_sql('u') . ") AS is_online,
            (((u.last_seen_at IS NOT NULL AND u.last_seen_at >= CURDATE()) OR (u.last_login IS NOT NULL AND u.last_login >= CURDATE()))) AS is_recent,
            (((u.last_seen_at IS NOT NULL AND u.last_seen_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)) OR (u.last_login IS NOT NULL AND u.last_login >= DATE_SUB(NOW(), INTERVAL 30 DAY)))) AS is_idle,
            (((u.last_seen_at IS NOT NULL AND u.last_seen_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)) OR (u.last_login IS NOT NULL AND u.last_login >= DATE_SUB(NOW(), INTERVAL 7 DAY)))) AS is_idle3,
            (SELECT COUNT(*) FROM users m WHERE m.owner_id = u.id AND m.role='manager') AS manager_count,
            (SELECT COUNT(*) FROM products p WHERE p.user_id = u.id) AS product_count,
            (SELECT COUNT(*) FROM invoices i WHERE i.user_id = u.id) AS invoice_count
        FROM users u
        WHERE u.role='admin'
        AND u.id IN ({$sa_ids_sql})
        GROUP BY
            u.id,
            u.name,
            u.company_type,
            u.multi_branch_enabled,
            u.partner_shop_enabled,
            u.negative_stock_enabled,
            u.qty_unit_enabled,
            u.do_sales_enabled,
            u.invoice_edit_any_enabled,
            u.route_sales_enabled,
            u.ledger_documents_enabled,
            u.product_expiry_option,
            u.product_form_options,
            u.sale_by_model,
            u.custom_doc_no,
            u.sale_any_branch,
            u.invoice_cash_box_enabled,
            u.air_ticket_enabled,
            u.email,
            u.address,
            u.website,
            u.phone,
            u.email_verified,
            u.bill_reminder_enabled,
            u.bill_reminder_day,
            u.bill_reminder_start_date,
            u.service_charge_amount,
            u.status,
            u.subscription_plan,
            u.subscription_status,
            u.max_managers,
            u.max_products,
            u.max_invoices_monthly,
            u.sms_quota_total,
            u.sms_quota_used,
            u.subscription_expires_at,
            u.currency_code,
            u.timezone_name,
            u.date_format,
            u.table_system_enabled,
            u.show_pricing_plan,
            u.avatar,
            u.created_at,
            u.last_login,
            u.last_seen_at
        ORDER BY u.id DESC";

$companies = mysqli_query($conn, $sql);

// Associate Company: which listed companies are its customers, with their Ref. (one query), and its
// staff for the Ref. box in Edit Profile.
$associate_customer_map = [];
$associate_staff = [];
if($companies && $associate_company_id > 0){
    $listed_company_ids = [];
    while($listed = mysqli_fetch_assoc($companies)){
        $listed_company_ids[] = (int)$listed['id'];
    }
    mysqli_data_seek($companies, 0);
    $associate_customer_map = associate_company_customer_map($conn, $associate_company_id, $listed_company_ids);
    if($associate_customer_map){
        $associate_staff = associate_company_staff($conn, $associate_company_id);
    }
}

// Extra usage for every company, one grouped query each (missing tables are skipped).
$company_stats = [];
$company_stat_add = function($key, $sql) use ($conn, &$company_stats){
    try{
        $result = mysqli_query($conn, $sql);
        while($result && ($stat = mysqli_fetch_row($result))){
            $company_stats[(int)$stat[0]][$key] = $stat[1];
        }
    }catch(Throwable $e){
        // A company type without this module: nothing to count.
    }
};
$company_stat_add('customers', "SELECT user_id, COUNT(*) FROM customers WHERE user_id IN ({$sa_ids_sql}) GROUP BY user_id");
$company_stat_add('suppliers', "SELECT user_id, COUNT(*) FROM suppliers WHERE user_id IN ({$sa_ids_sql}) GROUP BY user_id");
$company_stat_add('purchases', "SELECT user_id, COUNT(*) FROM purchases WHERE user_id IN ({$sa_ids_sql}) GROUP BY user_id");
$company_stat_add('branches', "SELECT user_id, COUNT(*) FROM branches WHERE status='active' AND user_id IN ({$sa_ids_sql}) GROUP BY user_id");
$company_stat_add('staff', "SELECT user_id, COUNT(*) FROM staff WHERE user_id IN ({$sa_ids_sql}) GROUP BY user_id");
$company_stat_add('wallets', "SELECT user_id, COUNT(*) FROM wallets WHERE status='active' AND user_id IN ({$sa_ids_sql}) GROUP BY user_id");
// Uploaded photos: product photos and galleries, staff/customer photos, shop logo and banners.
$company_photos = [];
$photo_root = dirname(__DIR__) . '/';
$company_photo_add = function($sql, $folder) use ($conn, &$company_photos){
    try{
        $result = mysqli_query($conn, $sql);
        while($result && ($photo = mysqli_fetch_row($result))){
            $file = trim((string)$photo[1]);
            if($file === '') continue;
            $path = strpos($file, 'uploads/') === 0 ? $file : $folder . basename($file);
            $company_photos[(int)$photo[0]][$path] = true;
        }
    }catch(Throwable $e){
    }
};
$company_photo_add("SELECT user_id, photo_path FROM products WHERE user_id IN ({$sa_ids_sql}) AND photo_path IS NOT NULL AND photo_path<>''", 'uploads/products/');
$company_photo_add("SELECT company_id, file_name FROM eshop_product_images WHERE company_id IN ({$sa_ids_sql})", 'uploads/products/');
$company_photo_add("SELECT user_id, photo FROM staff WHERE user_id IN ({$sa_ids_sql}) AND photo IS NOT NULL AND photo<>''", 'uploads/');
$company_photo_add("SELECT user_id, photo FROM customers WHERE user_id IN ({$sa_ids_sql}) AND photo IS NOT NULL AND photo<>''", 'uploads/');
$company_photo_add("SELECT company_id, logo_path FROM eshop_profiles WHERE company_id IN ({$sa_ids_sql}) AND logo_path IS NOT NULL AND logo_path<>''", 'uploads/eshop_logos/');
$company_photo_add("SELECT company_id, image FROM eshop_banners WHERE company_id IN ({$sa_ids_sql}) AND image IS NOT NULL AND image<>''", 'uploads/eshop_banners/');
foreach($company_photos as $photo_company_id => $photo_paths){
    $photo_count = 0; $photo_bytes = 0;
    foreach(array_keys($photo_paths) as $photo_path){
        $full = $photo_root . $photo_path;
        if(is_file($full)){ $photo_count++; $photo_bytes += (int)filesize($full); }
    }
    $company_stats[$photo_company_id]['photos'] = $photo_count;
    $company_stats[$photo_company_id]['photo_bytes'] = $photo_bytes;
}
// Uploaded customer documents (Upload Document fields): count and size per company and type.
require_once __DIR__ . '/../includes/customer_form_helper.php';
foreach(customer_form_document_usage($sa_page_ids) as $document_company_id => $document_usage){
    $company_stats[$document_company_id]['documents'] = $document_usage['count'];
    $company_stats[$document_company_id]['document_bytes'] = $document_usage['bytes'];
    $company_stats[$document_company_id]['document_types'] = $document_usage['types'];
}
$format_bytes = static function($bytes){
    $bytes = (float)$bytes;
    if($bytes >= 1048576) return number_format($bytes / 1048576, 1) . ' MB';
    if($bytes >= 1024) return number_format($bytes / 1024, 0) . ' KB';
    return number_format($bytes, 0) . ' B';
};

$license_companies =mysqli_query($conn, "SELECT id, name, email FROM users WHERE role='admin' ORDER BY name ASC");
$single_user_license_status = system_setting($conn, 'single_user_license_status', 'inactive');
$single_user_license_company_id = (int)system_setting($conn, 'single_user_license_company_id', '0');
$single_user_license_logo_file = system_setting($conn, 'single_user_license_logo_file', '');
$single_user_license_site_title = system_setting($conn, 'single_user_license_site_title', '');
$single_user_license_slogan = system_setting($conn, 'single_user_license_slogan', '');
$single_user_license_logo_url = branding_file_url($single_user_license_logo_file, '');
$timezone_options = company_timezone_options();
$date_format_options = company_date_format_options();

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

?>

<?php
// Summary cards with the dashboard's Edit / Reset Layout (assets/js/dashboard_layout.js): drag a
// card to the top row (large) or the bottom row (small); Edit removes a card to the Card Tray.
// Every card filters the company list below (click again, or click Companies, to show all).
// Company groups and the Super Admin's company switch: Super Admin > Company Switch.

// Default: Companies, Active, Blocked, Trial, Online Now on the first line; Expired and the
// login cards on the next line. Edit moves any card to the Card Tray (and back).
$sa_cards = [
    ['key' => 'sa_companies', 'filter' => 'all', 'color' => 'primary', 'icon' => 'fas fa-building', 'label' => 'Companies', 'value' => (int)($summary['total_companies'] ?? 0), 'title' => 'Show all companies.'],
    ['key' => 'sa_active', 'filter' => 'active', 'color' => 'success', 'icon' => 'fas fa-check-circle', 'label' => 'Active', 'value' => (int)($summary['plan_active_companies'] ?? 0), 'title' => 'Companies activated on a subscription plan.'],
    ['key' => 'sa_blocked', 'filter' => 'blocked', 'color' => 'danger', 'icon' => 'fas fa-ban', 'label' => 'Blocked', 'value' => (int)($summary['blocked_companies'] ?? 0), 'title' => 'Blocked companies.'],
    ['key' => 'sa_trial', 'filter' => 'trial', 'color' => 'purple', 'icon' => 'fas fa-hourglass-half', 'label' => 'Trial', 'value' => (int)($summary['trial_companies'] ?? 0), 'title' => 'Companies on a trial that has not ended yet.'],
    ['key' => 'sa_online', 'filter' => 'online', 'color' => 'info', 'icon' => 'fas fa-signal', 'label' => 'Online Now', 'value' => (int)($summary['online_companies'] ?? 0), 'title' => 'Companies with a login active in the last ' . ONLINE_PRESENCE_MINUTES . ' minutes.'],
    ['key' => 'sa_expired', 'filter' => 'expired', 'color' => 'warning', 'icon' => 'fas fa-calendar-times', 'label' => 'Expired', 'value' => (int)($summary['expired_companies'] ?? 0), 'title' => 'Expired subscriptions, and trials past their expiry date.'],
    ['key' => 'sa_recent', 'filter' => 'recent', 'color' => 'teal', 'icon' => 'fas fa-history', 'label' => 'Login today', 'value' => (int)($summary['recent_companies'] ?? 0), 'title' => 'Companies that logged in or used the software today.'],
    ['key' => 'sa_idle3', 'filter' => 'idle3', 'color' => 'primary', 'icon' => 'fas fa-calendar-check', 'label' => 'Login last 7 days', 'value' => (int)($summary['idle3_companies'] ?? 0), 'title' => 'Companies that logged in or used the software in the last 7 days.'],
    ['key' => 'sa_idle', 'filter' => 'idle', 'color' => 'secondary', 'icon' => 'fas fa-calendar-alt', 'label' => 'Login last 30 days', 'value' => (int)($summary['idle_companies'] ?? 0), 'title' => 'Companies that logged in or used the software in the last 30 days.'],
    ['key' => 'sa_bill', 'filter' => 'bill', 'color' => 'indigo', 'icon' => 'fas fa-file-invoice-dollar', 'label' => 'Bill Active', 'value' => (int)($summary['bill_companies'] ?? 0), 'title' => 'Companies with Bill Reminder on.'],
];
function sa_card_html($card)
{
    global $sa_list;
    $is_on = ($card['filter'] !== 'all' && ($sa_list['card'] ?? 'all') === $card['filter']);
    $label = ($card['filter'] === 'online' ? '<span class="sa-live-dot mr-1"></span>' : '') . htmlspecialchars($card['label']);
    $hint = ' <small class="sa-filter-hint font-weight-normal"></small>';
    $box_attrs = ' role="button" tabindex="0" aria-pressed="' . ($is_on ? 'true' : 'false') . '" data-filter="' . htmlspecialchars($card['filter']) . '" title="' . htmlspecialchars($card['title'] . ' Click to filter the list; click again to show all.') . '"';
    $color = htmlspecialchars($card['color']);
    $icon = htmlspecialchars($card['icon']);
    return '<div class="col-lg-3 col-6 dash-card" data-card="' . htmlspecialchars($card['key']) . '">'
        . '<div class="dash-card-top"><div class="small-box bg-' . $color . ' sa-filter-card' . ($is_on ? ' active' : '') . '"' . $box_attrs . '><div class="inner"><h3>' . (int)$card['value'] . $hint . '</h3><p>' . $label . '</p></div><div class="icon"><i class="' . $icon . '"></i></div></div></div>'
        . '<div class="dash-card-bottom"><div class="info-box sa-filter-card' . ($is_on ? ' active' : '') . '"' . $box_attrs . '><span class="info-box-icon bg-' . $color . '"><i class="' . $icon . '"></i></span><div class="info-box-content"><span class="info-box-text">' . $label . '</span><span class="info-box-number">' . (int)$card['value'] . $hint . '</span></div></div></div>'
        . '</div>';
}
// The state a company row is filtered by: active / blocked / trial / expired. A trial past its
// expiry date counts as expired.
function sa_subscription_state($row)
{
    $state = strtolower(trim((string)($row['subscription_status'] ?? '')));
    if ($state === '') $state = 'trial';
    $expires = (string)($row['subscription_expires_at'] ?? '');
    if ($state === 'trial' && $expires !== '' && substr($expires, 0, 10) < date('Y-m-d')) return 'expired';
    return in_array($state, ['active', 'blocked', 'trial', 'expired'], true) ? $state : 'trial';
}
?>
<style>
/* Each card has a large and a small shape; its row decides which one shows. Set here (not only
   by dashboard_layout.js) so the wrong shape never flashes while the page loads. */
.dash-card-row[data-row=top] .dash-card-bottom,
.dash-card-row[data-row=bottom] .dash-card-top,
.dash-card-row[data-row=tray] .dash-card-top { display: none; }
.dash-card-tray-wrap { display: none; }
body.dash-editing .dash-card-tray-wrap { display: block; }
</style>
<div class="row dash-card-row" data-row="top"></div>
<div class="row dash-card-row" data-row="bottom">
    <?php foreach($sa_cards as $sa_card){ if(($sa_card['row'] ?? 'bottom') === 'bottom') echo sa_card_html($sa_card); } ?>
    <!-- Reset Layout and Edit (added by dashboard_layout.js) at the right end of the card line. -->
    <div class="dash-layout-tools">
        <a href="#" id="dashLayoutReset" class="btn btn-link btn-sm text-muted" title="Cards can be dragged between the rows; this restores the original layout">
            <i class="fas fa-undo-alt mr-1"></i>Reset Layout
        </a>
        <?php // Single User Licence and Create Company, under Reset Layout / Edit. ?>
        <div class="sa-top-actions">
            <?php if($single_user_license_status === 'active'){ ?>
                <small class="font-weight-bold text-danger text-center">Single User Licence Activated</small>
            <?php } ?>
            <?php // Single User Licence button hidden (the licence and its popup stay as they are). ?>
            <button
                type="button"
                class="btn btn-primary btn-sm"
                data-toggle="modal"
                data-target="#createCompanyModal"
                <?= $single_user_license_status === 'active' ? 'disabled title="Single user licence active thakle new company create kora jabe na."' : ''; ?>>
                <i class="fas fa-plus"></i> Create Company
            </button>
        </div>
    </div>
</div>
<!-- Edit mode only: cards taken off the page. Drag one back into a row, or press its +. -->
<div class="dash-card-tray-wrap">
    <div class="dash-card-tray-title">
        <i class="fas fa-th-large mr-1"></i>Card Tray
        <small class="text-muted ml-1">Drag a card to the top row (large) or the bottom row (small), or press +. Press &times; on a card to move it back here.</small>
    </div>
    <div class="row dash-card-row" data-row="tray">
        <?php foreach($sa_cards as $sa_card){ if(($sa_card['row'] ?? 'bottom') === 'tray') echo sa_card_html($sa_card); } ?>
    </div>
    <div class="dash-card-tray-empty text-muted small">All cards are on the page.</div>
</div>
<script>
// Apply the saved card layout (see assets/js/dashboard_layout.js) as soon as the cards exist,
// before the page is painted: removed cards never flash in, moved cards never jump.
(function () {
    var saved;
    try { saved = JSON.parse(window.localStorage.getItem(<?= json_encode('you2biz.superadmin.cards.layout.v2'); ?>) || 'null'); } catch (e) { saved = null; }
    if (!saved) return;
    var rows = {};
    Array.prototype.forEach.call(document.querySelectorAll('.dash-card-row[data-row]'), function (row) { rows[row.getAttribute('data-row')] = row; });
    var card = function (key) { return document.querySelector('.dash-card[data-card="' + String(key).replace(/"/g, '') + '"]'); };
    ['top', 'bottom'].forEach(function (row) {
        ((saved.cards || {})[row] || []).forEach(function (key) { var c = card(key); if (c && rows[row]) rows[row].appendChild(c); });
    });
    ((saved.hidden || {}).cards || []).forEach(function (key) {
        var c = card(key);
        if (!c) return;
        if (rows.tray) rows.tray.appendChild(c); else c.classList.add('dash-hidden');
    });
})();
</script>
<style>
/* Card line: the cards give up a little width so Reset Layout / Edit sit at its right end. */
.dash-layout-tools{order:99;flex:0 0 100%;max-width:100%;display:flex;flex-wrap:wrap;align-items:center;align-content:flex-start;justify-content:flex-end;white-space:nowrap;padding:0 7.5px 1rem}
.sa-top-actions{flex:0 0 100%;display:flex;flex-direction:column;gap:6px;margin-top:6px}
/* Less space between the cards. */
.dash-card-row > .dash-card{padding-left:5px;padding-right:5px}
.dash-card-row .info-box,.dash-card-row .small-box{margin-bottom:.6rem}
.dash-card-row{margin-left:-5px;margin-right:-5px}
.dash-layout-tools{padding-bottom:.6rem !important}
.sa-top-actions .btn{width:100%}
@media (min-width:992px){
    .dash-card-row[data-row=bottom] > .dash-card,
    .dash-card-row[data-row=bottom] > .dash-card-placeholder{flex:0 0 calc((100% - 200px) / 5);max-width:calc((100% - 200px) / 5)}
    .dash-layout-tools{flex:0 0 200px;max-width:200px;margin-left:auto;padding-left:0}
    /* Reset Layout / Edit stay on the first line: cards after the 5th go after them (next line). */
    .dash-card-row[data-row=bottom] > .dash-card:nth-child(n+6 of .dash-card){order:100}
}
.small-box .sa-filter-hint{font-size:.75rem;color:rgba(255,255,255,.9)}
.info-box .sa-filter-hint{color:#6c757d}
/* Online now: a pulsing green dot. */
.sa-live-dot{display:inline-block;width:9px;height:9px;border-radius:50%;background:#28a745;box-shadow:0 0 0 0 rgba(40,167,69,.6);animation:sa-live-pulse 1.6s infinite;vertical-align:middle}
.sa-live{display:inline-flex;align-items:center;gap:4px;margin-left:6px;padding:1px 7px;border-radius:10px;background:#e6f6ea;color:#1e7e34;font-size:.68rem;font-weight:700;letter-spacing:.04em;text-transform:uppercase;vertical-align:middle}
@keyframes sa-live-pulse{0%{box-shadow:0 0 0 0 rgba(40,167,69,.6)}70%{box-shadow:0 0 0 7px rgba(40,167,69,0)}100%{box-shadow:0 0 0 0 rgba(40,167,69,0)}}
.sa-filter-card{cursor:pointer;transition:box-shadow .15s,transform .15s}
.sa-filter-card:hover,.sa-filter-card:focus{box-shadow:0 0 0 2px #17a2b8;outline:none}
.info-box.sa-filter-card.active{box-shadow:0 0 0 3px #28a745;background:#f0fbf3}
.small-box.sa-filter-card.active{box-shadow:0 0 0 3px #28a745}
.sa-filter-hint{font-size:.72rem}
/* Reset filters: an icon button as tall as the drop-downs beside it. */
.sa-filter-reset{height:calc(1.5em + .5rem + 2px);width:calc(1.5em + .5rem + 2px);padding:0;display:inline-flex;align-items:center;justify-content:center}
.info-box .info-box-text{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
/* Login last 7 days / Login last 30 days: longer names, kept on one line with a smaller font. */
.info-box.sa-filter-card[data-filter=recent] .info-box-text,.info-box.sa-filter-card[data-filter=idle] .info-box-text,.info-box.sa-filter-card[data-filter=idle3] .info-box-text{font-size:.74rem;letter-spacing:-.02em}
.small-box.sa-filter-card[data-filter=recent] .inner p,.small-box.sa-filter-card[data-filter=idle] .inner p,.small-box.sa-filter-card[data-filter=idle3] .inner p{font-size:.92rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
/* Small summary cards: short boxes, small icon, so the names fit. */
.dash-card-row .info-box.sa-filter-card{min-height:48px;padding:.3rem;margin-bottom:.45rem}
.dash-card-row .info-box.sa-filter-card .info-box-icon{width:40px;font-size:1.15rem;border-radius:.25rem}
.dash-card-row .info-box.sa-filter-card .info-box-content{padding:0 .45rem;line-height:1.2}
.dash-card-row .info-box.sa-filter-card .info-box-text{font-size:.78rem}
.dash-card-row .info-box.sa-filter-card .info-box-number{font-size:.95rem;margin-top:.1rem}
/* Less space between the cards (side and rows); Reset Layout / Create Company kept short so the first card line is not taller than its cards. */
.dash-card-row > .dash-card{padding-left:3px;padding-right:3px}
.dash-card-row{margin-left:-3px;margin-right:-3px}
.dash-card-row .info-box.sa-filter-card{margin-bottom:.35rem}
.dash-layout-tools{padding-bottom:0 !important;line-height:1.2;margin-bottom:-6px}
.sa-top-actions{gap:3px;margin-top:3px}
.sa-top-actions .btn{padding:.2rem .5rem;font-size:.85rem}
/* Super Admin page: less space above the cards and under Growth & Billing. */
.content-wrapper > .content.pt-3{padding-top:.45rem !important}
.card.sa-charts{margin-bottom:.45rem}
</style>
<script>
// Company list filters work on the server (only one page of companies is sent): a summary
// card (click again, or Companies, for all) and the drop-downs / search above the list
// open the list again with those filters.
document.addEventListener('DOMContentLoaded', function () {
    var form = document.getElementById('sa-list-form');
    if (!form) return;
    var cardInput = form.querySelector('input[name="card"]');
    var go = function () {
        var pg = form.querySelector('input[name="pg"]');
        if (pg) pg.value = '1';
        form.submit();
    };
    document.querySelectorAll('.sa-filter-card').forEach(function (box) {
        var apply = function () {
            // While the cards are being edited, a click does not filter.
            if (document.body.classList.contains('dash-editing')) return;
            var filter = box.getAttribute('data-filter');
            cardInput.value = (filter === 'all' || filter === cardInput.value) ? 'all' : filter;
            go();
        };
        box.addEventListener('click', apply);
        box.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); apply(); }
        });
    });
    form.querySelectorAll('select').forEach(function (select) {
        select.addEventListener('change', go);
    });
    var clear = document.getElementById('sa-filter-clear');
    if (clear) clear.addEventListener('click', function () {
        window.location.href = clear.getAttribute('data-href');
    });
});
</script>

<div id="sa-flash-slot">
<?php if($message){ ?>
    <div class="alert alert-<?= htmlspecialchars($message_type); ?>">
        <?= htmlspecialchars($message); ?>
    </div>
<?php } ?>
</div>

<?php if(!empty($waiting_pricing_requests)){ ?>
    <div class="card" id="sa-requests-card">
        <div class="card-header">
            <h3 class="card-title">Subscription Requests</h3>
        </div>
        <div class="card-body">
            <table data-no-quick-load id="subscriptionRequestsTable" class="table table-bordered table-striped">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Admin</th>
                        <th>Contact</th>
                        <th>Plan</th>
                        <th>Status</th>
                        <th width="120">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($waiting_pricing_requests as $request){ ?>
                        <?php
                            $request_done = ($request['request_status'] ?? '') === 'approved';
                        ?>
                        <tr>
                            <td><?= htmlspecialchars(date('d-m-Y h:i A', strtotime($request['requested_at']))); ?></td>
                            <td><?= htmlspecialchars($request['admin_name']); ?></td>
                            <td>
                                <?= htmlspecialchars($request['admin_email']); ?><br>
                                <small><?= htmlspecialchars($request['admin_phone']); ?></small>
                            </td>
                            <td><?= htmlspecialchars($request['plan_name'] ?? 'Plan'); ?></td>
                            <td>
                                <span class="badge badge-<?= $request_done ? 'success' : 'warning'; ?>">
                                    <?= $request_done ? 'Done' : 'Waiting'; ?>
                                </span>
                            </td>
                            <td>
                                <?php if(!$request_done){ ?>
                                    <form method="post" class="d-inline-block mr-1" onsubmit="return confirm('Approve this package request?');">
                                        <input type="hidden" name="form_action" value="approve_request">
                                        <input type="hidden" name="request_id" value="<?= (int)$request['id']; ?>">
                                        <button type="submit" class="btn btn-sm btn-success">Approve</button>
                                    </form>
                                <?php } ?>
                                <form method="post" class="d-inline-block" onsubmit="return confirm('Delete this subscription request?');">
                                    <input type="hidden" name="form_action" value="delete_request">
                                    <input type="hidden" name="request_id" value="<?= (int)$request['id']; ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
    </div>
<?php } ?>

<style>
.sa-company-table td { vertical-align: top !important; }
.sa-company-table thead th { font-size: .78rem; text-transform: uppercase; letter-spacing: .04em; color: #6c757d; background: #f8f9fa; }
.sa-company-table label { font-size: .72rem; font-weight: 600; color: #6c757d; margin-bottom: .2rem; text-transform: uppercase; letter-spacing: .03em; }
.sa-company-table .form-group { margin-bottom: .6rem; }
.sa-company { display: flex; align-items: flex-start; gap: .65rem; }
.sa-company-cell { min-width: 210px; }
.sa-avatar { flex: 0 0 38px; width: 38px; height: 38px; border-radius: 50%; background: #e7f1ff; color: #0d6efd; font-weight: 700; display: flex; align-items: center; justify-content: center; font-size: 1rem; overflow: hidden; }
.sa-avatar img { width: 100%; height: 100%; object-fit: cover; background: #fff; border: 1px solid #e5e7eb; border-radius: 50%; }
.sa-company-name { font-weight: 700; font-size: 1rem; line-height: 1.25; margin-bottom: .3rem; }
.sa-meta { font-size: .78rem; color: #6c757d; line-height: 1.6; white-space: nowrap; }
.sa-meta i { width: 14px; text-align: center; margin-right: .3rem; opacity: .75; }
.sa-contact { min-width: 270px; }
.sa-contact-line { font-size: .88rem; word-break: break-all; margin-bottom: .15rem; }
.sa-contact-line i { width: 16px; color: #6c757d; margin-right: .35rem; }
.sa-panel { border: 1px solid #e3e7ec; border-radius: .4rem; background: #fbfcfd; padding: .65rem .75rem; margin-top: .6rem; }
.sa-panel-title { font-size: .72rem; font-weight: 700; color: #495057; text-transform: uppercase; letter-spacing: .04em; margin-bottom: .5rem; }
/* Company Settings: small options (label, select and ✓ close together). */
.sa-settings form { margin-top: .3rem !important; margin-bottom: 0 !important; }
.sa-settings label { font-size: .62rem; margin-bottom: .05rem; }
.sa-settings .input-group { flex-wrap: nowrap; align-items: stretch; }
.sa-settings .input-group .form-control { height: 26px !important; min-height: 0; padding: 0 .4rem; font-size: .78rem !important; line-height: 1.2; }
.sa-settings .input-group-append .btn { height: 26px !important; width: 30px; padding: 0 !important; font-size: .72rem; line-height: 1; display: flex; align-items: center; justify-content: center; border-color: #ced4da; }
/* Company Settings as one line each (see the script at the end of the page): the name on the left,
   an on/off switch (Active / Inactive options) or a small select on the right. Switching saves at once. */
.sa-settings form.sa-set-row { display: flex; align-items: center; justify-content: space-between; gap: .5rem; margin: 0 !important; padding: .28rem 0; border-top: 1px solid #edf0f3; }
.sa-settings form.sa-set-row:first-of-type { border-top: 0; padding-top: 0; }
.sa-settings form.sa-set-row label:not(.sa-switch) { flex: 1 1 auto; min-width: 0; margin: 0; font-size: .76rem; font-weight: 600; color: #343a40; text-transform: none; letter-spacing: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.sa-settings form.sa-set-row .input-group { flex: 0 0 auto; width: auto; }
.sa-settings form.sa-set-row.sa-set-switch .input-group { display: none !important; }
.sa-settings form.sa-set-row .input-group-append { display: none; }
.sa-settings form.sa-set-row select.form-control { width: 128px; flex: 0 0 auto; border-radius: .25rem !important; }
.sa-settings form.sa-set-row .sa-switch, .sa-switch { position: relative; flex: 0 0 34px; width: 34px; max-width: 34px; height: 18px; margin: 0; cursor: pointer; overflow: visible; }
.sa-switch input { position: absolute; opacity: 0; width: 0; height: 0; }
.sa-switch span { position: absolute; inset: 0; background: #ced4da; border-radius: 999px; transition: background .15s; }
.sa-switch span::after { content: ''; position: absolute; top: 2px; left: 2px; width: 14px; height: 14px; background: #fff; border-radius: 50%; box-shadow: 0 1px 2px rgba(0,0,0,.25); transition: transform .15s; }
.sa-switch input:checked + span { background: #28a745; }
.sa-switch input:checked + span::after { transform: translateX(16px); }
.sa-switch input:focus-visible + span { box-shadow: 0 0 0 3px rgba(40,167,69,.25); }
.sa-switch.sa-busy { opacity: .55; pointer-events: none; }
.sa-actions { display: flex; flex-wrap: wrap; gap: .35rem; margin-top: .6rem; }
.sa-actions .btn { margin: 0 !important; }
.sa-actions-pair { display: inline-flex; flex-wrap: nowrap; gap: .35rem; }
.sa-actions-pair .btn { white-space: nowrap; padding-left: .45rem; padding-right: .45rem; }
.sa-status .badge { font-size: .78rem; padding: .35em .65em; }
.sa-status-label { display: block; font-size: .7rem; color: #6c757d; text-transform: uppercase; letter-spacing: .03em; margin: .55rem 0 .2rem; }
.sa-usage { min-width: 150px; }
.sa-usage-row { margin-bottom: .55rem; }
.sa-usage-head { display: flex; justify-content: space-between; font-size: .8rem; margin-bottom: .2rem; }
.sa-usage-head span:first-child { color: #6c757d; }
.sa-usage-head span:last-child { font-weight: 600; }
.sa-usage .progress { height: 5px; border-radius: 3px; }
.sa-usage-stats { border-top: 1px dashed #dee2e6; margin-top: .6rem; padding-top: .5rem; }
.sa-usage-stat { display: flex; justify-content: space-between; gap: .5rem; font-size: .78rem; line-height: 1.7; }
.sa-usage-stat span { color: #6c757d; white-space: nowrap; }
.sa-usage-stat strong { font-weight: 600; text-align: right; white-space: nowrap; }
.sa-plan-name { font-weight: 700; font-size: .95rem; margin: .55rem 0 .35rem; }
.sa-chip { display: inline-block; font-size: .72rem; background: #f1f3f5; border-radius: 1rem; padding: .15rem .55rem; margin: .15rem .15rem 0 0; color: #495057; }
.sa-control { min-width: 340px; }
.sa-section { border-top: 1px dashed #dee2e6; padding-top: .55rem; margin-top: .2rem; }
.sa-section:first-child { border-top: 0; padding-top: 0; margin-top: 0; }
.sa-group-line { display: flex; align-items: center; justify-content: space-between; gap: .5rem; font-size: .85rem; padding: .2rem .45rem; margin-bottom: .3rem; background: #f8fafc; border: 1px solid #e5e7eb; border-radius: .3rem; }
.sa-section-title { font-size: .72rem; font-weight: 700; color: #0d6efd; text-transform: uppercase; letter-spacing: .05em; margin-bottom: .4rem; }
.sa-control-actions { display: flex; gap: .4rem; border-top: 1px solid #e9ecef; padding-top: .6rem; margin-top: .2rem; }
.sa-control-actions .btn { min-width: 90px; margin: 0 !important; }
.sa-tools { display: flex; flex-wrap: wrap; gap: .35rem; }
.sa-tools .btn { margin: 0 !important; }
/* The companies table fits the screen (no side scroll): narrower columns, tighter cells. */
.sa-company-table td, .sa-company-table th { padding: .5rem .45rem; }
.sa-company-cell { min-width: 175px; }
.sa-contact { min-width: 215px; }
.sa-usage { min-width: 125px; }
.sa-control { min-width: 260px; }
.sa-actions-pair { flex-wrap: wrap; }
.sa-control-actions { flex-wrap: wrap; gap: .3rem; }
.sa-control-actions .btn { min-width: 0; font-size: .9rem; padding: .35rem .7rem; line-height: 1.4; white-space: nowrap; }
</style>

<?php // Growth & billing charts: per day / week / month / year (super_admin/dashboard_chart_data.php). ?>
<style>
.sa-charts{--sa-s1:#257de0;--sa-s2:#f47230;--sa-s3:#00b894;--sa-s4:#f2a600;--sa-s5:#7c3aed;--sa-grid:#e9ecef;--sa-text2:#666}
.sa-charts .sa-chart-box{position:relative;height:260px}
.sa-charts .sa-range .btn{min-width:72px}
.sa-charts .sa-chart-table{font-size:.82rem}
.sa-charts .sa-chart-title{font-size:.9rem;font-weight:600;margin-bottom:.35rem}
</style>
<div class="card sa-charts">
    <div class="card-header d-flex flex-wrap align-items-center" style="gap:.5rem">
        <h3 class="card-title mb-0"><i class="fas fa-chart-line mr-1"></i> Growth &amp; Billing</h3>
        <?php // Hidden at first: the eye button shows the charts (and loads their data then). ?>
        <button type="button" class="btn btn-sm btn-light ml-auto" id="sa-chart-eye" aria-expanded="false" aria-controls="sa-chart-body" title="Show the charts"><i class="fas fa-eye"></i></button>
        <div class="btn-group btn-group-sm sa-range sa-chart-tools d-none" role="group" aria-label="Chart period">
            <button type="button" class="btn btn-outline-primary active" data-range="daily">Daily</button>
            <button type="button" class="btn btn-outline-primary" data-range="weekly">Weekly</button>
            <button type="button" class="btn btn-outline-primary" data-range="monthly">Monthly</button>
            <button type="button" class="btn btn-outline-primary" data-range="yearly">Yearly</button>
        </div>
        <button type="button" class="btn btn-sm btn-light sa-chart-tools d-none" id="sa-chart-table-toggle" aria-expanded="false"><i class="fas fa-table mr-1"></i>Table</button>
    </div>
    <div class="card-body pb-2 d-none" id="sa-chart-body">
        <div class="row">
            <div class="col-lg-7 mb-3">
                <div class="sa-chart-title">Companies</div>
                <div class="sa-chart-box"><canvas id="sa-chart-companies" aria-label="Companies chart"></canvas></div>
            </div>
            <div class="col-lg-5 mb-3">
                <div class="sa-chart-title">Bill Amount Collected (BDT)</div>
                <div class="sa-chart-box"><canvas id="sa-chart-bill" aria-label="Bill amount chart"></canvas></div>
            </div>
        </div>
        <div id="sa-chart-table" class="table-responsive d-none"></div>
        <small class="text-muted d-block">Created: companies that signed up. Login: companies that logged in or used the software in the period (each once; recorded from when daily activity started). Online: the most companies online at the same time (recorded from today). Bill Active: the most companies with Bill Reminder on up to then. Bill Collected: companies whose bill was collected (approved payments); the right chart shows the amount.</small>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    if (!window.Chart || !window.fetch) return;
    var root = document.querySelector('.sa-charts'), css = getComputedStyle(root);
    var color = function (name) { return css.getPropertyValue(name).trim(); };
    var series = [
        {key: 'new_companies', label: 'Created Companies (signup)', color: color('--sa-s1')},
        {key: 'login_companies', label: 'Login (companies)', color: color('--sa-s5')},
        {key: 'active_companies', label: 'Online (max at once)', color: color('--sa-s2')},
        {key: 'bill_active', label: 'Bill Active', color: color('--sa-s3')},
        {key: 'bill_paid_from', label: 'Bill Collected (companies)', color: color('--sa-s4')}
    ];
    var grid = {color: color('--sa-grid')}, ticks = {color: color('--sa-text2')};
    var companiesChart = null, billChart = null, last = null;
    var money = function (v) { return Number(v || 0).toLocaleString('en-US', {maximumFractionDigits: 2}); };
    function draw(data) {
        last = data;
        var lineSets = series.map(function (s) {
            return {label: s.label, data: data[s.key], borderColor: s.color, backgroundColor: s.color, borderWidth: 2, pointRadius: data.labels.length > 15 ? 2 : 4, pointHoverRadius: 6, tension: 0, fill: false};
        });
        var common = {responsive: true, maintainAspectRatio: false, interaction: {mode: 'index', intersect: false}};
        if (companiesChart) companiesChart.destroy();
        companiesChart = new Chart(document.getElementById('sa-chart-companies'), {type: 'line', data: {labels: data.labels, datasets: lineSets},
            options: Object.assign({}, common, {plugins: {legend: {position: 'bottom', labels: {boxWidth: 12, color: ticks.color}}},
                scales: {x: {grid: {display: false}, ticks: ticks}, y: {beginAtZero: true, grid: grid, ticks: Object.assign({precision: 0}, ticks)}}})});
        if (billChart) billChart.destroy();
        // The amount written above each bar that has one (empty periods stay unlabelled).
        var barValues = {id: 'saBarValues', afterDatasetsDraw: function (chart) {
            var ctx = chart.ctx, meta = chart.getDatasetMeta(0);
            ctx.save(); ctx.font = '600 11px sans-serif'; ctx.fillStyle = ticks.color; ctx.textAlign = 'center'; ctx.textBaseline = 'bottom';
            meta.data.forEach(function (bar, i) { var v = chart.data.datasets[0].data[i]; if (v > 0) ctx.fillText(money(v), bar.x, bar.y - 4); });
            ctx.restore();
        }};
        billChart = new Chart(document.getElementById('sa-chart-bill'), {type: 'bar', plugins: [barValues], data: {labels: data.labels, datasets: [{label: 'Bill Amount (BDT)', data: data.bill_amount, backgroundColor: series[0].color, borderRadius: 4, maxBarThickness: 28}]},
            options: Object.assign({}, common, {plugins: {legend: {display: false}, tooltip: {callbacks: {label: function (c) { return 'BDT ' + money(c.parsed.y); }}}},
                layout: {padding: {top: 18}}, scales: {x: {grid: {display: false}, ticks: ticks}, y: {beginAtZero: true, grace: '10%', grid: grid, ticks: Object.assign({callback: function (v) { return money(v); }}, ticks)}}})});
        table();
    }
    function table() {
        var box = document.getElementById('sa-chart-table');
        if (!last || box.classList.contains('d-none')) return;
        var html = '<table class="table table-sm table-bordered sa-chart-table mb-2"><thead><tr><th>Period</th>' + series.map(function (s) { return '<th class="text-right">' + s.label + '</th>'; }).join('') + '<th class="text-right">Bill Amount (BDT)</th></tr></thead><tbody>';
        last.labels.forEach(function (label, i) {
            html += '<tr><td>' + label + '</td>' + series.map(function (s) { return '<td class="text-right">' + last[s.key][i] + '</td>'; }).join('') + '<td class="text-right">' + money(last.bill_amount[i]) + '</td></tr>';
        });
        box.innerHTML = html + '</tbody></table>';
    }
    function load(range) {
        fetch('dashboard_chart_data.php?range=' + encodeURIComponent(range), {credentials: 'same-origin'})
            .then(function (r) { return r.json(); })
            .then(function (data) { if (data && data.ok) draw(data); })
            .catch(function () {});
    }
    root.querySelectorAll('.sa-range .btn').forEach(function (button) {
        button.addEventListener('click', function () {
            root.querySelectorAll('.sa-range .btn').forEach(function (b) { b.classList.toggle('active', b === button); });
            load(button.getAttribute('data-range'));
        });
    });
    document.getElementById('sa-chart-table-toggle').addEventListener('click', function () {
        var box = document.getElementById('sa-chart-table');
        box.classList.toggle('d-none');
        this.setAttribute('aria-expanded', box.classList.contains('d-none') ? 'false' : 'true');
        table();
    });
    // The eye button: show / hide the charts; the data is loaded the first time they are shown.
    var loaded = false;
    document.getElementById('sa-chart-eye').addEventListener('click', function () {
        var body = document.getElementById('sa-chart-body');
        var show = body.classList.contains('d-none');
        body.classList.toggle('d-none', !show);
        root.querySelectorAll('.sa-chart-tools').forEach(function (el) { el.classList.toggle('d-none', !show); });
        this.setAttribute('aria-expanded', show ? 'true' : 'false');
        this.title = show ? 'Hide the charts' : 'Show the charts';
        this.innerHTML = show ? '<i class="fas fa-eye-slash"></i>' : '<i class="fas fa-eye"></i>';
        if (show && !loaded) { loaded = true; load('daily'); }
    });
});
</script>

<?php // Companies: no heading row (space); the total sits beside Search. ?>
<?php if ($sa_filtered) { // A reload of the page drops the filters / search (back to the one-company view). ?>
<script>
(function () {
    var nav = window.performance && performance.getEntriesByType ? performance.getEntriesByType('navigation')[0] : null;
    var reloaded = nav ? nav.type === 'reload' : (window.performance && performance.navigation && performance.navigation.type === 1);
    if (reloaded) location.replace(<?= json_encode(app_path('super_admin/index.php')) ?>);
})();
</script>
<?php } ?>
<div class="card">
    <div class="card-body">
        <?php // Company list filters (combined with the summary card filter above). ?>
        <form method="get" id="sa-list-form" class="form-row align-items-end sa-list-filters mb-2" data-no-ajax="true">
            <input type="hidden" name="card" value="<?= htmlspecialchars($sa_list['card']) ?>">
            <input type="hidden" name="pg" value="1">
            <div class="col-6 col-md-2 mb-2">
                <label class="small text-muted mb-1" for="sa-filter-type">Company Type</label>
                <select id="sa-filter-type" name="type" class="form-control form-control-sm<?= $sa_list['type'] !== '' ? ' border-primary' : '' ?>">
                    <option value="">None</option>
                    <option value="all"<?= $sa_list['type'] === 'all' ? ' selected' : '' ?>>All (every category)</option>
                    <?php foreach (company_type_options() as $type_key => $type_label) { ?>
                    <option value="<?= htmlspecialchars($type_key) ?>"<?= $sa_list['type'] === (string)$type_key ? ' selected' : '' ?>><?= htmlspecialchars($type_label) ?></option>
                    <?php } ?>
                </select>
            </div>
            <?php foreach (['mb' => 'Multi Branch', 'br' => 'Bill Reminder', 'eshop' => 'E-shop'] as $sa_filter_key => $sa_filter_label) { ?>
            <div class="col-6 col-md-2 mb-2">
                <label class="small text-muted mb-1" for="sa-filter-<?= $sa_filter_key ?>"><?= htmlspecialchars($sa_filter_label) ?></label>
                <select id="sa-filter-<?= $sa_filter_key ?>" name="<?= $sa_filter_key ?>" class="form-control form-control-sm<?= $sa_list[$sa_filter_key] !== '' ? ' border-primary' : '' ?>">
                    <option value="">None</option>
                    <option value="1"<?= $sa_list[$sa_filter_key] === '1' ? ' selected' : '' ?>>Active</option>
                    <option value="0"<?= $sa_list[$sa_filter_key] === '0' ? ' selected' : '' ?>>Inactive</option>
                </select>
            </div>
            <?php } ?>
            <div class="col-12 col-md mb-2">
                <label class="small text-muted mb-1 d-flex" for="sa-filter-q">Search<?php if ($sa_filtered) { // only after a filter or a search ?> <span class="ml-auto font-weight-bold text-dark">Search result: <?= str_pad((string)(int)$sa_list['total'], 2, '0', STR_PAD_LEFT); ?></span><?php } ?></label>
                <div class="input-group input-group-sm">
                    <input type="search" id="sa-filter-q" name="q" value="<?= htmlspecialchars($sa_list['q']) ?>" class="form-control" placeholder="Name, email, phone or ID">
                    <div class="input-group-append"><button type="submit" class="btn btn-primary" title="Search"><i class="fas fa-search"></i></button></div>
                </div>
            </div>
            <div class="col-auto mb-2">
                <button type="button" class="btn btn-sm btn-outline-secondary sa-filter-reset" id="sa-filter-clear" data-href="<?= htmlspecialchars(app_path('super_admin/index.php')) ?>" title="Reset filters" aria-label="Reset filters"><i class="fas fa-undo-alt"></i></button>
            </div>
        </form>
        <div id="sa-list-wrap">
        <div class="table-responsive"><table data-no-quick-load id="sa-company-list" class="table table-bordered table-hover sa-company-table">
            <thead>
                <tr>
                    <th>Company</th>
                    <th>Contact</th>
                    <th>Usage</th>
                    <th>Subscription</th>
                    <th width="360">Control</th>
                </tr>
            </thead>
            <tbody>
                <?php while($row = mysqli_fetch_assoc($companies)){
                    $is_single_user_license_company = $single_user_license_status === 'active'
                        && $single_user_license_company_id === (int)$row['id'];

                    if($single_user_license_status === 'active' && !$is_single_user_license_company){
                        continue;
                    }

                    $company_initial = strtoupper(function_exists('mb_substr') ? mb_substr(trim((string)$row['name']), 0, 1) : substr(trim((string)$row['name']), 0, 1));
                    $is_unlimited_plan = strtolower($row['subscription_status'] ?? '') === 'active';
                    $usage_items = [
                        ['Managers', (int)$row['manager_count'], (int)$row['max_managers'], $is_unlimited_plan],
                        ['Products', (int)$row['product_count'], (int)$row['max_products'], $is_unlimited_plan],
                        ['Invoices', (int)$row['invoice_count'], (int)$row['max_invoices_monthly'], $is_unlimited_plan],
                    ];
                ?>
                    <?php $sa_row_shop = eshop_company_settings($conn, (int)$row['id']); ?>
                    <tr data-company-id="<?= (int)$row['id']; ?>" data-online="<?= !empty($row['is_online']) ? '1' : '0'; ?>" data-recent="<?= !empty($row['is_recent']) ? '1' : '0'; ?>" data-idle="<?= !empty($row['is_idle']) ? '1' : '0'; ?>" data-idle3="<?= !empty($row['is_idle3']) ? '1' : '0'; ?>" data-sub="<?= htmlspecialchars(sa_subscription_state($row)); ?>"
                        data-type="<?= htmlspecialchars(normalize_company_type($row['company_type'] ?? 'Housing')); ?>" data-mb="<?= !empty($row['multi_branch_enabled']) ? '1' : '0'; ?>" data-br="<?= !empty($row['bill_reminder_enabled']) ? '1' : '0'; ?>" data-eshop="<?= !empty($sa_row_shop['enabled']) ? '1' : '0'; ?>">
                        <td class="sa-company-cell">
                            <div class="sa-company">
                                <?php // The company's profile photo (logo); its first letter when it has none. ?>
                                <?php $sa_avatar_file = basename(trim((string)($row['avatar'] ?? ''))); ?>
                                <div class="sa-avatar"><?php if ($sa_avatar_file !== '' && is_file(dirname(__DIR__) . '/uploads/avatars/' . $sa_avatar_file)) { ?><img src="<?= htmlspecialchars(app_path('uploads/avatars/' . rawurlencode($sa_avatar_file))); ?>" alt=""><?php } else { ?><?= htmlspecialchars($company_initial !== '' ? $company_initial : '?'); ?><?php } ?></div>
                                <div>
                                    <div class="sa-company-name">
                                        <?= htmlspecialchars($row['name']); ?> <span class="text-muted font-weight-normal" style="font-size:.85rem">[ID: <?= (int)$row['id']; ?>]<?php if(!empty($associate_customer_map[(int)$row['id']]['ref_name'])){ ?>, Ref: <?= htmlspecialchars($associate_customer_map[(int)$row['id']]['ref_name']); ?><?php } ?></span>
                                        <?php if(!empty($row['is_online'])){ ?><span class="sa-live" title="Online now"><span class="sa-live-dot"></span>Live</span><?php } ?>
                                        <?php if($is_single_user_license_company){ ?>
                                            <span class="text-warning ml-1" title="Single User Licence Activated">
                                                <i class="fas fa-crown"></i>
                                            </span>
                                            <span class="text-info ml-1" title="Licensed Company">
                                                <i class="fas fa-gem"></i>
                                            </span>
                                        <?php } ?>
                                    </div>
                                    <div class="sa-meta" title="Registered">
                                        <i class="far fa-calendar-plus"></i><?= htmlspecialchars(app_datetime($row['created_at'])); ?>
                                    </div>
                                    <div class="sa-meta" title="Last login">
                                        <i class="fas fa-sign-in-alt"></i><?= htmlspecialchars(app_datetime($row['last_login'] ?? null)); ?>
                                    </div>
                                    <?php if(!empty($row['last_seen_at'])){ ?>
                                        <div class="sa-meta" title="Last active">
                                            <i class="fas fa-signal"></i><?= htmlspecialchars(app_datetime($row['last_seen_at'])); ?>
                                        </div>
                                    <?php } ?>
                                </div>
                            </div>
                            <div class="sa-panel sa-settings">
                                <div class="sa-panel-title"><i class="fas fa-sliders-h mr-1"></i> Company Settings</div>
                                <form method="post" class="form-group">
                                    <input type="hidden" name="company_id" value="<?= (int)$row['id']; ?>">
                                    <input type="hidden" name="form_action" value="update_company_type">
                                    <label>Company Type</label>
                                    <div class="input-group input-group-sm">
                                        <?php $company_type = normalize_company_type($row['company_type'] ?? 'Housing'); ?>
                                        <select name="company_type" class="form-control">
                                            <?php foreach (company_type_options() as $type_key => $type_label) { ?>
                                            <option value="<?= htmlspecialchars($type_key) ?>" <?= $company_type === $type_key ? 'selected' : '' ?>><?= htmlspecialchars($type_label) ?></option>
                                            <?php } ?>
                                        </select>
                                        <div class="input-group-append">
                                            <button type="submit" class="btn btn-outline-primary" title="Update company type"><i class="fas fa-check"></i></button>
                                        </div>
                                    </div>
                                </form>
                                <form method="post" class="form-group mb-0">
                                    <input type="hidden" name="company_id" value="<?= (int)$row['id'] ?>">
                                    <input type="hidden" name="form_action" value="update_multi_branch">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['multi_branch_csrf']) ?>">
                                    <label>Multi Branch</label>
                                    <div class="input-group input-group-sm">
                                        <select name="multi_branch_enabled" class="form-control">
                                            <option value="1" <?= !empty($row['multi_branch_enabled']) ? 'selected' : '' ?>>Active</option>
                                            <option value="0" <?= empty($row['multi_branch_enabled']) ? 'selected' : '' ?>>Inactive</option>
                                        </select>
                                        <div class="input-group-append">
                                            <button type="submit" class="btn btn-outline-primary" title="Update multi branch"><i class="fas fa-check"></i></button>
                                        </div>
                                    </div>
                                </form>
                                <?php if (in_array($company_type, ['Stock Product', 'Fashion house'], true) && !empty($row['multi_branch_enabled'])) { $sa_brands_on = branch_brands_setting_on($conn, (int)$row['id']); ?>
                                <?php // Branch Brands: shown once Multi Branch is active for an Inventory / Fashion company. ?>
                                <form method="post" class="form-group mb-0 mt-2">
                                    <input type="hidden" name="company_id" value="<?= (int)$row['id'] ?>">
                                    <input type="hidden" name="form_action" value="update_branch_brands">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['multi_branch_csrf']) ?>">
                                    <label>Branch Brands</label>
                                    <div class="input-group input-group-sm">
                                        <select name="branch_brands_enabled" class="form-control">
                                            <option value="1" <?= $sa_brands_on ? 'selected' : '' ?>>Active</option>
                                            <option value="0" <?= !$sa_brands_on ? 'selected' : '' ?>>Inactive</option>
                                        </select>
                                        <div class="input-group-append">
                                            <button type="submit" class="btn btn-outline-primary" title="Update Branch Brands"><i class="fas fa-check"></i></button>
                                        </div>
                                    </div>
                                </form>
                                <?php } ?>
                                <?php // Create Invoice(CB): in place of Create Invoice in the Sales menu; off until turned on here. ?>
                                <form method="post" class="form-group mb-0 mt-2">
                                    <input type="hidden" name="company_id" value="<?= (int)$row['id'] ?>">
                                    <input type="hidden" name="form_action" value="update_cash_box_invoice">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['multi_branch_csrf']) ?>">
                                    <label>Create Invoice(CB)</label>
                                    <div class="input-group input-group-sm">
                                        <select name="invoice_cash_box_enabled" class="form-control">
                                            <option value="1" <?= !empty($row['invoice_cash_box_enabled']) ? 'selected' : '' ?>>Active</option>
                                            <option value="0" <?= empty($row['invoice_cash_box_enabled']) ? 'selected' : '' ?>>Inactive</option>
                                        </select>
                                        <div class="input-group-append">
                                            <button type="submit" class="btn btn-outline-primary" title="Update Create Invoice(CB)"><i class="fas fa-check"></i></button>
                                        </div>
                                    </div>
                                </form>
                                <?php // Ledger Documents: files on customer, vendor and staff ledgers; off until turned on here. ?>
                                <form method="post" class="form-group mb-0 mt-2">
                                    <input type="hidden" name="company_id" value="<?= (int)$row['id'] ?>">
                                    <input type="hidden" name="form_action" value="update_ledger_documents">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['multi_branch_csrf']) ?>">
                                    <label>Ledger Documents</label>
                                    <div class="input-group input-group-sm">
                                        <select name="ledger_documents_enabled" class="form-control">
                                            <option value="1" <?= !empty($row['ledger_documents_enabled']) ? 'selected' : '' ?>>Active</option>
                                            <option value="0" <?= empty($row['ledger_documents_enabled']) ? 'selected' : '' ?>>Inactive</option>
                                        </select>
                                        <div class="input-group-append">
                                            <button type="submit" class="btn btn-outline-primary" title="Update Ledger Documents"><i class="fas fa-check"></i></button>
                                        </div>
                                    </div>
                                </form>
                                <?php if (in_array($company_type, ['Stock Product', 'Fashion house'], true)) { ?>
                                <?php // Partner Shop (neighbouring-shop trading): Inventory & Sales and Fashion Retail, off until turned on here. ?>
                                <form method="post" class="form-group mb-0 mt-2">
                                    <input type="hidden" name="company_id" value="<?= (int)$row['id'] ?>">
                                    <input type="hidden" name="form_action" value="update_partner_shop">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['multi_branch_csrf']) ?>">
                                    <label>Partner Shop</label>
                                    <div class="input-group input-group-sm">
                                        <select name="partner_shop_enabled" class="form-control">
                                            <option value="1" <?= !empty($row['partner_shop_enabled']) ? 'selected' : '' ?>>Active</option>
                                            <option value="0" <?= empty($row['partner_shop_enabled']) ? 'selected' : '' ?>>Inactive</option>
                                        </select>
                                        <div class="input-group-append">
                                            <button type="submit" class="btn btn-outline-primary" title="Update Partner Shop"><i class="fas fa-check"></i></button>
                                        </div>
                                    </div>
                                </form>
                                <?php if ($company_type === 'Stock Product') { ?>
                                <?php // Route Sales: SR route sheets (issue, invoices, return, settlement). Off until turned on here. ?>
                                <form method="post" class="form-group mb-0 mt-2">
                                    <input type="hidden" name="company_id" value="<?= (int)$row['id'] ?>">
                                    <input type="hidden" name="form_action" value="update_route_sales">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['multi_branch_csrf']) ?>">
                                    <label>Wholesale Distribution</label>
                                    <div class="input-group input-group-sm">
                                        <select name="route_sales_enabled" class="form-control">
                                            <option value="1" <?= !empty($row['route_sales_enabled']) ? 'selected' : '' ?>>Active</option>
                                            <option value="0" <?= empty($row['route_sales_enabled']) ? 'selected' : '' ?>>Inactive</option>
                                        </select>
                                        <div class="input-group-append">
                                            <button type="submit" class="btn btn-outline-primary" title="Update Wholesale Distribution"><i class="fas fa-check"></i></button>
                                        </div>
                                    </div>
                                </form>
                                <?php
                                // Product options (Inventory & Sales only): Expired Product, Purchase Details, Product Serial / Warranty.
                                $sa_form_opts = json_decode((string)($row['product_form_options'] ?? ''), true);
                                $sa_form_opts = is_array($sa_form_opts) ? $sa_form_opts : [];
                                $sa_product_opts = [
                                    'expiry' => ['Expired Product', ($row['product_expiry_option'] ?? '') === 'active'],
                                    'serial' => ['Product Serial/Warranty/Service', !empty($sa_form_opts['serial'])],
                                    // Product Location: Rack No. on Add / Edit Product, shown beside the name on Sale / Purchase.
                                    'location' => ['Product Location', !empty($sa_form_opts['location'])],
                                ];
                                foreach ($sa_product_opts as $sa_opt_key => [$sa_opt_label, $sa_opt_on]) { ?>
                                <form method="post" class="form-group mb-0 mt-2">
                                    <input type="hidden" name="company_id" value="<?= (int)$row['id'] ?>">
                                    <input type="hidden" name="form_action" value="update_product_option">
                                    <input type="hidden" name="product_option" value="<?= $sa_opt_key ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['multi_branch_csrf']) ?>">
                                    <label><?= htmlspecialchars($sa_opt_label) ?></label>
                                    <div class="input-group input-group-sm">
                                        <select name="product_option_enabled" class="form-control">
                                            <option value="1" <?= $sa_opt_on ? 'selected' : '' ?>>Active</option>
                                            <option value="0" <?= !$sa_opt_on ? 'selected' : '' ?>>Inactive</option>
                                        </select>
                                        <div class="input-group-append">
                                            <button type="submit" class="btn btn-outline-primary" title="Update <?= htmlspecialchars($sa_opt_label) ?>"><i class="fas fa-check"></i></button>
                                        </div>
                                    </div>
                                </form>
                                <?php } ?>
                                <?php
                                // Invoice options (Inventory & Sales only): Sale by Model, Bill No. as Invoice No., Sale from any Branch.
                                $sa_invoice_opts = [
                                    'sale_by_model' => 'Sale by Model',
                                    'custom_doc_no' => 'Bill No. as Invoice No.',
                                    'sale_any_branch' => 'Sale from any Branch',
                                ];
                                foreach ($sa_invoice_opts as $sa_opt_key => $sa_opt_label) {
                                    $sa_opt_on = !empty($row[$sa_opt_key]);
                                    // Sale by Model = Sale by Model + Product Details (one switch): on when either is on.
                                    if ($sa_opt_key === 'sale_by_model') $sa_opt_on = $sa_opt_on || !empty($sa_form_opts['purchase_details']); ?>
                                <form method="post" class="form-group mb-0 mt-2">
                                    <input type="hidden" name="company_id" value="<?= (int)$row['id'] ?>">
                                    <input type="hidden" name="form_action" value="update_invoice_option">
                                    <input type="hidden" name="invoice_option" value="<?= $sa_opt_key ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['multi_branch_csrf']) ?>">
                                    <label><?= htmlspecialchars($sa_opt_label) ?></label>
                                    <div class="input-group input-group-sm">
                                        <select name="invoice_option_enabled" class="form-control">
                                            <option value="1" <?= $sa_opt_on ? 'selected' : '' ?>>Active</option>
                                            <option value="0" <?= !$sa_opt_on ? 'selected' : '' ?>>Inactive</option>
                                        </select>
                                        <div class="input-group-append">
                                            <button type="submit" class="btn btn-outline-primary" title="Update <?= htmlspecialchars($sa_opt_label) ?>"><i class="fas fa-check"></i></button>
                                        </div>
                                    </div>
                                </form>
                                <?php } ?>
                                <?php } ?>
                                <?php // Sell at Zero Stock: sales may take the stock below zero; vendor purchases fill it. Off until turned on here. ?>
                                <form method="post" class="form-group mb-0 mt-2">
                                    <input type="hidden" name="company_id" value="<?= (int)$row['id'] ?>">
                                    <input type="hidden" name="form_action" value="update_negative_stock">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['multi_branch_csrf']) ?>">
                                    <label>Sell at Zero Stock</label>
                                    <div class="input-group input-group-sm">
                                        <select name="negative_stock_enabled" class="form-control">
                                            <option value="1" <?= !empty($row['negative_stock_enabled']) ? 'selected' : '' ?>>Active</option>
                                            <option value="0" <?= empty($row['negative_stock_enabled']) ? 'selected' : '' ?>>Inactive</option>
                                        </select>
                                        <div class="input-group-append">
                                            <button type="submit" class="btn btn-outline-primary" title="Update Sell at Zero Stock"><i class="fas fa-check"></i></button>
                                        </div>
                                    </div>
                                </form>
                                <?php // Sell by Pcs/Pair/Set: each product gets a unit (Pcs, Pair, Set) shown beside its quantity on entry forms and prints. ?>
                                <form method="post" class="form-group mb-0 mt-2">
                                    <input type="hidden" name="company_id" value="<?= (int)$row['id'] ?>">
                                    <input type="hidden" name="form_action" value="update_qty_unit">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['multi_branch_csrf']) ?>">
                                    <label>Sell by Pcs/Pair/Set</label>
                                    <div class="input-group input-group-sm">
                                        <select name="qty_unit_enabled" class="form-control">
                                            <option value="1" <?= !empty($row['qty_unit_enabled']) ? 'selected' : '' ?>>Active</option>
                                            <option value="0" <?= empty($row['qty_unit_enabled']) ? 'selected' : '' ?>>Inactive</option>
                                        </select>
                                        <div class="input-group-append">
                                            <button type="submit" class="btn btn-outline-primary" title="Update Sell by Pcs/Pair/Set"><i class="fas fa-check"></i></button>
                                        </div>
                                    </div>
                                </form>
                                <?php if ($company_type === 'Stock Product') { // Create Invoice(DO): Delivery Order purchase and sale (Inventory & Sales only). ?>
                                <form method="post" class="form-group mb-0 mt-2">
                                    <input type="hidden" name="company_id" value="<?= (int)$row['id'] ?>">
                                    <input type="hidden" name="form_action" value="update_do_sales">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['multi_branch_csrf']) ?>">
                                    <label>Create Invoice(DO)</label>
                                    <div class="input-group input-group-sm">
                                        <select name="do_sales_enabled" class="form-control">
                                            <option value="1" <?= !empty($row['do_sales_enabled']) ? 'selected' : '' ?>>Active</option>
                                            <option value="0" <?= empty($row['do_sales_enabled']) ? 'selected' : '' ?>>Inactive</option>
                                        </select>
                                        <div class="input-group-append">
                                            <button type="submit" class="btn btn-outline-primary" title="Update Create Invoice(DO)"><i class="fas fa-check"></i></button>
                                        </div>
                                    </div>
                                </form>
                                <?php } ?>
                                <?php // Edit Any Invoice was removed (user, 2026-12-27): no company has it. ?>
                                <?php } ?>
                            </div>
                        </td>
                        <td class="sa-contact">
                            <form method="post" class="contact-edit-form">
                                <input type="hidden" name="company_id" value="<?= (int)$row['id']; ?>">
                                <input type="hidden" name="form_action" value="update_contact">
                                <div class="company-email-readonly sa-contact-line">
                                    <i class="far fa-envelope"></i><?= htmlspecialchars($row['email']); ?>
                                </div>
                                <div class="company-phone-readonly sa-contact-line">
                                    <i class="fas fa-phone-alt"></i><?= htmlspecialchars($row['phone']); ?>
                                </div>
                                <div class="company-profile-editor mt-2" style="display:none;">
                                    <input
                                        type="text"
                                        name="company_name"
                                        class="form-control form-control-sm company-profile-input mb-1"
                                        value="<?= htmlspecialchars($row['name']); ?>"
                                        placeholder="Company name"
                                        required>
                                    <input
                                        type="email"
                                        name="company_email"
                                        class="form-control form-control-sm company-profile-input mb-1"
                                        value="<?= htmlspecialchars($row['email']); ?>"
                                        placeholder="Email"
                                        required>
                                    <input
                                        type="text"
                                        name="company_phone"
                                        class="form-control form-control-sm company-profile-input mb-1"
                                        value="<?= htmlspecialchars($row['phone']); ?>"
                                        placeholder="Phone"
                                        required>
                                    <?php // Company profile (as on the company's own Profile page): address and website. ?>
                                    <textarea name="company_address" class="form-control form-control-sm mb-1" rows="2" maxlength="500" placeholder="Address"><?= htmlspecialchars((string)(($row['company_address'] ?? '') === 'None' ? '' : ($row['company_address'] ?? ''))); ?></textarea>
                                    <input type="text" name="company_website" class="form-control form-control-sm" maxlength="255" value="<?= htmlspecialchars((string)($row['company_website'] ?? '')); ?>" placeholder="Website (e.g. www.example.com)">
                                    <?php // A customer of the Associate Company: its Ref. (a staff member there) can be changed here. ?>
                                    <?php if(isset($associate_customer_map[(int)$row['id']])){ $sa_ref = (int)$associate_customer_map[(int)$row['id']]['ref_staff_id']; ?>
                                    <select name="associate_ref_staff_id" class="form-control form-control-sm mt-1" title="Ref. (Associate Company staff)">
                                        <option value="0">Ref. (Associate Company staff)</option>
                                        <?php foreach($associate_staff as $sa_staff_id => $sa_staff_name){ ?>
                                            <option value="<?= (int)$sa_staff_id; ?>" <?= $sa_ref === (int)$sa_staff_id ? 'selected' : ''; ?>>Ref: <?= htmlspecialchars($sa_staff_name); ?></option>
                                        <?php } ?>
                                    </select>
                                    <?php } ?>
                                    <small class="text-muted d-block mt-2 mb-1">Leave password fields blank to keep the current password.</small>
                                    <input
                                        type="password"
                                        name="company_password"
                                        class="form-control form-control-sm company-profile-input mb-1"
                                        placeholder="New password (minimum 6 characters)"
                                        autocomplete="new-password"
                                        minlength="6">
                                    <input
                                        type="password"
                                        name="company_password_confirm"
                                        class="form-control form-control-sm company-profile-input"
                                        placeholder="Confirm new password"
                                        autocomplete="new-password"
                                        minlength="6">
                                </div>
                                <div class="sa-actions">
                                    <button
                                        type="button"
                                        class="btn btn-outline-info btn-sm email-edit-toggle"
                                        onclick="return toggleCompanyProfileEdit(this);">
                                        Edit Profile
                                    </button>
                                    <?php // Create Invoice: this company as a customer of the Associate Company (associate_invoice.php). ?>
                                    <?php if((int)$row['id'] !== (int)$associate_company_id){ ?>
                                    <button
                                        type="button"
                                        class="btn btn-outline-primary btn-sm associate-invoice-btn"
                                        data-company="<?= (int)$row['id']; ?>"
                                        data-name="<?= htmlspecialchars($row['name']); ?>">
                                        <i class="fas fa-file-invoice mr-1"></i> Create Invoice
                                    </button>
                                    <?php } ?>
                                    <button
                                        type="submit"
                                        name="form_action"
                                        value="send_verify_link"
                                        class="btn btn-outline-warning btn-sm">
                                        <i class="fas fa-paper-plane mr-1"></i> Verify Link
                                    </button>
                                    <?php // Force Verify and Lead Download side by side on one line. ?>
                                    <span class="sa-actions-pair">
                                    <button
                                        type="submit"
                                        name="form_action"
                                        value="force_verify_company"
                                        class="btn btn-outline-success btn-sm"
                                        onclick="return confirm('Force verify this company without email confirmation?');">
                                        <i class="fas fa-check mr-1"></i> Force Verify
                                    </button>
                                    <a href="<?= htmlspecialchars(app_path('super_admin/index.php?download_leads=' . (int)$row['id'])); ?>" class="btn btn-outline-secondary btn-sm">
                                        <i class="fas fa-file-excel mr-1"></i> Lead Download
                                    </a>
                                    </span>
                                </div>
                            </form>
                            <form method="post" class="sa-panel">
                                <input type="hidden" name="company_id" value="<?= (int)$row['id']; ?>">
                                <input type="hidden" name="form_action" value="update_bill_reminder">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="sa-panel-title mb-0"><i class="far fa-bell mr-1"></i> Bill Reminder</span>
                                    <div class="custom-control custom-switch">
                                        <input
                                            type="checkbox"
                                            class="custom-control-input"
                                            id="bill_reminder_<?= (int)$row['id']; ?>"
                                            name="bill_reminder_enabled"
                                            value="1"
                                            <?= !empty($row['bill_reminder_enabled']) ? 'checked' : ''; ?>>
                                        <label class="custom-control-label" for="bill_reminder_<?= (int)$row['id']; ?>">
                                            <span class="sr-only">Enable bill reminder</span>
                                        </label>
                                    </div>
                                </div>
                                <div class="form-row">
                                    <div class="form-group col-6">
                                        <label>Bill Start Date</label>
                                        <input
                                            type="date"
                                            name="bill_reminder_start_date"
                                            class="form-control form-control-sm"
                                            title="Billing starts on this date and repeats every month on the same day."
                                            value="<?= htmlspecialchars((string)($row['bill_reminder_start_date'] ?? '')); ?>">
                                    </div>
                                    <div class="form-group col-6">
                                        <label>Service Charge</label>
                                        <input
                                            type="number"
                                            name="service_charge_amount"
                                            class="form-control form-control-sm"
                                            min="0"
                                            step="0.01"
                                            value="<?= htmlspecialchars(number_format((float)($row['service_charge_amount'] ?? 0), 2, '.', '')); ?>">
                                    </div>
                                </div>
                                <button type="submit" class="btn btn-outline-primary btn-sm btn-block">
                                    <i class="fas fa-save mr-1"></i> Save Reminder
                                </button>
                            </form>
                            <?php $company_shop = $sa_row_shop; ?>
                            <form method="post" action="eshop.php" class="sa-panel">
                                <input type="hidden" name="company_id" value="<?= (int)$row['id'] ?>">
                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['eshop_csrf']) ?>">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="sa-panel-title mb-0"><i class="fas fa-store mr-1"></i> E-shop</span>
                                    <?php if(!empty($company_shop['enabled'])){ ?>
                                        <span class="badge badge-success">Active</span>
                                    <?php } else { ?>
                                        <span class="badge badge-secondary">Inactive</span>
                                    <?php } ?>
                                </div>
                                <div class="form-row">
                                    <div class="form-group col-5">
                                        <label for="eshop-status-<?= (int)$row['id'] ?>">Status</label>
                                        <select id="eshop-status-<?= (int)$row['id'] ?>" name="enabled" class="form-control form-control-sm">
                                            <option value="0">Inactive</option>
                                            <option value="1" <?= !empty($company_shop['enabled']) ? 'selected' : '' ?>>Active</option>
                                        </select>
                                    </div>
                                    <div class="form-group col-7">
                                        <label for="eshop-slug-<?= (int)$row['id'] ?>">Shop URL</label>
                                        <input id="eshop-slug-<?= (int)$row['id'] ?>" name="slug" class="form-control form-control-sm" required minlength="3" maxlength="64" pattern="[a-z0-9][a-z0-9-]{1,62}[a-z0-9]" value="<?= htmlspecialchars($company_shop['slug'] ?? '') ?>" placeholder="company-name">
                                    </div>
                                </div>
                                <div class="form-group mb-2">
                                    <label for="eshop-domain-<?= (int)$row['id'] ?>">Custom Domain <small class="text-muted">(optional)</small></label>
                                    <input id="eshop-domain-<?= (int)$row['id'] ?>" name="custom_domain" class="form-control form-control-sm" maxlength="190" value="<?= htmlspecialchars($company_shop['custom_domain'] ?? '') ?>" placeholder="clientshop.com">
                                </div>
                                <small class="text-muted d-block text-break mb-2"><i class="fas fa-link mr-1"></i><?= htmlspecialchars(eshop_reserved_url($company_shop['slug'] ?? 'company-name')) ?></small>
                                <?php if(!empty($company_shop['custom_domain'])){ ?>
                                    <small class="text-muted d-block text-break mb-2"><i class="fas fa-globe mr-1"></i><?= htmlspecialchars(eshop_public_url($company_shop)) ?> <span class="text-muted">(needs DNS + SSL on the server)</span></small>
                                <?php } ?>
                                <button type="submit" class="btn btn-outline-primary btn-sm btn-block"><i class="fas fa-save mr-1"></i> Save E-shop</button>
                            </form>
                        </td>
                        <td class="sa-usage">
                            <?php foreach($usage_items as $usage_item){ ?>
                                <?php
                                [$usage_label, $usage_used, $usage_limit, $usage_unlimited] = $usage_item;
                                $usage_percent = !$usage_unlimited && $usage_limit > 0 ? min(100, round($usage_used / $usage_limit * 100)) : 0;
                                $usage_color = $usage_percent >= 90 ? 'danger' : ($usage_percent >= 70 ? 'warning' : 'success');
                                ?>
                                <div class="sa-usage-row">
                                    <div class="sa-usage-head">
                                        <span><?= htmlspecialchars($usage_label); ?></span>
                                        <span><?= $usage_used; ?> / <?= $usage_unlimited ? '&infin;' : $usage_limit; ?></span>
                                    </div>
                                    <div class="progress">
                                        <div class="progress-bar bg-<?= $usage_unlimited ? 'info' : $usage_color; ?>" style="width: <?= $usage_unlimited ? 100 : $usage_percent; ?>%;<?= $usage_unlimited ? ' opacity:.35;' : ''; ?>"></div>
                                    </div>
                                </div>
                            <?php } ?>
                            <?php
                            $stats = $company_stats[(int)$row['id']] ?? [];
                            $stat_lines = [
                                ['fa-images', 'Photos', number_format((int)($stats['photos'] ?? 0)) . ' · ' . $format_bytes($stats['photo_bytes'] ?? 0)],
                                ['fa-file-alt', 'Documents', number_format((int)($stats['documents'] ?? 0)) . ' · ' . $format_bytes($stats['document_bytes'] ?? 0)],
                                ['fa-users', 'Customers', number_format((int)($stats['customers'] ?? 0))],
                                ['fa-truck', 'Vendors', number_format((int)($stats['suppliers'] ?? 0))],
                                ['fa-shopping-basket', 'Purchases', number_format((int)($stats['purchases'] ?? 0))],
                                ['fa-user-tie', 'Staff', number_format((int)($stats['staff'] ?? 0))],
                                ['fa-code-branch', 'Branches', number_format((int)($stats['branches'] ?? 0))],
                                ['fa-wallet', 'Wallets', number_format((int)($stats['wallets'] ?? 0))],
                            ];
                            ?>
                            <div class="sa-usage-stats">
                                <?php foreach($stat_lines as [$stat_icon, $stat_label, $stat_value]){ ?>
                                    <div class="sa-usage-stat"><span><i class="fas <?= $stat_icon; ?> fa-fw mr-1"></i><?= htmlspecialchars($stat_label); ?></span><strong><?= htmlspecialchars($stat_value); ?></strong></div>
                                    <?php if($stat_label === 'Documents' && !empty($stats['document_types'])){ ?>
                                        <?php // One line per document type: PDF 3 · 2.1 MB ?>
                                        <?php ksort($stats['document_types']); foreach($stats['document_types'] as $document_ext => $document_type){ ?>
                                            <div class="sa-usage-stat small text-muted pl-3"><span><?= htmlspecialchars($document_ext); ?></span><span><?= number_format((int)$document_type['count']); ?> · <?= htmlspecialchars($format_bytes($document_type['bytes'])); ?></span></div>
                                        <?php } ?>
                                    <?php } ?>
                                <?php } ?>
                            </div>
                        </td>
                        <td class="sa-status">
                            <?php
                            $subscription_badge = [
                                'trial' => 'info',
                                'active' => 'success',
                                'expired' => 'warning',
                                'blocked' => 'danger',
                            ];
                            $subscription_key = strtolower($row['subscription_status'] ?? 'trial');
                            ?>
                            <span class="sa-status-label mt-0">Account</span>
                            <span class="badge badge-<?= htmlspecialchars($subscription_badge[$subscription_key] ?? 'secondary'); ?>">
                                <?= htmlspecialchars(ucfirst($subscription_key)); ?>
                            </span>
                            <span class="sa-status-label">Email</span>
                            <span class="badge badge-<?= (int)($row['email_verified'] ?? 0) === 1 ? 'success' : 'warning'; ?>">
                                <?= (int)($row['email_verified'] ?? 0) === 1 ? 'Verified' : 'Not Verified'; ?>
                            </span>
                            <div class="sa-plan-name">
                                <?= htmlspecialchars(strtolower($row['subscription_plan']) === 'trial' ? 'Trial' : $row['subscription_plan']); ?>
                            </div>
                            <div class="sa-meta">
                                <i class="far fa-clock"></i>Expires: <?= htmlspecialchars(!empty($row['subscription_expires_at']) ? app_date($row['subscription_expires_at']) : '-'); ?>
                            </div>
                            <span class="sa-chip"><?= htmlspecialchars($row['currency_code'] ?? 'BDT'); ?></span>
                            <span class="sa-chip"><?= htmlspecialchars($row['timezone_name'] ?? 'Asia/Dhaka'); ?></span>
                        </td>
                        <td>
                            <form method="post" class="sa-control">
                                <input type="hidden" name="company_id" value="<?= (int)$row['id']; ?>">

                                <?php // Help sidebar Pricing Plan: always shown (no per-company switch any more). ?>
                                <div class="sa-section">
                                    <div class="form-row">
                                        <div class="form-group col-md-12">
                                            <label>Subscription</label>
                                            <?php $trial_expiry_value = date('Y-m-d', strtotime($row['created_at'] . ' +30 days')); ?>
                                            <select
                                                name="subscription_status"
                                                class="form-control form-control-sm"
                                                data-trial-expiry="<?= htmlspecialchars($trial_expiry_value); ?>"
                                                data-current-date="<?= htmlspecialchars(date('Y-m-d')); ?>">
                                                <?php foreach(['trial','active','expired','blocked'] as $status_option){ ?>
                                                    <option
                                                        value="<?= $status_option; ?>"
                                                        <?= $row['subscription_status'] === $status_option ? 'selected' : ''; ?>>
                                                        <?= ucfirst($status_option); ?>
                                                    </option>
                                                <?php } ?>
                                            </select>
                                        </div>
                                        <div class="form-group col-6">
                                            <label>Plan</label>
                                            <input
                                                type="text"
                                                class="form-control form-control-sm subscription-plan-display"
                                                value="<?= htmlspecialchars($row['subscription_plan'] ?? ucfirst($row['subscription_status'] ?? 'trial')); ?>"
                                                readonly>
                                        </div>
                                        <div class="form-group col-6">
                                            <label>Expires</label>
                                            <input
                                                type="date"
                                                name="subscription_expires_at"
                                                class="form-control form-control-sm subscription-expires-input"
                                                value="<?= htmlspecialchars($row['subscription_expires_at'] ?? ''); ?>">
                                        </div>
                                    </div>
                                </div>

                                <div class="sa-section">
                                    <div class="form-row">
                                        <div class="form-group col-4">
                                            <label>Managers</label>
                                            <input
                                                type="text"
                                                name="max_managers"
                                                class="form-control form-control-sm subscription-limit-input"
                                                data-trial-value="<?= (int)$trial_manager_limit; ?>"
                                                data-current-value="<?= (int)$row['max_managers']; ?>"
                                                data-unlimited-value="<?= (int)$unlimited_limit_value; ?>"
                                                value="<?= strtolower($row['subscription_status'] ?? '') === 'active' ? 'Unlimited' : (int)$row['max_managers']; ?>">
                                        </div>
                                        <div class="form-group col-4">
                                            <label>Products</label>
                                            <input
                                                type="text"
                                                name="max_products"
                                                class="form-control form-control-sm subscription-limit-input"
                                                data-trial-value="<?= (int)$trial_product_limit; ?>"
                                                data-current-value="<?= (int)$row['max_products']; ?>"
                                                data-unlimited-value="<?= (int)$unlimited_limit_value; ?>"
                                                value="<?= strtolower($row['subscription_status'] ?? '') === 'active' ? 'Unlimited' : (int)$row['max_products']; ?>">
                                        </div>
                                        <div class="form-group col-4">
                                            <label>Invoices</label>
                                            <input
                                                type="text"
                                                name="max_invoices_monthly"
                                                class="form-control form-control-sm subscription-limit-input"
                                                data-trial-value="<?= (int)$trial_invoice_limit; ?>"
                                                data-current-value="<?= (int)$row['max_invoices_monthly']; ?>"
                                                data-unlimited-value="<?= (int)$unlimited_limit_value; ?>"
                                                value="<?= strtolower($row['subscription_status'] ?? '') === 'active' ? 'Unlimited' : (int)$row['max_invoices_monthly']; ?>">
                                        </div>
                                    </div>
                                </div>

                                <div class="sa-section">
                                    <div class="form-row">
                                        <div class="form-group col-4">
                                            <label>Currency</label>
                                            <input
                                                type="text"
                                                name="currency_code"
                                                class="form-control form-control-sm"
                                                maxlength="10"
                                                value="<?= htmlspecialchars($row['currency_code'] ?? 'BDT'); ?>">
                                        </div>
                                        <div class="form-group col-4">
                                            <label>Timezone</label>
                                            <select name="timezone_name" class="form-control form-control-sm">
                                                <?php foreach($timezone_options as $timezone_value => $timezone_label){ ?>
                                                    <option
                                                        value="<?= htmlspecialchars($timezone_value); ?>"
                                                        <?= ($row['timezone_name'] ?? 'Asia/Dhaka') === $timezone_value ? 'selected' : ''; ?>>
                                                        <?= htmlspecialchars($timezone_label); ?>
                                                    </option>
                                                <?php } ?>
                                            </select>
                                        </div>
                                        <div class="form-group col-4">
                                            <label>Date Format</label>
                                            <select name="date_format" class="form-control form-control-sm">
                                                <?php foreach($date_format_options as $format_value => $format_label){ ?>
                                                    <option
                                                        value="<?= htmlspecialchars($format_value); ?>"
                                                        <?= ($row['date_format'] ?? $trial_date_format) === $format_value ? 'selected' : ''; ?>>
                                                        <?= htmlspecialchars($format_label); ?>
                                                    </option>
                                                <?php } ?>
                                            </select>
                                        </div>
                                    </div>
                                </div>

                                <div class="sa-control-actions">
                                    <button
                                        type="submit"
                                        name="form_action"
                                        value="update_company"
                                        class="btn btn-primary btn-sm">
                                        <i class="fas fa-save mr-1"></i> Update
                                    </button>
                                    <button
                                        type="button"
                                        class="btn btn-outline-danger btn-sm" title="Delete Company"
                                        onclick="showDeleteConfirm(this);">
                                        <i class="fas fa-trash-alt mr-1"></i> Delete
                                    </button>
                                    <input type="hidden" name="admin_access_csrf" value="<?= htmlspecialchars($_SESSION['admin_access_csrf']); ?>">
                                    <button
                                        type="submit"
                                        name="admin_access_company"
                                        value="<?= (int)$row['id']; ?>"
                                        formaction="<?= htmlspecialchars(app_path('super_admin/admin_access.php')); ?>"
                                        formnovalidate
                                        class="btn btn-outline-dark btn-sm"
                                        title="Open this company as its admin in this tab (no password). Return to Super Admin from the top bar.">
                                        <i class="fas fa-user-shield mr-1"></i> Admin Access
                                    </button>
                                    <?php // Live Support: ask a logged-in user of this company to share their screen (assets/js/live_support_admin.js). ?>
                                    <button type="button" class="btn btn-outline-primary btn-sm js-live-support" data-company="<?= (int)$row['id']; ?>" data-name="<?= htmlspecialchars($row['name']); ?>" title="Ask a logged-in user (admin or staff) to accept, then work on their pages together.">
                                        <i class="fas fa-headset mr-1"></i> Live Support
                                    </button>
                                </div>

                                <div class="delete-confirm-box alert alert-danger mt-2 mb-0 p-2" style="display:none;">
                                    <div class="form-group mb-2">
                                        <label class="text-danger">Super Admin Password</label>
                                        <input
                                            type="password"
                                            name="super_admin_password"
                                            class="form-control form-control-sm"
                                            autocomplete="current-password"
                                            placeholder="Enter password to delete">
                                    </div>
                                    <button
                                        type="submit"
                                        name="form_action"
                                        value="delete_company"
                                        class="btn btn-danger btn-sm"
                                        onclick="return confirm('Delete this company and all related data permanently? Its uploaded photos, logos and seals will also be removed from the server.');">
                                        Confirm Delete
                                    </button>
                                    <button
                                        type="button"
                                        class="btn btn-secondary btn-sm ml-1"
                                        onclick="hideDeleteConfirm(this);">
                                        Cancel
                                    </button>
                                </div>
                            </form>

                            <div class="sa-panel">
                                <div class="sa-panel-title"><i class="fas fa-tools mr-1"></i> Tools</div>
                                <div class="sa-tools">
                                    <a
                                        href="<?= htmlspecialchars(app_path('tools/export.php?company_id=' . (int)$row['id'])); ?>"
                                        class="btn btn-outline-success btn-sm">
                                        <i class="fas fa-file-export"></i> Export
                                    </a>
                                    <a
                                        href="<?= htmlspecialchars(app_path('tools/import.php?company_id=' . (int)$row['id'])); ?>"
                                        class="btn btn-outline-primary btn-sm">
                                        <i class="fas fa-file-import"></i> Import
                                    </a>
                                    <a
                                        href="<?= htmlspecialchars(app_path('tools/delete_data.php?company_id=' . (int)$row['id'])); ?>"
                                        class="btn btn-outline-danger btn-sm">
                                        <i class="fas fa-trash"></i> Delete All Data
                                    </a>
                                    <?php if ($company_type === 'Stock Product') { // Offline version: this company's own copy for its PC (database + its files + guide), read only here. ?>
                                    <a
                                        href="<?= htmlspecialchars(app_path('super_admin/offline_package.php?company_id=' . (int)$row['id'])); ?>"
                                        class="btn btn-outline-dark btn-sm"
                                        title="Download this company's offline version package (database, its files, install guide)"
                                        onclick="return confirm('Make the offline package of this company? Only its own data is put in; nothing here is changed.');">
                                        <i class="fas fa-laptop"></i> Offline Package
                                    </a>
                                    <a
                                        href="<?= htmlspecialchars(app_path('super_admin/offline_program.php?company_id=' . (int)$row['id'])); ?>"
                                        class="btn btn-outline-dark btn-sm"
                                        title="Download the You2 Biz program for this company's offline copy (take a new one after each update)"
                                        onclick="return confirm('Make the offline program (all program files, about a minute)? Nothing here is changed.');">
                                        <i class="fas fa-file-archive"></i> Offline Program
                                    </a>
                                    <a
                                        href="<?= htmlspecialchars(app_path('super_admin/offline_license.php?company_id=' . (int)$row['id'])); ?>"
                                        class="btn btn-outline-dark btn-sm"
                                        title="Make the license key of this company's offline copy (PC ID + expiry)">
                                        <i class="fas fa-key"></i> Offline License
                                    </a>
                                    <?php } ?>
                                </div>
                            </div>
                        </td>
                    </tr>
                <?php } ?>
                <?php if (!$sa_page_ids) { ?>
                    <tr><td colspan="5" class="text-center text-muted py-4">No company found.</td></tr>
                <?php } ?>
            </tbody>
        </table></div>
        <?php
        $sa_from = $sa_list['total'] ? ($sa_list['pg'] - 1) * $sa_list['per'] + 1 : 0;
        $sa_to = min($sa_list['total'], $sa_list['pg'] * $sa_list['per']);
        ?>
        <div class="d-flex flex-wrap justify-content-end align-items-center mt-2" id="sa-list-footer">
            <?php // Paging only for a filtered list (no filter: one company, nothing to page). ?>
            <?php if ($sa_filtered && $sa_list['pages'] > 1) { ?>
            <ul class="pagination pagination-sm mb-2">
                <li class="page-item<?= $sa_list['pg'] <= 1 ? ' disabled' : '' ?>"><a class="page-link" data-page="<?= max(1, $sa_list['pg'] - 1) ?>" href="<?= htmlspecialchars($sa_list_url(['pg' => max(1, $sa_list['pg'] - 1)])) ?>">Previous</a></li>
                <?php
                $sa_last_shown = 0;
                for ($sa_p = 1; $sa_p <= $sa_list['pages']; $sa_p++) {
                    if ($sa_p !== 1 && $sa_p !== $sa_list['pages'] && abs($sa_p - $sa_list['pg']) > 2) continue;
                    if ($sa_last_shown && $sa_p > $sa_last_shown + 1) { ?>
                <li class="page-item disabled"><span class="page-link">&hellip;</span></li>
                    <?php } $sa_last_shown = $sa_p; ?>
                <li class="page-item<?= $sa_p === $sa_list['pg'] ? ' active' : '' ?>"><a class="page-link" data-page="<?= $sa_p ?>" href="<?= htmlspecialchars($sa_list_url(['pg' => $sa_p])) ?>"><?= $sa_p ?></a></li>
                <?php } ?>
                <li class="page-item<?= $sa_list['pg'] >= $sa_list['pages'] ? ' disabled' : '' ?>"><a class="page-link" data-page="<?= min($sa_list['pages'], $sa_list['pg'] + 1) ?>" href="<?= htmlspecialchars($sa_list_url(['pg' => min($sa_list['pages'], $sa_list['pg'] + 1)])) ?>">Next</a></li>
            </ul>
            <?php } ?>
        </div>
        </div>
        <?php if ($sa_filtered && $sa_list['pages'] > 1) { ?>
        <script>
        // The other pages load in the background after this one, so Previous / a page / Next opens at once.
        (function () {
            var wrap = document.getElementById('sa-list-wrap');
            if (!wrap || !window.fetch || !window.DOMParser) return;
            var pages = <?= (int)$sa_list['pages'] ?>, current = <?= (int)$sa_list['pg'] ?>, cache = {};
            var urls = <?= json_encode(array_map(fn($p) => $sa_list_url(['pg' => $p]), range(1, min((int)$sa_list['pages'], 30)))) ?>;
            cache[current] = wrap.innerHTML;
            function show(page) {
                wrap.innerHTML = cache[page];
                current = page;
                wrap.querySelectorAll('select[name="subscription_status"]').forEach(function (select) {
                    select.dispatchEvent(new CustomEvent('change', {bubbles: true, detail: {initial: true}}));
                });
                var top = wrap.getBoundingClientRect().top + window.pageYOffset - 70;
                if (window.pageYOffset > top) window.scrollTo(0, top);
            }
            wrap.addEventListener('click', function (event) {
                var link = event.target.closest('a[data-page]');
                if (!link) return;
                var page = parseInt(link.getAttribute('data-page'), 10);
                if (!cache[page] || event.ctrlKey || event.metaKey) return; // not loaded yet: open the page
                event.preventDefault();
                if (page === current) return;
                show(page);
                if (window.history.pushState) history.pushState({saPage: page}, '', link.getAttribute('href'));
            });
            window.addEventListener('popstate', function (event) { if (event.state && event.state.saPage && cache[event.state.saPage]) show(event.state.saPage); });
            if (window.history.replaceState) history.replaceState({saPage: current}, '', location.href);
            // One page after another, after the page has finished loading.
            var queue = [];
            for (var p = 1; p <= urls.length; p++) if (p !== current) queue.push(p);
            function next() {
                var page = queue.shift();
                if (!page) return;
                fetch(urls[page - 1], {credentials: 'same-origin'}).then(function (r) { return r.text(); }).then(function (html) {
                    var part = new DOMParser().parseFromString(html, 'text/html').getElementById('sa-list-wrap');
                    if (part) cache[page] = part.innerHTML;
                }).catch(function () {}).then(next);
            }
            window.addEventListener('load', function () { setTimeout(next, 300); });
        })();
        </script>
        <?php } ?>
    </div>
</div>

<div class="modal fade" id="singleUserLicenseModal" tabindex="-1" role="dialog" aria-labelledby="singleUserLicenseModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <form method="post" enctype="multipart/form-data" class="modal-content">
            <input type="hidden" name="form_action" value="update_single_user_license">
            <div class="modal-header">
                <h5 class="modal-title" id="singleUserLicenseModalLabel">Single User Licence</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <div class="alert alert-info">
                    Active korle selected company branding login/forgot page e use hobe, site favicon/title replace hobe, ebong public registration bondho thakbe.
                </div>

                <div class="form-group">
                    <label>Status</label>
                    <select name="license_status" class="form-control">
                        <option value="active" <?= $single_user_license_status === 'active' ? 'selected' : ''; ?>>Active</option>
                        <option value="inactive" <?= $single_user_license_status !== 'active' ? 'selected' : ''; ?>>Inactive</option>
                    </select>
                </div>

                <div class="form-group">
                    <label>Company</label>
                    <select name="license_company_id" class="form-control">
                        <option value="">Select Company</option>
                        <?php while($license_company = mysqli_fetch_assoc($license_companies)){ ?>
                            <option value="<?= (int)$license_company['id']; ?>" <?= $single_user_license_company_id === (int)$license_company['id'] ? 'selected' : ''; ?>>
                                <?= htmlspecialchars($license_company['name'] . ' - ' . $license_company['email']); ?>
                            </option>
                        <?php } ?>
                    </select>
                </div>

                <div class="form-group">
                    <label>Logo</label>
                    <?php if($single_user_license_logo_url !== ''){ ?>
                        <div class="mb-2">
                            <img src="<?= htmlspecialchars($single_user_license_logo_url); ?>" alt="Single user licence logo" style="max-height:72px;max-width:220px;">
                        </div>
                    <?php } ?>
                    <input type="file" name="license_logo" class="form-control-file" accept=".png,.jpg,.jpeg,.webp">
                    <small class="text-muted">Max 2MB. Ei logo login/forgot left side main logo ebong full site favicon hisebe use hobe.</small>
                </div>

                <div class="form-group">
                    <label>Site Title</label>
                    <input type="text" name="license_site_title" class="form-control" value="<?= htmlspecialchars($single_user_license_site_title); ?>" placeholder="Example: ExploreX ERP">
                </div>

                <div class="form-group mb-0">
                    <label>Company Slogan</label>
                    <textarea name="license_slogan" class="form-control" rows="3" placeholder="Company slogan"><?= htmlspecialchars($single_user_license_slogan); ?></textarea>
                    <small class="text-muted">Login/Forgot Password page er slogan replace korbe.</small>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-success"><i class="fas fa-save"></i> Save Licence</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="createCompanyModal" tabindex="-1" role="dialog" aria-labelledby="createCompanyModalLabel" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <form method="post" class="modal-content">
            <input type="hidden" name="form_action" value="create_company">
            <div class="modal-header">
                <h5 class="modal-title" id="createCompanyModalLabel">Create Verified Company</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label for="company_name">Company or Account Name</label>
                    <input type="text" id="company_name" name="company_name" class="form-control" required autocomplete="organization">
                </div>
                <div class="form-group">
                    <label>Company Type</label>
                    <?php foreach (company_type_options() as $type_key => $type_label) { ?>
                    <div class="custom-control custom-radio">
                        <input type="radio" id="create_company_type_<?= htmlspecialchars(str_replace(' ', '_', $type_key)) ?>" name="company_type" value="<?= htmlspecialchars($type_key) ?>" class="custom-control-input" required>
                        <label class="custom-control-label" for="create_company_type_<?= htmlspecialchars(str_replace(' ', '_', $type_key)) ?>"><?= htmlspecialchars($type_label) ?></label>
                    </div>
                    <?php } ?>
                </div>
                <div class="form-group">
                    <label for="company_email">Email</label>
                    <input type="email" id="company_email" name="company_email" class="form-control" required autocomplete="email">
                </div>
                <div class="form-group">
                    <label for="company_phone">Phone</label>
                    <input type="text" id="company_phone" name="company_phone" class="form-control" required autocomplete="tel">
                </div>
                <div class="form-group mb-0">
                    <label for="company_password">Password</label>
                    <input type="password" id="company_password" name="company_password" class="form-control" minlength="6" required autocomplete="new-password">
                    <small class="text-muted">The company will be created active and email-verified. No verification link will be sent.</small>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-building"></i> Create Company</button>
            </div>
        </form>
    </div>
</div>

<?php
// Summary cards: the dashboard's drag / Edit / Reset Layout (needs jQuery UI).
$sa_cards_layout_key = 'you2biz.superadmin.cards.layout.v2';
$page_script = '
<script>window.dashBsTooltip = $.fn.tooltip; window.dashBsButton = $.fn.button;</script>
<script src="' . htmlspecialchars(app_path('adminlte/plugins/jquery-ui/jquery-ui.min.js')) . '"></script>
<script>
// jQuery UI has its own tooltip / button widgets; keep the Bootstrap ones.
$.fn.tooltip = window.dashBsTooltip;
$.fn.button = window.dashBsButton;
</script>
<script src="' . htmlspecialchars(app_path('assets/js/dashboard_layout.js') . '?v=' . @filemtime(dirname(__DIR__) . '/assets/js/dashboard_layout.js')) . '"></script>
<script src="' . htmlspecialchars(app_path('assets/js/super_admin_ajax.js') . '?v=' . @filemtime(dirname(__DIR__) . '/assets/js/super_admin_ajax.js')) . '"></script>
<script>
$(function () {
    if (window.DashboardLayout) {
        DashboardLayout.init({ storageKey: ' . json_encode($sa_cards_layout_key) . ', resetLink: "#dashLayoutReset", defaultPanelOrder: [] });
    }
});
</script>
<script>
$(function () {
    if($("#subscriptionRequestsTable").length){
        $("#subscriptionRequestsTable").DataTable({
            responsive: true,
            autoWidth: false,
            pageLength: 10,
            order: []
        });
    }
});

function showDeleteConfirm(button){
    var form = button.closest("form");
    var box = form ? form.querySelector(".delete-confirm-box") : null;

    if(box){
        box.style.display = "block";
        var input = box.querySelector("input[name=\"super_admin_password\"]");

        if(input){
            input.focus();
        }
    }
}

function toggleCompanyProfileEdit(button){
    if(!button){
        return false;
    }

    var form = button.closest(".contact-edit-form");
    var input = form ? form.querySelector(".company-profile-input") : null;
    var readonlyBox = form ? form.querySelector(".company-email-readonly") : null;
    var phoneReadonly = form ? form.querySelector(".company-phone-readonly") : null;
    var editorBox = form ? form.querySelector(".company-profile-editor") : null;
    var actionInput = form ? form.querySelector("input[name=\"form_action\"]") : null;

    if(!form || !input || !actionInput || !readonlyBox || !phoneReadonly || !editorBox){
        return false;
    }

    if(button.getAttribute("type") === "submit"){
        actionInput.value = "update_contact";
        return true;
    }

    readonlyBox.style.display = "none";
    phoneReadonly.style.display = "none";
    editorBox.style.display = "block";
    input.focus();
    input.select();
    actionInput.value = "update_contact";
    button.textContent = "Update Profile";
    button.type = "submit";
    return false;
}

function hideDeleteConfirm(button){
    var box = button.closest(".delete-confirm-box");

    if(box){
        box.style.display = "none";
        var input = box.querySelector("input[name=\"super_admin_password\"]");

        if(input){
            input.value = "";
        }
    }
}

document.addEventListener("change", function(event){
    if(event.target && event.target.name === "subscription_status"){
        // On page load only the read-only state is set; the saved values stay as they are.
        var initial = !!event.detail && event.detail.initial === true;
        var form = event.target.closest("form");
        var planInput = form ? form.querySelector(".subscription-plan-display") : null;
        var expiresInput = form ? form.querySelector(".subscription-expires-input") : null;
        var limitInputs = form ? form.querySelectorAll(".subscription-limit-input") : [];
        var value = event.target.value || "trial";

        if(planInput && !initial){
            planInput.value = value === "active"
                ? "Basic"
                : value.charAt(0).toUpperCase() + value.slice(1);
        }

        if(expiresInput){
            if(value === "trial"){
                expiresInput.disabled = false;
                if(!initial){
                    expiresInput.value = event.target.getAttribute("data-trial-expiry") || "";
                }
            }else if(value === "active"){
                expiresInput.value = "";
                expiresInput.disabled = true;
            }else if(value === "expired" || value === "blocked"){
                expiresInput.disabled = false;
                if(!initial){
                    expiresInput.value = event.target.getAttribute("data-current-date") || "";
                }
            }else{
                expiresInput.disabled = false;
            }
        }

        limitInputs.forEach(function(input){
            if(value === "active"){
                input.value = "Unlimited";
                input.readOnly = true;
            }else if(value === "trial"){
                // Trial starts from the default limits and Super Admin may change them.
                if(!initial){
                    input.value = input.getAttribute("data-trial-value") || "0";
                }
                input.readOnly = false;
            }else if(initial){
                input.readOnly = false;
            }else{
                var currentValue = input.getAttribute("data-current-value") || "0";

                if(currentValue === input.getAttribute("data-unlimited-value")){
                    currentValue = "0";
                }

                input.value = currentValue;
                input.readOnly = false;
            }
        });
    }
});

document.addEventListener("DOMContentLoaded", function(){
    document.querySelectorAll("select[name=\"subscription_status\"]").forEach(function(select){
        select.dispatchEvent(new CustomEvent("change", {bubbles: true, detail: {initial: true}}));
    });
});
</script>
';

// Live Support (company card button): settings for assets/js/live_support_admin.js.
$page_script .= '<script>window.LS_ADMIN=' . json_encode(['url' => app_path('super_admin/live_support.php'), 'csrf' => $_SESSION['admin_access_csrf']], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ';</script>'
    . '<script src="' . htmlspecialchars(app_path('assets/js/live_support_admin.js') . '?v=' . (int)@filemtime(__DIR__ . '/../assets/js/live_support_admin.js')) . '"></script>';

// Create Invoice (company card): the popup, and the invoice PDF download (assets/js/invoice_pdf.js).
$sa_asset_v = static fn($file) => app_path($file) . '?v=' . (int)@filemtime(dirname(__DIR__) . '/' . $file);
$page_script .= '<script>window.ASSOCIATE_INVOICE=' . json_encode(['url' => app_path('super_admin/associate_invoice.php'), 'csrf' => $_SESSION['admin_access_csrf']], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ';'
    . 'window.INVOICE_PDF=' . json_encode(['libs' => [$sa_asset_v('assets/vendor/html2canvas.min.js'), $sa_asset_v('assets/vendor/jspdf.umd.min.js')]], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ';</script>'
    . '<script src="' . htmlspecialchars($sa_asset_v('assets/js/invoice_pdf.js')) . '"></script>'
    . '<script src="' . htmlspecialchars($sa_asset_v('assets/js/associate_invoice.js')) . '"></script>';

// Company Settings: each option on one line. An Active / Inactive option becomes an on/off switch
// that saves at once (it sets the select and sends its form, as the ✓ did); Company Type keeps a
// small select that saves when changed. The list is swapped by paging / search, so it runs again then.
$page_script .= <<<'SAS'
<script>
(function () {
    function enhance(root) {
        (root || document).querySelectorAll('.sa-settings form:not(.sa-set-row)').forEach(function (form) {
            var select = form.querySelector('select'), label = form.querySelector('label');
            if (!select || !label) return;
            form.classList.add('sa-set-row');
            var send = function () { if (form.requestSubmit) form.requestSubmit(); else form.submit(); };
            var texts = [].map.call(select.options, function (o) { return o.text.trim().toLowerCase(); });
            var onIndex = texts.indexOf('active'), offIndex = texts.indexOf('inactive');
            if (select.options.length === 2 && onIndex >= 0 && offIndex >= 0) {
                form.classList.add('sa-set-switch');
                var sw = document.createElement('label');
                sw.className = 'sa-switch';
                sw.title = label.textContent.trim() + ': Active / Inactive';
                sw.innerHTML = '<input type="checkbox" aria-label="' + label.textContent.trim().replace(/"/g, '') + '"><span></span>';
                var box = sw.querySelector('input');
                box.checked = select.selectedIndex === onIndex;
                box.addEventListener('change', function () {
                    select.selectedIndex = box.checked ? onIndex : offIndex;
                    sw.classList.add('sa-busy');
                    send();
                });
                form.appendChild(sw);
            } else {
                select.addEventListener('change', send);
            }
        });
    }
    document.addEventListener('DOMContentLoaded', function () {
        enhance(document);
        var wrap = document.getElementById('sa-list-wrap');
        if (wrap && window.MutationObserver) new MutationObserver(function () { enhance(wrap); }).observe(wrap, {childList: true, subtree: true});
    });
})();
</script>
SAS;

require_once '../includes/footer.php';
?>
