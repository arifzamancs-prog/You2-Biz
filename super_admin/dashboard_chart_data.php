<?php
// Super Admin dashboard charts (below the cards): per day / week / month / year —
// companies signed up, the most companies online at once, the most companies with Bill Active up
// to then, companies a bill was collected from, and the bill amount collected. JSON for the charts
// on super_admin/index.php.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/online_presence_helper.php';

header('Content-Type: application/json; charset=utf-8');
if (!is_super_admin_user()) {
    http_response_code(403);
    echo json_encode(['ok' => false]);
    exit;
}

// The daily online peak is kept by the presence helper; make sure its table exists, and count now.
mysqli_query($conn, online_presence_peak_table_sql());
online_presence_record_peak($conn);

$range = in_array($_GET['range'] ?? '', ['daily', 'weekly', 'monthly', 'yearly'], true) ? $_GET['range'] : 'daily';
$today = new DateTimeImmutable('today');

// The periods: [label, start date, end date].
$periods = [];
if ($range === 'daily') {
    for ($i = 29; $i >= 0; $i--) { $d = $today->modify("-{$i} day"); $periods[] = [$d->format('d M'), $d->format('Y-m-d'), $d->format('Y-m-d')]; }
} elseif ($range === 'weekly') {
    $monday = $today->modify('monday this week');
    for ($i = 11; $i >= 0; $i--) { $s = $monday->modify("-{$i} week"); $e = $s->modify('+6 day'); $periods[] = [$s->format('d M'), $s->format('Y-m-d'), $e->format('Y-m-d')]; }
} elseif ($range === 'monthly') {
    $first = $today->modify('first day of this month');
    for ($i = 11; $i >= 0; $i--) { $s = $first->modify("-{$i} month"); $periods[] = [$s->format('M Y'), $s->format('Y-m-d'), $s->modify('last day of this month')->format('Y-m-d')]; }
} else {
    $year = (int)$today->format('Y');
    for ($y = $year - 4; $y <= $year; $y++) $periods[] = [(string)$y, "{$y}-01-01", "{$y}-12-31"];
}
$from = $periods[0][1];
$to = $periods[count($periods) - 1][2];

// Which period a date falls in.
$period_of = static function ($date) use ($periods) {
    foreach ($periods as $i => $p) if ($date >= $p[1] && $date <= $p[2]) return $i;
    return -1;
};
$zero = array_fill(0, count($periods), 0);
$new = $zero; $login = $zero; $active = $zero; $bill_active = $zero; $paid_from = $zero; $amount = $zero;
$f = mysqli_real_escape_string($conn, $from);
$t = mysqli_real_escape_string($conn, $to);

// New companies.
$result = mysqli_query($conn, "SELECT DATE(created_at) d, COUNT(*) n FROM users WHERE role='admin' AND created_at >= '{$f}' AND created_at < DATE_ADD('{$t}', INTERVAL 1 DAY) GROUP BY DATE(created_at)");
while ($result && ($row = mysqli_fetch_assoc($result))) { $i = $period_of($row['d']); if ($i >= 0) $new[$i] += (int)$row['n']; }

// Login: companies that logged in / used the software in the period (each company once), from
// the daily activity kept by the presence helper; today also counts the companies whose last
// login or activity is today, as the Login today card does.
online_presence_schema($conn);
$login_sets = array_fill(0, count($periods), []);
$result = mysqli_query($conn, "SELECT company_id c, activity_date d FROM company_daily_activity WHERE activity_date BETWEEN '{$f}' AND '{$t}'");
while ($result && ($row = mysqli_fetch_assoc($result))) { $i = $period_of($row['d']); if ($i >= 0) $login_sets[$i][(int)$row['c']] = true; }
$today_i = $period_of($today->format('Y-m-d'));
if ($today_i >= 0) {
    $result = mysqli_query($conn, "SELECT id FROM users WHERE role='admin' AND ((last_seen_at IS NOT NULL AND last_seen_at >= CURDATE()) OR (last_login IS NOT NULL AND last_login >= CURDATE()))");
    while ($result && ($row = mysqli_fetch_assoc($result))) $login_sets[$today_i][(int)$row['id']] = true;
}
foreach ($login_sets as $i => $set) $login[$i] = count($set);

// Online: the most companies online at the same time in the period (daily peaks, recorded as
// companies use the software).
$result = mysqli_query($conn, "SELECT peak_date d, peak n FROM company_online_peak WHERE peak_date BETWEEN '{$f}' AND '{$t}'");
while ($result && ($row = mysqli_fetch_assoc($result))) { $i = $period_of($row['d']); if ($i >= 0) $active[$i] = max($active[$i], (int)$row['n']); }

// Bill Active: the most companies with Bill Active up to then — Bill Reminder on, its bill started
// by the end of the period (the count only grows within a period, so its end is its highest).
// A first bill still to come (start date ahead) counts from today, so today matches the Bill
// Active card.
$result = mysqli_query($conn, "SELECT LEAST(COALESCE(bill_reminder_start_date, DATE(created_at)), CURDATE()) d FROM users WHERE role='admin' AND COALESCE(bill_reminder_enabled,0)=1");
$bill_starts = [];
while ($result && ($row = mysqli_fetch_assoc($result))) $bill_starts[] = (string)$row['d'];
foreach ($periods as $i => $p) foreach ($bill_starts as $start) if ($start !== '' && $start <= $p[2]) $bill_active[$i]++;

// Bills collected (approved payments): from how many companies, and the amount.
$table = mysqli_query($conn, "SHOW TABLES LIKE 'company_bill_payment_references'");
if ($table && mysqli_num_rows($table) > 0) {
    $paid_sets = array_fill(0, count($periods), []);
    $result = mysqli_query($conn, "SELECT company_id c, DATE(COALESCE(verified_at, submitted_at, created_at)) d, service_charge_amount a FROM company_bill_payment_references
        WHERE status='approved' AND COALESCE(verified_at, submitted_at, created_at) >= '{$f}' AND COALESCE(verified_at, submitted_at, created_at) < DATE_ADD('{$t}', INTERVAL 1 DAY)");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $i = $period_of($row['d']);
        if ($i < 0) continue;
        $paid_sets[$i][(int)$row['c']] = true;
        $amount[$i] += (float)$row['a'];
    }
    foreach ($paid_sets as $i => $set) $paid_from[$i] = count($set);
}

echo json_encode([
    'ok' => true,
    'range' => $range,
    'labels' => array_column($periods, 0),
    'new_companies' => $new,
    'login_companies' => $login,
    'active_companies' => $active,
    'bill_active' => $bill_active,
    'bill_paid_from' => $paid_from,
    'bill_amount' => array_map(fn($v) => round($v, 2), $amount),
]);
