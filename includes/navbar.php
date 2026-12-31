<?php

require_once __DIR__ . '/app_config.php';
require_once __DIR__ . '/lead_management_helper.php';
require_once __DIR__ . '/branch_context_helper.php';
require_once __DIR__ . '/project_package_helper.php';
require_once __DIR__ . '/fifo_inventory_helper.php';

$avatar_file = $_SESSION['avatar'] ?? 'you2biz.png';
$has_active_subscription = false;

// `user_id` always contains the company owner ID, including for manager logins.
// Read the live value so a Super Admin subscription update takes effect on the
// very next page load without requiring the company to log out and back in.
if (!is_super_admin_user() && isset($conn)) {
    $company_user_id = (int)($_SESSION['user_id'] ?? 0);

    if ($company_user_id > 0) {
        $subscription_stmt = mysqli_prepare(
            $conn,
            "SELECT subscription_status FROM users WHERE id=? LIMIT 1"
        );

        if ($subscription_stmt) {
            mysqli_stmt_bind_param($subscription_stmt, 'i', $company_user_id);
            mysqli_stmt_execute($subscription_stmt);
            $subscription_result = mysqli_stmt_get_result($subscription_stmt);
            $subscription = $subscription_result ? mysqli_fetch_assoc($subscription_result) : null;
            $has_active_subscription = strtolower((string)($subscription['subscription_status'] ?? '')) === 'active';
            mysqli_stmt_close($subscription_stmt);
        }
    }
}

if (is_manager_user()) {
    $avatar_file = $_SESSION['login_avatar'] ?? $avatar_file;
}

$navbar_staff_id = isset($conn) ? current_manager_staff_id($conn) : current_manager_staff_id();
$followup_notifications = [];
$stock_receive_notifications = [];
$damaged_return_notifications = [];
$navbar_branches = [];
$navbar_selected_branch = 0;

if(isset($conn) && $conn instanceof mysqli && !is_super_admin_user()){
    $navbar_company_id = (int)($_SESSION['user_id'] ?? 0);
    ensure_branch_accounting_columns($conn, $navbar_company_id);
    $navbar_selected_branch = selected_branch_id($conn, false);
    $navbar_can_switch_branches = is_admin_user()
        || (is_manager_user() && manager_can_view_all_branches($conn, $navbar_company_id));
    if($navbar_can_switch_branches && company_multi_branch_enabled($conn, $navbar_company_id)){
        $branch_stmt = mysqli_prepare($conn, "SELECT id,branch_name,branch_code FROM branches WHERE user_id=? AND status='active'" . warehouse_branch_filter_sql() . " ORDER BY CASE WHEN is_head_office=1 THEN 0 WHEN LOWER(TRIM(branch_name))='main warehouse' THEN 1 ELSE 2 END, branch_name ASC");
        mysqli_stmt_bind_param($branch_stmt, 'i', $navbar_company_id);
        mysqli_stmt_execute($branch_stmt);
        $branch_result = mysqli_stmt_get_result($branch_stmt);
        while($branch_result && ($branch = mysqli_fetch_assoc($branch_result))) $navbar_branches[] = $branch;
    }
}

