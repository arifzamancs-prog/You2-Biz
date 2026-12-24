<?php

/*
 * Route Sales (wholesale van / route distribution) for Inventory & Sales ('Stock Product').
 * Off by default; Super Admin turns it on per company (users.route_sales_enabled).
 *
 * The day's sheet (like the paper "দৈনিক কার্য্য প্রতিবেদন"): an SR and a driver (Staff) take goods
 * out on a route. Phase 1 and Phase 2 are what they took; the shops are sold to with ordinary
 * invoices linked to the sheet (made during the day, or entered in the evening from the SR's
 * orders); in the evening the return (good) and damage are counted. Sold = issued − return −
 * damage. Pieces sold but on no shop invoice are sold for cash at the sheet rate: at settlement
 * one walk-in invoice (paid in full into the wallet) is made for them.
 *
 * Stock stays at the sheet's branch while the goods are out; what is out (issued − invoiced −
 * returned − damaged) is reserved, so other sales cannot sell it. Invoices take stock as usual
 * (FIFO). At settlement damage is written off (FIFO, its cost kept on the line),
 * commission (% of the sale value) and expenses are paid from a wallet as expenses, and money the
 * SR did not hand over is a loss now and an SR due that is received later (Other Income).
 *
 * Quantities are kept in pieces; products carry a package size (pieces per carton) and are shown
 * as "5 Ctn 12 Pcs".
 */

require_once __DIR__ . '/project_package_helper.php';

