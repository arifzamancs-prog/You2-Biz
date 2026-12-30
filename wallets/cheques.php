<?php
// Wallets > Cheques: cheques received into the Cheque Payment wallet.
//   Pass   - the amount moves to a real wallet of the same branch (a normal transfer).
//   Bounce - the amount leaves the Cheque Payment wallet and comes back on the customer
//            as a Previous Due (an instant customer's bounce is only noted).
// A cheque whose payment was edited or deleted shows as Cancelled.
// Issued cheques (direction 'out', Debit/Credit Voucher Debit / Pay to a customer or vendor):
//   Pass   - the chosen wallet of the branch pays the amount (a dc_voucher_out transaction).
//   Bounce - nothing leaves a wallet; the voucher's ledger entry is reversed.
// A Debit/Credit Voucher cheque (in or out, customer or vendor) bounces by reversing its voucher.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/wallet_helper.php';
require_once '../includes/transaction_helper.php';
require_once '../includes/customer_opening_due_helper.php';
require_once '../includes/branch_context_helper.php';

$user_id = (int)$_SESSION['user_id'];
ensure_branch_accounting_columns($conn, $user_id);
ensure_cheque_tables($conn);
ensure_cheque_direction_column($conn);
ensure_customer_opening_due_tables($conn);
ensure_default_cash_wallet($conn, $user_id);

if(empty($_SESSION['cheque_token'])){
    $_SESSION['cheque_token'] = bin2hex(random_bytes(32));
}
$flash = $_SESSION['cheque_flash'] ?? null;
unset($_SESSION['cheque_flash']);
$finish = function($ok, $text){
    $_SESSION['cheque_flash'] = ['type' => $ok ? 'success' : 'danger', 'text' => $text];
    header('Location: cheques.php?status=' . urlencode((string)($_POST['back_status'] ?? 'pending')));
    exit;
};

