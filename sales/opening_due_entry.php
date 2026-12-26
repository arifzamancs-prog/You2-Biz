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
// A Partner Shop's customer is paid from its Partner Ledger (both sides together), not the popup.
$partner_of_customer = [];
$partner_table = mysqli_query($conn, "SHOW TABLES LIKE 'partner_shops'");
if($partner_table && mysqli_num_rows($partner_table) > 0){
    $partner_rows = mysqli_query($conn, "SELECT id, customer_id FROM partner_shops WHERE user_id={$user_id} AND status='active' AND customer_id > 0");
    while($partner_rows && ($partner_row = mysqli_fetch_assoc($partner_rows))) $partner_of_customer[(int)$partner_row['customer_id']] = (int)$partner_row['id'];
}

?>

<?php // No page title: the sidebar shows which page this is, and the space goes to the form. ?>
<section class="content">
    <div class="container-fluid">

        <?php if(isset($_GET['success'])){ ?>
            <div class="alert alert-success">
                Previous due / advance entry saved successfully.
            </div>
            <?php // The message shows once: a reload does not bring it back. ?>
            <script>if (window.history.replaceState) history.replaceState(null, '', 'opening_due_entry.php' + location.hash);</script>
        <?php } ?>

        <?php if(isset($_GET['paid'])){ ?>
            <div class="alert alert-success">
                Payment received<?= trim((string)$_GET['paid']) !== '' ? ' (Receipt ' . htmlspecialchars((string)$_GET['paid']) . ')' : ''; ?>.
                <?php if(trim((string)$_GET['paid']) !== ''){ ?><a href="print_money_receipt.php?no=<?= urlencode((string)$_GET['paid']); ?>" target="_blank" class="btn btn-sm btn-light ml-2" style="color:#155724;text-decoration:none"><i class="fas fa-print"></i> Print Receipt</a><?php } ?>
            </div>
            <?php // The message shows once: a reload does not bring it back. ?>
            <script>if (window.history.replaceState) history.replaceState(null, '', 'opening_due_entry.php' + location.hash);</script>
        <?php } ?>

        <?php if(!empty($_SESSION['error'])){ ?>
            <div class="alert alert-danger">
                <?= htmlspecialchars($_SESSION['error']); ?>
            </div>
        <?php unset($_SESSION['error']); } ?>

        <div class="row">
            <div class="col-md-5 col-lg-4 col-xl-3">
                <?php // Short form: tighter spacing and a 2-line note. ?>
                <style>.od-form .form-group{margin-bottom:.55rem}.od-form label{margin-bottom:.15rem}#recent-previous-due .opening-due-pay,#recent-previous-due .opening-advance-pay,#recent-previous-due a[title^="Partner Shop"]{min-width:66px}</style>
                <div class="card">
                    <div class="card-header py-2">
                        <h3 class="card-title">Add Previous Entry</h3>
                    </div>
                    <div class="card-body py-2">
                        <form method="post" action="opening_due_save.php" class="od-form">
                            <div class="form-group">
                                <label>Customer</label>
                                <select name="customer_id" class="form-control customer-select" required>
                                    <option value="">Select Customer</option>
                                    <?php while($customer = mysqli_fetch_assoc($customers)){ ?>
                                        <?php $opt_total = round((float)$customer['total_amount'], 2); $opt_paid = round((float)$customer['paid_amount'], 2); $opt_balance = round($opt_total - $opt_paid, 2); ?>
                                        <option value="<?= (int)$customer['id']; ?>" data-total="<?= $opt_total; ?>" data-paid="<?= $opt_paid; ?>" data-due="<?= max($opt_balance, 0) + 0; ?>" data-advance="<?= max(-$opt_balance, 0) + 0; ?>">
                                            <?= htmlspecialchars($customer['customer_name'] . ' (Ph. ' . $customer['phone'] . ')'); ?>
                                        </option>
                                    <?php } ?>
                                </select>
                            </div>

                            <div id="od-customer-summary" class="d-none mb-2">
                                <table class="table table-sm table-bordered mb-0 small text-center">
                                    <thead class="thead-light"><tr><th>Total Due</th><th>Paid</th><th>Due</th><th>Advance</th></tr></thead>
                                    <tbody><tr><td data-k="total"></td><td data-k="paid"></td><td data-k="due" class="text-danger font-weight-bold"></td><td data-k="advance" class="text-success font-weight-bold"></td></tr></tbody>
                                </table>
                            </div>

                            <?php // Due: the customer owes us; Advance: the customer paid over (we owe them). ?>
                            <div class="form-group">
                                <label>Type</label>
                                <select name="entry_type" class="form-control">
                                    <option value="due">Due</option>
                                    <option value="advance">Advance</option>
                                </select>
                            </div>

                            <div class="form-row">
                                <div class="form-group col-12">
                                    <label>Amount</label>
                                    <input type="number" step="0.01" min="0.01" name="amount" class="form-control" required>
                                </div>
                                <div class="form-group col-12">
                                    <label>Entry Date</label>
                                    <input type="date" name="entry_date" value="<?= htmlspecialchars(date('Y-m-d')); ?>" class="form-control" required>
                                </div>
                            </div>

                            <div class="form-group">
                                <label>Notes</label>
                                <textarea
                                    name="notes"
                                    class="form-control"
                                    rows="2"
                                    placeholder="Optional note"></textarea>
                            </div>

                            <button type="submit" class="btn btn-primary">
                                Save Previous Due
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <?php // Beside the form at any zoom: the column shrinks (the table scrolls inside) instead of dropping below. ?>
            <div class="col-md col-lg" style="min-width:0">
                <div class="card">
                    <div class="card-header d-flex align-items-center">
                        <h3 class="card-title">Customer Due/Advance List</h3>
                        <a href="<?= htmlspecialchars(app_path('reports/previous_due_report.php')); ?>" class="btn btn-outline-primary btn-sm ml-auto" title="Every entry">More <i class="fas fa-angle-double-right ml-1"></i></a>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                        <table id="recent-previous-due" class="table table-bordered table-striped mb-0">
                            <thead>
                                <tr>
                                    <?php // Customer narrower; the money columns a little wider. ?>
                                    <th style="width:1%">SL No.</th>
                                    <th style="width:30%">Customer</th>
                                    <th style="width:13%">Total Due</th>
                                    <th style="width:13%">Paid</th>
                                    <th style="width:13%">Due</th>
                                    <th style="width:13%">Advance</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $row_sl = 0; while($row = mysqli_fetch_assoc($customer_dues)){ $row_sl++; $row_balance = round((float)$row['balance'], 2); $row_due = max($row_balance, 0); ?>
                                    <tr>
                                        <td><?= $row_sl; ?></td>
                                        <td>
                                            <strong><?= htmlspecialchars($row['customer_name']); ?></strong><?php if(trim((string)$row['phone']) !== ''){ ?>, <span class="text-muted">Phone: <?= htmlspecialchars($row['phone']); ?></span><?php } ?>
                                        </td>
                                        <td><?= opening_due_amount_text($row['total_amount']); ?></td>
                                        <td><?= opening_due_amount_text($row['paid_amount']); ?></td>
                                        <?php // Due (the customer owes us) and Advance (the customer paid over) in their own columns. ?>
                                        <td><?php if($row_due > 0.009){ ?><strong class="text-danger"><?= opening_due_amount_text($row_due); ?></strong><?php }else{ ?><span class="text-muted">-</span><?php } ?></td>
                                        <td><?php if($row_balance < -0.009){ ?><strong class="text-success" title="Advance: the customer is to get this back"><?= opening_due_amount_text(abs($row_balance)); ?></strong><?php }else{ ?><span class="text-muted">-</span><?php } ?></td>
                                        <td class="text-nowrap"><?php // Pay: all of the customer's due, or part of it, in a popup; Ledger: the customer's ledger. ?><?php $row_partner = $partner_of_customer[(int)$row['customer_id']] ?? 0; if($row_due > 0.009 && $row_partner > 0){ ?><a href="partner_ledger.php?id=<?= $row_partner; ?>" class="btn btn-primary btn-sm" title="Partner Shop: receive from its Partner Ledger">Receive</a><?php }elseif($row_due > 0.009){ ?><a href="payment_entry.php?customer_id=<?= (int)$row['customer_id']; ?>" class="btn btn-primary btn-sm opening-due-pay" data-customer="<?= (int)$row['customer_id']; ?>" title="Receive payment">Receive</a><?php }elseif($row_balance < -0.009){ // Advance: pay it back in cash (Payment Voucher). ?><a href="advance_refund.php?customer_id=<?= (int)$row['customer_id']; ?>&amp;modal=1" class="btn btn-warning btn-sm opening-advance-pay" data-customer="<?= (int)$row['customer_id']; ?>" title="Pay the advance back in cash">Pay</a><?php }elseif((float)$row['total_amount'] > 0){ ?><span class="badge badge-success">Paid</span><?php } ?> <a href="<?= htmlspecialchars(app_path('customers/customer_ledger.php?id=' . (int)$row['customer_id'])); ?>" class="btn btn-success btn-sm" title="Customer ledger">Ledger</a></td>
                                    </tr>
                                <?php } ?>
                                <?php if(mysqli_num_rows($customer_dues) === 0){ ?><tr><td colspan="7" class="text-center text-muted">Nobody has anything due.</td></tr><?php } ?>
                            </tbody>
                        </table>
                        </div>
                    </div>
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

