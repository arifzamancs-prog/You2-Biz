<?php

// https://you2biz.com/admin — the Super Admin's login. It works while the emergency system
// update is on, when the normal login page takes no input (see includes/maintenance_helper.php).
require_once dirname(__DIR__) . '/includes/app_config.php';

header('Cache-Control: no-store');
header('Location: ' . app_path('login.php?admin=1'));
exit;
