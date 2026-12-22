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

$customers = mysqli_query(
    $conn,
    "SELECT id, customer_name, phone
     FROM customers
     WHERE user_id={$user_id}
     AND status='active'
     ORDER BY customer_name ASC"
);

// Amounts without decimals (paisa shows only when there is some).
function opening_due_amount_text($value)
{
    $value = round((float)$value, 2);
    return number_format($value, abs($value - round($value)) < 0.005 ? 0 : 2);
}

$recent_entries = mysqli_query(
    $conn,
    "SELECT od.id, od.customer_id, od.due_no, od.entry_date, od.amount, od.paid_amount, od.due_amount,
            c.customer_name, c.phone
     FROM customer_opening_dues od
     INNER JOIN customers c
        ON c.id = od.customer_id
        AND c.user_id = od.user_id
     WHERE od.user_id={$user_id}" . stock_customer_scope($conn, 'od') . "
     ORDER BY od.id DESC
     LIMIT 7"
); // The last 7 here; the full history is Reports → Previous Due Report (More).

?>

<?php // No page title: the sidebar shows which page this is, and the space goes to the form. ?>
<section class="content">
    <div class="container-fluid">

        <?php if(isset($_GET['success'])){ ?>
            <div class="alert alert-success">
                Previous due entry saved successfully.
            </div>
        <?php } ?>

        <?php if(isset($_GET['paid'])){ ?>
            <div class="alert alert-success">
                Payment received<?= trim((string)$_GET['paid']) !== '' ? ' (Receipt ' . htmlspecialchars((string)$_GET['paid']) . ')' : ''; ?>.
                <?php if(trim((string)$_GET['paid']) !== ''){ ?><a href="print_money_receipt.php?no=<?= urlencode((string)$_GET['paid']); ?>" target="_blank" class="btn btn-sm btn-light ml-2"><i class="fas fa-print"></i> Print Receipt</a><?php } ?>
            </div>
        <?php } ?>

        <?php if(!empty($_SESSION['error'])){ ?>
            <div class="alert alert-danger">
                <?= htmlspecialchars($_SESSION['error']); ?>
            </div>
        <?php unset($_SESSION['error']); } ?>

        <div class="row">
            <div class="col-lg-3">
                <div class="card">
                    <div class="card-header">
                        <h3 class="card-title">Add Previous Due</h3>
                    </div>
                    <div class="card-body">
                        <form method="post" action="opening_due_save.php">
                            <div class="form-group">
                                <label>Customer</label>
                                <select name="customer_id" class="form-control customer-select" required>
                                    <option value="">Select Customer</option>
                                    <?php while($customer = mysqli_fetch_assoc($customers)){ ?>
                                        <option value="<?= (int)$customer['id']; ?>">
                                            <?= htmlspecialchars($customer['customer_name'] . ' (Ph. ' . $customer['phone'] . ')'); ?>
                                        </option>
                                    <?php } ?>
                                </select>
                            </div>

                            <div class="form-group">
                                <label>Due Amount <small class="text-muted font-weight-normal">(negative = advance: the customer is to get money back)</small></label>
                                <input
                                    type="number"
                                    step="0.01"
                                    name="amount"
                                    class="form-control"
                                    required>
                            </div>

                            <div class="form-group">
                                <label>Entry Date</label>
                                <input
                                    type="date"
                                    name="entry_date"
                                    value="<?= htmlspecialchars(date('Y-m-d')); ?>"
                                    class="form-control"
                                    required>
                            </div>

                            <div class="form-group">
                                <label>Notes</label>
                                <textarea
                                    name="notes"
                                    class="form-control"
                                    rows="3"
                                    placeholder="Optional note"></textarea>
                            </div>

                            <button type="submit" class="btn btn-primary">
                                Save Previous Due
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-lg-auto" style="max-width:100%">
                <div class="card">
                    <div class="card-header d-flex align-items-center">
                        <h3 class="card-title">Recent Previous Due Entries</h3>
                        <a href="<?= htmlspecialchars(app_path('reports/previous_due_report.php')); ?>" class="btn btn-outline-primary btn-sm ml-auto" title="Full history">More <i class="fas fa-angle-double-right ml-1"></i></a>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                        <table id="recent-previous-due" class="table table-bordered table-striped mb-0 text-nowrap">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Reference</th>
                                    <th style="min-width:200px">Customer</th>
                                    <th style="min-width:100px">Total</th>
                                    <th style="min-width:100px">Paid</th>
                                    <th style="min-width:100px">Due</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php while($row = mysqli_fetch_assoc($recent_entries)){ ?>
                                    <tr>
                                        <td><?= app_date($row['entry_date']); ?></td>
                                        <td><a href="print_opening_due.php?id=<?= (int)$row['id']; ?>" target="_blank" title="Print"><?= htmlspecialchars($row['due_no']); ?></a></td>
                                        <td>
                                            <?= htmlspecialchars($row['customer_name']); ?>
                                            <br>
                                            <small class="text-muted"><?= htmlspecialchars($row['phone']); ?></small>
                                        </td>
                                        <td><?= opening_due_amount_text($row['amount']); ?></td>
                                        <td><?= opening_due_amount_text($row['paid_amount']); ?></td>
                                        <td><?php if((float)$row['amount'] < 0){ ?><span class="text-success font-weight-bold" title="Advance: the customer is to get this back">Advance <?= opening_due_amount_text(abs((float)$row['amount'])); ?></span><?php }else{ ?><?= opening_due_amount_text($row['due_amount']); ?><?php } ?></td>
                                        <td class="text-nowrap"><?php // Pay: the customer's due payment in a popup; Ledger: the customer's ledger (the Reference opens the print). ?><?php if((float)$row['due_amount'] > 0.009){ ?><a href="payment_entry.php?customer_id=<?= (int)$row['customer_id']; ?>" class="btn btn-primary btn-sm opening-due-pay" data-customer="<?= (int)$row['customer_id']; ?>" title="Receive payment">Pay</a><?php }elseif((float)$row['amount'] > 0){ ?><span class="badge badge-success">Paid</span><?php } ?> <a href="<?= htmlspecialchars(app_path('customers/customer_ledger.php?id=' . (int)$row['customer_id'])); ?>" class="btn btn-success btn-sm" title="Customer ledger">Ledger</a></td>
                                    </tr>
                                <?php } ?>
                                <?php if(mysqli_num_rows($recent_entries) === 0){ ?><tr><td colspan="7" class="text-center text-muted">No previous due entries yet.</td></tr><?php } ?>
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
    $('.customer-select').select2({
        theme: 'bootstrap4',
        width: '100%',
        placeholder: 'Select Customer',
        allowClear: true
    });

    var payModal = $('#opening-due-pay-modal'), payBody = $('#opening-due-pay-body');
    // Pay: load the payment form into the popup (the link still works without JavaScript).
    $(document).on('click', '.opening-due-pay', function(e){
        e.preventDefault();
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
