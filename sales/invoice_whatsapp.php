<?php

// Invoice List → WhatsApp: the invoice's private short link, the customer's WhatsApp number (when the
// customer is saved with a phone) and the message to send. JSON for the list's button.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/branch_context_helper.php';
require_once '../includes/invoice_share_helper.php';

header('Content-Type: application/json; charset=utf-8');

$user_id = (int)$_SESSION['user_id'];
$invoice_id = (int)($_GET['id'] ?? 0);

$stmt = mysqli_prepare($conn, "SELECT i.id, i.invoice_no, i.invoice_date, i.customer_id, i.customer_name, i.total_amount, i.paid_amount, i.due_amount, i.branch_id,
        COALESCE(i.accounting_status, 'posted') AS accounting_status, c.phone
    FROM invoices i
    LEFT JOIN customers c ON c.id=i.customer_id AND c.user_id=i.user_id
    WHERE i.id=? AND i.user_id=? LIMIT 1");
mysqli_stmt_bind_param($stmt, 'ii', $invoice_id, $user_id);
mysqli_stmt_execute($stmt);
$invoice = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

// The same branch rule as the Invoice List.
$branch_id = selected_branch_id($conn, false);
if (!$invoice || ($branch_id > 0 && (int)$invoice['branch_id'] !== $branch_id)) {
    echo json_encode(['ok' => false, 'error' => 'Invoice not found.']);
    exit;
}
if ($invoice['accounting_status'] === 'pending') {
    echo json_encode(['ok' => false, 'error' => 'A pending invoice cannot be sent. Post it first.']);
    exit;
}

// The short link (/l/CODE) to the invoice as its Print page shows it.
$url = invoice_share_short_url($conn, $user_id, $invoice_id);
if ($url === '') {
    echo json_encode(['ok' => false, 'error' => 'Could not make the invoice link.']);
    exit;
}

$is_customer = (int)$invoice['customer_id'] > 0;
$name = $is_customer ? trim((string)$invoice['customer_name']) : '';
$company = trim((string)($_SESSION['user_name'] ?? ''));
$money = fn($v) => 'BDT ' . number_format((float)$v, 2);
$lines = [
    ($name !== '' ? 'Dear ' . $name . ',' : 'Dear Customer,'),
    'Your invoice ' . $invoice['invoice_no'] . ' (' . date('d-m-Y', strtotime((string)$invoice['invoice_date'])) . ')' . ($company !== '' ? ' from ' . $company : '') . ':',
    'Total: ' . $money($invoice['total_amount']) . ((float)$invoice['due_amount'] > 0.009 ? ' | Due: ' . $money($invoice['due_amount']) : ''),
    'Invoice: ' . $url,
    'Thank you.',
];

echo json_encode([
    'ok' => true,
    'url' => $url,
    'phone' => $is_customer ? invoice_share_whatsapp_number($invoice['phone'] ?? '') : '',
    'customer' => $is_customer ? $name : 'Instant Customer',
    'message' => implode("\n", $lines),
]);
