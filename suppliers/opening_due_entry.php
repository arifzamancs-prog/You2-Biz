<?php
// Vendors → Previous Due: enter what the company already owed a vendor (negative = advance paid).
// Vendor Due: one line per vendor with the vendor ledger's figures (purchases + previous due entries,
// paid, still due); Pay (popup) pays all of it or part, oldest first. Each previous due entry:
// Reports → Vendor Due Report (More).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/supplier_opening_due_helper.php';
require_once '../includes/supplier_ledger_helper.php';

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
// Vendors with something due (or an advance), figures from the vendor ledger.
$vendor_dues = [];
$with_entries = [];
$entry_rows = mysqli_query($conn, "SELECT supplier_id, MAX(id) AS last_id FROM supplier_opening_dues WHERE user_id={$user_id} GROUP BY supplier_id");
while ($entry_rows && ($entry_row = mysqli_fetch_assoc($entry_rows))) $with_entries[(int)$entry_row['supplier_id']] = (int)$entry_row['last_id'];
$all_vendors = mysqli_query($conn, "SELECT id FROM suppliers WHERE user_id={$user_id}");
while ($all_vendors && ($vendor_row = mysqli_fetch_assoc($all_vendors))) {
    $ledger = supplier_ledger_data($conn, $user_id, (int)$vendor_row['id']);
    if (!$ledger) continue;
    $balance = round((float)$ledger['current_due'], 2);
    if (abs($balance) <= 0.009) continue; // nothing due (and no advance): not listed
    $vendor_dues[] = [
        'supplier_id' => (int)$vendor_row['id'],
        'supplier_name' => (string)$ledger['supplier']['supplier_name'],
        'phone' => (string)($ledger['supplier']['phone'] ?? ''),
        'total' => (float)$ledger['total_purchase'],
        'paid' => (float)$ledger['total_paid'],
        'balance' => $balance,
        'last_id' => $with_entries[(int)$vendor_row['id']] ?? 0,
    ];
}
usort($vendor_dues, fn($a, $b) => [$b['balance'] > 0.009, $b['last_id'], $a['supplier_name']] <=> [$a['balance'] > 0.009, $a['last_id'], $b['supplier_name']]);
// A Partner Shop's vendor is paid from its Partner Ledger (both sides together), not the popup.
$partner_of_vendor = [];
$partner_table = mysqli_query($conn, "SHOW TABLES LIKE 'partner_shops'");
if ($partner_table && mysqli_num_rows($partner_table) > 0) {
    $partner_rows = mysqli_query($conn, "SELECT id, supplier_id FROM partner_shops WHERE user_id={$user_id} AND status='active' AND supplier_id > 0");
    while ($partner_rows && ($partner_row = mysqli_fetch_assoc($partner_rows))) $partner_of_vendor[(int)$partner_row['supplier_id']] = (int)$partner_row['id'];
}

$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$money = static function ($value) { $value = round((float)$value, 2); return number_format($value, abs($value - round($value)) < 0.005 ? 0 : 2); };
$vendor_word = supplier_display_text('Supplier');
?>

