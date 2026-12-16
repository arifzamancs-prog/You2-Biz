<?php

require_once __DIR__ . '/staff_helper.php';
require_once __DIR__ . '/manager_access_helper.php';
require_once __DIR__ . '/branch_helper.php';

function ensure_staff_attendance_tables($conn)
{
    // Runs on every login and attendance page: the checks are needed once per session only.
    require_once __DIR__ . '/schema_cache_helper.php';
    if (!schema_once('staff_attendance_tables')) {
        return;
    }
    ensure_staff_table($conn);
    ensure_manager_access_columns($conn);

    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS staff_attendance_settings (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        office_start_time TIME NOT NULL DEFAULT '10:00:00',
        late_after_time TIME NOT NULL DEFAULT '10:15:00',
        absent_after_time TIME NOT NULL DEFAULT '12:00:00',
        late_days_for_salary_cut INT NOT NULL DEFAULT 3,
        salary_cut_type ENUM('none','fixed','percentage') NOT NULL DEFAULT 'none',
        salary_cut_value DECIMAL(12,2) NOT NULL DEFAULT 0,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_attendance_settings_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $settings_branch_column = mysqli_query($conn, "SHOW COLUMNS FROM staff_attendance_settings LIKE 'branch_id'");
    if (!$settings_branch_column || mysqli_num_rows($settings_branch_column) === 0) {
        mysqli_query($conn, "ALTER TABLE staff_attendance_settings ADD COLUMN branch_id BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER user_id");
    }
    $settings_default_key = mysqli_query($conn, "SHOW INDEX FROM staff_attendance_settings WHERE Key_name='uniq_attendance_settings_user'");
    if ($settings_default_key && mysqli_num_rows($settings_default_key) > 0) {
        mysqli_query($conn, "ALTER TABLE staff_attendance_settings DROP INDEX uniq_attendance_settings_user");
    }
    $settings_branch_key = mysqli_query($conn, "SHOW INDEX FROM staff_attendance_settings WHERE Key_name='uniq_attendance_settings_branch'");
    if (!$settings_branch_key || mysqli_num_rows($settings_branch_key) === 0) {
        mysqli_query($conn, "ALTER TABLE staff_attendance_settings ADD UNIQUE KEY uniq_attendance_settings_branch (user_id, branch_id)");
    }

    $absent_time_column = mysqli_query($conn, "SHOW COLUMNS FROM staff_attendance_settings LIKE 'absent_after_time'");
    if (!$absent_time_column || mysqli_num_rows($absent_time_column) === 0) {
        mysqli_query($conn, "ALTER TABLE staff_attendance_settings ADD COLUMN absent_after_time TIME NOT NULL DEFAULT '12:00:00' AFTER late_after_time");
    }

    $weekly_closed_days_column = mysqli_query($conn, "SHOW COLUMNS FROM staff_attendance_settings LIKE 'weekly_closed_days'");
    if (!$weekly_closed_days_column || mysqli_num_rows($weekly_closed_days_column) === 0) {
        mysqli_query($conn, "ALTER TABLE staff_attendance_settings ADD COLUMN weekly_closed_days VARCHAR(20) NOT NULL DEFAULT '' AFTER absent_after_time");
    }

    // Upgrade only the former application defaults; custom attendance times stay unchanged.
    mysqli_query($conn, "UPDATE staff_attendance_settings
        SET office_start_time='10:00:00', late_after_time='10:15:00', absent_after_time='12:00:00'
        WHERE office_start_time='09:00:00' AND late_after_time='09:15:00' AND absent_after_time='18:00:00'");

    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS staff_office_closed_days (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        closed_date DATE NOT NULL,
        title VARCHAR(150) NOT NULL DEFAULT 'Office Closed',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_office_closed_day (user_id, closed_date),
        INDEX idx_closed_day_user_date (user_id, closed_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $closed_day_branch_column = mysqli_query($conn, "SHOW COLUMNS FROM staff_office_closed_days LIKE 'branch_id'");
    if (!$closed_day_branch_column || mysqli_num_rows($closed_day_branch_column) === 0) {
        mysqli_query($conn, "ALTER TABLE staff_office_closed_days ADD COLUMN branch_id BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER user_id");
    }
    $closed_day_default_key = mysqli_query($conn, "SHOW INDEX FROM staff_office_closed_days WHERE Key_name='uniq_office_closed_day'");
    if ($closed_day_default_key && mysqli_num_rows($closed_day_default_key) > 0) {
        mysqli_query($conn, "ALTER TABLE staff_office_closed_days DROP INDEX uniq_office_closed_day");
    }
    $closed_day_branch_key = mysqli_query($conn, "SHOW INDEX FROM staff_office_closed_days WHERE Key_name='uniq_office_closed_day_branch'");
    if (!$closed_day_branch_key || mysqli_num_rows($closed_day_branch_key) === 0) {
        mysqli_query($conn, "ALTER TABLE staff_office_closed_days ADD UNIQUE KEY uniq_office_closed_day_branch (user_id, branch_id, closed_date)");
    }

    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS staff_attendance_logs (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        staff_id BIGINT UNSIGNED NOT NULL,
        login_user_id BIGINT UNSIGNED NOT NULL,
        attendance_date DATE NOT NULL,
        login_at DATETIME NOT NULL,
        login_ip VARCHAR(45) NULL,
        login_device ENUM('desktop','mobile') NOT NULL DEFAULT 'desktop',
        attendance_status ENUM('present','late','absent','out_of_office','closed_day','casual_leave','medical_leave') NOT NULL DEFAULT 'present',
        is_auto_absent TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_staff_attendance_day (user_id, staff_id, attendance_date),
        INDEX idx_attendance_user_date (user_id, attendance_date),
        INDEX idx_attendance_staff_date (staff_id, attendance_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $attendance_status_column = mysqli_query($conn, "SHOW COLUMNS FROM staff_attendance_logs LIKE 'attendance_status'");
    if ($attendance_status_column && ($attendance_status_info = mysqli_fetch_assoc($attendance_status_column))
        && stripos($attendance_status_info['Type'], "'out_of_office'") === false) {
        mysqli_query($conn, "ALTER TABLE staff_attendance_logs MODIFY attendance_status ENUM('present','late','absent','out_of_office','closed_day','casual_leave','medical_leave') NOT NULL DEFAULT 'present'");
    }
    $auto_absent_column = mysqli_query($conn, "SHOW COLUMNS FROM staff_attendance_logs LIKE 'is_auto_absent'");
    if (!$auto_absent_column || mysqli_num_rows($auto_absent_column) === 0) {
        mysqli_query($conn, "ALTER TABLE staff_attendance_logs ADD COLUMN is_auto_absent TINYINT(1) NOT NULL DEFAULT 0 AFTER attendance_status");
    }
    $login_device_column = mysqli_query($conn, "SHOW COLUMNS FROM staff_attendance_logs LIKE 'login_device'");
    if ($login_device_column && ($login_device_info = mysqli_fetch_assoc($login_device_column))
        && stripos($login_device_info['Type'], "'leave_application'") === false) {
        mysqli_query($conn, "ALTER TABLE staff_attendance_logs MODIFY login_device ENUM('desktop','mobile','leave_application') NOT NULL DEFAULT 'desktop'");
    }

    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS staff_leave_applications (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        staff_id BIGINT UNSIGNED NOT NULL,
        login_user_id BIGINT UNSIGNED NOT NULL,
        application_date DATE NOT NULL,
        leave_type ENUM('late','absent','casual_leave','medical_leave') NOT NULL,
        photo_path VARCHAR(255) NULL,
        status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
        reviewed_by BIGINT UNSIGNED NULL,
        reviewed_at DATETIME NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_leave_user_status (user_id, status),
        INDEX idx_leave_staff_date (staff_id, application_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Mark existing approved leave records as non-login attendance too, so their
    // time is consistently displayed as Not Applicable.
    mysqli_query($conn, "UPDATE staff_attendance_logs a INNER JOIN staff_leave_applications la ON la.user_id=a.user_id AND la.staff_id=a.staff_id AND la.application_date=a.attendance_date AND la.status='approved' SET a.login_ip='', a.login_device='leave_application'");

    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS staff_monthly_salaries (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        staff_id BIGINT UNSIGNED NOT NULL,
        salary_year SMALLINT UNSIGNED NOT NULL,
        salary_month TINYINT UNSIGNED NOT NULL,
        assigned_salary DECIMAL(12,2) NOT NULL DEFAULT 0,
        salary_start_date DATE NULL,
        payable_days INT UNSIGNED NOT NULL DEFAULT 0,
        prorated_salary DECIMAL(12,2) NOT NULL DEFAULT 0,
        late_days INT NOT NULL DEFAULT 0,
        absent_days INT NOT NULL DEFAULT 0,
        casual_leave_days INT NOT NULL DEFAULT 0,
        medical_leave_days INT NOT NULL DEFAULT 0,
        salary_cut_days INT NOT NULL DEFAULT 0,
        salary_cut_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        generated_salary DECIMAL(12,2) NOT NULL DEFAULT 0,
        payment_status ENUM('pending','paid') NOT NULL DEFAULT 'pending',
        paid_ledger_id BIGINT UNSIGNED NULL,
        paid_wallet_id BIGINT UNSIGNED NULL,
        paid_at DATETIME NULL,
        paid_by BIGINT UNSIGNED NULL,
        generated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_staff_monthly_salary (user_id, staff_id, salary_year, salary_month),
        INDEX idx_salary_user_month (user_id, salary_year, salary_month)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $salary_payment_columns = [
        'salary_start_date' => "ALTER TABLE staff_monthly_salaries ADD COLUMN salary_start_date DATE NULL AFTER assigned_salary",
        'payable_days' => "ALTER TABLE staff_monthly_salaries ADD COLUMN payable_days INT UNSIGNED NOT NULL DEFAULT 0 AFTER salary_start_date",
        'prorated_salary' => "ALTER TABLE staff_monthly_salaries ADD COLUMN prorated_salary DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER payable_days",
        'payment_status' => "ALTER TABLE staff_monthly_salaries ADD COLUMN payment_status ENUM('pending','paid') NOT NULL DEFAULT 'pending' AFTER generated_salary",
        'paid_ledger_id' => "ALTER TABLE staff_monthly_salaries ADD COLUMN paid_ledger_id BIGINT UNSIGNED NULL AFTER payment_status",
        'paid_wallet_id' => "ALTER TABLE staff_monthly_salaries ADD COLUMN paid_wallet_id BIGINT UNSIGNED NULL AFTER paid_ledger_id",
        'paid_at' => "ALTER TABLE staff_monthly_salaries ADD COLUMN paid_at DATETIME NULL AFTER paid_wallet_id",
        'paid_by' => "ALTER TABLE staff_monthly_salaries ADD COLUMN paid_by BIGINT UNSIGNED NULL AFTER paid_at",
    ];
    foreach ($salary_payment_columns as $column => $alter_sql) {
        $column_result = mysqli_query($conn, "SHOW COLUMNS FROM staff_monthly_salaries LIKE '" . $column . "'");
        if (!$column_result || mysqli_num_rows($column_result) === 0) {
            mysqli_query($conn, $alter_sql);
        }
    }

    mysqli_query($conn, "INSERT IGNORE INTO staff_attendance_settings (user_id) SELECT id FROM users WHERE role='admin'");
}

function staff_attendance_settings($conn, $user_id, $branch_id = 0)
{
    ensure_staff_attendance_tables($conn);
    $user_id = (int)$user_id;
    $branch_id = max(0, (int)$branch_id);
    if ($branch_id > 0 && !company_multi_branch_enabled($conn, $user_id)) {
        $branch_id = 0;
    }
    $stmt = mysqli_prepare($conn, 'SELECT * FROM staff_attendance_settings WHERE user_id=? AND branch_id=? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 'ii', $user_id, $branch_id);
    mysqli_stmt_execute($stmt);
    $settings = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    if(!$settings && $branch_id > 0){
        return staff_attendance_settings($conn, $user_id, 0);
    }

    if(!$settings){
        $insert = mysqli_prepare($conn, 'INSERT IGNORE INTO staff_attendance_settings (user_id, branch_id) VALUES (?, 0)');
        mysqli_stmt_bind_param($insert, 'i', $user_id);
        mysqli_stmt_execute($insert);
        return staff_attendance_settings($conn, $user_id, 0);
    }

    return $settings;
}

function staff_attendance_is_weekly_closed_day($settings, $date)
{
    $closed_days = array_filter(array_map('trim', explode(',', (string)($settings['weekly_closed_days'] ?? ''))), 'strlen');
    return in_array((string)(int)date('w', strtotime($date)), $closed_days, true);
}

function staff_attendance_is_mobile_request()
{
    $agent = strtolower((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
    return (bool)preg_match('/android|iphone|ipad|ipod|mobile|opera mini|iemobile|blackberry/', $agent);
}

function staff_attendance_client_ip()
{
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    return substr($ip, 0, 45);
}

function staff_attendance_auto_mark_absent($conn, $company_user_id)
{
    $company_user_id = (int)$company_user_id;
    if ($company_user_id <= 0) return 0;

    ensure_staff_attendance_tables($conn);
    $settings = staff_attendance_settings($conn, $company_user_id);
    if (date('H:i:s') <= '20:00:00') return 0;

    $today = date('Y-m-d');
    if (staff_attendance_is_weekly_closed_day($settings, $today)) return 0;
    $closed_stmt = mysqli_prepare($conn, 'SELECT id FROM staff_office_closed_days WHERE user_id=? AND closed_date=? LIMIT 1');
    mysqli_stmt_bind_param($closed_stmt, 'is', $company_user_id, $today);
    mysqli_stmt_execute($closed_stmt);
    if (mysqli_num_rows(mysqli_stmt_get_result($closed_stmt)) > 0) return 0;

    // Only staff who have been granted a manager login access are enrolled in attendance.
    $staff_stmt = mysqli_prepare($conn, "SELECT s.id AS staff_id, u.id AS login_user_id
        FROM staff s INNER JOIN users u ON u.staff_id=s.id AND u.owner_id=s.user_id AND u.role='manager'
        WHERE s.user_id=? AND s.status='active'");
    mysqli_stmt_bind_param($staff_stmt, 'i', $company_user_id);
    mysqli_stmt_execute($staff_stmt);
    $staffs = mysqli_stmt_get_result($staff_stmt);
    $insert = mysqli_prepare($conn, "INSERT IGNORE INTO staff_attendance_logs
        (user_id, staff_id, login_user_id, attendance_date, login_at, login_ip, login_device, attendance_status, is_auto_absent)
        VALUES (?, ?, ?, ?, NOW(), '', 'desktop', 'absent', 1)");
    $created = 0;
    while ($staff = mysqli_fetch_assoc($staffs)) {
        $staff_id = (int)$staff['staff_id'];
        $login_user_id = (int)$staff['login_user_id'];
        mysqli_stmt_bind_param($insert, 'iiis', $company_user_id, $staff_id, $login_user_id, $today);
        mysqli_stmt_execute($insert);
        $created += mysqli_stmt_affected_rows($insert) > 0 ? 1 : 0;
    }
    return $created;
}

function staff_attendance_record_login($conn, $login_user_id, $company_user_id)
{
    $login_user_id = (int)$login_user_id;
    $company_user_id = (int)$company_user_id;

    if($login_user_id <= 0 || $company_user_id <= 0 || staff_attendance_is_mobile_request()){
        return;
    }

    ensure_staff_attendance_tables($conn);
    $account_stmt = mysqli_prepare($conn, "SELECT u.staff_id
        FROM users u
        INNER JOIN staff s ON s.id=u.staff_id AND s.user_id=u.owner_id AND s.status='active'
        WHERE u.id=? AND u.owner_id=? AND u.role='manager'
        LIMIT 1");
    mysqli_stmt_bind_param($account_stmt, 'ii', $login_user_id, $company_user_id);
    mysqli_stmt_execute($account_stmt);
    $account = mysqli_fetch_assoc(mysqli_stmt_get_result($account_stmt));
    $staff_id = (int)($account['staff_id'] ?? 0);

    if($staff_id <= 0){
        return;
    }

    $settings = staff_attendance_settings($conn, $company_user_id);
    staff_attendance_auto_mark_absent($conn, $company_user_id);
    $today = date('Y-m-d');
    $closed_stmt = mysqli_prepare($conn, 'SELECT id FROM staff_office_closed_days WHERE user_id=? AND closed_date=? LIMIT 1');
    mysqli_stmt_bind_param($closed_stmt, 'is', $company_user_id, $today);
    mysqli_stmt_execute($closed_stmt);
    $is_closed = staff_attendance_is_weekly_closed_day($settings, $today)
        || mysqli_num_rows(mysqli_stmt_get_result($closed_stmt)) > 0;

    $now_time = date('H:i:s');
    $office_start_time = '08:00:00';
    $office_end_time = '20:00:00';
    $within_login_window = $now_time >= $office_start_time && $now_time < $office_end_time;
    $status = $is_closed
        ? 'closed_day'
        : ($within_login_window ? ($now_time > ($settings['late_after_time'] ?? '10:00:00') ? 'late' : 'present') : 'out_of_office');
    $ip = staff_attendance_client_ip();
    $device = 'desktop';

    // Attendance is a daily first check-in record, not a session log. A second
    // desktop login must never replace the original time/status (for example,
    // a 9 AM Present record becoming Late after an afternoon login).
    $stmt = mysqli_prepare($conn, "INSERT IGNORE INTO staff_attendance_logs
        (user_id, staff_id, login_user_id, attendance_date, login_at, login_ip, login_device, attendance_status, is_auto_absent)
        VALUES (?, ?, ?, ?, NOW(), ?, ?, ?, 0)");
    mysqli_stmt_bind_param($stmt, 'iiissss', $company_user_id, $staff_id, $login_user_id, $today, $ip, $device, $status);
    mysqli_stmt_execute($stmt);
}

function staff_attendance_monthly_salary_rows($conn, $user_id, $year, $month, $active_only = true, $include_not_started = false)
{
    ensure_staff_attendance_tables($conn);
    $user_id = (int)$user_id;
    $year = (int)$year;
    $month = (int)$month;
    $month_start = sprintf('%04d-%02d-01', $year, $month);
    $month_end = date('Y-m-t', strtotime($month_start));
    $settings = staff_attendance_settings($conn, $user_id);
    $days_in_month = (int)date('t', strtotime($month_start));

    $closed_days = [];
    $closed_stmt = mysqli_prepare($conn, 'SELECT closed_date FROM staff_office_closed_days WHERE user_id=? AND closed_date BETWEEN ? AND ?');
    mysqli_stmt_bind_param($closed_stmt, 'iss', $user_id, $month_start, $month_end);
    mysqli_stmt_execute($closed_stmt);
    $closed_result = mysqli_stmt_get_result($closed_stmt);
    while ($closed = mysqli_fetch_assoc($closed_result)) {
        $closed_days[$closed['closed_date']] = true;
    }

    $attendance = [];
    $attendance_stmt = mysqli_prepare($conn, 'SELECT staff_id, attendance_date, attendance_status FROM staff_attendance_logs WHERE user_id=? AND attendance_date BETWEEN ? AND ?');
    mysqli_stmt_bind_param($attendance_stmt, 'iss', $user_id, $month_start, $month_end);
    mysqli_stmt_execute($attendance_stmt);
    $attendance_result = mysqli_stmt_get_result($attendance_stmt);
    while ($log = mysqli_fetch_assoc($attendance_result)) {
        $attendance[(int)$log['staff_id']][$log['attendance_date']] = $log['attendance_status'];
    }

    // A salary begins only after the staff member's first recorded desktop login.
    // Earlier months therefore cannot receive a salary row for a newly enabled account.
    $first_login_dates = [];
    $first_login_stmt = mysqli_prepare($conn, 'SELECT staff_id, MIN(attendance_date) AS first_login_date FROM staff_attendance_logs WHERE user_id=? AND attendance_date<=? AND is_auto_absent=0 GROUP BY staff_id');
    mysqli_stmt_bind_param($first_login_stmt, 'is', $user_id, $month_end);
    mysqli_stmt_execute($first_login_stmt);
    $first_login_result = mysqli_stmt_get_result($first_login_stmt);
    while ($first_login = mysqli_fetch_assoc($first_login_result)) {
        $first_login_dates[(int)$first_login['staff_id']] = $first_login['first_login_date'];
    }

    $staff_sql = "SELECT s.id, s.name, s.staff_code, s.designation, s.branch_id, s.salary, s.created_at, COALESCE(NULLIF(b.branch_name,''), 'Head Office') AS branch_name FROM staff s LEFT JOIN branches b ON b.id=s.branch_id AND b.user_id=s.user_id WHERE s.user_id=?" . ($active_only ? " AND s.status='active'" : '') . ' ORDER BY s.name ASC';
    $staff_stmt = mysqli_prepare($conn, $staff_sql);
    mysqli_stmt_bind_param($staff_stmt, 'i', $user_id);
    mysqli_stmt_execute($staff_stmt);
    $staff_result = mysqli_stmt_get_result($staff_stmt);
    $rows = [];

    while ($staff = mysqli_fetch_assoc($staff_result)) {
        $staff_id = (int)$staff['id'];
        $first_login_date = $first_login_dates[$staff_id] ?? null;
        if (!$first_login_date) {
            if ($include_not_started) {
                $rows[] = [
                    'staff_id' => $staff_id, 'name' => $staff['name'], 'staff_code' => $staff['staff_code'], 'designation' => $staff['designation'], 'branch_name' => $staff['branch_name'],
                    'salary' => (float)$staff['salary'], 'salary_start_date' => null, 'payable_days' => 0,
                    'prorated_salary' => 0, 'late_days' => 0, 'absent_days' => 0,
                    'casual_leave_days' => 0, 'medical_leave_days' => 0,
                    'cut_days' => 0, 'cut_amount' => 0, 'generated_salary' => 0,
                ];
            }
            continue;
        }
        $salary_start_date = max($month_start, $first_login_date);
        if ($salary_start_date > $month_end) {
            continue;
        }
        $late_days = 0; $absent_days = 0; $casual_leave_days = 0; $medical_leave_days = 0;
        if ($salary_start_date <= $month_end) {
            $cursor = new DateTime($salary_start_date);
            $end = new DateTime($month_end);
            while ($cursor <= $end) {
                $day = $cursor->format('Y-m-d');
                if (empty($closed_days[$day]) && !staff_attendance_is_weekly_closed_day($settings, $day)) {
                    $status = $attendance[$staff_id][$day] ?? null;
                    if ($status === 'late') $late_days++;
                    elseif ($status === 'absent') $absent_days++;
                    elseif ($status === 'casual_leave') $casual_leave_days++;
                    elseif ($status === 'medical_leave') $medical_leave_days++;
                }
                $cursor->modify('+1 day');
            }
        }
        $late_cut_days = intdiv($late_days, max(1, (int)$settings['late_days_for_salary_cut']));
        $salary_cut_days = $late_cut_days + $absent_days;
        $assigned_salary = (float)$staff['salary'];
        $payable_days = (int)((new DateTime($salary_start_date))->diff(new DateTime($month_end))->days + 1);
        $prorated_salary = round(($assigned_salary / $days_in_month) * $payable_days, 2);
        $cut_amount = min($prorated_salary, round(($assigned_salary / $days_in_month) * $salary_cut_days, 2));
        $rows[] = [
            'staff_id' => $staff_id, 'name' => $staff['name'], 'staff_code' => $staff['staff_code'], 'designation' => $staff['designation'], 'branch_name' => $staff['branch_name'],
            'salary' => $assigned_salary, 'late_days' => $late_days, 'absent_days' => $absent_days,
            'casual_leave_days' => $casual_leave_days, 'medical_leave_days' => $medical_leave_days,
            'salary_start_date' => $salary_start_date, 'payable_days' => $payable_days,
            'prorated_salary' => $prorated_salary, 'cut_days' => $salary_cut_days, 'cut_amount' => $cut_amount,
            'generated_salary' => max(0, round($prorated_salary - $cut_amount, 2)),
        ];
    }
    return $rows;
}

// Keep a pending generated salary aligned with an authorised attendance edit.
// Paid rows are deliberately immutable: their wallet/ledger payment has already
// been posted and needs a separate finance adjustment, never a silent rewrite.
function staff_attendance_reconcile_monthly_salary($conn, $user_id, $staff_id, $attendance_date)
{
    $user_id=(int)$user_id; $staff_id=(int)$staff_id;
    if($user_id<=0 || $staff_id<=0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/',(string)$attendance_date)) return ['updated'=>false,'paid'=>false];
    $year=(int)substr($attendance_date,0,4); $month=(int)substr($attendance_date,5,2);
    $calculated=null;
    foreach(staff_attendance_monthly_salary_rows($conn,$user_id,$year,$month,false,true) as $row){ if((int)$row['staff_id']===$staff_id){ $calculated=$row; break; } }
    if(!$calculated) return ['updated'=>false,'paid'=>false];
    $check=mysqli_prepare($conn,'SELECT payment_status FROM staff_monthly_salaries WHERE user_id=? AND staff_id=? AND salary_year=? AND salary_month=? LIMIT 1');
    mysqli_stmt_bind_param($check,'iiii',$user_id,$staff_id,$year,$month); mysqli_stmt_execute($check); $existing=mysqli_fetch_assoc(mysqli_stmt_get_result($check));
    if(!$existing) return ['updated'=>false,'paid'=>false];
    if($existing['payment_status']==='paid') return ['updated'=>false,'paid'=>true];
    $update=mysqli_prepare($conn,'UPDATE staff_monthly_salaries SET assigned_salary=?,salary_start_date=?,payable_days=?,prorated_salary=?,late_days=?,absent_days=?,casual_leave_days=?,medical_leave_days=?,salary_cut_days=?,salary_cut_amount=?,generated_salary=? WHERE user_id=? AND staff_id=? AND salary_year=? AND salary_month=? AND payment_status=\'pending\'');
    $salary=(float)$calculated['salary']; $start=(string)$calculated['salary_start_date']; $payableDays=(int)$calculated['payable_days']; $prorated=(float)$calculated['prorated_salary'];
    $late=(int)$calculated['late_days']; $absent=(int)$calculated['absent_days']; $casual=(int)$calculated['casual_leave_days']; $medical=(int)$calculated['medical_leave_days']; $cutDays=(int)$calculated['cut_days']; $cutAmount=(float)$calculated['cut_amount']; $generated=(float)$calculated['generated_salary'];
    mysqli_stmt_bind_param($update,'dsidiiiiiddiiii',$salary,$start,$payableDays,$prorated,$late,$absent,$casual,$medical,$cutDays,$cutAmount,$generated,$user_id,$staff_id,$year,$month);
    mysqli_stmt_execute($update);
    return ['updated'=>mysqli_stmt_affected_rows($update)>0,'paid'=>false];
}

function staff_attendance_generate_monthly_salaries($conn, $user_id)
{
    if ((int)date('j') !== 1) return 0;
    $period = new DateTime('first day of last month');
    $year = (int)$period->format('Y');
    $month = (int)$period->format('n');
    $rows = staff_attendance_monthly_salary_rows($conn, $user_id, $year, $month, false);
    $created = 0;
    $stmt = mysqli_prepare($conn, 'INSERT IGNORE INTO staff_monthly_salaries (user_id, staff_id, salary_year, salary_month, assigned_salary, salary_start_date, payable_days, prorated_salary, late_days, absent_days, casual_leave_days, medical_leave_days, salary_cut_days, salary_cut_amount, generated_salary) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($rows as $row) {
        mysqli_stmt_bind_param($stmt, 'iiiidsidiiiiidd', $user_id, $row['staff_id'], $year, $month, $row['salary'], $row['salary_start_date'], $row['payable_days'], $row['prorated_salary'], $row['late_days'], $row['absent_days'], $row['casual_leave_days'], $row['medical_leave_days'], $row['cut_days'], $row['cut_amount'], $row['generated_salary']);
        mysqli_stmt_execute($stmt);
        $created += mysqli_stmt_affected_rows($stmt) > 0 ? 1 : 0;
    }
    return $created;
}
