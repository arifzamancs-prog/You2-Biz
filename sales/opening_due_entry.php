<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/customer_opening_due_helper.php';
require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

if(is_agent_user()){
    header("Location: invoice_list.php");
    exit;
}

$user_id = (int)$_SESSION['user_id'];
ensure_customer_opening_due_tables($conn);

// Each customer with the same figures as the list (and the Customer Ledger): Total Due
// (invoices + previous due/advance entries), Paid and the balance (Due or Advance). Shown under
// the Customer box when one is picked.
$customers = mysqli_query(
    $conn,
    "SELECT c.id, c.customer_name, c.phone,
            COALESCE(inv.total, 0) + COALESCE(od.total, 0) AS total_amount,
            COALESCE(pay.paid, 0) AS paid_amount
     FROM customers c
     LEFT JOIN (SELECT customer_id, SUM(total_amount) AS total FROM invoices WHERE user_id={$user_id} AND accounting_status='posted' GROUP BY customer_id) inv ON inv.customer_id = c.id
     LEFT JOIN (SELECT customer_id, SUM(amount) AS total FROM customer_opening_dues WHERE user_id={$user_id} GROUP BY customer_id) od ON od.customer_id = c.id
     LEFT JOIN (SELECT customer_id, SUM(amount) AS paid FROM customer_payments WHERE user_id={$user_id} GROUP BY customer_id) pay ON pay.customer_id = c.id
     WHERE c.user_id={$user_id}
     AND c.status='active'
     ORDER BY c.customer_name ASC"
);

// Amounts without decimals (paisa shows only when there is some).
function opening_due_amount_text($value)
{
    $value = round((float)$value, 2);
    return number_format($value, abs($value - round($value)) < 0.005 ? 0 : 2);
}

// One line per customer, the same figures as the Customer Ledger: everything the customer owes
// (invoices + previous due entries, a new entry adds to it), everything paid, and what is still
// due. Only customers with something due (or an advance). Pay takes all of it or part of it.
// Each previous due entry: Reports → Customer Due Report (More).
$customer_dues = mysqli_query(
    $conn,
    "SELECT * FROM (
        SELECT c.id AS customer_id, c.customer_name, c.phone,
               COALESCE(od.entry_count, 0) AS entry_count, od.last_date, od.last_id,
               COALESCE(inv.total, 0) + COALESCE(od.total, 0) AS total_amount,
               COALESCE(pay.paid, 0) AS paid_amount,
               COALESCE(inv.total, 0) + COALESCE(od.total, 0) - COALESCE(pay.paid, 0) AS balance
        FROM customers c
        LEFT JOIN (SELECT customer_id, SUM(total_amount) AS total FROM invoices WHERE user_id={$user_id} AND accounting_status='posted' GROUP BY customer_id) inv ON inv.customer_id = c.id
        LEFT JOIN (SELECT customer_id, SUM(amount) AS total, COUNT(id) AS entry_count, MAX(entry_date) AS last_date, MAX(id) AS last_id FROM customer_opening_dues WHERE user_id={$user_id} GROUP BY customer_id) od ON od.customer_id = c.id
        LEFT JOIN (SELECT customer_id, SUM(amount) AS paid FROM customer_payments WHERE user_id={$user_id} GROUP BY customer_id) pay ON pay.customer_id = c.id
        WHERE c.user_id={$user_id}
     ) t
     WHERE ABS(t.balance) > 0.009
     ORDER BY (t.balance > 0.009) DESC, t.last_id DESC, t.customer_name"
);
?>

