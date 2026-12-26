<?php
/*
 * Receive back a vendor's advance in cash (Vendors → Previous Due/Advance → Receive). The company
 * paid the vendor more than it owes; the vendor gives that money back. GET ?supplier_id=&modal=1:
 * the form for the popup. POST: saves by AJAX (JSON) — money comes into the chosen wallet of
 * this branch, the vendor's advance goes down (a negative vendor payment) and a Money Receipt
 * number ties them together (suppliers/print_advance_receipt.php prints it).
 */
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/transaction_helper.php';
require_once '../includes/wallet_helper.php';
require_once '../includes/supplier_ledger_helper.php';

$user_id = (int)$_SESSION['user_id'];
if (is_agent_user() || !manager_has_permission('suppliers') || (function_exists('manager_can_modify') && !manager_can_modify())) {
    http_response_code(403);
    exit('Not allowed.');
}

// The vendor's advance: what the company paid over everything owed (as the vendor ledger counts it).
function vendor_advance_available($conn, $user_id, $supplier_id)
{
    $ledger = supplier_ledger_data($conn, (int)$user_id, (int)$supplier_id);
    return $ledger ? round(max(0, -(float)$ledger['current_due']), 2) : 0.0;
}

$supplier_id = (int)($_GET['supplier_id'] ?? $_POST['supplier_id'] ?? 0);
$vendor = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, supplier_name, phone FROM suppliers WHERE id=' . $supplier_id . ' AND user_id=' . $user_id . ' LIMIT 1'));
$vendor_word = supplier_display_text('Supplier');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $amount = round((float)($_POST['amount'] ?? 0), 2);
    $wallet_id = (int)($_POST['wallet_id'] ?? 0);
    $note = trim(mb_substr((string)($_POST['note'] ?? ''), 0, 255));
    $branch_id = (int)stock_customer_branch($conn);
    mysqli_begin_transaction($conn);
    try {
        if (!$vendor) throw new Exception($vendor_word . ' not found.');
        mysqli_query($conn, 'SELECT id FROM suppliers WHERE id=' . $supplier_id . ' AND user_id=' . $user_id . ' FOR UPDATE');
        $available = vendor_advance_available($conn, $user_id, $supplier_id);
        if (!is_finite($amount) || $amount <= 0) throw new Exception('Enter the amount received.');
        if ($amount > $available + 0.009) throw new Exception('The ' . strtolower($vendor_word) . '\'s advance is only BDT ' . number_format($available, 2) . '.');
        stock_require_wallet($conn, $wallet_id, $user_id, $branch_id);

        $receipt_no = generate_short_unique_txn_no($conn, 'VRC');
        $payment_note = 'Advance Received - ' . $receipt_no . ($note !== '' ? ': ' . $note : '');
        $negative = -$amount;
        $zero = 0;
        $date = date('Y-m-d');
        $stmt = mysqli_prepare($conn, 'INSERT INTO supplier_payments (branch_id, user_id, supplier_id, purchase_id, opening_due_id, wallet_id, amount, payment_date, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($stmt, 'iiiiiidss', $branch_id, $user_id, $supplier_id, $zero, $zero, $wallet_id, $negative, $date, $payment_note);
        if (!mysqli_stmt_execute($stmt)) throw new Exception('The receipt could not be saved.');
        $payment_id = (int)mysqli_insert_id($conn);

        mysqli_query($conn, 'UPDATE wallets SET balance=balance+' . (float)$amount . ' WHERE id=' . $wallet_id . ' AND user_id=' . $user_id);
        // Money back from the vendor reverses a vendor payment.
        record_wallet_transaction($conn, $receipt_no, $user_id, $wallet_id, 'supplier_payment', $payment_id, $negative, $vendor_word . ' Advance Received - ' . $vendor['supplier_name'], $date, $branch_id);

        mysqli_commit($conn);
        echo json_encode(['ok' => true, 'receipt' => $receipt_no, 'print_url' => 'print_advance_receipt.php?id=' . $payment_id]);
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

if (!$vendor) exit('<div class="alert alert-danger mb-0">' . htmlspecialchars($vendor_word) . ' not found.</div>');
$available = vendor_advance_available($conn, $user_id, $supplier_id);
$GLOBALS['stock_wallet_branch_id'] = (int)stock_customer_branch($conn);
$wallets = active_wallets_result($conn, $user_id);
?>
<form method="post" action="advance_receive.php" class="vendor-advance-form">
    <input type="hidden" name="supplier_id" value="<?= (int)$supplier_id; ?>">
    <div class="row">
        <div class="col-md-6"><table class="table table-sm table-bordered mb-3">
            <tr><th style="width:40%"><?= htmlspecialchars($vendor_word); ?></th><td><?= htmlspecialchars($vendor['supplier_name']); ?><?= trim((string)$vendor['phone']) !== '' ? '<br><small class="text-muted">' . htmlspecialchars($vendor['phone']) . '</small>' : ''; ?></td></tr>
            <tr><th>Advance</th><td class="text-success font-weight-bold">BDT <?= number_format($available, 2); ?></td></tr>
        </table></div>
        <div class="col-md-6">
            <div class="form-group"><label for="vendor_advance_amount">Receive Amount</label>
                <input type="number" step="0.01" min="0.01" max="<?= htmlspecialchars(number_format($available, 2, '.', '')); ?>" name="amount" id="vendor_advance_amount" class="form-control" value="<?= htmlspecialchars(number_format($available, 2, '.', '')); ?>" required></div>
            <div class="form-group"><label for="vendor_advance_wallet">Receive To Wallet</label>
                <select name="wallet_id" id="vendor_advance_wallet" class="form-control" required>
                    <?php while ($wallet = mysqli_fetch_assoc($wallets)) { if ((int)($wallet['is_system'] ?? 0) === 2) continue; ?>
                        <option value="<?= (int)$wallet['id']; ?>" <?= (int)$wallet['is_system'] === 1 ? 'selected' : ''; ?>><?= htmlspecialchars($wallet['wallet_name']); ?></option>
                    <?php } ?>
                </select></div>
            <div class="form-group"><label for="vendor_advance_note">Note</label>
                <input type="text" name="note" id="vendor_advance_note" class="form-control" maxlength="255" placeholder="Optional"></div>
        </div>
    </div>
    <div class="text-right">
        <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
        <button type="submit" class="btn btn-primary"><i class="fas fa-print mr-1"></i>Receive &amp; Print Receipt</button>
    </div>
</form>
