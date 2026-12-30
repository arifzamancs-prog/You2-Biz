<?php
// Vendors → Previous Due / Advance list → Edit / Delete: a vendor's previous due / advance entries
// (GET supplier_id: the list as JSON), one changed (POST action=update) or deleted (action=delete).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/supplier_opening_due_helper.php';

header('Content-Type: application/json; charset=utf-8');
if (is_agent_user() || !manager_has_permission('suppliers')) {
    echo json_encode(['ok' => false, 'message' => 'You do not have permission.']);
    exit;
}

$user_id = (int)$_SESSION['user_id'];
ensure_supplier_opening_due_tables($conn); // before the transaction (CREATE/ALTER would commit it)

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $supplier_id = (int)($_GET['supplier_id'] ?? 0);
    $vendor = mysqli_fetch_row(mysqli_query($conn, 'SELECT supplier_name FROM suppliers WHERE id=' . $supplier_id . ' AND user_id=' . $user_id . ' LIMIT 1'));
    if (!$vendor) { echo json_encode(['ok' => false, 'message' => supplier_display_text('Supplier') . ' not found.']); exit; }
    echo json_encode(['ok' => true, 'vendor' => (string)$vendor[0], 'entries' => supplier_opening_due_entries_for_edit($conn, $user_id, $supplier_id)]);
    exit;
}

$action = (string)($_POST['action'] ?? '');
$id = (int)($_POST['id'] ?? 0);
mysqli_begin_transaction($conn);
try {
    if ($action === 'update') {
        supplier_opening_due_update($conn, $user_id, $id, (string)($_POST['entry_type'] ?? 'due'), $_POST['amount'] ?? 0, trim((string)($_POST['entry_date'] ?? '')), (string)($_POST['notes'] ?? ''));
    } elseif ($action === 'delete') {
        supplier_opening_due_delete($conn, $user_id, $id);
    } else {
        throw new RuntimeException('Unknown action.');
    }
    mysqli_commit($conn);
    echo json_encode(['ok' => true]);
} catch (Throwable $e) {
    mysqli_rollback($conn);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
}
