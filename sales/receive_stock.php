<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/fifo_inventory_helper.php';
require_once '../includes/product_image_helper.php';
require_once '../includes/distribution_display_helper.php';
require_once '../includes/stock_request_helper.php';
require_once '../includes/product_serial_helper.php';

$user_id = (int)$_SESSION['user_id'];
$warehouse_receipt_mode = !empty($warehouse_receipt_mode) && stock_can_manage_warehouse($conn);
$branch_id = $warehouse_receipt_mode ? stock_warehouse_id($conn, $user_id) : selected_branch_id($conn, true);
$message = $_SESSION['stock_receive_message'] ?? '';
$message_at = $_SESSION['stock_receive_message_at'] ?? '';
unset($_SESSION['stock_receive_message'], $_SESSION['stock_receive_message_at']);
$error = '';

if (!company_multi_branch_enabled($conn, $user_id)) {
    header('Location: create_invoice.php');
    exit;
}

// Every active location of the company, and how each one is named on this page.
$warehouse_location_id = (int)stock_warehouse_id($conn, $user_id);
$locations = [];
$location_result = mysqli_query($conn, "SELECT id,branch_name,branch_code,is_head_office FROM branches WHERE user_id={$user_id} AND status='active' ORDER BY CASE WHEN id={$warehouse_location_id} THEN 0 WHEN is_head_office=1 THEN 1 ELSE 2 END, branch_name");
while ($location_result && ($location = mysqli_fetch_assoc($location_result))) {
    $locations[(int)$location['id']] = $location;
}
$location_kind = static fn($id) => (int)$id === $warehouse_location_id ? 'Warehouse' : 'Branch';
$location_label = static function ($id) use ($locations) {
    $location = $locations[(int)$id] ?? null;
    if (!$location) return 'Location #' . (int)$id;
    return ($location['is_head_office'] ? 'Head Office' : $location['branch_name']) . (!empty($location['branch_code']) ? ' [' . $location['branch_code'] . ']' : '');
};
// Admin: Send Product can start from any location (From is a choice), not only the one selected.
$send_from_choice = is_admin_user();
$direction_badge = static fn($from, $to) => '<span class="badge badge-light border">' . $location_kind($from) . ' &rarr; ' . $location_kind($to) . '</span>';

// Date of a send / a receipt (user, 2027-01-02): picked on the form, today by default, never in the
// future. The send keeps its time of day with the picked date; a receipt dates its new stock there too.
$rs_pick_date = static function ($value) {
    $value = trim((string)$value);
    if ($value === '') return date('Y-m-d');
    $time = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$time || $time->format('Y-m-d') !== $value) throw new RuntimeException('Pick a valid date.');
    if ($value > date('Y-m-d')) throw new RuntimeException('The date cannot be in the future.');
    return $value;
};
$rs_date_sent = static function ($conn, $user_id, array $ids, $date) {
    $ids = implode(',', array_map('intval', $ids) ?: [0]);
    $stmt = mysqli_prepare($conn, "UPDATE stock_distributions SET created_at=CONCAT(?, ' ', TIME(created_at)) WHERE user_id=? AND id IN ({$ids})");
    mysqli_stmt_bind_param($stmt, 'si', $date, $user_id);
    mysqli_stmt_execute($stmt);
};
$rs_date_received = static function ($conn, $user_id, array $ids, $date) {
    $ids = implode(',', array_map('intval', $ids) ?: [0]);
    $stmt = mysqli_prepare($conn, "UPDATE stock_distributions SET received_at=CONCAT(?, ' ', TIME(COALESCE(received_at, NOW()))) WHERE user_id=? AND id IN ({$ids}) AND status='accepted'");
    mysqli_stmt_bind_param($stmt, 'si', $date, $user_id);
    mysqli_stmt_execute($stmt);
    $stmt = mysqli_prepare($conn, "UPDATE stock_batches b INNER JOIN stock_distribution_items i ON i.destination_batch_id=b.id SET b.batch_date=? WHERE b.user_id=? AND i.distribution_id IN ({$ids})");
    mysqli_stmt_bind_param($stmt, 'si', $date, $user_id);
    mysqli_stmt_execute($stmt);
};

// Send stock from this location: Warehouse > Branch, Branch > Warehouse or Branch > Branch.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'send_stock') {
    $send_transaction = false;
    try {
        $base_request_key = (string)($_POST['request_key'] ?? '');
        $to_branch_id = (int)($_POST['to_branch_id'] ?? 0);
        $send_from_id = $branch_id;
        if ($send_from_choice && isset($locations[(int)($_POST['from_branch_id'] ?? 0)])) $send_from_id = (int)$_POST['from_branch_id'];
        $product_ids = $_POST['product_id'] ?? [];
        $quantities = $_POST['quantity'] ?? [];
        $variant_quantities = $_POST['variant_quantity'] ?? [];
        $variant_names = $_POST['variant_name'] ?? [];
        if (!is_array($product_ids) || !preg_match('/^[a-f0-9]{32,64}$/', $base_request_key)) throw new RuntimeException('Invalid send request. Reload the page and try again.');
        if (!isset($locations[$to_branch_id]) || $to_branch_id === $send_from_id) throw new RuntimeException('Select where the stock goes.');
        $note = (string)($_POST['note'] ?? '');
        $send_date = $rs_pick_date($_POST['send_date'] ?? '');
        $distribution_ids = [];
        mysqli_begin_transaction($conn);
        $send_transaction = true;
        foreach ($product_ids as $line_index => $product_id) {
            $product_id = (int)$product_id;
            if ($product_id <= 0) continue;
            $line_variants = $variant_quantities[$line_index] ?? [];
            if (is_array($line_variants) && $line_variants) {
                foreach ($line_variants as $variant_index => $quantity) {
                    $quantity = (float)$quantity;
                    if ($quantity <= 0) continue;
                    $variant_name = (string)($variant_names[$line_index][$variant_index] ?? '');
                    $request_key = substr(hash('sha256', $base_request_key . '|' . $line_index . '|' . $variant_name), 0, 48);
                    $distribution_ids[] = fifo_inventory_distribute($conn, $user_id, $to_branch_id, $product_id, $quantity, $request_key, $note, $send_from_id, $variant_name, $base_request_key, false);
                }
            } else {
                $quantity = (float)($quantities[$line_index] ?? 0);
                if ($quantity <= 0) continue;
                $request_key = substr(hash('sha256', $base_request_key . '|' . $line_index), 0, 48);
                $distribution_ids[] = fifo_inventory_distribute($conn, $user_id, $to_branch_id, $product_id, $quantity, $request_key, $note, $send_from_id, '', $base_request_key, false);
            }
        }
        if (!$distribution_ids) throw new RuntimeException('Add a product and enter at least one quantity.');
        // Branch > Branch sent by the company admin: received at the destination at once (all of
        // it, in the same save), so the stock is there to sell without a Receive step. Sends to or
        // from the Warehouse, and managers' sends, still wait for Receive.
        $auto_receive = is_admin_user() && !is_manager_user()
            && $send_from_id !== $warehouse_location_id && $to_branch_id !== $warehouse_location_id;
        if ($auto_receive) {
            foreach (array_unique(array_map('intval', $distribution_ids)) as $distribution_id) {
                $pending = mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM stock_distributions WHERE id={$distribution_id} AND user_id={$user_id} AND status='pending' LIMIT 1"));
                if ($pending) fifo_inventory_receive_distribution($conn, $user_id, $distribution_id, 0, $to_branch_id, null, false);
            }
        }
        $rs_date_sent($conn, $user_id, $distribution_ids, $send_date);
        if ($auto_receive) $rs_date_received($conn, $user_id, $distribution_ids, $send_date);
        mysqli_commit($conn);
        $send_transaction = false;
        $_SESSION['stock_receive_message'] = 'Stock sent' . ($send_from_id !== $branch_id ? ' from ' . $location_label($send_from_id) : '') . ' to ' . $location_label($to_branch_id) . ($auto_receive ? ' and received there: it is in their stock now.' : '. It will be added there once they receive it.');
        header('Location: receive_stock.php');
        exit;
    } catch (Throwable $e) {
        if ($send_transaction) mysqli_rollback($conn);
        $error = $e->getMessage();
    }
}

