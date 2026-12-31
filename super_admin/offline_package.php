<?php
/*
 * Super Admin → company → Tools → Offline Package: one company's You2 Biz for its own PC (offline
 * version, step 1). Downloads a ZIP with:
 *   database.sql : every table's structure, and only this company's rows with their own IDs
 *                  (its admin and managers, its own rows in every table, their detail lines),
 *                  plus the shared settings (Single User License turned on for this company);
 *   uploads/...  : the company's uploaded files (product photos, logo, avatars, documents);
 *   README-OFFLINE.txt and start-you2biz.bat : how to install it with XAMPP.
 * Read only: nothing on the live database is changed.
 */
require_once '../includes/auth.php';
require_once '../includes/db.php';

require_super_admin_user();
@set_time_limit(0);
@ini_set('memory_limit', '512M');

$company_id = (int)($_GET['company_id'] ?? 0);
$company = $company_id > 0 ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM users WHERE id={$company_id} AND role='admin' LIMIT 1")) : null;
if (!$company) die('Company not found.');
if (!class_exists('ZipArchive')) die('The PHP zip extension is needed to make the package.');

$db_name = (string)mysqli_fetch_row(mysqli_query($conn, 'SELECT DATABASE()'))[0];
$root = dirname(__DIR__);

// ---- What goes in ----
$columns = [];
$res = mysqli_query($conn, 'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()');
while ($res && ($r = mysqli_fetch_row($res))) $columns[$r[0]][$r[1]] = true;
$tables = [];
$res = mysqli_query($conn, "SHOW FULL TABLES WHERE Table_type='BASE TABLE'");
while ($res && ($r = mysqli_fetch_row($res))) $tables[] = $r[0];
sort($tables);

// Detail tables (no owner column): their rows go in with the parent rows they belong to.
$detail_tables = [
    'invoice_items' => ['invoice_id', 'invoices'],
    'invoice_charges' => ['invoice_id', 'invoices'],
    'invoice_item_allocations' => ['invoice_item_id', 'invoice_items'],
    'purchase_items' => ['purchase_id', 'purchases'],
    'purchase_return_items' => ['return_id', 'purchase_returns'],
    'sales_refund_items' => ['refund_id', 'sales_refunds'],
    'sales_document_items' => ['document_id', 'sales_documents'],
    'sales_document_charges' => ['document_id', 'sales_documents'],
    'stock_distribution_items' => ['distribution_id', 'stock_distributions'],
    'stock_damage_return_items' => ['damage_return_id', 'stock_damage_returns'],
    'stock_request_items' => ['request_id', 'stock_requests'],
    'route_sheet_lines' => ['sheet_id', 'route_sheets'],
    'route_sheet_expenses' => ['sheet_id', 'route_sheets'],
    'booking_invoice_charges' => ['booking_invoice_id', 'booking_invoices'],
    'travel_booking_installments' => ['booking_id', 'travel_bookings'],
    'travel_booking_passengers' => ['booking_id', 'travel_bookings'],
    'activity_notification_reads' => ['notification_id', 'activity_notifications'],
    'eshop_cancellations' => ['order_id', 'eshop_orders'],
    'eshop_delivery' => ['order_id', 'eshop_orders'],
    'eshop_delivery_history' => ['order_id', 'eshop_orders'],
];
// Shared settings: copied whole.
$shared_tables = ['system_settings', 'pricing_plans', 'signup_message_settings', 'video_tutorials', 'system_notices', 'app_run_once'];
// Live-only or other companies' records: structure only.
$skip_rows = ['installation_checkins', 'installation_report_state', 'live_support_events', 'company_online_peak', 'company_switch_log',
    'trial_leads', 'support_tickets', 'support_ticket_replies', 'pricing_plan_requests', 'company_delete_backups', 'super_admin_access_log'];

// ---- Build the package in a temp folder ----
$work = sys_get_temp_dir() . '/you2biz_offline_' . $company_id . '_' . bin2hex(random_bytes(4));
@mkdir($work, 0700, true);
$sql_path = $work . '/database.sql';
$out = fopen($sql_path, 'w');
if (!$out) die('Could not write the package.');
$q = static fn($v) => $v === null ? 'NULL' : "'" . mysqli_real_escape_string($conn, (string)$v) . "'";
$name_q = static fn($n) => '`' . str_replace('`', '``', $n) . '`';
$ids_of = [];          // table => [id, …] written (parents of detail tables)
$file_refs = [];       // strings that may point at uploaded files
$counts = [];
$left_out = [];

