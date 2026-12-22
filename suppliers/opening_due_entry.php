<?php
// Vendors → Previous Due: enter what the company already owed a vendor (negative = advance paid),
// see the last 7 entries, and pay a vendor's previous due in a popup. Full history: Reports →
// Vendor Due Report (More).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/supplier_opening_due_helper.php';

if (is_agent_user() || !manager_has_permission('suppliers')) {
    header('Location: ' . app_path('dashboard.php'));
    exit;
}

$user_id = (int)$_SESSION['user_id'];
ensure_supplier_opening_due_tables($conn);

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

$vendors = mysqli_query($conn, "SELECT id, supplier_name, phone FROM suppliers WHERE user_id={$user_id} AND COALESCE(status,'active')='active' ORDER BY supplier_name ASC");
$recent_entries = mysqli_query($conn, "SELECT od.id, od.supplier_id, od.due_no, od.entry_date, od.amount, od.paid_amount, od.due_amount, od.notes, s.supplier_name, s.phone
    FROM supplier_opening_dues od
    INNER JOIN suppliers s ON s.id = od.supplier_id AND s.user_id = od.user_id
    WHERE od.user_id={$user_id}
    ORDER BY od.id DESC
    LIMIT 7"); // The last 7 here; the full history is Reports → Vendor Due Report (More).

$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$money = static function ($value) { $value = round((float)$value, 2); return number_format($value, abs($value - round($value)) < 0.005 ? 0 : 2); };
$vendor_word = supplier_display_text('Supplier');
?>

<?php // No page title: the sidebar shows which page this is, and the space goes to the form. ?>
<section class="content">
    <div class="container-fluid">

        <?php if (isset($_GET['success'])) { ?><div class="alert alert-success">Previous due entry saved successfully.</div><?php } ?>
        <?php if (isset($_GET['paid'])) { ?><div class="alert alert-success">Payment saved.<?php if ((int)$_GET['paid'] > 0) { ?> <a href="print_payment_voucher.php?id=<?= (int)$_GET['paid']; ?>" target="_blank" class="btn btn-sm btn-light ml-2"><i class="fas fa-print"></i> Print Voucher</a><?php } ?></div><?php } ?>
        <?php if (!empty($_SESSION['vendor_due_error'])) { ?><div class="alert alert-danger"><?= $h($_SESSION['vendor_due_error']); ?></div><?php unset($_SESSION['vendor_due_error']); } ?>

        <div class="row">
            <div class="col-lg-3">
                <div class="card">
                    <div class="card-header"><h3 class="card-title">Add Previous Due</h3></div>
                    <div class="card-body">
                        <form method="post" action="opening_due_save.php">
                            <div class="form-group">
                                <label for="vendor-due-supplier"><?= $h($vendor_word); ?></label>
                                <select name="supplier_id" id="vendor-due-supplier" class="form-control supplier-select" required>
                                    <option value="">Select <?= $h($vendor_word); ?></option>
                                    <?php while ($vendor = mysqli_fetch_assoc($vendors)) { ?>
                                        <option value="<?= (int)$vendor['id']; ?>"><?= $h($vendor['supplier_name'] . (trim((string)$vendor['phone']) !== '' ? ' (Ph. ' . $vendor['phone'] . ')' : '')); ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="vendor-due-amount">Due Amount <small class="text-muted font-weight-normal">(negative = advance: the <?= $h(strtolower($vendor_word)); ?> is to give money back)</small></label>
                                <input type="number" step="0.01" name="amount" id="vendor-due-amount" class="form-control" required>
                            </div>
                            <div class="form-group">
                                <label for="vendor-due-date">Entry Date</label>
                                <input type="date" name="entry_date" id="vendor-due-date" value="<?= $h(date('Y-m-d')); ?>" class="form-control" required>
                            </div>
                            <div class="form-group">
                                <label for="vendor-due-notes">Notes</label>
                                <textarea name="notes" id="vendor-due-notes" class="form-control" rows="3" placeholder="Optional note"></textarea>
                            </div>
                            <button type="submit" class="btn btn-primary">Save Previous Due</button>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-lg-auto" style="max-width:100%">
                <div class="card">
                    <div class="card-header d-flex align-items-center">
                        <h3 class="card-title">Recent Previous Due Entries</h3>
                        <a href="<?= $h(app_path('reports/vendor_due_report.php')); ?>" class="btn btn-outline-primary btn-sm ml-auto" title="Full history">More <i class="fas fa-angle-double-right ml-1"></i></a>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                        <table class="table table-bordered table-striped mb-0 text-nowrap">
                            <thead><tr><th>Date</th><th>Reference</th><th style="min-width:200px"><?= $h($vendor_word); ?></th><th style="min-width:100px">Total</th><th style="min-width:100px">Paid</th><th style="min-width:100px">Due</th><th>Action</th></tr></thead>
                            <tbody>
                            <?php while ($row = mysqli_fetch_assoc($recent_entries)) { $advance = (float)$row['amount'] < 0; ?>
                                <tr>
                                    <td><?= $h(app_date($row['entry_date'])); ?></td>
                                    <td><a href="print_opening_due.php?id=<?= (int)$row['id']; ?>" target="_blank" title="Print"><?= $h($row['due_no']); ?></a><?php if (trim((string)$row['notes']) !== '') { ?><br><small class="text-muted"><?= $h($row['notes']); ?></small><?php } ?></td>
                                    <td><?= $h($row['supplier_name']); ?><?php if (trim((string)$row['phone']) !== '') { ?><br><small class="text-muted"><?= $h($row['phone']); ?></small><?php } ?></td>
                                    <td><?= $h($money($row['amount'])); ?></td>
                                    <td><?= $h($money($row['paid_amount'])); ?></td>
                                    <td><?php if ($advance) { ?><span class="text-success font-weight-bold" title="Advance: the <?= $h(strtolower($vendor_word)); ?> is to give this back">Advance <?= $h($money(abs((float)$row['amount']))); ?></span><?php } else { ?><?= $h($money($row['due_amount'])); ?><?php } ?></td>
                                    <td><?php if ((float)$row['due_amount'] > 0.009) { ?><a href="opening_due_pay.php?supplier_id=<?= (int)$row['supplier_id']; ?>" class="btn btn-primary btn-sm vendor-due-pay" data-supplier="<?= (int)$row['supplier_id']; ?>" title="Pay">Pay</a><?php } elseif (!$advance) { ?><span class="badge badge-success">Paid</span><?php } ?>
                                        <a href="supplier_ledger.php?id=<?= (int)$row['supplier_id']; ?>" class="btn btn-success btn-sm" title="<?= $h($vendor_word); ?> ledger">Ledger</a></td>
                                </tr>
                            <?php } ?>
                            <?php if (mysqli_num_rows($recent_entries) === 0) { ?><tr><td colspan="7" class="text-center text-muted">No previous due entries yet.</td></tr><?php } ?>
                            </tbody>
                        </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<?php // Pay: the payment form opens here in a popup and saves without leaving the page. ?>
<div class="modal fade" id="vendor-due-pay-modal" tabindex="-1" role="dialog" aria-labelledby="vendor-due-pay-title" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h5 class="modal-title" id="vendor-due-pay-title"><i class="fas fa-hand-holding-usd mr-2"></i>Pay Previous Due</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body" id="vendor-due-pay-body"></div>
        </div>
    </div>
</div>

<?php require_once '../includes/footer.php'; ?>

<script>
$(function(){
    if ($.fn.select2) $('.supplier-select').select2({theme: 'bootstrap4', width: '100%', placeholder: 'Select <?= $h($vendor_word); ?>', allowClear: true});

    var payModal = $('#vendor-due-pay-modal'), payBody = $('#vendor-due-pay-body');
    $(document).on('click', '.vendor-due-pay', function(e){
        e.preventDefault();
        payBody.html('<div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin mr-2"></i>Loading…</div>');
        payModal.modal('show');
        $.get('opening_due_pay.php', {supplier_id: $(this).data('supplier'), modal: 1}).done(function(html){
            payBody.html(html);
        }).fail(function(){
            payBody.html('<div class="alert alert-danger mb-0">Could not open the payment form. Please try again.</div>');
        });
    });
    payBody.on('click', 'form.vendor-due-pay-form button[type=submit]', function(){ $(this).closest('form').data('clicked', this); });
    payBody.on('submit', 'form.vendor-due-pay-form', function(e){
        e.preventDefault();
        var form = $(this), clicked = form.data('clicked'), data = form.serializeArray();
        if (clicked && clicked.name) data.push({name: clicked.name, value: clicked.value});
        var printWindow = clicked && clicked.name === 'print_voucher' ? window.open('about:blank', '_blank') : null;
        form.find('button[type=submit]').prop('disabled', true);
        form.find('.vendor-due-error').remove();
        $.post(form.attr('action'), $.param(data), null, 'json').done(function(res){
            if (res && res.ok) {
                if (printWindow) { if (res.print_url) printWindow.location.href = res.print_url; else printWindow.close(); }
                payModal.modal('hide');
                window.location.href = 'opening_due_entry.php?paid=' + encodeURIComponent(res.payment_id || '');
                return;
            }
            if (printWindow) printWindow.close();
            form.prepend($('<div class="alert alert-danger vendor-due-error">').text((res && res.message) || 'Could not save the payment.'));
            form.find('button[type=submit]').prop('disabled', false);
        }).fail(function(){
            if (printWindow) printWindow.close();
            form.prepend($('<div class="alert alert-danger vendor-due-error">').text('Could not save the payment. Please try again.'));
            form.find('button[type=submit]').prop('disabled', false);
        });
    });
});
</script>