// Product Sent -> Edit: a send not received yet gets a new destination and quantities (0 takes a
// product out). Branch > Branch by the company admin is then received at once, as on Send.
// Del: the whole send is taken back (a received one first leaves the other location again).
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && in_array($_POST['action'] ?? '', ['sent_edit', 'sent_delete'], true)) {
    $edit_transaction = false;
    try {
        $edit_quantities = $_POST['edit_quantity'] ?? [];
        if (($_POST['action'] ?? '') === 'sent_delete') {
            $edit_quantities = array_fill_keys(array_map('intval', explode(',', (string)($_POST['ids'] ?? ''))), 0);
            unset($edit_quantities[0]);
            $first = mysqli_fetch_row(mysqli_query($conn, 'SELECT to_branch_id FROM stock_distributions WHERE user_id=' . (int)$user_id . ' AND id=' . (int)(array_key_first($edit_quantities) ?? 0)));
            $_POST['to_branch_id'] = (int)($first[0] ?? 0);
        }
        $to_branch_id = (int)($_POST['to_branch_id'] ?? 0);
        if (!is_array($edit_quantities) || !$edit_quantities) throw new RuntimeException('Reload this page and try again.');
        if (!isset($locations[$to_branch_id])) throw new RuntimeException('Select where the stock goes.');
        mysqli_begin_transaction($conn);
        $edit_transaction = true;
        // A received send (Branch > Branch by the admin): only the company admin changes it, and only
        // while what arrived is untouched there; it is taken back to "sent" first.
        foreach (array_keys($edit_quantities) as $edit_id) {
            $edit_status = mysqli_fetch_row(mysqli_query($conn, 'SELECT status FROM stock_distributions WHERE user_id=' . (int)$user_id . ' AND id=' . (int)$edit_id));
            if (($edit_status[0] ?? '') === 'accepted') {
                if (!is_admin_user() || is_manager_user()) throw new RuntimeException('This send is already received, so only the admin can change it.');
                fifo_inventory_unreceive_distribution($conn, $user_id, (int)$edit_id);
            }
        }
        $kept_ids = fifo_inventory_edit_distributions($conn, $user_id, $edit_quantities, $to_branch_id);
        $edit_from = (int)(mysqli_fetch_row(mysqli_query($conn, 'SELECT from_branch_id FROM stock_distributions WHERE id=' . (int)($kept_ids[0] ?? 0)))[0] ?? 0);
        $edit_auto = $kept_ids && is_admin_user() && !is_manager_user() && $edit_from !== $warehouse_location_id && $to_branch_id !== $warehouse_location_id;
        if ($edit_auto) {
            foreach ($kept_ids as $kept_id) fifo_inventory_receive_distribution($conn, $user_id, $kept_id, 0, $to_branch_id, null, false);
        }
        // The date picked on Edit (the send's own date by default).
        if ($kept_ids && ($_POST['action'] ?? '') === 'sent_edit') {
            $edit_date = $rs_pick_date($_POST['edit_date'] ?? '');
            $rs_date_sent($conn, $user_id, $kept_ids, $edit_date);
            if ($edit_auto) $rs_date_received($conn, $user_id, $kept_ids, $edit_date);
        }
        mysqli_commit($conn);
        $edit_transaction = false;
        $_SESSION['stock_receive_message'] = !$kept_ids ? 'Send deleted: the stock is back where it was sent from.'
            : ('Send changed: ' . $location_label($to_branch_id) . ($edit_auto ? ', received there.' : ', waiting for them to receive it.'));
        header('Location: receive_stock.php');
        exit;
    } catch (Throwable $e) {
        if ($edit_transaction) mysqli_rollback($conn);
        $error = $e->getMessage();
    }
}

