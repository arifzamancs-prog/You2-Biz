<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/branch_helper.php';
require_once '../includes/branch_delete_guard.php';

require_admin_user();

$user_id = (int)$_SESSION['user_id'];
require_company_multi_branch($conn, $user_id);
ensure_head_office_branch($conn, $user_id);
remove_empty_reserved_warehouse_branches($conn, $user_id);
ensure_branch_brand_tables($conn);

function branch_manage_redirect($message, $type = 'success')
{
    $_SESSION['branch_manage_message'] = $message;
    $_SESSION['branch_manage_message_type'] = $type;
    // Brand messages show in the Brands card, branch messages in the branch list.
    $_SESSION['branch_manage_message_scope'] = $GLOBALS['branch_manage_scope'] ?? 'branch';
    header('Location: branch_manage.php');
    exit;
}

// Brands are turned on by Super Admin (Inventory & Sales / Fashion retail with Multi Branch).
$brands_enabled = branch_brands_enabled($conn, $user_id);

// A brand logo from the upload field: '' when none was chosen.
function branch_brand_logo_upload($user_id)
{
    if (empty($_FILES['brand_logo']['name']) || (int)$_FILES['brand_logo']['error'] === UPLOAD_ERR_NO_FILE) return '';
    if ((int)$_FILES['brand_logo']['error'] !== UPLOAD_ERR_OK) branch_manage_redirect('Brand logo upload failed.', 'danger');
    $image_info = @getimagesize($_FILES['brand_logo']['tmp_name']);
    $extension = strtolower(pathinfo((string)$_FILES['brand_logo']['name'], PATHINFO_EXTENSION));
    if (!$image_info || !in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true) || (int)$_FILES['brand_logo']['size'] > 2 * 1024 * 1024) {
        branch_manage_redirect('Upload a valid image logo (JPG, PNG, GIF, or WebP; maximum 2 MB).', 'danger');
    }
    $directory = '../uploads/brands/' . (int)$user_id;
    if (!is_dir($directory) && !mkdir($directory, 0755, true)) branch_manage_redirect('Could not create the logo upload directory.', 'danger');
    $filename = 'brand_' . bin2hex(random_bytes(8)) . '.' . $extension;
    if (!move_uploaded_file($_FILES['brand_logo']['tmp_name'], $directory . '/' . $filename)) branch_manage_redirect('Brand logo upload failed.', 'danger');
    return 'uploads/brands/' . (int)$user_id . '/' . $filename;
}

function branch_brand_logo_delete($logo_path, $user_id)
{
    $logo_path = (string)$logo_path;
    // Only this company's own brand logos are removed.
    if ($logo_path !== '' && strpos($logo_path, 'uploads/brands/' . (int)$user_id . '/') === 0 && strpos($logo_path, '..') === false) {
        @unlink(dirname(__DIR__) . '/' . $logo_path);
    }
}

$brand_action = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['action'] ?? '') : '';
if (in_array($brand_action, ['add_brand', 'edit_brand', 'delete_brand'], true)) $GLOBALS['branch_manage_scope'] = 'brand';
if (in_array($brand_action, ['add_brand', 'edit_brand', 'delete_brand'], true) && !$brands_enabled) {
    branch_manage_redirect('Brands are not active for this company.', 'danger');
}

