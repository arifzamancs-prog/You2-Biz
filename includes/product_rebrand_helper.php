<?php
// Products → Re-brand: a quantity of one product (and variant) is turned into another product in
// one branch. The first product's stock goes down there (its oldest batches first, FIFO) and the
// other product's stock goes up there by the same quantity, at the same cost, so the stock value
// and the wallets do not change. Each re-brand is kept (product_rebrands) with the batches it took
// (product_rebrand_items).
require_once __DIR__ . '/fifo_inventory_helper.php';
require_once __DIR__ . '/project_package_helper.php';

// Stock companies (Inventory & Sales, Fashion Retail) with FIFO stock; the administrator, or a
// staff login allowed Products. Not agents.
function product_rebrand_allowed($conn)
{
    $company_id = (int)($_SESSION['user_id'] ?? 0);
    if ($company_id <= 0 || is_super_admin_user() || is_agent_user()) return false;
    if (!fifo_inventory_is_enabled()) return false;
    if (!in_array(project_package_company_type($conn, $company_id), ['Stock Product', 'Fashion house'], true)) return false;
    if (is_manager_user() && !manager_has_permission('products')) return false;
    return true;
}

function product_rebrand_require_access($conn)
{
    if (!product_rebrand_allowed($conn)) {
        http_response_code(403);
        exit('Re-brand is not available for this login.');
    }
}

