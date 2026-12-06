<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/partner_shop_helper.php';
require_once '../includes/customer_due_allocation_helper.php'; // invoice delete rules for the Del buttons

// One Partner Shop: what was brought from it and given to it, cash both ways, and the balance.
$user_id = (int)$_SESSION['user_id'];
if (!partner_shop_enabled($conn, $user_id)) {
    header('Location: invoice_list.php');
    exit;
}
ensure_partner_shop_schema($conn, $user_id);
$branch_id = selected_branch_id($conn, true);
$partner = partner_shop_get($conn, $user_id, (int)($_GET['id'] ?? 0));
if (!$partner) {
    header('Location: partner_shops.php');
    exit;
}
$partner_id = (int)$partner['id'];
$same_branch = (int)$partner['branch_id'] === 0 || (int)$partner['branch_id'] === $branch_id;
$can_pay = manager_can_modify() && $same_branch;
$message = '';
$message_type = 'danger';
// Back from a delete page opened on this ledger.
if (isset($_GET['deleted'])) {
    $message = 'Deleted.';
    $message_type = 'success';
} elseif (trim((string)($_GET['error'] ?? '')) !== '') {
    $message = trim((string)$_GET['error']);
}
if (!empty($_SESSION['partner_success'])) {
    $message = $_SESSION['partner_success'];
    $message_type = 'success';
    unset($_SESSION['partner_success']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'pay') {
    if (!$can_pay) {
        $message = 'Pay this partner from its own branch.';
    } else {
        mysqli_begin_transaction($conn);
        try {
            $txn_no = partner_shop_pay($conn, $user_id, $branch_id, $partner, $_POST['amount'] ?? 0, (int)($_POST['wallet_id'] ?? 0), $_POST['note'] ?? '');
            mysqli_commit($conn);
            $_SESSION['partner_success'] = 'Payment saved (' . $txn_no . ').';
            header('Location: partner_ledger.php?id=' . $partner_id);
            exit;
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            $message = $e->getMessage();
        }
    }
}

$balance = partner_shop_balances($conn, $user_id, $partner);
$rows = partner_shop_ledger_rows($conn, $user_id, $partner);
$profit_rows = partner_shop_profit_rows($conn, $user_id, $partner);
$profit_total = array_sum(array_column($profit_rows, 'profit'));
$wallets = [];
$result = mysqli_query($conn, "SELECT id, wallet_name, balance FROM wallets WHERE user_id={$user_id} AND branch_id={$branch_id} AND status='active' ORDER BY wallet_name");
while ($result && ($wallet = mysqli_fetch_assoc($result))) $wallets[] = $wallet;

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

$type_badges = ['Brought' => 'warning', 'Paid' => 'info', 'Given' => 'primary', 'Received' => 'success', 'Opening Due' => 'secondary'];
?>

<style>
    .partner-stat{border:1px solid #e3e6ea;border-radius:6px;padding:10px 12px;height:100%;background:#fff}
    .partner-stat small{display:block;color:#6c757d}
    .partner-stat strong{font-size:1.15rem}
    #partner-ledger .amount,#partner-profit .amount{width:1%;white-space:nowrap;text-align:right}
    #partner-ledger .ledger-date,#partner-profit .ledger-date{width:1%;white-space:nowrap}
</style>

<div class="card">
    <div class="card-header py-2">
        <h3 class="card-title"><i class="fas fa-handshake mr-2"></i><?= htmlspecialchars($partner['name']); ?>
            <small class="text-muted ml-2"><?= htmlspecialchars(trim(($partner['phone'] ?? '') . ($partner['branch_name'] ? ' · ' . $partner['branch_name'] : ''), ' ·')); ?></small>
        </h3>
        <div class="card-tools"><a href="partner_shops.php" class="btn btn-secondary btn-sm"><i class="fas fa-arrow-left mr-1"></i>Partner Shops</a></div>
    </div>
    <div class="card-body">
        <?php if ($message !== '') { ?><div class="alert alert-<?= $message_type; ?> py-2"><?= htmlspecialchars($message); ?></div><?php } ?>

        <div class="row">
            <div class="col-md-4 mb-2"><div class="partner-stat">
                <small>Brought from them</small><strong><?= number_format($balance['brought'], 2); ?></strong>
                <small>Paid to them: <?= number_format($balance['paid'], 2); ?></small>
                <small class="text-danger font-weight-bold">You owe: <?= number_format($balance['we_owe'], 2); ?></small>
            </div></div>
            <div class="col-md-4 mb-2"><div class="partner-stat">
                <small>Given to them</small><strong><?= number_format($balance['given'], 2); ?></strong>
                <small>Received from them: <?= number_format($balance['received'], 2); ?></small>
                <small class="text-success font-weight-bold">They owe: <?= number_format($balance['they_owe'], 2); ?></small>
            </div></div>
            <div class="col-md-4 mb-2"><div class="partner-stat">
                <small>Balance</small>
                <?php if (abs($balance['net']) < 0.005) { ?><strong>Settled</strong>
                <?php } elseif ($balance['net'] > 0) { ?><strong class="text-success">They owe you <?= number_format($balance['net'], 2); ?></strong>
                <?php } else { ?><strong class="text-danger">You owe them <?= number_format(-$balance['net'], 2); ?></strong><?php } ?>
                <small>Profit on their products sold: <?= number_format($profit_total, 2); ?></small>
            </div></div>
        </div>

        <div class="mt-2">
            <?php if ($can_pay && $balance['we_owe'] > 0) { ?>
                <button type="button" class="btn btn-danger btn-sm" data-toggle="collapse" data-target="#partner-pay-box"><i class="fas fa-money-bill-wave mr-1"></i>Pay Partner</button>
            <?php } ?>
            <?php if ($balance['they_owe'] > 0) { ?>
                <a href="payment_entry.php?customer_id=<?= (int)$partner['customer_id']; ?>" class="btn btn-success btn-sm"><i class="fas fa-hand-holding-usd mr-1"></i>Receive from Partner</a>
            <?php } ?>
            <a href="create_invoice.php" class="btn btn-outline-primary btn-sm"><i class="fas fa-exchange-alt mr-1"></i>Bring/Give Product</a>
        </div>
        <p class="text-muted small mt-2 mb-0">To bring a product: on Create Invoice choose the product, then the <i class="fas fa-store"></i> button beside its Stock. To give products: make an invoice to the customer <strong><?= htmlspecialchars($partner['customer_name']); ?></strong>.</p>

        <?php if ($can_pay && $balance['we_owe'] > 0) { ?>
        <div id="partner-pay-box" class="collapse<?= $message_type === 'danger' && $message !== '' ? ' show' : ''; ?> mt-3">
            <form method="post" class="border rounded p-3 bg-light" autocomplete="off">
                <input type="hidden" name="action" value="pay">
                <div class="row">
                    <div class="col-md-3"><div class="form-group mb-2"><label class="mb-1">Amount</label><input type="number" step="0.01" min="0.01" max="<?= htmlspecialchars(number_format($balance['we_owe'], 2, '.', '')); ?>" name="amount" class="form-control" value="<?= htmlspecialchars(number_format($balance['we_owe'], 2, '.', '')); ?>" required></div></div>
                    <div class="col-md-4"><div class="form-group mb-2"><label class="mb-1">Pay From Wallet</label>
                        <select name="wallet_id" class="form-control" required>
                            <option value="">Select wallet</option>
                            <?php foreach ($wallets as $wallet) { ?><option value="<?= (int)$wallet['id']; ?>"><?= htmlspecialchars($wallet['wallet_name']); ?> (<?= number_format((float)$wallet['balance'], 2); ?>)</option><?php } ?>
                        </select>
                    </div></div>
                    <div class="col-md-5"><div class="form-group mb-2"><label class="mb-1">Note</label><input type="text" name="note" class="form-control" maxlength="255"></div></div>
                </div>
                <button type="submit" class="btn btn-danger btn-sm"><i class="fas fa-check mr-1"></i>Save Payment</button>
                <small class="text-muted ml-2">Clears what you owe this partner, oldest first.</small>
            </form>
        </div>
        <?php } ?>
    </div>
</div>

<div class="card">
    <div class="card-header py-2"><h3 class="card-title"><i class="fas fa-book mr-2"></i>Ledger</h3></div>
    <div class="card-body">
        <?php // Fixed share of each column (adds up to 100%), so the table keeps its shape. ?>
        <table id="partner-ledger" class="table table-bordered table-striped" style="table-layout:fixed;width:100%">
            <colgroup><col style="width:10%"><col style="width:8%"><col style="width:15%"><col style="width:27%"><col style="width:10%"><col style="width:10%"><col style="width:13%"><col style="width:7%"></colgroup>
            <thead>
                <tr>
                    <th class="ledger-date">Date</th>
                    <th style="width:1%">Type</th>
                    <th style="width:1%">Ref No</th>
                    <th class="ledger-details">Details</th>
                    <th class="amount">You Owe</th>
                    <th class="amount">They Owe</th>
                    <th class="amount">Balance</th>
                    <th style="width:1%">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row) { ?>
                    <tr>
                        <td class="ledger-date" data-order="<?= htmlspecialchars($row['date'] . ' ' . $row['sort']); ?>"><?= htmlspecialchars(app_date($row['date'])); ?><?php $row_time = strtotime((string)$row['sort']); if ($row_time !== false && strlen((string)$row['sort']) > 10) { ?><small class="d-block text-muted"><?= date('h:i A', $row_time); ?></small><?php } ?></td>
                        <td><span class="badge badge-<?= $type_badges[$row['type']] ?? 'secondary'; ?>"><?= htmlspecialchars($row['type']); ?></span></td>
                        <td class="text-nowrap"><?php if ($row['ref_url'] !== '') { ?><a href="<?= htmlspecialchars($row['ref_url']); ?>"><?= htmlspecialchars($row['ref']); ?></a><?php } else { ?><?= htmlspecialchars($row['ref'] !== '' ? $row['ref'] : '-'); ?><?php } ?></td>
                        <td class="ledger-details"><?= htmlspecialchars($row['details'] !== '' ? $row['details'] : '-'); ?></td>
                        <td class="amount"><?= abs($row['we_owe']) > 0.004 ? ($row['we_owe'] > 0 ? '+' : '−') . number_format(abs($row['we_owe']), 2) : ''; ?></td>
                        <td class="amount"><?= abs($row['they_owe']) > 0.004 ? ($row['they_owe'] > 0 ? '+' : '−') . number_format(abs($row['they_owe']), 2) : ''; ?></td>
                        <td class="amount <?= $row['net'] > 0.004 ? 'text-success' : ($row['net'] < -0.004 ? 'text-danger' : ''); ?>"><?= abs($row['net']) < 0.005 ? '0.00' : ($row['net'] > 0 ? 'They owe ' : 'You owe ') . number_format(abs($row['net']), 2); ?></td>
                        <td class="text-center">
                            <?php
                            // Del works only from this partner's branch, for those who may change records,
                            // and when the record itself may be deleted; otherwise the button is greyed out.
                            $delete_reason = !$can_pay ? 'Delete from this partner\'s own branch.' : (string)($row['delete_reason'] ?? '');
                            if ($delete_reason === '' && ($row['delete_url'] ?? '') !== '') { ?>
                                <a href="<?= htmlspecialchars($row['delete_url']); ?>" class="btn btn-danger btn-sm" title="Delete" onclick="return confirm('Delete this <?= htmlspecialchars(strtolower($row['type'])); ?> entry (<?= htmlspecialchars($row['ref']); ?>)? Stock and wallet balances are reversed.');">Del</a>
                            <?php } else { ?>
                                <span class="d-inline-block" tabindex="0" title="<?= htmlspecialchars($delete_reason !== '' ? $delete_reason : 'Cannot be deleted.'); ?>"><button type="button" class="btn btn-secondary btn-sm" disabled style="pointer-events:none">Del</button></span>
                            <?php } ?>
                        </td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-header py-2"><h3 class="card-title"><i class="fas fa-chart-line mr-2"></i>Profit on Products Brought from Them</h3></div>
    <div class="card-body">
        <table id="partner-profit" class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th class="ledger-date">Date</th>
                    <th style="width:1%">Invoice No</th>
                    <th>Product</th>
                    <th class="amount">Qty</th>
                    <th class="amount">Sold For</th>
                    <th class="amount">Cost</th>
                    <th class="amount">Profit</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($profit_rows as $row) { ?>
                    <tr>
                        <td class="ledger-date" data-order="<?= htmlspecialchars($row['invoice_date']); ?>"><?= htmlspecialchars(app_date($row['invoice_date'])); ?></td>
                        <td class="text-nowrap"><a href="view_invoice.php?id=<?= (int)$row['invoice_id']; ?>"><?= htmlspecialchars($row['invoice_no']); ?></a></td>
                        <td><?= htmlspecialchars($row['product_name'] . ($row['variant_name'] !== '' && $row['variant_name'] !== null ? ' (' . $row['variant_name'] . ')' : '')); ?></td>
                        <td class="amount"><?= number_format((float)$row['quantity'], 0); ?></td>
                        <td class="amount"><?= number_format($row['sale'], 2); ?></td>
                        <td class="amount"><?= number_format($row['cost'], 2); ?></td>
                        <td class="amount <?= $row['profit'] < 0 ? 'text-danger' : 'text-success'; ?>"><?= number_format($row['profit'], 2); ?></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
</div>

<?php
$page_script = '<style>#partner-ledger th,#partner-ledger td{width:auto}#partner-ledger td{white-space:normal;word-break:break-word}#partner-ledger .amount{text-align:right}</style><script>$(function(){ if (!$.fn.DataTable) return;
    $("#partner-ledger").DataTable({order: [[0, "desc"]], autoWidth: false, pageLength: 25, columnDefs: [{targets: -1, orderable: false, searchable: false}], language: {emptyTable: "Nothing with this partner yet."}});
    $("#partner-profit").DataTable({order: [[0, "desc"]], autoWidth: false, language: {emptyTable: "None of their products has been sold yet."}});
});</script>';
require_once '../includes/footer.php';
?>