if ($brand_action === 'add_brand') {
    $brand_name = trim((string)($_POST['brand_name'] ?? ''));
    if ($brand_name === '' || mb_strlen($brand_name) > 150) branch_manage_redirect('Brand name is required (up to 150 characters).', 'danger');
    $duplicate = mysqli_prepare($conn, 'SELECT id FROM branch_brands WHERE user_id=? AND brand_name=? LIMIT 1');
    mysqli_stmt_bind_param($duplicate, 'is', $user_id, $brand_name);
    mysqli_stmt_execute($duplicate);
    if (mysqli_fetch_assoc(mysqli_stmt_get_result($duplicate))) branch_manage_redirect('A brand with this name already exists.', 'danger');
    $logo_path = branch_brand_logo_upload($user_id);
    $stmt = mysqli_prepare($conn, "INSERT INTO branch_brands (user_id, brand_name, logo_path, status) VALUES (?, ?, ?, 'active')");
    mysqli_stmt_bind_param($stmt, 'iss', $user_id, $brand_name, $logo_path);
    if (mysqli_stmt_execute($stmt)) branch_manage_redirect('New brand added successfully.');
    branch_brand_logo_delete($logo_path, $user_id);
    branch_manage_redirect('The brand could not be saved.', 'danger');
}

if ($brand_action === 'edit_brand') {
    $brand_id = (int)($_POST['brand_id'] ?? 0);
    $brand_name = trim((string)($_POST['brand_name'] ?? ''));
    $current = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, logo_path FROM branch_brands WHERE id=' . $brand_id . ' AND user_id=' . $user_id . ' LIMIT 1'));
    if (!$current) branch_manage_redirect('Brand not found.', 'danger');
    if ($brand_name === '' || mb_strlen($brand_name) > 150) branch_manage_redirect('Brand name is required (up to 150 characters).', 'danger');
    $duplicate = mysqli_prepare($conn, 'SELECT id FROM branch_brands WHERE user_id=? AND brand_name=? AND id<>? LIMIT 1');
    mysqli_stmt_bind_param($duplicate, 'isi', $user_id, $brand_name, $brand_id);
    mysqli_stmt_execute($duplicate);
    if (mysqli_fetch_assoc(mysqli_stmt_get_result($duplicate))) branch_manage_redirect('A brand with this name already exists.', 'danger');
    $logo_path = (string)($current['logo_path'] ?? '');
    $new_logo = branch_brand_logo_upload($user_id);
    if ($new_logo !== '' || !empty($_POST['remove_logo'])) {
        branch_brand_logo_delete($logo_path, $user_id);
        $logo_path = $new_logo;
    }
    $stmt = mysqli_prepare($conn, 'UPDATE branch_brands SET brand_name=?, logo_path=? WHERE id=? AND user_id=?');
    mysqli_stmt_bind_param($stmt, 'ssii', $brand_name, $logo_path, $brand_id, $user_id);
    if (mysqli_stmt_execute($stmt)) branch_manage_redirect('Brand updated successfully.');
    branch_manage_redirect('The brand could not be updated.', 'danger');
}

if ($brand_action === 'delete_brand') {
    $brand_id = (int)($_POST['brand_id'] ?? 0);
    $current = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, logo_path FROM branch_brands WHERE id=' . $brand_id . ' AND user_id=' . $user_id . ' LIMIT 1'));
    if (!$current) branch_manage_redirect('Brand not found.', 'danger');
    $used = (int)mysqli_fetch_row(mysqli_query($conn, 'SELECT COUNT(*) FROM branches WHERE user_id=' . $user_id . ' AND brand_id=' . $brand_id))[0];
    if ($used > 0) branch_manage_redirect('This brand is used by ' . $used . ' branch' . ($used === 1 ? '' : 'es') . '. Move them to another brand first.', 'danger');
    mysqli_query($conn, 'DELETE FROM branch_brands WHERE id=' . $brand_id . ' AND user_id=' . $user_id);
    branch_brand_logo_delete($current['logo_path'] ?? '', $user_id);
    branch_manage_redirect('Brand deleted.');
}