function product_rebrand_tables($conn)
{
    if (function_exists('schema_once') && !schema_once('product_rebrand_v1')) return;
    ensure_fifo_inventory_tables($conn);
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS product_rebrands (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        branch_id INT NOT NULL,
        rebrand_no VARCHAR(40) NOT NULL,
        from_product_id INT NOT NULL,
        from_variant VARCHAR(100) NOT NULL DEFAULT '',
        to_product_id INT NOT NULL,
        to_variant VARCHAR(100) NOT NULL DEFAULT '',
        quantity DOUBLE NOT NULL DEFAULT 0,
        unit_cost DOUBLE NOT NULL DEFAULT 0,
        total_cost DOUBLE NOT NULL DEFAULT 0,
        to_batch_id INT NOT NULL DEFAULT 0,
        rebrand_date DATE NOT NULL,
        note VARCHAR(500) NOT NULL DEFAULT '',
        request_key VARCHAR(64) NOT NULL,
        created_by INT NOT NULL DEFAULT 0,
        created_by_name VARCHAR(150) NOT NULL DEFAULT '',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_rebrand_key (user_id, request_key),
        KEY idx_rebrand_company (user_id, id),
        KEY idx_rebrand_from (user_id, from_product_id),
        KEY idx_rebrand_to (user_id, to_product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS product_rebrand_items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        rebrand_id INT NOT NULL,
        source_batch_id INT NOT NULL,
        quantity DOUBLE NOT NULL DEFAULT 0,
        unit_cost DOUBLE NOT NULL DEFAULT 0,
        KEY idx_rebrand_items (rebrand_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// Branches a re-brand may be made in: every active branch for the administrator (or a login allowed
// the warehouse); only the branch being worked in for anyone else.
function product_rebrand_branches($conn, $company_id)
{
    $company_id = (int)$company_id;
    $rows = [];
    $res = mysqli_query($conn, "SELECT id, branch_name, is_head_office FROM branches WHERE user_id={$company_id} AND status='active' ORDER BY is_head_office DESC, branch_name ASC");
    while ($res && ($row = mysqli_fetch_assoc($res))) $rows[(int)$row['id']] = $row;
    $any = !is_manager_user() || (stock_can_manage_warehouse($conn) && manager_has_permission('warehouse'));
    if (!$any) {
        $own = (int)selected_branch_id($conn, true);
        $rows = isset($rows[$own]) ? [$own => $rows[$own]] : [];
    }
    return $rows;
}

// Stock products of the company (active), for the two product lists.
function product_rebrand_products($conn, $company_id)
{
    $company_id = (int)$company_id;
    $rows = [];
    $res = mysqli_query($conn, "SELECT p.id, p.product_name, p.sku, COALESCE(p.sub_category,'') AS brand FROM products p INNER JOIN product_categories c ON c.id=p.category_id
        WHERE p.user_id={$company_id} AND p.status='active' AND c.category_type='stock_product' ORDER BY p.product_name ASC, p.id ASC");
    while ($res && ($row = mysqli_fetch_assoc($res))) $rows[] = $row;
    return $rows;
}

// Stock of a product in a branch less what pending invoices there hold.
function product_rebrand_available($conn, $company_id, $branch_id, $product_id, $variant)
{
    $company_id = (int)$company_id;
    $branch_id = (int)$branch_id;
    $product_id = (int)$product_id;
    $variant_sql = mysqli_real_escape_string($conn, (string)$variant);
    $reserved = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COALESCE(SUM(ii.quantity),0) AS qty FROM invoice_items ii INNER JOIN invoices i ON i.id=ii.invoice_id
        WHERE i.user_id={$company_id} AND i.branch_id={$branch_id} AND i.accounting_status='pending' AND ii.product_id={$product_id} AND COALESCE(ii.variant_name,'')='{$variant_sql}' AND ii.quantity>0"));
    return max(0, fifo_inventory_get_available_stock($conn, $company_id, $product_id, $branch_id, (string)$variant) - (float)($reserved['qty'] ?? 0));
}

// A product's variants (none: one entry '') with what can be re-branded of each in the branch.
function product_rebrand_variants($conn, $company_id, $branch_id, $product_id)
{
    $names = product_variant_names($conn, (int)$product_id, (int)$company_id);
    if (!$names) $names = [''];
    $out = [];
    foreach ($names as $name) {
        $out[] = ['name' => (string)$name, 'stock' => round(product_rebrand_available($conn, $company_id, $branch_id, $product_id, $name), 4)];
    }
    return $out;
}

function product_rebrand_next_no($conn, $company_id)
{
    $prefix = 'RB-' . date('dmy') . '-';
    $like = mysqli_real_escape_string($conn, $prefix) . '%';
    $max = 0;
    $res = mysqli_query($conn, 'SELECT rebrand_no FROM product_rebrands WHERE user_id=' . (int)$company_id . " AND rebrand_no LIKE '{$like}'");
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        if (preg_match('/-(\d+)$/', (string)$row['rebrand_no'], $m)) $max = max($max, (int)$m[1]);
    }
    return $prefix . ($max + 1);
}

// Saves a re-brand; returns its id. Throws RuntimeException with a message for the user.
function product_rebrand_save($conn, $company_id, array $in)
{
    $company_id = (int)$company_id;
    $branch_id = (int)($in['branch_id'] ?? 0);
    $from_id = (int)($in['from_product_id'] ?? 0);
    $to_id = (int)($in['to_product_id'] ?? 0);
    $from_variant = trim((string)($in['from_variant'] ?? ''));
    $to_variant = trim((string)($in['to_variant'] ?? ''));
    $qty = (float)($in['quantity'] ?? 0);
    $date = (string)($in['rebrand_date'] ?? '');
    $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 500);
    $key = (string)($in['request_key'] ?? '');

    if (!preg_match('/^[a-f0-9]{32,64}$/', $key)) throw new RuntimeException('The page expired. Please try again.');
    if (!isset(product_rebrand_branches($conn, $company_id)[$branch_id])) throw new RuntimeException('Select the branch.');
    if ($from_id <= 0 || $to_id <= 0) throw new RuntimeException('Select both products.');
    if ($from_id === $to_id && $from_variant === $to_variant) throw new RuntimeException('Select two different products.');
    if (!is_finite($qty) || $qty <= 0 || floor($qty) != $qty) throw new RuntimeException('Enter a whole quantity more than 0.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) $date = date('Y-m-d');

    mysqli_begin_transaction($conn);
    try {
        $stmt = mysqli_prepare($conn, 'SELECT id FROM product_rebrands WHERE user_id=? AND request_key=? LIMIT 1');
        mysqli_stmt_bind_param($stmt, 'is', $company_id, $key);
        mysqli_stmt_execute($stmt);
        $dup = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        if ($dup) { mysqli_commit($conn); return (int)$dup['id']; }

        foreach ([$from_id, $to_id] as $pid) {
            $ok = mysqli_fetch_assoc(mysqli_query($conn, "SELECT p.id FROM products p INNER JOIN product_categories c ON c.id=p.category_id
                WHERE p.id={$pid} AND p.user_id={$company_id} AND p.status='active' AND c.category_type='stock_product' FOR UPDATE"));
            if (!$ok) throw new RuntimeException('Stock product not found.');
        }
        if (!product_variant_is_valid($conn, $from_id, $company_id, $from_variant) || !product_variant_is_valid($conn, $to_id, $company_id, $to_variant)) {
            throw new RuntimeException('Select a valid variant.');
        }
        $available = product_rebrand_available($conn, $company_id, $branch_id, $from_id, $from_variant);
        if ($qty > $available + 0.0001) throw new RuntimeException('Not enough stock in this branch: ' . rtrim(rtrim(number_format($available, 4, '.', ''), '0'), '.') . ' available.');

        $no = product_rebrand_next_no($conn, $company_id);
        $actor = (int)($_SESSION['login_user_id'] ?? $company_id);
        $actor_name = mb_substr(trim((string)($_SESSION['login_name'] ?? '')), 0, 150);
        $stmt = mysqli_prepare($conn, 'INSERT INTO product_rebrands(user_id,branch_id,rebrand_no,from_product_id,from_variant,to_product_id,to_variant,quantity,rebrand_date,note,request_key,created_by,created_by_name) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        mysqli_stmt_bind_param($stmt, 'iisisisdsssis', $company_id, $branch_id, $no, $from_id, $from_variant, $to_id, $to_variant, $qty, $date, $note, $key, $actor, $actor_name);
        mysqli_stmt_execute($stmt);
        $id = (int)mysqli_insert_id($conn);

        // Out of the first product: its oldest batches in the branch first.
        $variant_sql = mysqli_real_escape_string($conn, $from_variant);
        $batches = mysqli_query($conn, "SELECT id, remaining_quantity, unit_cost FROM stock_batches WHERE user_id={$company_id} AND product_id={$from_id} AND branch_id={$branch_id} AND variant_name='{$variant_sql}' AND remaining_quantity>0 ORDER BY COALESCE(batch_date,DATE(created_at)), id FOR UPDATE");
        $needed = $qty;
        $total_cost = 0.0;
        while ($batch = mysqli_fetch_assoc($batches)) {
            if ($needed < 0.0001) break;
            $take = min($needed, (float)$batch['remaining_quantity']);
            $cost = (float)$batch['unit_cost'];
            $stmt = mysqli_prepare($conn, 'UPDATE stock_batches SET remaining_quantity=remaining_quantity-? WHERE id=? AND remaining_quantity>=?');
            $bid = (int)$batch['id'];
            mysqli_stmt_bind_param($stmt, 'did', $take, $bid, $take);
            mysqli_stmt_execute($stmt);
            if (mysqli_stmt_affected_rows($stmt) !== 1) throw new RuntimeException('The stock changed meanwhile. Please try again.');
            $stmt = mysqli_prepare($conn, 'INSERT INTO product_rebrand_items(rebrand_id,source_batch_id,quantity,unit_cost) VALUES (?,?,?,?)');
            mysqli_stmt_bind_param($stmt, 'iidd', $id, $bid, $take, $cost);
            mysqli_stmt_execute($stmt);
            $total_cost += $take * $cost;
            $needed -= $take;
        }
        if ($needed > 0.0001) throw new RuntimeException('Not enough stock in this branch.');

        // Into the other product: one batch in the same branch at the same (average) cost.
        $unit_cost = round($total_cost / $qty, 4);
        if (!fifo_inventory_create_batch($conn, $company_id, $to_id, $qty, $unit_cost, 'rebrand', $id, $no, $date, $branch_id, $to_variant)) {
            throw new RuntimeException('The stock could not be added to the new product.');
        }
        $to_batch = fifo_inventory_last_batch_id();
        $total_cost = round($total_cost, 2);
        $stmt = mysqli_prepare($conn, 'UPDATE product_rebrands SET unit_cost=?, total_cost=?, to_batch_id=? WHERE id=?');
        mysqli_stmt_bind_param($stmt, 'ddii', $unit_cost, $total_cost, $to_batch, $id);
        mysqli_stmt_execute($stmt);

        product_sync_current_stock($conn, $company_id, $from_id);
        product_sync_current_stock($conn, $company_id, $to_id);
        mysqli_commit($conn);
        return $id;
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        throw $e;
    }
}

// History rows (newest first): $q searches the number, both products, codes, branch and note.
function product_rebrand_rows($conn, $company_id, $q, $offset, $limit)
{
    $company_id = (int)$company_id;
    $where = 'r.user_id=' . $company_id;
    $q = trim((string)$q);
    if ($q !== '') {
        foreach (preg_split('/\s+/', $q) as $word) {
            $w = mysqli_real_escape_string($conn, '%' . addcslashes($word, '%_\\') . '%');
            // One collation for the joined columns (tables differ), case ignored.
            $where .= " AND CONVERT(CONCAT_WS(' ', r.rebrand_no, fp.product_name, fp.sku, r.from_variant, tp.product_name, tp.sku, r.to_variant, b.branch_name, r.note, r.created_by_name) USING utf8mb4) COLLATE utf8mb4_general_ci LIKE '{$w}'";
        }
    }
    $sql = "SELECT r.*, fp.product_name AS from_name, fp.sku AS from_sku, tp.product_name AS to_name, tp.sku AS to_sku, b.branch_name
        FROM product_rebrands r
        LEFT JOIN products fp ON fp.id=r.from_product_id
        LEFT JOIN products tp ON tp.id=r.to_product_id
        LEFT JOIN branches b ON b.id=r.branch_id
        WHERE {$where} ORDER BY r.id DESC LIMIT " . max(0, (int)$offset) . ', ' . (max(1, min(100, (int)$limit)) + 1);
    $rows = [];
    $res = mysqli_query($conn, $sql);
    while ($res && ($row = mysqli_fetch_assoc($res))) $rows[] = $row;
    $more = count($rows) > (int)$limit;
    if ($more) array_pop($rows);
    return ['rows' => $rows, 'more' => $more];
}
