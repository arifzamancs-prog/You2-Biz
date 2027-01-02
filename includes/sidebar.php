<?php

require_once __DIR__ . '/product_expiry_helper.php';
require_once __DIR__ . '/app_config.php';
require_once __DIR__ . '/restaurant_table_helper.php';
require_once __DIR__ . '/staff_incentive_helper.php';
require_once __DIR__ . '/project_package_helper.php';
require_once __DIR__ . '/pricing_plan_visibility_helper.php';
require_once __DIR__ . '/sidebar_settings_helper.php';
require_once __DIR__ . '/multi_branch_helper.php';
require_once __DIR__ . '/eshop_helper.php';
require_once __DIR__ . '/air_ticket_helper.php';
require_once __DIR__ . '/travel_agency_helper.php';
require_once __DIR__ . '/service_warranty_helper.php';
require_once __DIR__ . '/partner_shop_flag_helper.php';
require_once __DIR__ . '/restaurant_module_helper.php';
require_once __DIR__ . '/product_category_helper.php';

$sidebar_avatar_file = $_SESSION['avatar'] ?? 'you2biz.png';
$sidebar_name = $_SESSION['user_name'] ?? 'Profile';
if(is_manager_user() && isset($conn) && $conn instanceof mysqli){
    $company_user_id = (int)($_SESSION['user_id'] ?? 0);
    $login_user_id = (int)($_SESSION['login_user_id'] ?? 0);

    if($login_user_id > 0){
        $company_from_login_stmt = mysqli_prepare(
            $conn,
            "SELECT
                company.id,
                company.name,
                company.avatar
             FROM users login_user
             LEFT JOIN users company
                ON company.id = CASE
                    WHEN login_user.owner_id IS NULL OR login_user.owner_id = 0
                    THEN login_user.id
                    ELSE login_user.owner_id
                END
             WHERE login_user.id=?
             LIMIT 1"
        );

        if($company_from_login_stmt){
            mysqli_stmt_bind_param($company_from_login_stmt, "i", $login_user_id);
            mysqli_stmt_execute($company_from_login_stmt);
            $company_from_login_result = mysqli_stmt_get_result($company_from_login_stmt);
            $company_from_login = $company_from_login_result
                ? mysqli_fetch_assoc($company_from_login_result)
                : null;

            if(
                $company_from_login &&
                (int)($company_from_login['id'] ?? 0) > 0 &&
                (int)$company_from_login['id'] !== $login_user_id
            ){
                $company_user_id = (int)$company_from_login['id'];
                $sidebar_name = $company_from_login['name'] ?: $sidebar_name;
                $sidebar_avatar_file = $company_from_login['avatar'] ?: $sidebar_avatar_file;
                $_SESSION['user_id'] = $company_user_id;
                $_SESSION['user_name'] = $sidebar_name;
                $_SESSION['avatar'] = $sidebar_avatar_file;
            }
        }
    }

    if($company_user_id === $login_user_id && $login_user_id > 0){
        $fallback_owner_result = mysqli_query(
            $conn,
            "SELECT id
             FROM users
             WHERE role='admin'
             AND status='active'
             ORDER BY id DESC
             LIMIT 1"
        );

        $fallback_owner = $fallback_owner_result
            ? mysqli_fetch_assoc($fallback_owner_result)
            : null;

        if($fallback_owner && (int)$fallback_owner['id'] > 0){
            $company_user_id = (int)$fallback_owner['id'];
            $_SESSION['user_id'] = $company_user_id;

            $owner_update_stmt = mysqli_prepare(
                $conn,
                "UPDATE users
                 SET owner_id=?
                 WHERE id=?
                 AND role='manager'"
            );

            if($owner_update_stmt){
                mysqli_stmt_bind_param(
                    $owner_update_stmt,
                    "ii",
                    $company_user_id,
                    $login_user_id
                );
                mysqli_stmt_execute($owner_update_stmt);
            }
        }
    }

    if($company_user_id > 0){
        $company_stmt = mysqli_prepare(
            $conn,
            "SELECT name, avatar
             FROM users
             WHERE id=?
             LIMIT 1"
        );

        if($company_stmt){
            mysqli_stmt_bind_param($company_stmt, "i", $company_user_id);
            mysqli_stmt_execute($company_stmt);
            $company_result = mysqli_stmt_get_result($company_stmt);
            $company = $company_result ? mysqli_fetch_assoc($company_result) : null;

            if($company){
                $sidebar_name = $company['name'] ?: $sidebar_name;
                $sidebar_avatar_file = $company['avatar'] ?: $sidebar_avatar_file;
                $_SESSION['user_name'] = $sidebar_name;
                $_SESSION['avatar'] = $sidebar_avatar_file;
            }
        }
    }
}

$project_package_labels = !is_super_admin_user() && isset($conn) && $conn instanceof mysqli
    ? project_package_labels($conn, (int)($_SESSION['user_id'] ?? 0))
    : [
        'module' => 'Project & Package',
        'project' => 'Project',
        'package_list' => 'Package List',
    ];

$sidebar_stock_receive_pending_count = 0;
$sidebar_new_installations = 0;
if (isset($conn) && $conn instanceof mysqli && is_super_admin_user()) {
    require_once __DIR__ . '/installation_reporting_helper.php';
    if (installation_reporting_config()['receiver_enabled']) {
        try {
            installation_reporting_tables($conn);
            $sidebar_new_installations = (int)mysqli_fetch_assoc(mysqli_query($conn, 'SELECT COUNT(*) AS n FROM installation_checkins WHERE reviewed=0'))['n'];
        } catch (Throwable $e) {
            // A registry outage must not break navigation.
        }
    }
}
require_once __DIR__ . '/fifo_inventory_helper.php';
$sidebar_damage_return_available_count = 0;
if (isset($conn) && $conn instanceof mysqli && !is_super_admin_user()) {
    $sidebar_company_id = (int)($_SESSION['user_id'] ?? 0);
    $sidebar_branch_id = selected_branch_id($conn, true);
    if ($sidebar_company_id > 0 && $sidebar_branch_id > 0 && !empty($_SESSION['stock_product_enabled']) && company_multi_branch_enabled($conn, $sidebar_company_id)) {
        $sidebar_receive_stmt = mysqli_prepare($conn, "SELECT COALESCE(SUM(quantity),0) AS total FROM stock_distributions WHERE user_id=? AND to_branch_id=? AND status='pending'");
        if ($sidebar_receive_stmt) {
            mysqli_stmt_bind_param($sidebar_receive_stmt, 'ii', $sidebar_company_id, $sidebar_branch_id);
            mysqli_stmt_execute($sidebar_receive_stmt);
            $sidebar_stock_receive_pending_count = (int)(mysqli_fetch_assoc(mysqli_stmt_get_result($sidebar_receive_stmt))['total'] ?? 0);
            mysqli_stmt_close($sidebar_receive_stmt);
        }
        if (fifo_inventory_damage_return_enabled($conn, $sidebar_company_id)) {
            // Match the return form: damaged on receipt + damaged customer returns - already sent back.
            try {
                $sidebar_damage_return_available_count = (int)array_sum(array_map('array_sum', fifo_inventory_damage_available($conn, $sidebar_company_id, $sidebar_branch_id)));
            } catch (Throwable $e) {
                $sidebar_damage_return_available_count = 0;
            }
        }
    }
}

$sidebar_avatar = app_path('uploads/avatars/you2biz.png');

if(
    !empty($sidebar_avatar_file) &&
    file_exists(
        dirname(__DIR__) .
        '/uploads/avatars/' .
        $sidebar_avatar_file
    )
){
    $sidebar_avatar = app_path('uploads/avatars/') . $sidebar_avatar_file;
}

// Branch Brands (turned on by Super Admin): in a branch that sells under a brand, the sidebar
// shows that brand's name and logo instead of the company's (branch staff, or the admin
// working in that branch).
$sidebar_brand = null;
if(!is_super_admin_user() && !empty($_SESSION['user_id']) && isset($conn) && $conn instanceof mysqli){
    require_once __DIR__ . '/branch_helper.php';
    if(function_exists('selected_branch_id') && branch_brands_enabled($conn, (int)$_SESSION['user_id'])){
        $sidebar_brand = branch_brand_print_identity($conn, (int)$_SESSION['user_id'], (int)selected_branch_id($conn, false));
    }
}
if($sidebar_brand){
    $sidebar_name = $sidebar_brand['name'];
    if($sidebar_brand['logo_url'] !== '') $sidebar_avatar = $sidebar_brand['logo_url'];
}

$sidebar_role = is_super_admin_user()
    ? 'Super Admin'
    : (is_manager_user()
        ? 'Staff Access'
        : 'Administrator');

// Keep the account context visible in every screen. Managers use the owner
// company id above, so this always reflects the company they are working for.
$sidebar_company_type_label = '';
$sidebar_multi_branch_enabled = false;
$sidebar_show_company_context = is_admin_user() && !is_super_admin_user();
if ($sidebar_show_company_context && isset($conn) && $conn instanceof mysqli) {
    $sidebar_header_company_id = (int)($_SESSION['user_id'] ?? 0);
    if ($sidebar_header_company_id > 0) {
        $sidebar_company_type_label = company_type_label(
            project_package_company_type($conn, $sidebar_header_company_id)
        );
        $sidebar_multi_branch_enabled = company_multi_branch_enabled(
            $conn,
            $sidebar_header_company_id
        );
    }
}

// A staff login is linked with a staff record. Show that person's actual
// designation under the company name instead of the generic account type.
if(is_manager_user() && isset($conn) && $conn instanceof mysqli){
    $sidebar_login_user_id = (int)($_SESSION['login_user_id'] ?? 0);

    if($sidebar_login_user_id > 0){
        $sidebar_designation_stmt = mysqli_prepare(
            $conn,
            "SELECT s.designation
             FROM users u
             INNER JOIN staff s
                ON s.id=u.staff_id
                AND s.user_id=u.owner_id
             WHERE u.id=?
             LIMIT 1"
        );

        if($sidebar_designation_stmt){
            mysqli_stmt_bind_param($sidebar_designation_stmt, 'i', $sidebar_login_user_id);
            mysqli_stmt_execute($sidebar_designation_stmt);
            $sidebar_designation_row = mysqli_fetch_assoc(
                mysqli_stmt_get_result($sidebar_designation_stmt)
            );
            $sidebar_designation = trim((string)($sidebar_designation_row['designation'] ?? ''));

            if($sidebar_designation !== ''){
                $sidebar_role = $sidebar_designation . ' Access';
            }
        }
    }
}

