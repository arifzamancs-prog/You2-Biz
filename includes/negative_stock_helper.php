<?php

/*
 * Sell at zero stock (negative stock) for Inventory & Sales ('Stock Product') and Fashion Retail
 * ('Fashion house'). Off by default; Super Admin turns it on per company.
 *
 * When an invoice sells more than the branch has, the stock there is used first and the rest is
 * recorded as a shortage: a stock_batches row (source_type 'stock_shortage', source_id = the
 * invoice item) whose quantity and remaining_quantity start at minus the amount short. So the branch's stock (the sum
 * of remaining_quantity) goes below zero. Its cost is estimated for now (the product's last
 * purchase cost, else its Purchase Price).
 *
 * When stock comes in at that branch for that product and variant (a vendor purchase, opening
 * stock, a transfer received, a sales return …), the oldest shortages are filled from it first:
 * the new batch's quantity moves to the shortage, the invoice item's cost is moved from the
 * estimate to the real batch cost (invoice_item_allocations and invoice_items.cost_amount), and
 * the stock comes back towards zero. Serial-tracked products are never sold without stock (each
 * piece needs its serial).
 */

require_once __DIR__ . '/project_package_helper.php';

function ensure_negative_stock_column($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    $column = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'negative_stock_enabled'");
    if ($column && mysqli_num_rows($column) === 0) {
        mysqli_query($conn, "ALTER TABLE users ADD COLUMN negative_stock_enabled TINYINT(1) NOT NULL DEFAULT 0");
    }
}

// Sell at zero stock is on for this company (Super Admin setting; Inventory & Sales / Fashion Retail only).
function negative_stock_enabled($conn, $user_id)
{
    static $cache = [];
    $user_id = (int)$user_id;
    if ($user_id <= 0) return false;
    if (array_key_exists($user_id, $cache)) return $cache[$user_id];
    if (!in_array(project_package_company_type($conn, $user_id), ['Stock Product', 'Fashion house'], true)) return $cache[$user_id] = false;
    // Only read here (this runs inside invoice transactions, where an ALTER would commit them):
    // the column is made by the Super Admin page.
    $column = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'negative_stock_enabled'");
    if (!$column || mysqli_num_rows($column) === 0) return $cache[$user_id] = false;
    $row = mysqli_fetch_row(mysqli_query($conn, "SELECT negative_stock_enabled FROM users WHERE id={$user_id} LIMIT 1"));
    return $cache[$user_id] = (int)($row[0] ?? 0) === 1;
}

// This product may be sold beyond its stock: the setting is on and the product has no serials.
function negative_stock_product_allowed($conn, $user_id, $product_id)
{
    if (!negative_stock_enabled($conn, $user_id)) return false;
    $serial_column = mysqli_query($conn, "SHOW COLUMNS FROM products LIKE 'serial_enabled'");
    $has_serial = $serial_column && mysqli_num_rows($serial_column) > 0;
    $row = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT p.id' . ($has_serial ? ', p.serial_enabled' : '') . ', c.category_type FROM products p LEFT JOIN product_categories c ON c.id=p.category_id WHERE p.id=' . (int)$product_id . ' AND p.user_id=' . (int)$user_id . ' LIMIT 1'));
    if (!$row || ($row['category_type'] ?? '') !== 'stock_product') return false;
    return !$has_serial || (int)($row['serial_enabled'] ?? 0) !== 1;
}

