<?php
// Customer Ledger opened without a customer (Quick Panel → Customer Ledger, user 2027-01-02): pick
// one, then its ledger opens. Called after header / navbar / sidebar; ends the page.
function customer_ledger_picker_page($conn)
{
    $user_id = (int)($_SESSION['user_id'] ?? 0);
    $label = (($_SESSION['company_type'] ?? '') === 'Travel Agency') ? 'Client' : 'Customer';
    $result = mysqli_query($conn, "SELECT id, customer_name, phone, customer_code FROM customers WHERE user_id={$user_id} ORDER BY customer_name");
    ?>
<section class="content pt-3"><div class="container-fluid">
<div class="card"><div class="card-header"><h3 class="card-title"><i class="fas fa-book mr-2"></i><?= htmlspecialchars($label); ?> Ledger</h3></div>
<div class="card-body">
    <label for="ledger-pick-customer" class="font-weight-bold">Select <?= htmlspecialchars(strtolower($label)); ?></label>
    <select id="ledger-pick-customer" class="form-control" style="max-width:520px">
        <option value="">Search by name, phone or ID</option>
        <?php while ($result && ($row = mysqli_fetch_assoc($result))) { ?>
        <option value="<?= (int)$row['id']; ?>"><?= htmlspecialchars($row['customer_name'] . (trim((string)$row['phone']) !== '' ? ' (Ph. ' . $row['phone'] . ')' : '') . (trim((string)($row['customer_code'] ?? '')) !== '' ? ' [' . $row['customer_code'] . ']' : '')); ?></option>
        <?php } ?>
    </select>
    <small class="text-muted d-block mt-2">The ledger opens as soon as one is picked.</small>
</div></div>
</div></section>
<?php require __DIR__ . '/footer.php'; ?>
<script>
$(function(){
    var box = $('#ledger-pick-customer');
    if ($.fn.select2) { box.select2({width: '100%'}); setTimeout(function(){ box.select2('open'); }, 50); }
    box.on('change', function(){ if (this.value) window.location.href = 'customer_ledger.php?id=' + encodeURIComponent(this.value); });
});
</script>
<?php
    exit;
}