// Product requests: ask another location for stock, and answer requests made to this one.
$request_tables_ready = stock_request_schema($conn);
$post_action = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? (string)($_POST['action'] ?? '') : '';
if (in_array($post_action, ['request_stock', 'request_send', 'request_reject', 'request_cancel'], true)) {
    try {
        if (!$request_tables_ready) throw new RuntimeException('Product requests are not available right now.');
        if ($post_action === 'request_stock') {
            $source_branch_id = (int)($_POST['source_branch_id'] ?? 0);
            if (!isset($locations[$source_branch_id]) || $source_branch_id === $branch_id) throw new RuntimeException('Select the location you want product from.');
            $lines = [];
            $product_ids = $_POST['product_id'] ?? [];
            foreach (is_array($product_ids) ? $product_ids : [] as $line_index => $product_id) {
                $line_variants = $_POST['variant_quantity'][$line_index] ?? [];
                if (is_array($line_variants) && $line_variants) {
                    foreach ($line_variants as $variant_index => $quantity) {
                        $lines[] = [(int)$product_id, (string)($_POST['variant_name'][$line_index][$variant_index] ?? ''), (float)$quantity];
                    }
                } else {
                    $lines[] = [(int)$product_id, '', (float)($_POST['quantity'][$line_index] ?? 0)];
                }
            }
            stock_request_create($conn, $user_id, $branch_id, $source_branch_id, $lines, (string)($_POST['note'] ?? ''), (string)($_POST['request_key'] ?? ''));
            $_SESSION['stock_receive_message'] = 'Product request sent to ' . $location_label($source_branch_id) . '. You will be notified when they send it.';
        } elseif ($post_action === 'request_send') {
            $send = $_POST['send_quantity'] ?? [];
            stock_request_send($conn, $user_id, (int)($_POST['request_id'] ?? 0), $branch_id, is_array($send) ? array_map('floatval', $send) : [], (string)($_POST['response_note'] ?? ''));
            $_SESSION['stock_receive_message'] = 'Requested product sent. It will be added there once they receive it.';
        } else {
            $close_status = $post_action === 'request_reject' ? 'rejected' : 'cancelled';
            stock_request_close($conn, $user_id, (int)($_POST['request_id'] ?? 0), $branch_id, $close_status, (string)($_POST['response_note'] ?? ''));
            $_SESSION['stock_receive_message'] = 'Product request ' . $close_status . '.';
        }
        $_SESSION['stock_receive_message_at'] = 'requests';
        header('Location: receive_stock.php#' . ($post_action === 'request_cancel' || $post_action === 'request_stock' ? 'requests-outgoing' : 'product-requests'));
        exit;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

if ($post_action === '' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $receipts = $_POST['distribution_received'] ?? [];
        if(!is_array($receipts) || empty($receipts)){ throw new RuntimeException('Reload this page and select a stock receipt.'); }
        $damages = [];
        $serial_receipts = [];
        $total_sent_quantity = 0.0;
        $total_received_quantity = 0.0;
        foreach($receipts as $distribution_id => $received_quantity){
            $distribution_id = (int)$distribution_id;
            if(!is_scalar($received_quantity) || !is_numeric($received_quantity)) throw new RuntimeException('Invalid received quantity.');
            $received_quantity = (float)$received_quantity;
            $distribution = mysqli_fetch_assoc(mysqli_query($conn, "SELECT quantity,variant_name FROM stock_distributions WHERE id={$distribution_id} AND user_id={$user_id} AND to_branch_id={$branch_id} AND status='pending'"));
            $sent_quantity = (float)($distribution['quantity'] ?? 0);
            $variant_label = trim((string)($distribution['variant_name'] ?? ''));
            if(!$distribution || !is_finite($received_quantity) || $received_quantity < 0 || floor($received_quantity) !== $received_quantity || $received_quantity > $sent_quantity){
                throw new RuntimeException(($variant_label !== '' ? $variant_label . ': ' : '') . 'Received quantity cannot exceed sent quantity.');
            }
            $total_sent_quantity += $sent_quantity;
            $total_received_quantity += $received_quantity;
            $damages[$distribution_id] = $sent_quantity - $received_quantity;
            // Serials sent with this row: the ticked ones arrive good.
            $sent_serials = product_serial_in_transit($conn, $user_id, [$distribution_id])[$distribution_id] ?? [];
            if($sent_serials){
                $serial_receipts[$distribution_id] = product_serial_check_receipt($sent_serials, $_POST['distribution_serials'][$distribution_id] ?? [], $sent_quantity, $received_quantity, $variant_label !== '' ? $variant_label : 'Serials');
            }
        }
        if($total_received_quantity > $total_sent_quantity){
            throw new RuntimeException('Total received quantity cannot exceed total sent quantity.');
        }
        $received_date = $rs_pick_date($_POST['received_date'] ?? '');
        $sent_on = (string)(mysqli_fetch_row(mysqli_query($conn, 'SELECT MAX(DATE(created_at)) FROM stock_distributions WHERE user_id=' . (int)$user_id . ' AND id IN (' . implode(',', array_map('intval', array_keys($damages)) ?: [0]) . ')'))[0] ?? '');
        if($sent_on !== '' && $received_date < $sent_on){
            throw new RuntimeException('The receive date cannot be before the send date (' . date('d-m-Y', strtotime($sent_on)) . ').');
        }
        foreach($damages as $distribution_id => $damaged_quantity){
            fifo_inventory_receive_distribution($conn, $user_id, $distribution_id, $damaged_quantity, $branch_id, $serial_receipts[$distribution_id] ?? null);
        }
        $rs_date_received($conn, $user_id, array_keys($damages), $received_date);
        $_SESSION['stock_receive_message'] = 'Product stock received successfully.';
        header('Location: receive_stock.php');
        exit;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$pending = mysqli_query($conn, "SELECT d.*,p.product_name,p.sku,p.photo_path,fb.branch_name AS from_branch_name,fb.is_head_office AS from_head_office
    FROM stock_distributions d
    INNER JOIN products p ON p.id=d.product_id AND p.user_id=d.user_id
    INNER JOIN branches fb ON fb.id=d.from_branch_id AND fb.user_id=d.user_id
    WHERE d.user_id={$user_id} AND d.to_branch_id={$branch_id} AND d.status='pending'
    ORDER BY d.created_at ASC,d.id ASC");

$pending_groups = [];
$selected_distribution_id = max(0, (int)($_GET['distribution_id'] ?? 0));
$selected_group_key = '';
while($pending && ($row = mysqli_fetch_assoc($pending))){
    $group_key = implode('|', [$row['transfer_group'] ?: ('legacy-' . $row['created_at']), (int)$row['from_branch_id'], (int)$row['to_branch_id'], $row['note']]);
    if(!isset($pending_groups[$group_key])){
        $pending_groups[$group_key] = ['row' => $row, 'items' => [], 'quantity' => 0];
    }
    $pending_groups[$group_key]['items'][] = $row;
    $pending_groups[$group_key]['quantity'] += (float)$row['quantity'];
    if((int)$row['id'] === $selected_distribution_id){
        $selected_group_key = $group_key;
    }
}
foreach ($pending_groups as &$group) {
    $product_lines = [];
    $codes = [];
    $group['receipt_products'] = [];
    foreach($group['items'] as $item){
        $group['receipt_products'][(int)$item['product_id']][] = $item;
        $product_lines[$item['product_id']]['name'] = $item['product_name'];
        $product_lines[$item['product_id']]['parts'][] = ($item['variant_name'] !== '' ? $item['variant_name'] . ': ' : '') . number_format((float)$item['quantity'], 0);
        if(trim((string)$item['sku']) !== '') $codes[$item['sku']] = true;
    }
    $group['product_summary'] = array_map(static fn($product) => [$product['name'], implode(' || ', $product['parts'])], $product_lines);
    $group['code_summary'] = implode(', ', array_keys($codes));
    $group['row'] = $group['items'][0];
}
unset($group);
// Serials on the way to this location, per transfer row.
$pending_serials = [];
foreach ($pending_groups as $group) { foreach ($group['items'] as $item) { $pending_serials[] = (int)$item['id']; } }
$pending_serials = product_serial_in_transit($conn, $user_id, $pending_serials);

$sent_pending = mysqli_query($conn, "SELECT d.*,p.product_name,p.sku,p.photo_path,tb.branch_name AS to_branch_name,tb.branch_code AS to_branch_code,tb.is_head_office AS to_head_office
    FROM stock_distributions d
    INNER JOIN products p ON p.id=d.product_id AND p.user_id=d.user_id
    INNER JOIN branches tb ON tb.id=d.to_branch_id AND tb.user_id=d.user_id
    WHERE d.user_id={$user_id}" . ($send_from_choice ? '' : " AND d.from_branch_id={$branch_id}") . "
      AND (d.status='pending' OR d.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY))
    ORDER BY d.created_at DESC,d.id DESC LIMIT 300");
$sent_groups = [];
while ($sent_pending && ($row = mysqli_fetch_assoc($sent_pending))) {
    $group_key = json_encode([
        $row['transfer_group'] ?: ('legacy-' . $row['created_at']),
        (int)$row['from_branch_id'], (int)$row['to_branch_id'], $row['note'], $row['status']
    ]);
    if (!isset($sent_groups[$group_key])) {
        $sent_groups[$group_key] = ['row' => $row, 'items' => [], 'quantity' => 0];
    }
    $sent_groups[$group_key]['items'][] = $row;
    $sent_groups[$group_key]['quantity'] += (float)$row['quantity'];
}
foreach ($sent_groups as &$group) {
    $product_lines = [];
    $codes = [];
    foreach ($group['items'] as $item) {
        $product_lines[$item['product_id']]['name'] = $item['product_name'];
        $product_lines[$item['product_id']]['parts'][] = ($item['variant_name'] !== '' ? $item['variant_name'] . ': ' : '') . number_format((float)$item['quantity'], 0);
        if (trim((string)$item['sku']) !== '') $codes[$item['sku']] = true;
    }
    $group['product_summary'] = array_map(static fn($product) => [$product['name'], implode(' || ', $product['parts'])], $product_lines);
    $group['code_summary'] = implode(', ', array_keys($codes));
    $group['row'] = $group['items'][0];
}
unset($group);

$incoming_requests = $request_tables_ready ? stock_request_list($conn, $user_id, $branch_id, 'incoming') : [];
$my_requests = $request_tables_ready ? stock_request_list($conn, $user_id, $branch_id, 'outgoing') : [];

$received_history = mysqli_query($conn, "SELECT MIN(d.id) AS id,MIN(d.created_at) AS created_at,MIN(d.reference_no) AS reference_no,MAX(d.received_at) AS received_at,SUM(d.total_cost) AS total_cost,d.user_id,d.from_branch_id,d.to_branch_id,d.note,
    SUM(d.quantity) AS sent_quantity,SUM(d.quantity-d.damaged_quantity) AS received_quantity,SUM(d.damaged_quantity) AS damaged_quantity,
    GROUP_CONCAT(JSON_ARRAY(p.product_name,d.variant_summary) ORDER BY d.id SEPARATOR ',') AS product_summary,
    GROUP_CONCAT(DISTINCT p.sku ORDER BY p.sku SEPARATOR ', ') AS sku_summary,
    GROUP_CONCAT(CASE WHEN d.damaged_quantity>0 THEN CONCAT(p.product_name,' · ',d.damaged_variant_summary) ELSE NULL END ORDER BY d.id SEPARATOR ' || ') AS damaged_variant_summary,
    fb.branch_name AS from_branch_name,fb.is_head_office AS from_head_office,fb.branch_code AS from_branch_code,tb.branch_name AS to_branch_name,tb.is_head_office AS to_head_office,tb.branch_code AS to_branch_code
    FROM (
        SELECT MIN(id) AS id,MAX(id) AS last_id,MIN(created_at) AS created_at,MIN(reference_no) AS reference_no,MAX(received_at) AS received_at,
            user_id,from_branch_id,to_branch_id,product_id,status,note,
            COALESCE(NULLIF(transfer_group,''),CONCAT('legacy-',created_at)) AS voucher_key,
            SUM(total_cost) AS total_cost,SUM(quantity) AS quantity,SUM(damaged_quantity) AS damaged_quantity,
            GROUP_CONCAT(CONCAT(CASE WHEN COALESCE(variant_name,'')<>'' THEN CONCAT(variant_name,': ') ELSE '' END,FORMAT(quantity-damaged_quantity,0)) ORDER BY id SEPARATOR ' || ') AS variant_summary,
            GROUP_CONCAT(CASE WHEN damaged_quantity>0 THEN CONCAT(CASE WHEN COALESCE(variant_name,'')<>'' THEN CONCAT(variant_name,': ') ELSE '' END,FORMAT(damaged_quantity,0)) ELSE NULL END ORDER BY id SEPARATOR ' || ') AS damaged_variant_summary
        FROM stock_distributions
        WHERE user_id={$user_id} AND to_branch_id={$branch_id} AND status='accepted'
        GROUP BY user_id,from_branch_id,to_branch_id,product_id,status,note,COALESCE(NULLIF(transfer_group,''),CONCAT('legacy-',created_at))
    ) d
    INNER JOIN products p ON p.id=d.product_id AND p.user_id=d.user_id
    INNER JOIN branches fb ON fb.id=d.from_branch_id AND fb.user_id=d.user_id
    INNER JOIN branches tb ON tb.id=d.to_branch_id AND tb.user_id=d.user_id
    WHERE d.user_id={$user_id} AND d.to_branch_id={$branch_id} AND d.status='accepted'
    GROUP BY d.voucher_key,d.user_id,d.from_branch_id,d.to_branch_id,d.note,fb.branch_name,fb.is_head_office,fb.branch_code,tb.branch_name,tb.is_head_office,tb.branch_code
    ORDER BY MAX(d.received_at) DESC,MAX(d.last_id) DESC LIMIT 500");

// Sale by Model (Model in the products' Purchase Details): a Model box left of Product in Send /
// Request Product; picking one lists only that model's products (user, 2027-01-02).
require_once '../includes/sale_by_model_helper.php';
$rs_model_map = sale_by_model_enabled($conn, (int)$user_id) ? sale_by_model_map($conn, (int)$user_id) : [];
$rs_model_on = !empty($rs_model_map);
// Brand (the product's sub category) after its name: "BEARING [Brand: ABBA]" (user, 2027-01-02).
$rs_brand_map = [];
$rs_brand_result = mysqli_query($conn, "SELECT id, sub_category FROM products WHERE user_id=" . (int)$user_id . " AND sub_category IS NOT NULL AND sub_category<>''");
while ($rs_brand_result && ($rs_brand_row = mysqli_fetch_row($rs_brand_result))) $rs_brand_map[(int)$rs_brand_row[0]] = trim((string)$rs_brand_row[1]);
$rs_model_cell = fn($cls) => $rs_model_on ? '<div class="form-group col-md-3"><label>Model</label><select class="form-control ' . $cls . '"><option value="">All models</option></select></div>' : '';
require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<section class="content"><div class="container-fluid"><div class="card card-outline card-success">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-shipping-fast mr-2"></i>Send Product</h3></div>
    <div class="card-body">
        <?php if ($message !== '' && $message_at !== 'requests') { ?><div class="alert alert-success"><?= htmlspecialchars($message); ?></div><?php } ?>
        <?php if ($error !== '') { ?><div class="alert alert-danger"><?= htmlspecialchars($error); ?></div><?php } ?>
        <p class="text-muted mb-3">Send stock from <strong><?= htmlspecialchars($location_label($branch_id)); ?></strong> (<?= $location_kind($branch_id); ?>) to the warehouse or another branch. It leaves this location now and is added there when they receive it.</p>
        <form method="post" id="send-stock-form">
            <input type="hidden" name="stock_csrf" value="<?= htmlspecialchars(stock_csrf_token()); ?>">
            <input type="hidden" name="action" value="send_stock">
            <input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(24)); ?>">
            <div class="form-row">
                <?php if ($send_from_choice) { ?>
                <div class="form-group col-md-4"><label for="send-from">From</label>
                    <select id="send-from" name="from_branch_id" class="form-control" required>
                        <?php foreach (['Warehouse', 'Branch'] as $kind) { $group = array_filter($locations, fn($location) => $location_kind($location['id']) === $kind); if (!$group) continue; ?>
                            <optgroup label="<?= $kind === 'Warehouse' ? 'Main Warehouse' : 'Branches'; ?>">
                                <?php foreach ($group as $location) { ?><option value="<?= (int)$location['id']; ?>" data-kind="<?= $kind; ?>" <?= (int)$location['id'] === $branch_id ? 'selected' : ''; ?>><?= htmlspecialchars($location_label($location['id'])); ?></option><?php } ?>
                            </optgroup>
                        <?php } ?>
                    </select>
                </div>
                <?php } else { ?>
                <div class="form-group col-md-4"><label>From</label><input class="form-control" value="<?= htmlspecialchars($location_label($branch_id) . ' (' . $location_kind($branch_id) . ')'); ?>" readonly></div>
                <?php } ?>
                <div class="form-group col-md-4"><label for="send-to">To</label>
                    <select id="send-to" name="to_branch_id" class="form-control" required>
                        <option value="">Select location</option>
                        <?php foreach (['Warehouse', 'Branch'] as $kind) { $group = array_filter($locations, fn($location) => $location_kind($location['id']) === $kind && ($send_from_choice || (int)$location['id'] !== $branch_id)); if (!$group) continue; ?>
                            <optgroup label="<?= $kind === 'Warehouse' ? 'Main Warehouse' : 'Branches'; ?>">
                                <?php foreach ($group as $location) { ?><option value="<?= (int)$location['id']; ?>" data-kind="<?= $kind; ?>" data-direction="<?= $location_kind($branch_id) . ' → ' . $kind; ?>"<?= $send_from_choice && (int)$location['id'] === $branch_id ? ' hidden disabled' : ''; ?>><?= htmlspecialchars($location_label($location['id'])); ?></option><?php } ?>
                            </optgroup>
                        <?php } ?>
                    </select>
                </div>
                <div class="form-group col-md-2"><label for="send-date">Date</label><input type="date" id="send-date" name="send_date" class="form-control" value="<?= date('Y-m-d'); ?>" max="<?= date('Y-m-d'); ?>" required></div>
                <div class="form-group col-md-2 d-flex align-items-end"><span id="send-direction" class="badge badge-info p-2" hidden></span></div>
            </div>
            <div id="send-lines">
                <div class="form-row send-line">
                    <?= $rs_model_cell('send-model'); ?>
                    <div class="form-group <?= $rs_model_on ? 'col-md-5' : 'col-md-6'; ?>"><label>Product / Available</label><select name="product_id[]" class="form-control send-product"><option value="">Loading products…</option></select></div>
                    <div class="form-group <?= $rs_model_on ? 'col-md-4' : 'col-md-6'; ?>"><label>Quantity</label><div class="send-quantity-wrap"><input class="form-control" type="number" disabled></div></div>
                </div>
            </div>
            <button class="btn btn-outline-success btn-sm mb-3" type="button" id="send-add-line"><i class="fas fa-plus mr-1"></i>Add more</button>
            <div class="form-row"><div class="form-group col-md-6"><label for="send-note">Note</label><input id="send-note" class="form-control" name="note" maxlength="500" placeholder="Optional"></div></div>
            <button class="btn btn-success" type="submit"><i class="fas fa-paper-plane mr-1"></i>Send Product</button>
        </form>
    </div>
</div></div></section>

<section class="content"><div class="container-fluid"><div class="card">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-truck mr-2"></i>Product Sent</h3></div>
    <div class="card-body"><div class="table-responsive"><table class="table table-bordered table-striped mb-0">
        <thead><tr><th>Photo</th><th>Reference</th><th>Date</th><th>To</th><th>Product</th><th>Code</th><th>Sent Qty</th><th>Status</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($sent_groups as $group) { $row = $group['row']; ?>
            <tr>
                <td><img src="<?= htmlspecialchars(product_image_url($conn, $row['photo_path'] ?? '')); ?>" alt="" style="width:38px;height:38px;object-fit:cover;border-radius:3px"></td>
                <td><?= htmlspecialchars(trim((string)($row['reference_no'] ?? '')) ?: ('D-' . date('dmy', strtotime($row['created_at'])) . (int)$row['id'])); ?></td>
                <td><?= htmlspecialchars(app_date($row['created_at'])); ?></td>
                <td><?php if ($send_from_choice && (int)$row['from_branch_id'] !== (int)$branch_id) { // Admin: sends from every location are listed, so where it left from is shown. ?><small class="d-block text-muted">From <?= htmlspecialchars($location_label($row['from_branch_id'])); ?></small><?php } ?><?= htmlspecialchars(($row['to_head_office'] ? 'Head Office' : $row['to_branch_name']) . (!empty($row['to_branch_code']) ? ' [' . $row['to_branch_code'] . ']' : '')); ?><div class="mt-1"><?= $direction_badge($row['from_branch_id'], $row['to_branch_id']); ?></div></td>
                <td><?= distribution_product_blocks($group['product_summary']); ?></td>
                <td><?= htmlspecialchars($group['code_summary']); ?></td>
                <td><?= number_format($group['quantity'], 0); ?></td>
                <?php $sent_received = $row['status'] === 'accepted'; ?>
                <td><?php if ($sent_received) { ?><span class="badge badge-success">Received</span><small class="d-block text-muted"><?= htmlspecialchars(app_date($row['received_at'] ?? $row['created_at'])); ?></small><?php } else { ?><span class="badge badge-warning">Pending</span><small class="d-block text-muted">Awaiting receipt</small><?php } ?></td>
                <?php
                $edit_lines = array_map(static fn($item) => ['id' => (int)$item['id'], 'name' => (string)$item['product_name'], 'variant' => (string)$item['variant_name'], 'qty' => (float)$item['quantity']], $group['items']);
                // Edit / Del: a send not received yet; a received one only by the admin, while what arrived is untouched.
                $sent_block = '';
                if ($sent_received) {
                    if (!is_admin_user() || is_manager_user()) $sent_block = 'Already received: only the admin can change it.';
                    else foreach ($group['items'] as $item) { if (($sent_block = fifo_inventory_unreceive_block($conn, $user_id, (int)$item['id'])) !== '') break; }
                }
                ?>
                <td class="text-nowrap"><a href="../warehouse/print_distribution.php?id=<?= (int)$row['id']; ?>" target="_blank" class="btn btn-sm btn-outline-primary" title="Print"><i class="fas fa-print"></i></a>
                    <?php if ($sent_block === '') { ?>
                    <button type="button" class="btn btn-sm btn-outline-warning sent-edit-btn" title="Edit" data-date="<?= htmlspecialchars(date('Y-m-d', strtotime($row['created_at']))); ?>" data-from="<?= (int)$row['from_branch_id']; ?>" data-to="<?= (int)$row['to_branch_id']; ?>" data-ref="<?= htmlspecialchars((string)($row['reference_no'] ?? '')); ?>" data-lines="<?= htmlspecialchars(json_encode($edit_lines), ENT_QUOTES, 'UTF-8'); ?>"><i class="fas fa-edit"></i></button>
                    <form method="post" class="d-inline" onsubmit="return confirm('Delete this send (<?= htmlspecialchars(addslashes((string)($row['reference_no'] ?? ''))); ?>)? The stock goes back to where it was sent from.');"><input type="hidden" name="action" value="sent_delete"><input type="hidden" name="ids" value="<?= htmlspecialchars(implode(',', array_map(static fn($item) => (int)$item['id'], $group['items']))); ?>"><button class="btn btn-sm btn-outline-danger" title="Delete"><i class="fas fa-trash"></i></button></form>
                    <?php } else { ?>
                    <span class="d-inline-block" tabindex="0" title="<?= htmlspecialchars($sent_block); ?>"><button type="button" class="btn btn-sm btn-outline-warning" disabled style="pointer-events:none"><i class="fas fa-edit"></i></button> <button type="button" class="btn btn-sm btn-outline-danger" disabled style="pointer-events:none"><i class="fas fa-trash"></i></button></span>
                    <?php } ?></td>
            </tr>
        <?php } ?>
        <?php if (!$sent_groups) { ?><tr><td colspan="9" class="text-center text-muted py-4">Nothing sent from here in the last 30 days.</td></tr><?php } ?>
        </tbody>
    </table></div></div>
</div></div></section>

<section class="content" id="product-request"><div class="container-fluid"><div class="card card-outline card-info">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-hand-holding-medical mr-2"></i>Request Product</h3></div>
    <div class="card-body">
        <p class="text-muted mb-3">Ask another branch or the warehouse to send product to <strong><?= htmlspecialchars($location_label($branch_id)); ?></strong>. They see it in their request list and send it, or reject it.</p>
        <form method="post" id="request-stock-form">
            <input type="hidden" name="stock_csrf" value="<?= htmlspecialchars(stock_csrf_token()); ?>">
            <input type="hidden" name="action" value="request_stock">
            <input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(24)); ?>">
            <div class="form-row">
                <div class="form-group col-md-4"><label for="request-from">Request From</label>
                    <select id="request-from" name="source_branch_id" class="form-control" required>
                        <option value="">Select location</option>
                        <?php foreach (['Warehouse', 'Branch'] as $kind) { $group = array_filter($locations, fn($location) => $location_kind($location['id']) === $kind && (int)$location['id'] !== $branch_id); if (!$group) continue; ?>
                            <optgroup label="<?= $kind === 'Warehouse' ? 'Main Warehouse' : 'Branches'; ?>">
                                <?php foreach ($group as $location) { ?><option value="<?= (int)$location['id']; ?>" data-direction="<?= $kind . ' → ' . $location_kind($branch_id); ?>"><?= htmlspecialchars($location_label($location['id'])); ?></option><?php } ?>
                            </optgroup>
                        <?php } ?>
                    </select>
                </div>
                <div class="form-group col-md-4"><label>To</label><input class="form-control" value="<?= htmlspecialchars($location_label($branch_id) . ' (' . $location_kind($branch_id) . ')'); ?>" readonly></div>
                <div class="form-group col-md-4 d-flex align-items-end"><span id="request-direction" class="badge badge-info p-2" hidden></span></div>
            </div>
            <div id="request-lines">
                <div class="form-row request-line">
                    <?= $rs_model_cell('request-model'); ?>
                    <div class="form-group <?= $rs_model_on ? 'col-md-5' : 'col-md-6'; ?>"><label>Product / Available there</label><select name="product_id[]" class="form-control request-product"><option value="">Select a location first</option></select></div>
                    <div class="form-group <?= $rs_model_on ? 'col-md-4' : 'col-md-6'; ?>"><label>Quantity</label><div class="request-quantity-wrap"><input class="form-control" type="number" disabled></div></div>
                </div>
            </div>
            <button class="btn btn-outline-info btn-sm mb-3" type="button" id="request-add-line"><i class="fas fa-plus mr-1"></i>Add more</button>
            <div class="form-row"><div class="form-group col-md-6"><label for="request-note">Note</label><input id="request-note" class="form-control" name="note" maxlength="500" placeholder="Optional"></div></div>
            <button class="btn btn-info" type="submit"><i class="fas fa-hand-paper mr-1"></i>Send Request</button>
        </form>
    </div>
</div></div></section>

<?php
$request_status_badge = ['pending' => 'warning', 'sent' => 'success', 'rejected' => 'danger', 'cancelled' => 'secondary'];
$request_items_html = static function ($request, $with_sent) {
    // One block per product; its variants on one line.
    $products = [];
    foreach ($request['items'] as $item) {
        $product_id = (int)$item['product_id'];
        $products[$product_id]['head'] = '<strong>' . htmlspecialchars($item['product_name']) . '</strong>'
            . (trim((string)$item['sku']) !== '' ? ' <small class="text-muted">[' . htmlspecialchars($item['sku']) . ']</small>' : '');
        $products[$product_id]['parts'][] = ($item['variant_name'] !== '' ? htmlspecialchars($item['variant_name']) . ': ' : 'Qty: ') . number_format((float)$item['quantity'], 0)
            . ($with_sent && $request['status'] === 'sent' ? ' (sent ' . number_format((float)$item['sent_quantity'], 0) . ')' : '');
    }
    $html = '';
    foreach ($products as $product) {
        $html .= '<div class="mb-1">' . $product['head'] . '<br><small>' . implode(' · ', $product['parts']) . '</small></div>';
    }
    return $html;
};
$request_total = static fn($request) => array_sum(array_map(static fn($item) => (float)$item['quantity'], $request['items']));
$incoming_pending = count(array_filter($incoming_requests, static fn($request) => $request['status'] === 'pending'));
$my_pending = count(array_filter($my_requests, static fn($request) => $request['status'] === 'pending'));
?>
<section class="content" id="product-requests"><div class="container-fluid"><div class="card card-outline card-info">
    <div class="card-header p-0 border-bottom-0">
        <ul class="nav nav-tabs" role="tablist">
            <li class="nav-item"><a class="nav-link active" data-toggle="tab" href="#requests-incoming" role="tab"><i class="fas fa-inbox mr-1"></i>Requests to <?= htmlspecialchars($location_label($branch_id)); ?> <?php if ($incoming_pending) { ?><span class="badge badge-warning ml-1"><?= $incoming_pending; ?></span><?php } ?></a></li>
            <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#requests-outgoing" role="tab"><i class="fas fa-paper-plane mr-1"></i>My Requests <?php if ($my_pending) { ?><span class="badge badge-secondary ml-1"><?= $my_pending; ?></span><?php } ?></a></li>
        </ul>
    </div>
    <div class="card-body">
        <?php if ($message !== '' && $message_at === 'requests') { ?><div class="alert alert-success"><?= htmlspecialchars($message); ?></div><?php } ?>
        <div class="tab-content">
        <div class="tab-pane fade show active" id="requests-incoming" role="tabpanel">
            <div class="table-responsive"><table class="table table-bordered table-striped mb-0">
                <thead><tr><th>Request</th><th>Date</th><th>Requested By</th><th>Product</th><th>Qty</th><th>Note</th><th>Status</th><th style="min-width:260px">Action</th></tr></thead>
                <tbody>
                <?php foreach ($incoming_requests as $request) { $form_id = 'request-send-' . (int)$request['id']; ?>
                    <tr<?= $request['status'] === 'pending' ? ' class="table-warning"' : ''; ?>>
                        <td class="text-nowrap"><?= htmlspecialchars($request['request_no']); ?></td>
                        <td class="text-nowrap"><?= htmlspecialchars(app_date($request['created_at'])); ?><small class="d-block text-muted"><?= htmlspecialchars(date('h:i A', strtotime($request['created_at']))); ?></small></td>
                        <td><?= htmlspecialchars($location_label($request['requester_branch_id'])); ?><div class="mt-1"><?= $direction_badge($request['source_branch_id'], $request['requester_branch_id']); ?></div><?php if ($request['requested_by_name'] !== '') { ?><small class="d-block text-muted"><?= htmlspecialchars($request['requested_by_name']); ?></small><?php } ?></td>
                        <td><?= $request_items_html($request, true); ?></td>
                        <td><?= number_format($request_total($request), 0); ?></td>
                        <td class="text-break"><?= htmlspecialchars($request['note']); ?></td>
                        <td><span class="badge badge-<?= $request_status_badge[$request['status']] ?? 'light'; ?>"><?= htmlspecialchars(ucfirst($request['status'])); ?></span><?php if ($request['response_note'] !== '') { ?><small class="d-block text-muted"><?= htmlspecialchars($request['response_note']); ?></small><?php } ?></td>
                        <td>
                            <?php if ($request['status'] === 'pending') { ?>
                                <form id="<?= $form_id; ?>" method="post" class="request-send-form">
                                    <input type="hidden" name="stock_csrf" value="<?= htmlspecialchars(stock_csrf_token()); ?>">
                                    <input type="hidden" name="request_id" value="<?= (int)$request['id']; ?>">
                                    <?php foreach ($request['items'] as $item) { ?>
                                        <div class="input-group input-group-sm mb-1">
                                            <div class="input-group-prepend"><span class="input-group-text text-truncate" style="max-width:150px" title="<?= htmlspecialchars($item['product_name']); ?>"><?= htmlspecialchars($item['variant_name'] !== '' ? $item['variant_name'] : $item['product_name']); ?></span></div>
                                            <input type="number" class="form-control" name="send_quantity[<?= (int)$item['id']; ?>]" min="0" max="<?= (int)$item['quantity']; ?>" step="1" value="<?= (int)$item['quantity']; ?>">
                                            <small class="w-100 text-muted request-available" data-product="<?= (int)$item['product_id']; ?>" data-variant="<?= htmlspecialchars($item['variant_name']); ?>"></small>
                                        </div>
                                    <?php } ?>
                                    <input type="text" class="form-control form-control-sm mb-1" name="response_note" maxlength="500" placeholder="Note (optional, reason if rejected)">
                                    <button class="btn btn-success btn-sm" type="submit" name="action" value="request_send"><i class="fas fa-paper-plane mr-1"></i>Send</button>
                                    <button class="btn btn-outline-danger btn-sm" type="submit" name="action" value="request_reject" formnovalidate><i class="fas fa-times mr-1"></i>Reject</button>
                                </form>
                            <?php } else { ?>
                                <small class="text-muted"><?= htmlspecialchars(ucfirst($request['status'])); ?><?= $request['responded_at'] ? ' ' . htmlspecialchars(app_date($request['responded_at'])) : ''; ?><?= $request['responded_by_name'] !== '' ? ' · ' . htmlspecialchars($request['responded_by_name']) : ''; ?></small>
                            <?php } ?>
                        </td>
                    </tr>
                <?php } ?>
                <?php if (!$incoming_requests) { ?><tr><td colspan="8" class="text-center text-muted py-4">No branch has requested product from here.</td></tr><?php } ?>
                </tbody>
            </table></div>
        </div>
        <div class="tab-pane fade" id="requests-outgoing" role="tabpanel">
            <div class="table-responsive"><table class="table table-bordered table-striped mb-0">
                <thead><tr><th>Request</th><th>Date</th><th>Requested From</th><th>Product</th><th>Qty</th><th>Note</th><th>Status</th><th>Action</th></tr></thead>
                <tbody>
                <?php foreach ($my_requests as $request) { ?>
                    <tr>
                        <td class="text-nowrap"><?= htmlspecialchars($request['request_no']); ?></td>
                        <td class="text-nowrap"><?= htmlspecialchars(app_date($request['created_at'])); ?><small class="d-block text-muted"><?= htmlspecialchars(date('h:i A', strtotime($request['created_at']))); ?></small></td>
                        <td><?= htmlspecialchars($location_label($request['source_branch_id'])); ?><div class="mt-1"><?= $direction_badge($request['source_branch_id'], $request['requester_branch_id']); ?></div></td>
                        <td><?= $request_items_html($request, true); ?></td>
                        <td><?= number_format($request_total($request), 0); ?></td>
                        <td class="text-break"><?= htmlspecialchars($request['note']); ?></td>
                        <td><span class="badge badge-<?= $request_status_badge[$request['status']] ?? 'light'; ?>"><?= htmlspecialchars(ucfirst($request['status'])); ?></span>
                            <?php if ($request['status'] === 'sent') { ?><small class="d-block text-muted">Receive it below</small><?php } ?>
                            <?php if ($request['response_note'] !== '') { ?><small class="d-block text-muted"><?= htmlspecialchars($request['response_note']); ?></small><?php } ?></td>
                        <td>
                            <?php if ($request['status'] === 'pending') { ?>
                                <form method="post" onsubmit="return confirm('Cancel this product request?');">
                                    <input type="hidden" name="stock_csrf" value="<?= htmlspecialchars(stock_csrf_token()); ?>">
                                    <input type="hidden" name="action" value="request_cancel">
                                    <input type="hidden" name="request_id" value="<?= (int)$request['id']; ?>">
                                    <button class="btn btn-outline-secondary btn-sm" type="submit"><i class="fas fa-ban mr-1"></i>Cancel</button>
                                </form>
                            <?php } else { ?>
                                <small class="text-muted"><?= $request['responded_at'] ? htmlspecialchars(app_date($request['responded_at'])) : ''; ?><?= $request['responded_by_name'] !== '' ? ' · ' . htmlspecialchars($request['responded_by_name']) : ''; ?></small>
                            <?php } ?>
                        </td>
                    </tr>
                <?php } ?>
                <?php if (!$my_requests) { ?><tr><td colspan="8" class="text-center text-muted py-4">You have not requested product from another location yet.</td></tr><?php } ?>
                </tbody>
            </table></div>
        </div>
    </div></div>
</div></div></section>

<section class="content" id="product-receive"><div class="container-fluid"><div class="card card-outline card-primary">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-truck-loading mr-2"></i>Product Receive</h3></div>
    <div class="card-body">
        <?php if ($warehouse_receipt_mode) { ?><a href="index.php" class="btn btn-outline-secondary mb-3">Back to Main Warehouse</a><?php } ?>
        <div class="table-responsive"><table class="table table-bordered table-striped mb-0">
    <thead><tr><th>Photo</th><th>Reference</th><th>From</th><th style="min-width:220px">Product</th><th>Good Received Qty</th><th>Action</th></tr></thead>
            <tbody>
            <?php if (!empty($pending_groups)) { foreach ($pending_groups as $group_key => $group) { $row = $group['row']; $is_selected_request = $group_key === $selected_group_key; ?>
                <tr id="receive-request-<?= (int)$row['id']; ?>" class="<?= $is_selected_request ? 'table-primary' : ''; ?>"><td><img src="<?= htmlspecialchars(product_image_url($conn, $row['photo_path'] ?? '')); ?>" alt="" style="width:38px;height:38px;object-fit:cover;border-radius:3px"></td>
                    <td><?= htmlspecialchars(trim((string)($row['reference_no'] ?? '')) ?: ('D-' . date('dmy', strtotime($row['created_at'])) . (int)$row['id'])); ?></td><td><?= htmlspecialchars($row['from_head_office'] ? 'Head Office' : $row['from_branch_name']); ?><div class="mt-1"><?= $direction_badge($row['from_branch_id'], $row['to_branch_id']); ?></div></td>
                    <td><?= distribution_product_blocks(array_map(static fn($product) => [$product[0], 'Sent: ' . $product[1]], $group['product_summary'])); ?></td>
                    <td>
                        <?php $form_id = 'receipt-' . (int)$row['id']; ?>
                        <form id="<?= $form_id; ?>" method="post">
                            <input type="hidden" name="stock_csrf" value="<?= htmlspecialchars(stock_csrf_token()); ?>">
                            <?php foreach ($group['receipt_products'] as $product_items) { $product = $product_items[0]; ?>
                                <fieldset class="border rounded p-2 mb-2 bg-white" style="min-width:220px">
                                    <legend class="w-auto px-1 mb-2 h6 font-weight-bold">
                                        <?= htmlspecialchars($product['product_name']); ?><?php if(trim((string)$product['sku']) !== ''){ ?> [<?= htmlspecialchars($product['sku']); ?>]<?php } ?>
                                    </legend>
                                    <?php foreach ($product_items as $item) { $input_id = 'received-qty-' . (int)$item['id']; ?>
                                        <div class="input-group input-group-sm mb-1">
                                            <div class="input-group-prepend"><label for="<?= $input_id; ?>" class="input-group-text mb-0"><?= htmlspecialchars($item['variant_name'] ?: 'Qty'); ?></label></div>
                                            <input id="<?= $input_id; ?>" type="number" class="form-control receipt-quantity" name="distribution_received[<?= (int)$item['id']; ?>]" min="0" max="<?= (int)$item['quantity']; ?>" step="1" value="<?= (int)$item['quantity']; ?>" required>
                                            <small class="w-100 text-muted receipt-damage">Damaged: 0</small>
                                        </div>
                                        <?php if (!empty($pending_serials[(int)$item['id']])) { $item_serials = $pending_serials[(int)$item['id']]; ?>
                                            <div class="receipt-serials border rounded px-2 pt-1 mb-2" data-for="<?= $input_id; ?>" data-total="<?= count($item_serials); ?>" data-sent="<?= (int)$item['quantity']; ?>">
                                                <small class="d-block text-muted mb-1"><i class="fas fa-barcode mr-1"></i>Serial / IMEI — untick a serial that is damaged or missing</small>
                                                <?php foreach ($item_serials as $serial_id => $serial_no) { $check_id = 'rs-' . (int)$serial_id; ?>
                                                    <div class="custom-control custom-checkbox">
                                                        <input type="checkbox" class="custom-control-input receipt-serial" id="<?= $check_id; ?>" name="distribution_serials[<?= (int)$item['id']; ?>][]" value="<?= (int)$serial_id; ?>" checked>
                                                        <label class="custom-control-label" for="<?= $check_id; ?>"><?= htmlspecialchars($serial_no); ?></label>
                                                    </div>
                                                <?php } ?>
                                            </div>
                                        <?php } ?>
                                    <?php } ?>
                                </fieldset>
                            <?php } ?>
                        </form>
                    </td>
                    <td><input type="date" form="<?= $form_id; ?>" name="received_date" class="form-control form-control-sm mb-1" style="min-width:140px" value="<?= date('Y-m-d'); ?>" min="<?= htmlspecialchars(date('Y-m-d', strtotime($row['created_at']))); ?>" max="<?= date('Y-m-d'); ?>" title="Receive date" required><button form="<?= $form_id; ?>" class="btn btn-success btn-sm" type="submit"<?= $is_selected_request ? ' autofocus' : ''; ?>><i class="fas fa-check mr-1"></i>Receive</button></td></tr>
            <?php } } else { ?><tr><td colspan="6" class="text-center text-muted py-4">No product receive request is pending for this branch.</td></tr><?php } ?>
            </tbody>
        </table></div>
    </div>
</div></div></section>

<section class="content"><div class="container-fluid"><div class="card">
    <div class="card-header"><h3 class="card-title">Distribution History</h3></div>
    <div class="card-body">
    <div class="d-flex flex-wrap align-items-center justify-content-between mb-3">
        <label for="receive-history-count" class="font-weight-normal mb-0">Show <select id="receive-history-count" class="custom-select custom-select-sm d-inline-block mx-1" style="width:auto"><option value="10">10</option><option value="25">25</option><option value="50">50</option><option value="100">100</option></select> entries</label>
        <label for="receive-history-search" class="font-weight-normal mb-0">Search: <input type="search" id="receive-history-search" class="form-control form-control-sm d-inline-block ml-1" style="width:200px" aria-label="Search distribution history"></label>
    </div>
    <style>
    .receive-history-table{table-layout:fixed;min-width:1500px;width:100%}
    .receive-history-table th,.receive-history-table td{vertical-align:middle;overflow-wrap:anywhere}
    .receive-history-table th{white-space:nowrap}
    .receive-history-table td:nth-child(1),.receive-history-table td:nth-child(2),.receive-history-table td:nth-child(7),.receive-history-table td:nth-child(8),.receive-history-table td:nth-child(9){white-space:nowrap;overflow-wrap:normal}
    </style>
    <div class="table-responsive"><table data-table-tools="label[for=receive-history-search]" class="table table-bordered table-striped receive-history-table">
        <colgroup><col style="width:10%"><col style="width:8%"><col style="width:14%"><col style="width:6%"><col style="width:12%"><col style="width:12%"><col style="width:5%"><col style="width:8%"><col style="width:7%"><col style="width:9%"><col style="width:9%"></colgroup>
        <thead><tr><th>Reference</th><th>Received</th><th>Product</th><th>Code</th><th>From Branch</th><th>To Branch</th><th>Qty</th><th>Received Qty</th><th>Cost</th><th>Status</th><th>Note</th></tr></thead>
        <tbody id="receive-history-list"><?php if($received_history){ while($row = mysqli_fetch_assoc($received_history)){ ?>
            <tr data-receive-history-row>
                <td><?= htmlspecialchars(trim((string)($row['reference_no'] ?? '')) ?: ('D-' . date('dmy', strtotime($row['created_at'])) . (int)$row['id'])); ?></td>
                <td><?= htmlspecialchars(app_date($row['received_at'])); ?></td>
                <td><?= distribution_product_blocks($row['product_summary']); ?></td>
                <td><?= htmlspecialchars($row['sku_summary'] ?? ''); ?></td>
                <td><?= htmlspecialchars(($row['from_head_office'] ? 'Head Office' : $row['from_branch_name']) . (!empty($row['from_branch_code']) ? ' [' . $row['from_branch_code'] . ']' : '')); ?></td>
                <td><?= htmlspecialchars(($row['to_head_office'] ? 'Head Office' : $row['to_branch_name']) . (!empty($row['to_branch_code']) ? ' [' . $row['to_branch_code'] . ']' : '')); ?></td>
                <td><?= number_format((float)$row['sent_quantity'],0); ?></td>
                <td><?= number_format((float)$row['received_quantity'],0); ?></td>
                <td><?= number_format((float)$row['total_cost'],2); ?></td>
                <td><span class="badge badge-success">Accepted</span><?php if((float)$row['damaged_quantity'] > 0){ ?><small class="d-block text-danger mt-1">Damaged: <?= number_format((float)$row['damaged_quantity'],0); ?></small><?php if(!empty($row['damaged_variant_summary'])){ ?><small class="d-block text-muted"><?= htmlspecialchars($row['damaged_variant_summary']); ?></small><?php } } ?></td>
                <td class="text-break"><?= htmlspecialchars($row['note']); ?></td>
            </tr>
        <?php } } ?><tr id="receive-history-empty" hidden><td colspan="11" class="text-center text-muted py-4">No matching received stock records.</td></tr></tbody>
    </table></div><div class="d-flex justify-content-end align-items-center"><div><button type="button" id="receive-history-prev" class="btn btn-sm btn-outline-secondary">Previous</button> <button type="button" id="receive-history-next" class="btn btn-sm btn-outline-secondary">Next</button></div></div></div>
</div></div></section>
<script>
(() => {
    const rows = Array.from(document.querySelectorAll('[data-receive-history-row]'));
    const search = document.getElementById('receive-history-search');
    const count = document.getElementById('receive-history-count');
    const previous = document.getElementById('receive-history-prev');
    const next = document.getElementById('receive-history-next');
    let page = 0;
    function renderHistory() {
        const keyword = search.value.trim().toLowerCase();
        const filtered = rows.filter(row => row.textContent.toLowerCase().includes(keyword));
        const size = Number(count.value);
        page = Math.max(0, Math.min(page, Math.ceil(filtered.length / size) - 1));
        rows.forEach(row => { row.hidden = true; });
        filtered.slice(page * size, (page + 1) * size).forEach(row => { row.hidden = false; });
        document.getElementById('receive-history-empty').hidden = filtered.length > 0;
        previous.disabled = page === 0;
        next.disabled = (page + 1) * size >= filtered.length;
    }
    search.addEventListener('input', () => { page = 0; renderHistory(); });
    count.addEventListener('change', () => { page = 0; renderHistory(); });
    previous.addEventListener('click', () => { page--; renderHistory(); });
    next.addEventListener('click', () => { page++; renderHistory(); });
    renderHistory();
})();
document.querySelectorAll('.receipt-quantity').forEach(function(input){
    input.addEventListener('input', function(){
        const maximum = Number(input.max);
        let received = Number(input.value);
        if(Number.isFinite(received) && received > maximum){
            input.value = maximum;
            received = maximum;
        }
        if(Number.isFinite(received) && received < 0){
            input.value = 0;
            received = 0;
        }
        input.parentElement.querySelector('.receipt-damage').textContent = 'Damaged: ' + Math.max(0, maximum - (Number.isFinite(received) ? received : 0));
    });
});
document.querySelectorAll('form[id^="receipt-"]').forEach(function(form){
    form.addEventListener('submit', function(event){
        const inputs = Array.from(form.querySelectorAll('.receipt-quantity'));
        const totalSent = inputs.reduce(function(total, input){ return total + Number(input.max || 0); }, 0);
        const totalReceived = inputs.reduce(function(total, input){ return total + Number(input.value || 0); }, 0);
        const invalidItem = inputs.find(function(input){
            const value = Number(input.value);
            return !Number.isInteger(value) || value < 0 || value > Number(input.max);
        });

        if(invalidItem || totalReceived > totalSent){
            event.preventDefault();
            alert('Received quantity cannot exceed sent quantity, individually or in total.');
            if(invalidItem) invalidItem.focus();
        }
    });
});
// Serial receive: ticked serials are the good pieces. When every piece has a serial the
// good quantity follows the ticks.
document.querySelectorAll('.receipt-serials').forEach(function(box){
    const input = document.getElementById(box.dataset.for);
    const total = Number(box.dataset.total), sent = Number(box.dataset.sent);
    const follow = total >= sent;
    const sync = function(){
        if(!follow) return;
        input.value = box.querySelectorAll('.receipt-serial:checked').length;
        input.dispatchEvent(new Event('input'));
    };
    if(follow){ input.readOnly = true; input.title = 'Follows the ticked serials'; }
    box.addEventListener('change', sync);
    sync();
});
document.querySelectorAll('form[id^="receipt-"]').forEach(function(form){
    form.addEventListener('submit', function(event){
        const bad = Array.from(form.querySelectorAll('.receipt-serials')).find(function(box){
            const qty = Number(document.getElementById(box.dataset.for).value || 0);
            const ticked = box.querySelectorAll('.receipt-serial:checked').length;
            return ticked > qty || Number(box.dataset.total) - ticked > Number(box.dataset.sent) - qty;
        });
        if(bad){
            event.preventDefault(); event.stopImmediatePropagation();
            alert('Tick the serials that arrived good: the number of ticked serials must match the good received quantity.');
        }
    }, true);
});
// Model box (Sale by Model): [product_id => model]. A row's Model box lists the models of the
// products offered now; the row's Product box shows only the picked model's products.
const rsModelMap = <?= json_encode((object)$rs_model_map, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
const rsBrandMap = <?= json_encode((object)$rs_brand_map, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
// A product's line in the list: name, [Brand: …], what is available.
function rsProductLabel(product, availableText) {
    const brand = rsBrandMap[product.id] || '';
    return product.name + (brand ? ' [Brand: ' + brand + ']' : '') + ' — ' + availableText + Number(product.available).toLocaleString();
}
// Model / Product boxes searchable by typing (Select2). Select2 loads with the page footer, after
// this script: boxes are set up once it is there. Its picks are passed on as a normal change.
function rsSelect2(select, placeholder) {
    const $ = window.jQuery;
    if (!select || !$ || !$.fn.select2) return;
    if (!$(select).hasClass('select2-hidden-accessible')) {
        $(select).select2({theme: 'bootstrap4', width: '100%', placeholder: placeholder});
        $(select).on('select2:select select2:clear', function () { this.dispatchEvent(new Event('change', {bubbles: true})); });
    }
    $(select).trigger('change.select2');
}
function rsSelect2All() {
    document.querySelectorAll('.send-model, .request-model').forEach(box => rsSelect2(box, 'All models'));
    document.querySelectorAll('.send-product, .request-product').forEach(box => rsSelect2(box, 'Select product'));
}
document.addEventListener('DOMContentLoaded', rsSelect2All);
function rsFillModels(select, products) {
    if (!select) return;
    const keep = select.value;
    const models = [...new Set(products.map(p => rsModelMap[p.id] || '').filter(Boolean))].sort((a, b) => a.localeCompare(b, undefined, {numeric: true}));
    select.innerHTML = '';
    select.add(new Option('All models', ''));
    models.forEach(m => select.add(new Option(m, m)));
    select.value = models.includes(keep) ? keep : '';
    rsSelect2(select, 'All models');
}
function rsByModel(row, products, cls) {
    const box = row && row.querySelector('.' + cls);
    const model = box ? box.value : '';
    return model ? products.filter(p => (rsModelMap[p.id] || '') === model) : products;
}
// Send Product: products and variants available at this location.
(function () {
    const form = document.getElementById('send-stock-form');
    if (!form) return;
    const lines = document.getElementById('send-lines');
    const template = lines.querySelector('.send-line').cloneNode(true);
    const to = document.getElementById('send-to');
    const direction = document.getElementById('send-direction');
    const escapeHtml = value => String(value).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    let products = [];
    // Admin: From can be any location; To leaves it out, and the products are those at From.
    const from = document.getElementById('send-from');
    function showDirection() {
        const option = to.selectedOptions[0];
        const fromKind = from && from.selectedOptions[0] ? from.selectedOptions[0].dataset.kind : '';
        direction.hidden = !option || !option.value;
        direction.textContent = option && option.value ? (fromKind ? fromKind + ' → ' + option.dataset.kind : option.dataset.direction) : '';
    }
    to.addEventListener('change', showDirection);
    function fillSelect(select) {
        const row = select.closest('.send-line');
        const list = rsByModel(row, products, 'send-model');
        select.innerHTML = '';
        select.add(new Option(list.length ? 'Select product' : 'No stock available here', ''));
        list.forEach(product => {
            const option = new Option(rsProductLabel(product, 'Available: '), product.id);
            option.dataset.available = product.available;
            option.dataset.variants = JSON.stringify(product.variants || []);
            select.add(option);
        });
        rsSelect2(select, 'Select product');
        if (!select.dataset.bound) { select.dataset.bound = '1'; select.addEventListener('change', () => renderQuantity(select)); }
    }
    // Model picked: the row's products narrowed to it.
    lines.addEventListener('change', event => {
        if (!event.target.classList.contains('send-model')) return;
        const select = event.target.closest('.send-line').querySelector('.send-product');
        fillSelect(select);
        renderQuantity(select);
    });
    function renderQuantity(select) {
        const row = select.closest('.send-line');
        const wrap = row.querySelector('.send-quantity-wrap');
        const index = [...lines.querySelectorAll('.send-line')].indexOf(row);
        const option = select.selectedOptions[0];
        if (!option || !option.value) { wrap.innerHTML = '<input class="form-control" type="number" disabled>'; return; }
        let variants = [];
        try { variants = JSON.parse(option.dataset.variants || '[]'); } catch (e) {}
        if (!variants.length) {
            const available = Number(option.dataset.available || 0);
            wrap.innerHTML = '<div class="input-group"><div class="input-group-prepend"><span class="input-group-text">Available: ' + available + '</span></div><input class="form-control" type="number" name="quantity[' + index + ']" min="1" max="' + available + '" step="1" required></div>';
            return;
        }
        wrap.innerHTML = variants.map((variant, v) =>
            '<div class="input-group mb-1"><div class="input-group-prepend"><span class="input-group-text">' + escapeHtml(variant.name) + ' (Available: ' + Number(variant.available) + ')</span></div>'
            + '<input type="hidden" name="variant_name[' + index + '][' + v + ']" value="' + escapeHtml(variant.name) + '">'
            + '<input class="form-control" type="number" name="variant_quantity[' + index + '][' + v + ']" min="0" max="' + Number(variant.available) + '" step="1"></div>'
        ).join('');
    }
    document.getElementById('send-add-line').addEventListener('click', function () {
        const row = template.cloneNode(true);
        lines.appendChild(row);
        rsFillModels(row.querySelector('.send-model'), products);
        fillSelect(row.querySelector('.send-product'));
    });
    function loadProducts() {
        lines.querySelectorAll('.send-product').forEach(select => { select.innerHTML = '<option value="">Loading products…</option>'; renderQuantity(select); });
        const query = from ? '?from=' + encodeURIComponent(from.value) : '<?= $warehouse_receipt_mode ? '?warehouse=1' : ''; ?>';
        fetch('../sales/send_stock_products.php' + query, {cache: 'no-store', credentials: 'same-origin'})
            .then(response => response.ok ? response.json() : [])
            .then(list => { products = Array.isArray(list) ? list : []; lines.querySelectorAll('.send-model').forEach(box => rsFillModels(box, products)); lines.querySelectorAll('.send-product').forEach(fillSelect); })
            .catch(() => { lines.querySelectorAll('.send-product').forEach(select => { select.innerHTML = '<option value="">Products could not be loaded</option>'; }); });
    }
    if (from) from.addEventListener('change', function () {
        [...to.options].forEach(option => { if (!option.value) return; const same = option.value === from.value; option.hidden = same; option.disabled = same; });
        if (to.value === from.value) to.value = '';
        [...lines.querySelectorAll('.send-line')].slice(1).forEach(row => row.remove());
        showDirection();
        loadProducts();
    });
    loadProducts();
    form.addEventListener('submit', function (event) {
        const filled = [...form.querySelectorAll('input[name^="quantity"], input[name^="variant_quantity"]')].some(input => Number(input.value) > 0);
        if (!filled) { event.preventDefault(); alert('Add a product and enter at least one quantity.'); return; }
        if (!confirm('Send this stock to ' + (to.selectedOptions[0] ? to.selectedOptions[0].text : '') + '?')) event.preventDefault();
    });
})();
// Request Product: products and variants available at the location being asked.
(function () {
    const form = document.getElementById('request-stock-form');
    if (!form) return;
    const lines = document.getElementById('request-lines');
    const template = lines.querySelector('.request-line').cloneNode(true);
    const from = document.getElementById('request-from');
    const direction = document.getElementById('request-direction');
    const escapeHtml = value => String(value).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    let products = [];
    function fillSelect(select) {
        select.innerHTML = '';
        if (!from.value) { select.add(new Option('Select a location first', '')); rsSelect2(select, 'Select a location first'); return; }
        const list = rsByModel(select.closest('.request-line'), products, 'request-model');
        select.add(new Option(list.length ? 'Select product' : 'No stock available there', ''));
        list.forEach(product => {
            const option = new Option(rsProductLabel(product, 'Available: '), product.id);
            option.dataset.available = product.available;
            option.dataset.variants = JSON.stringify(product.variants || []);
            select.add(option);
        });
        rsSelect2(select, 'Select product');
    }
    function renderQuantity(select) {
        const row = select.closest('.request-line');
        const wrap = row.querySelector('.request-quantity-wrap');
        const index = [...lines.querySelectorAll('.request-line')].indexOf(row);
        const option = select.selectedOptions[0];
        if (!option || !option.value) { wrap.innerHTML = '<input class="form-control" type="number" disabled>'; return; }
        let variants = [];
        try { variants = JSON.parse(option.dataset.variants || '[]'); } catch (e) {}
        if (!variants.length) {
            const available = Number(option.dataset.available || 0);
            wrap.innerHTML = '<div class="input-group"><div class="input-group-prepend"><span class="input-group-text">Available: ' + available + '</span></div><input class="form-control" type="number" name="quantity[' + index + ']" min="1" max="' + available + '" step="1" required></div>';
            return;
        }
        wrap.innerHTML = variants.map((variant, v) =>
            '<div class="input-group mb-1"><div class="input-group-prepend"><span class="input-group-text">' + escapeHtml(variant.name) + ' (Available: ' + Number(variant.available) + ')</span></div>'
            + '<input type="hidden" name="variant_name[' + index + '][' + v + ']" value="' + escapeHtml(variant.name) + '">'
            + '<input class="form-control" type="number" name="variant_quantity[' + index + '][' + v + ']" min="0" max="' + Number(variant.available) + '" step="1"></div>'
        ).join('');
    }
    lines.addEventListener('change', event => {
        if (event.target.classList.contains('request-product')) renderQuantity(event.target);
        // Model picked: the row's products narrowed to it.
        if (event.target.classList.contains('request-model')) {
            const select = event.target.closest('.request-line').querySelector('.request-product');
            fillSelect(select);
            renderQuantity(select);
        }
    });
    function resetLines() {
        lines.querySelectorAll('.request-line').forEach((row, i) => { if (i > 0) row.remove(); });
        rsFillModels(lines.querySelector('.request-model'), products);
        const select = lines.querySelector('.request-product');
        fillSelect(select);
        renderQuantity(select);
    }
    from.addEventListener('change', function () {
        const option = from.selectedOptions[0];
        direction.hidden = !option || !option.value;
        direction.textContent = option && option.value ? option.dataset.direction : '';
        products = [];
        if (!from.value) { resetLines(); return; }
        lines.querySelectorAll('.request-product').forEach(select => { select.innerHTML = '<option value="">Loading products…</option>'; });
        fetch('../sales/request_stock_products.php?source=' + encodeURIComponent(from.value) + '<?= $warehouse_receipt_mode ? '&warehouse=1' : ''; ?>', {cache: 'no-store', credentials: 'same-origin'})
            .then(response => response.ok ? response.json() : [])
            .then(list => { products = Array.isArray(list) ? list : []; resetLines(); })
            .catch(() => { lines.querySelectorAll('.request-product').forEach(select => { select.innerHTML = '<option value="">Products could not be loaded</option>'; }); });
    });
    document.getElementById('request-add-line').addEventListener('click', function () {
        const row = template.cloneNode(true);
        lines.appendChild(row);
        rsFillModels(row.querySelector('.request-model'), products);
        fillSelect(row.querySelector('.request-product'));
    });
    form.addEventListener('submit', function (event) {
        const filled = [...form.querySelectorAll('input[name^="quantity"], input[name^="variant_quantity"]')].some(input => Number(input.value) > 0);
        if (!filled) { event.preventDefault(); alert('Add a product and enter at least one quantity.'); return; }
        if (!confirm('Request this product from ' + (from.selectedOptions[0] ? from.selectedOptions[0].text : '') + '?')) event.preventDefault();
    });
})();
// Requests to this location: show what is available here, confirm Send / Reject.
(function () {
    const hints = document.querySelectorAll('.request-available');
    if (hints.length) {
        fetch('../sales/send_stock_products.php<?= $warehouse_receipt_mode ? '?warehouse=1' : ''; ?>', {cache: 'no-store', credentials: 'same-origin'})
            .then(response => response.ok ? response.json() : [])
            .then(list => {
                const stock = {};
                (Array.isArray(list) ? list : []).forEach(product => {
                    stock[product.id + '|'] = Number(product.available);
                    (product.variants || []).forEach(variant => { stock[product.id + '|' + variant.name] = Number(variant.available); });
                });
                hints.forEach(hint => {
                    const available = stock[hint.dataset.product + '|' + hint.dataset.variant] || 0;
                    hint.textContent = 'Available here: ' + available;
                    hint.classList.toggle('text-danger', available <= 0);
                });
            })
            .catch(() => {});
    }
    document.querySelectorAll('.request-send-form').forEach(form => {
        form.addEventListener('submit', event => {
            const action = event.submitter ? event.submitter.value : 'request_send';
            if (action === 'request_send' && ![...form.querySelectorAll('input[name^="send_quantity"]')].some(input => Number(input.value) > 0)) {
                event.preventDefault();
                alert('Enter at least one quantity to send.');
                return;
            }
            if (!confirm(action === 'request_reject' ? 'Reject this product request?' : 'Send this product now?')) event.preventDefault();
        });
    });
    // After a cancel the page opens on My Requests.
    document.addEventListener('DOMContentLoaded', () => {
        if (location.hash !== '#requests-outgoing' || !window.jQuery) return;
        jQuery('a[href="#requests-outgoing"]').tab('show');
        document.getElementById('product-requests').scrollIntoView();
    });
})();
const selectedRequest = document.querySelector('tr.table-primary[id^="receive-request-"]');
if (selectedRequest) {
    selectedRequest.scrollIntoView({ behavior: 'smooth', block: 'center' });
    const receiveButton = selectedRequest.querySelector('button[type="submit"]');
    if (receiveButton) receiveButton.focus();
}
</script>
<?php // Product Sent -> Edit: destination and quantities of a send not received yet. ?>
<div class="modal fade" id="sent-edit-modal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <form method="post" class="modal-content" autocomplete="off">
            <input type="hidden" name="action" value="sent_edit">
            <div class="modal-header py-2"><h5 class="modal-title"><i class="fas fa-edit mr-2"></i>Edit Send <small class="text-muted" id="sent-edit-ref"></small></h5><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>
            <div class="modal-body">
                <div class="form-group"><label class="mb-1" for="sent-edit-date">Date</label><input type="date" name="edit_date" id="sent-edit-date" class="form-control" max="<?= date('Y-m-d'); ?>" required></div>
                <div class="form-group"><label class="mb-1">To</label>
                    <select name="to_branch_id" id="sent-edit-to" class="form-control" required>
                        <?php foreach ($locations as $location_id => $location) { ?><option value="<?= (int)$location_id; ?>"><?= htmlspecialchars($location_label($location_id) . ' (' . $location_kind($location_id) . ')'); ?></option><?php } ?>
                    </select></div>
                <table class="table table-sm table-bordered mb-1"><thead class="thead-light"><tr><th>Product</th><th style="width:130px">Quantity</th></tr></thead><tbody id="sent-edit-lines"></tbody></table>
                <small class="text-muted">0 takes a product out of this send (all 0: the send is cancelled). The stock comes back to this location first, then the new quantity is sent.</small>
            </div>
            <div class="modal-footer py-2"><button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button><button type="submit" class="btn btn-warning"><i class="fas fa-save mr-1"></i>Save Changes</button></div>
        </form>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    if (!window.jQuery) return;
    var $ = window.jQuery;
    $(document).on('click', '.sent-edit-btn', function () {
        var btn = $(this), lines = btn.data('lines') || [], body = $('#sent-edit-lines').empty(), from = String(btn.data('from'));
        $('#sent-edit-ref').text(btn.data('ref') || '');
        $('#sent-edit-to option').each(function () { $(this).prop('disabled', this.value === from).toggle(this.value !== from); });
        $('#sent-edit-to').val(String(btn.data('to')));
        $('#sent-edit-date').val(String(btn.data('date') || ''));
        lines.forEach(function (line) {
            var row = $('<tr>');
            row.append($('<td>').text(line.name + (line.variant ? ' (' + line.variant + ')' : '')));
            row.append($('<td>').append($('<input type="number" min="0" step="1" class="form-control form-control-sm" required>').attr('name', 'edit_quantity[' + line.id + ']').val(line.qty)));
            body.append(row);
        });
        $('#sent-edit-modal').modal('show');
    });
});
</script>
<?php require_once '../includes/footer.php'; ?>
