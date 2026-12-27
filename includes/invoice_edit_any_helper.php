<?php
/*
 * Edit Any Invoice (Super Admin → company → Company Settings; off by default). When on, the company
 * admin (not a manager / staff login) can edit or delete any sales invoice, not only a customer's
 * last one, as the Super Admin asked even if older figures then change.
 * Kept as clean as possible:
 *  - Payments that came onto the invoice from elsewhere (a later invoice's previous due, a due
 *    receipt) are unhooked and stay the customer's payment (the Partner Shop rule), so no money is
 *    lost from a wallet and the ledger still shows them.
 *  - Returns taken from the invoice are undone first (stock, refund, dues back), then removed, so no
 *    return is left pointing at lines that no longer exist.
 *  - A settled Wholesale Distribution sheet no longer locks its invoices.
 *  - Locks that protect money already moved stay: a passed / bounced cheque, a Partner Shop
 *    settlement, a credit note (change it from Sales Return), and the wallet must still hold the
 *    money to give back.
 */

// Super Admin page: the column (users.invoice_edit_any_enabled).
function invoice_edit_any_schema($conn)
{
    $column = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'invoice_edit_any_enabled'");
    if ($column && mysqli_num_rows($column) === 0) {
        mysqli_query($conn, 'ALTER TABLE users ADD COLUMN invoice_edit_any_enabled TINYINT(1) NOT NULL DEFAULT 0');
    }
}

// Is it on for this company, and is the company admin the one logged in? Read only (runs inside
// invoice transactions, where an ALTER would commit them).
function invoice_edit_any_enabled($conn, $user_id = null)
{
    // The Super Admin option was removed (user, 2026-12-27): off for every company, so invoices with
    // a return and settled distribution sheets stay locked as before. The rest is kept for reference.
    return false;
    static $cache = [];
    if (function_exists('is_manager_user') && is_manager_user()) return false;
    if (!empty($_SESSION['super_admin']) && empty($_SESSION['user_id'])) return false;
    $user_id = (int)($user_id ?? ($_SESSION['user_id'] ?? 0));
    if ($user_id <= 0) return false;
    if (array_key_exists($user_id, $cache)) return $cache[$user_id];
    $column = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'invoice_edit_any_enabled'");
    if (!$column || mysqli_num_rows($column) === 0) return $cache[$user_id] = false;
    $row = mysqli_fetch_row(mysqli_query($conn, 'SELECT invoice_edit_any_enabled FROM users WHERE id=' . $user_id . ' LIMIT 1'));
    return $cache[$user_id] = (int)($row[0] ?? 0) === 1;
}

// The returns taken from this invoice (its Return No list), for a warning on the edit page.
function invoice_edit_any_return_numbers($conn, $user_id, $invoice_id)
{
    $table = mysqli_query($conn, "SHOW TABLES LIKE 'sales_refunds'");
    if (!$table || mysqli_num_rows($table) === 0) return [];
    $rows = mysqli_query($conn, 'SELECT cn.invoice_no FROM sales_refunds r LEFT JOIN invoices cn ON cn.id=r.credit_invoice_id WHERE r.user_id=' . (int)$user_id . ' AND (r.invoice_id=' . (int)$invoice_id . ' OR r.id IN (SELECT ri.refund_id FROM sales_refund_items ri JOIN invoice_items ii ON ii.id=ri.invoice_item_id WHERE ii.invoice_id=' . (int)$invoice_id . ')) ORDER BY r.id');
    $numbers = [];
    while ($rows && ($row = mysqli_fetch_row($rows))) $numbers[] = (string)($row[0] ?: 'Return');
    return $numbers;
}

// Undoes and removes every return taken from this invoice. Call inside the caller's transaction,
// before the invoice's lines are changed or deleted. Returns how many were removed.
function invoice_edit_any_drop_returns($conn, $user_id, $invoice_id)
{
    $table = mysqli_query($conn, "SHOW TABLES LIKE 'sales_refunds'");
    if (!$table || mysqli_num_rows($table) === 0) return 0;
    require_once __DIR__ . '/sales_return_helper.php';
    $user_id = (int)$user_id;
    $ids = [];
    // Its own returns and returns of several invoices that hold its lines (the whole return goes).
    $rows = mysqli_query($conn, 'SELECT id FROM sales_refunds WHERE user_id=' . $user_id . ' AND (invoice_id=' . (int)$invoice_id . ' OR id IN (SELECT ri.refund_id FROM sales_refund_items ri JOIN invoice_items ii ON ii.id=ri.invoice_item_id WHERE ii.invoice_id=' . (int)$invoice_id . ')) ORDER BY id DESC FOR UPDATE');
    while ($rows && ($row = mysqli_fetch_row($rows))) $ids[] = (int)$row[0];
    foreach ($ids as $refund_id) {
        $refund = sales_return_get($conn, $user_id, $refund_id, true);
        if (!$refund) continue;
        sales_return_reverse($conn, $user_id, $refund);
        $credit_id = (int)$refund['credit_invoice_id'];
        if ($credit_id > 0) mysqli_query($conn, 'DELETE FROM invoices WHERE id=' . $credit_id . ' AND user_id=' . $user_id);
        mysqli_query($conn, 'DELETE FROM sales_refunds WHERE id=' . $refund_id . ' AND user_id=' . $user_id);
    }
    return count($ids);
}
