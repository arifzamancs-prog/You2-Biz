<?php
// Loans: money the business borrowed. Taking a loan adds it to a wallet; each repayment
// takes it from a wallet. What is still owed is a liability on the Balance Sheet.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/branch_context_helper.php';
require_once '../includes/balance_sheet_helper.php';

balance_sheet_require_access($conn);
balance_sheet_schema($conn);

$user_id = (int)$_SESSION['user_id'];
$actor_id = (int)($_SESSION['login_user_id'] ?? $user_id);
ensure_branch_accounting_columns($conn, $user_id);
$can_modify = !function_exists('manager_can_modify') || manager_can_modify();

if (empty($_SESSION['accounts_token'])) $_SESSION['accounts_token'] = bin2hex(random_bytes(32));
$token = $_SESSION['accounts_token'];
$flash = $_SESSION['loans_flash'] ?? null;
unset($_SESSION['loans_flash']);
$error = '';

$valid_date = static function ($value) {
    $d = DateTime::createFromFormat('!Y-m-d', (string)$value);
    return $d && $d->format('Y-m-d') === $value ? $value : '';
};
$loan_row = static function ($conn, $user_id, $loan_id) {
    $stmt = mysqli_prepare($conn, 'SELECT l.*, COALESCE((SELECT SUM(amount) FROM company_loan_payments p WHERE p.loan_id=l.id AND p.user_id=l.user_id),0) AS repaid FROM company_loans l WHERE l.id=? AND l.user_id=? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 'ii', $loan_id, $user_id);
    mysqli_stmt_execute($stmt);
    return mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
};
$delete_transactions = static function ($conn, $user_id, $type, $reference_id) {
    $stmt = mysqli_prepare($conn, 'DELETE FROM transactions WHERE user_id=? AND transaction_type=? AND reference_id=?');
    mysqli_stmt_bind_param($stmt, 'isi', $user_id, $type, $reference_id);
    mysqli_stmt_execute($stmt);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if (!$can_modify) throw new Exception('You do not have permission to change loans.');
        if (!hash_equals($token, (string)($_POST['token'] ?? ''))) throw new Exception('Please reload the page and try again.');
        mysqli_begin_transaction($conn);

        if ($action === 'add_loan') {
            $lender = trim((string)($_POST['lender_name'] ?? ''));
            $phone = trim((string)($_POST['lender_phone'] ?? ''));
            $date = $valid_date($_POST['loan_date'] ?? '');
            $amount = round((float)($_POST['amount'] ?? 0), 2);
            $wallet_id = (int)($_POST['wallet_id'] ?? 0);
            $note = trim((string)($_POST['note'] ?? ''));
            if ($lender === '' || $date === '' || $amount <= 0 || $wallet_id <= 0) throw new Exception('Lender, date, amount and wallet are required.');

            $loan_no = generate_short_unique_txn_no($conn, 'LOAN', 'company_loans', 'loan_no');
            $stmt = mysqli_prepare($conn, 'INSERT INTO company_loans (user_id, loan_no, lender_name, lender_phone, loan_date, amount, wallet_id, note, created_by) VALUES (?,?,?,?,?,?,?,?,?)');
            mysqli_stmt_bind_param($stmt, 'issssdisi', $user_id, $loan_no, $lender, $phone, $date, $amount, $wallet_id, $note, $actor_id);
            mysqli_stmt_execute($stmt);
            $loan_id = (int)mysqli_insert_id($conn);

            credit_wallet($conn, $wallet_id, $user_id, $amount);
            record_wallet_transaction($conn, $loan_no, $user_id, $wallet_id, 'loan_received', $loan_id, $amount, 'Loan from ' . $lender . ($note !== '' ? ' - ' . $note : ''), $date);
            $done = 'Loan from ' . $lender . ' saved and BDT ' . number_format($amount, 2) . ' added to the wallet.';

        } elseif ($action === 'repay') {
            $loan = $loan_row($conn, $user_id, (int)($_POST['loan_id'] ?? 0));
            $date = $valid_date($_POST['payment_date'] ?? '');
            $amount = round((float)($_POST['amount'] ?? 0), 2);
            $wallet_id = (int)($_POST['wallet_id'] ?? 0);
            $note = trim((string)($_POST['note'] ?? ''));
            if (!$loan) throw new Exception('Select a loan.');
            $remaining = round((float)$loan['amount'] - (float)$loan['repaid'], 2);
            if ($date === '' || $amount <= 0 || $wallet_id <= 0) throw new Exception('Date, amount and wallet are required.');
            if ($amount > $remaining + 0.004) throw new Exception('Repayment is more than the BDT ' . number_format($remaining, 2) . ' still owed.');

            debit_wallet($conn, $wallet_id, $user_id, $amount);
            $payment_no = generate_short_unique_txn_no($conn, 'LPAY', 'company_loan_payments', 'payment_no');
            $loan_id = (int)$loan['id'];
            $stmt = mysqli_prepare($conn, 'INSERT INTO company_loan_payments (user_id, loan_id, payment_no, payment_date, amount, wallet_id, note, created_by) VALUES (?,?,?,?,?,?,?,?)');
            mysqli_stmt_bind_param($stmt, 'iissdisi', $user_id, $loan_id, $payment_no, $date, $amount, $wallet_id, $note, $actor_id);
            mysqli_stmt_execute($stmt);
            $payment_id = (int)mysqli_insert_id($conn);
            record_wallet_transaction($conn, $payment_no, $user_id, $wallet_id, 'loan_payment', $payment_id, $amount, 'Loan repayment to ' . $loan['lender_name'] . ($note !== '' ? ' - ' . $note : ''), $date);
            $done = 'Repayment of BDT ' . number_format($amount, 2) . ' to ' . $loan['lender_name'] . ' saved.';

        } elseif ($action === 'delete_payment') {
            $payment_id = (int)($_POST['payment_id'] ?? 0);
            $stmt = mysqli_prepare($conn, 'SELECT * FROM company_loan_payments WHERE id=? AND user_id=? LIMIT 1');
            mysqli_stmt_bind_param($stmt, 'ii', $payment_id, $user_id);
            mysqli_stmt_execute($stmt);
            $payment = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            if (!$payment) throw new Exception('Repayment not found.');
            credit_wallet($conn, (int)$payment['wallet_id'], $user_id, (float)$payment['amount']);
            $delete_transactions($conn, $user_id, 'loan_payment', $payment_id);
            mysqli_query($conn, 'DELETE FROM company_loan_payments WHERE id=' . $payment_id . ' AND user_id=' . $user_id);
            $done = 'Repayment deleted; the money is back in its wallet.';

        } elseif ($action === 'delete_loan') {
            $loan = $loan_row($conn, $user_id, (int)($_POST['loan_id'] ?? 0));
            if (!$loan) throw new Exception('Loan not found.');
            if ((float)$loan['repaid'] > 0) throw new Exception('Delete its repayments first.');
            debit_wallet($conn, (int)$loan['wallet_id'], $user_id, (float)$loan['amount']);
            $delete_transactions($conn, $user_id, 'loan_received', (int)$loan['id']);
            mysqli_query($conn, 'DELETE FROM company_loans WHERE id=' . (int)$loan['id'] . ' AND user_id=' . $user_id);
            $done = 'Loan deleted; its amount was taken back out of the wallet.';

        } else {
            throw new Exception('Invalid action.');
        }

        mysqli_commit($conn);
        $_SESSION['loans_flash'] = $done;
        header('Location: loans.php');
        exit;
    } catch (Throwable $e) {
        try { mysqli_rollback($conn); } catch (Throwable $ignored) {}
        $error = $e->getMessage();
    }
}

