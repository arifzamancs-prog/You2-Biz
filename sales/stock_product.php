<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/fifo_inventory_helper.php';
require_once '../includes/product_image_helper.php';
require_once '../includes/project_package_helper.php';
require_once '../includes/product_category_helper.php';
require_once '../includes/pending_invoice_stock_helper.php';
require_once '../includes/variant_split_helper.php';
require_once '../includes/barcode_helper.php';
require_once '../includes/product_purchase_details_helper.php';

$user_id = (int)($_SESSION['user_id'] ?? 0);

if (!in_array(project_package_company_type($conn, $user_id), ['Stock Product', 'Fashion house'], true)) {
    header('Location: create_invoice.php');
    exit;
}

if (is_manager_user() && !manager_has_permission('stock_sales')) {
    http_response_code(403);
    exit('Sales access is required.');
}

variant_split_schema($conn);
$branch_id = selected_branch_id($conn, true);
if ($branch_id <= 0) {
    http_response_code(403);
    exit('Current branch is not configured.');
}

$branch_stmt = mysqli_prepare($conn, 'SELECT branch_name,is_head_office FROM branches WHERE id=? AND user_id=? AND status=\'active\' LIMIT 1');
mysqli_stmt_bind_param($branch_stmt, 'ii', $branch_id, $user_id);
mysqli_stmt_execute($branch_stmt);
$current_branch = mysqli_fetch_assoc(mysqli_stmt_get_result($branch_stmt));

if (!$current_branch) {
    http_response_code(403);
    exit('Current branch is not available.');
}

$current_branch_label = (int)($current_branch['is_head_office'] ?? 0) === 1
    ? 'Head Office'
    : (string)($current_branch['branch_name'] ?? 'Current Branch');