fwrite($out, "-- You2 Biz offline package\n-- Company: " . str_replace("\n", ' ', (string)$company['name']) . " (ID {$company_id})\n-- Made: " . date('Y-m-d H:i:s') . "\n\n");
fwrite($out, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");

$write_rows = static function ($table, $sql, callable $tweak = null) use ($conn, $out, $q, $name_q, &$ids_of, &$file_refs, &$counts) {
    $res = mysqli_query($conn, $sql, MYSQLI_USE_RESULT);
    if (!$res) return;
    $batch = [];
    $fields = null;
    $n = 0;
    $flush = static function () use (&$batch, &$fields, $out, $table, $name_q) {
        if (!$batch) return;
        fwrite($out, 'INSERT INTO ' . $name_q($table) . ' (' . implode(',', array_map($name_q, $fields)) . ") VALUES\n" . implode(",\n", $batch) . ";\n");
        $batch = [];
    };
    while ($row = mysqli_fetch_assoc($res)) {
        if ($tweak) $row = $tweak($row);
        if ($fields === null) $fields = array_keys($row);
        if (isset($row['id'])) $ids_of[$table][] = (int)$row['id'];
        foreach ($row as $value) {
            if (is_string($value) && $value !== '' && strlen($value) < 300 && (strpos($value, 'uploads/') !== false || preg_match('/\.(jpe?g|png|gif|webp|svg|pdf|docx?|xlsx?|csv|txt)$/i', $value))) $file_refs[$value] = true;
        }
        $batch[] = '(' . implode(',', array_map($q, array_values($row))) . ')';
        $n++;
        if (count($batch) >= 200) $flush();
    }
    $flush();
    mysqli_free_result($res);
    $counts[$table] = $n;
};

// 1. Structure of every table.
foreach ($tables as $table) {
    $create = mysqli_fetch_row(mysqli_query($conn, 'SHOW CREATE TABLE ' . $name_q($table)));
    if (!$create) continue;
    fwrite($out, 'DROP TABLE IF EXISTS ' . $name_q($table) . ";\n" . $create[1] . ";\n\n");
}

// 2. The company (admin) and its managers; it is no one's child company on its own PC.
$write_rows('users', "SELECT * FROM users WHERE id={$company_id} OR (owner_id={$company_id} AND role='manager')", static function ($row) {
    if (array_key_exists('mother_company_id', $row)) $row['mother_company_id'] = null;
    return $row;
});

// 3. Its own rows in every table with an owner column (company_id first, as the company backup does).
foreach ($tables as $table) {
    if ($table === 'users' || in_array($table, $skip_rows, true) || in_array($table, $shared_tables, true) || isset($detail_tables[$table])) continue;
    $owner = isset($columns[$table]['company_id']) ? 'company_id' : (isset($columns[$table]['user_id']) ? 'user_id' : '');
    if ($owner === '') { $left_out[] = $table; continue; }
    $write_rows($table, 'SELECT * FROM ' . $name_q($table) . ' WHERE ' . $name_q($owner) . '=' . $company_id);
}

// 4. Detail lines of those rows (a detail of a detail after its parent).
foreach ($detail_tables as $table => [$key, $parent]) {
    if (!in_array($table, $tables, true) || !isset($columns[$table][$key])) continue;
    $parent_ids = $ids_of[$parent] ?? [];
    if (!$parent_ids) { $counts[$table] = 0; continue; }
    foreach (array_chunk(array_values(array_unique($parent_ids)), 2000) as $chunk) {
        $before = $counts[$table] ?? 0;
        $write_rows($table, 'SELECT * FROM ' . $name_q($table) . ' WHERE ' . $name_q($key) . ' IN (' . implode(',', $chunk) . ')');
        $counts[$table] = ($counts[$table] ?? 0) + $before;
    }
}

// 5. Shared settings; Single User License on for this company, live-only switches off.
foreach ($shared_tables as $table) {
    if (!in_array($table, $tables, true)) continue;
    $write_rows($table, 'SELECT * FROM ' . $name_q($table));
}
if (in_array('system_settings', $tables, true) && isset($columns['system_settings']['setting_key'], $columns['system_settings']['setting_value'])) {
    $settings = [
        'single_user_license_status' => 'active',
        'single_user_license_company_id' => (string)$company_id,
        'single_user_license_site_title' => (string)$company['name'],
    ];
    // Your own passwords and tokens (SMTP, SMS gateway, APIs …) never go to the client's PC.
    $res = mysqli_query($conn, 'SELECT setting_key FROM system_settings');
    while ($res && ($r = mysqli_fetch_row($res))) {
        if (preg_match('/(password|token|secret|api_key|_key$)/i', (string)$r[0])) $settings[(string)$r[0]] = '';
    }
    foreach ($settings as $key => $value) {
        fwrite($out, 'DELETE FROM `system_settings` WHERE `setting_key`=' . $q($key) . ";\n");
        fwrite($out, 'INSERT INTO `system_settings` (`setting_key`,`setting_value`) VALUES (' . $q($key) . ',' . $q($value) . ");\n");
    }
}
fwrite($out, "\nSET FOREIGN_KEY_CHECKS=1;\n");
if ($left_out) fwrite($out, "\n-- Structure only (no owner column, not copied): " . implode(', ', $left_out) . "\n");
fclose($out);

// ---- Zip: database, the company's files, the guide ----
$zip_path = $work . '/package.zip';
$zip = new ZipArchive();
$zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$zip->addFile($sql_path, 'database.sql');
$upload_dirs = array_filter(glob($root . '/uploads/*', GLOB_ONLYDIR) ?: [], 'is_dir');
$added = [];
foreach (array_keys($file_refs) as $ref) {
    $ref = str_replace('\\', '/', $ref);
    $candidates = [];
    if (($at = strpos($ref, 'uploads/')) !== false) $candidates[] = substr($ref, $at);
    else foreach ($upload_dirs as $dir) $candidates[] = 'uploads/' . basename($dir) . '/' . basename($ref);
    foreach ($candidates as $relative) {
        $relative = ltrim(preg_replace('~\.\./~', '', parse_url($relative, PHP_URL_PATH) ?: $relative), '/');
        $full = $root . '/' . $relative;
        if (isset($added[$relative]) || !is_file($full) || strpos(realpath($full) ?: '', realpath($root . '/uploads')) !== 0) continue;
        $zip->addFile($full, $relative);
        $added[$relative] = true;
    }
}
foreach (['assets/you2biz-logo.png', 'uploads/avatars/you2biz.png'] as $default) if (is_file($root . '/' . $default) && !isset($added[$default])) $zip->addFile($root . '/' . $default, $default);

$readme = "You2 Biz — Offline version\r\nCompany: {$company['name']} (ID {$company_id})\r\nPackage made: " . date('d-m-Y h:i A') . "\r\n\r\n"
    . "Install (one Windows PC):\r\n"
    . "1. Install XAMPP (Apache + MySQL, PHP 8.1 or newer) in C:\\xampp.\r\n"
    . "2. Extract the company's Offline Program ZIP (Super Admin, Tools, Offline Program) into C:\\xampp\\htdocs\\you2biz and rename includes\\db.php.offline to includes\\db.php. Never copy the live site's db.php.\r\n"
    . "3. Copy the 'uploads' folder of this package into C:\\xampp\\htdocs\\you2biz (merge with the one there).\r\n"
    . "4. Start Apache and MySQL in the XAMPP Control Panel.\r\n"
    . "5. Open http://localhost/phpmyadmin, create a database named you2biz_offline (utf8mb4) and import database.sql into it.\r\n"
    . "6. (includes/db.php already points to you2biz_offline, user root, no password. Change it only if MySQL has a password.)\r\n"
    . "7. Open http://localhost/you2biz and log in with the company's usual email and password.\r\n"
    . "8. Put start-you2biz.bat on the desktop: it starts Apache and MySQL (hidden) and opens You2 Biz in its own window, without the browser's address bar.\r\n"
    . "9. Admin > Backup: a backup is made every day; download one now and then to a USB stick.\r\n\r\n"
    . "Rows copied: " . array_sum($counts) . " in " . count(array_filter($counts)) . " tables; files: " . count($added) . ".\r\n";
$zip->addFromString('README-OFFLINE.txt', $readme);
// The desktop launcher: XAMPP's Apache and MySQL start hidden (no black windows), it waits until
// the site answers, then You2 Biz opens in its own app window (Edge / Chrome --app: no address
// bar, no tabs). The VBScript part is carried inside the .bat (lines "::v") and written to %TEMP%.
$launcher = <<<'BAT'
@echo off
rem You2 Biz (offline): starts Apache and MySQL hidden and opens the app in its own window.
set "V=%TEMP%\you2biz-start.vbs"
break > "%V%"
for /f "tokens=1* delims= " %%a in ('findstr /b "::v" "%~f0"') do >>"%V%" echo(%%b
start "" wscript //nologo "%V%"
exit /b
::v Dim sh, fso, wmi, root, url, http, ok, i, b, browsers, profile, splash
::v Set sh = CreateObject("WScript.Shell")
::v Set fso = CreateObject("Scripting.FileSystemObject")
::v Set wmi = GetObject("winmgmts:\\.\root\cimv2")
::v root = "C:\xampp"
::v url = "http://localhost/you2biz/"
::v sh.CurrentDirectory = root
::v If wmi.ExecQuery("SELECT * FROM Win32_Process WHERE Name='httpd.exe'").Count = 0 Then sh.Run """" & root & "\apache\bin\httpd.exe""", 0, False
::v If wmi.ExecQuery("SELECT * FROM Win32_Process WHERE Name='mysqld.exe'").Count = 0 Then sh.Run """" & root & "\mysql\bin\mysqld.exe"" --defaults-file=""" & root & "\mysql\bin\my.ini"" --standalone", 0, False
::v ' Wait (up to 30 seconds) until the login page answers with the database up.
::v For i = 1 To 60
::v ok = False
::v On Error Resume Next
::v Set http = CreateObject("MSXML2.ServerXMLHTTP.6.0")
::v http.setTimeouts 1000, 1000, 2000, 3000
::v http.Open "GET", url & "login.php", False
::v http.Send
::v If Err.Number = 0 Then ok = (http.Status = 200 And InStr(http.responseText, "Database Connection Failed") = 0)
::v Err.Clear
::v On Error GoTo 0
::v If ok Then Exit For
::v WScript.Sleep 500
::v Next
::v ' Its own window: Edge (always on Windows 10 / 11) or Chrome in app mode, with its own profile.
::v ' It opens on a tiny built-in page titled "You2 Biz" first, so the title bar never shows the address.
::v splash = "data:text/html,<title>You2 Biz</title><body style='margin:0;height:100vh;display:flex;align-items:center;justify-content:center;font-family:Segoe UI,Arial,sans-serif;color:gray'>Loading You2 Biz...<script>location.replace('" & url & "')</script></body>"
::v profile = sh.ExpandEnvironmentStrings("%LOCALAPPDATA%") & "\You2Biz\app"
::v browsers = Array(sh.ExpandEnvironmentStrings("%ProgramFiles(x86)%") & "\Microsoft\Edge\Application\msedge.exe", sh.ExpandEnvironmentStrings("%ProgramFiles%") & "\Microsoft\Edge\Application\msedge.exe", sh.ExpandEnvironmentStrings("%ProgramFiles%") & "\Google\Chrome\Application\chrome.exe", sh.ExpandEnvironmentStrings("%ProgramFiles(x86)%") & "\Google\Chrome\Application\chrome.exe", sh.ExpandEnvironmentStrings("%LOCALAPPDATA%") & "\Google\Chrome\Application\chrome.exe")
::v For Each b In browsers
::v If fso.FileExists(b) Then
::v sh.Run """" & b & """ --app=""" & splash & """ --user-data-dir=""" & profile & """ --start-maximized --no-first-run --no-default-browser-check", 1, False
::v WScript.Quit
::v End If
::v Next
::v sh.Run url, 1, False
BAT;
$zip->addFromString('start-you2biz.bat', str_replace("\n", "\r\n", str_replace("\r\n", "\n", $launcher)) . "\r\n");
$zip->close();

// ---- Download, then clean up ----
$file_name = 'you2biz-offline-' . preg_replace('/[^A-Za-z0-9]+/', '-', strtolower((string)$company['name'])) . '-' . date('Ymd-His') . '.zip';
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . $file_name . '"');
header('Content-Length: ' . filesize($zip_path));
header('Cache-Control: no-store');
readfile($zip_path);
@unlink($zip_path);
@unlink($sql_path);
@rmdir($work);
exit;
