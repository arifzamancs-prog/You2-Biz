<?php
/*
 * Super Admin → company → Tools → Offline Program: the You2 Biz program for that company's offline
 * copy (step 2). Take a new one when the program is updated. ZIP of the program files, without:
 *   the live database login (includes/db.php), uploaded files, logs, backups, git, tests;
 * and with, for the offline copy:
 *   includes/offline_config.php       : turns the offline version on (never on live);
 *   includes/installation_reporting_config.php : reporting off;
 *   includes/db.php.offline            : the database settings for XAMPP (rename it to db.php);
 *   .htaccess files without cPanel's PHP handler lines (they would stop PHP on XAMPP).
 * Read only: nothing on the live site is changed. Pair it with the company's Offline Package (data).
 */
require_once '../includes/auth.php';
require_once '../includes/db.php';

require_super_admin_user();
@set_time_limit(0);
@ini_set('memory_limit', '512M');

$company_id = (int)($_GET['company_id'] ?? 0);
$company = $company_id > 0 ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, name FROM users WHERE id={$company_id} AND role='admin' LIMIT 1")) : null;
if (!$company) die('Company not found.');
if (!class_exists('ZipArchive')) die('The PHP zip extension is needed to make the package.');

$root = str_replace('\\', '/', dirname(__DIR__));
// Left out: folders (from the program root) and file names / patterns anywhere.
$skip_dirs = ['.git', '.claude', 'uploads', 'storage', 'backup_data', 'tests', 'docs', 'biz-sql-backup', 'node_modules'];
$skip_files = ['includes/db.php', 'includes/offline_config.php', 'includes/installation_reporting_config.php', 'includes/air_ticket_config.local.php', 'PROJECT_CONTEXT.md', '.user.ini'];
$skip_names = '/^(error_log|.*\.zip|.*\.sql|.*\.sql\.gz|.*\.log|\.env.*|.*\.part)$/i';

$work = sys_get_temp_dir() . '/you2biz_program_' . $company_id . '_' . bin2hex(random_bytes(4));
@mkdir($work, 0700, true);
$zip_path = $work . '/program.zip';
$zip = new ZipArchive();
if ($zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) die('Could not write the package.');

$files = 0;
$iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    static function ($item) use ($root, $skip_dirs) {
        $relative = ltrim(substr(str_replace('\\', '/', $item->getPathname()), strlen($root)), '/');
        if ($item->isDir()) return !in_array($relative, $skip_dirs, true);
        return true;
    }
));
foreach ($iterator as $item) {
    if (!$item->isFile()) continue;
    $relative = ltrim(substr(str_replace('\\', '/', $item->getPathname()), strlen($root)), '/');
    if (in_array($relative, $skip_files, true) || preg_match($skip_names, $item->getFilename())) continue;
    if ($item->getFilename() === '.htaccess') {
        // cPanel's handler block names a PHP build XAMPP does not have.
        $text = (string)file_get_contents($item->getPathname());
        $text = preg_replace('/# php -- BEGIN cPanel-generated handler.*?# php -- END cPanel-generated handler[^\n]*\n?/s', '', $text);
        $zip->addFromString($relative, $text);
    } else {
        $zip->addFile($item->getPathname(), $relative);
    }
    $files++;
}
// The default pictures the program needs (the company's own files come with its Offline Package).
foreach (['uploads/avatars/you2biz.png', 'uploads/printing/default-company-seal.png', 'uploads/printing/default-paid-seal.png'] as $default) {
    if (is_file($root . '/' . $default)) { $zip->addFile($root . '/' . $default, $default); $files++; }
}

// Offline switch, reporting off, database settings for XAMPP.
$zip->addFromString('includes/offline_config.php', "<?php\n// You2 Biz offline version: this file turns it on (includes/offline_mode_helper.php).\n// It is made for the offline copy only and must never be put on the live site.\nreturn [\n    'enabled' => true,\n    'company_id' => {$company_id},\n    'made' => " . var_export(date('Y-m-d H:i:s'), true) . ",\n];\n");
// License: only the PUBLIC key goes out (it checks keys, it cannot make them).
require_once '../includes/offline_license_helper.php';
[, $public_key] = you2biz_license_keys();
$zip->addFromString('includes/offline_license_public.pem', $public_key);
$zip->addFromString('includes/installation_reporting_config.php', "<?php\n// Offline copy: no installation report (no internet).\nreturn [\n    'endpoint' => '',\n    'receiver_enabled' => false,\n    'shared_key' => '',\n];\n");
$db_text = (string)@file_get_contents($root . '/includes/db.php');
$db_text = preg_replace(['/^\$host\s*=.*$/m', '/^\$user\s*=.*$/m', '/^\$pass\s*=.*$/m', '/^\$db\s*=.*$/m'],
    ["\$host = 'localhost';", "\$user = 'root';", "\$pass = '';", "\$db   = 'you2biz_offline';"], $db_text, 1, $replaced);
if ($db_text !== '' && preg_match("/\\\$db\s*=\s*'you2biz_offline'/", $db_text) && preg_match("/\\\$pass\s*=\s*'';/", $db_text)) {
    $zip->addFromString('includes/db.php.offline', $db_text);
}
$zip->addFromString('OFFLINE-PROGRAM.txt', "You2 Biz offline program\r\nCompany: {$company['name']} (ID {$company_id})\r\nMade: " . date('d-m-Y h:i A') . "\r\n\r\n"
    . "1. Copy everything in this ZIP to C:\\xampp\\htdocs\\you2biz\r\n"
    . "2. Rename includes\\db.php.offline to includes\\db.php (database: you2biz_offline, user root, no password).\r\n"
    . "3. Then follow README-OFFLINE.txt of the company's Offline Package (database + its files).\r\n"
    . "4. Log in as the company admin: the License page shows this PC's ID. Send it to You2 Technologies, paste the license key you get, Save.\r\n"
    . "Updating later: copy a new Offline Program over it, but keep includes\\db.php.\r\n");
$zip->close();

$file_name = 'you2biz-offline-program-' . preg_replace('/[^A-Za-z0-9]+/', '-', strtolower((string)$company['name'])) . '-' . date('Ymd-His') . '.zip';
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . $file_name . '"');
header('Content-Length: ' . filesize($zip_path));
header('Cache-Control: no-store');
readfile($zip_path);
@unlink($zip_path);
@rmdir($work);
exit;