if(($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'){
    if(!hash_equals($_SESSION['cheque_token'], (string)($_POST['token'] ?? ''))){
        $finish(false, 'This page expired. Reload it and try again.');
    }
    $action = (string)($_POST['action'] ?? '');
    $cheque_id = (int)($_POST['cheque_id'] ?? 0);
    $today = date('Y-m-d');
    $login_user_id = (int)($_SESSION['login_user_id'] ?? $user_id);

    mysqli_begin_transaction($conn);
    try{
        $stmt = mysqli_prepare($conn, "SELECT c.*, t.id AS live_txn FROM cheque_receipts c LEFT JOIN transactions t ON t.id=c.transaction_id WHERE c.id=? AND c.user_id=? FOR UPDATE");
        mysqli_stmt_bind_param($stmt, 'ii', $cheque_id, $user_id);
        mysqli_stmt_execute($stmt);
        $cheque = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        if(!$cheque){
            throw new RuntimeException('Cheque not found.');
        }
        $issued = ($cheque['direction'] ?? 'in') === 'out';
        $dc_voucher = $cheque['source_type'] === 'dc_voucher';
        if($dc_voucher){
            require_once '../includes/dc_voucher_helper.php';
        }
        if(empty($cheque['live_txn']) && !$issued){
            throw new RuntimeException('This cheque was cancelled (its payment was edited or deleted).');
        }
        if($cheque['status'] !== 'pending'){
            throw new RuntimeException('This cheque is already ' . $cheque['status'] . '.');
        }
        $amount = round((float)$cheque['amount'], 2);
        $branch_id = (int)$cheque['branch_id'];
        $label = 'Cheque ' . $cheque['cheque_no'] . ' (' . $cheque['bank_name'] . ')';

        // An issued cheque passed: the chosen wallet pays it.
        if($action === 'pass' && $issued){
            $to_wallet_id = (int)($_POST['to_wallet_id'] ?? 0);
            $wallet_stmt = mysqli_prepare($conn, "SELECT id, wallet_name, balance FROM wallets WHERE id=? AND user_id=? AND branch_id=? AND status='active' AND is_system<>" . CHEQUE_WALLET_FLAG . " LIMIT 1 FOR UPDATE");
            mysqli_stmt_bind_param($wallet_stmt, 'iii', $to_wallet_id, $user_id, $branch_id);
            mysqli_stmt_execute($wallet_stmt);
            $to_wallet = mysqli_fetch_assoc(mysqli_stmt_get_result($wallet_stmt));
            if(!$to_wallet){
                throw new RuntimeException('Choose the wallet (of the same branch) that pays the cheque.');
            }
            if((float)$to_wallet['balance'] + 0.004 < $amount){
                throw new RuntimeException('Not enough balance in ' . $to_wallet['wallet_name'] . ' (BDT ' . number_format((float)$to_wallet['balance'], 2) . ').');
            }
            debit_wallet($conn, $to_wallet_id, $user_id, $amount);
            $txn_no = generate_short_unique_txn_no($conn, 'CHQ', 'transactions');
            $txn_type = $dc_voucher ? 'dc_voucher_out' : 'cheque_issue';
            record_wallet_transaction($conn, $txn_no, $user_id, $to_wallet_id, $txn_type, (int)$cheque['reference_id'], $amount, $label . ' passed (issued, ' . $cheque['txn_no'] . ')', $today, $branch_id);

            $update = mysqli_prepare($conn, "UPDATE cheque_receipts SET status='passed', cleared_wallet_id=?, cleared_txn_no=?, cleared_at=NOW(), cleared_by=?, status_note=? WHERE id=?");
            $status_note = 'Paid from ' . $to_wallet['wallet_name'];
            mysqli_stmt_bind_param($update, 'isisi', $to_wallet_id, $txn_no, $login_user_id, $status_note, $cheque_id);
            mysqli_stmt_execute($update);
            mysqli_commit($conn);
            $finish(true, $label . ' passed: BDT ' . number_format($amount, 2) . ' paid from ' . $to_wallet['wallet_name'] . '.');
        }

        if($action === 'pass'){
            $to_wallet_id = (int)($_POST['to_wallet_id'] ?? 0);
            $wallet_stmt = mysqli_prepare($conn, "SELECT id, wallet_name FROM wallets WHERE id=? AND user_id=? AND branch_id=? AND status='active' AND is_system<>" . CHEQUE_WALLET_FLAG . " LIMIT 1");
            mysqli_stmt_bind_param($wallet_stmt, 'iii', $to_wallet_id, $user_id, $branch_id);
            mysqli_stmt_execute($wallet_stmt);
            $to_wallet = mysqli_fetch_assoc(mysqli_stmt_get_result($wallet_stmt));
            if(!$to_wallet){
                throw new RuntimeException('Choose the wallet (of the same branch) that receives the money.');
            }

            debit_wallet($conn, (int)$cheque['wallet_id'], $user_id, $amount);
            credit_wallet($conn, $to_wallet_id, $user_id, $amount);

            // A normal transfer, so Transfers and Transactions show "Cheque Payment -> wallet".
            $txn_no = generate_short_unique_txn_no($conn, 'TRF', 'transfers');
            $note = $label . ' passed';
            $transfer = mysqli_prepare($conn, "INSERT INTO transfers (txn_no, user_id, branch_id, from_wallet_id, to_wallet_id, txn_date, amount, note, approval_status, created_by, approved_by, approved_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'approved', ?, ?, NOW())");
            $from_wallet_id = (int)$cheque['wallet_id'];
            mysqli_stmt_bind_param($transfer, 'siiiisdsii', $txn_no, $user_id, $branch_id, $from_wallet_id, $to_wallet_id, $today, $amount, $note, $login_user_id, $login_user_id);
            if(!mysqli_stmt_execute($transfer)){
                throw new RuntimeException('The transfer could not be saved.');
            }
            $transfer_id = (int)mysqli_insert_id($conn);
            record_wallet_transaction($conn, $txn_no, $user_id, $from_wallet_id, 'transfer', $transfer_id, $amount, 'Transfer: ' . $note, $today, $branch_id);

            $update = mysqli_prepare($conn, "UPDATE cheque_receipts SET status='passed', cleared_wallet_id=?, cleared_txn_no=?, cleared_at=NOW(), cleared_by=?, status_note=? WHERE id=?");
            $status_note = 'Moved to ' . $to_wallet['wallet_name'];
            mysqli_stmt_bind_param($update, 'isisi', $to_wallet_id, $txn_no, $login_user_id, $status_note, $cheque_id);
            mysqli_stmt_execute($update);
            mysqli_commit($conn);
            $finish(true, $label . ' passed: BDT ' . number_format($amount, 2) . ' moved to ' . $to_wallet['wallet_name'] . '.');
        }

        // A Debit/Credit Voucher cheque bounced (received or issued, customer or vendor): a received
        // one leaves the Cheque Payment wallet, and the voucher's ledger entry is reversed.
        if($action === 'bounce' && $dc_voucher){
            $txn_no = '';
            if(!$issued){
                debit_wallet($conn, (int)$cheque['wallet_id'], $user_id, $amount);
                $txn_no = generate_short_unique_txn_no($conn, 'CHB', 'transactions');
                record_wallet_transaction($conn, $txn_no, $user_id, (int)$cheque['wallet_id'], 'cheque_bounce', $cheque_id, $amount, $label . ' bounced', $today, $branch_id);
            }
            [$due_id, $status_note] = dc_voucher_cheque_bounce_ledger($conn, $user_id, $cheque, $label);
            $update = mysqli_prepare($conn, "UPDATE cheque_receipts SET status='bounced', cleared_txn_no=?, cleared_at=NOW(), cleared_by=?, bounce_due_id=?, status_note=? WHERE id=?");
            mysqli_stmt_bind_param($update, 'siisi', $txn_no, $login_user_id, $due_id, $status_note, $cheque_id);
            mysqli_stmt_execute($update);
            mysqli_commit($conn);
            $finish(true, $label . ' bounced: ' . $status_note . '.');
        }

        if($action === 'bounce' && !$issued){
            debit_wallet($conn, (int)$cheque['wallet_id'], $user_id, $amount);
            $txn_no = generate_short_unique_txn_no($conn, 'CHB', 'transactions');
            record_wallet_transaction($conn, $txn_no, $user_id, (int)$cheque['wallet_id'], 'cheque_bounce', $cheque_id, $amount, $label . ' bounced', $today, $branch_id);

            // The customer owes the amount again: a Previous Due entry.
            $due_id = 0;
            $customer_id = (int)$cheque['customer_id'];
            if($customer_id > 0){
                $due_no = generate_customer_opening_due_no($conn);
                $due_note = $label . ' bounced (dated ' . date('d-m-Y', strtotime((string)$cheque['cheque_date'])) . ')';
                $due = mysqli_prepare($conn, "INSERT INTO customer_opening_dues (branch_id, user_id, customer_id, due_no, entry_date, amount, paid_amount, due_amount, status, notes) VALUES (?, ?, ?, ?, ?, ?, 0, ?, 'due', ?)");
                mysqli_stmt_bind_param($due, 'iiissdds', $branch_id, $user_id, $customer_id, $due_no, $today, $amount, $amount, $due_note);
                if(!mysqli_stmt_execute($due)){
                    throw new RuntimeException('The previous due could not be added.');
                }
                $due_id = (int)mysqli_insert_id($conn);
            }

            $update = mysqli_prepare($conn, "UPDATE cheque_receipts SET status='bounced', cleared_txn_no=?, cleared_at=NOW(), cleared_by=?, bounce_due_id=?, status_note=? WHERE id=?");
            $status_note = $customer_id > 0 ? 'Added to the customer as Previous Due' : 'Instant customer: collect the money by hand';
            mysqli_stmt_bind_param($update, 'siisi', $txn_no, $login_user_id, $due_id, $status_note, $cheque_id);
            mysqli_stmt_execute($update);
            mysqli_commit($conn);
            $finish(true, $label . ' bounced: BDT ' . number_format($amount, 2) . ($customer_id > 0 ? ' added back to the customer as Previous Due.' : ' (instant customer: collect it by hand).'));
        }

        throw new RuntimeException('Invalid request.');
    }catch(Throwable $error){
        mysqli_rollback($conn);
        $finish(false, $error instanceof RuntimeException ? $error->getMessage() : ('The cheque could not be updated: ' . $error->getMessage()));
    }
}

// ---------- list ----------
$statuses = ['pending' => 'Pending', 'passed' => 'Passed', 'bounced' => 'Bounced', 'cancelled' => 'Cancelled', 'all' => 'All'];
$status = (string)($_GET['status'] ?? 'pending');
if(!isset($statuses[$status])){
    $status = 'pending';
}
$branch_id = function_exists('selected_branch_id') ? (int)selected_branch_id($conn, false) : 0;
$where = 'c.user_id=' . $user_id . ($branch_id > 0 ? ' AND c.branch_id=' . $branch_id : '');
if($status === 'cancelled'){
    $where .= " AND t.id IS NULL AND c.direction<>'out'";
}elseif($status !== 'all'){
    $where .= " AND (t.id IS NOT NULL OR c.direction='out') AND c.status='" . mysqli_real_escape_string($conn, $status) . "'";
}
// Debit/Credit Voucher cheques: the voucher and its vendor (only when that table exists).
$has_dc = cheque_table_exists($conn, 'dc_vouchers');
$dc_select = $has_dc ? 'dv.party_type AS dc_party_type, dv.entry_type AS dc_entry_type, dv.voucher_no AS dc_voucher_no, s.supplier_name, s.phone AS supplier_phone' : "'' AS dc_party_type, '' AS dc_entry_type, '' AS dc_voucher_no, '' AS supplier_name, '' AS supplier_phone";
$dc_join = $has_dc ? "LEFT JOIN dc_vouchers dv ON c.source_type='dc_voucher' AND dv.id=c.reference_id AND dv.user_id=c.user_id
    LEFT JOIN suppliers s ON dv.party_type='vendor' AND s.id=dv.party_id AND s.user_id=c.user_id" : '';
$rows = mysqli_query($conn, "SELECT c.*, t.id AS live_txn, cu.customer_name, cu.phone AS customer_phone,
        {$dc_select},
        COALESCE(NULLIF(b.branch_name, ''), 'Head Office') AS branch_name,
        CASE c.source_type WHEN 'invoice' THEN i.invoice_no WHEN 'booking' THEN bi.invoice_no ELSE c.txn_no END AS source_no,
        cw.wallet_name AS cleared_wallet
    FROM cheque_receipts c
    LEFT JOIN transactions t ON t.id=c.transaction_id
    LEFT JOIN customers cu ON cu.id=c.customer_id AND cu.user_id=c.user_id
    LEFT JOIN branches b ON b.id=c.branch_id AND b.user_id=c.user_id
    LEFT JOIN invoices i ON c.source_type='invoice' AND i.id=c.reference_id AND i.user_id=c.user_id
    LEFT JOIN booking_invoices bi ON c.source_type='booking' AND bi.id=c.reference_id AND bi.user_id=c.user_id
    {$dc_join}
    LEFT JOIN wallets cw ON cw.id=c.cleared_wallet_id
    WHERE {$where}
    ORDER BY c.id DESC");
$pending_total = (float)(mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(c.amount),0) FROM cheque_receipts c INNER JOIN transactions t ON t.id=c.transaction_id WHERE c.user_id={$user_id}" . ($branch_id > 0 ? " AND c.branch_id={$branch_id}" : '') . " AND c.status='pending' AND c.direction<>'out'"))[0] ?? 0);
// Issued cheques not passed yet (no wallet has paid them).
$issued_total = (float)(mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(c.amount),0) FROM cheque_receipts c WHERE c.user_id={$user_id}" . ($branch_id > 0 ? " AND c.branch_id={$branch_id}" : '') . " AND c.status='pending' AND c.direction='out'"))[0] ?? 0);

// Wallets a cheque can be passed into, per branch (never a Cheque Payment wallet).
$target_wallets = [];
$wallet_result = mysqli_query($conn, "SELECT id, branch_id, wallet_name FROM wallets WHERE user_id={$user_id} AND status='active' AND is_system<>" . CHEQUE_WALLET_FLAG . " ORDER BY (is_system=1) DESC, wallet_name");
while($wallet_result && ($wallet = mysqli_fetch_assoc($wallet_result))){
    $target_wallets[(int)$wallet['branch_id']][] = $wallet;
}

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
$e = fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$badges = ['pending' => 'warning', 'passed' => 'success', 'bounced' => 'danger'];
?>
<div class="card">
    <div class="card-header">
        <h3 class="card-title"><i class="fas fa-money-check mr-2"></i>Cheques</h3>
        <div class="card-tools"><span class="badge badge-warning p-2">Pending: BDT <?= number_format($pending_total, 2); ?></span><?php if($issued_total > 0){ ?> <span class="badge badge-info p-2">Issued, not passed: BDT <?= number_format($issued_total, 2); ?></span><?php } ?></div>
    </div>
    <div class="card-body">
        <?php if($flash){ ?><div class="alert alert-<?= $e($flash['type']); ?>"><?= $e($flash['text']); ?></div><?php } ?>
        <p class="text-muted mb-2">Cheques received into the <strong><?= $e(CHEQUE_WALLET_NAME); ?></strong> wallet. <strong>Pass</strong> moves the amount to a real wallet; <strong>Bounce</strong> takes it out and adds it back to the customer as Previous Due. <span class="badge badge-info">Issued</span> cheques (Debit/Credit Voucher Debit / Pay): <strong>Pass</strong> pays the amount from the chosen wallet; <strong>Bounce</strong> reverses the voucher in the ledger.</p>
        <ul class="nav nav-pills mb-3">
            <?php foreach($statuses as $key => $text){ ?>
                <li class="nav-item"><a class="nav-link <?= $status === $key ? 'active' : ''; ?>" href="cheques.php?status=<?= $e($key); ?>"><?= $e($text); ?></a></li>
            <?php } ?>
        </ul>
        <div class="table-responsive">
        <table class="table table-bordered table-striped">
            <thead>
                <tr><th>Date</th><th>Cheque No.</th><th>Cheque Date</th><th>Bank</th><th>Customer / Vendor</th><th>For</th><th>Branch</th><th class="text-right">Amount</th><th>Status</th><th style="min-width:270px">Action</th></tr>
            </thead>
            <tbody>
            <?php if(!$rows || mysqli_num_rows($rows) === 0){ ?>
                <tr><td colspan="10" class="text-center text-muted">No cheques found.</td></tr>
            <?php } ?>
            <?php while($rows && ($row = mysqli_fetch_assoc($rows))){
                $issued = ($row['direction'] ?? 'in') === 'out';
                $live = !empty($row['live_txn']) || $issued;
                $row_status = $live ? $row['status'] : 'cancelled';
                $vendor_row = ($row['dc_party_type'] ?? '') === 'vendor';
            ?>
                <tr>
                    <td class="text-nowrap"><?= $e(date('d-m-Y', strtotime((string)$row['created_at']))); ?><br><span class="badge badge-<?= $issued ? 'info' : 'light'; ?>"><?= $issued ? 'Issued' : 'Received'; ?></span></td>
                    <td><?= $e($row['cheque_no']); ?></td>
                    <td class="text-nowrap"><?= $e($row['cheque_date'] ? date('d-m-Y', strtotime((string)$row['cheque_date'])) : '-'); ?></td>
                    <td><?= $e($row['bank_name']); ?></td>
                    <td><?php if($vendor_row){ ?><?= $e($row['supplier_name'] ?: 'Vendor'); ?> <small class="text-muted">(Vendor)</small><?php if(trim((string)($row['supplier_phone'] ?? '')) !== ''){ ?><div class="small text-muted"><i class="fas fa-phone-alt mr-1"></i><?= $e(trim((string)$row['supplier_phone'])); ?></div><?php } ?><?php }else{ ?><?= $e($row['customer_name'] ?: ((int)$row['customer_id'] > 0 ? '#' . $row['customer_id'] : 'Instant customer')); ?><?php if ((int)$row['customer_id'] > 0 && trim((string)($row['customer_phone'] ?? '')) !== '') { ?><div class="small text-muted"><i class="fas fa-phone-alt mr-1"></i><?= $e(trim((string)$row['customer_phone'])); ?></div><?php } ?><?php } ?></td>
                    <td><?= $e(($row['source_type'] === 'payment' ? 'Due payment' : ($row['source_type'] === 'dc_voucher' ? 'DC Voucher' : ucfirst($row['source_type'])))); ?><br><small class="text-muted"><?= $e($row['dc_voucher_no'] ?: ($row['source_no'] ?: $row['txn_no'])); ?></small></td>
                    <td><?= $e($row['branch_name']); ?></td>
                    <td class="text-right text-nowrap">BDT <?= number_format((float)$row['amount'], 2); ?></td>
                    <td>
                        <span class="badge badge-<?= $badges[$row_status] ?? 'secondary'; ?>"><?= $e(ucfirst($row_status)); ?></span>
                        <?php if($row_status !== 'pending' && $row_status !== 'cancelled'){ ?><br><small class="text-muted"><?= $e($row['status_note']); ?><?= $row['cleared_at'] ? ', ' . $e(date('d-m-Y', strtotime((string)$row['cleared_at']))) : ''; ?></small><?php } ?>
                    </td>
                    <td>
                        <?php if($row_status === 'pending'){ ?>
                        <form method="post" class="form-inline mb-1">
                            <input type="hidden" name="token" value="<?= $e($_SESSION['cheque_token']); ?>">
                            <input type="hidden" name="action" value="pass">
                            <input type="hidden" name="cheque_id" value="<?= (int)$row['id']; ?>">
                            <input type="hidden" name="back_status" value="<?= $e($status); ?>">
                            <select name="to_wallet_id" class="form-control form-control-sm mr-1" required>
                                <?php foreach($target_wallets[(int)$row['branch_id']] ?? [] as $wallet){ ?>
                                    <option value="<?= (int)$wallet['id']; ?>"><?= $e($wallet['wallet_name']); ?></option>
                                <?php } ?>
                            </select>
                            <button type="submit" class="btn btn-sm btn-success" onclick="return confirm(<?= $e(json_encode($issued ? 'Pass this issued cheque? The amount is paid from the chosen wallet.' : 'Pass this cheque and move the money to the chosen wallet?')); ?>);"><i class="fas fa-check mr-1"></i>Pass</button>
                        </form>
                        <form method="post" class="d-inline" onsubmit="return confirm(<?= $e(json_encode($issued ? 'Mark this issued cheque as bounced? No wallet changes; the voucher is reversed in the ledger.' : ($row['source_type'] === 'dc_voucher' ? 'Mark this cheque as bounced? The amount is taken out of the Cheque Payment wallet and the voucher is reversed in the ledger.' : 'Mark this cheque as bounced? The amount is taken out of the Cheque Payment wallet and added back to the customer as Previous Due.'))); ?>);">
                            <input type="hidden" name="token" value="<?= $e($_SESSION['cheque_token']); ?>">
                            <input type="hidden" name="action" value="bounce">
                            <input type="hidden" name="cheque_id" value="<?= (int)$row['id']; ?>">
                            <input type="hidden" name="back_status" value="<?= $e($status); ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fas fa-times mr-1"></i>Bounce</button>
                        </form>
                        <?php }elseif($row_status === 'passed'){ ?>
                            <small><?= $issued ? 'From' : 'To'; ?> <?= $e($row['cleared_wallet'] ?: '-'); ?> (<?= $e($row['cleared_txn_no']); ?>)</small>
                        <?php }elseif($row_status === 'cancelled'){ ?>
                            <small class="text-muted">Payment edited or deleted</small>
                        <?php }else{ ?>
                            <small class="text-muted"><?= $e($row['cleared_txn_no']); ?></small>
                        <?php } ?>
                    </td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
        </div>
    </div>
</div>
<?php require_once '../includes/footer.php'; ?>
