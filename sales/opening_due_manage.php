<?php
// Customer Manage → Previous Due/Advance list → Del: a customer's previous due / advance entries
// (GET customer_id: the list as JSON) and one deleted (POST action=delete).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/customer_opening_due_helper.php';

header('Content-Type: application/json; charset=utf-8');
if (is_agent_user()) {
    echo json_encode(['ok' => false, 'message' => 'You do not have permission.']);
    exit;
}

$user_id = (int)$_SESSION['user_id'];
ensure_customer_opening_due_tables($conn); // before the transaction (CREATE/ALTER would commit it)

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $customer_id = (int)($_GET['customer_id'] ?? 0);
    $customer = mysqli_fetch_row(mysqli_query($conn, 'SELECT customer_name FROM customers WHERE id=' . $customer_id . ' AND user_id=' . $user_id . ' LIMIT 1'));
    if (!$customer) { echo json_encode(['ok' => false, 'message' => 'Customer not found.']); exit; }
    echo json_encode(['ok' => true, 'customer' => (string)$customer[0], 'entries' => customer_opening_due_entries($conn, $user_id, $customer_id)]);
    exit;
}

mysqli_begin_transaction($conn);
try {
    if ((string)($_POST['action'] ?? '') !== 'delete') throw new RuntimeException('Unknown action.');
    customer_opening_due_delete($conn, $user_id, (int)($_POST['id'] ?? 0));
    mysqli_commit($conn);
    echo json_encode(['ok' => true]);
} catch (Throwable $e) {
    mysqli_rollback($conn);
    echo json_encode(['ok' => false, 'message' => $e instanceof RuntimeException ? $e->getMessage() : 'Could not delete. Nothing was changed.']);
}