if (isset($conn) && $conn instanceof mysqli && !is_super_admin_user()) {
    $stock_notification_company_id = (int)($_SESSION['user_id'] ?? 0);
    $stock_notification_branch_id = $navbar_selected_branch > 0
        ? $navbar_selected_branch
        : selected_branch_id($conn, true);
    if ($stock_notification_company_id > 0 && $stock_notification_branch_id > 0 && company_multi_branch_enabled($conn, $stock_notification_company_id)) {
        $stock_notification_sql = "SELECT
                MIN(d.id) AS id,
                MAX(d.reference_no) AS reference_no,
                SUM(d.quantity) AS quantity,
                MAX(d.created_at) AS created_at,
                COUNT(d.id) AS request_count,
                p.id AS product_id,
                p.product_name,
                p.sku
            FROM stock_distributions d
            INNER JOIN products p ON p.id=d.product_id AND p.user_id=d.user_id
            WHERE d.user_id=? AND d.to_branch_id=? AND d.status='pending'
            GROUP BY p.id,p.product_name,p.sku
            ORDER BY MAX(d.created_at) ASC";
        // Requests for the selected branch, plus the warehouse's own for warehouse managers.
        $stock_notification_targets = [[$stock_notification_branch_id, false]];
        $stock_notification_warehouse_id = stock_can_manage_warehouse($conn) ? (int)stock_warehouse_id($conn, $stock_notification_company_id) : 0;
        if ($stock_notification_warehouse_id > 0 && $stock_notification_warehouse_id !== (int)$stock_notification_branch_id) {
            $stock_notification_targets[] = [$stock_notification_warehouse_id, true];
        }
        foreach ($stock_notification_targets as [$stock_notification_target_id, $stock_notification_is_warehouse]) {
            $stock_notification_stmt = mysqli_prepare($conn, $stock_notification_sql);
            if (!$stock_notification_stmt) continue;
            mysqli_stmt_bind_param($stock_notification_stmt, 'ii', $stock_notification_company_id, $stock_notification_target_id);
            mysqli_stmt_execute($stock_notification_stmt);
            $stock_notification_result = mysqli_stmt_get_result($stock_notification_stmt);
            while ($stock_notification_result && ($stock_notification = mysqli_fetch_assoc($stock_notification_result))) {
                $stock_notification['warehouse'] = $stock_notification_is_warehouse;
                $stock_receive_notifications[] = $stock_notification;
            }
            mysqli_stmt_close($stock_notification_stmt);
        }
    }
}

// Damaged returns are handled by the central warehouse. Keep these visible
// regardless of the branch currently selected in the navbar.
if (isset($conn) && $conn instanceof mysqli && !is_super_admin_user()) {
    $damage_notification_company_id = (int)($_SESSION['user_id'] ?? 0);
    if ($damage_notification_company_id > 0 && stock_can_manage_warehouse($conn) && fifo_inventory_damage_return_enabled($conn, $damage_notification_company_id)) {
        $damage_notification_sql = "SELECT dr.id,dr.quantity,dr.variant_name,dr.created_at,p.product_name,p.sku,b.branch_name,b.is_head_office
            FROM stock_damage_returns dr
            INNER JOIN products p ON p.id=dr.product_id AND p.user_id=dr.user_id
            INNER JOIN branches b ON b.id=dr.branch_id AND b.user_id=dr.user_id
            WHERE dr.user_id=? AND dr.status='pending' ORDER BY dr.created_at ASC LIMIT 20";
        $damage_notification_stmt = mysqli_prepare($conn, $damage_notification_sql);
        if ($damage_notification_stmt) {
            mysqli_stmt_bind_param($damage_notification_stmt, 'i', $damage_notification_company_id);
            mysqli_stmt_execute($damage_notification_stmt);
            $damage_notification_result = mysqli_stmt_get_result($damage_notification_stmt);
            while ($damage_notification_result && ($damage_notification = mysqli_fetch_assoc($damage_notification_result))) $damaged_return_notifications[] = $damage_notification;
            mysqli_stmt_close($damage_notification_stmt);
        }
    }
}

if(isset($conn) && $conn instanceof mysqli && !is_super_admin_user()){
    ensure_lead_management_table($conn);
    ensure_lead_followup_notification_table($conn);

    $notification_company_id = (int)($_SESSION['user_id'] ?? 0);
    $notification_user_id = (int)($_SESSION['login_user_id'] ?? $notification_company_id);
    $notification_user_name = trim((string)($_SESSION['login_name'] ?? ''));
    $notification_scope = is_manager_user() ? ' AND (l.created_by_user_id=? OR l.created_by_name=?)' : '';
    $notification_sql = "SELECT l.id, l.name, l.phone, l.status, l.created_by_name
        FROM leads l
        LEFT JOIN lead_followup_notification_reads n
            ON n.lead_id=l.id AND n.user_id=? AND n.followup_date=l.followup_date
        WHERE l.user_id=? AND l.followup_date=CURDATE() AND n.id IS NULL" . $notification_scope .
        ' ORDER BY l.name ASC';
    $notification_stmt = mysqli_prepare($conn, $notification_sql);
    if($notification_stmt){
        if(is_manager_user()){
            mysqli_stmt_bind_param($notification_stmt, 'iiis', $notification_user_id, $notification_company_id, $notification_user_id, $notification_user_name);
        }else{
            mysqli_stmt_bind_param($notification_stmt, 'ii', $notification_user_id, $notification_company_id);
        }
        mysqli_stmt_execute($notification_stmt);
        $notification_result = mysqli_stmt_get_result($notification_stmt);
        while($notification_result && ($notification = mysqli_fetch_assoc($notification_result))){
            $followup_notifications[] = $notification;
        }
        mysqli_stmt_close($notification_stmt);
    }
}

