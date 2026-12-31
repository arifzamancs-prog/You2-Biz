<?php
// Leaves a staff login opened by the admin (staff_login.php) and brings the admin session back.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../includes/app_config.php';

$backup = $_SESSION['staff_login_backup'] ?? null;
$return_to = (string)($_SESSION['staff_login']['return_to'] ?? '');
if (!is_array($backup) || ($backup['user_role'] ?? '') !== 'admin') {
    header('Location: ' . app_path('login.php'));
    exit;
}
session_regenerate_id(true);
$_SESSION = $backup;
header('Location: ' . ($return_to !== '' ? $return_to : app_path('user_management/index.php')));
exit;
