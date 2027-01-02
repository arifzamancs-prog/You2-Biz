<?php
// Lookup indexes the busiest tables were created without (user, 2027-01-02: Products list slow,
// 6.6 s on 1,050 products). Without them every "this product's invoice lines / purchases / stock
// moves" or "this invoice's lines" lookup reads the whole table. Added once (an index is checked
// by name first); a missing table or column is skipped.
require_once __DIR__ . '/schema_cache_helper.php';

function perf_indexes_ensure($conn)
{
    if (!schema_once('perf_indexes_ensure')) return;
    $indexes = [
        'invoice_items' => ['idx_ii_invoice' => ['invoice_id'], 'idx_ii_product' => ['product_id']],
        'purchase_items' => ['idx_pi_purchase' => ['purchase_id'], 'idx_pi_product' => ['product_id']],
        'stock_transactions' => ['idx_st_user_product' => ['user_id', 'product_id']],
        'customer_payments' => ['idx_cp_customer' => ['customer_id'], 'idx_cp_invoice' => ['invoice_id']],
        'invoices' => ['idx_inv_user_customer' => ['user_id', 'customer_id']],
        // Its own indexes start with branch_id, so "this product's stock" (every branch) read the
        // whole table for each product: Dashboard's low stock, product lists (user, 2027-01-02).
        'stock_batches' => ['idx_sb_user_product' => ['user_id', 'product_id']],
        'purchases' => ['idx_pur_user_supplier' => ['user_id', 'supplier_id']],
    ];
    foreach ($indexes as $table => $list) {
        $exists = mysqli_query($conn, "SHOW TABLES LIKE '" . $table . "'");
        if (!$exists || mysqli_num_rows($exists) === 0) continue;
        $have = [];
        $cols = [];
        $result = mysqli_query($conn, "SHOW INDEX FROM `{$table}`");
        while ($result && ($row = mysqli_fetch_assoc($result))) $have[$row['Key_name']] = true;
        $result = mysqli_query($conn, "SHOW COLUMNS FROM `{$table}`");
        while ($result && ($row = mysqli_fetch_assoc($result))) $cols[$row['Field']] = true;
        foreach ($list as $name => $columns) {
            if (isset($have[$name])) continue;
            foreach ($columns as $column) if (!isset($cols[$column])) continue 2;
            try {
                mysqli_query($conn, "ALTER TABLE `{$table}` ADD INDEX `{$name}` (`" . implode('`,`', $columns) . "`)");
            } catch (Throwable $e) {
                error_log('perf index ' . $table . '.' . $name . ': ' . $e->getMessage());
            }
        }
    }
}
