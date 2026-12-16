<?php

/*
 * Invoice List → WhatsApp: the customer gets a private link to the invoice PDF.
 *
 * Each invoice gets its own unguessable token (invoices.share_token) the first time it is
 * shared. share_invoice.php?t=TOKEN opens that invoice's PDF without logging in, and only
 * that invoice. Pending invoices are never shared (opening their print would post them).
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