/*
|--------------------------------------------------------------------------
| Branch stock adjustments (Add Stock)
|--------------------------------------------------------------------------
| A branch admin/manager can add stock directly to the current branch or
| reduce it with a negative quantity. Added stock becomes a FIFO batch at the
| product's purchase price; reductions consume the oldest branch batches.
*/
function ensure_branch_stock_adjustment_tables($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS branch_stock_adjustments (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT NOT NULL,
        branch_id BIGINT NOT NULL,
        reference_no VARCHAR(40) NOT NULL,
        note VARCHAR(255) NULL,
        created_by_user_id BIGINT NOT NULL DEFAULT 0,
        created_by_name VARCHAR(150) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_bsa_company_branch (user_id, branch_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS branch_stock_adjustment_items (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        adjustment_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT NOT NULL,
        branch_id BIGINT NOT NULL,
        product_id BIGINT NOT NULL,
        variant_name VARCHAR(100) NOT NULL DEFAULT '',
        quantity DOUBLE NOT NULL,
        unit_cost DOUBLE NOT NULL DEFAULT 0,
        total_cost DOUBLE NOT NULL DEFAULT 0,
        KEY idx_bsai_adjustment (adjustment_id),
        KEY idx_bsai_company_branch (user_id, branch_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
ensure_branch_stock_adjustment_tables($conn);

// The branch's on-hand quantity for one product/variant from FIFO batches. A shortage (sold at
// zero stock) counts too, so a branch at -31 shows -31, as My Stock does (user, 2027-01-02).
function branch_stock_on_hand($conn, $user_id, $branch_id, $product_id, $variant_name)
{
    $stmt = mysqli_prepare($conn, 'SELECT COALESCE(SUM(remaining_quantity),0) AS qty FROM stock_batches WHERE user_id=? AND branch_id=? AND product_id=? AND variant_name=?');
    mysqli_stmt_bind_param($stmt, 'iiis', $user_id, $branch_id, $product_id, $variant_name);
    mysqli_stmt_execute($stmt);
    $qty = (float)(mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['qty'] ?? 0);
    mysqli_stmt_close($stmt);
    return $qty;
}

function branch_stock_product($conn, $user_id, $product_id)
{
    $stmt = mysqli_prepare($conn, "SELECT p.id,p.product_name,p.sku,p.purchase_price FROM products p INNER JOIN product_categories c ON c.id=p.category_id AND c.user_id=p.user_id WHERE p.id=? AND p.user_id=? AND p.status='active' AND c.category_type='stock_product'" . restaurant_catalog_scope_sql($conn, 'p', true) . " LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'ii', $product_id, $user_id);
    mysqli_stmt_execute($stmt);
    $product = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: null;
    mysqli_stmt_close($stmt);
    return $product;
}

function my_stock_show_photo($conn, $user_id)
{
    return project_package_company_type($conn, (int)$user_id) === 'Fashion house';
}

// Purchase Details shown (Product Settings): Model and Brand (the sub category) columns right of
// Product, as on the Products list.
function my_stock_model_brand_columns($conn, $user_id)
{
    return product_purchase_details_enabled() && product_form_option_enabled($conn, (int)$user_id, 'purchase_details');
}

// $offset / $limit: the part of the list to build (the page shows the first 50; the rest come in
// the background, see the rows_offset part below). $meta gets ['total', 'next'].
function my_stock_rows_html($conn, $user_id, $branch_id, $offset = 0, $limit = 50, &$meta = null)
{
    // Only Fashion Retail shows product photos.
    $show_photo = my_stock_show_photo($conn, $user_id);
    $stock_sql = "SELECT p.id,p.product_name,p.sku,p.photo_path,p.purchase_price,p.sale_price,p.category_id,p.sub_category,
                         COALESCE(SUM(sb.remaining_quantity), 0) AS on_hand,
                         COALESCE(SUM(sb.remaining_quantity * sb.unit_cost), 0) AS stock_cost,
                         (SELECT COALESCE(SUM(ii.quantity), 0)
                          FROM invoice_items ii
                          INNER JOIN invoices i ON i.id=ii.invoice_id
                          WHERE i.user_id=p.user_id
                            AND i.branch_id=?
                            AND i.accounting_status='pending'
                            AND ii.product_id=p.id
                            AND ii.quantity>0) AS reserved,
                         (
                            (SELECT COALESCE(SUM(d.damaged_quantity),0) FROM stock_distributions d
                             WHERE d.user_id=p.user_id AND d.product_id=p.id AND d.to_branch_id=? AND d.status='accepted')
                            -
                            (SELECT COALESCE(SUM(dr.quantity),0) FROM stock_damage_returns dr
                             WHERE dr.user_id=p.user_id AND dr.product_id=p.id AND dr.branch_id=? AND dr.status IN ('accepted','dump_pending','dumped'))
                         ) AS damaged
                  FROM products p
                  INNER JOIN product_categories c ON c.id=p.category_id
                  LEFT JOIN stock_batches sb ON sb.product_id=p.id
                      AND sb.user_id=p.user_id
                      AND sb.branch_id=?
                  WHERE p.user_id=?
                    AND p.status='active'
                    AND c.category_type='stock_product'
                  GROUP BY p.id,p.product_name,p.sku,p.photo_path,p.purchase_price,p.sale_price,p.category_id,p.sub_category,p.user_id
                  HAVING on_hand<>0 OR reserved<>0 OR damaged<>0
                  ORDER BY p.product_name ASC";
    $stock_stmt = mysqli_prepare($conn, $stock_sql);
    mysqli_stmt_bind_param($stock_stmt, 'iiiii', $branch_id, $branch_id, $branch_id, $branch_id, $user_id);
    mysqli_stmt_execute($stock_stmt);
    $stock_result = mysqli_stmt_get_result($stock_stmt);
    $stock_rows = $stock_result ? mysqli_fetch_all($stock_result, MYSQLI_ASSOC) : [];
    // Only this part's rows get their own lookups (variants, damages, barcodes).
    $stock_total = count($stock_rows);
    $stock_rows = array_slice($stock_rows, max(0, (int)$offset), max(1, (int)$limit));
    $meta = ['total' => $stock_total, 'next' => max(0, (int)$offset) + count($stock_rows)];
    // Each product's own barcode, as on the Products list (missing ones are created there too).
    $stock_barcodes = product_barcodes_for_items(
        $conn,
        $user_id,
        array_map(fn($product) => ['product' => $product, 'variant' => '', 'position' => 0], $stock_rows)
    );

    $show_model_brand = my_stock_model_brand_columns($conn, $user_id);
    $stock_details = $show_model_brand ? product_purchase_details_map($conn, $user_id, array_column($stock_rows, 'id')) : [];

    ob_start();
    if ($stock_rows) { foreach ($stock_rows as $row) {
        $variant_stmt = mysqli_prepare($conn, "SELECT variant_name,COALESCE(SUM(remaining_quantity),0) AS quantity FROM stock_batches WHERE user_id=? AND product_id=? AND branch_id=? AND variant_name<>'' GROUP BY variant_name ORDER BY variant_name");
        mysqli_stmt_bind_param($variant_stmt, 'iii', $user_id, $row['id'], $branch_id);
        mysqli_stmt_execute($variant_stmt);
        $variant_result = mysqli_stmt_get_result($variant_stmt);
        $variants = [];
        while ($variant = mysqli_fetch_assoc($variant_result)) {
            $variants[] = htmlspecialchars($variant['variant_name']) . ': ' . number_format((float)$variant['quantity'], 0);
        }
        mysqli_stmt_close($variant_stmt);
        $damage_stmt = mysqli_prepare($conn, "SELECT variant_name,SUM(quantity) AS quantity FROM (
            SELECT variant_name,damaged_quantity AS quantity FROM stock_distributions WHERE user_id=? AND product_id=? AND to_branch_id=? AND status='accepted' AND damaged_quantity>0
            UNION ALL
            SELECT variant_name,-quantity AS quantity FROM stock_damage_returns WHERE user_id=? AND product_id=? AND branch_id=? AND status IN ('accepted','dump_pending','dumped')
        ) damaged_by_variant GROUP BY variant_name ORDER BY variant_name");
        mysqli_stmt_bind_param($damage_stmt, 'iiiiii', $user_id, $row['id'], $branch_id, $user_id, $row['id'], $branch_id);
        mysqli_stmt_execute($damage_stmt); $damage_result = mysqli_stmt_get_result($damage_stmt); $damages = [];
        while ($damage = mysqli_fetch_assoc($damage_result)) if ((float)$damage['quantity'] > 0) $damages[] = htmlspecialchars($damage['variant_name'] ?: 'Qty') . ': ' . number_format((float)$damage['quantity'], 0);
        mysqli_stmt_close($damage_stmt);
        // Damaged transfer items never entered branch inventory, so
        // they are displayed separately and do not reduce on-hand stock.
        $available = max(0, (float)$row['on_hand'] - (float)$row['reserved']);
    ?>
        <tr data-stock-search="<?= htmlspecialchars(strtolower($row['product_name'] . ' ' . ($row['sku'] ?? '') . ' ' . implode(' ', $variants)), ENT_QUOTES, 'UTF-8'); ?>" data-category="<?= (int)$row['category_id']; ?>" data-sub-category="<?= htmlspecialchars((string)($row['sub_category'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" data-model="<?= htmlspecialchars(trim((string)($stock_details[(int)$row['id']]['model'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>">
            <?php if ($show_photo) { $stock_photo_url = product_image_url($conn, $row['photo_path'] ?? ''); ?><td><button type="button" class="stock-photo-preview" data-photo-src="<?= htmlspecialchars($stock_photo_url); ?>" data-photo-alt="<?= htmlspecialchars((string)$row['product_name']); ?>" title="View photo" aria-label="View photo of <?= htmlspecialchars((string)$row['product_name']); ?>"><img src="<?= htmlspecialchars($stock_photo_url); ?>" alt="" style="width:38px;height:38px;object-fit:cover;border-radius:3px"></button></td><?php } ?>
            <td><?= htmlspecialchars($row['product_name']); ?><?php if ($variants) { ?><small class="d-block text-muted"><?= implode(' || ', $variants); ?></small><?php } ?></td>
            <?php if ($show_model_brand) { ?><td class="my-stock-model"><?= htmlspecialchars(trim((string)($stock_details[(int)$row['id']]['model'] ?? '')) ?: '-'); ?></td><td class="my-stock-brand"><?= htmlspecialchars(trim((string)($row['sub_category'] ?? '')) ?: '-'); ?></td><?php } ?>
            <td class="my-stock-code"><?= htmlspecialchars($row['sku'] ?? ''); ?></td>
            <?php $stock_barcode = $stock_barcodes[(int)$row['id']][''] ?? ''; ?>
            <td class="my-stock-barcode"><?php if ($stock_barcode !== '') { ?><span class="product-barcode-img" role="button" tabindex="0" data-barcode="<?= htmlspecialchars($stock_barcode, ENT_QUOTES, 'UTF-8'); ?>" data-product-id="<?= (int)$row['id']; ?>" data-product-name="<?= htmlspecialchars($row['product_name'], ENT_QUOTES, 'UTF-8'); ?>" title="<?= htmlspecialchars($stock_barcode, ENT_QUOTES, 'UTF-8'); ?> (click to print)" aria-label="Print barcode of <?= htmlspecialchars($row['product_name'], ENT_QUOTES, 'UTF-8'); ?>"><span class="d-none"><?= htmlspecialchars($stock_barcode); ?></span></span><?php } else { ?>-<?php } ?></td>
            <td><?= variant_split_cell_html(variant_split_candidate($conn, $user_id, (int)$row['id'], $branch_id), number_format((float)$row['on_hand'], 0), $row['product_name'], 'branch'); ?></td>
            <td><?= number_format((float)$row['reserved'], 0); ?></td>
            <td class="text-danger"><?= number_format((float)$row['damaged'], 0); ?><?php if ($damages) { ?><small class="d-block text-muted"><?= implode(' || ', $damages); ?></small><?php } ?></td>
            <td><?= number_format($available, 0); ?></td>
            <td><?= number_format((float)$row['stock_cost'], 2); ?></td>
            <?php // Purchase Price: the product's purchase price (one unit), left of Sale Value. ?>
            <td><?= number_format((float)$row['purchase_price'], 2); ?></td>
            <td><?= number_format((float)$row['on_hand'] * (float)$row['sale_price'], 2); ?></td>
        </tr>
    <?php } }
    return ob_get_clean();
}

// Only the company administrator may add or remove branch stock here.
function branch_stock_can_adjust()
{
    return is_admin_user() && !is_manager_user();
}

// The company administrator's login password confirms every stock add/remove.
function branch_stock_admin_password_ok($conn, $user_id, $password)
{
    if ($password === '') return false;
    $stmt = mysqli_prepare($conn, "SELECT password FROM users WHERE id=? AND role='admin' LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    $admin = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $admin && password_verify($password, (string)$admin['password']);
}

function my_stock_history_html($conn, $user_id, $branch_id)
{
    // One row per reference: products on separate lines, variants as "XL-12, XXL-2".
    $stmt = mysqli_prepare($conn, "SELECT a.id AS adjustment_id,a.reference_no,a.note,a.created_by_name,a.created_at,
            ai.product_id,ai.variant_name,ai.quantity,p.product_name,p.sku
        FROM (SELECT id,reference_no,note,created_by_name,created_at FROM branch_stock_adjustments WHERE user_id=? AND branch_id=? ORDER BY id DESC LIMIT 100) a
        INNER JOIN branch_stock_adjustment_items ai ON ai.adjustment_id=a.id AND ai.user_id=? AND ai.branch_id=?
        LEFT JOIN products p ON p.id=ai.product_id AND p.user_id=ai.user_id
        ORDER BY a.id DESC, ai.id ASC");
    mysqli_stmt_bind_param($stmt, 'iiii', $user_id, $branch_id, $user_id, $branch_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $entries = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $id = (int)$row['adjustment_id'];
        if (!isset($entries[$id])) {
            $entries[$id] = ['ref' => $row['reference_no'], 'note' => $row['note'], 'by' => $row['created_by_name'], 'date' => $row['created_at'], 'products' => [], 'total' => 0];
        }
        $pid = (int)$row['product_id'];
        if (!isset($entries[$id]['products'][$pid])) {
            $name = $row['product_name'] ?? 'Deleted product';
            $sku = trim((string)($row['sku'] ?? ''));
            $entries[$id]['products'][$pid] = ['label' => $name . ($sku !== '' ? ' [' . $sku . ']' : ''), 'variants' => [], 'qty' => 0];
        }
        $qty = (float)$row['quantity'];
        if ($row['variant_name'] !== '') {
            $entries[$id]['products'][$pid]['variants'][] = $row['variant_name'] . ' ' . ($qty > 0 ? '+' : '') . number_format($qty, 0);
        }
        $entries[$id]['products'][$pid]['qty'] += $qty;
        $entries[$id]['total'] += $qty;
    }
    mysqli_stmt_close($stmt);
    ob_start();
    if ($entries) { foreach ($entries as $entry) {
        ?>
        <tr<?= array_filter(array_column($entry['products'], 'variants')) ? ' data-has-variant="1"' : ''; ?>>
            <td class="text-nowrap"><?= htmlspecialchars(app_date($entry['date'])); ?></td>
            <td class="text-nowrap"><?= htmlspecialchars($entry['ref']); ?></td>
            <td><?php foreach ($entry['products'] as $product) { ?><div><?= htmlspecialchars($product['label']); ?></div><?php } ?></td>
            <td><?php foreach ($entry['products'] as $product) { ?><div><?= $product['variants'] ? htmlspecialchars(implode(', ', $product['variants'])) : '—'; ?></div><?php } ?></td>
            <td class="font-weight-bold text-nowrap"><?php foreach ($entry['products'] as $product) { ?><div class="<?= $product['qty'] < 0 ? 'text-danger' : 'text-success'; ?>"><?= ($product['qty'] > 0 ? '+' : '') . number_format($product['qty'], 0); ?></div><?php } ?></td>
            <td><?= htmlspecialchars($entry['by'] ?? ''); ?></td>
            <td><?= htmlspecialchars($entry['note'] ?? ''); ?></td>
        </tr>
    <?php } }
    // No placeholder row: DataTables shows its own "empty" message.
    return ob_get_clean();
}

/*
|--------------------------------------------------------------------------
| AJAX actions
|--------------------------------------------------------------------------
*/
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'product_info') {
        $product_id = (int)($_POST['product_id'] ?? 0);
        $product = branch_stock_product($conn, $user_id, $product_id);
        if (!$product) {
            echo json_encode(['ok' => false, 'message' => 'Product not found.']);
            exit;
        }
        $variants = product_variant_names($conn, $product_id, $user_id);
        $stock = [];
        foreach ($variants ?: [''] as $variant) {
            $stock[$variant] = branch_stock_on_hand($conn, $user_id, $branch_id, $product_id, $variant);
        }
        echo json_encode(['ok' => true, 'variants' => array_values($variants), 'stock' => $stock]);
        exit;
    }

    if ($action === 'save_adjustment') {
        if (!branch_stock_can_adjust()) {
            echo json_encode(['ok' => false, 'message' => 'Only the company administrator can add or remove stock.']);
            exit;
        }
        if (!branch_stock_admin_password_ok($conn, $user_id, (string)($_POST['admin_password'] ?? ''))) {
            echo json_encode(['ok' => false, 'password_error' => true, 'message' => 'Admin password is incorrect.']);
            exit;
        }
        try {
            $product_ids = $_POST['product_id'] ?? [];
            $variant_names = $_POST['variant_name'] ?? [];
            $quantities = $_POST['qty'] ?? [];
            if (!is_array($product_ids) || !is_array($variant_names) || !is_array($quantities)) {
                throw new RuntimeException('Invalid stock items.');
            }
            $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255);

            // Validate every row and merge duplicate product/variant rows.
            $lines = [];
            foreach ($product_ids as $key => $raw_product_id) {
                $product_id = (int)$raw_product_id;
                if ($product_id <= 0) continue;
                $raw_qty = trim((string)($quantities[$key] ?? ''));
                // A plus number adds stock, a minus number removes it.
                if (!preg_match('/^-?\d+$/', $raw_qty) || (int)$raw_qty === 0 || abs((int)$raw_qty) > 1000000) {
                    throw new RuntimeException('Quantity must be a whole number other than 0 (use minus to remove).');
                }
                $product = branch_stock_product($conn, $user_id, $product_id);
                if (!$product) throw new RuntimeException('One of the selected products is not available.');
                $variants = product_variant_names($conn, $product_id, $user_id);
                $variant = trim((string)($variant_names[$key] ?? ''));
                if ($variants) {
                    if (!in_array($variant, $variants, true)) {
                        throw new RuntimeException('Select a variant for ' . $product['product_name'] . '.');
                    }
                } else {
                    $variant = '';
                }
                $line_key = $product_id . '|' . $variant;
                if (!isset($lines[$line_key])) {
                    $lines[$line_key] = ['product' => $product, 'variant' => $variant, 'qty' => 0];
                }
                $lines[$line_key]['qty'] += (int)$raw_qty;
            }
            $lines = array_filter($lines, function ($line) { return $line['qty'] !== 0; });
            if (!$lines) throw new RuntimeException('Add at least one product with a quantity.');

            mysqli_begin_transaction($conn);
            $reference_no = 'BSA-' . date('ymdHis') . random_int(10, 99);
            $created_by = (int)($_SESSION['login_user_id'] ?? 0);
            $created_by_name = mb_substr((string)($_SESSION['login_name'] ?? $_SESSION['user_name'] ?? ''), 0, 150);
            $header_stmt = mysqli_prepare($conn, 'INSERT INTO branch_stock_adjustments (user_id,branch_id,reference_no,note,created_by_user_id,created_by_name) VALUES (?,?,?,?,?,?)');
            mysqli_stmt_bind_param($header_stmt, 'iissis', $user_id, $branch_id, $reference_no, $note, $created_by, $created_by_name);
            mysqli_stmt_execute($header_stmt);
            $adjustment_id = (int)mysqli_insert_id($conn);

            $item_stmt = mysqli_prepare($conn, 'INSERT INTO branch_stock_adjustment_items (adjustment_id,user_id,branch_id,product_id,variant_name,quantity) VALUES (?,?,?,?,?,?)');
            $item_cost_stmt = mysqli_prepare($conn, 'UPDATE branch_stock_adjustment_items SET unit_cost=?, total_cost=? WHERE id=?');
            $batch_update_stmt = mysqli_prepare($conn, 'UPDATE stock_batches SET remaining_quantity=remaining_quantity-? WHERE id=? AND remaining_quantity>=?');

            foreach ($lines as $line) {
                $product_id = (int)$line['product']['id'];
                $variant = $line['variant'];
                $qty = (float)$line['qty'];
                $label = $line['product']['product_name'] . ($variant !== '' ? ' (' . $variant . ')' : '');

                mysqli_stmt_bind_param($item_stmt, 'iiiisd', $adjustment_id, $user_id, $branch_id, $product_id, $variant, $qty);
                mysqli_stmt_execute($item_stmt);
                $item_id = (int)mysqli_insert_id($conn);

                if ($qty > 0) {
                    // New branch stock enters FIFO at the product's purchase price.
                    $unit_cost = max(0, (float)$line['product']['purchase_price']);
                    if (!fifo_inventory_create_batch($conn, $user_id, $product_id, $qty, $unit_cost, 'branch_adjustment', $item_id, $reference_no, date('Y-m-d'), $branch_id, $variant)) {
                        throw new RuntimeException('Stock could not be added for ' . $label . '.');
                    }
                    $total_cost = round($qty * $unit_cost, 2);
                } else {
                    // Reduce from the oldest batches, never below pending-invoice reservations.
                    $need = -$qty;
                    $batch_stmt = mysqli_prepare($conn, 'SELECT id,remaining_quantity,unit_cost FROM stock_batches WHERE user_id=? AND product_id=? AND branch_id=? AND variant_name=? AND remaining_quantity>0 ORDER BY COALESCE(batch_date, DATE(created_at)) ASC, id ASC FOR UPDATE');
                    mysqli_stmt_bind_param($batch_stmt, 'iiis', $user_id, $product_id, $branch_id, $variant);
                    mysqli_stmt_execute($batch_stmt);
                    $batches = mysqli_fetch_all(mysqli_stmt_get_result($batch_stmt), MYSQLI_ASSOC);
                    mysqli_stmt_close($batch_stmt);
                    $on_hand = array_sum(array_map(function ($b) { return (float)$b['remaining_quantity']; }, $batches));
                    $reserved = pending_invoice_reserved_quantity($conn, $user_id, $product_id, 0, $variant);
                    $reducible = max(0, $on_hand - $reserved);
                    if ($need > $reducible + 0.0001) {
                        throw new RuntimeException('Only ' . number_format($reducible, 0) . ' of ' . $label . ' can be reduced in this branch' . ($reserved > 0 ? ' (' . number_format($reserved, 0) . ' reserved by pending invoices).' : '.'));
                    }
                    $total_cost = 0;
                    foreach ($batches as $batch) {
                        if ($need <= 0) break;
                        $used = min($need, (float)$batch['remaining_quantity']);
                        $batch_id = (int)$batch['id'];
                        mysqli_stmt_bind_param($batch_update_stmt, 'did', $used, $batch_id, $used);
                        mysqli_stmt_execute($batch_update_stmt);
                        if (mysqli_stmt_affected_rows($batch_update_stmt) !== 1) {
                            throw new RuntimeException('Stock changed while saving. Please try again.');
                        }
                        $total_cost += $used * (float)$batch['unit_cost'];
                        $need -= $used;
                    }
                    $total_cost = -round($total_cost, 2);
                    $unit_cost = $qty != 0 ? round($total_cost / $qty, 4) : 0;
                }
                mysqli_stmt_bind_param($item_cost_stmt, 'ddi', $unit_cost, $total_cost, $item_id);
                mysqli_stmt_execute($item_cost_stmt);
            }
            mysqli_commit($conn);

            echo json_encode([
                'ok' => true,
                'message' => 'Stock updated (' . $reference_no . '). ' . count($lines) . ' product' . (count($lines) === 1 ? '' : 's') . ' updated in ' . $GLOBALS['current_branch_label'] . '.',
                'stock_html' => my_stock_rows_html($conn, $user_id, $branch_id, 0, 50, $stock_meta),
                'stock_total' => $stock_meta['total'],
                'stock_next' => $stock_meta['next'],
                'history_html' => my_stock_history_html($conn, $user_id, $branch_id),
            ]);
        } catch (Throwable $e) {
            try { mysqli_rollback($conn); } catch (Throwable $ignored) {}
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'Stock could not be saved. Please try again.';
            if (!($e instanceof RuntimeException)) error_log('Branch stock adjustment: ' . $e->getMessage());
            echo json_encode(['ok' => false, 'message' => $message]);
        }
        exit;
    }

    echo json_encode(['ok' => false, 'message' => 'Unknown request.']);
    exit;
}

// Products that can be added to branch stock.
$product_options = mysqli_query($conn, "SELECT p.id,p.product_name,p.sku FROM products p INNER JOIN product_categories c ON c.id=p.category_id AND c.user_id=p.user_id WHERE p.user_id={$user_id} AND p.status='active' AND c.category_type='stock_product'" . restaurant_catalog_scope_sql($conn, 'p', true) . " ORDER BY p.product_name");
$product_options_html = '<option value="">Select Product</option>';
// Sale by Model: a Model box left of Product; picking one lists only that model's products
// (user, 2027-01-02).
require_once '../includes/sale_by_model_helper.php';
$adjust_model_map = sale_by_model_enabled($conn, (int)$user_id) ? sale_by_model_map($conn, (int)$user_id) : [];
$adjust_model_on = !empty($adjust_model_map);
while ($option = mysqli_fetch_assoc($product_options)) {
    $product_options_html .= '<option value="' . (int)$option['id'] . '">' . htmlspecialchars(product_option_label($option['product_name'], $option['sku'] ?? '')) . '</option>';
}

// My Stock in parts: a background part (?rows_offset=N) answers with only its rows.
if (isset($_GET['rows_offset'])) {
    $stock_part = my_stock_rows_html($conn, $user_id, $branch_id, max(0, (int)$_GET['rows_offset']), 200, $stock_meta);
    echo '<table id="my-stock-table" data-rows-total="' . (int)$stock_meta['total'] . '" data-rows-next="' . (int)$stock_meta['next'] . '"><tbody>' . $stock_part . '</tbody></table>';
    exit;
}
$stock_first_rows = my_stock_rows_html($conn, $user_id, $branch_id, 0, 50, $stock_first_meta);

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<section class="content"><div class="container-fluid">

<?php // Scan a label (or a barcode on the screen) to check that it still finds its product. ?>
<?= barcode_test_panel_html($conn, $user_id); ?>

<?php if (branch_stock_can_adjust()) { ?>
<div class="card card-outline card-success">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-plus-square mr-2"></i>Add/Remove Stock — <?= htmlspecialchars($current_branch_label); ?></h3></div>
    <div class="card-body">
        <p class="text-muted mb-3">Select a product and enter the quantity (for each variant if the product has variants). A plus number adds stock, a minus number (e.g. -5) removes it. Branch Stock shows the new total as you type. The admin password is needed to save.</p>
        <div id="adjust-message" aria-live="polite"></div>
        <style>
            #adjustTable td{vertical-align:middle}
            #adjustTable .adjust-line,#adjustTable .stock-line{display:flex;align-items:center;min-height:38px;margin-bottom:6px}
            #adjustTable .adjust-line:last-child,#adjustTable .stock-line:last-child{margin-bottom:0}
            #adjustTable .adjust-line .variant-label{min-width:70px;font-weight:600;margin-right:8px}
            #adjustTable .adjust-qty{max-width:140px}
            #adjustTable .stock-line{padding:0 .75rem;background:#e9ecef;border:1px solid #ced4da;border-radius:.25rem;max-width:140px}
            #adjustTable .stock-total{background:#fff;border-style:dashed}
        </style>
        <form id="adjust-form" autocomplete="off">
            <div class="table-responsive">
                <table class="table table-bordered" id="adjustTable">
                    <thead><tr><?php if ($adjust_model_on) { ?><th style="width:16%;min-width:130px">Model</th><?php } ?><th width="40%">Product</th><th style="width:260px">Qty / Variant</th><th style="width:170px">Branch Stock</th><th style="width:70px">Action</th></tr></thead>
                    <tbody></tbody>
                </table>
            </div>
            <button type="button" id="adjust-add-row" class="btn btn-success"><i class="fas fa-plus"></i> Add Product</button>
            <div class="form-group mt-3 mb-3" style="max-width:600px">
                <label for="adjust-note">Note <small class="text-muted">(optional)</small></label>
                <input type="text" id="adjust-note" name="note" maxlength="255" class="form-control" placeholder="e.g. Opening count, stock correction">
            </div>
            <button type="submit" id="adjust-save" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Save Stock</button>
        </form>
    </div>
</div>
<div class="modal fade" id="adjust-password-modal" tabindex="-1" role="dialog" aria-labelledby="adjust-password-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document"><form class="modal-content" id="adjust-password-form" autocomplete="off">
        <div class="modal-header"><h5 class="modal-title" id="adjust-password-title">Confirm With Admin Password</h5><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>
        <div class="modal-body">
            <div id="adjust-password-message"></div>
            <p class="mb-2" id="adjust-password-summary"></p>
            <label for="adjust-admin-password">Admin Password</label>
            <input type="password" id="adjust-admin-password" class="form-control" autocomplete="current-password">
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary" id="adjust-password-confirm"><i class="fas fa-check mr-1"></i>Confirm &amp; Save</button></div>
    </form></div>
</div>
<?php } ?>

<?php
// My Stock filter: Category and Sub Category (filtered in the browser, so it stays after a stock save).
$stock_filter_categories = [];
$stock_filter_subs = [];
$stock_filter_result = mysqli_query($conn, "SELECT id, category_name, sub_category FROM product_categories WHERE user_id=" . (int)$user_id . " AND category_type='stock_product' ORDER BY category_name ASC");
while ($stock_filter_result && ($stock_filter_row = mysqli_fetch_assoc($stock_filter_result))) {
    $stock_filter_categories[(int)$stock_filter_row['id']] = $stock_filter_row['category_name'];
    $stock_filter_subs[(int)$stock_filter_row['id']] = product_variant_options_from_text($stock_filter_row['sub_category'] ?? '');
}
$stock_filter_used = mysqli_query($conn, "SELECT DISTINCT category_id, sub_category FROM products WHERE user_id=" . (int)$user_id . " AND sub_category IS NOT NULL AND sub_category<>''");
while ($stock_filter_used && ($stock_filter_row = mysqli_fetch_assoc($stock_filter_used))) {
    $used_id = (int)$stock_filter_row['category_id'];
    if (isset($stock_filter_categories[$used_id]) && !in_array($stock_filter_row['sub_category'], $stock_filter_subs[$used_id], true)) {
        $stock_filter_subs[$used_id][] = $stock_filter_row['sub_category'];
    }
}
// Model filter (Sale by Model on): the models written in the products' details.
$stock_filter_models = [];
if (my_stock_model_brand_columns($conn, $user_id)) {
    product_purchase_details_schema($conn);
    $stock_filter_model_result = mysqli_query($conn, "SELECT DISTINCT model FROM product_purchase_details WHERE user_id=" . (int)$user_id . " AND model IS NOT NULL AND model<>''");
    while ($stock_filter_model_result && ($stock_filter_model_row = mysqli_fetch_row($stock_filter_model_result))) $stock_filter_models[] = trim((string)$stock_filter_model_row[0]);
    $stock_filter_models = array_values(array_unique(array_filter($stock_filter_models, 'strlen')));
    natcasesort($stock_filter_models);
}
?>
<div id="my-stock-filter-holder" class="d-none">
    <style>#my-stock-filter{flex-wrap:wrap;justify-content:center;row-gap:6px}#my-stock-filter .pf-pair{display:inline-flex;align-items:center;flex-wrap:nowrap}#my-stock-filter label{white-space:nowrap}#my-stock-filter select{min-width:60px;max-width:140px!important}</style>
    <div class="form-inline" id="my-stock-filter" data-subs="<?= htmlspecialchars(json_encode((object)$stock_filter_subs, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>">
        <span class="pf-pair"><label for="my_stock_category" class="mr-1 mb-0 font-weight-normal">Category</label>
        <select id="my_stock_category" class="custom-select custom-select-sm mr-2" style="max-width:170px">
            <option value="">All</option>
            <?php foreach ($stock_filter_categories as $stock_filter_id => $stock_filter_name) { ?>
                <option value="<?= (int)$stock_filter_id; ?>"><?= htmlspecialchars($stock_filter_name); ?></option>
            <?php } ?>
        </select></span>
        <span class="pf-pair"><label for="my_stock_sub_category" class="mr-1 mb-0 font-weight-normal">Sub Cat.</label>
        <select id="my_stock_sub_category" class="custom-select custom-select-sm mr-2" style="max-width:170px" disabled title="Select a category first">
            <option value="">All</option>
        </select></span>
        <?php if (my_stock_model_brand_columns($conn, $user_id)) { ?>
        <span class="pf-pair"><label for="my_stock_model" class="mr-1 mb-0 font-weight-normal">Model</label>
        <select id="my_stock_model" class="custom-select custom-select-sm" style="width:auto;max-width:120px">
            <option value="">All</option>
            <?php foreach ($stock_filter_models as $stock_filter_model) { ?>
                <option value="<?= htmlspecialchars($stock_filter_model); ?>"><?= htmlspecialchars($stock_filter_model); ?></option>
            <?php } ?>
        </select></span>
        <?php } ?>
    </div>
</div>

<div class="card card-outline card-primary">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-boxes mr-2"></i>My Stock — <?= htmlspecialchars($current_branch_label); ?></h3></div>
    <div class="card-body">
        <p class="text-muted">Only stock available in the current branch is shown here.</p>
        <?php // Model / Brand columns (Purchase Details shown): wider; Code then narrower, its text wrapping. ?>
        <style>#my-stock-table.has-model-brand .my-stock-model,#my-stock-table.has-model-brand .my-stock-brand{min-width:130px}#my-stock-table.has-model-brand .my-stock-code{min-width:110px;max-width:130px;width:120px;word-break:break-all}</style>
        <div class="table-responsive"><table class="table table-bordered table-striped mb-0<?= my_stock_model_brand_columns($conn, $user_id) ? ' has-model-brand' : ''; ?>" id="my-stock-table" data-rows-total="<?= (int)$stock_first_meta['total']; ?>" data-rows-next="<?= (int)$stock_first_meta['next']; ?>">
            <thead><tr><?php if (my_stock_show_photo($conn, $user_id)) { ?><th>Photo</th><?php } ?><th>Product</th><?php if (my_stock_model_brand_columns($conn, $user_id)) { ?><th class="my-stock-model">Model</th><th class="my-stock-brand">Brand</th><?php } ?><th class="my-stock-code">Code</th><th class="my-stock-barcode">Barcode</th><th>On Hand</th><th>Reserved</th><th>Damaged</th><th>Available</th><th>Stock Cost</th><th>Purchase Price</th><th>Sale Value</th></tr></thead>
            <tbody id="my-stock-body"><?= $stock_first_rows; ?></tbody>
        </table></div>
    </div>
</div>

<div class="card">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-history mr-2"></i>Stock Add/Remove History — <?= htmlspecialchars($current_branch_label); ?></h3></div>
    <div class="card-body p-0">
        <div class="table-responsive p-3"><table class="table table-bordered table-striped mb-0" id="adjust-history-table">
            <thead><tr><th class="text-nowrap" style="width:105px">Date</th><th class="text-nowrap" style="width:170px">Ref No</th><th style="width:22%">Product</th><th style="width:14%">Variant</th><th style="width:70px">Qty</th><th style="width:120px">By</th><th style="width:30%">Note</th></tr></thead>
            <tbody id="adjust-history-body"><?= my_stock_history_html($conn, $user_id, $branch_id); ?></tbody>
        </table></div>
        <small class="text-muted d-block px-3 pb-2">The latest 100 stock entries are loaded.</small>
    </div>
</div>

</div></section>
<template id="adjust-row-template">
    <tr>
        <?php if ($adjust_model_on) { $adjust_models = array_values(array_unique(array_values($adjust_model_map))); natcasesort($adjust_models); ?>
        <td><select class="form-control adjust-model"><option value="">All models</option><?php foreach ($adjust_models as $adjust_model) { ?><option value="<?= htmlspecialchars($adjust_model, ENT_QUOTES, 'UTF-8'); ?>"><?= htmlspecialchars($adjust_model); ?></option><?php } ?></select></td>
        <?php } ?>
        <td><select class="form-control adjust-product"><?= $product_options_html; ?></select></td>
        <td class="adjust-qty-cell"><div class="adjust-lines"><div class="adjust-line"><input type="text" inputmode="numeric" class="form-control adjust-qty" data-variant="" placeholder="Qty"></div></div></td>
        <td class="adjust-stock-cell"><div class="stock-lines"><div class="stock-line text-muted">—</div></div></td>
        <td><button type="button" class="btn btn-danger adjust-remove-row" title="Remove row">X</button></td>
    </tr>
</template>
<?= variant_split_modal_html('stock_variant_split.php'); ?>
<style>.stock-photo-preview{padding:0;border:0;background:transparent;cursor:zoom-in;line-height:0}.stock-photo-preview img{transition:transform .15s ease}.stock-photo-preview:hover img{transform:scale(1.08)}</style>
<div class="modal fade" id="stock-photo-preview-modal" tabindex="-1" role="dialog" aria-labelledby="stock-photo-preview-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header"><h5 class="modal-title" id="stock-photo-preview-title">Product Photo</h5><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>
            <div class="modal-body text-center p-3"><img id="stock-photo-preview-image" alt="" style="max-width:100%;max-height:70vh;object-fit:contain"></div>
        </div>
    </div>
</div>
<script>
// Click a stock photo to see it large (rows may be redrawn by search, so the click is delegated).
document.addEventListener('click', function (event) {
    var button = event.target.closest('.stock-photo-preview');
    if (!button || !window.jQuery) return;
    var image = document.getElementById('stock-photo-preview-image');
    image.src = button.dataset.photoSrc;
    image.alt = button.dataset.photoAlt || 'Product photo';
    document.getElementById('stock-photo-preview-title').textContent = button.dataset.photoAlt || 'Product Photo';
    jQuery('#stock-photo-preview-modal').modal('show');
});
</script>
<?php
$adjust_csrf_json = json_encode(stock_csrf_token());
$adjust_model_json = json_encode((object)$adjust_model_map, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$page_script = <<<HTML
<script>
(function(){
    const csrf = {$adjust_csrf_json};
    const \$ = window.jQuery;
    const tbody = document.querySelector('#adjustTable tbody');
    const template = document.getElementById('adjust-row-template');
    const form = document.getElementById('adjust-form');
    const saveButton = document.getElementById('adjust-save');
    const messageBox = document.getElementById('adjust-message');
    const saveButtonHtml = saveButton ? saveButton.innerHTML : '';
    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const fmt = n => Number(n || 0).toLocaleString(undefined, {maximumFractionDigits: 2});

    function showMessage(ok, text){
        if(!messageBox) return;
        messageBox.innerHTML = '<div class="alert alert-' + (ok ? 'success' : 'danger') + ' alert-dismissible fade show">' + esc(text) + '<button type="button" class="close" data-dismiss="alert" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>';
    }
    async function post(data){
        data.append('stock_csrf', csrf);
        const response = await fetch(window.location.pathname, {method: 'POST', body: data, credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}});
        const text = await response.text();
        try { return JSON.parse(text); } catch (e) { throw new Error(text && text.length < 200 ? text : 'Unexpected server response.'); }
    }
    // Branch Stock: one box with the product's total (all variants) + entered Qty.
    function updateRowStock(row){
        // Entered Qty per variant ('' = a product without variants).
        const entered = {};
        let addedAll = 0;
        row.querySelectorAll('.adjust-qty').forEach(function(input){
            // Digits with an optional leading minus (minus removes stock).
            const clean = input.value.replace(/[^0-9-]/g, '').replace(/(?!^)-/g, '');
            if(clean !== input.value) input.value = clean;
            const n = /^-?\d+$/.test(clean) ? parseInt(clean, 10) : 0;
            entered[input.dataset.variant || ''] = n;
            addedAll += n;
        });
        // Each variant's own stock line, and the Total line, show stock + entered Qty.
        row.querySelectorAll('.stock-line[data-base]').forEach(function(line){
            const base = Number(line.dataset.base || 0);
            const added = line.dataset.total === '1' ? addedAll : (entered[line.dataset.variant || ''] || 0);
            const value = line.querySelector('.stock-value') || line;
            value.textContent = fmt(base + added);
            line.title = added ? fmt(base) + (added > 0 ? ' + ' : ' − ') + fmt(Math.abs(added)) : 'Now in stock: ' + fmt(base);
            line.classList.toggle('text-success', added > 0);
            line.classList.toggle('text-danger', added < 0);
            line.classList.toggle('font-weight-bold', added !== 0);
        });
    }
    // Qty / Variant cell: one Qty box per variant, or a single Qty box.
    function renderLines(row, variants, stock){
        const lines = row.querySelector('.adjust-lines');
        const stockLines = row.querySelector('.stock-lines');
        lines.innerHTML = ''; stockLines.innerHTML = '';
        const names = variants.length ? variants : [''];
        names.forEach(function(name){
            const line = document.createElement('div'); line.className = 'adjust-line';
            if(name !== ''){
                const label = document.createElement('span'); label.className = 'variant-label'; label.textContent = name;
                line.appendChild(label);
            }
            const input = document.createElement('input');
            input.type = 'text'; input.inputMode = 'numeric'; input.className = 'form-control adjust-qty';
            input.dataset.variant = name; input.placeholder = 'Qty';
            line.appendChild(input);
            lines.appendChild(line);
            input.addEventListener('input', function(){ updateRowStock(row); });
        });
        // Stock column: the stock of each variant beside its Qty box, then the product total.
        const total = names.reduce(function(sum, name){ return sum + Number((stock || {})[name] || 0); }, 0);
        if(variants.length){
            names.forEach(function(name){
                const variantLine = document.createElement('div'); variantLine.className = 'stock-line';
                variantLine.dataset.base = String(Number((stock || {})[name] || 0));
                variantLine.dataset.variant = name;
                variantLine.innerHTML = '<span class="stock-value"></span>';
                variantLine.querySelector('.stock-value').textContent = fmt(variantLine.dataset.base);
                variantLine.title = 'Now in stock: ' + fmt(variantLine.dataset.base);
                stockLines.appendChild(variantLine);
            });
        }
        const stockLine = document.createElement('div'); stockLine.className = 'stock-line' + (variants.length ? ' stock-total' : '');
        stockLine.dataset.base = String(total);
        stockLine.dataset.total = '1';
        stockLine.innerHTML = (variants.length ? '<small class="text-muted mr-1">Total</small>' : '') + '<span class="stock-value"></span>';
        stockLine.querySelector('.stock-value').textContent = fmt(total);
        stockLines.appendChild(stockLine);
        const first = lines.querySelector('.adjust-qty');
        if(first) first.focus();
    }
    function resetLines(row, text){
        row.dataset.hasVariants = '0';
        row.querySelector('.adjust-lines').innerHTML = '<div class="adjust-line"><input type="text" inputmode="numeric" class="form-control adjust-qty" data-variant="" placeholder="Qty"></div>';
        row.querySelector('.stock-lines').innerHTML = '<div class="stock-line text-muted">' + esc(text || '—') + '</div>';
    }
    async function loadProduct(row){
        const productId = row.querySelector('.adjust-product').value;
        resetLines(row, productId ? '…' : '—');
        if(!productId) return;
        try {
            const data = new FormData(); data.append('action', 'product_info'); data.append('product_id', productId);
            const result = await post(data);
            if(row.querySelector('.adjust-product').value !== productId) return;
            if(!result.ok){ resetLines(row, '—'); showMessage(false, result.message || 'Product not found.'); return; }
            row.dataset.hasVariants = result.variants.length ? '1' : '0';
            renderLines(row, result.variants, result.stock || {});
        } catch (e) {
            resetLines(row, '—');
            showMessage(false, 'Product stock could not be loaded. Please try again.');
        }
    }
    // Model box: the row's Product box rebuilt with that model's products ('' = all).
    const modelMap = {$adjust_model_json};
    const allProductOptions = template.content.querySelector('.adjust-product').innerHTML;
    function filterByModel(row, model){
        const select = row.querySelector('.adjust-product');
        const keep = select.value;
        const list = document.createElement('select');
        list.innerHTML = allProductOptions;
        if(model) Array.from(list.options).forEach(function(o){ if(o.value && (modelMap[o.value] || '') !== model) o.remove(); });
        if(\$ && \$.fn.select2 && \$(select).hasClass('select2-hidden-accessible')) \$(select).select2('destroy');
        select.innerHTML = list.innerHTML;
        const stays = keep && Array.from(select.options).some(function(o){ return o.value === keep; });
        select.value = stays ? keep : '';
        if(\$ && \$.fn.select2) \$(select).select2({theme: 'bootstrap4', width: '100%', placeholder: 'Search product name or code'});
        if(!stays && keep) loadProduct(row);
    }
    function addRow(){
        const row = template.content.firstElementChild.cloneNode(true);
        tbody.appendChild(row);
        const modelBox = row.querySelector('.adjust-model');
        if(modelBox){
            if(\$ && \$.fn.select2) \$(modelBox).select2({theme: 'bootstrap4', width: '100%', placeholder: 'All models'}).on('change', function(){ filterByModel(row, modelBox.value); });
            else modelBox.addEventListener('change', function(){ filterByModel(row, modelBox.value); });
        }
        if(\$ && \$.fn.select2){
            \$(row).find('.adjust-product').select2({theme: 'bootstrap4', width: '100%', placeholder: 'Search product name or code'})
                .on('change', function(){ loadProduct(row); });
        } else {
            row.querySelector('.adjust-product').addEventListener('change', function(){ loadProduct(row); });
        }
        return row;
    }
    function resetRows(){
        if(\$ && \$.fn.select2) \$(tbody).find('.adjust-product, .adjust-model').filter('.select2-hidden-accessible').select2('destroy');
        tbody.innerHTML = '';
        addRow();
    }
    form && document.getElementById('adjust-add-row').addEventListener('click', function(){
        const row = addRow();
        if(\$ && \$.fn.select2) \$(row).find('.adjust-product').select2('open');
    });
    tbody && tbody.addEventListener('click', function(e){
        const button = e.target.closest('.adjust-remove-row');
        if(!button) return;
        const row = button.closest('tr');
        if(tbody.rows.length === 1){ resetRows(); return; }
        if(\$ && \$.fn.select2) \$(row).find('.adjust-product, .adjust-model').filter('.select2-hidden-accessible').select2('destroy');
        row.remove();
    });
    let pendingSave = null;
    const passwordModal = document.getElementById('adjust-password-modal');
    const passwordInput = document.getElementById('adjust-admin-password');
    const passwordMessage = document.getElementById('adjust-password-message');
    const passwordConfirm = document.getElementById('adjust-password-confirm');
    const passwordConfirmHtml = passwordConfirm ? passwordConfirm.innerHTML : '';
    form && form.addEventListener('submit', function(e){
        e.preventDefault();
        if(saveButton.disabled) return;
        const rows = Array.from(tbody.rows).filter(r => r.querySelector('.adjust-product').value);
        if(!rows.length){ showMessage(false, 'Select at least one product.'); return; }
        const data = new FormData();
        let lineCount = 0, addQty = 0, removeQty = 0;
        for(const row of rows){
            const productId = row.querySelector('.adjust-product').value;
            let rowHasQty = false;
            for(const input of row.querySelectorAll('.adjust-qty')){
                const qty = input.value.trim();
                if(qty === '') continue;
                if(!/^-?\d+$/.test(qty) || parseInt(qty, 10) === 0){ showMessage(false, 'Quantity must be a whole number other than 0. Use minus (e.g. -5) to remove stock.'); input.focus(); return; }
                const n = parseInt(qty, 10);
                if(n > 0) addQty += n; else removeQty -= n;
                data.append('product_id[]', productId);
                data.append('variant_name[]', input.dataset.variant || '');
                data.append('qty[]', String(n));
                rowHasQty = true; lineCount++;
            }
            if(!rowHasQty){
                showMessage(false, row.dataset.hasVariants === '1' ? 'Enter a quantity for at least one variant of every selected product.' : 'Enter a quantity for every selected product.');
                const first = row.querySelector('.adjust-qty'); if(first) first.focus();
                return;
            }
        }
        if(!lineCount){ showMessage(false, 'Enter at least one quantity.'); return; }
        data.append('note', document.getElementById('adjust-note').value);
        pendingSave = data;
        const parts = [];
        if(addQty) parts.push('add ' + fmt(addQty));
        if(removeQty) parts.push('remove ' + fmt(removeQty));
        document.getElementById('adjust-password-summary').textContent = 'You are about to ' + parts.join(' and ') + ' item(s) in this branch stock.';
        passwordMessage.innerHTML = '';
        passwordInput.value = '';
        \$(passwordModal).modal('show');
    });
    if(passwordModal){
        \$(passwordModal).on('shown.bs.modal', function(){ passwordInput.focus(); });
        document.getElementById('adjust-password-form').addEventListener('submit', async function(e){
            e.preventDefault();
            if(!pendingSave || passwordConfirm.disabled) return;
            if(passwordInput.value === ''){ passwordMessage.innerHTML = '<div class="alert alert-danger py-2">Enter the admin password.</div>'; passwordInput.focus(); return; }
            // A fresh copy each try, so a wrong password can be retried.
            const data = new FormData();
            for(const pair of pendingSave.entries()) data.append(pair[0], pair[1]);
            data.append('admin_password', passwordInput.value);
            data.append('action', 'save_adjustment');
            passwordConfirm.disabled = true; saveButton.disabled = true;
            passwordConfirm.innerHTML = '<span class="spinner-border spinner-border-sm mr-1" role="status"></span>Saving…';
            try {
                const result = await post(data);
                if(result.password_error){
                    passwordMessage.innerHTML = '<div class="alert alert-danger py-2">' + esc(result.message || 'Admin password is incorrect.') + '</div>';
                    passwordInput.value = ''; passwordInput.focus();
                    return;
                }
                \$(passwordModal).modal('hide');
                pendingSave = null;
                showMessage(!!result.ok, result.message || 'Stock could not be saved.');
                if(result.ok){
                    destroyStockTable();
                    document.getElementById('my-stock-body').innerHTML = result.stock_html;
                    document.getElementById('my-stock-table').setAttribute('data-rows-total', String(result.stock_total || 0));
                    document.getElementById('my-stock-table').setAttribute('data-rows-next', String(result.stock_next || 0));
                    initStockTable();
                    destroyHistoryTable();
                    document.getElementById('adjust-history-body').innerHTML = result.history_html;
                    initHistoryTable();
                    document.getElementById('adjust-note').value = '';
                    resetRows();
                }
                messageBox.scrollIntoView({behavior: 'smooth', block: 'nearest'});
            } catch (err) {
                passwordMessage.innerHTML = '<div class="alert alert-danger py-2">' + esc(err.message || 'Stock could not be saved. Please check your connection and try again.') + '</div>';
            } finally {
                passwordInput.value = '';
                passwordConfirm.disabled = false; saveButton.disabled = false;
                passwordConfirm.innerHTML = passwordConfirmHtml;
            }
        });
    }

    // My Stock: Show entries, Search and paging. The search text is kept when the table
    // is drawn again after a stock save.
    let stockSearch = '';
    function initStockTable(){
        if(!\$ || !\$.fn.DataTable) return;
        const table = \$('#my-stock-table').DataTable({
            pageLength: 10,
            lengthMenu: [10, 25, 50, 100],
            dom: "<'row align-items-center'<'col-lg-2 col-md-6'l><'col-lg-7 col-md-12 order-3 order-lg-2 my-stock-filter-slot d-flex justify-content-lg-center mb-2 mb-lg-0'><'col-lg-3 col-md-6 order-2 order-lg-3'f>>" + "<'row'<'col-sm-12'tr>>" + "<'row'<'col-sm-12 col-md-5'i><'col-sm-12 col-md-7'p>>",
            order: [],
            autoWidth: false,
            language: {emptyTable: 'No stock is available in this branch.', zeroRecords: 'No matching product was found.'}
        });
        if(stockSearch !== '') table.search(stockSearch).draw();
        table.on('search.dt', function(){ stockSearch = table.search(); });
        \$('#my-stock-filter').appendTo(\$('#my-stock-table').closest('.dataTables_wrapper').find('.my-stock-filter-slot'));
        table.draw();
        // The first 50 products came with the page; the rest are added in the background.
        // (after the page is ready: table_progressive_load.js is loaded after this script)
        \$(function(){ if(window.TableProgressiveLoad) window.TableProgressiveLoad('my-stock-table', 'Loading stock'); });
    }
    // Category / Sub Category filter of My Stock (kept while the table is drawn again).
    (function(){
        if(!\$ || !\$.fn.DataTable) return;
        const box = document.getElementById('my-stock-filter');
        if(!box) return;
        const category = document.getElementById('my_stock_category');
        const sub = document.getElementById('my_stock_sub_category');
        const model = document.getElementById('my_stock_model');
        let subsByCategory = {};
        try { subsByCategory = JSON.parse(box.dataset.subs || '{}'); } catch (e) {}
        \$.fn.dataTable.ext.search.push(function(settings, data, dataIndex){
            if(settings.nTable.id !== 'my-stock-table') return true;
            const row = settings.aoData[dataIndex].nTr;
            if(category.value !== '' && row.dataset.category !== category.value) return false;
            if(sub.value !== '' && row.dataset.subCategory !== sub.value) return false;
            if(model && model.value !== '' && (row.dataset.model || '') !== model.value) return false;
            return true;
        });
        const redraw = function(){ if(\$.fn.DataTable.isDataTable('#my-stock-table')) \$('#my-stock-table').DataTable().draw(); };
        category.addEventListener('change', function(){
            const list = subsByCategory[category.value] || [];
            sub.innerHTML = '<option value="">All</option>';
            list.forEach(function(name){ const option = document.createElement('option'); option.value = name; option.textContent = name; sub.appendChild(option); });
            sub.disabled = category.value === '';
            sub.title = sub.disabled ? 'Select a category first' : '';
            redraw();
        });
        sub.addEventListener('change', redraw);
        if(model) model.addEventListener('change', redraw);
    })();
    function destroyStockTable(){
        // The filter lives inside the table's wrapper; keep it out of the way while the table is rebuilt.
        \$('#my-stock-filter').appendTo('#my-stock-filter-holder');
        if(\$ && \$.fn.DataTable && \$.fn.DataTable.isDataTable('#my-stock-table')){
            \$('#my-stock-table').DataTable().destroy();
        }
    }
    initStockTable();

    // Stock Add/Remove History: 10 entries per page with search.
    function initHistoryTable(){
        if(!\$ || !\$.fn.DataTable) return;
        \$('#adjust-history-table').DataTable({
            pageLength: 10,
            order: [],
            autoWidth: false,
            language: {emptyTable: 'No stock has been added or removed in this branch yet.'}
        });
        // The Variant column only shows when an entry has variants.
        \$('#adjust-history-table').DataTable().column(3).visible(!!document.querySelector('#adjust-history-body tr[data-has-variant]'));
    }
    function destroyHistoryTable(){
        if(\$ && \$.fn.DataTable && \$.fn.DataTable.isDataTable('#adjust-history-table')){
            \$('#adjust-history-table').DataTable().destroy();
        }
    }
    initHistoryTable();

    if(form) addRow();
})();
</script>
HTML;
// Barcode pictures in My Stock: clicking one opens the barcode print popup (as on Products).
$my_stock_barcode_config = [
    'url' => app_path('products/barcode_print.php'),
    'labelsUrl' => is_admin_user() ? app_path('user_management/barcode_labels.php') : '',
];
// Barcode column kept narrow here (the barcode picture smaller than on Products).
$page_script .= '<style>#my-stock-table .my-stock-barcode{width:100px;min-width:0;white-space:nowrap}#my-stock-table .my-stock-barcode .product-barcode-img svg{width:90px;height:28px}</style>
<script src="' . htmlspecialchars(app_path('adminlte/plugins/jsbarcode/JsBarcode.code128.min.js')) . '"></script>
<script>window.BARCODE_PRINT = ' . json_encode($my_stock_barcode_config, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>
<script src="' . htmlspecialchars(app_path('assets/js/barcode_print_popup.js') . '?v=' . @filemtime(dirname(__DIR__) . '/assets/js/barcode_print_popup.js')) . '"></script>
<script src="' . htmlspecialchars(app_path('assets/js/table_progressive_load.js') . '?v=' . @filemtime(dirname(__DIR__) . '/assets/js/table_progressive_load.js')) . '"></script>';
require_once '../includes/footer.php';
?>
