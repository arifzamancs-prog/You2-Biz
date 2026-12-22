<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/wallet_helper.php';
require_once '../includes/wallet_split_helper.php';
require_once '../includes/invoice_posting_helper.php';
require_once '../includes/customer_due_allocation_helper.php';
require_once '../includes/partner_shop_flag_helper.php';
// A Partner Shop is received from on its Partner Ledger.
partner_shop_redirect_to_ledger($conn, (int)$_SESSION['user_id'], 'customer', (int)($_GET['customer_id'] ?? 0));
if ((int)($_GET['id'] ?? 0) > 0) {
    $partner_invoice = mysqli_fetch_row(mysqli_query($conn, 'SELECT customer_id FROM invoices WHERE id=' . (int)$_GET['id'] . ' AND user_id=' . (int)$_SESSION['user_id'] . ' LIMIT 1'));
    partner_shop_redirect_to_ledger($conn, (int)$_SESSION['user_id'], 'customer', (int)($partner_invoice[0] ?? 0));
}
// ?modal=1: only the form, loaded into a popup (Previous Due Entry → Pay); it saves by AJAX.
$payment_modal = ($_GET['modal'] ?? '') === '1';
if(!$payment_modal){
    require_once '../includes/header.php';
    require_once '../includes/navbar.php';
    require_once '../includes/sidebar.php';
}

$user_id = (int)$_SESSION['user_id'];
$stock_due_scope = stock_customer_scope($conn);
ensure_invoice_posting_columns($conn);
ensure_customer_opening_due_tables($conn);
$customer_id = isset($_GET['customer_id']) ? (int)$_GET['customer_id'] : 0;
$invoice_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$mode = $customer_id > 0 ? 'customer' : 'invoice';
// A registered customer's due is company-wide: it can be cleared from any branch.
$customer_due_scope = '';
$due_entries = [];

if($mode === 'customer'){
    $sql = "SELECT
                c.id,
                c.customer_name,
                COALESCE(due_inv.invoice_count,0) + COALESCE(open_due.due_count,0) AS invoice_count,
                GREATEST(
                    COALESCE(inv.total_amount,0) + COALESCE(open_total.total_amount,0) - COALESCE(pay.paid_amount,0),
                    0
                ) AS due_amount
            FROM customers c
            LEFT JOIN (
                SELECT customer_id, SUM(total_amount) AS total_amount
                FROM invoices
                WHERE user_id=? {$customer_due_scope}
                AND accounting_status='posted'
                GROUP BY customer_id
            ) inv
                ON inv.customer_id = c.id
            LEFT JOIN (
                SELECT customer_id, SUM(amount) AS total_amount
                FROM customer_opening_dues
                WHERE user_id=? {$customer_due_scope}
                GROUP BY customer_id
            ) open_total
                ON open_total.customer_id = c.id
            LEFT JOIN (
                SELECT customer_id, SUM(amount) AS paid_amount
                FROM customer_payments
                WHERE user_id=? {$customer_due_scope}
                GROUP BY customer_id
            ) pay
                ON pay.customer_id = c.id
            LEFT JOIN (
                SELECT customer_id, COUNT(id) AS invoice_count
                FROM invoices
                WHERE user_id=? {$customer_due_scope}
                AND accounting_status='posted'
                AND due_amount > 0
                GROUP BY customer_id
            ) due_inv
                ON due_inv.customer_id = c.id
            LEFT JOIN (
                SELECT customer_id, COUNT(id) AS due_count
                FROM customer_opening_dues
                WHERE user_id=? {$customer_due_scope}
                AND due_amount > 0
                GROUP BY customer_id
            ) open_due
                ON open_due.customer_id = c.id
            WHERE c.id=?
            AND c.user_id=?
            HAVING due_amount > 0";

    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param(
        $stmt,
        "iiiiiii",
        $user_id,
        $user_id,
        $user_id,
        $user_id,
        $user_id,
        $customer_id,
        $user_id
    );
    mysqli_stmt_execute($stmt);
    $payment_target = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    if(!$payment_target){
        die("Customer due not found.");
    }

    $reference_label = "Due Entries";
    $reference_value = "All Due Entries (" . (int)$payment_target['invoice_count'] . ")";
    $customer_name = $payment_target['customer_name'];
    $current_due = (float)$payment_target['due_amount'];

    // Open due entries from every branch, oldest first (the order payments are applied in).
    // Two queries (the tables use different collations, so no UNION).
    foreach([
        "SELECT i.invoice_no AS reference_no, i.invoice_date AS entry_date, i.id AS entry_id, i.due_amount,
                COALESCE(NULLIF(b.branch_name, ''), 'Head Office') AS branch_name
         FROM invoices i
         LEFT JOIN branches b ON b.id=i.branch_id
         WHERE i.user_id=? AND i.customer_id=? AND i.accounting_status='posted' AND i.due_amount > 0",
        "SELECT d.due_no AS reference_no, d.entry_date, d.id AS entry_id, d.due_amount,
                COALESCE(NULLIF(b.branch_name, ''), 'Head Office') AS branch_name
         FROM customer_opening_dues d
         LEFT JOIN branches b ON b.id=d.branch_id
         WHERE d.user_id=? AND d.customer_id=? AND d.due_amount > 0",
    ] as $due_sql){
        $stmt = mysqli_prepare($conn, $due_sql);
        mysqli_stmt_bind_param($stmt, "ii", $user_id, $customer_id);
        mysqli_stmt_execute($stmt);
        $due_entries = array_merge($due_entries, mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC));
    }
    usort($due_entries, function($a, $b){
        return [(string)$a['entry_date'], (int)$a['entry_id']] <=> [(string)$b['entry_date'], (int)$b['entry_id']];
    });
}else{
    $sql = "SELECT *
            FROM invoices
            WHERE id=?
            AND user_id=? {$stock_due_scope}
            AND accounting_status='posted'
            AND due_amount > 0";

    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($stmt, "ii", $invoice_id, $user_id);
    mysqli_stmt_execute($stmt);
    $invoice = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    if(!$invoice){
        die("Invoice due not found.");
    }

    $reference_label = "Invoice No";
    $reference_value = $invoice['invoice_no'];
    $customer_name = $invoice['customer_name'];
    $current_due = (float)$invoice['due_amount'];
}

