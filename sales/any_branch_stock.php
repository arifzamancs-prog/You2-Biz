<?php
// Sale with Any Branch: each branch and how many of the product (variant) it can sell now.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/sale_any_branch_helper.php';

header('Content-Type: application/json; charset=utf-8');

$user_id = (int)($_SESSION['user_id'] ?? 0);
$product_id = (int)($_POST['product_id'] ?? 0);

if ($user_id <= 0 || $product_id <= 0 || !sale_any_branch_enabled($conn, $user_id)) {
    echo json_encode([]);
    exit;
}

$product = mysqli_fetch_row(mysqli_query($conn, 'SELECT id FROM products WHERE id=' . $product_id . ' AND user_id=' . $user_id . ' LIMIT 1'));
if (!$product) {
    echo json_encode([]);
    exit;
}

echo json_encode(sale_any_branch_stock($conn, $user_id, $product_id, (string)($_POST['variant_name'] ?? '')));