if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? 'branch') === 'branch') {
    $branch_id = (int)($_POST['branch_id'] ?? 0);
    $branch_name = trim((string)($_POST['branch_name'] ?? ''));
    $branch_code = strtoupper(trim((string)($_POST['branch_code'] ?? '')));
    $address = trim((string)($_POST['address'] ?? ''));
    $phone = trim((string)($_POST['phone'] ?? ''));
    $brand_id = (int)($_POST['brand_id'] ?? 0);

    if ($branch_name === '') {
        branch_manage_redirect('Branch name is required.', 'danger');
    }
    if ($branch_code === '' || !preg_match('/^[A-Z0-9_-]{2,50}$/', $branch_code)) {
        branch_manage_redirect('Branch code is required and may contain only letters, numbers, hyphens, or underscores.', 'danger');
    }

    if ($branch_code === 'HO') {
        branch_manage_redirect('Branch code HO is reserved for Head Office.', 'danger');
    }

    if ($branch_id === 0 && branch_name_is_reserved($branch_name)) {
        branch_manage_redirect('Main Warehouse is managed automatically at Head Office and cannot be created as a branch.', 'danger');
    }

    if ($phone === '') {
        branch_manage_redirect('Phone number is required.', 'danger');
    }

    if ($brand_id > 0) {
        $brand_check = mysqli_prepare($conn, "SELECT id FROM branch_brands WHERE id=? AND user_id=? AND status='active' LIMIT 1");
        mysqli_stmt_bind_param($brand_check, 'ii', $brand_id, $user_id);
        mysqli_stmt_execute($brand_check);
        if (!mysqli_fetch_assoc(mysqli_stmt_get_result($brand_check))) branch_manage_redirect('Select a valid active brand.', 'danger');
    }

    if ($branch_id > 0) {
        $head_office_stmt = mysqli_prepare($conn, 'SELECT is_head_office, branch_name, brand_id, branch_code FROM branches WHERE id=? AND user_id=? LIMIT 1');
        mysqli_stmt_bind_param($head_office_stmt, 'ii', $branch_id, $user_id);
        mysqli_stmt_execute($head_office_stmt);
        $branch_record = mysqli_fetch_assoc(mysqli_stmt_get_result($head_office_stmt));
        if (!$branch_record) {
            branch_manage_redirect('Branch not found.', 'danger');
        }
        // Head Office address and phone come from My Profile; it is not edited here.
        if ((int)$branch_record['is_head_office'] === 1) {
            branch_manage_redirect('Head Office address and phone are changed from My Profile.', 'danger');
        }
        // Main Warehouse is a system location. Its inventory lookup relies on
        // the fixed name, but its operational details and code remain editable.
        // Main Warehouse keeps its fixed name; its code, address and phone stay editable.
        if (branch_name_is_reserved((string)$branch_record['branch_name'])) $branch_name = (string)$branch_record['branch_name'];
        $code_check = mysqli_prepare($conn, 'SELECT id FROM branches WHERE user_id=? AND branch_code=? AND id<>? LIMIT 1');
        mysqli_stmt_bind_param($code_check, 'isi', $user_id, $branch_code, $branch_id); mysqli_stmt_execute($code_check);
        if (mysqli_fetch_assoc(mysqli_stmt_get_result($code_check))) branch_manage_redirect('This branch code is already in use.', 'danger');
        $stmt = mysqli_prepare(
            $conn,
            'UPDATE branches SET branch_name=?, branch_code=?, address=?, phone=?, brand_id=? WHERE id=? AND user_id=?'
        );
        $brand_value = branch_is_fixed_location($branch_record) ? null : ($brands_enabled ? ($brand_id > 0 ? $brand_id : null) : ($branch_record['brand_id'] !== null ? (int)$branch_record['brand_id'] : null));
        mysqli_stmt_bind_param($stmt, 'ssssiii', $branch_name, $branch_code, $address, $phone, $brand_value, $branch_id, $user_id);
        if (mysqli_stmt_execute($stmt)) {
            branch_manage_redirect('Branch updated successfully.');
        }
    } else {
        $code_check = mysqli_prepare($conn, 'SELECT id FROM branches WHERE user_id=? AND branch_code=? LIMIT 1');
        mysqli_stmt_bind_param($code_check, 'is', $user_id, $branch_code); mysqli_stmt_execute($code_check);
        if (mysqli_fetch_assoc(mysqli_stmt_get_result($code_check))) branch_manage_redirect('This branch code is already in use.', 'danger');
        $stmt = mysqli_prepare(
            $conn,
            "INSERT INTO branches (user_id, brand_id, branch_name, branch_code, address, phone, status)
             VALUES (?, ?, ?, ?, ?, ?, 'active')"
        );
        $brand_value = $brand_id > 0 ? $brand_id : null;
        mysqli_stmt_bind_param($stmt, 'iissss', $user_id, $brand_value, $branch_name, $branch_code, $address, $phone);
        if (mysqli_stmt_execute($stmt)) {
            branch_manage_redirect('New branch created successfully.');
        }
    }

    branch_manage_redirect('A branch with this name already exists.', 'danger');
}

