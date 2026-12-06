<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/supplier_helper.php';
require_once '../includes/contact_note_helper.php';

$user_id = $_SESSION['user_id'];
$id = (int)$_GET['id'];
$supplier_ids_enabled = supplier_uses_auto_code($conn, $user_id);
ensure_contact_note_column($conn, 'suppliers', 'supplier_note');
if ($supplier_ids_enabled) {
    ensure_supplier_code_column($conn);
    supplier_code_fill_missing($conn, (int)$user_id);
}

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

$sql = "SELECT *
        FROM suppliers
        WHERE id=?
        AND user_id=?";

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param(
    $stmt,
    "ii",
    $id,
    $user_id
);

mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);

$row = mysqli_fetch_assoc($result);

if(!$row){
    die(supplier_display_text("Supplier Not Found"));
}

?>

<style>
    /* Compact form: fits on one screen without scrolling. */
    .vendor-form .form-group{margin-bottom:.6rem}
    .vendor-form label{margin-bottom:.2rem}
</style>

<div class="card">

<div class="card-header py-2">

<h3 class="card-title">
Edit <?= supplier_display_text('Supplier'); ?>
</h3>

</div>

<div class="card-body py-3">

<?php if(isset($_SESSION['error'])){ ?>
    <div class="alert alert-danger py-2">
        <?= htmlspecialchars($_SESSION['error']); ?>
    </div>
    <?php unset($_SESSION['error']); ?>
<?php } ?>

<form method="post" action="update.php" class="vendor-form">

<input type="hidden" name="id" value="<?= (int)$row['id']; ?>">

<div class="row">

    <?php if ($supplier_ids_enabled) { ?>
    <div class="col-md-3">
        <?= supplier_code_field_html($row['supplier_code'] ?? '', supplier_code_list($conn, (int)$user_id, $id)); ?>
    </div>
    <?php } ?>

    <div class="<?= $supplier_ids_enabled ? 'col-md-9' : 'col-12'; ?>">
        <div class="form-group">
            <label><?= supplier_display_text('Supplier'); ?> Name</label>
            <input type="text" name="supplier_name" class="form-control" value="<?= htmlspecialchars($row['supplier_name']); ?>" required>
        </div>
    </div>

    <div class="col-md-6">
        <div class="form-group">
            <label>Phone</label>
            <input type="text" name="phone" class="form-control" value="<?= htmlspecialchars((string)$row['phone']); ?>">
        </div>
    </div>

    <div class="col-md-6">
        <div class="form-group">
            <label>Email</label>
            <input type="email" name="email" class="form-control" value="<?= htmlspecialchars((string)$row['email']); ?>">
        </div>
    </div>

    <div class="col-12">
        <div class="form-group">
            <label>Address</label>
            <textarea name="address" class="form-control" rows="2"><?= htmlspecialchars((string)$row['address']); ?></textarea>
        </div>
    </div>

    <div class="col-12">
        <?= contact_note_field_html('supplier_note', $row['supplier_note'] ?? '', supplier_display_text('Write a note about this supplier')); ?>
    </div>

</div>

<button type="submit" class="btn btn-primary">

Update <?= supplier_display_text('Supplier'); ?>

</button>

<a href="index.php" class="btn btn-secondary">Back</a>

</form>

</div>

</div>

<?php
require_once '../includes/footer.php';
?>
