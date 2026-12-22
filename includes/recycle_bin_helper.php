<?php

/*
 * Recycle Bin (admin only).
 *
 * A delete page keeps working exactly as before, but inside its transaction it calls
 *   $recycle = recycle_bin_begin($conn, $user_id, '<type>', $id);   // before anything changes
 *   ...the delete...
 *   recycle_bin_finish($conn, $recycle);                            // just before commit
 * begin() reads every row the delete can touch (the record, its lines, payments, wallet
 * rows, stock batches, serials ...); finish() reads them again and stores the difference:
 * the rows that were removed and the values that changed.
 *
 * Restore puts the removed rows back with their own ids and numbers, and turns every changed
 * value back: amounts and quantities by the same difference (so later sales or payments are
 * kept), anything else only if it still holds the value the delete left. It is refused, with
 * the reason, when that is no longer possible (stock already sold, wallet short, a serial
 * sold again, the number used by a new record ...). Entries are kept for 45 days.
 */

const RECYCLE_BIN_KEEP_DAYS = 45;

function ensure_recycle_bin_table($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    $exists = mysqli_query($conn, "SHOW TABLES LIKE 'recycle_bin'");
    if ($exists && mysqli_num_rows($exists) > 0) return;
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS recycle_bin (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        branch_id INT NOT NULL DEFAULT 0,
        item_type VARCHAR(40) NOT NULL,
        item_id BIGINT NOT NULL DEFAULT 0,
        ref_no VARCHAR(100) NOT NULL DEFAULT '',
        summary VARCHAR(500) NOT NULL DEFAULT '',
        amount DECIMAL(15,2) NOT NULL DEFAULT 0,
        item_date DATE NULL,
        deleted_by_id INT NOT NULL DEFAULT 0,
        deleted_by_name VARCHAR(150) NOT NULL DEFAULT '',
        deleted_at DATETIME NOT NULL,
        data LONGTEXT NOT NULL,
        files TEXT NULL,
        KEY idx_recycle_user_date (user_id, deleted_at),
        KEY idx_recycle_user_type (user_id, item_type)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function recycle_bin_types()
{
    return [
        'invoice' => ['label' => 'Sales Invoice', 'open' => 'sales/view_invoice.php?id='],
        'purchase' => ['label' => 'Purchase', 'open' => 'purchases/view.php?id='],
        'expense' => ['label' => 'Expense', 'open' => 'expenses/index.php'],
        'money_in' => ['label' => 'Money In', 'open' => 'moneyin/index.php'],
        'supplier_payment' => ['label' => 'Vendor Due Payment', 'open' => 'suppliers/supplier_payment_history.php'],
        'transfer' => ['label' => 'Transfer', 'open' => 'transfers/index.php'],
        'cash_out' => ['label' => 'Wallet Cash In/Out', 'open' => 'profit_cash_out/index.php'],
    ];
}

function recycle_bin_table_label($table)
{
    $labels = [
        'invoices' => 'Invoice', 'invoice_items' => 'Invoice line', 'stock_batches' => 'Stock',
        'products' => 'Product stock', 'wallets' => 'Wallet', 'product_serials' => 'Serial',
        'customer_payments' => 'Customer payment', 'customer_opening_dues' => 'Opening due',
        'purchases' => 'Purchase', 'purchase_items' => 'Purchase line', 'supplier_payments' => 'Vendor payment',
        'expenses' => 'Expense', 'money_ins' => 'Money In', 'transfers' => 'Transfer',
        'profit_cash_outs' => 'Wallet cash in/out', 'transactions' => 'Transaction',
    ];
    return $labels[$table] ?? ucwords(str_replace('_', ' ', $table));
}

function recycle_ids_sql(array $ids)
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($id) => $id > 0)));
    return $ids ? implode(',', $ids) : '0';
}

