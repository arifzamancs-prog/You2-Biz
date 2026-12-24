<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/invoice_posting_helper.php';
require_once '../includes/sales_return_helper.php';

$cid = (int)$_SESSION['user_id'];

if(is_agent_user() || !sales_return_enabled($conn, $cid)){
    header('Location: invoice_list.php');
    exit;
}

sales_return_schema($conn);
$invoice_id = (int)($_GET['invoice_id'] ?? 0);
// Several invoices of one customer returned at once (?invoice_ids=12,15,…): the first is the main one.
$multi_ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_GET['invoice_ids'] ?? ''))))));
if($multi_ids) $invoice_id = $multi_ids[0];
// Edit (Sales Return list → Edit): the form opens with the return's quantities and settlement.
$edit_id = (int)($_GET['edit'] ?? 0);
$edit_return = $edit_id > 0 ? sales_return_get($conn, $cid, $edit_id) : null;
if($edit_id > 0){
    if(!$edit_return){
        header('Location: sales_return.php');
        exit;
    }
    $invoice_id = (int)$edit_return['invoice_id'];
    // A return of several invoices opens with all of them.
    $edit_invoice_ids = sales_return_invoice_ids($conn, $edit_id);
    if(count(array_unique(array_merge([$invoice_id], $edit_invoice_ids))) > 1) $multi_ids = array_values(array_unique(array_merge([$invoice_id], $edit_invoice_ids)));
}
try{
    // Edit: where the return was taken; new: where the user works now (any branch's invoice).
    $branch = $edit_return ? (int)$edit_return['branch_id'] : sales_return_branch($conn, $cid, $invoice_id);
}catch(RuntimeException $e){
    $_SESSION['sales_return_error'] = $e->getMessage();
    header('Location: sales_return.php');
    exit;
}
$GLOBALS['stock_wallet_branch_id'] = $branch;
$return_branch_id = (int)$branch; // kept: the navbar reuses $branch

$invoice = sales_return_fetch_invoice($conn, $cid, $invoice_id);
$block_reason = sales_return_block_reason($invoice);
if($block_reason === '' && $edit_return) $block_reason = sales_return_edit_block_reason($conn, $cid, $edit_return);
$lines = $invoice && $block_reason === '' ? sales_return_lines($conn, $invoice, $edit_id) : [];
$edit_qty = [];
$edit_condition = [];
if($edit_return){
    foreach(sales_refund_query($conn, 'SELECT invoice_item_id, quantity, item_condition FROM sales_refund_items WHERE refund_id=?', 'i', [$edit_id])->get_result()->fetch_all(MYSQLI_ASSOC) as $edit_item){
        $edit_qty[(int)$edit_item['invoice_item_id']] = ($edit_qty[(int)$edit_item['invoice_item_id']] ?? 0) + (int)$edit_item['quantity'];
        $edit_condition[(int)$edit_item['invoice_item_id']] = (string)$edit_item['item_condition'];
    }
}

if($block_reason === '' && array_sum(array_column($lines, 'returnable_qty')) <= 0){
    $block_reason = 'Everything on this invoice has already been returned.';
}

$customer_id = (int)($invoice['customer_id'] ?? 0);

