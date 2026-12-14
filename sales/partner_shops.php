<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/partner_shop_helper.php';

// Partner Shops: neighbouring shops this branch brings products from and gives products to.
$user_id = (int)$_SESSION['user_id'];
if (!partner_shop_enabled($conn, $user_id)) {
    header('Location: invoice_list.php');
    exit;
}
ensure_partner_shop_schema($conn, $user_id);
$branch_id = selected_branch_id($conn, true);
$can_add = manager_can_modify();
$message = '';
$form = ['name' => '', 'phone' => '', 'address' => '', 'supplier_id' => 0, 'customer_id' => 0];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
    $form = [
        'name' => trim((string)($_POST['name'] ?? '')),
        'phone' => trim((string)($_POST['phone'] ?? '')),
        'address' => trim((string)($_POST['address'] ?? '')),
        'supplier_id' => (int)($_POST['supplier_id'] ?? 0),
        'customer_id' => (int)($_POST['customer_id'] ?? 0),
    ];
    if (!$can_add) {
        $message = 'You do not have permission to add a Partner Shop.';
    } else {
        mysqli_begin_transaction($conn);
        try {
            $partner_id = partner_shop_create($conn, $user_id, $branch_id, $form['name'], $form['phone'], $form['address'], $form['supplier_id'], $form['customer_id']);
            mysqli_commit($conn);
            $_SESSION['partner_success'] = 'Partner Shop added.';
            header('Location: partner_ledger.php?id=' . $partner_id);
            exit;
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            $message = $e->getMessage();
        }
    }
}

$edit_message = '';
$edit_form = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit') {
    $edit_partner = partner_shop_get($conn, $user_id, (int)($_POST['id'] ?? 0));
    $edit_form = [
        'id' => (int)($_POST['id'] ?? 0),
        'name' => trim((string)($_POST['name'] ?? '')),
        'phone' => trim((string)($_POST['phone'] ?? '')),
        'address' => trim((string)($_POST['address'] ?? '')),
    ];
    if (!$can_add) {
        $edit_message = 'You do not have permission to edit a Partner Shop.';
    } elseif (!$edit_partner) {
        $edit_message = 'Partner Shop not found.';
    } else {
        mysqli_begin_transaction($conn);
        try {
            partner_shop_update($conn, $user_id, $edit_partner, $edit_form['name'], $edit_form['phone'], $edit_form['address']);
            mysqli_commit($conn);
            $_SESSION['partner_list_success'] = 'Partner Shop updated.';
            header('Location: partner_shops.php');
            exit;
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            $edit_message = $e->getMessage();
        }
    }
}
// Share Link → New Link: a new secret key; the old public link stops working.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'share_renew') {
    $share_partner = partner_shop_get($conn, $user_id, (int)($_POST['id'] ?? 0));
    if ($can_add && $share_partner && partner_shop_share_token($conn, $user_id, (int)$share_partner['id'], true) !== '') {
        $_SESSION['partner_list_success'] = 'New ledger link made for ' . $share_partner['name'] . '. The old link no longer opens.';
        $_SESSION['partner_share_open'] = (int)$share_partner['id'];
    }
    header('Location: partner_shops.php');
    exit;
}
$share_open_id = (int)($_SESSION['partner_share_open'] ?? 0);
unset($_SESSION['partner_share_open']);
$list_success = (string)($_SESSION['partner_list_success'] ?? '');
unset($_SESSION['partner_list_success']);

$partners = partner_shop_list($conn, $user_id, $branch_id);
$linked_suppliers = array_map('intval', array_column(partner_shop_list($conn, $user_id), 'supplier_id'));
$linked_customers = array_map('intval', array_column(partner_shop_list($conn, $user_id), 'customer_id'));
$supplier_options = [];
$result = mysqli_query($conn, "SELECT id, supplier_name, supplier_code, phone FROM suppliers WHERE user_id={$user_id} AND status='active' ORDER BY supplier_name");
while ($result && ($row = mysqli_fetch_assoc($result))) if (!in_array((int)$row['id'], $linked_suppliers, true)) $supplier_options[] = $row;
$customer_options = [];
$result = mysqli_query($conn, "SELECT id, customer_name, customer_code, phone FROM customers WHERE user_id={$user_id} AND status='active' ORDER BY customer_name");
while ($result && ($row = mysqli_fetch_assoc($result))) if (!in_array((int)$row['id'], $linked_customers, true)) $customer_options[] = $row;

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>