// Cost used for a shortage until real stock fills it: the product's latest stock-in cost, else its Purchase Price.
function negative_stock_estimate_cost($conn, $user_id, $product_id, $variant_name = '')
{
    $stmt = mysqli_prepare($conn, "SELECT unit_cost FROM stock_batches WHERE user_id=? AND product_id=? AND quantity>0 AND source_type<>'stock_shortage' ORDER BY (variant_name=?) DESC, id DESC LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'iis', $user_id, $product_id, $variant_name);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_row(mysqli_stmt_get_result($stmt));
    if ($row) return max(0, (float)$row[0]);
    $row = mysqli_fetch_row(mysqli_query($conn, 'SELECT purchase_price FROM products WHERE id=' . (int)$product_id . ' AND user_id=' . (int)$user_id . ' LIMIT 1'));
    return max(0, (float)($row[0] ?? 0));
}

// Records the part of an invoice line sold without stock. Returns its (estimated) cost.
function negative_stock_record_shortage($conn, $user_id, $invoice_item_id, $product_id, $branch_id, $variant_name, $quantity, $source_no = '')
{
    $quantity = (float)$quantity;
    if ($quantity <= 0) return 0.0;
    $unit_cost = negative_stock_estimate_cost($conn, (int)$user_id, (int)$product_id, (string)$variant_name);
    // quantity keeps the amount sold without stock (negative); remaining_quantity moves to 0 as it is filled.
    $remaining = -$quantity;
    $date = date('Y-m-d');
    $stmt = mysqli_prepare($conn, "INSERT INTO stock_batches (user_id, branch_id, product_id, variant_name, source_type, source_id, source_no, quantity, remaining_quantity, unit_cost, batch_date)
        VALUES (?, ?, ?, ?, 'stock_shortage', ?, ?, ?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, 'iiisisddds', $user_id, $branch_id, $product_id, $variant_name, $invoice_item_id, $source_no, $remaining, $remaining, $unit_cost, $date);
    if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Could not record the zero-stock sale.');
    $batch_id = (int)mysqli_insert_id($conn);
    $total = $quantity * $unit_cost;
    $alloc = mysqli_prepare($conn, 'INSERT INTO invoice_item_allocations (invoice_item_id, stock_batch_id, quantity, unit_cost, total_cost) VALUES (?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($alloc, 'iiddd', $invoice_item_id, $batch_id, $quantity, $unit_cost, $total);
    if (!mysqli_stmt_execute($alloc)) throw new RuntimeException('Could not record the zero-stock sale.');
    return $total;
}

/*
 * Fills open shortages of one product / variant at one branch from the stock there (oldest
 * shortage first, FIFO batches). Call inside the transaction that brought the stock in.
 */
function negative_stock_settle($conn, $user_id, $branch_id, $product_id, $variant_name = '')
{
    $user_id = (int)$user_id;
    $branch_id = (int)$branch_id;
    $product_id = (int)$product_id;
    $variant_name = trim((string)$variant_name);
    if ($user_id <= 0 || $branch_id <= 0 || $product_id <= 0) return;

    $find_shortage = mysqli_prepare($conn, "SELECT id, source_id, remaining_quantity, unit_cost FROM stock_batches
        WHERE user_id=? AND branch_id=? AND product_id=? AND variant_name=? AND source_type='stock_shortage' AND remaining_quantity < -0.0001
        ORDER BY id ASC LIMIT 1 FOR UPDATE");
    $find_stock = mysqli_prepare($conn, "SELECT id, remaining_quantity, unit_cost FROM stock_batches
        WHERE user_id=? AND branch_id=? AND product_id=? AND variant_name=? AND source_type<>'stock_shortage' AND remaining_quantity > 0.0001
        ORDER BY COALESCE(batch_date, DATE(created_at)) ASC, id ASC LIMIT 1 FOR UPDATE");
    if (!$find_shortage || !$find_stock) return;

    for ($guard = 0; $guard < 500; $guard++) {
        mysqli_stmt_bind_param($find_shortage, 'iiis', $user_id, $branch_id, $product_id, $variant_name);
        mysqli_stmt_execute($find_shortage);
        $shortage = mysqli_fetch_assoc(mysqli_stmt_get_result($find_shortage));
        if (!$shortage) break;
        mysqli_stmt_bind_param($find_stock, 'iiis', $user_id, $branch_id, $product_id, $variant_name);
        mysqli_stmt_execute($find_stock);
        $batch = mysqli_fetch_assoc(mysqli_stmt_get_result($find_stock));
        if (!$batch) break;

        $qty = min(-(float)$shortage['remaining_quantity'], (float)$batch['remaining_quantity']);
        $shortage_id = (int)$shortage['id'];
        $batch_id = (int)$batch['id'];
        $item_id = (int)$shortage['source_id'];
        $real_cost = (float)$batch['unit_cost'];
        $estimate = (float)$shortage['unit_cost'];
        $line_cost = $qty * $real_cost;
        $cost_change = $qty * ($real_cost - $estimate);

        mysqli_query($conn, "UPDATE stock_batches SET remaining_quantity=remaining_quantity-{$qty} WHERE id={$batch_id}");
        mysqli_query($conn, "UPDATE stock_batches SET remaining_quantity=remaining_quantity+{$qty} WHERE id={$shortage_id}");
        // The invoice line's cost: this part now comes from the real batch instead of the estimate.
        mysqli_query($conn, "UPDATE invoice_item_allocations SET quantity=quantity-{$qty}, total_cost=quantity*unit_cost WHERE invoice_item_id={$item_id} AND stock_batch_id={$shortage_id}");
        mysqli_query($conn, "DELETE FROM invoice_item_allocations WHERE invoice_item_id={$item_id} AND stock_batch_id={$shortage_id} AND quantity <= 0.0001");
        $alloc = mysqli_prepare($conn, 'INSERT INTO invoice_item_allocations (invoice_item_id, stock_batch_id, quantity, unit_cost, total_cost) VALUES (?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($alloc, 'iiddd', $item_id, $batch_id, $qty, $real_cost, $line_cost);
        mysqli_stmt_execute($alloc);
        mysqli_query($conn, "UPDATE invoice_items SET cost_amount=cost_amount+(" . round($cost_change, 4) . ") WHERE id={$item_id}");
    }
}

// Same, for every product / variant / branch with open shortages that has stock (used after
// stock is put back without a new batch, e.g. an invoice edited or deleted).
function negative_stock_settle_keys($conn, $user_id, array $keys)
{
    foreach ($keys as $key) {
        negative_stock_settle($conn, $user_id, (int)$key[0], (int)$key[1], (string)$key[2]);
    }
}

// True when the company has any shortage history (the report then stays reachable after the setting is turned off).
function negative_stock_has_history($conn, $user_id)
{
    $row = mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM stock_batches WHERE user_id=" . (int)$user_id . " AND source_type='stock_shortage' LIMIT 1"));
    return (bool)$row;
}

// Amount sold without stock at a branch and not yet filled (shown as stock below zero).
function negative_stock_outstanding($conn, $user_id, $product_id, $branch_id, $variant_name = '')
{
    $stmt = mysqli_prepare($conn, "SELECT COALESCE(-SUM(remaining_quantity), 0) FROM stock_batches WHERE user_id=? AND product_id=? AND branch_id=? AND variant_name=? AND source_type='stock_shortage' AND remaining_quantity < 0");
    $user_id = (int)$user_id; $product_id = (int)$product_id; $branch_id = (int)$branch_id; $variant_name = trim((string)$variant_name);
    mysqli_stmt_bind_param($stmt, 'iiis', $user_id, $product_id, $branch_id, $variant_name);
    mysqli_stmt_execute($stmt);
    return (float)(mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0] ?? 0);
}