function route_sales_schema($conn)
{
    if (function_exists('schema_once') && !schema_once('route_sales_schema')) return;
    $columns = [
        ['users', 'route_sales_enabled', 'TINYINT(1) NOT NULL DEFAULT 0'],
        ['products', 'package_size', 'INT NULL DEFAULT NULL'],
        ['invoices', 'route_sheet_id', 'INT NULL DEFAULT NULL'],
    ];
    foreach ($columns as [$table, $column, $type]) {
        $check = mysqli_query($conn, "SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");
        if ($check && mysqli_num_rows($check) === 0) mysqli_query($conn, "ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$type}");
    }
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS route_sheets (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        branch_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        sheet_no VARCHAR(40) NOT NULL,
        sheet_date DATE NOT NULL,
        sr_staff_id INT NOT NULL DEFAULT 0,
        driver_staff_id INT NOT NULL DEFAULT 0,
        route_name VARCHAR(150) NOT NULL DEFAULT '',
        status VARCHAR(20) NOT NULL DEFAULT 'open',
        commission_pct DECIMAL(6,2) NOT NULL DEFAULT 0,
        commission_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
        expense_total DECIMAL(15,2) NOT NULL DEFAULT 0,
        sale_value DECIMAL(15,2) NOT NULL DEFAULT 0,
        invoice_total DECIMAL(15,2) NOT NULL DEFAULT 0,
        collected_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
        cash_short DECIMAL(15,2) NOT NULL DEFAULT 0,
        shortage_value DECIMAL(15,2) NOT NULL DEFAULT 0,
        sr_due DECIMAL(15,2) NOT NULL DEFAULT 0,
        sr_due_paid DECIMAL(15,2) NOT NULL DEFAULT 0,
        wallet_id INT NOT NULL DEFAULT 0,
        notes TEXT NULL,
        created_by INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        settled_at DATETIME NULL,
        UNIQUE KEY uq_route_sheet_no (user_id, sheet_no),
        KEY idx_route_sheet_date (user_id, sheet_date),
        KEY idx_route_sheet_status (user_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS route_sheet_lines (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sheet_id INT NOT NULL,
        product_id INT NOT NULL,
        phase1_qty INT NOT NULL DEFAULT 0,
        phase2_qty INT NOT NULL DEFAULT 0,
        return_qty INT NOT NULL DEFAULT 0,
        damage_qty INT NOT NULL DEFAULT 0,
        shortage_qty INT NOT NULL DEFAULT 0,
        rate DECIMAL(15,2) NOT NULL DEFAULT 0,
        writeoff_cost DECIMAL(15,2) NOT NULL DEFAULT 0,
        UNIQUE KEY uq_route_line (sheet_id, product_id),
        KEY idx_route_line_product (product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS route_sheet_expenses (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sheet_id INT NOT NULL,
        title VARCHAR(150) NOT NULL,
        amount DECIMAL(15,2) NOT NULL DEFAULT 0,
        expense_id INT NOT NULL DEFAULT 0,
        KEY idx_route_expense_sheet (sheet_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// Is Route Sales on for this company (Super Admin setting; Inventory & Sales only)? Read only:
// it runs inside invoice transactions (the column is made by route_sales_schema()).
function route_sales_enabled($conn, $user_id)
{
    static $cache = [];
    $user_id = (int)$user_id;
    if ($user_id <= 0) return false;
    if (array_key_exists($user_id, $cache)) return $cache[$user_id];
    if (project_package_company_type($conn, $user_id) !== 'Stock Product') return $cache[$user_id] = false;
    $column = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'route_sales_enabled'");
    if (!$column || mysqli_num_rows($column) === 0) return $cache[$user_id] = false;
    $row = mysqli_fetch_row(mysqli_query($conn, "SELECT route_sales_enabled FROM users WHERE id={$user_id} LIMIT 1"));
    return $cache[$user_id] = (int)($row[0] ?? 0) === 1;
}

// "5 Ctn 12 Pcs" (or just "12 Pcs" without a package size / under one carton).
function route_ctn_pcs($qty, $pack)
{
    $qty = (int)round((float)$qty);
    $pack = (int)$pack;
    $sign = $qty < 0 ? '-' : '';
    $qty = abs($qty);
    if ($pack <= 1) return $sign . $qty . ' Pcs';
    $ctn = intdiv($qty, $pack);
    $pcs = $qty % $pack;
    if ($ctn === 0) return $sign . $pcs . ' Pcs';
    return $sign . $ctn . ' Ctn' . ($pcs ? ' ' . $pcs . ' Pcs' : '');
}

// [ctn, pcs] parts of a quantity in pieces.
function route_split($qty, $pack)
{
    $qty = max(0, (int)round((float)$qty));
    $pack = (int)$pack;
    if ($pack <= 1) return [0, $qty];
    return [intdiv($qty, $pack), $qty % $pack];
}

function route_sheet_get($conn, $user_id, $sheet_id)
{
    $row = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT rs.*, sr.name AS sr_name, dr.name AS driver_name, COALESCE(NULLIF(b.branch_name, \'\'), \'Head Office\') AS branch_name
        FROM route_sheets rs
        LEFT JOIN staff sr ON sr.id = rs.sr_staff_id AND sr.user_id = rs.user_id
        LEFT JOIN staff dr ON dr.id = rs.driver_staff_id AND dr.user_id = rs.user_id
        LEFT JOIN branches b ON b.id = rs.branch_id
        WHERE rs.id=' . (int)$sheet_id . ' AND rs.user_id=' . (int)$user_id . ' LIMIT 1'));
    return $row ?: null;
}

// Pieces invoiced from a sheet, per product: [product_id => ['qty' => sold incl. free, 'free' => pieces at 0, 'value' => amount]].
function route_sheet_invoiced($conn, $sheet_id)
{
    $out = [];
    $result = mysqli_query($conn, "SELECT ii.product_id, SUM(ii.quantity) qty, SUM(CASE WHEN ii.unit_price <= 0 THEN ii.quantity ELSE 0 END) free_qty, SUM(ii.total_price) value
        FROM invoice_items ii INNER JOIN invoices i ON i.id = ii.invoice_id
        WHERE i.route_sheet_id=" . (int)$sheet_id . " AND COALESCE(i.accounting_status,'posted')='posted'
        GROUP BY ii.product_id");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $out[(int)$row['product_id']] = ['qty' => (int)round((float)$row['qty']), 'free' => (int)round((float)$row['free_qty']), 'value' => (float)$row['value']];
    }
    return $out;
}

// The sheet's lines with the figures worked out (issued, invoiced, sold, expected left …).
function route_sheet_rows($conn, $user_id, $sheet)
{
    $lines = [];
    $result = mysqli_query($conn, 'SELECT * FROM route_sheet_lines WHERE sheet_id=' . (int)$sheet['id']);
    while ($result && ($row = mysqli_fetch_assoc($result))) $lines[(int)$row['product_id']] = $row;
    $invoiced = route_sheet_invoiced($conn, (int)$sheet['id']);
    $rows = [];
    // Every active stock product (in name order), so the sheet reads like the paper; settled
    // sheets show only the products that were on it.
    $settled = ($sheet['status'] ?? 'open') === 'settled';
    $sql = "SELECT p.id, p.product_name, p.sku, p.sale_price, COALESCE(p.package_size, 0) AS package_size
        FROM products p INNER JOIN product_categories c ON c.id = p.category_id AND c.category_type = 'stock_product'
        WHERE p.user_id=" . (int)$user_id . ($settled ? '' : " AND p.status='active'") . " ORDER BY p.product_name";
    $products = mysqli_query($conn, $sql);
    while ($products && ($p = mysqli_fetch_assoc($products))) {
        $pid = (int)$p['id'];
        $line = $lines[$pid] ?? null;
        $inv = $invoiced[$pid] ?? ['qty' => 0, 'free' => 0, 'value' => 0.0];
        if ($settled && !$line && !$inv['qty']) continue;
        $issued = (int)($line['phase1_qty'] ?? 0) + (int)($line['phase2_qty'] ?? 0);
        $return = (int)($line['return_qty'] ?? 0);
        $damage = (int)($line['damage_qty'] ?? 0);
        $sold = $issued - $return - $damage;
        $rate = $line ? (float)$line['rate'] : (float)$p['sale_price'];
        $rows[] = [
            'product_id' => $pid,
            'product_name' => $p['product_name'],
            'sku' => $p['sku'],
            'pack' => (int)$p['package_size'],
            'phase1' => (int)($line['phase1_qty'] ?? 0),
            'phase2' => (int)($line['phase2_qty'] ?? 0),
            'issued' => $issued,
            'invoiced' => $inv['qty'],
            'free' => $inv['free'],
            'invoiced_value' => $inv['value'],
            'return' => $return,
            'damage' => $damage,
            'sold' => $sold,
            // What should still be with the SR before the return is counted.
            'left' => $issued - $inv['qty'],
            'shortage' => $settled ? (int)($line['shortage_qty'] ?? 0) : max(0, $sold - $inv['qty']),
            'rate' => $rate,
            // Sold for money (free pieces are worth nothing): the invoices plus the short pieces.
            'value' => max(0, $sold - $inv['free']) * $rate,
            'has_line' => (bool)$line,
        ];
    }
    return $rows;
}

// Pieces of a product out on open sheets of a branch (reserved). $except_sheet: the sheet an
// invoice is being made for (its own goods are what it sells).
function route_sales_reserved_qty($conn, $user_id, $product_id, $branch_id, $except_sheet = 0)
{
    static $ready = null;
    if ($ready === null) {
        $table = mysqli_query($conn, "SHOW TABLES LIKE 'route_sheets'");
        $ready = $table && mysqli_num_rows($table) > 0;
    }
    if (!$ready) return 0.0;
    $user_id = (int)$user_id; $product_id = (int)$product_id; $branch_id = (int)$branch_id; $except_sheet = (int)$except_sheet;
    $row = mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(GREATEST(0, l.phase1_qty + l.phase2_qty - l.return_qty - l.damage_qty - COALESCE((
            SELECT SUM(ii.quantity) FROM invoice_items ii INNER JOIN invoices i ON i.id = ii.invoice_id
            WHERE i.route_sheet_id = rs.id AND ii.product_id = l.product_id AND COALESCE(i.accounting_status,'posted')='posted'), 0))), 0)
        FROM route_sheets rs INNER JOIN route_sheet_lines l ON l.sheet_id = rs.id
        WHERE rs.user_id={$user_id} AND rs.branch_id={$branch_id} AND rs.status='open' AND l.product_id={$product_id}" . ($except_sheet > 0 ? " AND rs.id<>{$except_sheet}" : '')));
    return (float)($row[0] ?? 0);
}

// The sheet an invoice is being made / saved for (Add Invoice on a sheet), else 0.
function route_sales_current_sheet()
{
    return (int)($GLOBALS['route_sheet_current'] ?? 0);
}

// Is this sheet no already used by the company?
function route_sheet_no_taken($conn, $user_id, $no)
{
    $row = mysqli_fetch_row(mysqli_query($conn, 'SELECT COUNT(*) FROM route_sheets WHERE user_id=' . (int)$user_id . " AND sheet_no='" . mysqli_real_escape_string($conn, (string)$no) . "'"));
    return (int)($row[0] ?? 0) > 0;
}

// Suggested next sheet no: the last sheet's no with its ending number + 1 (keeps the zeros:
// "DS-0012" → "DS-0013", "105" → "106"); "1" for the first sheet. The user may type another.
function route_sheet_new_no($conn, $user_id)
{
    $row = mysqli_fetch_row(mysqli_query($conn, 'SELECT sheet_no FROM route_sheets WHERE user_id=' . (int)$user_id . ' ORDER BY id DESC LIMIT 1'));
    $last = trim((string)($row[0] ?? ''));
    if ($last === '') $last = '0';
    if (!preg_match('/^(.*?)(\d+)$/', $last, $m)) $m = [$last, $last . '-', '0'];
    $num = $m[2];
    for ($i = 0; $i < 500; $i++) {
        $num = str_pad((string)((int)$num + 1), strlen($m[2]), '0', STR_PAD_LEFT);
        $no = $m[1] . $num;
        if (!route_sheet_no_taken($conn, $user_id, $no)) return $no;
    }
    return 'DS-' . date('ymdHis');
}

// Write off pieces of a product at a branch (damage / shortage), oldest batches first. Returns the cost.
function route_sales_write_off($conn, $user_id, $branch_id, $product_id, $qty)
{
    $qty = (float)$qty;
    if ($qty <= 0) return 0.0;
    $user_id = (int)$user_id; $branch_id = (int)$branch_id; $product_id = (int)$product_id;
    $result = mysqli_query($conn, "SELECT id, remaining_quantity, unit_cost FROM stock_batches WHERE user_id={$user_id} AND branch_id={$branch_id} AND product_id={$product_id} AND variant_name='' AND remaining_quantity > 0 ORDER BY COALESCE(batch_date, DATE(created_at)) ASC, id ASC FOR UPDATE");
    $need = $qty; $cost = 0.0;
    while ($need > 0.0001 && $result && ($batch = mysqli_fetch_assoc($result))) {
        $use = min($need, (float)$batch['remaining_quantity']);
        mysqli_query($conn, 'UPDATE stock_batches SET remaining_quantity=remaining_quantity-' . $use . ' WHERE id=' . (int)$batch['id']);
        $cost += $use * (float)$batch['unit_cost'];
        $need -= $use;
    }
    if ($need > 0.0001) throw new RuntimeException('Not enough stock to write off the damage / shortage of a product.');
    if (function_exists('product_sync_current_stock')) product_sync_current_stock($conn, $user_id, $product_id);
    return $cost;
}

// An expense paid from a wallet (commission, sheet expense, cash short). Returns its id.
function route_sales_expense($conn, $user_id, $branch_id, $wallet_id, $category_name, $amount, $note, $staff_id, $sheet_id)
{
    require_once __DIR__ . '/wallet_helper.php';
    require_once __DIR__ . '/transaction_helper.php';
    $amount = round((float)$amount, 2);
    if ($amount <= 0) return 0;
    $user_id = (int)$user_id;
    $stmt = mysqli_prepare($conn, 'SELECT id FROM categories WHERE user_id=? AND category_name=? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 'is', $user_id, $category_name);
    mysqli_stmt_execute($stmt);
    $category_id = (int)(mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0] ?? 0);
    if ($category_id <= 0) {
        $stmt = mysqli_prepare($conn, "INSERT INTO categories (user_id, category_name, status) VALUES (?, ?, 'active')");
        mysqli_stmt_bind_param($stmt, 'is', $user_id, $category_name);
        mysqli_stmt_execute($stmt);
        $category_id = (int)mysqli_insert_id($conn);
    }
    $txn_no = generate_short_unique_txn_no($conn, 'EXP', 'expenses');
    $date = date('Y-m-d');
    $now = date('Y-m-d H:i:s');
    $source = 'route_sheet';
    $receiver = (int)$staff_id > 0 ? 'staff' : '';
    $stmt = mysqli_prepare($conn, "INSERT INTO expenses (txn_no, user_id, branch_id, wallet_id, category_id, staff_id, receiver_type, txn_date, amount, note, source_type, source_id, approval_status, created_by, approved_by, approved_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'approved', ?, ?, ?)");
    $branch_id = (int)$branch_id; $wallet_id = (int)$wallet_id; $staff_id = (int)$staff_id; $sheet_id = (int)$sheet_id;
    mysqli_stmt_bind_param($stmt, 'siiiiissdssiiis', $txn_no, $user_id, $branch_id, $wallet_id, $category_id, $staff_id, $receiver, $date, $amount, $note, $source, $sheet_id, $user_id, $user_id, $now);
    if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Could not save the expense.');
    $expense_id = (int)mysqli_insert_id($conn);
    debit_wallet($conn, $wallet_id, $user_id, $amount);
    record_wallet_transaction($conn, $txn_no, $user_id, $wallet_id, 'expense', $expense_id, $amount, $note, $date);
    return $expense_id;
}

// An invoice of a settled route sheet stays as it was settled: '' when it may change, else why not.
function route_sales_invoice_lock_message($conn, $user_id, $invoice_id)
{
    // Edit Any Invoice (Super Admin): not locked.
    require_once __DIR__ . '/invoice_edit_any_helper.php';
    if (invoice_edit_any_enabled($conn, $user_id)) return '';
    $column = mysqli_query($conn, "SHOW COLUMNS FROM invoices LIKE 'route_sheet_id'");
    if (!$column || mysqli_num_rows($column) === 0) return '';
    $row = mysqli_fetch_row(mysqli_query($conn, 'SELECT rs.sheet_no FROM invoices i INNER JOIN route_sheets rs ON rs.id = i.route_sheet_id WHERE i.id=' . (int)$invoice_id . ' AND i.user_id=' . (int)$user_id . " AND rs.status='settled' LIMIT 1"));
    return $row ? 'This invoice is on settled Distribution Sheet ' . $row[0] . ' and cannot be changed or deleted.' : '';
}
