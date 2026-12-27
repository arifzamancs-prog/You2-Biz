<?php

require_once __DIR__ . '/schema_cache_helper.php';

// Super Admin → Company Settings → "Create Invoice(CB)" (users.invoice_cash_box_enabled, off by default).
// On: the Sales menu has Create Invoice(CB) in place of Create Invoice. Off: Create Invoice only,
// and the Cash Box page sends the user to Create Invoice.
function invoice_cash_box_menu_schema($conn)
{
    if (!schema_once('invoice_cash_box_enabled_column')) return;
    $column = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'invoice_cash_box_enabled'");
    if ($column && mysqli_num_rows($column) === 0) mysqli_query($conn, 'ALTER TABLE users ADD COLUMN invoice_cash_box_enabled TINYINT(1) NOT NULL DEFAULT 0');
    // Once (2026-12-27, when the option moved to Super Admin): a company that had Create Invoice(Cash Box)
    // shown in its Sidebar Settings starts with Create Invoice(CB) Active, so it keeps its Cash Box page.
    if (app_run_once($conn, 'invoice_cash_box_from_sidebar_2026_12_27')) {
        $table = mysqli_query($conn, "SHOW TABLES LIKE 'sidebar_settings'");
        if ($table && mysqli_num_rows($table) > 0) {
            $ids = [];
            $result = mysqli_query($conn, "SELECT user_id, layout_json FROM sidebar_settings WHERE layout_json LIKE '%stock_create_cashbox%'");
            while ($result && ($row = mysqli_fetch_assoc($result))) {
                foreach (json_decode((string)$row['layout_json'], true) ?: [] as $item) {
                    if (($item['id'] ?? '') === 'stock_create_cashbox' && (int)($item['visible'] ?? 0) === 1) $ids[(int)$row['user_id']] = (int)$row['user_id'];
                }
            }
            if ($ids) mysqli_query($conn, 'UPDATE users SET invoice_cash_box_enabled=1 WHERE id IN (' . implode(',', $ids) . ')');
        }
    }
}

function invoice_cash_box_menu_enabled($conn, $company_id)
{
    static $cache = [];
    $company_id = (int)$company_id;
    if ($company_id <= 0) return false;
    if (!isset($cache[$company_id])) {
        invoice_cash_box_menu_schema($conn);
        $row = mysqli_fetch_row(mysqli_query($conn, 'SELECT invoice_cash_box_enabled FROM users WHERE id=' . $company_id . ' LIMIT 1'));
        $cache[$company_id] = (int)($row[0] ?? 0) === 1;
    }
    return $cache[$company_id];
}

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