function recycle_column_list($conn, $table)
{
    static $cache = [];
    if (!isset($cache[$table])) {
        $cache[$table] = [];
        $result = mysqli_query($conn, 'SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '`');
        while ($result && ($column = mysqli_fetch_assoc($result))) $cache[$table][] = $column['Field'];
    }
    return $cache[$table];
}

function recycle_table_exists($conn, $table)
{
    static $cache = [];
    if (!isset($cache[$table])) {
        $result = mysqli_query($conn, "SHOW TABLES LIKE '" . mysqli_real_escape_string($conn, $table) . "'");
        $cache[$table] = $result && mysqli_num_rows($result) > 0;
    }
    return $cache[$table];
}

// Rows of every watched table: [table => [id => row]].
function recycle_read_watch($conn, array $watch)
{
    $rows = [];
    foreach ($watch as $entry) {
        [$table, $where] = $entry;
        if (!recycle_table_exists($conn, $table)) continue;
        $rows[$table] = $rows[$table] ?? [];
        $result = mysqli_query($conn, 'SELECT * FROM `' . $table . '` WHERE ' . $where . ' FOR UPDATE');
        while ($result && ($row = mysqli_fetch_assoc($result))) $rows[$table][(string)$row['id']] = $row;
    }
    return $rows;
}

function recycle_single_row($conn, $table, $user_id, $id)
{
    if (!recycle_table_exists($conn, $table)) return null;
    $result = mysqli_query($conn, 'SELECT * FROM `' . $table . '` WHERE id=' . (int)$id . ' AND user_id=' . (int)$user_id . ' LIMIT 1');
    return $result ? (mysqli_fetch_assoc($result) ?: null) : null;
}

function recycle_column_values($conn, $sql)
{
    $values = [];
    $result = mysqli_query($conn, $sql);
    while ($result && ($row = mysqli_fetch_row($result))) $values[] = $row[0];
    return $values;
}

/*
 * What one record's delete can touch, and how it is listed in the bin.
 * Returns ['watch' => [[table, where], ...], 'meta' => [...]] or null when the record is not found.
 */
function recycle_bin_describe($conn, $user_id, $type, $id)
{
    $u = (int)$user_id;
    $id = (int)$id;
    switch ($type) {
        case 'invoice':
            $row = recycle_single_row($conn, 'invoices', $u, $id);
            if (!$row) return null;
            $no = mysqli_real_escape_string($conn, (string)$row['invoice_no']);
            $items = recycle_ids_sql(recycle_column_values($conn, "SELECT id FROM invoice_items WHERE invoice_id={$id}"));
            $products = recycle_ids_sql(recycle_column_values($conn, "SELECT product_id FROM invoice_items WHERE invoice_id={$id}"));
            $batches = recycle_table_exists($conn, 'invoice_item_allocations')
                ? recycle_ids_sql(recycle_column_values($conn, "SELECT stock_batch_id FROM invoice_item_allocations WHERE invoice_item_id IN ({$items})"))
                : '0';
            $customer = (int)$row['customer_id'];
            $prefix = mysqli_real_escape_string($conn, 'Invoice Payment - ' . $row['invoice_no'] . ' (Previous Due - ');
            $payment_where = "user_id={$u} AND (invoice_id={$id}" . ($customer > 0 ? " OR (customer_id={$customer} AND note LIKE '{$prefix}%')" : '') . ')';
            $payments = recycle_ids_sql(recycle_column_values($conn, "SELECT id FROM customer_payments WHERE {$payment_where}"));
            $other_invoices = recycle_ids_sql(recycle_column_values($conn, "SELECT invoice_id FROM customer_payments WHERE id IN ({$payments})"));
            $opening = recycle_ids_sql(recycle_column_values($conn, "SELECT opening_due_id FROM customer_payments WHERE id IN ({$payments})"));
            $wallets = array_merge([(int)$row['receive_wallet_id']], recycle_table_exists($conn, 'wallet_splits') ? recycle_column_values($conn, "SELECT wallet_id FROM wallet_splits WHERE user_id={$u} AND doc_type='invoice' AND doc_id={$id}") : []);
            $lines = recycle_column_values($conn, "SELECT CONCAT(p.product_name, IF(ii.variant_name<>'', CONCAT(' (', ii.variant_name, ')'), ''), ' x ', ROUND(ii.quantity, 2)) FROM invoice_items ii LEFT JOIN products p ON p.id=ii.product_id WHERE ii.invoice_id={$id}");
            return [
                'watch' => [
                    ['invoices', "user_id={$u} AND (id={$id} OR id IN ({$other_invoices}))"],
                    ['invoice_items', "invoice_id={$id}"],
                    ['invoice_item_charges', "invoice_item_id IN ({$items})"],
                    ['invoice_charges', "invoice_id={$id}"],
                    ['invoice_item_allocations', "invoice_item_id IN ({$items})"],
                    ['stock_batches', "user_id={$u} AND (id IN ({$batches}) OR (source_type='sales_return' AND source_id IN ({$items})))"],
                    ['products', "user_id={$u} AND id IN ({$products})"],
                    ['product_serials', "user_id={$u} AND invoice_id={$id}"],
                    ['customer_payments', "id IN ({$payments})"],
                    ['customer_opening_dues', "user_id={$u} AND id IN ({$opening})"],
                    ['transactions', "user_id={$u} AND ((transaction_type='receive_payment' AND reference_id IN ({$payments})) OR (transaction_type='sales_invoice' AND reference_id={$id}))"],
                    ['stock_transactions', "user_id={$u} AND reference_no='{$no}'"],
                    ['wallet_splits', "user_id={$u} AND doc_type='invoice' AND doc_id={$id}"],
                    ['wallets', "user_id={$u} AND id IN (" . recycle_ids_sql($wallets) . ")"],
                ],
                'meta' => [
                    'ref_no' => (string)$row['invoice_no'], 'amount' => (float)$row['total_amount'], 'date' => $row['invoice_date'],
                    'branch_id' => (int)($row['branch_id'] ?? 0),
                    'summary' => trim(($row['customer_name'] ?: 'Customer') . ': ' . implode(', ', $lines)),
                    'unique' => [['invoices', 'invoice_no', (string)$row['invoice_no']]],
                ],
            ];

        case 'purchase':
            $row = recycle_single_row($conn, 'purchases', $u, $id);
            if (!$row) return null;
            $no = mysqli_real_escape_string($conn, (string)$row['purchase_no']);
            $products = recycle_ids_sql(recycle_column_values($conn, "SELECT product_id FROM purchase_items WHERE purchase_id={$id}"));
            $payments = recycle_ids_sql(recycle_column_values($conn, "SELECT id FROM supplier_payments WHERE user_id={$u} AND purchase_id={$id}"));
            $wallets = array_merge(
                [(int)$row['payment_wallet_id']],
                recycle_column_values($conn, "SELECT wallet_id FROM supplier_payments WHERE id IN ({$payments})"),
                recycle_table_exists($conn, 'wallet_splits') ? recycle_column_values($conn, "SELECT wallet_id FROM wallet_splits WHERE user_id={$u} AND doc_type='purchase' AND doc_id={$id}") : []
            );
            $supplier = mysqli_fetch_row(mysqli_query($conn, 'SELECT supplier_name FROM suppliers WHERE id=' . (int)$row['supplier_id'] . " AND user_id={$u}"))[0] ?? 'Vendor';
            $lines = recycle_column_values($conn, "SELECT CONCAT(p.product_name, IF(pi.variant_name<>'', CONCAT(' (', pi.variant_name, ')'), ''), ' x ', ROUND(pi.quantity, 2)) FROM purchase_items pi LEFT JOIN products p ON p.id=pi.product_id WHERE pi.purchase_id={$id}");
            return [
                'watch' => [
                    ['purchases', "user_id={$u} AND id={$id}"],
                    ['purchase_items', "purchase_id={$id}"],
                    ['stock_batches', "user_id={$u} AND source_type='purchase' AND source_id={$id}"],
                    ['products', "user_id={$u} AND id IN ({$products})"],
                    ['product_serials', "user_id={$u} AND source_type='purchase' AND source_id={$id}"],
                    ['supplier_payments', "id IN ({$payments})"],
                    ['expenses', "user_id={$u} AND ((source_type='purchase_payment' AND source_id={$id}) OR (source_type='supplier_payment' AND source_id IN ({$payments})))"],
                    ['transactions', "user_id={$u} AND ((transaction_type='purchase' AND reference_id={$id}) OR (transaction_type='supplier_payment' AND reference_id IN ({$payments})))"],
                    ['stock_transactions', "user_id={$u} AND reference_no='{$no}'"],
                    ['wallet_splits', "user_id={$u} AND doc_type='purchase' AND doc_id={$id}"],
                    ['wallets', "user_id={$u} AND id IN (" . recycle_ids_sql($wallets) . ")"],
                ],
                'meta' => [
                    'ref_no' => (string)$row['purchase_no'], 'amount' => (float)$row['total_amount'], 'date' => $row['purchase_date'],
                    'branch_id' => (int)($row['branch_id'] ?? 0),
                    'summary' => trim($supplier . ': ' . implode(', ', $lines)),
                    'unique' => [['purchases', 'purchase_no', (string)$row['purchase_no']]],
                ],
            ];

        case 'supplier_payment':
            $row = recycle_single_row($conn, 'supplier_payments', $u, $id);
            if (!$row) return null;
            $purchase = recycle_single_row($conn, 'purchases', $u, (int)$row['purchase_id']);
            $supplier = mysqli_fetch_row(mysqli_query($conn, 'SELECT supplier_name FROM suppliers WHERE id=' . (int)$row['supplier_id'] . " AND user_id={$u}"))[0] ?? 'Vendor';
            return [
                'watch' => [
                    ['supplier_payments', "id={$id}"],
                    ['purchases', "user_id={$u} AND id=" . (int)$row['purchase_id']],
                    ['expenses', "user_id={$u} AND source_type='supplier_payment' AND source_id={$id}"],
                    ['transactions', "user_id={$u} AND transaction_type='supplier_payment' AND reference_id={$id}"],
                    ['wallets', "user_id={$u} AND id=" . (int)$row['wallet_id']],
                ] + ((int)($row['opening_due_id'] ?? 0) > 0 ? [5 => ['supplier_opening_dues', "user_id={$u} AND id=" . (int)$row['opening_due_id']]] : []),
                'meta' => [
                    'ref_no' => (string)($purchase['purchase_no'] ?? ('Payment #' . $id)), 'amount' => (float)$row['amount'], 'date' => $row['payment_date'],
                    'branch_id' => (int)($row['branch_id'] ?? 0),
                    'summary' => trim($supplier . ': due payment' . (trim((string)$row['note']) !== '' ? ' - ' . trim((string)$row['note']) : '')),
                    'unique' => [],
                ],
            ];

        case 'expense':
        case 'money_in':
        case 'transfer':
        case 'cash_out':
            $table = ['expense' => 'expenses', 'money_in' => 'money_ins', 'transfer' => 'transfers', 'cash_out' => 'profit_cash_outs'][$type];
            $txn_type = ['expense' => 'expense', 'money_in' => 'money_in', 'transfer' => 'transfer', 'cash_out' => 'profit_cash_out'][$type];
            $txn_types = $type === 'cash_out' ? "'profit_cash_out','profit_cash_in'" : "'{$txn_type}'";
            $row = recycle_single_row($conn, $table, $u, $id);
            if (!$row) return null;
            $wallets = $type === 'transfer' ? [(int)$row['from_wallet_id'], (int)$row['to_wallet_id']] : [(int)$row['wallet_id']];
            $wallet_names = recycle_column_values($conn, "SELECT wallet_name FROM wallets WHERE user_id={$u} AND id IN (" . recycle_ids_sql($wallets) . ") ORDER BY FIELD(id, " . recycle_ids_sql($wallets) . ")");
            if ($type === 'expense') {
                $category = mysqli_fetch_row(mysqli_query($conn, 'SELECT category_name FROM categories WHERE id=' . (int)$row['category_id']))[0] ?? 'Expense';
                $summary = $category . ' from ' . ($wallet_names[0] ?? 'wallet');
            } elseif ($type === 'money_in') {
                $summary = ucwords(str_replace('_', ' ', (string)($row['money_type'] ?? 'money in'))) . ' to ' . ($wallet_names[0] ?? 'wallet');
            } elseif ($type === 'transfer') {
                $summary = ($wallet_names[0] ?? 'wallet') . ' to ' . ($wallet_names[1] ?? 'wallet');
            } else {
                $summary = (($row['direction'] ?? 'out') === 'in' ? 'Owner cash in to ' : 'Owner cash out from ') . ($wallet_names[0] ?? 'wallet');
            }
            $note = trim((string)($row['note'] ?? ''));
            return [
                'watch' => [
                    [$table, "user_id={$u} AND id={$id}"],
                    ['transactions', "user_id={$u} AND transaction_type IN ({$txn_types}) AND reference_id={$id}"],
                    ['wallets', "user_id={$u} AND id IN (" . recycle_ids_sql($wallets) . ")"],
                ],
                'meta' => [
                    'ref_no' => (string)($row['txn_no'] ?? ''), 'amount' => (float)$row['amount'], 'date' => $row['txn_date'],
                    'branch_id' => (int)($row['branch_id'] ?? 0),
                    'summary' => $summary . ($note !== '' ? ' - ' . $note : ''),
                    'unique' => [],
                ],
            ];
    }
    return null;
}

// Inside the delete's transaction, before anything changes. null when the record is unknown.
function recycle_bin_begin($conn, $user_id, $type, $id)
{
    $described = recycle_bin_describe($conn, $user_id, $type, $id);
    if (!$described) return null;
    return [
        'user_id' => (int)$user_id, 'type' => $type, 'id' => (int)$id,
        'watch' => $described['watch'], 'meta' => $described['meta'],
        'before' => recycle_read_watch($conn, $described['watch']),
    ];
}

// Inside the same transaction, just before commit: stores what the delete removed and changed.
function recycle_bin_finish($conn, $recycle, array $files = [])
{
    if (!$recycle) return 0;
    $after = recycle_read_watch($conn, $recycle['watch']);
    $removed = [];
    $changed = [];
    $added = [];
    foreach ($recycle['before'] as $table => $rows) {
        foreach ($rows as $key => $row) {
            if (!isset($after[$table][$key])) {
                $removed[$table][] = $row;
                continue;
            }
            $diff = [];
            foreach ($row as $column => $value) {
                if (recycle_ignored_column($column)) continue;
                $now = $after[$table][$key][$column] ?? null;
                if ((string)$value !== (string)$now || ($value === null) !== ($now === null)) $diff[$column] = [$value, $now];
            }
            if ($diff) $changed[$table][$key] = $diff;
        }
    }
    foreach ($after as $table => $rows) {
        foreach ($rows as $key => $row) {
            if (!isset($recycle['before'][$table][$key])) $added[$table][] = (int)$key;
        }
    }
    $meta = $recycle['meta'];
    $data = json_encode(['type' => $recycle['type'], 'id' => $recycle['id'], 'meta' => $meta, 'removed' => $removed, 'changed' => $changed, 'added' => $added], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    $files_json = $files ? json_encode(array_values($files), JSON_UNESCAPED_SLASHES) : null;
    $deleted_by_id = (int)($_SESSION['login_user_id'] ?? $recycle['user_id']);
    $deleted_by_name = trim((string)($_SESSION['login_name'] ?? $_SESSION['user_name'] ?? ''));
    if (function_exists('is_manager_user') && !is_manager_user()) $deleted_by_name = 'Admin';
    $summary = mb_substr((string)$meta['summary'], 0, 500);
    $ref_no = mb_substr((string)$meta['ref_no'], 0, 100);
    $item_date = !empty($meta['date']) ? substr((string)$meta['date'], 0, 10) : null;
    $amount = round((float)$meta['amount'], 2);
    $branch_id = (int)($meta['branch_id'] ?? 0);
    $type = $recycle['type'];
    $item_id = $recycle['id'];
    $user_id = $recycle['user_id'];
    $now = date('Y-m-d H:i:s');
    $stmt = mysqli_prepare($conn, 'INSERT INTO recycle_bin (user_id, branch_id, item_type, item_id, ref_no, summary, amount, item_date, deleted_by_id, deleted_by_name, deleted_at, data, files) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
    mysqli_stmt_bind_param($stmt, 'iisissdsissss', $user_id, $branch_id, $type, $item_id, $ref_no, $summary, $amount, $item_date, $deleted_by_id, $deleted_by_name, $now, $data, $files_json);
    if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('The deleted record could not be kept in the Recycle Bin.');
    return (int)mysqli_insert_id($conn);
}

// Columns the database changes on its own (they are never compared or turned back).
function recycle_ignored_column($column)
{
    return in_array($column, ['updated_at', 'last_updated', 'modified_at'], true);
}

// Amounts and quantities are turned back by their difference; ids, dates and text by value.
function recycle_is_amount_column($column, $before, $after)
{
    if ($column === 'id' || substr($column, -3) === '_id' || substr($column, -3) === '_at' || substr($column, -4) === 'date') return false;
    return is_numeric($before) && is_numeric($after);
}

// Values that may never go below zero when a restore is applied.
function recycle_non_negative_column($table, $column)
{
    return ($table === 'wallets' && $column === 'balance') || ($table === 'stock_batches' && $column === 'remaining_quantity');
}

/*
 * Restores one entry. Returns [true, message, open_url] or [false, reason].
 * Runs in its own transaction; nothing changes unless every step succeeds.
 */
function recycle_bin_restore($conn, $user_id, $entry_id)
{
    $user_id = (int)$user_id;
    $entry_id = (int)$entry_id;
    mysqli_begin_transaction($conn);
    try {
        $entry = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM recycle_bin WHERE id={$entry_id} AND user_id={$user_id} FOR UPDATE"));
        if (!$entry) throw new RuntimeException('This item is no longer in the Recycle Bin.');
        $data = json_decode((string)$entry['data'], true);
        if (!is_array($data)) throw new RuntimeException('This item cannot be read.');
        $types = recycle_bin_types();
        $label = $types[$entry['item_type']]['label'] ?? 'Record';

        // The number must still be free (a new record may have taken it).
        foreach (($data['meta']['unique'] ?? []) as $unique) {
            [$table, $column, $value] = $unique;
            if ((string)$value === '' || !recycle_table_exists($conn, $table)) continue;
            $taken = mysqli_fetch_row(mysqli_query($conn, 'SELECT id FROM `' . $table . '` WHERE user_id=' . $user_id . ' AND `' . $column . "`='" . mysqli_real_escape_string($conn, (string)$value) . "' LIMIT 1"));
            if ($taken) throw new RuntimeException($label . ' number ' . $value . ' is already used by another record.');
        }

        // Rows the delete itself created are removed again.
        foreach (($data['added'] ?? []) as $table => $ids) {
            if (recycle_table_exists($conn, $table) && $ids) mysqli_query($conn, 'DELETE FROM `' . $table . '` WHERE id IN (' . recycle_ids_sql($ids) . ')');
        }

        // Removed rows come back with their own ids.
        foreach (($data['removed'] ?? []) as $table => $rows) {
            if (!recycle_table_exists($conn, $table)) throw new RuntimeException('Part of this record (' . recycle_bin_table_label($table) . ') can no longer be restored.');
            $columns = recycle_column_list($conn, $table);
            foreach ($rows as $row) {
                if (mysqli_fetch_row(mysqli_query($conn, 'SELECT id FROM `' . $table . '` WHERE id=' . (int)$row['id']))) {
                    throw new RuntimeException(recycle_bin_table_label($table) . ' #' . (int)$row['id'] . ' already exists again; this item cannot be restored.');
                }
                $fields = array_values(array_filter(array_keys($row), fn($column) => in_array($column, $columns, true)));
                $sql = 'INSERT INTO `' . $table . '` (`' . implode('`,`', $fields) . '`) VALUES (' . implode(',', array_fill(0, count($fields), '?')) . ')';
                $stmt = mysqli_prepare($conn, $sql);
                $values = array_map(fn($column) => $row[$column], $fields);
                mysqli_stmt_bind_param($stmt, str_repeat('s', count($values)), ...$values);
                try {
                    mysqli_stmt_execute($stmt);
                } catch (mysqli_sql_exception $e) {
                    if ((int)$e->getCode() === 1062) {
                        $what = $table === 'product_serials' ? 'Serial ' . ($row['serial_no'] ?? '') . ' is already in use.' : recycle_bin_table_label($table) . ' number is already used by another record.';
                        throw new RuntimeException($what);
                    }
                    throw $e;
                }
            }
        }

        // Changed values are turned back.
        foreach (($data['changed'] ?? []) as $table => $rows) {
            if (!recycle_table_exists($conn, $table)) continue;
            foreach ($rows as $row_id => $columns) {
                $current = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM `' . $table . '` WHERE id=' . (int)$row_id . ' FOR UPDATE'));
                if (!$current) {
                    throw new RuntimeException(recycle_bin_table_label($table) . ' #' . (int)$row_id . ' has been deleted since; this item cannot be restored.');
                }
                $sets = [];
                foreach ($columns as $column => $pair) {
                    [$before, $after] = $pair;
                    if (!array_key_exists($column, $current)) continue;
                    if (recycle_is_amount_column($column, $before, $after)) {
                        $value = round((float)$current[$column] + ((float)$before - (float)$after), 4);
                        if (recycle_non_negative_column($table, $column) && $value < -0.0001) {
                            throw new RuntimeException(recycle_restore_shortage_message($conn, $table, $current, (float)$before - (float)$after));
                        }
                        $sets[$column] = $value;
                    } else {
                        if ((string)$current[$column] !== (string)$after || ($current[$column] === null) !== ($after === null)) {
                            throw new RuntimeException(recycle_restore_conflict_message($table, $current, $column));
                        }
                        $sets[$column] = $before;
                    }
                }
                if (!$sets) continue;
                $sql = 'UPDATE `' . $table . '` SET `' . implode('`=?, `', array_keys($sets)) . '`=? WHERE id=' . (int)$row_id;
                $stmt = mysqli_prepare($conn, $sql);
                $values = array_values($sets);
                mysqli_stmt_bind_param($stmt, str_repeat('s', count($values)), ...$values);
                mysqli_stmt_execute($stmt);
            }
        }

        mysqli_query($conn, "DELETE FROM recycle_bin WHERE id={$entry_id} AND user_id={$user_id}");
        mysqli_commit($conn);
        $open = $types[$entry['item_type']]['open'] ?? '';
        if (substr($open, -1) === '=') $open .= (int)$entry['item_id'];
        return [true, $label . ' ' . $entry['ref_no'] . ' restored.', $open];
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        return [false, $e->getMessage()];
    }
}