if (isset($_GET['delete'])) {
    $branch_id = (int)$_GET['delete'];
    $head_stmt = mysqli_prepare($conn, 'SELECT is_head_office, branch_name FROM branches WHERE id=? AND user_id=? LIMIT 1');
    mysqli_stmt_bind_param($head_stmt, 'ii', $branch_id, $user_id);
    mysqli_stmt_execute($head_stmt);
    $branch = mysqli_fetch_assoc(mysqli_stmt_get_result($head_stmt));

    if (!$branch) {
        branch_manage_redirect('Branch not found.', 'danger');
    }

    if (branch_is_fixed_location($branch)) {
        branch_manage_redirect('Head Office and Main Warehouse cannot be deleted.', 'danger');
    }

    mysqli_begin_transaction($conn);
    mysqli_query($conn, 'SELECT id FROM branches WHERE id=' . $branch_id . ' AND user_id=' . $user_id . ' FOR UPDATE');
    mysqli_query($conn, 'SELECT id FROM wallets WHERE branch_id=' . $branch_id . ' FOR UPDATE');
    $block_reason = branch_delete_block_reason($conn, $branch_id);
    if ($block_reason !== '') {
        mysqli_rollback($conn);
        branch_manage_redirect($block_reason, 'danger');
    }

    try {
    $wallet_delete = mysqli_prepare($conn, 'DELETE FROM wallets WHERE branch_id=? AND user_id=? AND is_system IN (1,2) AND balance=0');
    mysqli_stmt_bind_param($wallet_delete, 'ii', $branch_id, $user_id);
    if (!mysqli_stmt_execute($wallet_delete)) throw new RuntimeException('Cannot remove unused default wallet.');
    $delete = mysqli_prepare($conn, 'DELETE FROM branches WHERE id=? AND user_id=?');
    mysqli_stmt_bind_param($delete, 'ii', $branch_id, $user_id);
    if (!mysqli_stmt_execute($delete) || mysqli_stmt_affected_rows($delete) !== 1) throw new RuntimeException('Cannot delete branch.');
    mysqli_commit($conn);
    } catch (Throwable $error) {
        mysqli_rollback($conn);
        error_log('Branch deletion: ' . $error->getMessage());
        branch_manage_redirect('Branch could not be deleted. Please try again.', 'danger');
    }
    branch_manage_redirect('Branch deleted successfully.');
}

$message = $_SESSION['branch_manage_message'] ?? '';
$message_type = $_SESSION['branch_manage_message_type'] ?? 'success';
$message_scope = $_SESSION['branch_manage_message_scope'] ?? 'branch';
unset($_SESSION['branch_manage_message'], $_SESSION['branch_manage_message_type'], $_SESSION['branch_manage_message_scope']);

