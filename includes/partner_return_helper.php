<?php
/*
 * Partner Ledger delete buttons reuse the normal delete pages (purchase, vendor payment,
 * invoice) and pass ?partner=<id>. Called at the top of such a page, this sends the user
 * back to that Partner Ledger afterwards instead of the page's own list: the page's
 * redirect is read when the request ends and replaced, keeping its error text.
 */
function partner_ledger_return_capture()
{
    $partner_id = (int)($_GET['partner'] ?? 0);
    if ($partner_id <= 0) return;

    // Some pages report their error in the session instead of the address.
    $session_keys = ['error', 'supplier_payment_error'];
    $before = [];
    foreach ($session_keys as $key) $before[$key] = $_SESSION[$key] ?? null;

    ob_start();
    register_shutdown_function(function () use ($partner_id, $session_keys, $before) {
        if (headers_sent()) return;
        $location = '';
        foreach (headers_list() as $header) {
            if (stripos($header, 'Location:') === 0) $location = trim(substr($header, 9));
        }
        if ($location === '') return; // the page answered by itself (an error page): leave it

        $query = [];
        parse_str((string)parse_url($location, PHP_URL_QUERY), $query);
        $error = trim((string)($query['error'] ?? ''));
        foreach ($session_keys as $key) {
            if ($error === '' && isset($_SESSION[$key]) && $_SESSION[$key] !== $before[$key]) {
                $error = trim((string)$_SESSION[$key]);
                unset($_SESSION[$key]);
            }
        }
        $target = app_path('sales/partner_ledger.php') . '?id=' . $partner_id
            . ($error !== '' ? '&error=' . rawurlencode($error) : '&deleted=1');
        header('Location: ' . $target, true, 302);
        while (ob_get_level() > 0) ob_end_clean();
    });
}