function recycle_restore_shortage_message($conn, $table, $current, $change)
{
    if ($table === 'wallets') {
        return 'Not enough balance in wallet "' . $current['wallet_name'] . '" (needs BDT ' . number_format(abs($change), 2) . ', has BDT ' . number_format((float)$current['balance'], 2) . ').';
    }
    $product = mysqli_fetch_row(mysqli_query($conn, 'SELECT product_name FROM products WHERE id=' . (int)($current['product_id'] ?? 0)))[0] ?? 'this product';
    return 'Not enough stock of ' . $product . ($current['variant_name'] ?? '' ? ' (' . $current['variant_name'] . ')' : '') . ': the stock this record used has been sold or moved since.';
}

function recycle_restore_conflict_message($table, $current, $column)
{
    if ($table === 'product_serials') return 'Serial ' . ($current['serial_no'] ?? '') . ' has been sold or changed since.';
    return recycle_bin_table_label($table) . ' #' . (int)$current['id'] . ' has changed since (' . $column . ').';
}

// Removes entries older than 45 days, and their files.
function recycle_bin_purge($conn, $user_id = 0)
{
    ensure_recycle_bin_table($conn);
    $cutoff = date('Y-m-d H:i:s', time() - RECYCLE_BIN_KEEP_DAYS * 86400);
    $where = "deleted_at < '{$cutoff}'" . ((int)$user_id > 0 ? ' AND user_id=' . (int)$user_id : '');
    $result = mysqli_query($conn, "SELECT id, user_id, files FROM recycle_bin WHERE {$where} LIMIT 500");
    $count = 0;
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        recycle_bin_delete_files($row['files']);
        mysqli_query($conn, 'DELETE FROM recycle_bin WHERE id=' . (int)$row['id']);
        $count++;
    }
    return $count;
}

// Files (photos) kept with an entry are removed when the entry is removed for good.
function recycle_bin_delete_files($files_json)
{
    $files = json_decode((string)$files_json, true);
    if (!is_array($files)) return;
    $root = realpath(dirname(__DIR__));
    foreach ($files as $file) {
        $file = ltrim(str_replace('\\', '/', (string)$file), '/');
        if ($file === '' || strpos($file, '..') !== false || strpos($file, 'uploads/') !== 0) continue;
        $path = $root . '/' . $file;
        if (is_file($path)) @unlink($path);
    }
}

function recycle_bin_delete_forever($conn, $user_id, $entry_id)
{
    $row = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, files FROM recycle_bin WHERE id=' . (int)$entry_id . ' AND user_id=' . (int)$user_id));
    if (!$row) return false;
    recycle_bin_delete_files($row['files']);
    mysqli_query($conn, 'DELETE FROM recycle_bin WHERE id=' . (int)$row['id']);
    return true;
}
