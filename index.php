<?php
require_once __DIR__ . '/includes/app_config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/eshop_helper.php';
// A client's own shop domain shows that shop at its home page.
if (eshop_shop_for_host($conn)) {
    require __DIR__ . '/shop/index.php';
    exit;
}
// A listed client domain whose shop is switched off: say so (never send it to the login page).
if (eshop_custom_domain_listed()) {
    http_response_code(503);
    exit('This shop is currently unavailable.');
}
header('Location: ' . app_path('login.php'), true, 302);
exit;