<?php require_once '../includes/footer.php'; ?>

<script>
$(function(){
    // Customer Due list: instant search and Show entries (keeps the order: those with due first).
    // An empty list keeps its message ("Nobody has anything due.") as the list's empty text.
    if ($.fn.DataTable) {
        var dueEmpty = $('#recent-previous-due tbody td[colspan]').closest('tr'), dueEmptyText = $.trim(dueEmpty.text());
        dueEmpty.remove();
        $('#recent-previous-due').DataTable({order: [], pageLength: 10, autoWidth: false, columnDefs: [{targets: -1, orderable: false, searchable: false}], language: dueEmptyText ? {emptyTable: dueEmptyText} : {}});
    }
    $('.customer-select').select2({
        theme: 'bootstrap4',
        width: '100%',
        placeholder: 'Select Customer',
        allowClear: true
    });
    // The picked customer's Total Due, Paid, Due and Advance (0 shows as "-").
    $('.customer-select').on('change', function(){
        var option = $(this).find('option:selected'), box = $('#od-customer-summary');
        if (!this.value) { box.addClass('d-none'); return; }
        var money = function(v){ v = parseFloat(v) || 0; return v > 0.004 ? v.toLocaleString(undefined, {maximumFractionDigits: 2}) : (v < -0.004 ? v.toLocaleString(undefined, {maximumFractionDigits: 2}) : '0'); };
        box.find('[data-k]').each(function(){
            var k = $(this).data('k'), v = parseFloat(option.data(k)) || 0;
            $(this).text((k === 'due' || k === 'advance') && v <= 0.004 ? '-' : money(v));
        });
        box.removeClass('d-none');
    });

    var payModal = $('#opening-due-pay-modal'), payBody = $('#opening-due-pay-body');
    // Pay (advance): the customer's advance paid back in cash; the Payment Voucher opens to print.
    $(document).on('click', '.opening-advance-pay', function(e){
        e.preventDefault();
        $('#opening-due-pay-title').html('<i class="fas fa-money-bill-wave mr-2"></i>Pay Advance Back');
        payBody.html('<div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin mr-2"></i>Loading…</div>');
        payModal.modal('show');
        $.get('advance_refund.php', {customer_id: $(this).data('customer'), modal: 1}).done(function(html){
            payBody.html(html);
        }).fail(function(){
            payBody.html('<div class="alert alert-danger mb-0">Could not open the form. Please try again.</div>');
        });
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
    // Pay: load the payment form into the popup (the link still works without JavaScript).
    $(document).on('click', '.opening-due-pay', function(e){
        e.preventDefault();
        $('#opening-due-pay-title').html('<i class="fas fa-hand-holding-usd mr-2"></i>Receive Due Payment');
        payBody.html('<div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin mr-2"></i>Loading…</div>');
        payModal.modal('show');
        $.get('payment_entry.php', {customer_id: $(this).data('customer'), modal: 1}).done(function(html){
            payBody.html(html);
        }).fail(function(){
            payBody.html('<div class="alert alert-danger mb-0">Could not open the payment form. Please try again.</div>');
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
