<?php
// The wallets a paid amount went into, on invoice lists: "Cash, bKash".
// Each lookup returns [record id => [wallet name => true]].

// "Cash, bKash": breaks only between wallets, never inside a wallet name.
function paid_wallets_names_html($wallet_names)
{
    $parts = [];
    foreach (array_keys((array)$wallet_names) as $wallet_name) {
        $parts[] = '<span class="text-nowrap">' . htmlspecialchars((string)$wallet_name, ENT_QUOTES, 'UTF-8') . '</span>';
    }
    return implode(', ', $parts);
}

// Small line under the amount (General Service and Travel lists).
function paid_wallets_html($wallet_names)
{
    $names = paid_wallets_names_html($wallet_names);
    return $names === '' ? '' : '<small class="d-block text-muted">' . $names . '</small>';
}

function paid_wallets_collect($conn, $user_id, $sql)
{
    $map = [];
    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        return $map;
    }
    $user_id = (int)$user_id;
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC) as $row) {
        $wallet_name = trim((string)($row['wallet_name'] ?? ''));
        if ($wallet_name !== '') {
            $map[(int)$row['record_id']][$wallet_name] = true;
        }
    }
    mysqli_stmt_close($stmt);
    return $map;
}

function paid_wallets_merge(array $map, array $more)
{
    foreach ($more as $id => $names) {
        foreach ($names as $name => $_) {
            $map[$id][$name] = true;
        }
    }
    return $map;
}

// Sales invoices (sales/invoice_list.php): the payment taken on the invoice and later due
// collections, matched through the receipt number (split lines are "RCPT-...-2").
function paid_wallets_for_sales_invoices($conn, $user_id, array $invoice_ids)
{
    $invoice_ids = array_values(array_filter(array_map('intval', $invoice_ids)));
    if (!$invoice_ids) {
        return [];
    }
    $id_list = implode(',', $invoice_ids);
    $map = paid_wallets_collect($conn, $user_id,
        "SELECT t.reference_id AS record_id, w.wallet_name
         FROM transactions t
         INNER JOIN wallets w ON w.id=t.wallet_id AND w.user_id=t.user_id
         WHERE t.user_id=? AND t.transaction_type='sales_invoice' AND t.amount>0
           AND t.reference_id IN ({$id_list})
         ORDER BY t.id");
    return paid_wallets_merge($map, paid_wallets_collect($conn, $user_id,
        "SELECT cp.invoice_id AS record_id, w.wallet_name
         FROM customer_payments cp
         INNER JOIN transactions t ON t.user_id=cp.user_id AND t.transaction_type='receive_payment' AND t.amount>0
             AND (t.txn_no=cp.receipt_no OR t.txn_no LIKE CONCAT(cp.receipt_no, '-%'))
         INNER JOIN wallets w ON w.id=t.wallet_id AND w.user_id=t.user_id
         WHERE cp.user_id=? AND cp.amount>0 AND COALESCE(cp.receipt_no, '')<>''
           AND cp.invoice_id IN ({$id_list})
         ORDER BY t.id"));
}

// General Service invoices (create_invoice/invoice_list.php): the wallets posted on Confirm.
function paid_wallets_for_booking_invoices($conn, $user_id, array $invoice_ids)
{
    $invoice_ids = array_values(array_filter(array_map('intval', $invoice_ids)));
    if (!$invoice_ids) {
        return [];
    }
    return paid_wallets_collect($conn, $user_id,
        "SELECT t.reference_id AS record_id, w.wallet_name
         FROM transactions t
         INNER JOIN wallets w ON w.id=t.wallet_id AND w.user_id=t.user_id
         WHERE t.user_id=? AND t.transaction_type IN ('invoice_income','invoice_expense') AND t.amount>0
           AND t.reference_id IN (" . implode(',', $invoice_ids) . ")
         ORDER BY t.id");
}

// Travel Agency bookings (travel/bookings.php): the client payments received for each booking.
function paid_wallets_for_travel_bookings($conn, $user_id, array $booking_ids)
{
    $booking_ids = array_values(array_filter(array_map('intval', $booking_ids)));
    if (!$booking_ids) {
        return [];
    }
    return paid_wallets_collect($conn, $user_id,
        "SELECT p.booking_id AS record_id, w.wallet_name
         FROM travel_client_payments p
         INNER JOIN wallets w ON w.id=p.wallet_id AND w.user_id=p.user_id
         WHERE p.user_id=? AND p.amount>0
           AND p.booking_id IN (" . implode(',', $booking_ids) . ")
         ORDER BY p.id");
}