<style>
    .partner-form .form-group{margin-bottom:.6rem}
    .partner-form label{margin-bottom:.2rem}
    #partner-list{table-layout:fixed;width:100%}
    #partner-list th,#partner-list td{vertical-align:middle;word-break:break-word}
    #partner-list .partner-amount{white-space:nowrap;text-align:right}
</style>

<?php if ($can_add) { ?>
<?php // Add Partner (button on the list): the form opens in a popup, as Add Vendor does. ?>
<div class="modal fade" id="partner-add-modal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h5 class="modal-title"><i class="fas fa-store mr-1"></i>Add Partner Shop</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <?php if ($message !== '') { ?><div class="alert alert-danger py-2"><?= htmlspecialchars($message); ?></div><?php } ?>
                <p class="text-muted small mb-2">A neighbouring shop you bring products from and give products to. It gets its own <?= htmlspecialchars(supplier_display_text('Supplier')); ?> and Customer record, or uses ones you already have.</p>
                <form method="post" class="partner-form" autocomplete="off">
                    <input type="hidden" name="action" value="create">
                    <div class="row">
                        <div class="col-md-5"><div class="form-group"><label>Shop Name</label><input type="text" name="name" class="form-control" value="<?= htmlspecialchars($form['name']); ?>" placeholder="e.g. Rahim Mobile Corner"></div></div>
                        <div class="col-md-3"><div class="form-group"><label>Phone</label><input type="text" name="phone" class="form-control" inputmode="numeric" value="<?= htmlspecialchars($form['phone']); ?>"></div></div>
                        <div class="col-md-4"><div class="form-group"><label>Address</label><input type="text" name="address" class="form-control" value="<?= htmlspecialchars($form['address']); ?>"></div></div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label>Use existing <?= htmlspecialchars(supplier_display_text('Supplier')); ?> <small class="text-muted">(optional)</small></label>
                                <select name="supplier_id" class="form-control">
                                    <option value="0">Create a new one</option>
                                    <?php foreach ($supplier_options as $option) { ?>
                                        <option value="<?= (int)$option['id']; ?>" <?= (int)$option['id'] === $form['supplier_id'] ? 'selected' : ''; ?>><?= htmlspecialchars($option['supplier_name'] . ($option['supplier_code'] ? ' [' . $option['supplier_code'] . ']' : '') . ($option['phone'] ? ' - ' . $option['phone'] : '')); ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label>Use existing Customer <small class="text-muted">(optional)</small></label>
                                <select name="customer_id" class="form-control">
                                    <option value="0">Create a new one</option>
                                    <?php foreach ($customer_options as $option) { ?>
                                        <option value="<?= (int)$option['id']; ?>" <?= (int)$option['id'] === $form['customer_id'] ? 'selected' : ''; ?>><?= htmlspecialchars($option['customer_name'] . ($option['customer_code'] ? ' [' . $option['customer_code'] . ']' : '') . ($option['phone'] ? ' - ' . $option['phone'] : '')); ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Save Partner</button>
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                </form>
            </div>
        </div>
    </div>
</div>
<?php } ?>

<div class="card">
    <div class="card-header py-2">
        <h3 class="card-title"><i class="fas fa-handshake mr-2"></i>Partner Shops</h3>
        <?php if ($can_add) { ?><div class="card-tools"><button type="button" class="btn btn-primary btn-sm" data-toggle="modal" data-target="#partner-add-modal">Add Partner</button></div><?php } ?>
    </div>
    <div class="card-body">
        <?php if ($list_success !== '') { ?><div class="alert alert-success py-2"><?= htmlspecialchars($list_success); ?></div><?php } ?>
        <table id="partner-list" class="table table-bordered table-striped">
            <colgroup><col style="width:17%"><col style="width:17%"><col style="width:11%"><col style="width:10%"><col style="width:10%"><col style="width:13%"><col style="width:22%"></colgroup>
            <thead>
                <tr>
                    <th>Shop</th>
                    <th>Location</th>
                    <th>Phone</th>
                    <th class="partner-amount">You Owe</th>
                    <th class="partner-amount">They Owe</th>
                    <th class="partner-amount">Balance</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($partners as $partner) { $balance = partner_shop_balances($conn, $user_id, $partner); $share_token = partner_shop_share_token($conn, $user_id, (int)$partner['id']); ?>
                    <tr>
                        <td><a href="partner_ledger.php?id=<?= (int)$partner['id']; ?>"><?= htmlspecialchars($partner['name']); ?></a></td>
                        <td><?= htmlspecialchars(trim((string)$partner['address']) !== '' ? $partner['address'] : '-'); ?></td>
                        <td><?= htmlspecialchars((string)($partner['phone'] ?: '-')); ?></td>
                        <td class="partner-amount"><?= number_format($balance['we_owe'], 2); ?></td>
                        <td class="partner-amount"><?= number_format($balance['they_owe'], 2); ?></td>
                        <td class="partner-amount">
                            <?php if (abs($balance['net']) < 0.005) { ?><span class="badge badge-secondary">Settled</span>
                            <?php } elseif ($balance['net'] > 0) { ?><span class="text-success font-weight-bold">They owe <?= number_format($balance['net'], 2); ?></span>
                            <?php } else { ?><span class="text-danger font-weight-bold">You owe <?= number_format(-$balance['net'], 2); ?></span><?php } ?>
                        </td>
                        <td class="text-nowrap">
                            <a href="partner_ledger.php?id=<?= (int)$partner['id']; ?>" class="btn btn-info btn-sm"><i class="fas fa-book mr-1"></i>Ledger</a>
                            <?php if ($share_token !== '') { ?><button type="button" class="btn btn-success btn-sm partner-share" data-id="<?= (int)$partner['id']; ?>" data-name="<?= htmlspecialchars($partner['name']); ?>" data-url="<?= htmlspecialchars(partner_shop_share_short_url($conn, $user_id, (int)$partner['id'])); ?>" title="Ledger link for the partner: opens without login"><i class="fas fa-share-alt mr-1"></i>Share Link</button><?php } ?>
                            <?php if ($can_add) { ?><button type="button" class="btn btn-warning btn-sm partner-edit" data-id="<?= (int)$partner['id']; ?>" data-name="<?= htmlspecialchars($partner['name']); ?>" data-phone="<?= htmlspecialchars((string)$partner['phone']); ?>" data-address="<?= htmlspecialchars((string)$partner['address']); ?>"><i class="fas fa-edit mr-1"></i>Edit</button><?php } ?>
                        </td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
</div>

<div class="modal fade" id="partner-share-modal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header py-2"><h5 class="modal-title"><i class="fas fa-share-alt mr-1"></i>Ledger Link: <span id="partner_share_name"></span></h5><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>
            <div class="modal-body">
                <p class="small text-muted mb-2">Send this link to the partner. It opens their ledger with the latest entries, and they can print it. No login or password is needed, so share it only with this partner.</p>
                <div class="input-group">
                    <input type="text" id="partner_share_url" class="form-control" readonly>
                    <div class="input-group-append"><button type="button" class="btn btn-primary" id="partner_share_copy"><i class="fas fa-copy mr-1"></i>Copy</button></div>
                </div>
                <div class="mt-3">
                    <a href="#" id="partner_share_open" class="btn btn-outline-secondary btn-sm" target="_blank" rel="noopener"><i class="fas fa-external-link-alt mr-1"></i>Open</a>
                    <a href="#" id="partner_share_whatsapp" class="btn btn-outline-success btn-sm" target="_blank" rel="noopener"><i class="fab fa-whatsapp mr-1"></i>WhatsApp</a>
                </div>
            </div>
            <?php if ($can_add) { ?>
            <form method="post" class="modal-footer py-2 justify-content-between" onsubmit="return confirm('Make a new link? The old link will stop opening.');">
                <input type="hidden" name="action" value="share_renew">
                <input type="hidden" name="id" id="partner_share_id" value="">
                <small class="text-muted">Link sent to the wrong person?</small>
                <button type="submit" class="btn btn-outline-danger btn-sm"><i class="fas fa-sync-alt mr-1"></i>New Link</button>
            </form>
            <?php } ?>
        </div>
    </div>
</div>

<?php if ($can_add) { ?>
<div class="modal fade" id="partner-edit-modal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <form method="post" class="modal-content partner-form" autocomplete="off">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="id" id="partner_edit_id" value="<?= (int)($edit_form['id'] ?? 0); ?>">
            <div class="modal-header py-2"><h5 class="modal-title"><i class="fas fa-edit mr-1"></i>Edit Partner Shop</h5><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>
            <div class="modal-body">
                <?php if ($edit_message !== '') { ?><div class="alert alert-danger py-2"><?= htmlspecialchars($edit_message); ?></div><?php } ?>
                <div class="form-group"><label for="partner_edit_name">Shop Name</label><input type="text" name="name" id="partner_edit_name" class="form-control" required value="<?= htmlspecialchars((string)($edit_form['name'] ?? '')); ?>"></div>
                <div class="form-group"><label for="partner_edit_phone">Phone</label><input type="text" name="phone" id="partner_edit_phone" class="form-control" inputmode="numeric" value="<?= htmlspecialchars((string)($edit_form['phone'] ?? '')); ?>"></div>
                <div class="form-group"><label for="partner_edit_address">Address</label><input type="text" name="address" id="partner_edit_address" class="form-control" value="<?= htmlspecialchars((string)($edit_form['address'] ?? '')); ?>"></div>
                <small class="text-muted">Saved on its <?= htmlspecialchars(supplier_display_text('Supplier')); ?> and Customer record too. Old invoices and purchases keep the old name.</small>
            </div>
            <div class="modal-footer py-2"><button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Update</button></div>
        </form>
    </div>
</div>
<?php } ?>

<?php
$page_script = '<script>$(function(){ if ($.fn.DataTable) $("#partner-list").DataTable({order: [], autoWidth: false, columnDefs: [{targets: -1, orderable: false, searchable: false}], language: {emptyTable: "No Partner Shop yet. Add one above."}});'
    . ' $(document).on("click", ".partner-edit", function(){ var b = $(this); $("#partner_edit_id").val(b.data("id")); $("#partner_edit_name").val(b.attr("data-name")); $("#partner_edit_phone").val(b.attr("data-phone")); $("#partner_edit_address").val(b.attr("data-address")); $("#partner-edit-modal .alert").remove(); $("#partner-edit-modal").modal("show"); });'
    . ' $(document).on("click", ".partner-share", function(){ var b = $(this), url = b.attr("data-url"); $("#partner_share_name").text(b.attr("data-name")); $("#partner_share_url").val(url); $("#partner_share_id").val(b.data("id")); $("#partner_share_open").attr("href", url); $("#partner_share_whatsapp").attr("href", "https://wa.me/?text=" + encodeURIComponent("Your ledger with us: " + url)); $("#partner_share_copy").html("<i class=\"fas fa-copy mr-1\"></i>Copy"); $("#partner-share-modal").modal("show"); });'
    . ' $("#partner_share_copy").on("click", function(){ var input = document.getElementById("partner_share_url"), btn = $(this); input.select(); var done = function(){ btn.html("<i class=\"fas fa-check mr-1\"></i>Copied"); }; if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(input.value).then(done, function(){ document.execCommand("copy"); done(); }); } else { document.execCommand("copy"); done(); } });'
    . ($share_open_id > 0 ? ' $(".partner-share[data-id=' . $share_open_id . ']").first().trigger("click");' : '')
    . ($edit_message !== '' ? ' $("#partner-edit-modal").modal("show");' : '')
    // Add Partner: a failed save opens its popup again with the message; the popup starts at Shop Name.
    . ($message !== '' ? ' $("#partner-add-modal").modal("show");' : '')
    . ' $("#partner-add-modal").on("shown.bs.modal", function(){ $(this).find("[name=name]").trigger("focus"); });'
    . ' });</script>';
require_once '../includes/footer.php';
?>