$current_path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$current_query = [];
parse_str((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $current_query);
$sidebar_is_super_admin = is_super_admin_user();
$sidebar_can_see_reports = is_admin_user()
    || (is_manager_user() && manager_has_permission('reports'));
$sidebar_can_see_admin = is_admin_user()
    || (is_manager_user() && (manager_has_permission('admin') || manager_has_permission('tools')));
$sidebar_table_system_enabled = false;
$sidebar_dashboard_href = app_path('dashboard.php');
$sidebar_is_car_parking = false;

if(!$sidebar_is_super_admin && isset($conn) && $conn instanceof mysqli){
    ensure_restaurant_tables_table($conn);
    $sidebar_table_system_enabled = table_system_enabled(
        $conn,
        (int)($_SESSION['user_id'] ?? 0)
    );
    if(project_package_company_type($conn, (int)($_SESSION['user_id'] ?? 0)) === 'Car Parking'){
        $sidebar_is_car_parking = true;
        $sidebar_dashboard_href = app_path('parking/index.php');
    }
}

function sidebar_is_active($href)
{
    global $current_path, $current_query;

    $href_path = parse_url($href, PHP_URL_PATH);
    if($current_path !== $href_path){
        return false;
    }

    $href_query = [];
    parse_str((string)parse_url($href, PHP_URL_QUERY), $href_query);

    foreach($href_query as $key => $value){
        if(!array_key_exists($key, $current_query) || (string)$current_query[$key] !== (string)$value){
            return false;
        }
    }

    return true;
}

function sidebar_group_active($items)
{
    foreach($items as $item){
        if(sidebar_is_active($item['href'])){
            return true;
        }
    }

    return false;
}

// Pending product requests from branches to the Main Warehouse (sidebar badge).
function sidebar_warehouse_request_count($conn)
{
    static $count = null;
    if ($count !== null) return $count;
    $count = 0;
    $company_id = (int)($_SESSION['user_id'] ?? 0);
    if ($company_id <= 0 || !function_exists('stock_warehouse_id') || !function_exists('stock_can_manage_warehouse') || !stock_can_manage_warehouse($conn)) return $count;
    require_once __DIR__ . '/stock_request_helper.php';
    $count = stock_request_pending_count($conn, $company_id, stock_warehouse_id($conn, $company_id));
    return $count;
}

function sidebar_item($href, $label, $icon = 'far fa-circle', $class = '', $badge = 0)
{
    $has_pending_receipt = $href === app_path('sales/receive_stock.php') && (int)$badge > 0;
    $active = (sidebar_is_active($href) || $has_pending_receipt) ? ' active' : '';
    if (strpos($class, 'system-update-running') !== false) { ?>
    <style>
        /* Super Admin → System Update while the emergency update is running. */
        /* An inset shadow paints the red: the theme fixes the current page's background with !important. */
        @keyframes system-update-blink { 0%, 100% { box-shadow: inset 0 0 0 999px #dc3545; color: #fff; } 50% { box-shadow: inset 0 0 0 999px rgba(220, 53, 69, .12); color: #ff6b6b; } }
        .nav-sidebar .nav-link.system-update-running { animation: system-update-blink 1.2s ease-in-out infinite; }
        .nav-sidebar .nav-link.system-update-running .nav-icon, .nav-sidebar .nav-link.system-update-running p { color: inherit; }
    </style>
    <?php }
?>
    <li class="nav-item">
        <a href="<?= htmlspecialchars($href); ?>"
           class="nav-link<?= $active; ?> <?= htmlspecialchars($class); ?>">
            <i class="nav-icon <?= htmlspecialchars($icon); ?>"></i>
            <p><?= htmlspecialchars(company_menu_label($label)); ?><?php if((int)$badge > 0){ ?> <span class="right badge badge-danger" style="right:1.8rem"><?= (int)$badge; ?></span><?php } ?></p>
        </a>
    </li>
<?php
}

function sidebar_tree($label, $icon, $items)
{
    if ($label === 'Sales / Invoice' && travel_agency_active()) {
        $items = travel_booking_menu_items();
    }
    if ($label === 'Reports' && travel_agency_active()) {
        array_unshift($items, ['href' => app_path('travel/reports.php'), 'label' => 'Travel Reports']);
    }
    $items = restaurant_module_menu($label, $items);
    $open = sidebar_group_active($items);
?>
    <li class="nav-item has-treeview<?= $open ? ' menu-open' : ''; ?>">
        <a href="#"
           class="nav-link<?= $open ? ' active' : ''; ?>">
            <i class="nav-icon <?= htmlspecialchars($icon); ?>"></i>
            <p>
                <?= htmlspecialchars(company_menu_label($label)); ?>
                <i class="right fas fa-angle-left"></i>
            </p>
        </a>

        <ul class="nav nav-treeview">
            <?php foreach($items as $item){ ?>
                <?php
                sidebar_item(
                    $item['href'],
                    $item['label'],
                    $item['icon'] ?? 'far fa-circle',
                    $item['class'] ?? '',
                    $item['badge'] ?? 0
                );
                ?>
            <?php } ?>
        </ul>
    </li>
<?php
}

function sidebar_has_active_manager()
{
    global $conn;

    if(!isset($conn) || !($conn instanceof mysqli)){
        return false;
    }

    if(is_super_admin_user()){
        $sql = "SELECT COUNT(*)
                FROM users
                WHERE role='manager'
                AND status='active'";

        $stmt = mysqli_prepare($conn, $sql);
    }else{
        $sql = "SELECT COUNT(*)
                FROM users
                WHERE owner_id=?
                AND role='manager'
                AND status='active'";

        $stmt = mysqli_prepare($conn, $sql);
        $user_id = (int)($_SESSION['user_id'] ?? 0);
        mysqli_stmt_bind_param($stmt, "i", $user_id);
    }

    if(!$stmt){
        return false;
    }

    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $count = $result ? (int)mysqli_fetch_row($result)[0] : 0;

    return $count > 0;
}

// The company Service Charge report is shown only after the company has
// submitted at least one bill payment.
function sidebar_company_has_bill_payment()
{
    global $conn;

    if(!isset($conn) || !($conn instanceof mysqli)){
        return false;
    }

    $company_id = (int)($_SESSION['user_id'] ?? 0);

    if($company_id <= 0){
        return false;
    }

    try {
        $stmt = mysqli_prepare(
            $conn,
            "SELECT 1 FROM company_bill_payment_references WHERE company_id = ? LIMIT 1"
        );

        if(!$stmt){
            return false;
        }

        mysqli_stmt_bind_param($stmt, 'i', $company_id);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $has_payment = $result && mysqli_num_rows($result) > 0;
        mysqli_stmt_close($stmt);

        return $has_payment;
    } catch(Throwable $error) {
        return false;
    }
}

$sidebar_show_company_service_charge = is_admin_user()
    && !is_super_admin_user()
    && sidebar_company_has_bill_payment();

// Every Suppliers/Vendors menu lists the due payment history after the due payment page.
$sidebar_vendor_due_history_item = [['href' => app_path('suppliers/supplier_payment_history.php'), 'label' => 'Due Pay History']];
// Inventory & Sales / Fashion Retail: Vendors → Previous Due replaces Vendor Due Payment and Due Pay
// History (the history is reached from Reports → Vendor Due Report).
$sidebar_vendor_previous_due = isset($conn) && $conn instanceof mysqli && !empty($_SESSION['user_id'])
    && in_array(project_package_company_type($conn, (int)$_SESSION['user_id']), ['Stock Product', 'Fashion house'], true);
$sidebar_vendor_pay_items = $sidebar_vendor_previous_due
    ? [['href' => app_path('suppliers/opening_due_entry.php'), 'label' => 'Previous Due/Advance']]
    : array_merge([['href' => app_path('suppliers/supplier_payment.php'), 'label' => supplier_display_text('Supplier Due Payment')]], $sidebar_vendor_due_history_item);

// Inventory & Sales, Fashion retail and Restaurant & Cafe use the You2 Wallet customer
// module, which has no custom form fields or customer portal login settings.
$sidebar_customer_wallet_module = isset($conn) && $conn instanceof mysqli
    && in_array(project_package_company_type($conn, (int)($_SESSION['user_id'] ?? 0)), ['Stock Product', 'Fashion house', 'Restaurant & Cafe'], true);

$sidebar_product_items = [
    [
        'href' => app_path('product_categories/index.php'),
        'label' => 'Categories',
    ],
    [
        'href' => app_path('products/index.php'),
        'label' => 'Products',
    ],
];

// Expired Product: listed only while Super Admin has Expired Product active for the company
// (Company Settings). Not for Fashion Retail (no expiry).
if(isset($conn) && $conn instanceof mysqli && !restaurant_catalog_enabled($conn, (int)($_SESSION['user_id'] ?? 0)) && product_settings_available($conn) && is_product_expiry_enabled($conn)){
    $sidebar_product_items[] = [
        'href' => app_path('products/expired.php'),
        'label' => 'Expired Product',
    ];
}

// Re-brand (Inventory & Sales, Fashion Retail): turn one product's stock into another product.
if(isset($conn) && $conn instanceof mysqli){
    require_once __DIR__ . '/product_rebrand_helper.php';
    if(product_rebrand_allowed($conn)){
        $sidebar_product_items[] = [
            'href' => app_path('products/rebrand.php'),
            'label' => 'Re-brand',
        ];
    }
}

$sidebar_settings_user_id = (int)($_SESSION['user_id'] ?? 0);
// Balance Sheet module (Capital, Loans, Fixed Assets, Balance Sheet report): every company type except Car Parking.
require_once __DIR__ . '/balance_sheet_helper.php';
$sidebar_balance_sheet = isset($conn) && $conn instanceof mysqli && !is_super_admin_user() && balance_sheet_enabled($conn, $sidebar_settings_user_id);
// The Balance Sheet menu itself is the company's own accounts (capital, loans, fixed assets):
// the administrator sees it, staff logins (any branch or brand) do not.
$sidebar_balance_sheet_menu = $sidebar_balance_sheet && !is_manager_user();
// Balance Sheet menu (shown after Wallets): Capital, Loans, Fixed Assets and the Balance Sheet report.
$sidebar_balance_sheet_items = [
    ['href' => app_path('moneyin/index.php?type=capital'), 'label' => 'Capital', 'icon' => 'fas fa-user-tie'],
    ['href' => app_path('accounts/loans.php'), 'label' => 'Loans', 'icon' => 'fas fa-hand-holding-usd'],
    ['href' => app_path('accounts/fixed_assets.php'), 'label' => 'Fixed Assets', 'icon' => 'fas fa-building'],
    ['href' => app_path('reports/balance_sheet.php'), 'label' => 'Balance Sheet', 'icon' => 'fas fa-balance-scale'],
];
$sidebar_settings_company_type = (isset($conn) && $conn instanceof mysqli)
    ? project_package_company_type($conn, $sidebar_settings_user_id)
    : '';
$sidebar_has_saved_layout = isset($conn) && $conn instanceof mysqli
    && is_admin_user()
    && sidebar_saved_layout_exists($conn, $sidebar_settings_user_id);

$sidebar_layout_items = $sidebar_has_saved_layout
    ? sidebar_layout_items_for_current_user(sidebar_load_layout($conn, $sidebar_settings_user_id, $project_package_labels ?? []))
    : [];
// Do not create a complete layout just to hide this one default menu: creating
// it would replace an admin's unsaved sidebar order. The lightweight entry
// below only removes the Lead Management tree from the rendered sidebar.
if(
    !$sidebar_has_saved_layout
    && is_admin_user()
    && in_array($sidebar_settings_company_type, ['Stock Product', 'Fashion house'], true)
){
    $sidebar_layout_items[] = [
        'id' => 'lead_management',
        'label' => 'Lead Management',
        'href' => '',
        'parent' => '',
        'sort' => 110,
        'section' => 'OPERATIONS',
        'visible' => 0,
    ];
}
// Product Management (Admin) starts hidden; Sidebar Settings can show it.
if(!$sidebar_has_saved_layout){
    $sidebar_layout_items[] = [
        'id' => 'product_management',
        'label' => 'Product Management',
        'href' => app_path('user_management/product_management.php'),
        'parent' => 'admin',
        'sort' => 139,
        'section' => '',
        'visible' => 0,
    ];
}
// Create Invoice(CB) (Super Admin → Company Settings): on, the Sales menu has Create Invoice(CB) in
// place of Create Invoice; off (default), Create Invoice only.
require_once __DIR__ . '/invoice_cash_box_helper.php';
$sidebar_cash_box_on = isset($conn) && $conn instanceof mysqli && invoice_cash_box_menu_enabled($conn, (int)($_SESSION['user_id'] ?? 0));
$sidebar_create_invoice_item = $sidebar_cash_box_on
    ? ['href' => app_path('sales/create_invoice_cashbox.php'), 'label' => 'Create Invoice(CB)']
    : ['href' => app_path('sales/create_invoice.php'), 'label' => 'Create Invoice'];
if(!$sidebar_has_saved_layout && !$sidebar_cash_box_on){
    $sidebar_layout_items[] = [
        'id' => 'stock_create_cashbox',
        'label' => 'Create Invoice(CB)',
        'href' => app_path('sales/create_invoice_cashbox.php'),
        'parent' => 'stock_sales',
        'sort' => 1,
        'section' => 'OPERATIONS',
        'visible' => 0,
    ];
}
if(
    !$sidebar_has_saved_layout
    && is_admin_user()
    && in_array($sidebar_settings_company_type, ['Stock Product', 'Fashion house'], true)
){
    $stock_operations_order = array_flip([
        'stock_sales', 'wallets', 'products', 'suppliers', 'warehouse', 'live_report',
        'customer_manage', 'staff_manage', 'notice_publish',
    ]);
    foreach(sidebar_default_layout_items($project_package_labels ?? [], $sidebar_settings_company_type) as $default_sidebar_item){
        if(!isset($stock_operations_order[$default_sidebar_item['id']])){
            continue;
        }
        $default_sidebar_item['parent'] = '';
        $default_sidebar_item['section'] = 'OPERATIONS';
        $default_sidebar_item['sort'] = 40 + $stock_operations_order[$default_sidebar_item['id']];
        $default_sidebar_item['visible'] = ($sidebar_settings_company_type === 'Fashion house'
            && $default_sidebar_item['id'] === 'customer_manage') ? 0 : 1;
        $sidebar_layout_items[] = $default_sidebar_item;
    }
}

// Company groups: the mother company's admin opens its child companies from the company name.
require_once __DIR__ . '/company_group_helper.php';
$company_group = (isset($conn) && $conn instanceof mysqli) ? company_group_switch_targets($conn) : null;
$company_group_in_child = $company_group && (int)$company_group['current'] !== (int)$company_group['mother']['id'];
$company_switch_notice = $_SESSION['company_switch_notice'] ?? null;
unset($_SESSION['company_switch_notice']);

?>

<?php ob_start(); ?>
<aside class="main-sidebar sidebar-dark-primary elevation-4 app-sidebar">

    <a href="<?= $company_group ? '#' : htmlspecialchars($sidebar_dashboard_href); ?>"
       class="brand-link app-brand<?= $company_group ? ' app-brand--switch' : ''; ?><?= $company_group_in_child ? ' app-brand--child' : ''; ?>"<?= $company_group ? ' id="company-switch-toggle" role="button" aria-haspopup="true" aria-expanded="false" title="Switch company"' : ''; ?>>
        <img
            src="<?= htmlspecialchars($sidebar_avatar); ?>"
            alt="Account"
            class="brand-image img-circle elevation-2 app-brand-image">

        <span class="brand-text app-brand-text">
            <span class="app-brand-name">
                <?= htmlspecialchars($sidebar_name); ?>
            </span>
            <span class="app-brand-role">
                <?= htmlspecialchars($sidebar_role); ?>
            </span>
            <?php if ($sidebar_show_company_context && $sidebar_company_type_label !== '') { ?>
                <span class="app-brand-company-context">
                    <span class="app-brand-company-type"><?= htmlspecialchars($sidebar_company_type_label); ?></span>
                    <?php if ($sidebar_multi_branch_enabled) { ?>
                        <span class="app-brand-context-divider" aria-hidden="true">||</span>
                        <span class="app-brand-multi-branch">Multi Branch</span>
                    <?php } ?>
                </span>
            <?php } ?>
            <?php if ($company_group_in_child) { ?>
                <span class="app-brand-via"><i class="fas fa-sitemap mr-1"></i>via <?= htmlspecialchars((string)$company_group['mother']['name']); ?></span>
            <?php } ?>
        </span>
        <?php if ($company_group) { ?><i class="fas fa-chevron-down app-brand-caret" aria-hidden="true"></i><?php } ?>
    </a>
    <?php if ($company_group) { ?>
    <div class="company-switch-menu" id="company-switch-menu" hidden>
        <div class="company-switch-head">Switch company</div>
        <?= company_group_menu_items($conn, $company_group); ?>
    </div>
    <?php } ?>

    <div class="sidebar">

        <nav class="mt-3">

            <ul class="nav nav-pills nav-sidebar flex-column nav-compact"
                data-widget="treeview"
                role="menu"
                data-accordion="true">

                <li class="nav-header">MAIN</li>

                <?php
                $dashboard_menu_label = is_manager_user() && manager_has_permission('dashboard')
                    ? 'Branch Dashboard'
                    : 'Dashboard';
                // Super Admin has no dashboard (dashboard.php sends them to Subscription).
                if(!is_super_admin_user()) sidebar_item($sidebar_dashboard_href, $dashboard_menu_label, 'fas fa-home');
                ?>

                <?php if(is_super_admin_user()){ ?>
                    <?php
                    sidebar_tree(
                        'Super Admin',
                        'fas fa-shield-alt',
                        [
                            [
                                'href' => app_path('super_admin/index.php'),
                                'label' => 'Subscription',
                            ],
                            [
                                // My company switch and mother / child companies.
                                'href' => app_path('super_admin/company_switch.php'),
                                'label' => 'Company Settings',
                                'icon' => 'fas fa-random',
                            ],
                            [
                                // Error Log: problems recorded on the pages; the badge is new errors not yet seen in Error Log.
                                'href' => app_path('super_admin/error_log.php'),
                                'label' => 'Error Log',
                                'icon' => 'fas fa-bug',
                                'badge' => function_exists('el_new_problem_count') ? el_new_problem_count() : 0,
                            ],
                            [
                                // Live Support: requests, answers, pages and changes of the last 30 days.
                                'href' => app_path('super_admin/live_support_log.php'),
                                'label' => 'Live Support Log',
                                'icon' => 'fas fa-headset',
                            ],
                            [
                                'href' => app_path('reports/service_charge.php'),
                                'label' => 'Service Charge',
                                'icon' => 'fas fa-file-invoice-dollar',
                            ],
                            [
                                'href' => app_path('super_admin/installed_websites.php'),
                                'label' => 'You2 Biz running from',
                                'badge' => $sidebar_new_installations,
                            ],
                            [
                                'href' => app_path('super_admin/signup_message.php'),
                                'label' => 'Message Setup',
                            ],
                            [
                                'href' => app_path('super_admin/email_sms_settings.php'),
                                'label' => 'Settings',
                            ],
                            [
                                'href' => app_path('super_admin/system_update.php'),
                                'label' => 'System Update',
                                'icon' => 'fas fa-tools',
                                // Blinks while the emergency update is running (maintenance_helper.php).
                                'class' => function_exists('maintenance_active') && maintenance_active() ? 'system-update-running' : '',
                            ],
                            [
                                'href' => app_path('super_admin/company_delete_data.php'),
                                'label' => 'Company Delete Data',
                                'icon' => 'fas fa-archive',
                            ],
                            [
                                'href' => app_path('user_management/marketing.php'),
                                'label' => 'Marketing',
                                'icon' => 'fas fa-sms',
                            ],
                            [
                                'href' => app_path('super_admin/notice_publish.php'),
                                'label' => 'Notice Publish',
                                'icon' => 'fas fa-bullhorn',
                            ],
                            [
                                'href' => app_path('super_admin/ledger_documents.php'),
                                'label' => 'Ledger Documents',
                                'icon' => 'fas fa-paperclip',
                            ],
                        ]
                    );
                    ?>
                <?php } ?>

                <?php // Super Admin: only Dashboard, Super Admin, Tools, Help and Logout (no company menus). ?>
                <?php if(!is_super_admin_user()){ ?>
                <li class="nav-header">OPERATIONS</li>
                <?php
                if(is_admin_user() && !is_super_admin_user()){
                    $sidebar_eshop = eshop_company_settings($conn, (int)$_SESSION['user_id']);
                    if($sidebar_eshop && (int)$sidebar_eshop['enabled'] && !(function_exists('you2biz_offline_mode') && you2biz_offline_mode())){ // no E-shop offline (needs the internet)
                        sidebar_item(app_path('eshop/index.php'), 'E-shop', 'fas fa-store');
                    }
                    // Dummy Air Ticket: every Travel Agency company (company administrator only).
                    if(company_air_ticket_enabled($conn, (int)$_SESSION['user_id'])){
                        sidebar_item(app_path('air_ticket/index.php'), 'Dummy Air Ticket', 'fas fa-plane-departure');
                    }
                }
                ?>

                <?php
                if(project_package_company_type($conn, (int)$_SESSION['user_id']) === 'Car Parking'){
                    $parking_action_items = [];
                    if(is_admin_user() || manager_has_permission('parking_entry')){
                        $parking_action_items[] = ['href' => app_path('parking/entry.php'), 'label' => 'New Entry', 'icon' => 'fas fa-car'];
                    }
                    if(is_admin_user() || manager_has_permission('parking_exit')){
                        $parking_action_items[] = ['href' => app_path('parking/exit.php'), 'label' => 'Vehicle Exit', 'icon' => 'fas fa-sign-out-alt'];
                        $parking_action_items[] = ['href' => app_path('parking/lost_ticket.php'), 'label' => 'Lost Ticket', 'icon' => 'fas fa-exclamation-triangle'];
                        $parking_action_items[] = ['href' => app_path('parking/shift.php'), 'label' => 'Shift', 'icon' => 'fas fa-user-clock'];
                    }
                    if($parking_action_items){
                        sidebar_tree('Action', 'fas fa-bolt', $parking_action_items);
                    }
                }
                ?>

                <?php if(project_package_company_type($conn, (int)$_SESSION['user_id']) === 'Car Parking' && (!is_manager_user() || manager_has_permission('parking_dashboard') || manager_has_permission('parking_entry') || manager_has_permission('parking_exit') || manager_has_permission('parking_reports') || manager_has_permission('parking_settings'))){ ?>
                    <?php sidebar_item(app_path('parking/setup.php'), 'Parking Setup', 'fas fa-parking'); ?>
                <?php } ?>

                <?php
                $sidebar_staff_items = [
                    ['href' => app_path('staff/index.php'), 'label' => 'Create Staff'],
                    ['href' => app_path('staff/attendance.php'), 'label' => 'Staff Attendance'],
                    ['href' => app_path('staff/salary.php'), 'label' => 'Staff Salary'],
                    ['href' => app_path('staff/ledger.php'), 'label' => 'Other Payments'],
                ];
                $can_manage_staff = !is_manager_user() || manager_has_permission('staff');
                if(is_manager_user() && !$can_manage_staff) $sidebar_staff_items = [];
                // A staff login without staff permission sees only its own part: "My Status" with
                // "Submit Application" (user, 2027-01-02); staff managers keep "Staff Manage".
                if(is_manager_user()) $sidebar_staff_items[] = ['href' => app_path('staff/leave_application.php'), 'label' => $can_manage_staff ? 'Leave Application' : 'Submit Application', 'icon' => 'fas fa-file-medical'];
                if($can_manage_staff || is_manager_user()){
                    sidebar_tree($can_manage_staff ? 'Staff Manage' : 'My Status', 'fas fa-user-tie', $sidebar_staff_items);
                }
                ?>

                <?php // Super Admin publishes from the Super Admin menu (login page / admin login notices). ?>
                <?php if(!is_super_admin_user() && (is_admin_user() || manager_has_permission('notice_publish'))){ ?>
                    <?php sidebar_item(app_path('user_management/notice_publish.php'), 'Notice Publish', 'fas fa-bullhorn'); ?>
                <?php } ?>

                <?php if(is_manager_user()){ ?>
                <?php
                    if(project_package_company_type($conn, (int)$_SESSION['user_id']) === 'Housing' && manager_has_permission('land_ledger')){
                        sidebar_tree('Land Ledger', 'fas fa-map-marked-alt', [
                            ['href'=>app_path('land/land_manage.php'),'label'=>'Land Manage'],
                            ['href'=>app_path('land/plot_manage.php'),'label'=>'Plot Manage'],
                            ['href'=>app_path('land/land_summary.php'),'label'=>'Land Summary'],
                        ]);
                    }
                    if(!$sidebar_is_car_parking && !products_module_enabled() && manager_has_permission('sales')){
                    sidebar_tree(
                        'Sales / Invoice',
                        'fas fa-file-invoice',
                        [
                            [
                                'href' => app_path('create_invoice/index.php'),
                                'label' => 'Create Invoice',
                            ],
                            [
                                'href' => app_path('create_invoice/invoice_list.php'),
                                'label' => 'Invoice List',
                            ],
                        ]
                    );
                    }
                    if(manager_has_permission('wallets')){
                        sidebar_tree('Wallets', 'fas fa-wallet', array_merge([
                            ['href' => app_path('wallets/index.php'), 'label' => 'Wallet List'],
                            ['href' => app_path('wallets/cheques.php'), 'label' => 'Cheques'],
                            ['href' => app_path('wallets/cash_out_history.php'), 'label' => 'Cash In/Out History'],
                            ['href' => app_path('categories/index.php'), 'label' => 'Expense Categories'],
                        ], $sidebar_balance_sheet ? [
                            // Money In split: Capital (under Balance Sheet) and Other Income.
                            ['href' => app_path('moneyin/index.php?type=other_income'), 'label' => 'Other Income', 'icon' => 'fas fa-donate'],
                        ] : [
                            ['href' => app_path('moneyin/index.php'), 'label' => 'Money In'],
                        ], [
                            ['href' => app_path('expenses/index.php'), 'label' => 'Expenses'],
                            ['href' => app_path('transfers/index.php'), 'label' => 'Transfers'],
                            ['href' => app_path('transactions/index.php'), 'label' => 'Transactions'],
                        ]));
                        if($sidebar_balance_sheet_menu){ sidebar_tree('Balance Sheet', 'fas fa-balance-scale', $sidebar_balance_sheet_items); }
                    }
                    if(!$sidebar_is_car_parking && !products_module_enabled() && manager_has_permission('projects')){ sidebar_tree($project_package_labels['module'], 'fas fa-project-diagram', [['href'=>app_path('project_package/projects.php'),'label'=>$project_package_labels['project']],['href'=>app_path('project_package/packages.php'),'label'=>$project_package_labels['package_list']]]); }
                    // Fashion Retail hides Customer Manage by default for the
                    // admin layout, but a staff member explicitly granted this
                    // permission must still receive the menu.
                    if(!$sidebar_is_car_parking && manager_has_permission('customers')){
                        $sidebar_customer_items = [
                            ['href'=>app_path('customers/index.php'),'label'=>'Create Customer'],
                        ];
                        // Customers' Previous Due/Advance (under Multi Branch only the company admin enters them).
                        if(!is_agent_user() && (!company_multi_branch_enabled($conn, (int)$_SESSION['user_id']) || is_admin_user())){
                            $sidebar_customer_items[] = ['href'=>app_path('sales/opening_due_entry.php'),'label'=>'Previous Due/Advance'];
                        }
                        if(is_admin_user() && !$sidebar_customer_wallet_module){
                            $sidebar_customer_items[] = [
                                'href'=>app_path('customers/form_settings.php'),
                                'label'=>'Cus. form settings',
                            ];
                            $sidebar_customer_items[] = [
                                'href'=>app_path('user_management/customer_login_settings.php'),
                                'label'=>'Cus. Login Settings',
                            ];
                        }
                        sidebar_tree('Customer Manage', 'fas fa-users', $sidebar_customer_items);
                    }
                    if(project_package_company_type($conn, (int)$_SESSION['user_id']) === 'Travel Agency' && manager_has_permission('sales')){
                        require_once __DIR__ . '/visa_processing_helper.php';
                        $sidebar_form_items = visa_process_sidebar_items($conn, (int)$_SESSION['user_id'], false);
                        if($sidebar_form_items) sidebar_tree('Visa (Data Sheet)', 'fas fa-clipboard-list', $sidebar_form_items);
                    }
                    if(project_package_company_type($conn, (int)$_SESSION['user_id']) === 'Travel Agency' && manager_has_permission('suppliers')){
                        sidebar_tree(supplier_display_text('Suppliers'), 'fas fa-truck', array_merge([
                            ['href' => app_path('suppliers/index.php'), 'label' => supplier_display_text('Suppliers')],
                            ['href' => app_path('suppliers/supplier_payment.php'), 'label' => supplier_display_text('Supplier Due Payment')],
                        ], $sidebar_vendor_due_history_item));
                    }
                    if(project_package_company_type($conn, (int)$_SESSION['user_id']) === 'Housing' && manager_has_permission('suppliers')){
                        sidebar_tree(supplier_display_text('Suppliers'), 'fas fa-truck', [
                            ['href' => app_path('suppliers/index.php'), 'label' => supplier_display_text('Add Supplier')],
                            ['href' => app_path('purchases/create.php'), 'label' => 'Purchase'],
                            ['href' => app_path('purchases/index.php'), 'label' => 'Purchase List'],
                            ['href' => app_path('suppliers/supplier_payment.php'), 'label' => supplier_display_text('Supplier Due Payment')],
                            ['href' => app_path('suppliers/supplier_payment_history.php'), 'label' => 'Due Pay History'],
                        ]);
                    }
                    if(products_module_enabled()){
                        if(manager_has_permission('products')) sidebar_tree('Products', 'fas fa-boxes', $sidebar_product_items);
                        if(manager_has_permission('suppliers') && (restaurant_module_active() || stock_can_manage_warehouse($conn))) sidebar_tree(supplier_display_text('Suppliers'), 'fas fa-truck', array_merge([['href'=>app_path('suppliers/index.php'),'label'=>supplier_display_text('Suppliers')],['href'=>app_path('purchases/create.php'),'label'=>'Purchase'],['href'=>app_path('purchases/index.php'),'label'=>'Purchase List'],['href'=>app_path('purchases/purchase_return.php'),'label'=>'Purchase Return']], $sidebar_vendor_pay_items));
                        if(!restaurant_module_active() && manager_has_permission('warehouse') && company_multi_branch_enabled($conn, (int)$_SESSION['user_id'])) sidebar_item(app_path('warehouse/index.php'), 'Main Warehouse', 'fas fa-warehouse', '', sidebar_warehouse_request_count($conn));
                        if(manager_has_permission('stock_live_report') && in_array(project_package_company_type($conn, (int)$_SESSION['user_id']), ['Stock Product', 'Fashion house'], true) && company_multi_branch_enabled($conn, (int)$_SESSION['user_id'])) sidebar_item(app_path('warehouse/live_report.php'), 'Stock Live Report', 'fas fa-chart-bar');
                        if(manager_has_permission('stock_sales')) {
                            $stock_sales_items = [
                                $sidebar_create_invoice_item, // Create Invoice, or Create Invoice(CB) (Super Admin)
                                ['href'=>app_path('sales/invoice_list.php'),'label'=>'Invoice List'],
                            ];
                            // Create Invoice(DO): Delivery Order purchase and sale (Super Admin setting; Inventory & Sales).
                            require_once __DIR__ . '/do_sales_helper.php';
                            if(!is_agent_user() && !is_super_admin_user() && do_sales_enabled($conn, (int)$_SESSION['user_id'])) array_splice($stock_sales_items, 1, 0, [['href'=>app_path('do_sales/index.php'),'label'=>'Create Invoice(DO)']]);
                            if(in_array(project_package_company_type($conn, (int)$_SESSION['user_id']), ['Stock Product', 'Fashion house'], true)) {
                                $stock_sales_items[] = ['href'=>app_path('sales/stock_product.php'),'label'=>'My Stock'];
                                // Quotation and Delivery Challan: printed only, no accounting (sales_document_helper.php).
                                $stock_sales_items[] = ['href'=>app_path('sales/quotation_challan.php'),'label'=>'Quotation/Challan'];
                            }
                            if(!is_agent_user() && in_array(project_package_company_type($conn, (int)$_SESSION['user_id']), ['Stock Product', 'Fashion house'], true)) {
                                $stock_sales_items[] = ['href'=>app_path('sales/sales_return.php'),'label'=>'Sales Return'];
                                // Credit Note: a customer returns products from everything they bought (admin only).
                                if(is_admin_user() && !is_super_admin_user()) $stock_sales_items[] = ['href'=>app_path('sales/credit_note.php'),'label'=>'Credit Note'];
                                // Route Sales (SR route sheets): when Super Admin has turned it on.
                                require_once __DIR__ . '/route_sales_helper.php';
                                if(route_sales_enabled($conn, (int)$_SESSION['user_id'])) $stock_sales_items[] = ['href'=>app_path('sales/route_sheets.php'),'label'=>'Wholesale Distribution'];
                            }
                            if (fifo_inventory_damage_return_enabled($conn, (int)$_SESSION['user_id'])) $stock_sales_items[] = ['href'=>app_path('sales/damaged_return.php'),'label'=>'Return Damaged','badge'=>$sidebar_damage_return_available_count];
                            if (company_multi_branch_enabled($conn, (int)$_SESSION['user_id'])) {
                                $stock_sales_items[] = ['href'=>app_path('sales/receive_stock.php'),'label'=>'Product Send/Receive','badge'=>$sidebar_stock_receive_pending_count];
                            }
                            // No Due Payment menu: a customer's due is received from Previous Due (Pay), the Invoice List or the customer's ledger.
                            // Inventory & Sales: neighbouring shops products are brought from / given to.
                            if(partner_shop_enabled($conn, (int)$_SESSION['user_id'])) $stock_sales_items[] = ['href'=>app_path('sales/partner_shops.php'),'label'=>'Partner Shops'];
                            sidebar_tree('Sales', 'fas fa-cash-register', $stock_sales_items);
                            // Inventory & Sales: Service Center and Warranty.
                            if(function_exists('sw_sidebar_menus')) sw_sidebar_menus();
                        }
                    }
                    if(!$sidebar_is_car_parking && !restaurant_module_active() && manager_has_permission('leads')){ sidebar_tree('Lead Management', 'fas fa-filter', [['href'=>app_path('lead_management/index.php?filter=lead'),'label'=>'New Lead'],['href'=>app_path('lead_management/index.php?filter=successful'),'label'=>'Qualified List'],['href'=>app_path('lead_management/index.php?filter=not_qualified'),'label'=>'Not Qualified List'],['href'=>app_path('lead_management/index.php?filter=visited'),'label'=>'Visited List'],['href'=>app_path('lead_management/index.php?filter=indecision'),'label'=>'Indecision List'],['href'=>app_path('lead_management/index.php?filter=customer'),'label'=>'Successful List']]); }
                    ?>
                <?php }else{ ?>

                <?php
                if(project_package_company_type($conn, (int)$_SESSION['user_id']) === 'Housing'){
                    sidebar_tree('Land Ledger', 'fas fa-map-marked-alt', [
                        ['href'=>app_path('land/land_manage.php'),'label'=>'Land Manage'],
                        ['href'=>app_path('land/plot_manage.php'),'label'=>'Plot Manage'],
                        ['href'=>app_path('land/land_summary.php'),'label'=>'Land Summary'],
                    ]);
                }
                if(sales_module_enabled()){
                $sidebar_sales_items = [
                    $sidebar_create_invoice_item, // Create Invoice, or Create Invoice(CB) (Super Admin)
                    [
                        'href' => app_path('sales/invoice_list.php'),
                        'label' => 'Invoice List',
                    ],
                ];
                // Create Invoice(DO): Delivery Order purchase and sale (Super Admin setting; Inventory & Sales), under Create Invoice.
                require_once __DIR__ . '/do_sales_helper.php';
                if(!is_agent_user() && !is_super_admin_user() && do_sales_enabled($conn, (int)$_SESSION['user_id'])) array_splice($sidebar_sales_items, 1, 0, [['href' => app_path('do_sales/index.php'), 'label' => 'Create Invoice(DO)']]);
                if(in_array(project_package_company_type($conn, (int)$_SESSION['user_id']), ['Stock Product', 'Fashion house'], true)) {
                    $sidebar_sales_items[] = [
                        'href' => app_path('sales/stock_product.php'),
                        'label' => 'My Stock',
                    ];
                    // Quotation and Delivery Challan: printed only, no accounting (sales_document_helper.php).
                    $sidebar_sales_items[] = [
                        'href' => app_path('sales/quotation_challan.php'),
                        'label' => 'Quotation/Challan',
                    ];
                }
                if(!is_agent_user() && in_array(project_package_company_type($conn, (int)$_SESSION['user_id']), ['Stock Product', 'Fashion house'], true)) {
                    $sidebar_sales_items[] = [
                        'href' => app_path('sales/sales_return.php'),
                        'label' => 'Sales Return',
                    ];
                    // Credit Note: a customer returns products from everything they bought (admin only).
                    if(is_admin_user() && !is_super_admin_user()) $sidebar_sales_items[] = ['href' => app_path('sales/credit_note.php'), 'label' => 'Credit Note'];
                    // Route Sales (SR route sheets): when Super Admin has turned it on.
                    require_once __DIR__ . '/route_sales_helper.php';
                    if(route_sales_enabled($conn, (int)$_SESSION['user_id'])) $sidebar_sales_items[] = ['href' => app_path('sales/route_sheets.php'), 'label' => 'Wholesale Distribution'];
                }
                if (fifo_inventory_damage_return_enabled($conn, (int)$_SESSION['user_id'])) $sidebar_sales_items[] = ['href'=>app_path('sales/damaged_return.php'),'label'=>'Return Damaged','badge'=>$sidebar_damage_return_available_count];
                // Customers' Previous Due/Advance is under Customer Manage (below).
                if (company_multi_branch_enabled($conn, (int)$_SESSION['user_id'])) {
                    $sidebar_sales_items[] = [
                        'href' => app_path('sales/receive_stock.php'),
                        'label' => 'Product Send/Receive',
                        'badge' => $sidebar_stock_receive_pending_count,
                    ];
                }
                // No Due Payment menu: a customer's due is received from Previous Due (Pay), the Invoice List or the customer's ledger.
                if(partner_shop_enabled($conn, (int)$_SESSION['user_id'])) $sidebar_sales_items[] = ['href'=>app_path('sales/partner_shops.php'),'label'=>'Partner Shops'];
                sidebar_tree(
                    'Sales',
                    'fas fa-file-invoice',
                    $sidebar_sales_items
                );
                // Inventory & Sales: Service Center and Warranty.
                if(function_exists('sw_sidebar_menus')) sw_sidebar_menus();
                }

                sidebar_tree(
                    'Wallets',
                    'fas fa-wallet',
                    array_merge([
                        [
                            'href' => app_path('wallets/index.php'),
                            'label' => 'Wallet List',
                        ],
                        [
                            'href' => app_path('wallets/cheques.php'),
                            'label' => 'Cheques',
                        ],
                        [
                            'href' => app_path('wallets/cash_out_history.php'),
                            'label' => 'Cash In/Out History',
                        ],
                        [
                            'href' => app_path('categories/index.php'),
                            'label' => 'Expense Categories',
                        ],
                    ], $sidebar_balance_sheet ? [
                        // Money In split: Capital (under Balance Sheet) and Other Income.
                        ['href' => app_path('moneyin/index.php?type=other_income'), 'label' => 'Other Income', 'icon' => 'fas fa-donate'],
                    ] : [
                        ['href' => app_path('moneyin/index.php'), 'label' => 'Money In'],
                    ], [
                        [
                            'href' => app_path('expenses/index.php'),
                            'label' => 'Expenses',
                        ],
                        [
                            'href' => app_path('transfers/index.php'),
                            'label' => 'Transfers',
                        ],
                        [
                            'href' => app_path('transactions/index.php'),
                            'label' => 'Transactions',
                        ],
                    ])
                );

                if($sidebar_balance_sheet_menu){
                    sidebar_tree('Balance Sheet', 'fas fa-balance-scale', $sidebar_balance_sheet_items);
                }

                if($sidebar_table_system_enabled){
                    sidebar_tree(
                        'Table Management',
                        'fas fa-chair',
                        [
                            [
                                'href' => app_path('table_management/index.php'),
                                'label' => 'Table Manage',
                            ],
                            [
                                'href' => app_path('table_management/sales_report.php'),
                                'label' => 'Sales Report',
                            ],
                            [
                                'href' => app_path('table_management/invoice_manage.php'),
                                'label' => 'Invoice Manage',
                            ],
                        ]
                    );

                    if(incentive_system_enabled()){
                        sidebar_tree(
                            'Incentive Management',
                            'fas fa-percent',
                            [
                                [
                                    'href' => app_path('incentive_management/index.php'),
                                    'label' => 'Staff Commission',
                                ],
                            ]
                        );
                    }
                }

                if(!$sidebar_is_car_parking) sidebar_tree(
                    'Customer Manage',
                    'fas fa-users',
                    array_merge([
                        [
                            'href' => app_path('customers/index.php'),
                            'label' => 'Create Customer',
                        ],
                    ],
                    // Customers' Previous Due/Advance (under Multi Branch only the company admin enters them).
                    !is_agent_user() && (!company_multi_branch_enabled($conn, (int)$_SESSION['user_id']) || is_admin_user()) ? [
                        [
                            'href' => app_path('sales/opening_due_entry.php'),
                            'label' => 'Previous Due/Advance',
                        ],
                    ] : [],
                    is_admin_user() && !$sidebar_customer_wallet_module ? [
                        [
                            'href' => app_path('customers/form_settings.php'),
                            'label' => 'Cus. form settings',
                        ],
                        [
                            'href' => app_path('user_management/customer_login_settings.php'),
                            'label' => 'Cus. Login Settings',
                        ],
                    ] : [])
                );

                // Forms of a travel agency (Visa Processing and the forms it makes); Manage Forms is for the administrator.
                if(project_package_company_type($conn, (int)$_SESSION['user_id']) === 'Travel Agency'){
                    require_once __DIR__ . '/visa_processing_helper.php';
                    sidebar_tree('Visa (Data Sheet)', 'fas fa-clipboard-list', visa_process_sidebar_items($conn, (int)$_SESSION['user_id'], true));
                }

                // Travel agencies keep Vendors (airlines, consolidators, hotels, embassies) without stock purchases.
                if(project_package_company_type($conn, (int)$_SESSION['user_id']) === 'Travel Agency'){
                    sidebar_tree(supplier_display_text('Suppliers'), 'fas fa-truck', array_merge([
                        ['href' => app_path('suppliers/index.php'), 'label' => supplier_display_text('Add Supplier')],
                        ['href' => app_path('suppliers/supplier_payment.php'), 'label' => supplier_display_text('Supplier Due Payment')],
                    ], $sidebar_vendor_due_history_item));
                }

                if(project_package_company_type($conn, (int)$_SESSION['user_id']) === 'Housing'){
                    sidebar_tree(supplier_display_text('Suppliers'), 'fas fa-truck', [
                        ['href' => app_path('suppliers/index.php'), 'label' => supplier_display_text('Add Supplier')],
                        ['href' => app_path('purchases/create.php'), 'label' => 'Purchase'],
                            ['href' => app_path('purchases/index.php'), 'label' => 'Purchase List'],
                        ['href' => app_path('suppliers/supplier_payment.php'), 'label' => supplier_display_text('Supplier Due Payment')],
                        ['href' => app_path('suppliers/supplier_payment_history.php'), 'label' => 'Due Pay History'],
                    ]);
                }

                if(products_module_enabled()){
                sidebar_tree(
                    'Products',
                    'fas fa-boxes',
                    $sidebar_product_items
                );
                sidebar_tree(
                    supplier_display_text('Suppliers'),
                    'fas fa-truck',
                    array_merge([
                        [
                            'href' => app_path('suppliers/index.php'),
                            'label' => is_manager_user() ? supplier_display_text('Suppliers') : supplier_display_text('Add Supplier'),
                        ],
                        [
                            'href' => app_path('purchases/create.php'),
                            'label' => 'Purchase',
                        ],
                        [
                            'href' => app_path('purchases/index.php'),
                            'label' => 'Purchase List',
                        ],
                        [
                            'href' => app_path('purchases/purchase_return.php'),
                            'label' => 'Purchase Return',
                        ],
                    ], $sidebar_vendor_pay_items)
                );

                if(!restaurant_module_active() && company_multi_branch_enabled($conn, (int)$_SESSION['user_id'])) sidebar_item(app_path('warehouse/index.php'), 'Main Warehouse', 'fas fa-warehouse', '', sidebar_warehouse_request_count($conn));
                if(in_array(project_package_company_type($conn, (int)$_SESSION['user_id']), ['Stock Product', 'Fashion house'], true) && company_multi_branch_enabled($conn, (int)$_SESSION['user_id'])) sidebar_item(app_path('warehouse/live_report.php'), 'Stock Live Report', 'fas fa-chart-bar');
                }

                if(!$sidebar_is_car_parking && !products_module_enabled()) sidebar_tree(
                    $project_package_labels['module'],
                    'fas fa-project-diagram',
                    [
                        [
                            'href' => app_path('project_package/projects.php'),
                            'label' => $project_package_labels['project'],
                            'icon' => 'far fa-circle',
                        ],
                        [
                            'href' => app_path('project_package/packages.php'),
                            'label' => $project_package_labels['package_list'],
                            'icon' => 'far fa-circle',
                        ],
                    ]
                );

                if(!$sidebar_is_car_parking && !restaurant_module_active()) sidebar_tree(
                    'Lead Management',
                    'fas fa-filter',
                    [
                        [
                            'href' => app_path('lead_management/index.php?filter=lead'),
                            'label' => 'New Lead',
                            'icon' => 'far fa-circle',
                        ],
                        [
                            'href' => app_path('lead_management/index.php?filter=successful'),
                            'label' => 'Qualified List',
                            'icon' => 'far fa-circle',
                        ],
                        [
                            'href' => app_path('lead_management/index.php?filter=not_qualified'),
                            'label' => 'Not Qualified List',
                            'icon' => 'far fa-circle',
                        ],
                        [
                            'href' => app_path('lead_management/index.php?filter=visited'),
                            'label' => 'Visited List',
                            'icon' => 'far fa-circle',
                        ],
                        [
                            'href' => app_path('lead_management/index.php?filter=indecision'),
                            'label' => 'Indecision List',
                            'icon' => 'far fa-circle',
                        ],
                        [
                            'href' => app_path('lead_management/index.php?filter=customer'),
                            'label' => 'Successful List',
                            'icon' => 'far fa-circle',
                        ],
                    ]
                );

                if(!$sidebar_is_car_parking && !products_module_enabled()) sidebar_tree(
                    'Sales / Invoice',
                    'fas fa-file-invoice',
                    array_merge([
                        [
                            'href' => app_path('create_invoice/index.php'),
                            'label' => 'Create Invoice',
                            'icon' => 'far fa-circle',
                        ],
                        [
                            'href' => app_path('create_invoice/invoice_list.php'),
                            'label' => 'Invoice List',
                            'icon' => 'far fa-circle',
                        ],
                    ], is_admin_user() ? [[
                            'href' => app_path('create_invoice/manage_invoice_types.php'),
                            'label' => 'Manage Payment Type',
                            'icon' => 'far fa-circle',
                        ]] : [])
                );
                ?>

                <?php } ?>

                <?php } ?>

                <?php if(!is_super_admin_user() && ($sidebar_is_car_parking ? (is_admin_user() || (is_manager_user() && manager_has_permission('parking_reports'))) : $sidebar_can_see_reports)){ ?>

                <li class="nav-header">INSIGHTS</li>

                <?php
                if($sidebar_is_car_parking){
                    sidebar_tree('Reports', 'fas fa-chart-bar', [
                        ['href' => app_path('parking/reports.php'), 'label' => 'Parking Reports', 'icon' => 'fas fa-chart-bar'],
                        ['href' => app_path('parking/live.php'), 'label' => 'Live Parking', 'icon' => 'fas fa-parking'],
                    ]);
                }else{
                $sidebar_report_items = [
                    ['href' => app_path('reports/sales_report.php'), 'label' => 'Sales Report', 'icon' => 'fas fa-chart-line'],
                    ['href' => app_path('reports/category_expense.php'), 'label' => 'Expense Report', 'icon' => 'fas fa-receipt'],
                    ['href' => app_path('reports/profit_report.php'), 'label' => 'Profit Report', 'icon' => 'fas fa-coins'],
                    ['href' => app_path('reports/product_sales_report.php'), 'label' => 'Product Sales Report', 'icon' => 'fas fa-box-open'],
                ];
                if($sidebar_show_company_service_charge){
                    $sidebar_report_items[] = ['href' => app_path('reports/service_charge.php'), 'label' => 'Service Charge', 'icon' => 'fas fa-file-invoice-dollar'];
                }
                // Profit per Invoice: stock companies (it needs the purchase price of the goods sold). Last in the menu.
                if(in_array(project_package_company_type($conn, (int)($_SESSION['user_id'] ?? 0)), ['Stock Product', 'Fashion house'], true)){
                    $sidebar_report_items[] = ['href' => app_path('reports/invoice_profit.php'), 'label' => 'Profit per Invoice', 'icon' => 'fas fa-file-invoice-dollar'];
                    // Stock Report: each branch's stock (print, PDF, Excel), with Multi Branch only.
                    if(company_multi_branch_enabled($conn, (int)($_SESSION['user_id'] ?? 0))){
                        $sidebar_report_items[] = ['href' => app_path('reports/stock_report.php'), 'label' => 'Stock Report', 'icon' => 'fas fa-warehouse'];
                    }
                }
                // Route Sales Report (SR route sheets), when Route Sales is on.
                require_once __DIR__ . '/route_sales_helper.php';
                if(!is_agent_user() && route_sales_enabled($conn, (int)($_SESSION['user_id'] ?? 0))){
                    $sidebar_report_items[] = ['href' => app_path('reports/route_sales_report.php'), 'label' => 'Wholesale Distribution Report', 'icon' => 'fas fa-truck'];
                }
                // Previous Due Report: the full history of the Previous Due page (which shows the last 7). Same people as that page.
                if(sales_module_enabled() && !is_agent_user() && (!company_multi_branch_enabled($conn, (int)($_SESSION['user_id'] ?? 0)) || is_admin_user())){
                    $sidebar_report_items[] = ['href' => app_path('reports/previous_due_report.php'), 'label' => 'Customer Due Report', 'icon' => 'fas fa-history'];
                }
                // Vendor Due Report: vendors' Previous Due (Inventory & Sales / Fashion Retail), with its Payment History.
                if($sidebar_vendor_previous_due && manager_has_permission('suppliers')){
                    $sidebar_report_items[] = ['href' => app_path('reports/vendor_due_report.php'), 'label' => 'Vendor Due Report', 'icon' => 'fas fa-file-invoice-dollar'];
                }
                // Zero Stock Sales: when Sell at Zero Stock is on (Super Admin), or it was used before.
                require_once __DIR__ . '/negative_stock_helper.php';
                if(negative_stock_enabled($conn, (int)($_SESSION['user_id'] ?? 0))){ // only while Super Admin keeps it Active
                    $sidebar_report_items[] = ['href' => app_path('reports/zero_stock_sales.php'), 'label' => 'Zero Stock Sales', 'icon' => 'fas fa-box-open'];
                }
                sidebar_tree('Reports', 'fas fa-chart-bar', $sidebar_report_items);
                }
                ?>
                <?php } ?>

                <?php if($sidebar_can_see_admin){ ?>
                    <li class="nav-header">ADMIN</li>
                    <?php
                    $sidebar_admin_items = [];
                    if(is_admin_user() || manager_has_selected_admin_sidebar_permission('admin_access_management')) $sidebar_admin_items[] = ['href' => app_path('user_management/index.php'), 'label' => 'Access Management', 'icon' => 'fas fa-user-cog'];
                    if(is_admin_user() || manager_has_selected_admin_sidebar_permission('attendance_settings')) $sidebar_admin_items[] = ['href' => app_path('staff/attendance_settings.php'), 'label' => 'Attendance Settings', 'icon' => 'fas fa-user-clock'];
                    if((is_admin_user() || manager_has_selected_admin_sidebar_permission('branch_management')) && company_multi_branch_enabled($conn, (int)$_SESSION['user_id'])) $sidebar_admin_items[] = ['href' => app_path('user_management/branch_manage.php'), 'label' => 'Branch Management', 'icon' => 'fas fa-code-branch'];
                    if(is_admin_user() || manager_has_selected_admin_sidebar_permission('wallet_approvals')) $sidebar_admin_items[] = ['href' => app_path('user_management/wallet_approvals.php'), 'label' => 'Wallet Approvals', 'icon' => 'fas fa-check-circle'];
                    if(is_admin_user() && fifo_inventory_damage_return_enabled($conn, (int)$_SESSION['user_id'])) $sidebar_admin_items[] = ['href' => app_path('user_management/dump_approval.php'), 'label' => 'Dumps Approval', 'icon' => 'fas fa-dumpster'];
                    if(is_admin_user() || manager_has_selected_admin_sidebar_permission('invoice_charges')) $sidebar_admin_items[] = ['href' => app_path('user_management/invoice_charges.php'), 'label' => 'Invoice Settings', 'icon' => 'fas fa-percentage'];
                    if(is_admin_user() || manager_has_selected_admin_sidebar_permission('printing_option')) $sidebar_admin_items[] = ['href' => app_path('user_management/printing_option.php'), 'label' => 'Printing Option', 'icon' => 'fas fa-print'];
                    // Pad Print: write on the company pad (header or own pad image) and print. Every company type.
                    if(is_admin_user()) $sidebar_admin_items[] = ['href' => app_path('user_management/pad_print.php'), 'label' => 'Pad Print', 'icon' => 'fas fa-file-alt'];
                    if(is_admin_user() && in_array(project_package_company_type($conn, (int)$_SESSION['user_id']), ['Stock Product', 'Fashion house'], true)) $sidebar_admin_items[] = ['href' => app_path('user_management/barcode_labels.php'), 'label' => 'Barcode Labels', 'icon' => 'fas fa-barcode'];
                    if(is_admin_user() && project_package_company_type($conn, (int)$_SESSION['user_id']) === 'Stock Product') $sidebar_admin_items[] = ['href' => app_path('user_management/product_management.php'), 'label' => 'Product Management', 'icon' => 'fas fa-boxes'];
                    if(!is_manager_user() || manager_has_selected_admin_sidebar_permission('profit_cash_out')) $sidebar_admin_items[] = ['href' => app_path('profit_cash_out/index.php'), 'label' => 'Wallet Cash In/Out', 'icon' => 'fas fa-coins'];
                    // Personal Loan: the owner's own loans (a record only; admin; not Car Parking).
                    if(is_admin_user() && !is_super_admin_user() && !$sidebar_is_car_parking) { $sidebar_admin_items[] = ['href' => app_path('personal_loan/index.php'), 'label' => 'Personal Loan', 'icon' => 'fas fa-hand-holding-usd']; }
                    // Debit/Credit Voucher: vouchers with customers and vendors (posted ones go to their ledger); admin; Inventory & Sales and Fashion Retail.
                    if(is_admin_user() && !is_super_admin_user() && in_array(project_package_company_type($conn, (int)$_SESSION['user_id']), ['Stock Product', 'Fashion house'], true)) { $sidebar_admin_items[] = ['href' => app_path('dc_voucher/index.php'), 'label' => 'Debit/Credit Voucher', 'icon' => 'fas fa-file-invoice-dollar']; }
                    // Offline version only: Backup (daily backups, Backup now, download to a USB stick).
                    if(is_admin_user() && function_exists('you2biz_offline_mode') && you2biz_offline_mode()) $sidebar_admin_items[] = ['href' => app_path('offline/backup.php'), 'label' => 'Backup', 'icon' => 'fas fa-database'];
                    if(is_admin_user() && function_exists('you2biz_offline_mode') && you2biz_offline_mode()) $sidebar_admin_items[] = ['href' => app_path('offline/license.php'), 'label' => 'License', 'icon' => 'fas fa-key'];
                    // Recycle Bin: deleted records kept 45 days for the admin to restore.
                    if(is_admin_user() && !is_super_admin_user()) $sidebar_admin_items[] = ['href' => app_path('user_management/recycle_bin.php'), 'label' => 'Recycle Bin', 'icon' => 'fas fa-trash-restore'];
                    if(is_admin_user() && !is_super_admin_user()) $sidebar_admin_items[] = ['href' => app_path('user_management/theme.php'), 'label' => 'Theme', 'icon' => 'fas fa-palette'];
                    if(is_admin_user() || manager_has_selected_admin_sidebar_permission('sidebar_settings')) $sidebar_admin_items[] = ['href' => app_path('user_management/sidebar_settings.php'), 'label' => 'Sidebar Settings', 'icon' => 'fas fa-sliders-h'];
                    if($sidebar_admin_items && !is_super_admin_user()) sidebar_tree('Admin', 'fas fa-user-cog', $sidebar_admin_items);
                    if(is_admin_user() || manager_has_permission('tools')) {
                        $sidebar_tools_items = is_super_admin_user()
                            ? [
                                ['href' => app_path('tools/database_export.php'), 'label' => 'Full DB Export'],
                                ['href' => app_path('tools/database_import.php'), 'label' => 'Full DB Import', 'class' => 'text-danger'],
                            ]
                            : (is_admin_user() ? [
                                ['href' => app_path('tools/export.php'), 'label' => 'Export Data'],
                                ['href' => app_path('tools/import.php'), 'label' => 'Import Data'],
                                ['href' => app_path('tools/delete_data.php'), 'label' => 'Delete All Data', 'class' => 'text-danger'],
                            ] : [
                                ['href' => app_path('tools/export.php'), 'label' => 'Export Data'],
                            ]);
                        sidebar_tree('Tools', 'fas fa-tools', $sidebar_tools_items);
                    }
                    ?>
                <?php } ?>

                <li class="nav-header">HELP</li>
                <?php
                $sidebar_help_items = [
                    [
                        'href' => app_path('help/video_tutorial.php'),
                        'label' => 'Video Tutorial',
                    ],
                ];
                if(is_admin_user()){
                    $sidebar_company_id = (int)($_SESSION['user_id'] ?? 0);
                    if(is_super_admin_user() || company_pricing_plan_visible($conn, $sidebar_company_id)){
                        $sidebar_help_items[] = [
                            'href' => app_path('help/pricing_plan.php'),
                            'label' => 'Pricing Plan',
                        ];
                    }
                    $sidebar_help_items[] = [
                        'href' => app_path('help/support.php'),
                        'label' => 'Support',
                    ];
                }
                sidebar_tree('Help', 'fas fa-life-ring', $sidebar_help_items);
                ?>

                <li class="nav-header">SESSION</li>

                <?php sidebar_item(app_path('logout.php'), 'Logout', 'fas fa-sign-out-alt', 'text-danger'); ?>

                <li class="nav-item sidebar-bottom-break"></li>

            </ul>

        </nav>

    </div>

</aside>

<?php
$sidebar_rendered_html = ob_get_clean();
$sidebar_available_items = sidebar_rendered_layout($sidebar_rendered_html, $conn, (int)($_SESSION['user_id'] ?? 0), $project_package_labels);
// Restaurant & Cafe keeps Customer Manage hidden for the company by default.
// A staff member who is explicitly granted that module must still receive it,
// even though the company's saved admin layout marks the menu hidden.
if (is_manager_user() && manager_has_permission('customers')) {
    foreach ($sidebar_available_items as &$sidebar_available_item) {
        if (($sidebar_available_item['id'] ?? '') === 'customer_manage') {
            $sidebar_available_item['visible'] = 1;
        }
    }
    unset($sidebar_available_item);
}
if (sidebar_saved_layout_exists($conn, (int)($_SESSION['user_id'] ?? 0))) {
    $sidebar_layout_items = $sidebar_available_items;
}
// The Create Invoice item Super Admin chose is always shown (a Sidebar Settings "hidden" does not hide it).
foreach ($sidebar_layout_items as &$sidebar_layout_entry) {
    if (($sidebar_layout_entry['href'] ?? '') === $sidebar_create_invoice_item['href']) $sidebar_layout_entry['visible'] = 1;
}
unset($sidebar_layout_entry);
echo $sidebar_rendered_html;
// Admins arrange the sidebar by dragging its menus (saved to Sidebar Settings).
$sidebar_drag_enabled = is_admin_user() && !is_super_admin_user() && !is_manager_user() && isset($conn) && $conn instanceof mysqli;
if ($sidebar_drag_enabled && empty($_SESSION['sidebar_drag_csrf'])) {
    $_SESSION['sidebar_drag_csrf'] = bin2hex(random_bytes(32));
}
?>
<?php if ($sidebar_drag_enabled) { ?>
<script>
// Each menu gets its Sidebar Settings id (in the order the server read them), before the
// saved layout moves anything.
(function () {
    var nav = document.querySelector('.nav-sidebar');
    if (!nav) return;
    var walk = <?= json_encode($GLOBALS['sidebar_rendered_walk'] ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var used = {}, index = 0;
    var clean = function (s) { return String(s || '').replace(/\s+/g, ' ').trim(); };
    var same = function (entry, href, label) { return entry && (entry.href !== '' ? entry.href === href : (href === '' && clean(entry.label) === label)); };
    (function tag(list) {
        Array.prototype.forEach.call(list.children, function (li) {
            if (li.tagName !== 'LI' || li.classList.contains('nav-header')) return;
            var link = li.querySelector(':scope > a');
            if (!link) return;
            var href = link.getAttribute('href') || '';
            if (href === '#') href = '';
            var p = link.querySelector('p'), label = '';
            if (p) Array.prototype.forEach.call(p.childNodes, function (n) { if (n.nodeType === 3) label += n.textContent; });
            label = clean(label);
            var entry = walk[index++];
            if (!same(entry, href, label) || used[entry.id]) {
                entry = null;
                for (var i = 0; i < walk.length; i++) { if (!used[walk[i].id] && same(walk[i], href, label)) { entry = walk[i]; break; } }
            }
            if (entry) { li.setAttribute('data-sid', entry.id); used[entry.id] = 1; }
            var sub = li.querySelector(':scope > ul');
            if (sub) tag(sub);
        });
    })(nav);
})();
</script>
<?php } ?>
<?php
?>
<script>
// The sidebar keeps its scroll position from page to page: a menu clicked low in a
// scrolled sidebar stays where it was instead of jumping back to the top. The open page's
// menu is still brought into view when it would be hidden. Called right after the menu is
// arranged (same script), so the page is first drawn with the sidebar already in place.
window.appSidebarScroll = function () {
    var box = document.querySelector('.main-sidebar .sidebar');
    if (!box) return;
    var key = 'app_sidebar_scroll';
    try {
        var saved = parseInt(sessionStorage.getItem(key) || '0', 10);
        if (saved > 0) box.scrollTop = saved;
    } catch (e) {}
    var active = box.querySelector('.nav-treeview .nav-link.active') || box.querySelector('.nav-link.active');
    if (active) {
        var boxRect = box.getBoundingClientRect();
        var linkRect = active.getBoundingClientRect();
        if (linkRect.top < boxRect.top || linkRect.bottom > boxRect.bottom) {
            box.scrollTop += linkRect.top - boxRect.top - (boxRect.height - linkRect.height) / 2;
        }
    }
    if (!window.appSidebarScrollSaving) {
        window.appSidebarScrollSaving = true;
        window.addEventListener('pagehide', function () {
            try { sessionStorage.setItem(key, String(box.scrollTop)); } catch (e) {}
        });
    }
};
</script>

<script>
// Runs at once: the menu above is already in the page. Arranging it here (not on
// DOMContentLoaded) puts every item in place before the page is first drawn, so the
// sidebar no longer jumps on each page load.
(function () {
    const navigation = document.querySelector('.nav-sidebar');
    if (!navigation) return;
    const sidebarLayout = <?= json_encode($sidebar_layout_items); ?>;
    const itemMap = new Map();

    function itemIdentity(item) {
        const link = item.querySelector(':scope > .nav-link');
        const text = link ? link.querySelector('p') : null;
        const label = text ? Array.from(text.childNodes).filter(function (node) { return node.nodeType === 3; }).map(function (node) { return node.textContent; }).join('').trim().replace(/\s+/g, ' ') : '';
        const href = link ? link.getAttribute('href') : '';
        return { label, href: href || '' };
    }

    function matchesLayout(identity, layout) {
        // A submenu can share its parent's label (for example, Products).
        // Match page links by URL so the child cannot replace its parent.
        if (layout.href) return identity.href === layout.href;
        const legacyLabels = { sales: 'Sales', suppliers: 'Stock In' };
        return (!identity.href || identity.href === '#')
            && (identity.label === layout.label
                || identity.label === legacyLabels[layout.id]
                || (layout.id === 'sales' && identity.label === 'Invoice')
                || (layout.id === 'stock_sales' && identity.label === 'Sales'));
    }

    function ensureTree(item) {
        if (!item.classList.contains('has-treeview')) {
            item.classList.add('has-treeview');
            const link = item.querySelector(':scope > .nav-link');
            if (link && link.getAttribute('href') !== '#') {
                link.setAttribute('href', '#');
            }
            let text = link ? link.querySelector('p') : null;
            if (text && !text.querySelector('.right')) {
                const arrow = document.createElement('i');
                arrow.className = 'right fas fa-angle-left';
                text.appendChild(arrow);
            }
        }

        let list = item.querySelector(':scope > ul.nav-treeview');
        if (!list) {
            list = document.createElement('ul');
            list.className = 'nav nav-treeview';
            item.appendChild(list);
        }
        return list;
    }

    Array.from(navigation.querySelectorAll('li.nav-item')).forEach(function (item) {
        const identity = itemIdentity(item);
        const layout = sidebarLayout.find(function (entry) { return matchesLayout(identity, entry); });
        if (layout) itemMap.set(layout.id, item);
    });

    sidebarLayout.forEach(function (entry) {
        const item = itemMap.get(entry.id);
        if (item && Number(entry.visible) === 0) {
            item.remove();
            itemMap.delete(entry.id);
        }
    });

    // Customer Manage is opt-in for Restaurant & Cafe.  The layout editor
    // already records it as hidden, but match it by its rendered label as a
    // fallback for legacy sidebars whose DOM identity was not captured above.
    // A staff member receives no hidden customer layout entry; their explicit
    // Customer Manage permission therefore continues to show the menu.
    const customerManageLayout = sidebarLayout.find(function (entry) {
        return entry.id === 'customer_manage';
    });
    if (customerManageLayout && Number(customerManageLayout.visible) === 0) {
        Array.from(navigation.querySelectorAll(':scope > li.nav-item')).forEach(function (item) {
            if (itemIdentity(item).label === 'Customer Manage') item.remove();
        });
    }

    sidebarLayout.forEach(function (entry) {
        const item = itemMap.get(entry.id);
        if (!item || !entry.parent) return;
        const parent = itemMap.get(entry.parent);
        if (!parent || parent === item || item.contains(parent)) return;
        ensureTree(parent).appendChild(item);
    });

    const sectionHeaders = {};
    Array.from(navigation.children).forEach(function (item) {
        if (item.classList && item.classList.contains('nav-header')) {
            sectionHeaders[item.textContent.trim()] = item;
        }
    });

    ['MAIN', 'OPERATIONS', 'INSIGHTS', 'ADMIN', 'HELP', 'SESSION'].forEach(function (section) {
        let previousItem = sectionHeaders[section] || null;
        if (!previousItem) return;

        sidebarLayout
            .filter(function (entry) { return !entry.parent && entry.section === section && itemMap.has(entry.id); })
            .sort(function (a, b) { return Number(a.sort || 0) - Number(b.sort || 0); })
            .forEach(function (entry) {
                const item = itemMap.get(entry.id);
                if (!item || item.classList.contains('sidebar-bottom-break')) return;
                previousItem.insertAdjacentElement('afterend', item);
                previousItem = item;
            });
    });

    sidebarLayout.forEach(function (parentEntry) {
        const parent = itemMap.get(parentEntry.id);
        if (!parent) return;
        const list = parent.querySelector(':scope > ul.nav-treeview');
        if (!list) return;
        sidebarLayout
            .filter(function (entry) { return entry.parent === parentEntry.id && itemMap.has(entry.id); })
            .sort(function (a, b) { return Number(a.sort || 0) - Number(b.sort || 0); })
            .forEach(function (entry) {
                const child = itemMap.get(entry.id);
                if (child) list.appendChild(child);
            });
    });

    const operationsHeader = Array.from(navigation.children).find(function (item) {
        return item.classList.contains('nav-header') && item.textContent.trim() === 'OPERATIONS';
    });
    if (sidebarLayout.length) return;
    const fashionMultiBranch = <?= json_encode(
        !is_super_admin_user() && isset($conn) && $conn instanceof mysqli
        && project_package_company_type($conn, (int)($_SESSION['user_id'] ?? 0)) === 'Fashion house'
        && company_multi_branch_enabled($conn, (int)($_SESSION['user_id'] ?? 0))
    ); ?>;
    if (fashionMultiBranch && operationsHeader) {
        // Apply this company-specific order after saved layouts, keeping their
        // visibility and permission filtering intact.
        const labels = ['Sales', 'Wallets', 'Products', <?= json_encode(supplier_display_text('Suppliers')); ?>,
            'Main Warehouse', 'Stock Live Report', 'Staff Manage', 'Customer Manage'];
        let previous = operationsHeader;
        labels.forEach(function (label) {
            const item = Array.from(navigation.children).find(function (candidate) {
                const text = candidate.querySelector(':scope > .nav-link > p');
                if (!text) return false;
                const plain = text.cloneNode(true);
                plain.querySelectorAll('.right, .badge').forEach(function (badge) { badge.remove(); });
                return plain.textContent.trim() === label;
            });
            if (item) {
                previous.insertAdjacentElement('afterend', item);
                previous = item;
            }
        });
        return;
    }
    if (sidebarLayout.length) return;
    if (!operationsHeader) return;

    const orderedLabels = <?= restaurant_module_active()
        ? json_encode(['Sales', 'Wallets', 'Products', 'Table Management', supplier_display_text('Suppliers'), 'Staff Manage', 'Customer Manage'])
        : (project_package_company_type($conn, (int)($_SESSION['user_id'] ?? 0)) === 'Housing'
            ? json_encode(['Sales / Invoice', 'Wallets', $project_package_labels['module'], supplier_display_text('Suppliers'), 'Staff Manage', 'Customer Manage', 'Lead Management', 'Notice Publish'])
            : (in_array(project_package_company_type($conn, (int)($_SESSION['user_id'] ?? 0)), ['Stock Product', 'Fashion house'], true)
                ? json_encode(['Sales', 'Service Center', 'Warranty', 'Wallets', 'Products', supplier_display_text('Suppliers'), 'Main Warehouse', 'Stock Live Report', 'Staff Manage', 'Customer Manage'])
                : ($sidebar_is_car_parking
                    ? json_encode(['Action', 'Wallets', 'Parking Setup', 'Staff Manage'])
                    : (travel_agency_active()
                    ? json_encode(array_map('company_menu_label', ['Sales / Invoice', 'Visa (Data Sheet)', 'Wallets', $project_package_labels['module'], 'Customer Manage', supplier_display_text('Suppliers'), 'Lead Management', 'Staff Manage']))
                    : json_encode(array_map('company_menu_label', ['Sales / Invoice', 'Products', supplier_display_text('Suppliers'), 'Main Warehouse', 'Sales', 'Wallets', $project_package_labels['module'], 'Customer Manage', 'Lead Management'])))))) ?>;
    let previousItem = operationsHeader;

    orderedLabels.forEach(function (label) {
        const item = Array.from(navigation.children).find(function (candidate) {
            const link = candidate.querySelector(':scope > .nav-link > p');
            return link && link.textContent.trim() === label;
        });

        if (item) {
            previousItem.insertAdjacentElement('afterend', item);
            previousItem = item;
        }
    });
})();
window.appSidebarScroll();
</script>
<?php if ($sidebar_drag_enabled) { ?>
<style>
body.sb-dragging, body.sb-dragging * { cursor: grabbing !important; user-select: none !important; }
.nav-sidebar li.sb-drag-src > a.nav-link { opacity: .35; }
.sb-drag-ghost { position: fixed; z-index: 3000; pointer-events: none; padding: 6px 12px; border-radius: 6px; background: #2563eb; color: #fff; font-size: 14px; white-space: nowrap; box-shadow: 0 6px 18px rgba(0,0,0,.35); transform: translate(14px, -50%); }
.sb-drop-line { position: fixed; z-index: 2999; height: 3px; border-radius: 2px; background: #facc15; box-shadow: 0 0 6px #facc15; pointer-events: none; display: none; }
.nav-sidebar a.nav-link.sb-drop-into { outline: 2px dashed #facc15; outline-offset: -2px; background: rgba(250,204,21,.18) !important; }
.sb-toast { position: fixed; left: 16px; bottom: 16px; z-index: 3001; pointer-events: none; padding: 8px 14px; border-radius: 6px; background: #16a34a; color: #fff; font-size: 13px; box-shadow: 0 6px 18px rgba(0,0,0,.25); transition: opacity .3s; }
.sb-toast.bad { background: #dc2626; }
</style>
<script>
// Drag a menu (or a submenu) up or down in the sidebar; drop it on the middle of a menu group
// to put it inside that group. Each drop is saved to Sidebar Settings at once.
(function () {
    var nav = document.querySelector('.nav-sidebar');
    if (!nav) return;
    var all = <?= json_encode(array_values(array_map(static function ($item) {
        return ['id' => (string)$item['id'], 'parent' => (string)($item['parent'] ?? ''), 'sort' => (int)($item['sort'] ?? 0), 'section' => (string)($item['section'] ?? 'MAIN'), 'visible' => (int)($item['visible'] ?? 1)];
    }, $sidebar_available_items)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var saveUrl = <?= json_encode(app_path('user_management/sidebar_settings.php')); ?>;
    var csrf = <?= json_encode($_SESSION['sidebar_drag_csrf']); ?>;
    var sections = ['MAIN', 'OPERATIONS', 'INSIGHTS', 'ADMIN', 'HELP', 'SESSION'];
    var box = document.querySelector('.main-sidebar .sidebar');
    var press = null, drag = null, target = null, suppressClick = false;
    var line = document.createElement('div');
    line.className = 'sb-drop-line';
    document.body.appendChild(line);

    var hasSubmenus = function (li) {
        var sub = li.querySelector(':scope > ul.nav-treeview');
        return !!(sub && sub.querySelector(':scope > li'));
    };
    var ensureTree = function (li) {
        if (!li.classList.contains('has-treeview')) {
            li.classList.add('has-treeview');
            var link = li.querySelector(':scope > .nav-link');
            if (link) link.setAttribute('href', '#');
            var p = link ? link.querySelector('p') : null;
            if (p && !p.querySelector('.right')) {
                var arrow = document.createElement('i');
                arrow.className = 'right fas fa-angle-left';
                p.appendChild(arrow);
            }
        }
        var list = li.querySelector(':scope > ul.nav-treeview');
        if (!list) {
            list = document.createElement('ul');
            list.className = 'nav nav-treeview';
            li.appendChild(list);
        }
        return list;
    };
    var toast = function (text, bad) {
        var t = document.createElement('div');
        t.className = 'sb-toast' + (bad ? ' bad' : '');
        t.textContent = text;
        document.body.appendChild(t);
        setTimeout(function () { t.style.opacity = '0'; }, 1800);
        setTimeout(function () { t.remove(); }, 2200);
    };
    var clearTarget = function () {
        line.style.display = 'none';
        var into = nav.querySelector('.sb-drop-into');
        if (into) into.classList.remove('sb-drop-into');
        target = null;
    };

    // Links are not dragged as links inside the sidebar.
    nav.addEventListener('dragstart', function (e) { e.preventDefault(); });
    nav.addEventListener('pointerdown', function (e) {
        if (e.button !== 0 || e.pointerType === 'touch' || document.body.classList.contains('sidebar-collapse')) return;
        var link = e.target.closest('a.nav-link');
        var li = link ? link.parentElement : null;
        if (!li || li.tagName !== 'LI' || !li.hasAttribute('data-sid')) return;
        press = { li: li, link: link, x: e.clientX, y: e.clientY };
    });
    document.addEventListener('pointermove', function (e) {
        if (!press) return;
        if (!drag) {
            if (Math.abs(e.clientY - press.y) < 6 && Math.abs(e.clientX - press.x) < 6) return;
            var label = press.link.querySelector('p');
            var ghost = document.createElement('div');
            ghost.className = 'sb-drag-ghost';
            ghost.textContent = label ? label.textContent.trim() : 'Menu';
            document.body.appendChild(ghost);
            drag = { li: press.li, ghost: ghost, group: hasSubmenus(press.li) };
            press.li.classList.add('sb-drag-src');
            document.body.classList.add('sb-dragging');
            if (window.getSelection) window.getSelection().removeAllRanges();
        }
        e.preventDefault();
        drag.ghost.style.left = e.clientX + 'px';
        drag.ghost.style.top = e.clientY + 'px';
        // Near the top or bottom edge the sidebar scrolls.
        if (box) {
            var b = box.getBoundingClientRect();
            if (e.clientY < b.top + 40) box.scrollTop -= 10;
            else if (e.clientY > b.bottom - 40) box.scrollTop += 10;
        }
        clearTarget();
        var el = document.elementFromPoint(e.clientX, e.clientY);
        var li = el ? el.closest('li') : null;
        if (!li || !nav.contains(li) || drag.li.contains(li) || li.classList.contains('sidebar-bottom-break')) return;
        var mode, rect, link = null;
        if (li.classList.contains('nav-header')) {
            if (li.parentElement !== nav) return;
            mode = 'after';
            rect = li.getBoundingClientRect();
        } else {
            link = li.querySelector(':scope > a.nav-link');
            if (!link) return;
            rect = link.getBoundingClientRect();
            var at = (e.clientY - rect.top) / rect.height;
            var group = li.classList.contains('has-treeview');
            if (group && at > 0.3 && at < 0.7) mode = 'into';
            else if (at < 0.5) mode = 'before';
            else mode = group && li.classList.contains('menu-open') ? 'first' : 'after';
        }
        // A menu that has its own submenus stays a main menu (no third level).
        var inside = mode === 'into' || mode === 'first' || li.parentElement !== nav;
        if (drag.group && inside) return;
        target = { li: li, mode: mode };
        if (mode === 'into') {
            link.classList.add('sb-drop-into');
        } else {
            var y = mode === 'before' ? rect.top : rect.bottom;
            var left = mode === 'first' ? rect.left + 18 : rect.left;
            line.style.left = left + 'px';
            line.style.width = Math.max(40, rect.right - left) + 'px';
            line.style.top = (y - 1) + 'px';
            line.style.display = 'block';
        }
    });
    var finish = function () {
        if (!drag) { press = null; return; }
        var src = drag.li, t = target;
        drag.ghost.remove();
        src.classList.remove('sb-drag-src');
        document.body.classList.remove('sb-dragging');
        clearTarget();
        drag = null;
        press = null;
        suppressClick = true;
        setTimeout(function () { suppressClick = false; }, 0);
        if (!t) return;
        if (t.mode === 'before') {
            t.li.parentNode.insertBefore(src, t.li);
        } else if (t.mode === 'after') {
            t.li.parentNode.insertBefore(src, t.li.nextSibling);
        } else {
            var list = ensureTree(t.li);
            if (t.mode === 'first') list.insertBefore(src, list.firstChild); else list.appendChild(src);
            t.li.classList.add('menu-open');
            list.style.display = 'block';
        }
        save();
    };
    document.addEventListener('pointerup', finish);
    document.addEventListener('pointercancel', function () { target = null; finish(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && drag) { target = null; finish(); } });
    // The click that ends a drag does not open the menu's page.
    document.addEventListener('click', function (e) {
        if (suppressClick && nav.contains(e.target)) { e.preventDefault(); e.stopImmediatePropagation(); }
    }, true);

    // The order on screen, with the hidden menus kept where they were, saved as Sidebar Settings.
    function save() {
        var byId = {};
        all.forEach(function (item) { byId[item.id] = item; });
        var oldOrder = all.slice().sort(function (a, b) { return a.sort - b.sort; }).map(function (item) { return item.id; });
        var shown = [], seen = {};
        (function walk(list, parent, section) {
            Array.prototype.forEach.call(list.children, function (li) {
                if (li.tagName !== 'LI') return;
                if (li.classList.contains('nav-header')) {
                    var name = li.textContent.trim();
                    if (!parent && sections.indexOf(name) !== -1) section = name;
                    return;
                }
                var id = li.getAttribute('data-sid');
                var known = id && byId[id] && !seen[id];
                if (known) {
                    seen[id] = 1;
                    byId[id].parent = parent;
                    byId[id].section = section;
                    shown.push(id);
                }
                var sub = li.querySelector(':scope > ul.nav-treeview');
                if (sub) walk(sub, known ? id : parent, section);
            });
        })(nav, '', 'MAIN');
        var after = {}, lead = [], previous = null;
        oldOrder.forEach(function (id) {
            if (seen[id]) { previous = id; return; }
            if (previous) (after[previous] = after[previous] || []).push(id); else lead.push(id);
        });
        var order = lead.slice();
        shown.forEach(function (id) { order.push(id); (after[id] || []).forEach(function (h) { order.push(h); }); });
        var data = new FormData();
        data.append('action', 'sidebar_drag');
        data.append('csrf', csrf);
        order.forEach(function (id, i) {
            var item = byId[id];
            item.sort = (i + 1) * 10;
            data.append('items[' + id + '][parent]', item.parent || '');
            data.append('items[' + id + '][sort]', item.sort);
            data.append('items[' + id + '][visible]', item.visible);
            data.append('items[' + id + '][section]', item.section || 'MAIN');
        });
        fetch(saveUrl, { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) { toast(res.ok ? 'Menu order saved' : (res.error || 'Could not save'), !res.ok); })
            .catch(function () { toast('Could not save the menu order', true); });
    }
})();
</script>
<?php } ?>
<?php if(is_manager_user()){ ?>
<script>
// Staff (branch) login: right after the Dashboard come Sales, then Wallets, then the other menus;
// Staff Manage sits at the bottom of the group.
// Runs after the saved sidebar layout, so the admin's hidden menus stay hidden.
// Runs at once: the menu above is already in the page. Arranging it here (not on
// DOMContentLoaded) puts every item in place before the page is first drawn, so the
// sidebar no longer jumps on each page load.
(function () {
    const navigation = document.querySelector('.nav-sidebar');
    if (!navigation) return;
    function topItem(labels) {
        return Array.from(navigation.children).find(function (candidate) {
            const text = candidate.querySelector(':scope > .nav-link > p');
            if (!text) return false;
            const plain = text.cloneNode(true);
            plain.querySelectorAll('.right, .badge').forEach(function (badge) { badge.remove(); });
            return labels.indexOf(plain.textContent.trim().replace(/\s+/g, ' ')) !== -1;
        });
    }
    const dashboard = topItem(['Dashboard', 'Branch Dashboard']);
    const operations = Array.from(navigation.children).find(function (item) {
        return item.classList.contains('nav-header') && item.textContent.trim() === 'OPERATIONS';
    });
    let previous = operations || dashboard;
    if (!previous) return;
    [<?= json_encode(array_values(array_unique(['Sales', 'Sales / Invoice', function_exists('company_menu_label') ? company_menu_label('Sales / Invoice') : 'Sales / Invoice']))); ?>, ['Wallets']].forEach(function (labels) {
        const item = topItem(labels);
        if (item && item !== previous) {
            previous.insertAdjacentElement('afterend', item);
            previous = item;
        }
    });
    // Staff Manage (a staff login's own "My Status") goes to the bottom of its menu group.
    const staff = topItem(['Staff Manage', 'My Status']);
    if (staff) {
        let end = staff.nextElementSibling;
        while (end && !end.classList.contains('nav-header') && !end.classList.contains('sidebar-bottom-break')) end = end.nextElementSibling;
        if (end) end.insertAdjacentElement('beforebegin', staff); else navigation.appendChild(staff);
    }
})();
window.appSidebarScroll();
</script>
<?php } ?>

<?php if (restaurant_module_active()) { ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    // In compact sidebar mode only the icons should be visible. Leaving a
    // tree open makes its child links spill out beneath the icon column.
    const closeCompactMenus = function () {
        if (!document.body.classList.contains('sidebar-collapse')) return;
        document.querySelectorAll('.main-sidebar .nav-item.has-treeview.menu-open').forEach(function (item) {
            item.classList.remove('menu-open');
        });
    };

    closeCompactMenus();
    const sidebar = document.querySelector('.main-sidebar');
    if (sidebar) {
        sidebar.addEventListener('click', function () {
            window.setTimeout(closeCompactMenus, 0);
        });
    }
    new MutationObserver(closeCompactMenus).observe(document.body, {
        attributes: true,
        attributeFilter: ['class']
    });
});
</script>
<?php } ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const contexts = document.querySelectorAll('.app-brand-company-context');

    const fitCompanyContext = function () {
        contexts.forEach(function (context) {
            const type = context.querySelector('.app-brand-company-type');
            const divider = context.querySelector('.app-brand-context-divider');
            const branch = context.querySelector('.app-brand-multi-branch');
            if (!type || !divider || !branch) return;

            // Measure natural inline widths. In column mode flex children
            // stretch to the full row width, so summing scrollWidth is wrong.
            context.classList.add('app-brand-company-context--inline');
            const dividerStyle = window.getComputedStyle(divider);
            const neededWidth = type.getBoundingClientRect().width
                + divider.getBoundingClientRect().width
                + branch.getBoundingClientRect().width
                + parseFloat(dividerStyle.marginLeft)
                + parseFloat(dividerStyle.marginRight);
            context.classList.toggle('app-brand-company-context--inline',
                neededWidth <= context.getBoundingClientRect().width);
        });
    };

    fitCompanyContext();
    window.addEventListener('resize', fitCompanyContext);
    if (document.fonts && document.fonts.ready) {
        document.fonts.ready.then(fitCompanyContext);
    }
    if (window.ResizeObserver) {
        const observer = new ResizeObserver(fitCompanyContext);
        contexts.forEach(function (context) { observer.observe(context); });
    }
});
</script>

<style>
.app-brand--switch{cursor:pointer;position:relative;padding-right:30px !important}
.app-brand--switch:hover{background:rgba(255,255,255,.06)}
.app-brand-caret{position:absolute;right:12px;top:50%;transform:translateY(-50%);font-size:11px;color:rgba(255,255,255,.65);transition:transform .15s}
.app-brand--switch[aria-expanded="true"] .app-brand-caret{transform:translateY(-50%) rotate(180deg)}
.app-brand--child{box-shadow:inset 4px 0 0 #f59e0b}
.app-brand-via{display:block;margin-top:3px;font-size:10px;font-weight:600;color:#fbbf24;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.company-switch-menu{position:absolute;left:8px;right:8px;z-index:1060;background:#fff;border-radius:8px;box-shadow:0 12px 32px rgba(0,0,0,.35);padding:6px;max-height:70vh;overflow:auto}
.company-switch-head{font-size:10px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#6b7280;padding:4px 8px 6px}
.company-switch-item,.company-switch-nav-item{display:flex;align-items:flex-start;gap:9px;width:100%;border:0;background:none;text-align:left;padding:7px 8px;border-radius:6px;color:#1f2937;cursor:pointer;line-height:1.2}
.company-switch-item:hover,.company-switch-nav-item:hover{background:#eff6ff}
.company-switch-item i,.company-switch-nav-item i{width:16px;margin-top:2px;color:#2563eb;text-align:center}
.company-switch-item.is-current,.company-switch-nav-item.is-current{background:#f0fdf4;cursor:default}
.company-switch-item.is-current i,.company-switch-nav-item.is-current i{color:#16a34a}
.company-switch-item.is-blocked,.company-switch-nav-item.is-blocked{opacity:.55;cursor:not-allowed}
.company-switch-text{display:flex;flex-direction:column;min-width:0}
.company-switch-photo{position:relative;flex:0 0 30px;width:30px;height:30px}
.company-switch-photo img{width:30px;height:30px;border-radius:50%;object-fit:cover;background:#fff;border:1px solid #e5e7eb;display:block}
.company-switch-photo i{position:absolute;right:-3px;bottom:-3px;width:auto!important;margin:0!important;font-size:12px;color:#16a34a!important;background:#fff;border-radius:50%}
.company-switch-item,.company-switch-nav-item{align-items:center}
.company-switch-name{font-size:14px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.company-switch-meta{font-size:11px;color:#6b7280}
.company-switch-toast{position:fixed;left:50%;top:14px;transform:translateX(-50%);z-index:3100;padding:9px 16px;border-radius:6px;background:#16a34a;color:#fff;font-size:14px;box-shadow:0 8px 24px rgba(0,0,0,.25);transition:opacity .4s;pointer-events:none}
.company-switch-toast.bad{background:#dc2626}
.company-stale-cover{position:fixed;inset:0;z-index:3200;background:rgba(15,23,42,.72);display:flex;align-items:center;justify-content:center;padding:20px}
.company-stale-cover > div{background:#fff;border-radius:10px;max-width:420px;padding:22px 24px;text-align:center;box-shadow:0 18px 40px rgba(0,0,0,.35)}
.company-stale-cover h5{font-weight:700;margin-bottom:8px}
</style>
<script>
(function () {
    // Company name at the top of the sidebar: opens the list of the group's companies.
    var toggle = document.getElementById('company-switch-toggle'), menu = document.getElementById('company-switch-menu');
    if (toggle && menu) {
        var place = function () { menu.style.top = (toggle.offsetTop + toggle.offsetHeight + 4) + 'px'; };
        var open = function (show) {
            if (show) place();
            menu.hidden = !show;
            toggle.setAttribute('aria-expanded', show ? 'true' : 'false');
        };
        toggle.addEventListener('click', function (e) { e.preventDefault(); open(menu.hidden); });
        document.addEventListener('click', function (e) { if (!menu.hidden && !menu.contains(e.target) && !toggle.contains(e.target)) open(false); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') open(false); });
        menu.addEventListener('submit', function (e) {
            var button = e.target.querySelector('button');
            if (button) { button.disabled = true; button.style.opacity = '.6'; }
        });
    }
    <?php if (is_array($company_switch_notice) && ($company_switch_notice['text'] ?? '') !== '') { ?>
    var note = document.createElement('div');
    note.className = 'company-switch-toast<?= !empty($company_switch_notice['bad']) ? ' bad' : ''; ?>';
    note.textContent = <?= json_encode((string)$company_switch_notice['text']); ?>;
    document.body.appendChild(note);
    setTimeout(function () { note.style.opacity = '0'; }, 3500);
    setTimeout(function () { note.remove(); }, 4000);
    <?php } ?>
    // Another tab of this browser moved to another company (switch or a new login): this tab's
    // page belongs to the old company, so it is covered until it is reloaded (nothing is saved
    // into the wrong company by mistake).
    var key = 'app_company_session', mine = <?= json_encode((int)($_SESSION['user_id'] ?? 0) . ':' . (int)($_SESSION['login_user_id'] ?? 0)); ?>;
    var name = <?= json_encode((string)($_SESSION['user_name'] ?? '')); ?>;
    try { localStorage.setItem(key, JSON.stringify({ id: mine, name: name })); } catch (e) {}
    window.addEventListener('storage', function (e) {
        if (e.key !== key || !e.newValue) return;
        var now;
        try { now = JSON.parse(e.newValue); } catch (err) { return; }
        if (!now || now.id === mine || document.querySelector('.company-stale-cover')) return;
        var cover = document.createElement('div');
        cover.className = 'company-stale-cover';
        cover.innerHTML = '<div><h5><i class="fas fa-exchange-alt text-primary mr-1"></i>Company changed</h5>'
            + '<p class="mb-3">Another tab is now working in <strong></strong>. This page still shows <strong></strong>; reload it before you continue.</p>'
            + '<button type="button" class="btn btn-primary"><i class="fas fa-sync-alt mr-1"></i>Reload</button></div>';
        var names = cover.querySelectorAll('strong');
        names[0].textContent = now.name || 'another company';
        names[1].textContent = name || 'the previous company';
        cover.querySelector('button').addEventListener('click', function () { location.reload(); });
        document.body.appendChild(cover);
    });
})();
</script>

<div class="content-wrapper">

<section class="content pt-3">

<div class="container-fluid">
