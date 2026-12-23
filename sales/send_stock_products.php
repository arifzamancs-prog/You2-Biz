<?php
// Products in stock at the user's own location, for the Send Product form.
// The location is not taken from the request (a branch only sees its own stock), except for the
// admin, who may send from any location (?from=).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/fifo_inventory_helper.php';

$user_id = (int)($_SESSION['user_id'] ?? 0);
$warehouse_mode = !empty($_GET['warehouse']) && stock_can_manage_warehouse($conn);
$_GET['branch_id'] = $warehouse_mode ? (int)stock_warehouse_id($conn, $user_id) : (int)selected_branch_id($conn, true);
// Admin (Send Product, From chosen): the stock of that location of the company (get_branch_products checks it).
if (!empty($_GET['from']) && is_admin_user()) $_GET['branch_id'] = (int)$_GET['from'];

require __DIR__ . '/../warehouse/get_branch_products.php';
