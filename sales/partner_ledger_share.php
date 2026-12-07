<?php

// Public ledger link of a Partner Shop (Partner Shops → Share Link). The partner opens its
// own ledger with the latest entries and can print it; no password or login. The secret key
// in the link (?t=) is the only access: a new link from Partner Shops stops the old one.
define('PARTNER_LEDGER_PUBLIC', true);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/app_config.php';
require_once __DIR__ . '/../includes/date_helper.php';
require_once __DIR__ . '/../includes/multi_branch_helper.php';
require_once __DIR__ . '/../includes/partner_shop_helper.php';

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

$share = partner_shop_by_share_token($conn, (string)($_GET['t'] ?? ''));
$partner = $share && partner_shop_enabled($conn, $share['user_id'])
    ? partner_shop_get($conn, $share['user_id'], $share['id'])
    : null;
if (!$partner) {
    http_response_code(404);
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>Link not found</title></head>'
        . '<body style="font-family:Arial,sans-serif;background:#eef1f5;color:#1f2933;text-align:center;padding:60px 16px">'
        . '<h2>This ledger link is not valid any more.</h2><p>Please ask the shop for a new link.</p>'
        . '<p style="margin-top:40px;font-size:12px;color:#6b7280">Powered by You2 Technologies &middot; www.you2technologies.com</p></body></html>';
    exit;
}

// The print helpers read the company from $_SESSION. No session is started here: this array
// lives only for this request, so nothing is stored and no one is logged in.
$user_id = $share['user_id'];
$_SESSION = ['user_id' => $user_id, 'login_user_id' => $user_id, 'user_role' => 'admin'];

// The role checks the print helpers call live in auth.php, which a public page cannot load
// (it starts a login session). Same answers for this company's own (admin) view.
if (!function_exists('is_super_admin_user')) {
    function is_super_admin_user() { return false; }
}
if (!function_exists('is_admin_user')) {
    function is_admin_user() { return true; }
}
if (!function_exists('is_manager_user')) {
    function is_manager_user() { return false; }
}

require __DIR__ . '/partner_ledger_print.php';