// New sales invoices, E-shop orders and purchases (unread by this person).
$activity_notification_count = 0;
$activity_notifications = [];
if(isset($conn) && $conn instanceof mysqli && !is_super_admin_user()){
    require_once __DIR__ . '/activity_notification_helper.php';
    try{
        [$activity_notification_count, $activity_notifications] = activity_notifications_unread($conn, (int)($_SESSION['user_id'] ?? 0), 10);
    }catch(Throwable $e){
        $activity_notification_count = 0;
        $activity_notifications = [];
    }
}
$navbar_notification_total = count($followup_notifications) + count($stock_receive_notifications) + count($damaged_return_notifications) + $activity_notification_count;

$avatar = app_path('uploads/avatars/you2biz.png');

if (
    !empty($avatar_file) &&
    file_exists(
        dirname(__DIR__) .
        '/uploads/avatars/' .
        $avatar_file
    )
) {

    $avatar =
        app_path('uploads/avatars/') .
        $avatar_file;
}

?>

<style>
    .navbar-followup-dropdown { width: 320px; max-width: calc(100vw - 24px); padding: 0; border: 0; border-radius: 10px; overflow: hidden; box-shadow: 0 10px 28px rgba(18, 38, 63, .18); }
    .navbar-followup-heading { display: flex; align-items: center; justify-content: space-between; padding: 12px 16px; background: #f8fafc; color: #26364a; font-weight: 600; }
    .navbar-followup-heading .badge { font-size: 11px; }
    .lead-followup-item { display: flex !important; align-items: flex-start; gap: 11px; padding: 14px 16px !important; white-space: normal; transition: background-color .15s ease; }
    .lead-followup-item:hover { background: #f1f7ff; }
    .lead-followup-icon { width: 34px; height: 34px; min-width: 34px; display: inline-flex; align-items: center; justify-content: center; border-radius: 50%; color: #fff; background: #1683ff; }
    .lead-followup-content { min-width: 0; flex: 1; }
    .lead-followup-title { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: #1f2d3d; font-weight: 600; }
    .lead-followup-meta { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: #6c7a89; font-size: 12px; margin-top: 3px; }
    .lead-followup-due { display: block; color: #d97706; font-size: 12px; font-weight: 600; margin-top: 5px; }
</style>

<?php // Offline version: the license runs out within 15 days — a reminder bar (offline_license_helper.php). ?>
<?php $navbar_license = $GLOBALS['you2biz_license_state'] ?? null; if (is_array($navbar_license) && !empty($navbar_license['ok']) && (int)$navbar_license['days_left'] <= 15) { ?>
<div class="alert alert-warning text-center mb-0 py-1 rounded-0" role="status"><i class="fas fa-key mr-1"></i>The license ends on <strong><?= htmlspecialchars(date('d-m-Y', strtotime($navbar_license['expiry']))); ?></strong> (<?= (int)$navbar_license['days_left']; ?> day<?= (int)$navbar_license['days_left'] === 1 ? '' : 's'; ?> left). Get a new key: Admin → License.</div>
<?php } ?>
<?php // Admin → Login as a staff member (staff_login_helper.php): back to the admin with one click. ?>
<?php if(!empty($_SESSION['staff_login']) && !empty($_SESSION['staff_login_backup'])){ ?>
<div class="admin-access-banner staff-login-banner" role="status">
    <i class="fas fa-user-tie mr-2"></i>Admin access: you are working as staff <strong><?= htmlspecialchars((string)$_SESSION['staff_login']['name']); ?></strong>.
    <a href="<?= htmlspecialchars(app_path('user_management/end_staff_login.php')); ?>" class="btn btn-sm btn-dark ml-2"><i class="fas fa-sign-out-alt mr-1"></i>Return to Admin</a>
</div>
<style>.staff-login-banner{position:fixed;left:0;right:0;bottom:0;z-index:1060;background:#17a2b8;color:#fff;font-size:.9rem;padding:6px 12px;text-align:center;box-shadow:0 -2px 8px rgba(0,0,0,.15)}body{padding-bottom:46px}@media print{.staff-login-banner{display:none}}</style>
<?php } ?>
<?php // Live Support shows its own bar (assets/js/live_support.js) instead of this one. ?>
<?php if(!empty($_SESSION['admin_access']) && !empty($_SESSION['super_admin_backup']) && empty($_SESSION['admin_access']['live_support'])){ ?>
<div class="admin-access-banner" role="status">
    <i class="fas fa-user-shield mr-2"></i>Super Admin access: you are working as <strong><?= htmlspecialchars((string)$_SESSION['admin_access']['company_name']); ?></strong>.
    <a href="<?= htmlspecialchars(app_path('super_admin/end_admin_access.php')); ?>" class="btn btn-sm btn-dark ml-2"><i class="fas fa-sign-out-alt mr-1"></i>Return to Super Admin</a>
</div>
<style>.admin-access-banner{position:fixed;left:0;right:0;bottom:0;z-index:1060;background:#ffc107;color:#212529;font-size:.9rem;padding:6px 12px;text-align:center;box-shadow:0 -2px 8px rgba(0,0,0,.15)}body{padding-bottom:46px}@media print{.admin-access-banner{display:none}}</style>
<?php } ?>
<nav class="main-header navbar navbar-expand navbar-white navbar-light">

    <ul class="navbar-nav">

        <li class="nav-item">

            <a class="nav-link"
               data-widget="pushmenu"
               href="#"
               role="button">

                <i class="fas fa-bars"></i>

            </a>

        </li>

    </ul>

    <ul class="navbar-nav ml-auto">

        <?php
        // Clock (left of the branch selector and the bell): 09:20 PM || 13 Nov 2026 || শুক্রবার, ২৮ কার্তিক ১৪৩৩
        require_once __DIR__ . '/bangla_date_helper.php';
        $navbar_now = new DateTimeImmutable('now');
        ?>
        <li class="nav-item d-none d-sm-flex align-items-center mr-2 navbar-clock" data-tz="<?= htmlspecialchars(date_default_timezone_get()); ?>" data-server-ms="<?= (int)round(microtime(true) * 1000); ?>">
            <span data-clock-time><?= $navbar_now->format('h:i A'); ?></span>
            <span class="navbar-clock-sep d-none d-lg-inline">||</span>
            <span class="d-none d-lg-inline" data-clock-date><?= $navbar_now->format('d M Y'); ?></span>
            <span class="navbar-clock-sep d-none d-lg-inline">||</span>
            <span class="d-none d-lg-inline navbar-clock-bn" data-clock-bn><?= htmlspecialchars(bangla_date_text($navbar_now)); ?></span>
        </li>
        <style>
            .navbar-clock{white-space:nowrap;font-size:.875rem;font-weight:600;color:#495057;font-variant-numeric:tabular-nums}
            .navbar-clock-sep{color:#adb5bd;margin:0 .45rem;font-weight:400}
            .navbar-clock-bn{font-weight:500}
            @media print{.navbar-clock{display:none!important}}
        </style>
        <script>
        (function () {
            var el = document.querySelector('.navbar-clock');
            if (!el || !window.Intl) return;
            var tz = el.getAttribute('data-tz') || 'Asia/Dhaka';
            // The server clock is the source: a wrong clock on the user's computer must not change the date.
            var offset = (+el.getAttribute('data-server-ms') || Date.now()) - Date.now();
            var digits = '০১২৩৪৫৬৭৮৯';
            var bn = function (v) { return String(v).replace(/[0-9]/g, function (d) { return digits[d]; }); };
            var days = ['রবিবার', 'সোমবার', 'মঙ্গলবার', 'বুধবার', 'বৃহস্পতিবার', 'শুক্রবার', 'শনিবার'];
            var months = ['বৈশাখ', 'জ্যৈষ্ঠ', 'আষাঢ়', 'শ্রাবণ', 'ভাদ্র', 'আশ্বিন', 'কার্তিক', 'অগ্রহায়ণ', 'পৌষ', 'মাঘ', 'ফাল্গুন', 'চৈত্র'];
            var shortMonths = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            var fmt;
            try {
                fmt = new Intl.DateTimeFormat('en-US', {timeZone: tz, year: 'numeric', month: 'numeric', day: 'numeric', hour: 'numeric', minute: 'numeric', hour12: false});
            } catch (e) { return; }
            var pad = function (n) { return (n < 10 ? '0' : '') + n; };
            // Same rules as includes/bangla_date_helper.php (Bangladesh, revised 2019).
            var bangla = function (y, m, d) {
                var startYear = (m > 4 || (m === 4 && d >= 14)) ? y : y - 1;
                var offset = Math.round((Date.UTC(y, m - 1, d) - Date.UTC(startYear, 3, 14)) / 86400000);
                var next = startYear + 1;
                var leap = (next % 4 === 0 && next % 100 !== 0) || next % 400 === 0;
                var lengths = [31, 31, 31, 31, 31, 31, 30, 30, 30, 30, leap ? 30 : 29, 30];
                var i = 0;
                while (i < 11 && offset >= lengths[i]) { offset -= lengths[i]; i++; }
                return bn(offset + 1) + ' ' + months[i] + ' ' + bn(startYear - 593);
            };
            var tick = function () {
                var p = {};
                fmt.formatToParts(new Date(Date.now() + offset)).forEach(function (x) { p[x.type] = x.value; });
                var y = +p.year, m = +p.month, d = +p.day, h = +p.hour % 24, min = +p.minute;
                var weekday = new Date(Date.UTC(y, m - 1, d)).getUTCDay();
                el.querySelector('[data-clock-time]').textContent = pad(h % 12 || 12) + ':' + pad(min) + ' ' + (h < 12 ? 'AM' : 'PM');
                el.querySelector('[data-clock-date]').textContent = pad(d) + ' ' + shortMonths[m - 1] + ' ' + y;
                el.querySelector('[data-clock-bn]').textContent = days[weekday] + ', ' + bangla(y, m, d);
            };
            tick();
            setInterval(tick, 15000);
        })();
        </script>

        <?php if($navbar_branches){ ?>
        <li class="nav-item d-flex align-items-center mr-2">
            <form method="post" action="<?= htmlspecialchars(app_path('branch_context.php')); ?>" class="form-inline">
                <input type="hidden" name="return_to" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? app_path('dashboard.php')); ?>">
                <select name="branch_id" class="form-control form-control-sm" onchange="this.form.submit()" title="View branch">
                    <option value="0" <?= $navbar_selected_branch === 0 ? 'selected' : ''; ?>>All Branches</option>
                    <?php foreach($navbar_branches as $branch){ ?>
                        <option value="<?= (int)$branch['id']; ?>" <?= $navbar_selected_branch === (int)$branch['id'] ? 'selected' : ''; ?>><?= htmlspecialchars($branch['branch_name'] . (!empty($branch['branch_code']) ? ' [' . $branch['branch_code'] . ']' : '')); ?></option>
                    <?php } ?>
                </select>
            </form>
        </li>
        <?php }elseif(is_manager_user() && isset($conn)){ ?>
        <?php // Staff: their own office, fixed (shown like the selector, but locked). ?>
        <li class="nav-item d-flex align-items-center mr-2">
            <select class="form-control form-control-sm" disabled title="Your office is fixed by your staff access" aria-label="Your office">
                <option selected><?= htmlspecialchars(current_branch_label($conn)); ?></option>
            </select>
            <i class="fas fa-lock text-muted ml-1" title="Your office is fixed by your staff access"></i>
        </li>
        <?php } ?>

        <li class="nav-item dropdown">
            <a class="nav-link position-relative" data-toggle="dropdown" href="#" title="Notifications" aria-label="Notifications">
                <i class="far fa-bell"></i>
                <?php if($navbar_notification_total > 0){ ?>
                    <span class="badge badge-danger navbar-badge"><?= $navbar_notification_total; ?></span>
                <?php } ?>
            </a>
            <div class="dropdown-menu dropdown-menu-right navbar-followup-dropdown">
                <div class="navbar-followup-heading">
                    <span><i class="far fa-bell mr-2"></i>Notifications</span>
                    <span class="badge badge-primary badge-pill"><?= $navbar_notification_total; ?></span>
                </div>
                <?php if($activity_notifications){ ?>
                    <?php foreach($activity_notifications as $notification){ $is_purchase = $notification['type'] === 'purchase'; $is_stock_request = $notification['type'] === 'stock_request'; ?>
                        <a href="<?= htmlspecialchars(app_path('notifications/read.php?id=' . (int)$notification['id'])); ?>" class="dropdown-item lead-followup-item">
                            <span class="lead-followup-icon <?= $is_stock_request ? 'bg-warning' : ($is_purchase ? 'bg-info' : 'bg-primary'); ?>"><i class="fas <?= $is_stock_request ? 'fa-hand-holding-medical' : ($is_purchase ? 'fa-shopping-basket' : 'fa-file-invoice'); ?>"></i></span>
                            <span class="lead-followup-content"><span class="lead-followup-title"><?= htmlspecialchars($notification['title']); ?></span><span class="lead-followup-meta"><?= htmlspecialchars($notification['meta']); ?><?= trim((string)$notification['created_by_name']) !== '' ? ' · ' . htmlspecialchars($notification['created_by_name']) : ''; ?></span><span class="lead-followup-due"><?= htmlspecialchars(app_date($notification['created_at'])); ?> <?= htmlspecialchars(date('h:i A', strtotime($notification['created_at']))); ?></span></span>
                        </a>
                    <?php } ?>
                    <a href="<?= htmlspecialchars(app_path('notifications/read.php?all=1')); ?>" class="dropdown-item text-center small text-primary"><?= $activity_notification_count > count($activity_notifications) ? 'Showing latest ' . count($activity_notifications) . ' of ' . (int)$activity_notification_count . ' · ' : ''; ?>Mark all as read</a>
                <?php } ?>
                <?php if($damaged_return_notifications){ ?>
                    <?php foreach($damaged_return_notifications as $notification){ ?>
                        <a href="<?= htmlspecialchars(app_path('warehouse/damaged_returns.php?return_id=' . (int)$notification['id'] . '#damage-return-' . (int)$notification['id'])); ?>" class="dropdown-item lead-followup-item">
                            <span class="lead-followup-icon bg-danger"><i class="fas fa-exclamation-triangle"></i></span>
                            <span class="lead-followup-content"><span class="lead-followup-title"><?= htmlspecialchars($notification['product_name']); ?><?= $notification['variant_name'] !== '' ? ' · ' . htmlspecialchars($notification['variant_name']) : ''; ?> · <?= number_format((float)$notification['quantity'], 0); ?> pcs</span><span class="lead-followup-meta">Damaged return request · <?= htmlspecialchars($notification['is_head_office'] ? 'Head Office' : $notification['branch_name']); ?></span><span class="lead-followup-due">Date: <?= htmlspecialchars(app_date($notification['created_at'])); ?></span></span>
                        </a>
                    <?php } ?>
                <?php } ?>
                <?php if($stock_receive_notifications){ ?>
                    <?php foreach($stock_receive_notifications as $notification){ ?>
                        <a href="<?= htmlspecialchars(app_path((!empty($notification['warehouse']) ? 'warehouse' : 'sales') . '/receive_stock.php?distribution_id=' . (int)$notification['id'] . '#receive-request-' . (int)$notification['id'])); ?>" class="dropdown-item lead-followup-item">
                            <span class="lead-followup-icon bg-success"><i class="fas fa-truck-loading"></i></span>
                            <span class="lead-followup-content"><span class="lead-followup-title"><?= !empty($notification['warehouse']) ? '[Warehouse] ' : ''; ?><?= htmlspecialchars($notification['product_name']); ?><?= trim((string)($notification['sku'] ?? '')) !== '' ? ' [Code: ' . htmlspecialchars($notification['sku']) . ']' : ''; ?> · <?= number_format((float)$notification['quantity'], 0); ?> pcs</span><span class="lead-followup-meta">Stock receive request<?= (int)$notification['request_count'] > 1 ? ' · ' . (int)$notification['request_count'] . ' items' : ' · ' . htmlspecialchars($notification['reference_no']); ?></span><span class="lead-followup-due">Date: <?= htmlspecialchars(app_date($notification['created_at'])); ?></span></span>
                        </a>
                    <?php } ?>
                <?php } ?>
                <?php if($followup_notifications){ ?>
                    <?php foreach($followup_notifications as $notification){ ?>
                        <a href="<?= htmlspecialchars(app_path('lead_management/read_followup_notification.php?id=' . (int)$notification['id'])); ?>" class="dropdown-item lead-followup-item">
                            <span class="lead-followup-icon"><i class="fas fa-calendar-day"></i></span>
                            <span class="lead-followup-content">
                                <span class="lead-followup-title" title="<?= htmlspecialchars($notification['name']); ?>"><?= htmlspecialchars(lead_code_from_id((int)$notification['id'])); ?> · <?= htmlspecialchars($notification['name']); ?></span>
                                <span class="lead-followup-meta">
                                    <?= htmlspecialchars(lead_management_title($notification['status'])); ?>
                                    <?php if(is_admin_user() && trim((string)$notification['created_by_name']) !== ''){ ?> · Ref. <?= htmlspecialchars($notification['created_by_name']); ?><?php } ?>
                                </span>
                                <span class="lead-followup-due">Follow-up due today</span>
                            </span>
                        </a>
                    <?php } ?>
                <?php }elseif(!$stock_receive_notifications && !$damaged_return_notifications && !$activity_notifications){ ?>
                    <span class="dropdown-item text-muted py-3"><i class="far fa-bell-slash mr-2"></i>No notifications.</span>
                <?php } ?>
            </div>
        </li>

        <li class="nav-item dropdown">

            <a class="nav-link d-flex align-items-center"
               data-toggle="dropdown"
               href="#">

                <img
                    src="<?= $avatar; ?>"
                    alt="Avatar"
                    class="img-circle elevation-2"
                    style="
                        width:35px;
                        height:35px;
                        object-fit:cover;
                        margin-right:8px;
                    ">

                <span>

                    <?= htmlspecialchars($_SESSION['login_name'] ?? $_SESSION['user_name']); ?>

                </span>

                <?php if ($has_active_subscription) { ?>
                    <i class="fas fa-check-circle text-primary ml-1"
                       title="Verified subscription"
                       aria-label="Verified subscription"></i>
                <?php } ?>

                <i class="fas fa-caret-down ml-2"></i>

            </a>

            <div class="dropdown-menu dropdown-menu-lg dropdown-menu-right">

                <?php
                // Company group: the same switch list as the company name in the sidebar
                // (handy on phones, where the sidebar is hidden).
                require_once __DIR__ . '/company_group_helper.php';
                $navbar_company_group = (isset($conn) && $conn instanceof mysqli) ? company_group_switch_targets($conn) : null;
                if ($navbar_company_group) { ?>
                    <div class="dropdown-header text-left">Switch company</div>
                    <div class="px-2"><?= company_group_menu_items($conn, $navbar_company_group, 'company-switch-nav-item'); ?></div>
                <?php } ?>

                <div class="dropdown-divider"></div>

                <a href="<?= htmlspecialchars(app_path('profile/index.php')); ?>"
                   class="dropdown-item">

                    <i class="fas fa-user mr-2"></i>

                    My Profile

                </a>

                <?php if ($navbar_staff_id > 0) { ?>
                    <div class="dropdown-divider"></div>

                    <a href="<?= htmlspecialchars(app_path('staff/profile.php')); ?>"
                       class="dropdown-item">

                        <i class="fas fa-history mr-2"></i>

                        My History

                    </a>
                <?php } ?>

                <div class="dropdown-divider"></div>

                <a href="<?= htmlspecialchars(app_path('profile/change_password.php')); ?>"
                   class="dropdown-item">

                    <i class="fas fa-key mr-2"></i>

                    Change Password

                </a>

                <div class="dropdown-divider"></div>

                <a href="<?= htmlspecialchars(app_path('logout.php')); ?>"
                   class="dropdown-item text-danger">

                    <i class="fas fa-sign-out-alt mr-2"></i>

                    Logout

                </a>

            </div>

        </li>

    </ul>

</nav>
