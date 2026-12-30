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
$entry_count = [];
$entry_rows = mysqli_query($conn, "SELECT supplier_id, MAX(id) AS last_id, COUNT(*) AS n FROM supplier_opening_dues WHERE user_id={$user_id} GROUP BY supplier_id");
while ($entry_rows && ($entry_row = mysqli_fetch_assoc($entry_rows))) { $with_entries[(int)$entry_row['supplier_id']] = (int)$entry_row['last_id']; $entry_count[(int)$entry_row['supplier_id']] = (int)$entry_row['n']; }
$all_vendors = mysqli_query($conn, "SELECT id FROM suppliers WHERE user_id={$user_id}");
// Every vendor's figures (shown under the Vendor box when one is picked).
$vendor_summary = [];
while ($all_vendors && ($vendor_row = mysqli_fetch_assoc($all_vendors))) {
    $ledger = supplier_ledger_data($conn, $user_id, (int)$vendor_row['id']);
    if (!$ledger) continue;
    $balance = round((float)$ledger['current_due'], 2);
    $vendor_summary[(int)$vendor_row['id']] = ['total' => round((float)$ledger['total_purchase'], 2), 'paid' => round((float)$ledger['total_paid'], 2), 'balance' => $balance];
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
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$money = static function ($value) { $value = round((float)$value, 2); return number_format($value, abs($value - round($value)) < 0.005 ? 0 : 2); };
$vendor_word = supplier_display_text('Supplier');
?>

<?php
// Laid out like Debit/Credit Voucher: Previous Due (red) and Previous Advance (green) side by side,
// the list below with its totals in the header.
$vendor_options = '';
while ($vendor = mysqli_fetch_assoc($vendors)) {
    $vs = $vendor_summary[(int)$vendor['id']] ?? ['total' => 0, 'paid' => 0, 'balance' => 0];
    $vendor_options .= '<option value="' . (int)$vendor['id'] . '" data-total="' . ($vs['total'] + 0) . '" data-paid="' . ($vs['paid'] + 0) . '" data-balance="' . ($vs['balance'] + 0) . '">'
        . $h($vendor['supplier_name'] . (trim((string)$vendor['phone']) !== '' ? ' (Ph. ' . $vendor['phone'] . ')' : '')) . '</option>';
}
$sum_due = 0.0; $sum_advance = 0.0;
foreach ($vendor_dues as $r) { if ($r['balance'] > 0) $sum_due += $r['balance']; else $sum_advance += -$r['balance']; }
$vendor_lower = strtolower($vendor_word);
?>
<style>
.od-form .form-group{margin-bottom:.6rem}.od-form label{margin-bottom:.15rem;font-size:.88rem}
.od-form-card{border-top:3px solid #dc3545}.od-form-card.od-adv{border-top-color:#28a745}
.od-form-card .card-header{padding:.55rem 1rem}.od-form-card .card-title{font-size:1.05rem;font-weight:600}
.od-party-sum{font-size:.84rem}
.od-sep{color:#adb5bd;margin:0 .45rem}
#vendor-due-list td,#vendor-due-list th{vertical-align:middle}
#vendor-due-list .vendor-due-pay,#vendor-due-list .vendor-advance-receive{min-width:66px}
</style>
<section class="content">
    <div class="container-fluid">

        <?php if (isset($_GET['success'])) { ?><div class="alert alert-success"><i class="fas fa-check-circle mr-1"></i>Previous due / advance entry saved successfully.</div><?php // Shows once: a reload does not bring it back. ?><script>if (window.history.replaceState) history.replaceState(null, '', 'opening_due_entry.php' + location.hash);</script><?php } ?>
        <?php if (isset($_GET['received'])) { ?><div class="alert alert-success"><i class="fas fa-check-circle mr-1"></i>Advance received.<?php if ((int)$_GET['received'] > 0) { ?> <a href="print_advance_receipt.php?id=<?= (int)$_GET['received']; ?>" target="_blank" class="btn btn-sm btn-light ml-2" style="color:#155724;text-decoration:none"><i class="fas fa-print"></i> Print Receipt</a><?php } ?></div><script>if (window.history.replaceState) history.replaceState(null, '', 'opening_due_entry.php' + location.hash);</script><?php } ?>
        <?php if (isset($_GET['paid'])) { ?><div class="alert alert-success"><i class="fas fa-check-circle mr-1"></i>Payment saved.<?php if ((int)$_GET['paid'] > 0) { ?> <a href="print_payment_voucher.php?id=<?= (int)$_GET['paid']; ?>" target="_blank" class="btn btn-sm btn-light ml-2" style="color:#155724;text-decoration:none"><i class="fas fa-print"></i> Print Voucher</a><?php } ?></div><script>if (window.history.replaceState) history.replaceState(null, '', 'opening_due_entry.php' + location.hash);</script><?php } ?>
        <?php if (!empty($_SESSION['vendor_due_error'])) { ?><div class="alert alert-danger"><?= $h($_SESSION['vendor_due_error']); ?></div><?php unset($_SESSION['vendor_due_error']); } ?>

        <div class="d-flex align-items-center flex-wrap mb-2">
            <h4 class="mb-0"><i class="fas fa-user-clock mr-2"></i><?= $h($vendor_word); ?> Previous Due / Advance</h4>
            <small class="text-muted ml-3">What you owed a <?= $h($vendor_lower); ?> (Due) or had paid them in advance before. It goes into the <?= $h($vendor_lower); ?>'s ledger.</small>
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
                                    <label><?= $h($vendor_word); ?> <span class="text-danger">*</span></label>
                                    <select name="supplier_id" class="form-control supplier-select" data-sum="#od-sum-entry" required><option value=""></option><?= $vendor_options; ?></select>
                                    <div class="od-party-sum mt-1" id="od-sum-entry" style="display:none"></div>
                                </div>
                                <div class="col-md-4 form-group">
                                    <label>Type <span class="text-danger">*</span></label>
                                    <select name="entry_type" id="od-entry-type" class="form-control"><option value="due">Due (you owe them)</option><option value="advance">Advance (you paid them)</option></select>
                                </div>
                                <div class="col-md-4 form-group">
                                    <label>Amount <span class="text-danger">*</span></label>
                                    <input type="number" step="0.01" min="0.01" name="amount" class="form-control" placeholder="0.00" required>
                                </div>
                                <div class="col-md-4 form-group">
                                    <label>Date <span class="text-danger">*</span></label>
                                    <input type="date" name="entry_date" value="<?= $h(date('Y-m-d')); ?>" class="form-control" required>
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
                    <div class="card-header"><h3 class="card-title"><i class="fas fa-exchange-alt text-success mr-2"></i>Receive / Payment <small class="text-muted">(money out or in, with a voucher / receipt to print)</small></h3></div>
                    <div class="card-body od-form">
                        <div class="row">
                            <div class="col-md-8 form-group">
                                <label><?= $h($vendor_word); ?> <span class="text-danger">*</span></label>
                                <select id="od-pay-party" class="form-control supplier-select" data-sum="#od-sum-pay"><option value=""></option><?= $vendor_options; ?></select>
                                <div class="od-party-sum mt-1" id="od-sum-pay" style="display:none"></div>
                            </div>
                            <div class="col-md-4 form-group">
                                <label>Type <span class="text-danger">*</span></label>
                                <select id="od-pay-type" class="form-control"><option value="pay" title="Pay what you owe">Pay</option><option value="receive" title="They give your advance back">Receive</option></select>
                            </div>
                        </div>
                        <div id="od-pay-body"><div class="text-muted small">Pick a <?= $h($vendor_lower); ?>: Pay pays what you owe (Payment Voucher), Receive takes your advance back (Money Receipt).</div></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h3 class="card-title"><i class="fas fa-list mr-2"></i><?= $h($vendor_word); ?> Due/Advance List
                <span class="od-sep">||</span>Due: <strong class="text-danger"><?= $h($money($sum_due)); ?></strong>
                <span class="od-sep">||</span>Advance: <strong class="text-success"><?= $h($money($sum_advance)); ?></strong></h3>
                <div class="card-tools"><a href="<?= $h(app_path('reports/vendor_due_report.php')); ?>" class="btn btn-secondary btn-sm" title="Every previous due entry"><i class="fas fa-list-alt mr-1"></i>More</a></div></div>
            <div class="card-body">
                <div class="table-responsive">
                <table id="vendor-due-list" class="table table-bordered table-striped table-sm mb-0">
                    <thead><tr><th style="width:1%">SL No.</th><th style="width:30%"><?= $h($vendor_word); ?></th><th style="width:13%" class="text-right">Total Due</th><th style="width:13%" class="text-right">Paid</th><th style="width:13%" class="text-right">Due</th><th style="width:13%" class="text-right">Advance</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php $row_sl = 0; foreach ($vendor_dues as $row) { $row_sl++; $row_due = max($row['balance'], 0); ?>
                        <tr>
                            <td><?= $row_sl; ?></td>
                            <td><strong><?= $h($row['supplier_name']); ?></strong><?php if (trim($row['phone']) !== '') { ?>, <span class="text-muted">Phone: <?= $h($row['phone']); ?></span><?php } ?></td>
                            <td class="text-right"><?= $h($money($row['total'])); ?></td>
                            <td class="text-right"><?= $h($money($row['paid'])); ?></td>
                            <td class="text-right"><?php if ($row_due > 0.009) { ?><strong class="text-danger"><?= $h($money($row_due)); ?></strong><?php } else { ?><span class="text-muted">-</span><?php } ?></td>
                            <td class="text-right"><?php if ($row['balance'] < -0.009) { ?><strong class="text-success" title="Advance: the <?= $h($vendor_lower); ?> is to give this back"><?= $h($money(abs($row['balance']))); ?></strong><?php } else { ?><span class="text-muted">-</span><?php } ?></td>
                            <td class="text-nowrap"><?php if ($row_due > 0.009) { ?><a href="opening_due_pay.php?supplier_id=<?= (int)$row['supplier_id']; ?>" class="btn btn-primary btn-sm vendor-due-pay" data-supplier="<?= (int)$row['supplier_id']; ?>" title="Pay">Pay</a><?php } elseif ($row['balance'] < -0.009) { // Advance: the vendor gives it back (Money Receipt). ?><a href="advance_receive.php?supplier_id=<?= (int)$row['supplier_id']; ?>&amp;modal=1" class="btn btn-warning btn-sm vendor-advance-receive" data-supplier="<?= (int)$row['supplier_id']; ?>" title="Receive the advance back">Receive</a><?php } ?>
                                <a href="supplier_ledger.php?id=<?= (int)$row['supplier_id']; ?>" class="btn btn-success btn-sm" title="<?= $h($vendor_word); ?> ledger"><i class="fas fa-book mr-1"></i>Ledger</a>
                                <?php // Edit / Delete: its Previous Due / Advance entries (purchases are changed in Purchase List). ?>
                                <?php if (!empty($entry_count[$row['supplier_id']])) { ?>
                                <button type="button" class="btn btn-info btn-sm od-entry-edit" data-supplier="<?= (int)$row['supplier_id']; ?>" title="Edit its Previous Due / Advance"><i class="fas fa-edit mr-1"></i>Edit</button>
                                <button type="button" class="btn btn-danger btn-sm od-entry-delete" data-supplier="<?= (int)$row['supplier_id']; ?>" title="Delete its Previous Due / Advance"><i class="fas fa-trash mr-1"></i>Delete</button>
                                <?php } else { $no_entry = 'No Previous Due / Advance entry: the due is from purchases (change them in Purchase List).'; ?>
                                <span class="d-inline-block" tabindex="0" title="<?= $h($no_entry); ?>"><button type="button" class="btn btn-info btn-sm" disabled style="pointer-events:none"><i class="fas fa-edit mr-1"></i>Edit</button></span>
                                <span class="d-inline-block" tabindex="0" title="<?= $h($no_entry); ?>"><button type="button" class="btn btn-danger btn-sm" disabled style="pointer-events:none"><i class="fas fa-trash mr-1"></i>Delete</button></span>
                                <?php } ?></td>
                        </tr>
                    <?php } ?>
                    <?php if (!$vendor_dues) { ?><tr><td colspan="7" class="text-center text-muted">Nothing due to <?= $h($vendor_lower); ?>s.</td></tr><?php } ?>
                    </tbody>
                </table>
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

<?php // Edit / Delete: the vendor's Previous Due / Advance entries, each changed or deleted here. ?>
<div class="modal fade" id="od-entries-modal" tabindex="-1" role="dialog" aria-labelledby="od-entries-title" aria-hidden="true">
    <div class="modal-dialog modal-xl" role="document">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h5 class="modal-title" id="od-entries-title"><i class="fas fa-edit mr-2"></i>Previous Due / Advance</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body" id="od-entries-body"></div>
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
    // The picked vendor's figures under the box, like Debit/Credit Voucher's Main ledger line.
    var odMoney = function(v){ return (Math.abs(parseFloat(v) || 0)).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}); };
    $('.supplier-select').on('change', function(){
        var option = $(this).find('option:selected'), box = $($(this).data('sum'));
        if (!this.value) { box.hide().empty(); return; }
        var balance = parseFloat(option.data('balance')) || 0, state;
        if (balance > 0.004) state = '<span class="text-danger font-weight-bold">Due: ' + odMoney(balance) + '</span>';
        else if (balance < -0.004) state = '<span class="text-success font-weight-bold">Advance: ' + odMoney(balance) + '</span>';
        else state = '<span class="text-muted font-weight-bold">Settled (0.00)</span>';
        box.html('<span class="text-muted">Total Due: ' + odMoney(option.data('total')) + ' · Paid: ' + odMoney(option.data('paid')) + ' · </span>' + state).show();
    });

    var payModal = $('#vendor-due-pay-modal'), payBody = $('#vendor-due-pay-body, #od-pay-body');
    // Receive / Payment card: the party and Receive or Pay load the same form the popup used
    // (with its Print), right in the card.
    var payParty = $('#od-pay-party'), payType = $('#od-pay-type'), payPane = $('#od-pay-body'), payHint = payPane.html();
    var payUrls = {pay: 'opening_due_pay.php', receive: 'advance_receive.php'};
    function loadPay(){
        var id = payParty.val(), type = payType.val();
        if (!id) { payPane.html(payHint); return; }
        var balance = parseFloat(payParty.find('option:selected').data('balance')) || 0;
        var nothing = type === 'receive' ? (balance < -0.004 ? '' : 'There is no advance to take back from them.') : (balance > 0.004 ? '' : 'Nothing is due to them.');
        if (nothing) { payPane.html($('<div class="alert alert-light border mb-0">').text(nothing)); return; }
        payPane.html('<div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin mr-2"></i>Loading...</div>');
        var data = {modal: 1}; data['supplier_id'] = id;
        $.get(payUrls[type], data).done(function(html){ payPane.html(html); }).fail(function(){
            payPane.html('<div class="alert alert-danger mb-0">Could not open the form. Please try again.</div>');
        });
    }
    payParty.on('change', function(){
        var balance = parseFloat($(this).find('option:selected').data('balance')) || 0;
        payType.val(balance < -0.004 ? 'receive' : 'pay');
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
    $(document).on('click', '.vendor-due-pay, .vendor-advance-receive', function(e){
        e.preventDefault();
        payParty.val(String($(this).data('supplier'))).trigger('change');
        $('html, body').animate({scrollTop: $('#od-pay-card').offset().top - 70}, 200);
    });

    // Edit / Delete: the vendor's entries in a popup; Edit makes a line editable, Delete removes
    // one. A vendor with a single entry: Delete asks and deletes it at once.
    var entModal = $('#od-entries-modal'), entBody = $('#od-entries-body'), entVendor = 0, entChanged = false;
    var esc = function(v){ return $('<div>').text(v == null ? '' : String(v)).html(); };
    var entPost = function(data, done){
        $.post('opening_due_manage.php', data, null, 'json').done(function(res){
            if (res && res.ok) { entChanged = true; done(); return; }
            alert((res && res.message) || 'Could not save.');
        }).fail(function(){ alert('Could not save. Please try again.'); });
    };
    var blockBtn = function(cls, icon, text, reason, id){
        if (reason) return '<span class="d-inline-block" tabindex="0" title="' + esc(reason) + '"><button type="button" class="btn btn-sm ' + cls + '" disabled style="pointer-events:none"><i class="fas ' + icon + ' mr-1"></i>' + text + '</button></span>';
        return '<button type="button" class="btn btn-sm ' + cls + '" data-id="' + id + '"><i class="fas ' + icon + ' mr-1"></i>' + text + '</button>';
    };
    var entRender = function(entries){
        if (!entries.length) { entBody.html('<div class="alert alert-light border mb-0">No Previous Due / Advance entry is left.</div>'); return; }
        var html = '<div class="table-responsive"><table class="table table-bordered table-sm mb-0"><thead><tr><th>No.</th><th style="width:130px">Date</th><th style="width:150px">Type</th><th style="width:120px" class="text-right">Amount</th><th class="text-right">Paid</th><th>Note</th><th style="width:1%">Action</th></tr></thead><tbody>';
        entries.forEach(function(e){
            html += '<tr data-id="' + e.id + '"><td class="text-nowrap">' + esc(e.no) + '</td><td>' + esc(e.date.split('-').reverse().join('-')) + '</td>'
                + '<td>' + (e.type === 'due' ? '<span class="text-danger font-weight-bold">Due</span>' : '<span class="text-success font-weight-bold">Advance</span>') + '</td>'
                + '<td class="text-right">' + odMoney(e.amount) + '</td><td class="text-right">' + (e.paid > 0.004 ? odMoney(e.paid) : '-') + '</td><td>' + esc(e.notes) + '</td>'
                + '<td class="text-nowrap">' + blockBtn('btn-info od-ent-edit', 'fa-edit', 'Edit', e.edit_block, e.id) + ' ' + blockBtn('btn-danger od-ent-del', 'fa-trash', 'Delete', e.delete_block, e.id) + '</td></tr>';
        });
        entBody.html(html + '</tbody></table></div>').data('entries', entries);
    };
    var entLoad = function(after){
        entBody.html('<div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin mr-2"></i>Loading...</div>');
        $.getJSON('opening_due_manage.php', {supplier_id: entVendor}).done(function(res){
            if (!res || !res.ok) { entBody.html($('<div class="alert alert-danger mb-0">').text((res && res.message) || 'Could not load.')); return; }
            $('#od-entries-title').html('<i class="fas fa-edit mr-2"></i>Previous Due / Advance: ' + esc(res.vendor));
            entRender(res.entries || []);
            if (after) after(res.entries || []);
        }).fail(function(){ entBody.html('<div class="alert alert-danger mb-0">Could not load. Please try again.</div>'); });
    };
    $(document).on('click', '.od-entry-edit, .od-entry-delete', function(){
        entVendor = $(this).data('supplier');
        var del = $(this).hasClass('od-entry-delete');
        if (!del) { entModal.modal('show'); entLoad(); return; }
        $.getJSON('opening_due_manage.php', {supplier_id: entVendor}).done(function(res){
            var list = (res && res.entries) || [];
            if (list.length === 1) {
                var e = list[0];
                if (e.delete_block) { alert(e.delete_block); return; }
                if (!confirm('Delete ' + (e.type === 'due' ? 'Previous Due' : 'Advance') + ' ' + e.no + ' (' + odMoney(e.amount) + ')?')) return;
                entPost({action: 'delete', id: e.id}, function(){ window.location.href = 'opening_due_entry.php'; });
                return;
            }
            entModal.modal('show'); entLoad();
        });
    });
    entBody.on('click', '.od-ent-del', function(){
        var tr = $(this).closest('tr');
        if (!confirm('Delete ' + tr.children().first().text() + '?')) return;
        entPost({action: 'delete', id: $(this).data('id')}, function(){ entLoad(); });
    });
    entBody.on('click', '.od-ent-edit', function(){
        var id = $(this).data('id'), tr = $(this).closest('tr'), e = (entBody.data('entries') || []).filter(function(x){ return x.id === id; })[0];
        if (!e) return;
        var cells = tr.children();
        cells.eq(1).html('<input type="date" class="form-control form-control-sm od-e-date" value="' + esc(e.date) + '">');
        cells.eq(2).html('<select class="form-control form-control-sm od-e-type"><option value="due" title="You owe them">Due</option><option value="advance" title="You paid them">Advance</option></select>');
        cells.eq(2).find('select').val(e.type);
        cells.eq(3).html('<input type="number" step="0.01" min="0.01" class="form-control form-control-sm text-right od-e-amount" value="' + e.amount + '">');
        cells.eq(5).html('<input type="text" maxlength="500" class="form-control form-control-sm od-e-notes" value="' + esc(e.notes) + '">');
        cells.eq(6).html('<button type="button" class="btn btn-sm btn-primary od-e-save" data-id="' + id + '"><i class="fas fa-save mr-1"></i>Save</button> <button type="button" class="btn btn-sm btn-light border od-e-cancel">Cancel</button>');
    });
    entBody.on('click', '.od-e-cancel', function(){ entRender(entBody.data('entries') || []); });
    entBody.on('click', '.od-e-save', function(){
        var tr = $(this).closest('tr');
        entPost({action: 'update', id: $(this).data('id'), entry_date: tr.find('.od-e-date').val(), entry_type: tr.find('.od-e-type').val(), amount: tr.find('.od-e-amount').val(), notes: tr.find('.od-e-notes').val()}, function(){ entLoad(); });
    });
    // Closed after a change: the list and its totals are shown again.
    entModal.on('hidden.bs.modal', function(){ if (entChanged) window.location.href = 'opening_due_entry.php'; });

    payBody.on('submit', 'form.vendor-advance-form', function(e){
        e.preventDefault();
        var form = $(this), button = form.find('button[type="submit"]').prop('disabled', true);
        var printWindow = window.open('about:blank', '_blank');
        form.find('.vendor-due-error').remove();
        $.post('advance_receive.php', form.serialize(), null, 'json').done(function(res){
            if (res && res.ok) {
                if (printWindow) printWindow.location = res.print_url; else window.open(res.print_url, '_blank');
                window.location.href = 'opening_due_entry.php';
                return;
            }
            if (printWindow) printWindow.close();
            form.prepend($('<div class="alert alert-danger vendor-due-error">').text((res && res.message) || 'Could not save.'));
            button.prop('disabled', false);
        }).fail(function(){
            if (printWindow) printWindow.close();
            form.prepend($('<div class="alert alert-danger vendor-due-error">').text('Could not save. Please try again.'));
            button.prop('disabled', false);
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