$edit_branch = null;
if (isset($_GET['edit'])) {
    $branch_id = (int)$_GET['edit'];
    $stmt = mysqli_prepare($conn, 'SELECT * FROM branches WHERE id=? AND user_id=? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 'ii', $branch_id, $user_id);
    mysqli_stmt_execute($stmt);
    $edit_branch = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    if ($edit_branch && (int)$edit_branch['is_head_office'] === 1) $edit_branch = null;
}
$edit_branch_is_fixed = $edit_branch && branch_is_fixed_location($edit_branch);

$brands = mysqli_query($conn, "SELECT bb.*, (SELECT COUNT(*) FROM branches b WHERE b.user_id=bb.user_id AND b.brand_id=bb.id) AS branch_count FROM branch_brands bb WHERE bb.user_id=" . $user_id . " ORDER BY bb.brand_name ASC");
$edit_brand = null;
if ($brands_enabled && isset($_GET['edit_brand'])) {
    $edit_brand = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM branch_brands WHERE id=' . (int)$_GET['edit_brand'] . ' AND user_id=' . $user_id . ' LIMIT 1')) ?: null;
}
$branches = mysqli_query(
    $conn,
    "SELECT b.*, bb.brand_name, bb.logo_path FROM branches b LEFT JOIN branch_brands bb ON bb.id=b.brand_id AND bb.user_id=b.user_id WHERE b.user_id=" . $user_id . " ORDER BY CASE WHEN b.is_head_office=1 THEN 0 WHEN b.branch_name='Main Warehouse' THEN 1 ELSE 2 END ASC, b.id DESC"
);

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>

<?php if ($brands_enabled) { ?>
<div class="card card-outline card-info" id="brands-card">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-copyright mr-2 text-info"></i>Brands</h3></div>
    <div class="card-body">
        <?php if ($message && $message_scope === 'brand') { ?><div class="alert alert-<?= htmlspecialchars($message_type); ?> py-2"><?= htmlspecialchars($message); ?></div><?php } ?>
        <p class="text-muted small mb-3">Each branch can sell under its own brand: its invoices, money receipts and sales returns print the brand name and logo instead of the company's. Head Office and Main Warehouse keep the company name.</p>
        <form method="post" enctype="multipart/form-data" class="row align-items-end" id="brand-form">
            <input type="hidden" name="action" value="<?= $edit_brand ? 'edit_brand' : 'add_brand'; ?>">
            <?php if ($edit_brand) { ?><input type="hidden" name="brand_id" value="<?= (int)$edit_brand['id']; ?>"><?php } ?>
            <div class="col-md-4 form-group mb-md-0"><label for="brand_name"><?= $edit_brand ? 'Edit Brand' : 'Add New Brand'; ?></label><input type="text" id="brand_name" name="brand_name" class="form-control" maxlength="150" required placeholder="Brand name" value="<?= htmlspecialchars((string)($edit_brand['brand_name'] ?? '')); ?>"></div>
            <div class="col-md-4 form-group mb-md-0">
                <label for="brand_logo">Logo <small class="text-muted">(optional, up to 2 MB)</small></label>
                <input type="file" id="brand_logo" name="brand_logo" class="form-control-file" accept="image/png,image/jpeg,image/gif,image/webp">
                <?php if ($edit_brand && !empty($edit_brand['logo_path'])) { ?>
                    <div class="custom-control custom-checkbox mt-1"><input type="checkbox" class="custom-control-input" id="remove_logo" name="remove_logo" value="1"><label class="custom-control-label font-weight-normal" for="remove_logo">Remove current logo</label></div>
                <?php } ?>
            </div>
            <div class="col-md-4">
                <button type="submit" class="btn btn-<?= $edit_brand ? 'primary' : 'success'; ?>"><i class="fas fa-<?= $edit_brand ? 'save' : 'plus'; ?> mr-1"></i><?= $edit_brand ? 'Update Brand' : 'Add Brand'; ?></button>
                <?php if ($edit_brand) { ?><a href="branch_manage.php" class="btn btn-secondary ml-1">Cancel</a><?php } ?>
            </div>
        </form>
        <div class="table-responsive mt-3">
            <table class="table table-sm table-bordered mb-0">
                <thead><tr><th style="width:70px;">Logo</th><th>Brand</th><th style="width:110px;">Branches</th><th class="text-center" style="width:110px;">Action</th></tr></thead>
                <tbody>
                <?php mysqli_data_seek($brands, 0); $has_brand = false; while ($brand = mysqli_fetch_assoc($brands)) { $has_brand = true; ?>
                    <tr>
                        <td class="text-center"><?php if (!empty($brand['logo_path'])) { ?><img src="../<?= htmlspecialchars($brand['logo_path']); ?>" alt="<?= htmlspecialchars($brand['brand_name']); ?>" style="width:32px;height:32px;object-fit:contain"><?php } else { ?><span class="text-muted">-</span><?php } ?></td>
                        <td><?= htmlspecialchars($brand['brand_name']); ?></td>
                        <td><?= (int)$brand['branch_count']; ?></td>
                        <td class="text-center text-nowrap">
                            <a href="branch_manage.php?edit_brand=<?= (int)$brand['id']; ?>#brand-form" class="btn btn-sm btn-warning" title="Edit brand"><i class="fas fa-edit"></i></a>
                            <?php if ((int)$brand['branch_count'] === 0) { ?>
                                <form method="post" class="d-inline brand-delete-form"><input type="hidden" name="action" value="delete_brand"><input type="hidden" name="brand_id" value="<?= (int)$brand['id']; ?>"><button type="submit" class="btn btn-sm btn-danger ml-1" title="Delete brand"><i class="fas fa-trash"></i></button></form>
                            <?php } else { ?>
                                <span title="Used by a branch: move the branch to another brand first."><button type="button" class="btn btn-sm btn-danger ml-1" disabled><i class="fas fa-trash"></i></button></span>
                            <?php } ?>
                        </td>
                    </tr>
                <?php } ?>
                <?php if (!$has_brand) { ?><tr><td colspan="4" class="text-muted text-center">No brand added yet. Add a brand, then choose it on each branch.</td></tr><?php } ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php } ?>

<div class="row">
    <div class="col-lg-4">
        <div class="card card-primary card-outline" id="branch-editor">
            <div class="card-header">
                <h3 class="card-title"><?= $edit_branch ? 'Edit Branch' : 'Add New Branch'; ?></h3>
            </div>
            <form method="post" action="branch_manage.php" id="branch-form">
                <div class="card-body">
                    <input type="hidden" name="action" value="branch">
                    <input type="hidden" name="branch_id" value="<?= (int)($edit_branch['id'] ?? 0); ?>">
                    <?php if ($brands_enabled && $edit_branch_is_fixed) { ?>
                    <div class="form-group">
                        <label for="fixed_brand">Brand Name</label>
                        <input type="text" class="form-control" id="fixed_brand" value="All Brand" readonly>
                    </div>
                    <?php } elseif ($brands_enabled) { ?>
                    <div class="form-group">
                        <label for="brand_id">Brand Name</label>
                        <select class="form-control" id="brand_id" name="brand_id">
                            <option value="">No brand (company name)</option>
                            <?php mysqli_data_seek($brands, 0); while ($brand = mysqli_fetch_assoc($brands)) { ?>
                                <option value="<?= (int)$brand['id']; ?>" <?= (int)($edit_branch['brand_id'] ?? 0) === (int)$brand['id'] ? 'selected' : ''; ?>><?= htmlspecialchars($brand['brand_name']); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <?php } ?>
                    <div class="form-group">
                        <label for="branch_name">Branch Name</label>
                        <input type="text" class="form-control" id="branch_name" name="branch_name" maxlength="150" required value="<?= htmlspecialchars($edit_branch['branch_name'] ?? ''); ?>" placeholder="e.g. Gulshan Branch" <?= $edit_branch && branch_name_is_reserved((string)$edit_branch['branch_name']) ? 'readonly' : ''; ?>>
                        <?php if ($edit_branch && branch_name_is_reserved((string)$edit_branch['branch_name'])) { ?><small class="text-muted">Main Warehouse name is system-managed; its code can be changed. Address and phone follow My Profile until you change them here.</small><?php } ?>
                    </div>
                    <div class="form-group">
                        <label for="branch_code">Branch Code</label>
                        <input type="text" class="form-control text-uppercase" id="branch_code" name="branch_code" maxlength="50" pattern="[A-Za-z0-9_-]{2,50}" required value="<?= htmlspecialchars($edit_branch['branch_code'] ?? ''); ?>" placeholder="e.g. GLS-01">
                        <small class="text-muted">Must be unique within your company. Use letters, numbers, hyphens, or underscores.</small>
                    </div>
                    <div class="form-group">
                        <label for="address">Address <small class="text-muted">(Optional)</small></label>
                        <textarea class="form-control" id="address" name="address" rows="2" maxlength="255"><?= htmlspecialchars($edit_branch['address'] ?? ''); ?></textarea>
                    </div>
                    <div class="form-group mb-0">
                        <label for="phone">Phone <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="phone" name="phone" maxlength="50" required value="<?= htmlspecialchars($edit_branch['phone'] ?? ''); ?>">
                    </div>
                </div>
                <div class="card-footer bg-white">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i><?= $edit_branch ? 'Update Branch' : 'Create Branch'; ?></button>
                    <?php if ($edit_branch) { ?><a href="branch_manage.php" class="btn btn-default">Cancel</a><?php } ?>
                </div>
            </form>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title"><i class="fas fa-code-branch mr-2 text-primary"></i>Branch Management</h3>
            </div>
            <div class="card-body">
                <?php if ($message && $message_scope !== 'brand') { ?><div class="alert alert-<?= htmlspecialchars($message_type); ?>"><?= htmlspecialchars($message); ?></div><?php } ?>
                <div class="table-responsive">
                    <table id="branch-management-table" class="table table-bordered table-hover mb-0">
                        <thead><tr><?php if ($brands_enabled) { ?><th>Brand</th><?php } ?><th>Branch</th><th>Branch Code</th><th>Address</th><th>Phone</th><th class="text-center" style="width: 145px;">Action</th></tr></thead>
                        <tbody>
                        <?php while ($row = mysqli_fetch_assoc($branches)) { ?>
                            <tr>
                                <?php if ($brands_enabled) { ?><td><?php if (branch_is_fixed_location($row)) { ?><strong>All Brand</strong><?php } else { ?><?php if (!empty($row['logo_path'])) { ?><img src="../<?= htmlspecialchars($row['logo_path']); ?>" alt="" style="width:28px;height:28px;object-fit:contain" class="mr-1"><?php } ?><strong><?= htmlspecialchars($row['brand_name'] ?: '-'); ?></strong><?php } ?></td><?php } ?>
                                <td><strong><?= htmlspecialchars($row['branch_name']); ?></strong><?php if ((int)$row['is_head_office'] === 1) { ?><span class="badge badge-primary ml-2">Default</span><?php } ?></td>
                                <td><code><?= htmlspecialchars($row['branch_code'] ?: '-'); ?></code></td>
                                <td><?= htmlspecialchars($row['address'] ?: '-'); ?></td>
                                <td><?= htmlspecialchars($row['phone'] ?: '-'); ?></td>
                                <td class="text-center">
                                    <?php if ((int)$row['is_head_office'] === 1) { ?>
                                        <a href="../profile/index.php" class="small text-muted" title="Head Office address and phone are changed from My Profile">My Profile</a>
                                    <?php } else { ?>
                                        <a href="branch_manage.php?edit=<?= (int)$row['id']; ?>" class="btn btn-sm btn-warning" title="Edit"><i class="fas fa-edit"></i></a>
                                    <?php } ?>
                                    <?php if (!branch_is_fixed_location($row)) { $block_reason = branch_delete_block_reason($conn, (int)$row['id']); ?>
                                        <?php if ($block_reason !== '') { ?><span title="<?= htmlspecialchars($block_reason); ?>"><button type="button" class="btn btn-sm btn-danger ml-1" disabled aria-label="Delete unavailable: linked records exist"><i class="fas fa-trash"></i></button></span>
                                        <?php } else { ?><a href="branch_manage.php?delete=<?= (int)$row['id']; ?>" class="btn btn-sm btn-danger ml-1" title="Delete" data-ajax-action-link="true" data-ajax-remove="true" data-confirm="Delete this branch?"><i class="fas fa-trash"></i></a><?php } ?>
                                    <?php } ?>
                                </td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
$page_script = '<script src="../assets/js/ajax_page_actions.js?v=' . filemtime(__DIR__ . '/../assets/js/ajax_page_actions.js') . '"></script>';
// Brands without a page reload: add, edit, delete and the Edit / Cancel links load the page in
// the background and swap the Brands card, each branch form's brand list and the branch table.
$page_script .= <<<'HTML'
<script>
(function () {
    var card = document.getElementById('brands-card');
    if (!card || !window.fetch || !window.DOMParser) return;
    var busy = false;
    function swap(html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var newCard = doc.getElementById('brands-card');
        if (!newCard) { window.location.href = 'branch_manage.php'; return; }
        card.innerHTML = newCard.innerHTML;
        var select = document.getElementById('brand_id'), newSelect = doc.getElementById('brand_id');
        if (select && newSelect) {
            var keep = select.value;
            select.innerHTML = newSelect.innerHTML;
            if (Array.prototype.some.call(select.options, function (o) { return o.value === keep; })) select.value = keep;
        }
        var body = document.querySelector('#branch-management-table tbody'), newBody = doc.querySelector('#branch-management-table tbody');
        if (body && newBody) body.innerHTML = newBody.innerHTML;
    }
    function load(url, options) {
        if (busy) return;
        busy = true;
        card.style.opacity = '0.6';
        fetch(url, Object.assign({credentials: 'same-origin'}, options || {}))
            .then(function (response) { return response.text(); })
            .then(swap)
            .catch(function () { window.location.href = url; })
            .then(function () { busy = false; card.style.opacity = ''; });
    }
    card.addEventListener('submit', function (event) {
        var form = event.target;
        if (form.classList.contains('brand-delete-form') && !confirm('Delete this brand?')) { event.preventDefault(); return; }
        event.preventDefault();
        load('branch_manage.php', {method: 'POST', body: new FormData(form)});
    });
    card.addEventListener('click', function (event) {
        var link = event.target.closest('a[href^="branch_manage.php"]');
        if (!link) return;
        event.preventDefault();
        load(link.getAttribute('href').replace(/#.*$/, ''));
        card.scrollIntoView({behavior: 'smooth', block: 'start'});
    });
})();
</script>
HTML;
$page_script .= <<<'HTML'
<script>
document.addEventListener('ajax-page-action-complete', function(event){
    var detail = event.detail;
    if (!detail || !detail.source || detail.source.id !== 'branch-form') return;
    var source = new DOMParser().parseFromString(detail.result.html || '', 'text/html');
    var updatedTable = source.querySelector('#branch-management-table');
    var updatedEditor = source.querySelector('#branch-editor');
    var table = document.getElementById('branch-management-table');
    var editor = document.getElementById('branch-editor');
    if (!updatedTable || !updatedEditor || !table || !editor) {
        window.showAjaxActionMessage('Branch saved, but the list could not be refreshed. Please reload the page.', false);
        return;
    }
    table.replaceWith(updatedTable.cloneNode(true));
    editor.replaceWith(updatedEditor.cloneNode(true));
    window.history.replaceState(null, '', 'branch_manage.php');
});
</script>
HTML;
require_once '../includes/footer.php';
?>
