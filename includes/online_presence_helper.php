<?php
// Who is online: a company is online when any of its logins (administrator or staff) used
// the software in the last ONLINE_PRESENCE_MINUTES minutes. Every page (db.php) and a small
// heartbeat from open pages (footer → quick_panel/api.php?action=ping) keep
// users.last_seen_at fresh; Super Admin counts and marks the online companies.

const ONLINE_PRESENCE_MINUTES = 5;
const ONLINE_PRESENCE_WRITE_SECONDS = 60;

function online_presence_schema($conn)
{
    static $ready = null;
    if ($ready !== null) return $ready;
    $ready = false;
    try {
        $column = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'last_seen_at'");
        if ($column && mysqli_num_rows($column) === 0) {
            mysqli_query($conn, 'ALTER TABLE users ADD COLUMN last_seen_at DATETIME NULL DEFAULT NULL');
        }
        // One row per company per day it used the software (Super Admin → Active companies chart).
        mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS company_daily_activity (company_id INT NOT NULL, activity_date DATE NOT NULL, PRIMARY KEY (company_id, activity_date), KEY idx_activity_date (activity_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        // Most companies online at the same time, per day (Super Admin → Growth chart, Online).
        mysqli_query($conn, online_presence_peak_table_sql());
        $ready = true;
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

// Marks the signed-in company (and the login itself) as active, at most once a minute per session.
// Super Admin, also while working inside a company (admin access), is not counted.
function online_presence_touch($conn)
{
    if (PHP_SAPI === 'cli' || session_status() !== PHP_SESSION_ACTIVE) return;
    $company_id = (int)($_SESSION['user_id'] ?? 0);
    $login_id = (int)($_SESSION['login_user_id'] ?? $company_id);
    if ($company_id <= 0 || !empty($_SESSION['super_admin']) || ($_SESSION['user_role'] ?? '') === 'super_admin' || !empty($_SESSION['admin_access'])) return;
    if (time() - (int)($_SESSION['online_presence_at'] ?? 0) < ONLINE_PRESENCE_WRITE_SECONDS) return;
    $_SESSION['online_presence_at'] = time();
    if (empty($_SESSION['online_presence_ready'])) {
        if (!online_presence_schema($conn)) return;
        $_SESSION['online_presence_ready'] = 1;
    }
    try {
        mysqli_query($conn, 'UPDATE users SET last_seen_at=NOW() WHERE id IN (' . $company_id . ',' . max(0, $login_id) . ')');
        // Today's peak: the most companies online at once.
        online_presence_record_peak($conn);
        // The day this company was active (once a day per session).
        if (($_SESSION['online_presence_day'] ?? '') !== date('Y-m-d')) {
            mysqli_query($conn, 'INSERT IGNORE INTO company_daily_activity (company_id, activity_date) VALUES (' . $company_id . ", CURDATE())");
            $_SESSION['online_presence_day'] = date('Y-m-d');
        }
    } catch (Throwable $e) {
        // Presence is informational only.
    }
}

function online_presence_peak_table_sql()
{
    return 'CREATE TABLE IF NOT EXISTS company_online_peak (peak_date DATE NOT NULL PRIMARY KEY, peak INT NOT NULL DEFAULT 0, peak_at DATETIME NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
}

// Companies online right now (any of their logins used the software in the last few minutes).
function online_presence_company_count($conn)
{
    $row = mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM users WHERE role='admin' AND " . online_presence_sql('users')));
    return (int)($row[0] ?? 0);
}

// Keeps today's highest number of companies online at once.
function online_presence_record_peak($conn)
{
    $now = online_presence_company_count($conn);
    if ($now <= 0) return;
    mysqli_query($conn, 'INSERT INTO company_online_peak (peak_date, peak, peak_at) VALUES (CURDATE(), ' . $now . ', NOW())
        ON DUPLICATE KEY UPDATE peak_at=IF(VALUES(peak) > peak, VALUES(peak_at), peak_at), peak=GREATEST(peak, VALUES(peak))');
}

// SQL condition "this users row was active recently" (alias of the users table).
function online_presence_sql($alias = 'u')
{
    return $alias . '.last_seen_at IS NOT NULL AND ' . $alias . '.last_seen_at >= DATE_SUB(NOW(), INTERVAL ' . ONLINE_PRESENCE_MINUTES . ' MINUTE)';
}

// "Online now" for a company row that carries last_seen_at.
function online_presence_is_online($last_seen_at)
{
    $time = $last_seen_at ? strtotime((string)$last_seen_at) : false;
    return $time !== false && $time >= time() - ONLINE_PRESENCE_MINUTES * 60;
}

// Footer: while a page stays open (and visible) it says "still here" every two minutes.
function online_presence_heartbeat_script($url)
{
    return '<script>(function(){var u=' . json_encode((string)$url, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ';'
        . 'setInterval(function(){if(document.visibilityState!=="visible"||!window.fetch)return;'
        . 'fetch(u,{credentials:"same-origin",cache:"no-store"}).catch(function(){});},120000);})();</script>';
}
