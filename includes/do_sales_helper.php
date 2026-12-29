<?php
/*
 * Create Invoice(DO) — Delivery Order sales (Inventory & Sales; Super Admin turns it on per company).
 * A DO is a vendor purchase with its own DO No. (typed freely, unique in the company): the DO is the
 * parent of its products. Selling picks one or more DOs for a customer: their products and
 * quantities come in fixed (a DO is always sold whole, once); each line's sale price comes from the
 * Sale Price given on the DO purchase and can be changed. The purchase price stays hidden (eye).
 * Both sides go through the normal engines, so stock, vendor / customer dues and wallets work as
 * usual: the purchase through purchases/save_purchase.php, the sale through sales/save_invoice.php
 * (each has a small DO hook). A DO's stock sits where purchases land (Main Warehouse when Multi
 * Branch); on the sale it is moved to the selling branch first.
 * Columns: users.do_sales_enabled; purchases.do_no, purchases.do_invoice_id (the sale, while that
 * invoice exists); purchase_items.do_sale_price; invoices.do_nos (shown on the invoice).
 */

if (!function_exists('project_package_company_type')) require_once __DIR__ . '/project_package_helper.php';

// Columns. Never inside a transaction (ALTER TABLE would commit it).
function do_sales_schema($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    $add = static function ($table, $column, $definition) use ($conn) {
        $found = mysqli_query($conn, "SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");
        if ($found && mysqli_num_rows($found) === 0) mysqli_query($conn, "ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
    };
    $add('users', 'do_sales_enabled', 'TINYINT(1) NOT NULL DEFAULT 0');
    $add('purchases', 'do_no', 'VARCHAR(60) NULL DEFAULT NULL');
    $add('purchases', 'do_invoice_id', 'INT NULL DEFAULT NULL');
    $add('purchase_items', 'do_sale_price', 'DECIMAL(15,2) NULL DEFAULT NULL');
    $add('invoices', 'do_nos', 'VARCHAR(255) NULL DEFAULT NULL');
    $index = mysqli_query($conn, "SHOW INDEX FROM purchases WHERE Key_name='idx_purchase_do_no'");
    if ($index && mysqli_num_rows($index) === 0) mysqli_query($conn, 'ALTER TABLE purchases ADD INDEX idx_purchase_do_no (user_id, do_no)');
}

// Is Create Invoice(DO) on for this company? (Inventory & Sales only.) No column yet = off.
function do_sales_enabled($conn, $user_id)
{
    static $cache = [];
    $user_id = (int)$user_id;
    if ($user_id <= 0) return false;
    if (array_key_exists($user_id, $cache)) return $cache[$user_id];
    if (project_package_company_type($conn, $user_id) !== 'Stock Product') return $cache[$user_id] = false;
    try {
        $result = mysqli_query($conn, "SELECT do_sales_enabled FROM users WHERE id={$user_id} LIMIT 1");
        $row = $result ? mysqli_fetch_row($result) : null;
        return $cache[$user_id] = $row && (int)$row[0] === 1;
    } catch (Throwable $e) {
        return $cache[$user_id] = false;
    }
}

function do_sales_clean_no($value)
{
    return mb_substr(trim(preg_replace('/\s+/', ' ', (string)$value)), 0, 60);
}

// Is this DO No. already used in the company? (Any DO purchase.)
function do_sales_no_taken($conn, $user_id, $do_no)
{
    $stmt = mysqli_prepare($conn, 'SELECT COUNT(*) FROM purchases WHERE user_id=? AND do_no=?');
    $user_id = (int)$user_id;
    mysqli_stmt_bind_param($stmt, 'is', $user_id, $do_no);
    mysqli_stmt_execute($stmt);
    return (int)mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0] > 0;
}

/*
 * DOs (newest first) with the vendor, totals and the sale: status 'sold' while its invoice exists
 * (an invoice deleted puts the DO back to 'available'). $filters: status, q, from, to.
 */
