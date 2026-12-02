<?php
// On a client's own shop domain (Super Admin → E-shop → Custom Domain) only the shop opens:
// any other page of the application (login, dashboard, …) goes to the shop's home page.
// Loaded by app_guard.php, so it runs first on every page, before the database connection.
require_once __DIR__ . '/app_config.php';
require_once __DIR__ . '/eshop_helper.php';

(function () {
    if (PHP_SAPI === 'cli' || !eshop_custom_domain_listed()) return;
    $app = realpath(dirname(__DIR__));
    $script = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $allowed = [$app . DIRECTORY_SEPARATOR . 'index.php', $app . DIRECTORY_SEPARATOR . 'shop' . DIRECTORY_SEPARATOR . 'index.php'];
    if ($script !== false && in_array($script, $allowed, true)) return;
    header('Location: ' . app_path(''), true, 302);
    exit;
})();
