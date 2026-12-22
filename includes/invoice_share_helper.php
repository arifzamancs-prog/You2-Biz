<?php

/*
 * Invoice List → WhatsApp: the customer gets a private link to the invoice.
 *
 * Each invoice gets its own unguessable token (invoices.share_token) and a short code
 * (invoices.share_code) the first time it is shared. The short link /l/CODE (the same short
 * route as the product list links) and the older share_invoice.php?t=TOKEN both open that
 * invoice exactly as its Print page shows it (Invoice Settings layout), without logging in, and
 * only that invoice. Pending invoices are never shared (opening their print would post them).
 */

require_once __DIR__ . '/schema_cache_helper.php';

function invoice_share_ensure($conn)
{
    if (!schema_once('invoice_share_token')) {
        return;
    }
    $column = mysqli_query($conn, "SHOW COLUMNS FROM invoices LIKE 'share_token'");
    if ($column && mysqli_num_rows($column) === 0) {
        mysqli_query($conn, 'ALTER TABLE invoices ADD COLUMN share_token CHAR(32) NULL DEFAULT NULL, ADD UNIQUE KEY uq_invoices_share_token (share_token)');
    }
    // Short code of the /l/CODE link: case-sensitive, so every letter counts.
    $column = mysqli_query($conn, "SHOW COLUMNS FROM invoices LIKE 'share_code'");
    if ($column && mysqli_num_rows($column) === 0) {
        mysqli_query($conn, 'ALTER TABLE invoices ADD COLUMN share_code VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL, ADD UNIQUE KEY uq_invoices_share_code (share_code)');
    }
}

// True when an 8-letter code is already used by a product list short link.
function invoice_share_code_taken_by_product_list($conn, $code)
{
    $code = mysqli_real_escape_string($conn, $code);
    foreach (['product_share_links' => 'code', 'product_list_shares' => 'short_code'] as $table => $column) {
        $exists = mysqli_query($conn, "SHOW TABLES LIKE '{$table}'");
        if ($exists && mysqli_num_rows($exists) > 0) {
            $row = mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM {$table} WHERE {$column}='{$code}'"));
            if ((int)($row[0] ?? 0) > 0) return true;
        }
    }
    return false;
}

// The short public link of an invoice (/l/CODE), made the first time. '' when it cannot be shared.
function invoice_share_short_url($conn, $user_id, $invoice_id)
{
    $token = invoice_share_token($conn, $user_id, $invoice_id);
    if ($token === '') {
        return '';
    }
    $user_id = (int)$user_id;
    $invoice_id = (int)$invoice_id;
    $row = mysqli_fetch_row(mysqli_query($conn, "SELECT share_code FROM invoices WHERE id={$invoice_id} AND user_id={$user_id} LIMIT 1"));
    $code = (string)($row[0] ?? '');
    $alphabet = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($attempt = 0; $code === '' && $attempt < 10; $attempt++) {
        $try = '';
        for ($i = 0; $i < 8; $i++) $try .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        if (invoice_share_code_taken_by_product_list($conn, $try)) continue;
        $stmt = mysqli_prepare($conn, 'UPDATE invoices SET share_code=? WHERE id=? AND user_id=? AND share_code IS NULL');
        mysqli_stmt_bind_param($stmt, 'sii', $try, $invoice_id, $user_id);
        try {
            mysqli_stmt_execute($stmt);
        } catch (mysqli_sql_exception $e) {
            continue; // Another invoice has this code: try another one.
        }
        // Saved now, or by another click at the same moment: use whatever is saved.
        $row = mysqli_fetch_row(mysqli_query($conn, "SELECT share_code FROM invoices WHERE id={$invoice_id} AND user_id={$user_id} LIMIT 1"));
        $code = (string)($row[0] ?? '');
    }
    return $code !== '' ? app_url('l/' . $code) : invoice_share_url($token);
}

// The invoice a short code opens: [id, user_id, branch_id], or null.
function invoice_share_find_code($conn, $code)
{
    $code = trim((string)$code);
    if (!preg_match('/\A[A-Za-z0-9]{8}\z/', $code)) {
        return null;
    }
    invoice_share_ensure($conn);
    $stmt = mysqli_prepare($conn, "SELECT id, user_id, branch_id FROM invoices WHERE share_code=? AND share_token IS NOT NULL AND COALESCE(accounting_status, 'posted')<>'pending' LIMIT 1");
    mysqli_stmt_bind_param($stmt, 's', $code);
    mysqli_stmt_execute($stmt);
    return mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: null;
}

// The invoice's share token (made once, then kept). '' when the invoice cannot be shared.
function invoice_share_token($conn, $user_id, $invoice_id)
{
    invoice_share_ensure($conn);
    $user_id = (int)$user_id;
    $invoice_id = (int)$invoice_id;
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT share_token, COALESCE(accounting_status, 'posted') AS accounting_status FROM invoices WHERE id={$invoice_id} AND user_id={$user_id} LIMIT 1"));
    if (!$row || $row['accounting_status'] === 'pending') {
        return '';
    }
    $token = (string)($row['share_token'] ?? '');
    if (preg_match('/^[a-f0-9]{32}$/', $token)) {
        return $token;
    }
    $token = bin2hex(random_bytes(16));
    $stmt = mysqli_prepare($conn, 'UPDATE invoices SET share_token=? WHERE id=? AND user_id=? AND share_token IS NULL');
    mysqli_stmt_bind_param($stmt, 'sii', $token, $invoice_id, $user_id);
    mysqli_stmt_execute($stmt);
    // Another click may have made it at the same moment: use whatever is saved.
    $saved = mysqli_fetch_row(mysqli_query($conn, "SELECT share_token FROM invoices WHERE id={$invoice_id} AND user_id={$user_id} LIMIT 1"));
    return (string)($saved[0] ?? '');
}

// The invoice a share link opens: [id, user_id, branch_id], or null.
function invoice_share_find($conn, $token)
{
    $token = strtolower(trim((string)$token));
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
        return null;
    }
    invoice_share_ensure($conn);
    $stmt = mysqli_prepare($conn, "SELECT id, user_id, branch_id FROM invoices WHERE share_token=? AND COALESCE(accounting_status, 'posted')<>'pending' LIMIT 1");
    mysqli_stmt_bind_param($stmt, 's', $token);
    mysqli_stmt_execute($stmt);
    return mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: null;
}

function invoice_share_url($token)
{
    return app_url('share_invoice.php?t=' . rawurlencode($token));
}

/*
 * A phone number as WhatsApp wants it: digits with the country code. Bangladesh numbers
 * written the local way (01XXXXXXXXX) get 880 in front. '' when it is not a phone number.
 */
function invoice_share_whatsapp_number($phone)
{
    $digits = preg_replace('/\D+/', '', (string)$phone);
    if (strpos($digits, '00') === 0) {
        $digits = substr($digits, 2);
    }
    if (strlen($digits) === 11 && strpos($digits, '01') === 0) {
        $digits = '88' . $digits;
    } elseif (strlen($digits) === 10 && strpos($digits, '1') === 0) {
        $digits = '880' . $digits;
    }
    return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : '';
}
