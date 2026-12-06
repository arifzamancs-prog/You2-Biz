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
    #partner-list .partner-amount{width:1%;white-space:nowrap;text-align:right}
</style>

<?php if ($can_add) { ?>
<div class="card <?= $message === '' && $partners ? 'collapsed-card' : ''; ?>">
    <div class="card-header py-2">
        <h3 class="card-title"><i class="fas fa-store mr-2"></i>Add Partner Shop</h3>
        <div class="card-tools"><button type="button" class="btn btn-tool" data-card-widget="collapse" title="Show / hide"><i class="fas fa-<?= $message === '' && $partners ? 'plus' : 'minus'; ?>"></i></button></div>
    </div>
    <div class="card-body py-3">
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
            <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Save Partner Shop</button>
        </form>
    </div>
</div>
<?php } ?>

<div class="card">
    <div class="card-header py-2"><h3 class="card-title"><i class="fas fa-handshake mr-2"></i>Partner Shops</h3></div>
    <div class="card-body">
        <table id="partner-list" class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th>Shop</th>
                    <th>Phone</th>
                    <th class="partner-amount">You Owe</th>
                    <th class="partner-amount">They Owe</th>
                    <th class="partner-amount">Balance</th>
                    <th style="width:1%">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($partners as $partner) { $balance = partner_shop_balances($conn, $user_id, $partner); ?>
                    <tr>
                        <td><a href="partner_ledger.php?id=<?= (int)$partner['id']; ?>"><?= htmlspecialchars($partner['name']); ?></a><?php if ($partner['address']) { ?><small class="d-block text-muted"><?= htmlspecialchars($partner['address']); ?></small><?php } ?></td>
                        <td><?= htmlspecialchars((string)($partner['phone'] ?: '-')); ?></td>
                        <td class="partner-amount"><?= number_format($balance['we_owe'], 2); ?></td>
                        <td class="partner-amount"><?= number_format($balance['they_owe'], 2); ?></td>
                        <td class="partner-amount">
                            <?php if (abs($balance['net']) < 0.005) { ?><span class="badge badge-secondary">Settled</span>
                            <?php } elseif ($balance['net'] > 0) { ?><span class="text-success font-weight-bold">They owe <?= number_format($balance['net'], 2); ?></span>
                            <?php } else { ?><span class="text-danger font-weight-bold">You owe <?= number_format(-$balance['net'], 2); ?></span><?php } ?>
                        </td>
                        <td class="text-nowrap"><a href="partner_ledger.php?id=<?= (int)$partner['id']; ?>" class="btn btn-info btn-sm"><i class="fas fa-book mr-1"></i>Ledger</a></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
</div>

<?php
$page_script = '<script>$(function(){ if ($.fn.DataTable) $("#partner-list").DataTable({order: [], autoWidth: false, language: {emptyTable: "No Partner Shop yet. Add one above."}}); });</script>';
require_once '../includes/footer.php';
?>
