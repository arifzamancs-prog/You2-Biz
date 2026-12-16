<?php

// Company group switch: the mother company's admin opens a child company (or goes back to the
// mother) with one click. Every rule is checked in company_group_switch().
require_once 'includes/auth.php';
require_once 'includes/db.php';
require_once 'includes/branding_helper.php';
require_once 'includes/company_group_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST'
    || empty($_SESSION['company_switch_csrf'])
    || !hash_equals($_SESSION['company_switch_csrf'], (string)($_POST['csrf'] ?? ''))) {
    $_SESSION['company_switch_notice'] = ['bad' => true, 'text' => 'Please try switching again.'];
    header('Location: ' . app_path('dashboard.php'));
    exit;
}

[$ok, $message] = company_group_switch($conn, (int)($_POST['company_id'] ?? 0));

if (!$ok) {
    $_SESSION['company_switch_notice'] = ['bad' => true, 'text' => $message];
    header('Location: ' . app_path(!empty($_SESSION['super_admin']) ? 'super_admin/index.php' : 'dashboard.php'));
    exit;
}
$_SESSION['company_switch_notice'] = ['bad' => false, 'text' => 'Now working in ' . ($_SESSION['user_name'] ?? 'the company') . '.'];
// Back to the Super Admin: its own page.
header('Location: ' . app_path(!empty($_SESSION['super_admin']) ? 'super_admin/index.php' : 'dashboard.php'));
exit;
