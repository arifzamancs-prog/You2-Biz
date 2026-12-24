<?php
// Pay a vendor's due (Vendors → Previous Due → Pay): all of it or part of it, oldest first, purchases
// and previous due entries together (the same total as the vendor ledger). GET: the form (?modal=1:
// only the form, for the popup). POST: saves; the popup gets JSON, a full page is sent back with a message.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/wallet_helper.php';
require_once '../includes/supplier_opening_due_helper.php';
require_once '../includes/expense_helper.php';

$user_id = (int)$_SESSION['user_id'];
$modal = ($_GET['modal'] ?? $_POST['modal'] ?? '') === '1';
$supplier_id = (int)($_GET['supplier_id'] ?? $_POST['supplier_id'] ?? 0);
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

if (is_agent_user() || !manager_has_permission('suppliers') || !manager_can_modify()) {
    if ($modal) { echo '<div class="alert alert-danger mb-0">You cannot pay vendors.</div>'; exit; }
    header('Location: opening_due_entry.php');
    exit;
}
ensure_supplier_opening_due_tables($conn); // before the transaction (CREATE/ALTER would commit it)
ensure_expense_support_tables($conn, $user_id);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    mysqli_begin_transaction($conn);
    try {
        $ids = vendor_due_pay_all($conn, $user_id, $supplier_id, (float)($_POST['amount'] ?? 0), (int)($_POST['wallet_id'] ?? 0), trim(mb_substr((string)($_POST['note'] ?? ''), 0, 255)));
        mysqli_commit($conn);
        $first = (int)($ids[0] ?? 0);
        // Several entries paid at once: one voucher with a line for each (?lines=).
        $print_url = 'print_payment_voucher.php?id=' . $first . (count($ids) > 1 ? '&lines=' . implode(',', $ids) : '');
        if ($modal) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true, 'payment_id' => $first, 'print_url' => !empty($_POST['print_voucher']) ? $print_url : '']);
            exit;
        }
        header('Location: ' . (!empty($_POST['print_voucher']) ? $print_url : 'opening_due_entry.php?paid=' . $first));
        exit;
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        if ($modal) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
            exit;
        }
        $_SESSION['vendor_due_error'] = $e->getMessage();
        header('Location: opening_due_entry.php');
        exit;
    }
}

$vendor = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, supplier_name, phone FROM suppliers WHERE id=' . $supplier_id . ' AND user_id=' . $user_id . ' LIMIT 1'));
$entries = $vendor ? vendor_due_open_items($conn, $user_id, $supplier_id) : [];
$open = round(array_sum(array_column($entries, 'due')), 2);
$wallets = active_wallets_result($conn, $user_id);

if (!$modal) {
    require_once '../includes/header.php';
    require_once '../includes/navbar.php';
    require_once '../includes/sidebar.php';
    echo '<section class="content pt-3"><div class="container-fluid"><div class="card"><div class="card-header py-2"><h3 class="card-title"><i class="fas fa-hand-holding-usd mr-2"></i>Pay Due</h3></div><div class="card-body py-3">';
}

if (!$vendor || !$entries) {
    echo '<div class="alert alert-info mb-0">This ' . $h(strtolower(supplier_display_text('Supplier'))) . ' has nothing due to pay.</div>';
} else { ?>
<form method="post" action="opening_due_pay.php" class="vendor-due-pay-form">
    <input type="hidden" name="supplier_id" value="<?= (int)$supplier_id; ?>">
    <?php if ($modal) { ?><input type="hidden" name="modal" value="1"><?php } ?>
    <div class="row">
        <div class="col-md-8"><div class="form-group mb-2"><label class="mb-1"><?= $h(supplier_display_text('Supplier')); ?></label><input type="text" class="form-control" value="<?= $h($vendor['supplier_name'] . (trim((string)$vendor['phone']) !== '' ? ' (' . $vendor['phone'] . ')' : '')); ?>" readonly></div></div>
        <div class="col-md-4"><div class="form-group mb-2"><label class="mb-1">Total Due</label><input type="text" class="form-control font-weight-bold text-danger" value="<?= number_format($open, 2); ?>" readonly></div></div>
    </div>
    <label class="mb-1">Due Entries <small class="text-muted">(paid oldest first)</small></label>
    <div class="table-responsive mb-2" style="max-height:180px;overflow-y:auto">
        <table class="table table-sm table-bordered mb-0">
            <thead><tr><th>Reference</th><th>Date</th><th class="text-right">Due</th></tr></thead>
            <tbody><?php foreach ($entries as $entry) { ?><tr><td><?= $h($entry['ref']); ?> <small class="text-muted"><?= $entry['type'] === 'purchase' ? 'Purchase' : 'Previous Due'; ?></small></td><td><?= $h(app_date($entry['date'])); ?></td><td class="text-right"><?= number_format($entry['due'], 2); ?></td></tr><?php } ?></tbody>
        </table>
    </div>
    <div class="row">
        <div class="col-md-3"><div class="form-group mb-2"><label class="mb-1" for="vendor-pay-amount">Pay Amount</label><input type="number" step="0.01" min="0.01" max="<?= $h((string)$open); ?>" name="amount" id="vendor-pay-amount" value="<?= $h(number_format($open, 2, '.', '')); ?>" class="form-control" required></div></div>
        <div class="col-md-4"><div class="form-group mb-2"><label class="mb-1" for="vendor-pay-wallet">Pay From Wallet</label><select name="wallet_id" id="vendor-pay-wallet" class="form-control" required>
            <?php while ($wallet = mysqli_fetch_assoc($wallets)) { ?><option value="<?= (int)$wallet['id']; ?>" <?= (int)$wallet['is_system'] === 1 ? 'selected' : ''; ?>><?= $h($wallet['wallet_name']); ?> (<?= number_format((float)$wallet['balance'], 2); ?>)</option><?php } ?>
        </select></div></div>
        <div class="col-md-5"><div class="form-group mb-2"><label class="mb-1" for="vendor-pay-note">Note</label><input type="text" name="note" id="vendor-pay-note" maxlength="255" class="form-control" placeholder="Optional"></div></div>
    </div>
    <button type="submit" class="btn btn-success">Save Payment</button>
    <button type="submit" name="print_voucher" value="1" class="btn btn-primary"><i class="fas fa-print"></i> Save &amp; Print Voucher</button>
    <?php if ($modal) { ?><button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button><?php } else { ?><a href="opening_due_entry.php" class="btn btn-secondary">Back</a><?php } ?>
</form>
<?php }

if (!$modal) {
    echo '</div></div></div></section></div>';
    require_once '../includes/footer.php';
}
