<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/partner_shop_helper.php';
require_once '../includes/product_display_helper.php';

// "Bring from Partner Shop" (Create Invoice): product details for the popup, and the save.
header('Content-Type: application/json; charset=utf-8');

function partner_bring_reply($data)
{
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$user_id = (int)$_SESSION['user_id'];
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !partner_shop_enabled($conn, $user_id)) {
    partner_bring_reply(['success' => false, 'message' => 'Partner Shop is not available.']);
}
ensure_partner_shop_schema($conn, $user_id);
$branch_id = selected_branch_id($conn, true);
$action = (string)($_POST['action'] ?? '');
$product_id = (int)($_POST['product_id'] ?? 0);

if ($action === 'info') {
    $product = mysqli_fetch_assoc(mysqli_query($conn, "SELECT p.id, p.product_name, p.sku, p.purchase_price, c.category_type FROM products p LEFT JOIN product_categories c ON c.id=p.category_id AND c.user_id=p.user_id WHERE p.id={$product_id} AND p.user_id={$user_id} AND p.status='active' LIMIT 1"));
    if (!$product) partner_bring_reply(['success' => false, 'message' => 'Product not found.']);
    if (($product['category_type'] ?? '') !== 'stock_product') {
        partner_bring_reply(['success' => false, 'message' => 'This product does not keep stock, so it is not brought from a partner.']);
    }
    $partners = array_map(function ($partner) {
        return ['id' => (int)$partner['id'], 'name' => $partner['name'] . ($partner['phone'] ? ' - ' . $partner['phone'] : '')];
    }, partner_shop_list($conn, $user_id, $branch_id));
    partner_bring_reply([
        'success' => true,
        'product' => [
            'id' => (int)$product['id'],
            'name' => product_option_label($product['product_name'], $product['sku'] ?? ''),
            'purchase_price' => round((float)$product['purchase_price'], 2),
            'variants' => product_variant_names($conn, $product_id, $user_id),
            'serial' => product_serial_feature_enabled() && product_serial_is_enabled($conn, $user_id, $product_id),
        ],
        'partners' => $partners,
        'can_add_partner' => manager_can_modify(),
    ]);
}

if ($action === 'save') {
    mysqli_begin_transaction($conn);
    try {
        $partner_choice = (string)($_POST['partner_id'] ?? '');
        if ($partner_choice === '__new__') {
            if (!manager_can_modify()) throw new RuntimeException('You do not have permission to add a Partner Shop.');
            $partner_id = partner_shop_create($conn, $user_id, $branch_id, $_POST['new_partner_name'] ?? '', $_POST['new_partner_phone'] ?? '', '');
        } else {
            $partner_id = (int)$partner_choice;
        }
        $partner = partner_shop_get($conn, $user_id, $partner_id);
        if (!$partner || ((int)$partner['branch_id'] > 0 && (int)$partner['branch_id'] !== $branch_id)) {
            throw new RuntimeException('Select a Partner Shop of this branch.');
        }
        [$purchase_id, $purchase_no] = partner_shop_bring(
            $conn, $user_id, $branch_id, $partner, $product_id,
            $_POST['variant_name'] ?? '', trim((string)($_POST['qty'] ?? '')), $_POST['unit_cost'] ?? 0,
            $_POST['serials'] ?? '', $_POST['note'] ?? ''
        );
        mysqli_commit($conn);
        partner_bring_reply([
            'success' => true,
            'message' => 'Brought into stock from ' . $partner['name'] . ' (' . $purchase_no . '). You owe them for it until it is paid.',
            'purchase_no' => $purchase_no,
            'partner_id' => (int)$partner['id'],
        ]);
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        partner_bring_reply(['success' => false, 'message' => $e->getMessage()]);
    }
}

partner_bring_reply(['success' => false, 'message' => 'Unknown request.']);