function do_sales_list($conn, $user_id, array $filters = [], $limit = 0)
{
    $user_id = (int)$user_id;
    $where = "p.user_id={$user_id} AND p.do_no IS NOT NULL AND p.do_no<>''";
    $types = '';
    $params = [];
    $status = (string)($filters['status'] ?? '');
    if ($status === 'sold') $where .= ' AND i.id IS NOT NULL';
    if ($status === 'available') $where .= ' AND i.id IS NULL';
    foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
        $date = (string)($filters[$key] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { $where .= " AND p.purchase_date{$op}?"; $types .= 's'; $params[] = $date; }
    }
    $q = trim((string)($filters['q'] ?? ''));
    if ($q !== '') {
        $where .= ' AND (p.do_no LIKE ? OR p.purchase_no LIKE ? OR s.supplier_name LIKE ? OR i.invoice_no LIKE ? OR i.customer_name LIKE ?)';
        $like = '%' . $q . '%';
        $types .= 'sssss';
        array_push($params, $like, $like, $like, $like, $like);
    }
    $sql = "SELECT p.id, p.do_no, p.purchase_no, p.purchase_date, p.branch_id, p.total_amount, p.paid_amount, p.due_amount, p.supplier_id,
                s.supplier_name, s.supplier_code,
                i.id AS invoice_id, i.invoice_no, i.invoice_date, i.customer_id, i.customer_name, i.total_amount AS sale_total, i.accounting_status AS sale_status,
                (SELECT GROUP_CONCAT(CONCAT(COALESCE(pr.product_name,'Product'), IF(pi.variant_name<>'', CONCAT(' (', pi.variant_name, ')'), ''), ' × ', pi.quantity) ORDER BY pi.id SEPARATOR ', ')
                   FROM purchase_items pi LEFT JOIN products pr ON pr.id=pi.product_id WHERE pi.purchase_id=p.id) AS products_text,
                (SELECT COALESCE(SUM(pi.quantity),0) FROM purchase_items pi WHERE pi.purchase_id=p.id) AS total_qty,
                (SELECT COALESCE(SUM(pi.quantity * COALESCE(pi.do_sale_price, pi.unit_cost)),0) FROM purchase_items pi WHERE pi.purchase_id=p.id) AS sale_value
            FROM purchases p
            LEFT JOIN suppliers s ON s.id=p.supplier_id AND s.user_id=p.user_id
            LEFT JOIN invoices i ON i.id=p.do_invoice_id AND i.user_id=p.user_id
            WHERE {$where}
            ORDER BY p.id DESC" . ((int)$limit > 0 ? ' LIMIT ' . (int)$limit : '');
    $stmt = mysqli_prepare($conn, $sql);
    if ($types !== '') mysqli_stmt_bind_param($stmt, $types, ...$params);
    mysqli_stmt_execute($stmt);
    return mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
}

/*
 * The product lines of the given DOs: [purchase_id => [lines]]. Each line: product, variant, qty,
 * purchase price (unit_cost) and sale price (the DO's Sale Price, else the product's sale price).
 * $only_available: only DOs not sold yet. $for_update: locks the DO rows (inside a transaction).
 */
function do_sales_lines($conn, $user_id, array $purchase_ids, $only_available = false, $for_update = false)
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $purchase_ids), fn($id) => $id > 0)));
    if (!$ids) return [];
    $user_id = (int)$user_id;
    $id_list = implode(',', $ids);
    $dos = [];
    $result = mysqli_query($conn, "SELECT p.id, p.do_no, p.branch_id, p.do_invoice_id, i.id AS live_invoice
        FROM purchases p LEFT JOIN invoices i ON i.id=p.do_invoice_id AND i.user_id=p.user_id
        WHERE p.user_id={$user_id} AND p.id IN ({$id_list}) AND p.do_no IS NOT NULL AND p.do_no<>''" . ($for_update ? ' FOR UPDATE' : ''));
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        if ($only_available && $row['live_invoice'] !== null) continue;
        $dos[(int)$row['id']] = $row + ['lines' => []];
    }
    if (!$dos) return [];
    $result = mysqli_query($conn, 'SELECT pi.purchase_id, pi.product_id, pi.variant_name, pi.quantity, pi.unit_cost, pi.do_sale_price,
            pr.product_name, pr.sku, pr.sale_price AS product_sale_price
        FROM purchase_items pi LEFT JOIN products pr ON pr.id=pi.product_id
        WHERE pi.purchase_id IN (' . implode(',', array_keys($dos)) . ') ORDER BY pi.purchase_id, pi.id');
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $sale = $row['do_sale_price'] !== null ? (float)$row['do_sale_price'] : (float)$row['product_sale_price'];
        $dos[(int)$row['purchase_id']]['lines'][] = [
            'product_id' => (int)$row['product_id'],
            'variant_name' => (string)$row['variant_name'],
            'name' => (string)($row['product_name'] ?? 'Product') . ((string)$row['variant_name'] !== '' ? ' (' . $row['variant_name'] . ')' : ''),
            'sku' => (string)($row['sku'] ?? ''),
            'qty' => (int)$row['quantity'],
            'cost' => round((float)$row['unit_cost'], 2),
            'price' => round($sale, 2),
        ];
    }
    return $dos;
}