// Money comes in here, so the Cheque Payment wallet is offered.
$GLOBALS['wallet_list_include_cheque'] = true;
$wallets = active_wallets_result($conn, $user_id);

?>

<?php if(!$payment_modal){ ?>
<section class="content pt-3">
<div class="container-fluid">
<div class="card">
<div class="card-header py-2"><h3 class="card-title"><i class="fas fa-hand-holding-usd mr-2"></i>Receive Due Payment</h3></div>
<div class="card-body py-3">
<?php } ?>
<style>
    .due-pay-form .form-group{margin-bottom:.6rem}
    .due-pay-form label{margin-bottom:.2rem}
    .due-pay-entries{max-height:180px;overflow-y:auto}
</style>
<form method="post" action="payment_save.php" class="due-pay-form">

<input type="hidden" name="payment_mode" value="<?= htmlspecialchars($mode); ?>">
<?php $return_to_list = ($_GET['return'] ?? '') === 'invoice_list'; ?>
<?php if($return_to_list){ ?><input type="hidden" name="return_to" value="invoice_list"><?php } ?>
<?php if($payment_modal){ ?><input type="hidden" name="return_to" value="modal"><?php } ?>
<?php if($mode === 'customer'){ ?>
<input type="hidden" name="customer_id" value="<?= (int)$customer_id; ?>">
<?php }else{ ?>
<input type="hidden" name="invoice_id" value="<?= (int)$invoice_id; ?>">
<?php } ?>

<div class="row">
    <div class="col-md-4"><div class="form-group"><label><?= htmlspecialchars($reference_label); ?></label><input type="text" class="form-control" value="<?= htmlspecialchars($reference_value); ?>" readonly></div></div>
    <div class="col-md-5"><div class="form-group"><label>Customer</label><input type="text" class="form-control" value="<?= htmlspecialchars($customer_name); ?>" readonly></div></div>
    <div class="col-md-3"><div class="form-group"><label>Current Due</label><input type="text" class="form-control font-weight-bold text-danger" value="<?= number_format($current_due, 2); ?>" readonly></div></div>
</div>

<?php if($due_entries){ ?>
<div class="form-group">
<label>Due Entries <small class="text-muted">(paid oldest first)</small></label>
<div class="table-responsive due-pay-entries">
<table class="table table-sm table-bordered mb-0">
<thead><tr><th>Reference</th><th>Date</th><th>Branch</th><th class="text-right">Due</th></tr></thead>
<tbody>
<?php foreach($due_entries as $entry){ ?>
<tr>
<td><?= htmlspecialchars($entry['reference_no']); ?></td>
<td><?= htmlspecialchars(app_date($entry['entry_date'])); ?></td>
<td><?= htmlspecialchars($entry['branch_name']); ?></td>
<td class="text-right"><?= number_format((float)$entry['due_amount'], 2); ?></td>
</tr>
<?php } ?>
</tbody>
</table>
</div>
</div>
<?php } ?>

<div class="row">
    <div class="col-md-3"><div class="form-group"><label for="amount">Receive Amount</label>
        <input type="number" step="0.01" min="0.01" name="amount" id="amount" value="<?= htmlspecialchars(number_format($current_due, 2, '.', '')); ?>" max="<?= htmlspecialchars((string)$current_due); ?>" class="form-control" required>
    </div></div>
    <div class="col-md-4"><div class="form-group"><label for="receive_wallet_id">Receive To Wallet</label>
        <select name="receive_wallet_id" id="receive_wallet_id" class="form-control" required>
        <?php while($wallet=mysqli_fetch_assoc($wallets)){ ?>
            <option value="<?= (int)$wallet['id']; ?>" <?= $wallet['is_system']==1 ? 'selected' : ''; ?>><?= htmlspecialchars($wallet['wallet_name']); ?></option>
        <?php } ?>
        <?= multi_wallet_option_html($conn, $user_id); ?>
        </select>
    </div></div>
    <div class="col-md-5"><div class="form-group"><label>Note</label><input type="text" name="note" maxlength="255" class="form-control" placeholder="Optional"></div></div>
    <div class="col-12"><?= multi_wallet_panel_html($conn, $user_id, 'receive_wallet_id', '#amount'); ?></div>
    <?php // Cheque Payment: cheque number, date and bank (shown when that wallet is chosen). ?>
    <div class="col-12"><?= cheque_fields_html($conn, $user_id, 'receive_wallet_id'); ?></div>
</div>

<button type="submit" class="btn btn-success">Save Payment</button>
<button type="submit" name="print_receipt" value="1" class="btn btn-primary"><i class="fas fa-print"></i> Save &amp; Print Receipt</button>
<?php if($payment_modal){ ?><button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button><?php }else{ ?><a href="<?= $return_to_list ? 'invoice_list.php' : 'receive_payment.php' ?>" class="btn btn-secondary">Back</a><?php } ?>

</form>
<?php if(!$payment_modal){ ?>
</div>
</div>
</div>
</section>

</div>

<?php
require_once '../includes/footer.php';
}
?>