// The other invoices added to this return (same registered customer, not editing).
$extra_blocks = [];
$extra_notes = [];
if($customer_id > 0 && $block_reason === '' && count($multi_ids) > 1){
    foreach(array_slice($multi_ids, 1) as $extra_id){
        $extra_invoice = sales_return_fetch_invoice($conn, $cid, $extra_id);
        if(!$extra_invoice || (int)$extra_invoice['customer_id'] !== $customer_id){ $extra_notes[] = 'An invoice of another customer was left out.'; continue; }
        if(($extra_reason = sales_return_block_reason($extra_invoice)) !== ''){ $extra_notes[] = $extra_invoice['invoice_no'] . ': ' . $extra_reason; continue; }
        if(!$edit_return && sales_return_branch($conn, $cid, $extra_id) !== (int)$branch){ $extra_notes[] = $extra_invoice['invoice_no'] . ': returned at another branch, take it separately.'; continue; }
        $extra_lines = sales_return_lines($conn, $extra_invoice, $edit_id);
        if(array_sum(array_column($extra_lines, 'returnable_qty')) <= 0){ $extra_notes[] = $extra_invoice['invoice_no'] . ': everything has already been returned.'; continue; }
        $extra_blocks[] = ['invoice' => $extra_invoice, 'lines' => $extra_lines];
    }
}
$multi_mode = (bool)$extra_blocks;
$return_ids_now = array_merge([(int)$invoice_id], array_map(fn($b) => (int)$b['invoice']['id'], $extra_blocks));
// Invoices of this customer that can be added (newest first).
$addable_invoices = [];
if(!$edit_return && $customer_id > 0 && $block_reason === ''){
    $addable_invoices = sales_refund_query(
        $conn,
        "SELECT id, invoice_no, invoice_date, total_amount FROM invoices
         WHERE user_id=? AND customer_id=? AND accounting_status='posted' AND total_amount > 0
         AND COALESCE(created_by_type,'') <> 'sales_refund' AND id NOT IN (" . implode(',', $return_ids_now) . ")
         ORDER BY invoice_date DESC, id DESC LIMIT 100",
        'ii',
        [$cid, $customer_id]
    )->get_result()->fetch_all(MYSQLI_ASSOC);
}
$customer_due = sales_return_customer_due($conn, $cid, $branch, $customer_id);
// Edit: the due this return took off is owed again once it is undone.
if($edit_return) $customer_due = round($customer_due + (float)$edit_return['due_adjusted'], 2);
$wallet_rows = sales_refund_query($conn, "SELECT id, wallet_name, balance FROM wallets WHERE user_id=? AND branch_id=? AND status='active' AND is_system<>2 ORDER BY is_system DESC, wallet_name", 'ii', [$cid, $branch])->get_result()->fetch_all(MYSQLI_ASSOC);
$default_wallet_id = $edit_return && (int)$edit_return['wallet_id'] > 0 ? (int)$edit_return['wallet_id'] : (int)($invoice['receive_wallet_id'] ?? 0);
$error = $_SESSION['sales_return_error'] ?? '';
unset($_SESSION['sales_return_error']);

