<?php

/*
 * The invoice a customer opens from WhatsApp, without logging in: the short link /l/CODE
 * (products/share_list.php hands invoice codes here) or the older share_invoice.php?t=TOKEN.
 * Only the invoice of that code is shown, exactly as its Print page (sales/print_invoice.php)
 * shows it, with the company's Invoice Settings layout; the settings can't be changed from here.
 * The page is made inside a short-lived context of the invoice's company and branch: no cookie
 * is sent and the context is thrown away afterwards, so nobody is logged in by opening the link.
 */

ini_set('session.use_cookies', '0');
ini_set('session.use_only_cookies', '0');
ini_set('session.use_trans_sid', '0');
session_id('invshare' . bin2hex(random_bytes(12)));
session_start();
register_shutdown_function(static function () {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
});

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/app_config.php';
require_once __DIR__ . '/includes/invoice_share_helper.php';

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

$shared = isset($_GET['c'])
    ? invoice_share_find_code($conn, $_GET['c'])
    : invoice_share_find($conn, $_GET['t'] ?? '');
$company = $shared ? mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, company_type, status FROM users WHERE id=' . (int)$shared['user_id'] . " AND role='admin' LIMIT 1")) : null;

if (!$shared || !$company || ($company['status'] ?? '') !== 'active') {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>Invoice not found</title></head>'
        . '<body style="font-family:Arial,sans-serif;background:#f3f4f6;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0">'
        . '<div style="background:#fff;padding:28px 32px;border-radius:10px;box-shadow:0 6px 20px rgba(0,0,0,.08);text-align:center;max-width:360px">'
        . '<h2 style="margin:0 0 8px;color:#111827">Invoice not found</h2><p style="margin:0;color:#6b7280">This invoice link is not valid any more. Please ask the shop for a new link.</p></div></body></html>';
    exit;
}

// The invoice's company and branch, only for showing this invoice.
$_SESSION = [
    'user_id' => (int)$shared['user_id'],
    'login_user_id' => (int)$shared['user_id'],
    'user_role' => 'admin',
    'company_type' => (string)($company['company_type'] ?? ''),
    'selected_branch_id' => (int)($shared['branch_id'] ?? 0),
    'online_presence_at' => time(),
    'company_group_origin' => 0,
];
$_GET = ['id' => (int)$shared['id']];

define('INVOICE_PUBLIC_VIEW', true);
chdir(__DIR__ . '/sales');
require __DIR__ . '/sales/print_invoice.php';
