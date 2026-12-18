<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/product_expiry_helper.php';
require_once '../includes/fifo_inventory_helper.php';
require_once '../includes/product_purchase_details_helper.php';

$user_id = (int)$_SESSION['user_id'];

ensure_product_management_columns($conn);

// Product Settings: Expired Product on / off (admin), and the expired products while it is on.
if(!product_settings_available($conn)){
    header('Location: index.php');
    exit;
}
if(empty($_SESSION['product_settings_csrf'])) $_SESSION['product_settings_csrf'] = bin2hex(random_bytes(32));
$settings_message = $_SESSION['product_settings_message'] ?? '';
unset($_SESSION['product_settings_message']);
if($_SERVER['REQUEST_METHOD'] === 'POST' && is_admin_user()){
    if(hash_equals($_SESSION['product_settings_csrf'], (string)($_POST['csrf'] ?? '')) && save_product_expiry_option($conn, normalize_product_expiry_option($_POST['product_expiry_option'] ?? 'inactive'))
        && product_form_options_save($conn, $user_id, ['purchase_details' => ($_POST['purchase_details_option'] ?? '') === 'active', 'serial' => ($_POST['serial_option'] ?? '') === 'active'])){
        $_SESSION['product_settings_message'] = 'Product settings saved.';
    }else{
        $_SESSION['product_settings_message'] = 'Product settings could not be saved.';
    }
    header('Location: expired.php');
    exit;
}
$expiry_on = is_product_expiry_enabled($conn);
$form_options = product_form_options($conn, $user_id);

$sql = "SELECT
            p.*,
            " . product_live_stock_sql('p') . " AS current_stock,
            c.category_name
        FROM products p
        LEFT JOIN product_categories c
            ON c.id = p.category_id
        WHERE p.user_id=?
        AND p.expired_on IS NOT NULL
        AND p.expired_on <> '0000-00-00'
        AND p.expired_on < CURDATE()
        ORDER BY p.expired_on ASC, p.id DESC";

$stmt = mysqli_prepare($conn, $sql);
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

?>

<?php if($settings_message !== ''){ ?>
<div class="alert alert-<?= strpos($settings_message, 'not') === false ? 'success' : 'danger'; ?>"><?= htmlspecialchars($settings_message); ?></div>
<?php } ?>

<div class="card">
    <div class="card-header">
        <h3 class="card-title"><i class="fas fa-cog mr-2"></i>Product Settings</h3>
    </div>
    <div class="card-body">
        <?php // One option per line: its name, its two choices, and a short note under it. ?>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['product_settings_csrf']); ?>">
            <?php
            $settings_rows = [
                ['key' => 'expiry', 'name' => 'product_expiry_option', 'label' => 'Expired Product', 'on' => $expiry_on, 'yes' => 'Show', 'no' => 'Hide',
                    'note' => 'Show: Add / Edit Product has "Expiry on", and the expired products are listed below. Hide (default): "Expiry on" is hidden.'],
                ['key' => 'purchase_details', 'name' => 'purchase_details_option', 'label' => 'Purchase Details', 'on' => !empty($form_options['purchase_details']), 'yes' => 'Show', 'no' => 'Hide',
                    'note' => 'Show: the Purchase Details switch on Add / Edit Product. Hide (default): left out (a product that already has details still shows it on Edit).'],
                ['key' => 'serial', 'name' => 'serial_option', 'label' => 'Product Serial / Warranty', 'on' => !empty($form_options['serial']), 'yes' => 'Show', 'no' => 'Hide',
                    'note' => 'Show: the Product Serial / Warranty switch on Add / Edit Product. Hide (default): left out (a product that already uses serials still shows it on Edit).'],
            ];
            foreach ($settings_rows as $setting) { ?>
            <div class="d-flex flex-wrap align-items-center py-2 border-bottom" style="gap:14px">
                <strong style="min-width:220px"><?= htmlspecialchars($setting['label']); ?></strong>
                <div class="custom-control custom-radio custom-control-inline mr-0">
                    <input type="radio" class="custom-control-input" id="<?= $setting['key'] === 'expiry' ? 'expiry_active' : $setting['key'] . '_show'; ?>" name="<?= $setting['name']; ?>" value="active" <?= $setting['on'] ? 'checked' : ''; ?> <?= is_admin_user() ? '' : 'disabled'; ?>>
                    <label class="custom-control-label" for="<?= $setting['key'] === 'expiry' ? 'expiry_active' : $setting['key'] . '_show'; ?>"><?= $setting['yes']; ?></label>
                </div>
                <div class="custom-control custom-radio custom-control-inline">
                    <input type="radio" class="custom-control-input" id="<?= $setting['key'] === 'expiry' ? 'expiry_inactive' : $setting['key'] . '_hide'; ?>" name="<?= $setting['name']; ?>" value="inactive" <?= $setting['on'] ? '' : 'checked'; ?> <?= is_admin_user() ? '' : 'disabled'; ?>>
                    <label class="custom-control-label" for="<?= $setting['key'] === 'expiry' ? 'expiry_inactive' : $setting['key'] . '_hide'; ?>"><?= $setting['no']; ?></label>
                </div>
                <small class="text-muted w-100" style="margin-top:-8px"><?= htmlspecialchars($setting['note']); ?></small>
            </div>
            <?php } ?>
            <?php if(is_admin_user()){ ?><button type="submit" class="btn btn-primary btn-sm mt-3"><i class="fas fa-save mr-1"></i>Save</button><?php } ?>
        </form>
    </div>
</div>

<?php if($expiry_on){ ?>
<div class="card">

    <div class="card-header">

        <h3 class="card-title">
            <i class="fas fa-calendar-times mr-2"></i>
            Expired Product
        </h3>

    </div>

    <div class="card-body">

        <table
            id="example1"
            class="table table-bordered table-striped">

            <thead>
            <tr>
                <th>Product</th>
                <th>Category</th>
                <th>Code</th>
                <th>Purchase</th>
                <th>Sale</th>
                <th>Expired on</th>
                <th>Stock</th>
                <th>Status</th>
            </tr>
            </thead>

            <tbody>

            <?php while($row = mysqli_fetch_assoc($result)){ ?>

            <tr>
                <td><?= htmlspecialchars($row['product_name']); ?></td>
                <td><?= htmlspecialchars($row['category_name']); ?></td>
                <td><?= htmlspecialchars($row['sku']); ?></td>
                <td>BDT <?= number_format((float)$row['purchase_price'], 2); ?></td>
                <td>BDT <?= number_format((float)$row['sale_price'], 2); ?></td>
                <td><?= htmlspecialchars(app_date($row['expired_on'] ?? '')); ?></td>
                <td><?= number_format((float)$row['current_stock'], 0); ?></td>
                <td>
                    <?php if($row['status'] == 'active'){ ?>
                        <span class="badge badge-success">Active</span>
                    <?php }else{ ?>
                        <span class="badge badge-danger">Inactive</span>
                    <?php } ?>
                </td>
            </tr>

            <?php } ?>

            </tbody>

        </table>

    </div>

</div>
<?php } ?>

<?php
require_once '../includes/footer.php';
?>
