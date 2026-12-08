<?php

// Create Invoice (Cash Box): the cashier types the cash the customer hands over (Received) and
// the page shows the change to give back (Return). Both are kept on the invoice so its print
// shows Received and Return instead of Paid.

function ensure_invoice_cash_box_columns($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;

    $columns = [
        'cash_received' => 'DECIMAL(15,2) NULL DEFAULT NULL',
        'cash_return' => 'DECIMAL(15,2) NULL DEFAULT NULL',
    ];
    foreach ($columns as $column => $definition) {
        $exists = mysqli_query($conn, "SHOW COLUMNS FROM invoices LIKE '{$column}'");
        if ($exists && mysqli_num_rows($exists) === 0) {
            mysqli_query($conn, "ALTER TABLE invoices ADD COLUMN {$column} {$definition}");
        }
    }
}

// Saves the cash handed over on a Cash Box invoice; the change is what is left over the paid amount.
function invoice_cash_box_save($conn, $invoice_id, $user_id, $received, $paid)
{
    $received = round(max((float)$received, 0), 2);
    if ($received <= 0) return;

    ensure_invoice_cash_box_columns($conn);
    $return = round(max($received - (float)$paid, 0), 2);
    $stmt = mysqli_prepare($conn, 'UPDATE invoices SET cash_received=?, cash_return=? WHERE id=? AND user_id=?');
    mysqli_stmt_bind_param($stmt, 'ddii', $received, $return, $invoice_id, $user_id);
    mysqli_stmt_execute($stmt);
}