function sales_return_h($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

?>

<div class="card">

<div class="card-header d-flex align-items-center">
    <h3 class="card-title mb-0"><?= $edit_return ? 'Edit Sales Return ' . sales_return_h($edit_return['credit_no']) : 'Sales Return'; ?></h3>
    <div class="ml-auto">
        <a href="sales_return.php" class="btn btn-secondary btn-sm">Back</a>
    </div>
</div>

<div class="card-body">

<?php if($error !== ''){ ?>
    <div class="alert alert-danger"><?= sales_return_h($error); ?></div>
<?php } ?>

<?php if(!$invoice){ ?>

    <div class="alert alert-danger">Invoice Not Found</div>

<?php }else{ ?>

<div class="row">
    <div class="col-md-6">
        <table class="table table-bordered table-sm">
            <tr><th style="width:40%">Invoice No</th><td><?= sales_return_h($invoice['invoice_no']); ?></td></tr>
            <tr><th>Date</th><td><?= sales_return_h(app_date($invoice['invoice_date'])); ?></td></tr>
            <tr><th>Customer</th><td><?= sales_return_h($invoice['customer_name']); ?><?= !empty($invoice['customer_code']) ? ' (ID: ' . sales_return_h($invoice['customer_code']) . ')' : ''; ?></td></tr>
            <?php if((int)$invoice['branch_id'] !== $return_branch_id){ $branch_names = sales_refund_query($conn, 'SELECT id, branch_name, is_head_office FROM branches WHERE user_id=? AND id IN (?,?)', 'iii', [$cid, (int)$invoice['branch_id'], $return_branch_id])->get_result()->fetch_all(MYSQLI_ASSOC); $branch_name = []; foreach($branch_names as $b){ $branch_name[(int)$b['id']] = $b['is_head_office'] ? 'Head Office' : $b['branch_name']; } ?>
            <tr><th>Branch</th><td>Sold at <strong><?= sales_return_h($branch_name[(int)$invoice['branch_id']] ?? '-'); ?></strong>, returned at <strong><?= sales_return_h($branch_name[$return_branch_id] ?? '-'); ?></strong> (stock and cash refund here)</td></tr>
            <?php } ?>
        </table>
    </div>
    <div class="col-md-6">
        <table class="table table-bordered table-sm">
            <tr><th style="width:40%">Total</th><td><?= number_format((float)$invoice['total_amount'], 2); ?></td></tr>
            <tr><th>Paid</th><td><?= number_format((float)$invoice['paid_amount'], 2); ?></td></tr>
            <?php if($customer_due > 0.009){ ?>
            <tr><th>Customer Due</th><td><?= number_format($customer_due, 2); ?></td></tr>
            <?php } ?>
        </table>
    </div>
</div>

<?php foreach($extra_notes as $extra_note){ ?><div class="alert alert-warning py-2"><?= sales_return_h($extra_note); ?></div><?php } ?>
<?php if($addable_invoices){ // Return from more invoices of this customer at the same time. ?>
<div class="form-inline mb-3" style="gap:.5rem">
    <label class="mb-0 font-weight-bold" for="addReturnInvoice">Return from another invoice of this customer:</label>
    <select id="addReturnInvoice" class="form-control form-control-sm" style="min-width:280px">
        <option value="">Select invoice</option>
        <?php foreach($addable_invoices as $addable){ ?><option value="<?= (int)$addable['id']; ?>"><?= sales_return_h($addable['invoice_no'] . ' · ' . app_date($addable['invoice_date']) . ' · ' . number_format((float)$addable['total_amount'], 2)); ?></option><?php } ?>
    </select>
    <button type="button" class="btn btn-sm btn-outline-primary" id="addReturnInvoiceBtn"><i class="fas fa-plus mr-1"></i>Add</button>
</div>
<script>
document.getElementById('addReturnInvoiceBtn').addEventListener('click', function(){
    var id = document.getElementById('addReturnInvoice').value;
    if(!id){ return; }
    window.location.href = 'sales_return_create.php?invoice_ids=' + <?= json_encode(implode(',', $return_ids_now)); ?> + ',' + id;
});
</script>
<?php } ?>

<?php if($block_reason !== ''){ ?>

    <div class="alert alert-warning"><?= sales_return_h($block_reason); ?></div>

<?php }else{ ?>

<form method="post" action="<?= $multi_mode ? 'sales_return_save_multi.php' : 'sales_return_save.php'; ?>" id="salesReturnForm">

<input type="hidden" name="invoice_id" value="<?= (int)$invoice['id']; ?>">
<input type="hidden" name="edit_id" value="<?= (int)$edit_id; ?>">
<?php if($multi_mode){ ?><input type="hidden" name="invoice_ids" value="<?= sales_return_h(implode(',', $return_ids_now)); ?>"><?php } ?>

<?php
// One table per invoice (several invoices: each with its own heading); the field names carry the
// invoice when several are returned together: return_qty[invoice][item].
$return_blocks = array_merge([['invoice' => $invoice, 'lines' => $lines]], $extra_blocks);
foreach($return_blocks as $block_index => $block){
    $block_invoice = $block['invoice'];
    $name_prefix = $multi_mode ? '[' . (int)$block_invoice['id'] . ']' : '';
?>
<?php if($multi_mode){ ?>
<div class="d-flex align-items-center mt-2 mb-1" style="gap:.5rem">
    <strong>Invoice <?= sales_return_h($block_invoice['invoice_no']); ?></strong>
    <span class="text-muted small"><?= sales_return_h(app_date($block_invoice['invoice_date'])); ?> · Total <?= number_format((float)$block_invoice['total_amount'], 2); ?> · Paid <?= number_format((float)$block_invoice['paid_amount'], 2); ?></span>
    <?php if($block_index > 0 && !$edit_return){ ?><a class="btn btn-xs btn-outline-danger ml-auto" href="sales_return_create.php?invoice_ids=<?= sales_return_h(implode(',', array_diff($return_ids_now, [(int)$block_invoice['id']]))); ?>" title="Leave this invoice out">&times; Remove</a><?php } ?>
</div>
<?php } ?>
<div class="table-responsive">
<table class="table table-bordered">
    <thead>
    <tr>
        <th>Product</th>
        <th class="text-right" style="width:80px">Sold</th>
        <th class="text-right" style="width:100px">Returned</th>
        <th class="text-right" style="width:120px">Refund / Unit</th>
        <th style="width:120px">Return Qty</th>
        <th style="width:170px">Condition</th>
        <th class="text-right" style="width:130px">Total</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach($block['lines'] as $line){ ?>
        <tr class="return-line" data-price="<?= sales_return_h(number_format($line['refund_unit_price'], 2, '.', '')); ?>">
            <td><?= sales_return_h(sales_return_line_label($line)); ?><?php if(trim((string)($line['serial_no'] ?? '')) !== ''){ ?><div class="small text-muted"><i class="fas fa-barcode mr-1"></i>Serial / IMEI: <?= sales_return_h($line['serial_no']); ?></div><?php } ?></td>
            <td class="text-right"><?= (int)$line['sold_qty']; ?></td>
            <td class="text-right"><?= (int)$line['returned_qty']; ?></td>
            <td class="text-right"><?= number_format($line['refund_unit_price'], 2); ?></td>
            <td>
                <input type="number" name="return_qty<?= $name_prefix; ?>[<?= (int)$line['id']; ?>]" class="form-control return-qty"
                       min="0" max="<?= (int)$line['returnable_qty']; ?>" step="1" value="<?= (int)($edit_qty[(int)$line['id']] ?? 0); ?>"
                       <?= (int)$line['returnable_qty'] <= 0 ? 'readonly' : ''; ?>>
                <small class="text-muted">Max <?= (int)$line['returnable_qty']; ?></small>
            </td>
            <td>
                <select name="item_condition<?= $name_prefix; ?>[<?= (int)$line['id']; ?>]" class="form-control">
                    <option value="restock">Back to stock</option>
                    <option value="damaged" <?= ($edit_condition[(int)$line['id']] ?? '') === 'damaged' ? 'selected' : ''; ?>>Damaged</option>
                </select>
            </td>
            <td class="text-right line-total">0.00</td>
        </tr>
    <?php } ?>
    </tbody>
    <?php if(!$multi_mode){ ?>
    <tfoot>
    <tr>
        <th colspan="6" class="text-right">Return Total</th>
        <th class="text-right" id="returnTotal">0.00</th>
    </tr>
    </tfoot>
    <?php } ?>
</table>
</div>
<?php } ?>
<?php if($multi_mode){ ?>
<div class="d-flex justify-content-end align-items-center border rounded px-3 py-2 bg-light" style="gap:1rem"><strong>Return Total (<?= count($return_blocks); ?> invoices)</strong><strong id="returnTotal" style="min-width:110px;text-align:right">0.00</strong></div>
<?php } ?>

<h5 class="mt-3">Settle the return</h5>
<?php $edit_exchange = $edit_return ? round((float)$edit_return['exchange_amount'], 2) : 0.0; ?>
<?php if($edit_exchange > 0.009){ // Exchange return: the part spent on the new invoice stays. ?>
<div class="alert alert-info py-2">Used in Exchange (fixed): <strong><?= number_format($edit_exchange, 2); ?></strong>. The return total must be at least this; the rest is settled below.</div>
<?php } ?>

<div class="row">
    <div class="col-md-4">
        <div class="form-group">
            <label>Cash Refund</label>
            <input type="number" name="cash_refund" id="cashRefund" class="form-control settle" min="0" step="0.01" value="<?= $edit_return ? sales_return_h(number_format((float)$edit_return['amount'], 2, '.', '')) : '0'; ?>">
            <select name="refund_wallet_id" id="refundWallet" class="form-control mt-2">
                <?php foreach($wallet_rows as $wallet){ ?>
                    <option value="<?= (int)$wallet['id']; ?>" <?= (int)$wallet['id'] === $default_wallet_id ? 'selected' : ''; ?>>
                        <?= sales_return_h($wallet['wallet_name']); ?> (<?= number_format((float)$wallet['balance'], 2); ?>)
                    </option>
                <?php } ?>
            </select>
            <small class="text-muted">Paid back from this wallet.</small>
        </div>
    </div>
    <?php if($customer_id > 0){ ?>
    <?php if($customer_due > 0.009){ ?>
    <div class="col-md-4">
        <div class="form-group">
            <label>Deduct from Due</label>
            <input type="number" name="due_adjusted" id="dueAdjusted" class="form-control settle" min="0" max="<?= sales_return_h(number_format($customer_due, 2, '.', '')); ?>" step="0.01" value="<?= $edit_return ? sales_return_h(number_format((float)$edit_return['due_adjusted'], 2, '.', '')) : '0'; ?>">
            <small class="text-muted">Customer due: <?= number_format($customer_due, 2); ?></small>
        </div>
    </div>
    <?php } ?>
    <div class="col-md-4">
        <div class="form-group">
            <label>Keep as Advance</label>
            <input type="number" name="advance_amount" id="advanceAmount" class="form-control settle" min="0" step="0.01" value="<?= $edit_return ? sales_return_h(number_format((float)$edit_return['advance_amount'], 2, '.', '')) : '0'; ?>">
            <small class="text-muted">Used against the customer's next purchase.</small>
        </div>
    </div>
    <?php } ?>
</div>

<div class="alert alert-secondary" id="settleStatus">Enter the quantities to return.</div>

<div class="form-group">
    <label>Note / Reason</label>
    <textarea name="note" class="form-control" rows="2" maxlength="1000"><?= $edit_return ? sales_return_h($edit_return['reason']) : ''; ?></textarea>
</div>

<button type="submit" class="btn btn-primary" id="saveReturn">
    <i class="fas fa-undo"></i> <?= $edit_return ? 'Update Return &amp; Print' : 'Save Return &amp; Print'; ?>
</button>

</form>

<?php } ?>

<?php } ?>

</div>

</div>

<script>
(function(){
    var form = document.getElementById("salesReturnForm");
    if(!form){ return; }
    var hasCustomer = <?= $customer_id > 0 ? 'true' : 'false'; ?>;
    var customerDue = <?= json_encode(round($customer_due, 2)); ?>;
    var cash = document.getElementById("cashRefund");
    var due = document.getElementById("dueAdjusted");
    var advance = document.getElementById("advanceAmount");
    var status = document.getElementById("settleStatus");
    // Edit: the saved split shows first; a quantity change splits the new total again (Cash follows).
    var touched = false;
    var exchangePart = <?= json_encode($edit_return ? round((float)$edit_return['exchange_amount'], 2) : 0); ?>;
    function num(el){ return el ? (parseFloat(el.value) || 0) : 0; }
    function money(v){ return (Math.round(v * 100) / 100).toFixed(2); }
    function total(){
        var sum = 0;
        form.querySelectorAll(".return-line").forEach(function(row){
            var input = row.querySelector(".return-qty");
            var max = parseInt(input.getAttribute("max"), 10) || 0;
            var qty = Math.max(0, Math.min(max, parseInt(input.value, 10) || 0));
            var line = qty * parseFloat(row.getAttribute("data-price"));
            row.querySelector(".line-total").textContent = money(line);
            sum += line;
        });
        return Math.round(sum * 100) / 100;
    }
    function check(){
        var t = total();
        document.getElementById("returnTotal").textContent = money(t);
        var settled = Math.round((num(cash) + num(due) + num(advance) + exchangePart) * 100) / 100;
        var dueOk = !due || num(due) <= customerDue + 0.001;
        var advanceOk = !advance || num(advance) <= 0 || num(due) >= customerDue - 0.001;
        var exchangeOk = t + 0.009 >= exchangePart;
        var ok = t > 0 && exchangeOk && Math.abs(settled - t) < 0.01 && dueOk && advanceOk;
        // Fully settled: no box (it is not a saved message); otherwise what is still missing.
        status.className = "alert " + (ok ? "alert-success d-none" : (t > 0 ? "alert-warning" : "alert-secondary"));
        status.textContent = t <= 0 ? "Enter the quantities to return." :
            !exchangeOk ? "The return total cannot be less than " + money(exchangePart) + " used in the exchange." :
            (!dueOk ? "The due to deduct is more than the customer owes." :
            (!advanceOk ? "Deduct the customer's full due before keeping an advance." :
            (ok ? "Return " + money(t) + " is fully settled." : "Cash + Due + Advance" + (exchangePart > 0 ? " + Exchange" : "") + " must equal " + money(t) + " (now " + money(settled) + ").")));
        return ok;
    }
    function autoSplit(){
        if(touched){ return; }
        var t = Math.max(total() - exchangePart, 0); // what is left after the exchange part
        var d = hasCustomer && due ? Math.min(t, customerDue) : 0;
        if(due){ due.value = money(d); }
        if(advance){ advance.value = "0.00"; }
        cash.value = money(t - d);
    }
    form.querySelectorAll(".return-qty").forEach(function(input){
        input.addEventListener("input", function(){ autoSplit(); check(); });
    });
    form.querySelectorAll(".settle").forEach(function(input){
        input.addEventListener("input", function(){ touched = true; check(); });
    });
    form.addEventListener("submit", function(e){
        if(!check()){ e.preventDefault(); alert(status.textContent); return; }
        document.getElementById("saveReturn").disabled = true;
    });
    check();
})();
</script>

<?php require_once '../includes/footer.php'; ?>