<?php
// Laid out like Debit/Credit Voucher: Previous Due (red) and Previous Advance (green) side by side,
// the list below with its totals in the header.
$customer_options = '';
while($customer = mysqli_fetch_assoc($customers)){
    $opt_total = round((float)$customer['total_amount'], 2); $opt_paid = round((float)$customer['paid_amount'], 2); $opt_balance = round($opt_total - $opt_paid, 2);
    $customer_options .= '<option value="' . (int)$customer['id'] . '" data-total="' . $opt_total . '" data-paid="' . $opt_paid . '" data-balance="' . $opt_balance . '">'
        . htmlspecialchars($customer['customer_name'] . (trim((string)$customer['phone']) !== '' ? ' (Ph. ' . $customer['phone'] . ')' : '')) . '</option>';
}
$due_rows = $customer_dues ? mysqli_fetch_all($customer_dues, MYSQLI_ASSOC) : [];
$sum_due = 0.0; $sum_advance = 0.0;
foreach($due_rows as $r){ $b = round((float)$r['balance'], 2); if($b > 0) $sum_due += $b; else $sum_advance += -$b; }
?>
<style>
.od-form .form-group{margin-bottom:.6rem}.od-form label{margin-bottom:.15rem;font-size:.88rem}
.od-form-card{border-top:3px solid #dc3545}.od-form-card.od-adv{border-top-color:#28a745}
.od-form-card .card-header{padding:.55rem 1rem}.od-form-card .card-title{font-size:1.05rem;font-weight:600}
.od-party-sum{font-size:.84rem}
.od-sep{color:#adb5bd;margin:0 .45rem}
#recent-previous-due td,#recent-previous-due th{vertical-align:middle}
#recent-previous-due .opening-due-pay,#recent-previous-due .opening-advance-pay{min-width:66px}
</style>
<section class="content">
    <div class="container-fluid">

        <?php if(isset($_GET['success'])){ ?>
            <div class="alert alert-success"><i class="fas fa-check-circle mr-1"></i>Previous due / advance entry saved successfully.</div>
            <?php // The message shows once: a reload does not bring it back. ?>
            <script>if (window.history.replaceState) history.replaceState(null, '', 'opening_due_entry.php' + location.hash);</script>
        <?php } ?>

        <?php if(isset($_GET['paid'])){ ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle mr-1"></i>Payment received<?= trim((string)$_GET['paid']) !== '' ? ' (Receipt ' . htmlspecialchars((string)$_GET['paid']) . ')' : ''; ?>.
                <?php if(trim((string)$_GET['paid']) !== ''){ ?><a href="print_money_receipt.php?no=<?= urlencode((string)$_GET['paid']); ?>" target="_blank" class="btn btn-sm btn-light ml-2" style="color:#155724;text-decoration:none"><i class="fas fa-print"></i> Print Receipt</a><?php } ?>
            </div>
            <script>if (window.history.replaceState) history.replaceState(null, '', 'opening_due_entry.php' + location.hash);</script>
        <?php } ?>

        <?php if(!empty($_SESSION['error'])){ ?>
            <div class="alert alert-danger"><?= htmlspecialchars($_SESSION['error']); ?></div>
        <?php unset($_SESSION['error']); } ?>

        <div class="d-flex align-items-center flex-wrap mb-2">
            <h4 class="mb-0"><i class="fas fa-user-clock mr-2"></i>Customer Previous Due / Advance</h4>
            <small class="text-muted ml-3">What a customer owed you (Due) or had paid you in advance before. It goes into the customer's ledger.</small>
        </div>

        <div class="row">
            <?php // Left: a previous Due or Advance. Right: Receive / Payment (with its receipt or voucher to print). ?>
            <div class="col-xl-6 d-flex">
                <div class="card od-form-card flex-fill">
                    <div class="card-header"><h3 class="card-title"><i class="fas fa-file-invoice-dollar text-danger mr-2"></i>Previous Due / Advance <small class="text-muted">(from before)</small></h3></div>
                    <div class="card-body od-form">
                        <form method="post" action="opening_due_save.php" autocomplete="off">
                            <div class="row">
                                <div class="col-md-8 form-group">
                                    <label>Customer <span class="text-danger">*</span></label>
                                    <select name="customer_id" class="form-control customer-select" data-sum="#od-sum-entry" required><option value=""></option><?= $customer_options; ?></select>
                                    <div class="od-party-sum mt-1" id="od-sum-entry" style="display:none"></div>
                                </div>
                                <div class="col-md-4 form-group">
                                    <label>Type <span class="text-danger">*</span></label>
                                    <select name="entry_type" id="od-entry-type" class="form-control"><option value="due">Due (the customer owes you)</option><option value="advance">Advance (the customer paid you)</option></select>
                                </div>
                                <div class="col-md-4 form-group">
                                    <label>Amount <span class="text-danger">*</span></label>
                                    <input type="number" step="0.01" min="0.01" name="amount" class="form-control" placeholder="0.00" required>
                                </div>
                                <div class="col-md-4 form-group">
                                    <label>Date <span class="text-danger">*</span></label>
                                    <input type="date" name="entry_date" value="<?= htmlspecialchars(date('Y-m-d')); ?>" class="form-control" required>
                                </div>
                                <div class="col-md-4 form-group">
                                    <label>Note</label>
                                    <input type="text" name="notes" class="form-control" maxlength="500" placeholder="Optional">
                                </div>
                                <div class="col-md-4 offset-md-8 form-group mb-0">
                                    <button type="submit" id="od-entry-save" class="btn btn-danger btn-block"><i class="fas fa-save mr-1"></i>Save Due</button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            <div class="col-xl-6 d-flex">
                <div class="card od-form-card od-adv flex-fill" id="od-pay-card">
                    <div class="card-header"><h3 class="card-title"><i class="fas fa-exchange-alt text-success mr-2"></i>Receive / Payment <small class="text-muted">(money in or out, with a receipt / voucher to print)</small></h3></div>
                    <div class="card-body od-form">
                        <div class="row">
                            <div class="col-md-8 form-group">
                                <label>Customer <span class="text-danger">*</span></label>
                                <select id="od-pay-party" class="form-control customer-select" data-sum="#od-sum-pay"><option value=""></option><?= $customer_options; ?></select>
                                <div class="od-party-sum mt-1" id="od-sum-pay" style="display:none"></div>
                            </div>
                            <div class="col-md-4 form-group">
                                <label>Type <span class="text-danger">*</span></label>
                                <select id="od-pay-type" class="form-control"><option value="receive" title="They pay their due">Receive</option><option value="pay" title="Give their advance back">Pay</option></select>
                            </div>
                        </div>
                        <div id="od-pay-body"><div class="text-muted small">Pick a customer: Receive takes what they owe (Money Receipt), Pay gives their advance back (Payment Voucher).</div></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h3 class="card-title"><i class="fas fa-list mr-2"></i>Customer Due/Advance List
                <span class="od-sep">||</span>Due: <strong class="text-danger"><?= opening_due_amount_text($sum_due); ?></strong>
                <span class="od-sep">||</span>Advance: <strong class="text-success"><?= opening_due_amount_text($sum_advance); ?></strong></h3>
                <div class="card-tools"><a href="<?= htmlspecialchars(app_path('reports/previous_due_report.php')); ?>" class="btn btn-secondary btn-sm" title="Every entry"><i class="fas fa-list-alt mr-1"></i>More</a></div></div>
            <div class="card-body">
                <div class="table-responsive">
                <table id="recent-previous-due" class="table table-bordered table-striped table-sm mb-0">
                    <thead>
                        <tr>
                            <th style="width:1%">SL No.</th>
                            <th style="width:30%">Customer</th>
                            <th style="width:13%" class="text-right">Total Due</th>
                            <th style="width:13%" class="text-right">Paid</th>
                            <th style="width:13%" class="text-right">Due</th>
                            <th style="width:13%" class="text-right">Advance</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php $row_sl = 0; foreach($due_rows as $row){ $row_sl++; $row_balance = round((float)$row['balance'], 2); $row_due = max($row_balance, 0); ?>
                            <tr>
                                <td><?= $row_sl; ?></td>
                                <td><strong><?= htmlspecialchars($row['customer_name']); ?></strong><?php if(trim((string)$row['phone']) !== ''){ ?>, <span class="text-muted">Phone: <?= htmlspecialchars($row['phone']); ?></span><?php } ?></td>
                                <td class="text-right"><?= opening_due_amount_text($row['total_amount']); ?></td>
                                <td class="text-right"><?= opening_due_amount_text($row['paid_amount']); ?></td>
                                <td class="text-right"><?php if($row_due > 0.009){ ?><strong class="text-danger"><?= opening_due_amount_text($row_due); ?></strong><?php }else{ ?><span class="text-muted">-</span><?php } ?></td>
                                <td class="text-right"><?php if($row_balance < -0.009){ ?><strong class="text-success" title="Advance: the customer is to get this back"><?= opening_due_amount_text(abs($row_balance)); ?></strong><?php }else{ ?><span class="text-muted">-</span><?php } ?></td>
                                <td class="text-nowrap"><?php if($row_due > 0.009){ ?><a href="payment_entry.php?customer_id=<?= (int)$row['customer_id']; ?>" class="btn btn-primary btn-sm opening-due-pay" data-customer="<?= (int)$row['customer_id']; ?>" title="Receive payment">Receive</a><?php }elseif($row_balance < -0.009){ // Advance: pay it back in cash (Payment Voucher). ?><a href="advance_refund.php?customer_id=<?= (int)$row['customer_id']; ?>&amp;modal=1" class="btn btn-warning btn-sm opening-advance-pay" data-customer="<?= (int)$row['customer_id']; ?>" title="Pay the advance back in cash">Pay</a><?php } ?> <a href="<?= htmlspecialchars(app_path('customers/customer_ledger.php?id=' . (int)$row['customer_id'])); ?>" class="btn btn-success btn-sm" title="Customer ledger"><i class="fas fa-book mr-1"></i>Ledger</a><?php // Del: the customer's Previous Due / Advance entries (grey when they have none). ?><?php if((int)$row['entry_count'] > 0){ ?> <button type="button" class="btn btn-danger btn-sm od-entry-delete" data-customer="<?= (int)$row['customer_id']; ?>" title="Delete a Previous Due / Advance entry"><i class="fas fa-trash mr-1"></i>Del</button><?php }else{ ?> <span class="d-inline-block" tabindex="0" title="No Previous Due / Advance entry: invoices and payments are deleted from their own pages."><button type="button" class="btn btn-danger btn-sm" disabled style="pointer-events:none"><i class="fas fa-trash mr-1"></i>Del</button></span><?php } ?></td>
                            </tr>
                        <?php } ?>
                        <?php if(!$due_rows){ ?><tr><td colspan="7" class="text-center text-muted">Nobody has anything due.</td></tr><?php } ?>
                    </tbody>
                </table>
                </div>
            </div>
        </div>

    </div>
</section>

<?php // Pay: the Receive Due Payment form opens here in a popup and saves without leaving the page. ?>
<div class="modal fade" id="opening-due-pay-modal" tabindex="-1" role="dialog" aria-labelledby="opening-due-pay-title" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h5 class="modal-title" id="opening-due-pay-title"><i class="fas fa-hand-holding-usd mr-2"></i>Receive Due Payment</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body" id="opening-due-pay-body"></div>
        </div>
    </div>
</div>

<?php // Del: the customer's Previous Due / Advance entries, each deleted here. ?>
<div class="modal fade" id="od-entries-modal" tabindex="-1" role="dialog" aria-labelledby="od-entries-title" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h5 class="modal-title" id="od-entries-title"><i class="fas fa-trash mr-2"></i>Previous Due / Advance</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body" id="od-entries-body"></div>
        </div>
    </div>
</div>

<?php require_once '../includes/footer.php'; ?>

<script>
$(function(){
    // Del: a customer with one entry is asked and it is deleted at once; with several, a popup
    // lists them to delete one by one. A paid or voucher-made entry shows why it cannot go.
    var entModal = $('#od-entries-modal'), entBody = $('#od-entries-body'), entCustomer = 0, entChanged = false;
    var esc = function(v){ return $('<div>').text(v == null ? '' : String(v)).html(); };
    var money = function(v){ return Number(v || 0).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}); };
    var entDelete = function(id, done){
        $.post('opening_due_manage.php', {action: 'delete', id: id}, null, 'json').done(function(res){
            if (res && res.ok) { entChanged = true; done(); return; }
            alert((res && res.message) || 'Could not delete.');
        }).fail(function(){ alert('Could not delete. Please try again.'); });
    };
    var entRender = function(entries){
        if (!entries.length) { entBody.html('<div class="alert alert-light border mb-0">No Previous Due / Advance entry is left.</div>'); return; }
        var html = '<div class="table-responsive"><table class="table table-bordered table-sm mb-0"><thead><tr><th>No.</th><th>Date</th><th>Type</th><th class="text-right">Amount</th><th class="text-right">Paid</th><th>Note</th><th style="width:1%">Action</th></tr></thead><tbody>';
        entries.forEach(function(e){
            var btn = e.delete_block
                ? '<span class="d-inline-block" tabindex="0" title="' + esc(e.delete_block) + '"><button type="button" class="btn btn-sm btn-danger" disabled style="pointer-events:none"><i class="fas fa-trash mr-1"></i>Delete</button></span>'
                : '<button type="button" class="btn btn-sm btn-danger od-ent-del" data-id="' + e.id + '" data-no="' + esc(e.no) + '"><i class="fas fa-trash mr-1"></i>Delete</button>';
            html += '<tr><td class="text-nowrap">' + esc(e.no) + '</td><td class="text-nowrap">' + esc(e.date.split('-').reverse().join('-')) + '</td>'
                + '<td>' + (e.type === 'due' ? '<span class="text-danger font-weight-bold">Due</span>' : '<span class="text-success font-weight-bold">Advance</span>') + '</td>'
                + '<td class="text-right">' + money(e.amount) + '</td><td class="text-right">' + (e.paid > 0.004 ? money(e.paid) : '-') + '</td><td>' + esc(e.notes) + '</td><td class="text-nowrap">' + btn + '</td></tr>';
        });
        entBody.html(html + '</tbody></table></div>');
    };
    var entLoad = function(){
        entBody.html('<div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin mr-2"></i>Loading...</div>');
        $.getJSON('opening_due_manage.php', {customer_id: entCustomer}).done(function(res){
            if (!res || !res.ok) { entBody.html($('<div class="alert alert-danger mb-0">').text((res && res.message) || 'Could not load.')); return; }
            $('#od-entries-title').html('<i class="fas fa-trash mr-2"></i>Previous Due / Advance: ' + esc(res.customer));
            entRender(res.entries || []);
        }).fail(function(){ entBody.html('<div class="alert alert-danger mb-0">Could not load. Please try again.</div>'); });
    };
    $(document).on('click', '.od-entry-delete', function(){
        entCustomer = $(this).data('customer');
        $.getJSON('opening_due_manage.php', {customer_id: entCustomer}).done(function(res){
            var list = (res && res.entries) || [];
            if (list.length === 1) {
                var e = list[0];
                if (e.delete_block) { alert(e.delete_block); return; }
                if (!confirm('Delete ' + (e.type === 'due' ? 'Previous Due' : 'Advance') + ' ' + e.no + ' (' + money(e.amount) + ')?')) return;
                entDelete(e.id, function(){ window.location.href = 'opening_due_entry.php'; });
                return;
            }
            entModal.modal('show'); entLoad();
        }).fail(function(){ alert('Could not load. Please try again.'); });
    });
    entBody.on('click', '.od-ent-del', function(){
        if (!confirm('Delete ' + $(this).data('no') + '?')) return;
        entDelete($(this).data('id'), entLoad);
    });
    // Closed after a delete: the list and its totals are shown again.
    entModal.on('hidden.bs.modal', function(){ if (entChanged) window.location.href = 'opening_due_entry.php'; });
});
</script>

<script>
$(function(){
    // Customer Due list: instant search and Show entries (keeps the order: those with due first).
    // An empty list keeps its message ("Nobody has anything due.") as the list's empty text.
    if ($.fn.DataTable) {
        var dueEmpty = $('#recent-previous-due tbody td[colspan]').closest('tr'), dueEmptyText = $.trim(dueEmpty.text());
        dueEmpty.remove();
        $('#recent-previous-due').DataTable({order: [], pageLength: 10, autoWidth: false, columnDefs: [{targets: -1, orderable: false, searchable: false}], language: dueEmptyText ? {emptyTable: dueEmptyText} : {}});
    }
    $('.customer-select').select2({theme: 'bootstrap4', width: '100%', placeholder: 'Select Customer', allowClear: true});
    // The picked customer's figures under the box, like Debit/Credit Voucher's Main ledger line.
    var odMoney = function(v){ return (Math.abs(parseFloat(v) || 0)).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}); };
    $('.customer-select').on('change', function(){
        var option = $(this).find('option:selected'), box = $($(this).data('sum'));
        if (!this.value) { box.hide().empty(); return; }
        var balance = parseFloat(option.data('balance')) || 0, state;
        if (balance > 0.004) state = '<span class="text-danger font-weight-bold">Due: ' + odMoney(balance) + '</span>';
        else if (balance < -0.004) state = '<span class="text-success font-weight-bold">Advance: ' + odMoney(balance) + '</span>';
        else state = '<span class="text-muted font-weight-bold">Settled (0.00)</span>';
        box.html('<span class="text-muted">Total Due: ' + odMoney(option.data('total')) + ' · Paid: ' + odMoney(option.data('paid')) + ' · </span>' + state).show();
    });

    var payModal = $('#opening-due-pay-modal'), payBody = $('#opening-due-pay-body, #od-pay-body');
    // Receive / Payment card: the party and Receive or Pay load the same form the popup used
    // (with its Print), right in the card.
    var payParty = $('#od-pay-party'), payType = $('#od-pay-type'), payPane = $('#od-pay-body'), payHint = payPane.html();
    var payUrls = {receive: 'payment_entry.php', pay: 'advance_refund.php'};
    function loadPay(){
        var id = payParty.val(), type = payType.val();
        if (!id) { payPane.html(payHint); return; }
        var balance = parseFloat(payParty.find('option:selected').data('balance')) || 0;
        var nothing = type === 'receive' ? (balance > 0.004 ? '' : 'Nothing is due from this customer.') : (balance < -0.004 ? '' : 'This customer has no advance to pay back.');
        if (nothing) { payPane.html($('<div class="alert alert-light border mb-0">').text(nothing)); return; }
        payPane.html('<div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin mr-2"></i>Loading…</div>');
        var data = {modal: 1}; data['customer_id'] = id;
        $.get(payUrls[type], data).done(function(html){ payPane.html(html); }).fail(function(){
            payPane.html('<div class="alert alert-danger mb-0">Could not open the form. Please try again.</div>');
        });
    }
    payParty.on('change', function(){
        var balance = parseFloat($(this).find('option:selected').data('balance')) || 0;
        payType.val(balance < -0.004 ? 'pay' : 'receive');
        loadPay();
    });
    payType.on('change', loadPay);
    // The form's Close (made for the popup): the card goes back to empty.
    payPane.on('click', '[data-dismiss="modal"]', function(e){ e.preventDefault(); payParty.val('').trigger('change'); });
    // Previous Due / Advance: the Save button follows the Type.
    $('#od-entry-type').on('change', function(){
        var due = this.value === 'due';
        $('#od-entry-save').toggleClass('btn-danger', due).toggleClass('btn-success', !due).html('<i class="fas fa-save mr-1"></i>' + (due ? 'Save Due' : 'Save Advance'));
    });
    // The list's Receive / Pay: the party is picked in the card (its form opens there).
    $(document).on('click', '.opening-due-pay, .opening-advance-pay', function(e){
        e.preventDefault();
        payParty.val(String($(this).data('customer'))).trigger('change');
        $('html, body').animate({scrollTop: $('#od-pay-card').offset().top - 70}, 200);
    });
    payBody.on('submit', 'form.advance-refund-form', function(e){
        e.preventDefault();
        var form = $(this), button = form.find('button[type="submit"]').prop('disabled', true);
        var printWindow = window.open('about:blank', '_blank');
        $.post('advance_refund.php', form.serialize(), null, 'json').done(function(res){
            if (res && res.ok) {
                if (printWindow) printWindow.location = res.print_url; else window.open(res.print_url, '_blank');
                location.reload();
            } else {
                if (printWindow) printWindow.close();
                form.find('.alert').remove();
                form.prepend('<div class="alert alert-danger py-2">' + $('<div>').text(res && res.message ? res.message : 'Could not save.').html() + '</div>');
                button.prop('disabled', false);
            }
        }).fail(function(){
            if (printWindow) printWindow.close();
            form.prepend('<div class="alert alert-danger py-2">Could not save. Please try again.</div>');
            button.prop('disabled', false);
        });
    });
    // Save Payment / Save & Print Receipt: sent by AJAX; the page then shows the new Paid / Due.
    payBody.on('submit', 'form.due-pay-form', function(e){
        e.preventDefault();
        var form = $(this), clicked = form.data('clicked'), data = form.serializeArray();
        if(clicked && clicked.name){ data.push({name: clicked.name, value: clicked.value}); }
        var printWindow = clicked && clicked.name === 'print_receipt' ? window.open('about:blank', '_blank') : null;
        form.find('button[type=submit]').prop('disabled', true);
        form.find('.due-pay-error').remove();
        $.post(form.attr('action'), $.param(data), null, 'json').done(function(res){
            if(res && res.ok){
                if(printWindow){ if(res.print_url){ printWindow.location.href = res.print_url; } else { printWindow.close(); } }
                payModal.modal('hide');
                window.location.href = 'opening_due_entry.php?paid=' + encodeURIComponent(res.receipt_no || '');
                return;
            }
            if(printWindow){ printWindow.close(); }
            form.prepend($('<div class="alert alert-danger due-pay-error">').text((res && res.message) || 'Could not save the payment.'));
            form.find('button[type=submit]').prop('disabled', false);
        }).fail(function(){
            if(printWindow){ printWindow.close(); }
            form.prepend($('<div class="alert alert-danger due-pay-error">').text('Could not save the payment. Please try again.'));
            form.find('button[type=submit]').prop('disabled', false);
        });
    });
    // Which submit button was pressed (Save Payment or Save & Print Receipt).
    payBody.on('click', 'form.due-pay-form button[type=submit]', function(){ $(this).closest('form').data('clicked', this); });
});
</script>
