<?php
// Saves a vendor's previous due entry (Vendors → Previous Due).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/supplier_opening_due_helper.php';

if (is_agent_user() || !manager_has_permission('suppliers') || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: opening_due_entry.php');
    exit;
}

$user_id = (int)$_SESSION['user_id'];
ensure_supplier_opening_due_tables($conn); // before the transaction (CREATE/ALTER would commit it)

$supplier_id = (int)($_POST['supplier_id'] ?? 0);
$amount = round((float)($_POST['amount'] ?? 0), 2);
$entry_date = trim((string)($_POST['entry_date'] ?? date('Y-m-d')));
$notes = trim(mb_substr((string)($_POST['notes'] ?? ''), 0, 1000));

mysqli_begin_transaction($conn);
try {
    if ($supplier_id <= 0) throw new Exception('Please select a ' . strtolower(supplier_display_text('Supplier')) . '.');
    // Type Advance (or a negative amount) is an advance the company paid: the vendor owes it back.
    // Type Due is what the company owes the vendor.
    $entry_type = (string)($_POST['entry_type'] ?? '');
    if ($entry_type === 'advance') $amount = -abs($amount);
    elseif ($entry_type === 'due') $amount = abs($amount);
    if (!is_finite($amount) || abs($amount) < 0.01) throw new Exception('Amount cannot be zero.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $entry_date)) throw new Exception('Invalid entry date.');
    $vendor = mysqli_fetch_row(mysqli_query($conn, 'SELECT id FROM suppliers WHERE id=' . $supplier_id . ' AND user_id=' . $user_id . ' LIMIT 1'));
    if (!$vendor) throw new Exception(supplier_display_text('Supplier') . ' not found.');

    $due_no = generate_supplier_opening_due_no($conn, $user_id);
    $status = $amount < 0 ? 'advance' : 'due';
    $branch_id = (int)stock_customer_branch($conn);
    $stmt = mysqli_prepare($conn, 'INSERT INTO supplier_opening_dues (user_id, branch_id, supplier_id, due_no, entry_date, amount, paid_amount, due_amount, status, notes) VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?)');
    mysqli_stmt_bind_param($stmt, 'iiissddss', $user_id, $branch_id, $supplier_id, $due_no, $entry_date, $amount, $amount, $status, $notes);
    if (!mysqli_stmt_execute($stmt)) throw new Exception('Could not save the previous due.');
    mysqli_commit($conn);
    header('Location: opening_due_entry.php?success=1');
    exit;
} catch (Throwable $e) {
    mysqli_rollback($conn);
    $_SESSION['vendor_due_error'] = $e->getMessage();
    header('Location: opening_due_entry.php');
    exit;
}
