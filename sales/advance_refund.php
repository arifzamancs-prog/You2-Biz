<?php
/*
 * Pay back a customer's advance in cash (Previous Due/Advance → Pay). GET ?customer_id=&modal=1:
 * the form for the popup. POST: saves by AJAX (JSON) — money leaves the chosen wallet of this
 * branch, the customer's advance goes down (a negative customer payment) and a Payment Voucher
 * number ties them together (sales/print_advance_refund.php prints it).
 */
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/transaction_helper.php';
require_once '../includes/wallet_helper.php';
require_once '../includes/customer_opening_due_helper.php';

$user_id = (int)$_SESSION['user_id'];
if (is_agent_user() || (function_exists('manager_can_modify') && !manager_can_modify())) {
    http_response_code(403);
    exit('Not allowed.');
}
ensure_customer_opening_due_tables($conn);

// The customer's advance: what they paid over everything billed (as the list and ledger count it).
function advance_refund_available($conn, $user_id, $customer_id)
{
    $user_id = (int)$user_id;
    $customer_id = (int)$customer_id;
    $billed = (float)mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(total_amount),0) FROM invoices WHERE user_id={$user_id} AND customer_id={$customer_id} AND accounting_status='posted'"))[0]
        + (float)mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(amount),0) FROM customer_opening_dues WHERE user_id={$user_id} AND customer_id={$customer_id}"))[0];
    $paid = (float)mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(amount),0) FROM customer_payments WHERE user_id={$user_id} AND customer_id={$customer_id}"))[0];
    return round(max(0, $paid - $billed), 2);
}

$customer_id = (int)($_GET['customer_id'] ?? $_POST['customer_id'] ?? 0);
$customer = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, customer_name, phone FROM customers WHERE id=' . $customer_id . ' AND user_id=' . $user_id . ' LIMIT 1'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $amount = round((float)($_POST['amount'] ?? 0), 2);
    $wallet_id = (int)($_POST['wallet_id'] ?? 0);
    $note = trim(mb_substr((string)($_POST['note'] ?? ''), 0, 255));
    $branch_id = (int)stock_customer_branch($conn);
    mysqli_begin_transaction($conn);
    try {
        if (!$customer) throw new Exception('Customer not found.');
        mysqli_query($conn, 'SELECT id FROM customers WHERE id=' . $customer_id . ' AND user_id=' . $user_id . ' FOR UPDATE');
        $available = advance_refund_available($conn, $user_id, $customer_id);
        if (!is_finite($amount) || $amount <= 0) throw new Exception('Enter the amount to pay.');
        if ($amount > $available + 0.009) throw new Exception('The customer\'s advance is only BDT ' . number_format($available, 2) . '.');
        stock_require_wallet($conn, $wallet_id, $user_id, $branch_id);
        $wallet = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT balance FROM wallets WHERE id=' . $wallet_id . ' AND user_id=' . $user_id . ' FOR UPDATE'));
        if (!$wallet || (float)$wallet['balance'] + 0.009 < $amount) throw new Exception('Not enough balance in the selected wallet.');

        $voucher_no = generate_short_unique_txn_no($conn, 'PV');
        $payment_note = 'Advance Refund - ' . $voucher_no . ($note !== '' ? ': ' . $note : '');
        $negative = -$amount;
        $date = date('Y-m-d');
        $stmt = mysqli_prepare($conn, 'INSERT INTO customer_payments (branch_id, user_id, customer_id, amount, payment_date, note, receipt_no) VALUES (?,?,?,?,?,?,?)');
        mysqli_stmt_bind_param($stmt, 'iiidsss', $branch_id, $user_id, $customer_id, $negative, $date, $payment_note, $voucher_no);
        if (!mysqli_stmt_execute($stmt)) throw new Exception('The payment could not be saved.');
        $payment_id = (int)mysqli_insert_id($conn);

        mysqli_query($conn, 'UPDATE wallets SET balance=balance-' . (float)$amount . ' WHERE id=' . $wallet_id . ' AND user_id=' . $user_id);
        // A refund reverses a receipt (as a Sales Return cash refund does).
        record_wallet_transaction($conn, $voucher_no, $user_id, $wallet_id, 'receive_payment', $payment_id, $negative, 'Advance Refund - ' . $customer['customer_name'], $date, $branch_id);

        mysqli_commit($conn);
        echo json_encode(['ok' => true, 'voucher' => $voucher_no, 'print_url' => 'print_advance_refund.php?no=' . rawurlencode($voucher_no)]);
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

if (!$customer) exit('<div class="alert alert-danger mb-0">Customer not found.</div>');
$available = advance_refund_available($conn, $user_id, $customer_id);
$GLOBALS['stock_wallet_branch_id'] = (int)stock_customer_branch($conn);
$wallets = active_wallets_result($conn, $user_id);
?>
<form method="post" action="advance_refund.php" class="advance-refund-form">
    <input type="hidden" name="customer_id" value="<?= (int)$customer_id; ?>">
    <div class="row">
        <div class="col-md-6"><table class="table table-sm table-bordered mb-3">
            <tr><th style="width:40%">Customer</th><td><?= htmlspecialchars($customer['customer_name']); ?><?= trim((string)$customer['phone']) !== '' ? '<br><small class="text-muted">' . htmlspecialchars($customer['phone']) . '</small>' : ''; ?></td></tr>
            <tr><th>Advance</th><td class="text-success font-weight-bold">BDT <?= number_format($available, 2); ?></td></tr>
        </table></div>
        <div class="col-md-6">
            <div class="form-group"><label for="refund_amount">Pay Amount</label>
                <input type="number" step="0.01" min="0.01" max="<?= htmlspecialchars(number_format($available, 2, '.', '')); ?>" name="amount" id="refund_amount" class="form-control" value="<?= htmlspecialchars(number_format($available, 2, '.', '')); ?>" required></div>
            <div class="form-group"><label for="refund_wallet">Pay From Wallet</label>
                <select name="wallet_id" id="refund_wallet" class="form-control" required>
                    <?php while ($wallet = mysqli_fetch_assoc($wallets)) { if ((int)($wallet['is_system'] ?? 0) === 2) continue; ?>
                        <option value="<?= (int)$wallet['id']; ?>" <?= (int)$wallet['is_system'] === 1 ? 'selected' : ''; ?>><?= htmlspecialchars($wallet['wallet_name']); ?> (<?= number_format((float)$wallet['balance'], 2); ?>)</option>
                    <?php } ?>
                </select></div>
            <div class="form-group"><label for="refund_note">Note</label>
                <input type="text" name="note" id="refund_note" class="form-control" maxlength="255" placeholder="Optional"></div>
        </div>
    </div>
    <div class="text-right">
        <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
        <button type="submit" class="btn btn-primary"><i class="fas fa-print mr-1"></i>Pay &amp; Print Voucher</button>
    </div>
</form>