<?php // No page title: the sidebar shows which page this is, and the space goes to the form. ?>
<section class="content">
    <div class="container-fluid">

        <?php if (isset($_GET['success'])) { ?><div class="alert alert-success">Previous due entry saved successfully.</div><?php } ?>
        <?php if (isset($_GET['paid'])) { ?><div class="alert alert-success">Payment saved.<?php if ((int)$_GET['paid'] > 0) { ?> <a href="print_payment_voucher.php?id=<?= (int)$_GET['paid']; ?>" target="_blank" class="btn btn-sm btn-light ml-2" style="color:#155724;text-decoration:none"><i class="fas fa-print"></i> Print Voucher</a><?php } ?></div><?php // Shows once: a reload does not bring it back. ?><script>if (window.history.replaceState) history.replaceState(null, '', 'opening_due_entry.php' + location.hash);</script><?php } ?>
        <?php if (!empty($_SESSION['vendor_due_error'])) { ?><div class="alert alert-danger"><?= $h($_SESSION['vendor_due_error']); ?></div><?php unset($_SESSION['vendor_due_error']); } ?>

        <div class="row">
            <div class="col-md-5 col-lg-4 col-xl-3">
                <?php // Short form: tighter spacing and a 2-line note. ?>
                <style>.od-form .form-group{margin-bottom:.55rem}.od-form label{margin-bottom:.15rem}</style>
                <div class="card">
                    <div class="card-header py-2"><h3 class="card-title">Add Previous Due</h3></div>
                    <div class="card-body py-2">
                        <form method="post" action="opening_due_save.php" class="od-form">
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
                                <label for="vendor-due-amount">Due Amount</label>
                                <input type="number" step="0.01" name="amount" id="vendor-due-amount" class="form-control" required>
                            </div>
                            <div class="form-group">
                                <label for="vendor-due-date">Entry Date</label>
                                <input type="date" name="entry_date" id="vendor-due-date" value="<?= $h(date('Y-m-d')); ?>" class="form-control" required>
                            </div>
                            <div class="form-group">
                                <label for="vendor-due-notes">Notes</label>
                                <textarea name="notes" id="vendor-due-notes" class="form-control" rows="2" placeholder="Optional note"></textarea>
                            </div>
                            <button type="submit" class="btn btn-primary">Save Previous Due</button>
                        </form>
                    </div>
                </div>
            </div>

            <?php // Beside the form at any zoom: the column shrinks (the table scrolls inside) instead of dropping below. ?>
            <div class="col-md col-lg" style="min-width:0">
                <div class="card">
                    <div class="card-header d-flex align-items-center">
                        <h3 class="card-title"><?= $h($vendor_word); ?> Due</h3>
                        <a href="<?= $h(app_path('reports/vendor_due_report.php')); ?>" class="btn btn-outline-primary btn-sm ml-auto" title="Every previous due entry">More <i class="fas fa-angle-double-right ml-1"></i></a>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                        <table id="vendor-due-list" class="table table-bordered table-striped mb-0 text-nowrap">
                            <thead><tr><th><?= $h($vendor_word); ?></th><th>Total Due</th><th>Paid</th><th>Due</th><th>Action</th></tr></thead>
                            <tbody>
                            <?php foreach ($vendor_dues as $row) { $row_due = max($row['balance'], 0); $row_partner = $partner_of_vendor[$row['supplier_id']] ?? 0; ?>
                                <tr>
                                    <td><strong><?= $h($row['supplier_name']); ?></strong><?php if (trim($row['phone']) !== '') { ?>, <span class="text-muted">Phone: <?= $h($row['phone']); ?></span><?php } ?></td>
                                    <td><?= $h($money($row['total'])); ?></td>
                                    <td><?= $h($money($row['paid'])); ?></td>
                                    <td><strong class="<?= $row_due > 0.009 ? 'text-danger' : ''; ?>"><?= $h($money($row_due)); ?></strong><?php if ($row['balance'] < -0.009) { ?><br><small class="text-success font-weight-bold" title="Advance: the <?= $h(strtolower($vendor_word)); ?> is to give this back">Advance <?= $h($money(abs($row['balance']))); ?></small><?php } ?></td>
                                    <td><?php if ($row_due > 0.009 && $row_partner > 0) { ?><a href="<?= $h(app_path('sales/partner_ledger.php?id=' . $row_partner)); ?>" class="btn btn-primary btn-sm" title="Partner Shop: pay from its Partner Ledger">Pay</a><?php } elseif ($row_due > 0.009) { ?><a href="opening_due_pay.php?supplier_id=<?= (int)$row['supplier_id']; ?>" class="btn btn-primary btn-sm vendor-due-pay" data-supplier="<?= (int)$row['supplier_id']; ?>" title="Pay">Pay</a><?php } elseif ($row['total'] > 0) { ?><span class="badge badge-success">Paid</span><?php } ?>
                                        <a href="supplier_ledger.php?id=<?= (int)$row['supplier_id']; ?>" class="btn btn-success btn-sm" title="<?= $h($vendor_word); ?> ledger">Ledger</a></td>
                                </tr>
                            <?php } ?>
                            <?php if (!$vendor_dues) { ?><tr><td colspan="5" class="text-center text-muted">Nothing due to <?= $h(strtolower($vendor_word)); ?>s.</td></tr><?php } ?>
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
                <h5 class="modal-title" id="vendor-due-pay-title"><i class="fas fa-hand-holding-usd mr-2"></i>Pay Due</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body" id="vendor-due-pay-body"></div>
        </div>
    </div>
</div>

<?php require_once '../includes/footer.php'; ?>

<script>
$(function(){
    // Vendor Due list: instant search and Show entries (keeps the order: those with due first).
    if ($.fn.DataTable && $('#vendor-due-list tbody td[colspan]').length === 0) {
        $('#vendor-due-list').DataTable({order: [], pageLength: 10, autoWidth: false, columnDefs: [{targets: -1, orderable: false, searchable: false}]});
    }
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