$loans = [];
$result = mysqli_query($conn, "SELECT l.*, w.wallet_name,
        COALESCE((SELECT SUM(amount) FROM company_loan_payments p WHERE p.loan_id=l.id AND p.user_id=l.user_id),0) AS repaid
    FROM company_loans l LEFT JOIN wallets w ON w.id=l.wallet_id
    WHERE l.user_id={$user_id} ORDER BY l.loan_date DESC, l.id DESC");
while ($result && ($row = mysqli_fetch_assoc($result))) $loans[] = $row;

$payments = [];
$result = mysqli_query($conn, "SELECT p.*, l.lender_name, w.wallet_name FROM company_loan_payments p
    JOIN company_loans l ON l.id=p.loan_id AND l.user_id=p.user_id
    LEFT JOIN wallets w ON w.id=p.wallet_id
    WHERE p.user_id={$user_id} ORDER BY p.payment_date DESC, p.id DESC");
while ($result && ($row = mysqli_fetch_assoc($result))) $payments[] = $row;

$totals = ['amount' => 0.0, 'repaid' => 0.0];
foreach ($loans as $loan) { $totals['amount'] += (float)$loan['amount']; $totals['repaid'] += (float)$loan['repaid']; }

$wallet_options = [];
$wallet_result = active_wallets_result($conn, $user_id);
while ($wallet_result && ($wallet = mysqli_fetch_assoc($wallet_result))) $wallet_options[] = $wallet;

$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$money = static fn($v) => number_format((float)$v, 2);
$wallet_select = static function ($name, $id) use ($wallet_options, $h) {
    $html = '<select name="' . $name . '" id="' . $id . '" class="form-control" required><option value="">Select Wallet</option>';
    foreach ($wallet_options as $wallet) $html .= '<option value="' . (int)$wallet['id'] . '">' . $h($wallet['wallet_name']) . ' (BDT ' . number_format((float)$wallet['balance'], 2) . ')</option>';
    return $html . '</select>';
};
$open_loans = array_values(array_filter($loans, static fn($l) => (float)$l['amount'] - (float)$l['repaid'] > 0.004));

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<section class="content"><div class="container-fluid">

<?php if ($flash) { ?><div class="alert alert-success"><?= $h($flash) ?></div><?php } ?>
<?php if ($error !== '') { ?><div class="alert alert-danger"><?= $h($error) ?></div><?php } ?>

<div class="row">
    <div class="col-6 col-lg-4"><div class="small-box bg-info"><div class="inner"><h4>BDT <?= $money($totals['amount']) ?></h4><p>Total Loans Taken</p></div><div class="icon"><i class="fas fa-hand-holding-usd"></i></div></div></div>
    <div class="col-6 col-lg-4"><div class="small-box bg-success"><div class="inner"><h4>BDT <?= $money($totals['repaid']) ?></h4><p>Repaid</p></div><div class="icon"><i class="fas fa-check-circle"></i></div></div></div>
    <div class="col-12 col-lg-4"><div class="small-box bg-danger"><div class="inner"><h4>BDT <?= $money($totals['amount'] - $totals['repaid']) ?></h4><p>Still Owed</p></div><div class="icon"><i class="fas fa-balance-scale-left"></i></div></div></div>
</div>

<?php if ($can_modify) { ?>
<div class="row">
    <div class="col-lg-6">
        <div class="card card-outline card-primary"><div class="card-header"><h3 class="card-title"><i class="fas fa-plus-circle mr-1"></i>Take a Loan</h3></div>
        <form method="post"><div class="card-body">
            <input type="hidden" name="token" value="<?= $h($token) ?>"><input type="hidden" name="action" value="add_loan">
            <div class="form-row">
                <div class="form-group col-md-6"><label for="lender_name">Lender Name</label><input id="lender_name" name="lender_name" class="form-control" maxlength="150" required></div>
                <div class="form-group col-md-6"><label for="lender_phone">Lender Phone <small class="text-muted">(Optional)</small></label><input id="lender_phone" name="lender_phone" class="form-control" maxlength="50"></div>
                <div class="form-group col-md-6"><label for="loan_date">Date</label><input id="loan_date" type="date" name="loan_date" class="form-control" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required></div>
                <div class="form-group col-md-6"><label for="loan_amount">Amount (BDT)</label><input id="loan_amount" type="number" step="0.01" min="0.01" name="amount" class="form-control" required></div>
                <div class="form-group col-md-12"><label for="loan_wallet">Received In Wallet</label><?= $wallet_select('wallet_id', 'loan_wallet') ?></div>
                <div class="form-group col-md-12 mb-0"><label for="loan_note">Note <small class="text-muted">(Optional)</small></label><input id="loan_note" name="note" class="form-control" maxlength="500"></div>
            </div>
        </div><div class="card-footer"><button class="btn btn-primary"><i class="fas fa-save mr-1"></i>Save Loan</button></div></form></div>
    </div>
    <div class="col-lg-6">
        <div class="card card-outline card-success"><div class="card-header"><h3 class="card-title"><i class="fas fa-undo mr-1"></i>Repay a Loan</h3></div>
        <form method="post"><div class="card-body">
            <input type="hidden" name="token" value="<?= $h($token) ?>"><input type="hidden" name="action" value="repay">
            <?php if (!$open_loans) { ?><p class="text-muted mb-0">No loan is owed now.</p><?php } else { ?>
            <div class="form-row">
                <div class="form-group col-md-12"><label for="repay_loan">Loan</label><select id="repay_loan" name="loan_id" class="form-control" required><option value="">Select Loan</option><?php foreach ($open_loans as $loan) { ?><option value="<?= (int)$loan['id'] ?>"><?= $h($loan['lender_name'] . ' · ' . $loan['loan_no'] . ' · owed BDT ' . number_format((float)$loan['amount'] - (float)$loan['repaid'], 2)) ?></option><?php } ?></select></div>
                <div class="form-group col-md-6"><label for="repay_date">Date</label><input id="repay_date" type="date" name="payment_date" class="form-control" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required></div>
                <div class="form-group col-md-6"><label for="repay_amount">Amount (BDT)</label><input id="repay_amount" type="number" step="0.01" min="0.01" name="amount" class="form-control" required></div>
                <div class="form-group col-md-12"><label for="repay_wallet">Paid From Wallet</label><?= $wallet_select('wallet_id', 'repay_wallet') ?></div>
                <div class="form-group col-md-12 mb-0"><label for="repay_note">Note <small class="text-muted">(Optional)</small></label><input id="repay_note" name="note" class="form-control" maxlength="500"></div>
            </div>
            <?php } ?>
        </div><?php if ($open_loans) { ?><div class="card-footer"><button class="btn btn-success"><i class="fas fa-save mr-1"></i>Save Repayment</button></div><?php } ?></form></div>
    </div>
</div>
<?php } ?>

<div class="card"><div class="card-header"><h3 class="card-title"><i class="fas fa-hand-holding-usd mr-1"></i>Loans</h3></div><div class="card-body table-responsive p-0">
<table class="table table-bordered table-striped table-sm mb-0"><thead><tr><th>Date</th><th>Loan No</th><th>Lender</th><th>Wallet</th><th class="text-right">Amount</th><th class="text-right">Repaid</th><th class="text-right">Owed</th><th>Status</th><?php if ($can_modify) { ?><th>Action</th><?php } ?></tr></thead><tbody>
<?php foreach ($loans as $loan) { $owed = (float)$loan['amount'] - (float)$loan['repaid']; ?>
<tr>
    <td><?= $h(app_date($loan['loan_date'])) ?></td><td><?= $h($loan['loan_no']) ?></td>
    <td><?= $h($loan['lender_name']) ?><?= $loan['lender_phone'] ? '<div class="small text-muted">' . $h($loan['lender_phone']) . '</div>' : '' ?><?= $loan['note'] ? '<div class="small text-muted">' . $h($loan['note']) . '</div>' : '' ?></td>
    <td><?= $h($loan['wallet_name'] ?: '—') ?></td>
    <td class="text-right"><?= $money($loan['amount']) ?></td><td class="text-right"><?= $money($loan['repaid']) ?></td><td class="text-right font-weight-bold"><?= $money($owed) ?></td>
    <td><?= $owed > 0.004 ? '<span class="badge badge-warning">Owed</span>' : '<span class="badge badge-success">Paid off</span>' ?></td>
    <?php if ($can_modify) { ?><td><?php if ((float)$loan['repaid'] <= 0) { ?><form method="post" class="d-inline" onsubmit="return confirm('Delete this loan? Its amount will be taken back out of the wallet.');"><input type="hidden" name="token" value="<?= $h($token) ?>"><input type="hidden" name="action" value="delete_loan"><input type="hidden" name="loan_id" value="<?= (int)$loan['id'] ?>"><button class="btn btn-danger btn-sm" title="Delete loan" aria-label="Delete loan"><i class="fas fa-trash"></i></button></form><?php } ?></td><?php } ?>
</tr>
<?php } if (!$loans) { ?><tr><td colspan="<?= $can_modify ? 9 : 8 ?>" class="text-center text-muted py-3">No loan yet.</td></tr><?php } ?>
</tbody></table></div></div>

<div class="card"><div class="card-header"><h3 class="card-title"><i class="fas fa-history mr-1"></i>Repayments</h3></div><div class="card-body table-responsive p-0">
<table class="table table-bordered table-striped table-sm mb-0"><thead><tr><th>Date</th><th>Payment No</th><th>Lender</th><th>Wallet</th><th>Note</th><th class="text-right">Amount</th><?php if ($can_modify) { ?><th>Action</th><?php } ?></tr></thead><tbody>
<?php foreach ($payments as $payment) { ?>
<tr><td><?= $h(app_date($payment['payment_date'])) ?></td><td><?= $h($payment['payment_no']) ?></td><td><?= $h($payment['lender_name']) ?></td><td><?= $h($payment['wallet_name'] ?: '—') ?></td><td><?= $h($payment['note'] ?: '—') ?></td><td class="text-right"><?= $money($payment['amount']) ?></td>
<?php if ($can_modify) { ?><td><form method="post" class="d-inline" onsubmit="return confirm('Delete this repayment? The money goes back to its wallet.');"><input type="hidden" name="token" value="<?= $h($token) ?>"><input type="hidden" name="action" value="delete_payment"><input type="hidden" name="payment_id" value="<?= (int)$payment['id'] ?>"><button class="btn btn-danger btn-sm" title="Delete repayment" aria-label="Delete repayment"><i class="fas fa-trash"></i></button></form></td><?php } ?></tr>
<?php } if (!$payments) { ?><tr><td colspan="<?= $can_modify ? 7 : 6 ?>" class="text-center text-muted py-3">No repayment yet.</td></tr><?php } ?>
</tbody></table></div></div>

</div></section>
<?php require_once '../includes/footer.php'; ?>