// The DO No.s of an invoice ('' when it is no DO sale). Read-only (prints).
function do_sales_invoice_do_nos($conn, $invoice_id)
{
    try {
        $result = mysqli_query($conn, 'SELECT do_nos FROM invoices WHERE id=' . (int)$invoice_id . ' LIMIT 1');
        $row = $result ? mysqli_fetch_row($result) : null;
        return trim((string)($row[0] ?? ''));
    } catch (Throwable $e) {
        return '';
    }
}

/*
 * The sale hook (sales/save_invoice.php, inside its transaction, before the stock check): the
 * posted lines must be exactly the DOs' products and quantities; the DOs' stock is moved to the
 * selling branch. Returns the DO rows (for do_sales_mark_sold()).
 */
function do_sales_check_sale($conn, $user_id, $branch_id, array $purchase_ids, array $product_ids, array $qtys, array $variant_names, $invoice_no)
{
    $dos = do_sales_lines($conn, $user_id, $purchase_ids, false, true);
    if (count($dos) !== count(array_unique(array_filter(array_map('intval', $purchase_ids))))) throw new Exception('A selected DO was not found.');
    $expected = [];
    foreach ($dos as $do) {
        if ($do['live_invoice'] !== null) throw new Exception('DO ' . $do['do_no'] . ' is already sold.');
        foreach ($do['lines'] as $line) {
            $key = $line['product_id'] . '|' . $line['variant_name'];
            $expected[$key] = ($expected[$key] ?? 0) + $line['qty'];
        }
    }
    $posted = [];
    foreach ($product_ids as $k => $product_id) {
        if ((int)$product_id <= 0) continue;
        $key = (int)$product_id . '|' . trim((string)($variant_names[$k] ?? ''));
        $posted[$key] = ($posted[$key] ?? 0) + (float)($qtys[$k] ?? 0);
    }
    ksort($expected);
    ksort($posted);
    if (array_map('floatval', $expected) != array_map('floatval', $posted)) throw new Exception('A DO is sold whole: its products and quantities cannot be changed.');
    // The DO's stock sits where it was bought: it comes to the selling branch first.
    if (!function_exists('sale_any_branch_move')) require_once __DIR__ . '/sale_any_branch_helper.php';
    foreach ($dos as $do) {
        if ((int)$do['branch_id'] === (int)$branch_id) continue;
        foreach ($do['lines'] as $line) {
            sale_any_branch_move($conn, (int)$user_id, (int)$do['branch_id'], (int)$branch_id, $line['product_id'], $line['variant_name'], $line['qty'], 'DO ' . $do['do_no'] . ': brought for ' . $invoice_no);
        }
    }
    return $dos;
}

// After the invoice is written: the DOs point at it and the invoice shows their DO No.s.
function do_sales_mark_sold($conn, $user_id, $invoice_id, array $dos)
{
    $user_id = (int)$user_id;
    $invoice_id = (int)$invoice_id;
    $ids = implode(',', array_map('intval', array_keys($dos)));
    mysqli_query($conn, "UPDATE purchases SET do_invoice_id={$invoice_id} WHERE user_id={$user_id} AND id IN ({$ids})");
    $nos = mb_substr(implode(', ', array_map(fn($do) => (string)$do['do_no'], $dos)), 0, 255);
    $stmt = mysqli_prepare($conn, 'UPDATE invoices SET do_nos=? WHERE id=? AND user_id=?');
    mysqli_stmt_bind_param($stmt, 'sii', $nos, $invoice_id, $user_id);
    mysqli_stmt_execute($stmt);
}
