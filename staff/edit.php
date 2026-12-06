<?php
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/staff_helper.php';
require_once '../includes/customer_form_helper.php';
require_once '../includes/branch_helper.php';

require_admin_user();
ensure_staff_table($conn);
ensure_manager_access_columns($conn);

$user_id = (int)$_SESSION['user_id'];
ensure_head_office_branch($conn, $user_id);
$multi_branch_enabled = company_multi_branch_enabled($conn, $user_id);
$branch_access_sql = $multi_branch_enabled ? '' : ' AND is_head_office=1';
$id = (int)($_GET['id'] ?? 0);

$stmt = mysqli_prepare($conn, "SELECT * FROM staff WHERE id=? AND user_id=?");
mysqli_stmt_bind_param($stmt, 'ii', $id, $user_id);
mysqli_stmt_execute($stmt);
$staff = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

if(!$staff){ die('Staff record not found.'); }

$has_transactions = staff_has_transactions($conn, $id);
$access_stmt = mysqli_prepare($conn, "SELECT id FROM users WHERE owner_id=? AND staff_id=? AND role='manager' LIMIT 1");
$has_login_access = false;
if ($access_stmt) {
    mysqli_stmt_bind_param($access_stmt, 'ii', $user_id, $id);
    mysqli_stmt_execute($access_stmt);
    $has_login_access = (bool)mysqli_fetch_assoc(mysqli_stmt_get_result($access_stmt));
}
$error = '';

if($_SERVER['REQUEST_METHOD'] === 'POST'){
    $staff_code = trim($_POST['staff_code'] ?? '');
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $designation = staff_submitted_designation();
    $branch_id = (int)($_POST['branch_id'] ?? $staff['branch_id'] ?? 0);
    if (!$multi_branch_enabled) {
        $head_stmt = mysqli_prepare($conn, 'SELECT id FROM branches WHERE user_id=? AND is_head_office=1 LIMIT 1');
        mysqli_stmt_bind_param($head_stmt, 'i', $user_id);
        mysqli_stmt_execute($head_stmt);
        $branch_id = (int)(mysqli_fetch_assoc(mysqli_stmt_get_result($head_stmt))['id'] ?? 0);
    }
    if ($has_login_access) {
        $branch_id = (int)($staff['branch_id'] ?? 0);
    }
    $salary = trim($_POST['salary'] ?? '0');
    $photo = $staff['photo'] ?? '';
    $upload_message = '';
    $uploaded_photo = customer_form_upload_photo($_FILES['photo'] ?? null, $user_id, 'staff_photo', $upload_message, true);

    if($upload_message !== ''){
        $error = $upload_message;
    }elseif($uploaded_photo !== ''){
        $photo = $uploaded_photo;
    }

    if($error !== ''){
    }elseif($staff_code === ''){
        $error = 'Staff ID is required.';
    }elseif($name === ''){
        $error = 'Name is required.';
    }elseif($designation === ''){
        $error = 'Please select or enter a designation.';
    }elseif($branch_id <= 0){
        $error = 'Please select a branch.';
    }elseif($salary === '' || !is_numeric($salary) || (float)$salary < 0){
        $error = 'Please enter a valid salary.';
    }else{
        $branch_stmt = mysqli_prepare($conn, "SELECT id FROM branches WHERE id=? AND user_id=? AND status='active'{$branch_access_sql} LIMIT 1");
        mysqli_stmt_bind_param($branch_stmt, 'ii', $branch_id, $user_id);
        mysqli_stmt_execute($branch_stmt);
        $selected_branch = mysqli_fetch_assoc(mysqli_stmt_get_result($branch_stmt));
        if(!$selected_branch){
            $error = 'Selected branch was not found.';
        }else{
        $code_stmt = mysqli_prepare($conn, "SELECT id FROM staff WHERE user_id=? AND staff_code=? AND id<>? LIMIT 1");
        mysqli_stmt_bind_param($code_stmt, 'isi', $user_id, $staff_code, $id);
        mysqli_stmt_execute($code_stmt);
        $code_result = mysqli_stmt_get_result($code_stmt);
        if($code_result && mysqli_num_rows($code_result) > 0){
            $error = 'Staff ID already exists.';
        }else{
            $salary = round((float)$salary, 2);
            create_staff_designation($conn, $user_id, $designation);
            $stmt = mysqli_prepare($conn, "UPDATE staff SET staff_code=?,name=?,email=?,phone=?,address=?,designation=?,branch_id=?,salary=?,photo=? WHERE id=? AND user_id=?");
            mysqli_stmt_bind_param($stmt, 'ssssssidsii', $staff_code, $name, $email, $phone, $address, $designation, $branch_id, $salary, $photo, $id, $user_id);
            mysqli_stmt_execute($stmt);
            header('Location:index.php');
            exit;
        }
        }
    }
}

$designations = staff_designations($conn, $user_id);
$branches_stmt = mysqli_prepare($conn, "SELECT id, branch_name, is_head_office FROM branches WHERE user_id=? AND status='active'{$branch_access_sql} ORDER BY is_head_office DESC, branch_name ASC");
mysqli_stmt_bind_param($branches_stmt, 'i', $user_id);
mysqli_stmt_execute($branches_stmt);
$branches_result = mysqli_stmt_get_result($branches_stmt);
require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<style>
    /* Compact form: fits on one screen without scrolling. */
    .staff-form .form-group{margin-bottom:.6rem}
    .staff-form label{margin-bottom:.2rem}
</style>
<div class="card">
    <div class="card-header py-2"><h3 class="card-title">Edit Staff</h3></div>
    <div class="card-body py-3">
        <?php if($has_login_access){ ?><div class="alert alert-info py-2">This staff has login access. Branch can only be changed from Access Management.</div><?php } ?>
        <?php if($error){ ?><div class="alert alert-danger py-2"><?= htmlspecialchars($error) ?></div><?php } ?>
        <form method="post" enctype="multipart/form-data" class="staff-form">
            <div class="row">
                <div class="col-md-3">
                    <div class="form-group"><label>Staff ID <span class="text-danger">*</span></label><input class="form-control" name="staff_code" value="<?= htmlspecialchars($_POST['staff_code'] ?? $staff['staff_code'] ?? staff_code_from_id($staff['id'])) ?>" required></div>
                </div>
                <div class="col-md-6">
                    <div class="form-group"><label>Name</label><input class="form-control" name="name" value="<?= htmlspecialchars($_POST['name'] ?? $staff['name']) ?>" required></div>
                </div>
                <div class="col-md-3">
                    <div class="form-group"><label>Branch <span class="text-danger">*</span></label><select class="form-control" name="branch_id" required <?= $has_login_access ? 'disabled' : '' ?>><option value="">Select Branch</option><?php $current_branch_id = (int)($_POST['branch_id'] ?? $staff['branch_id'] ?? 0); while($branch = mysqli_fetch_assoc($branches_result)){ ?><option value="<?= (int)$branch['id'] ?>" <?= $current_branch_id === (int)$branch['id'] ? 'selected' : '' ?>><?= htmlspecialchars($branch['branch_name']) ?></option><?php } ?></select></div>
                </div>
                <div class="col-md-4">
                    <div class="form-group"><label>Designation</label><select class="form-control" name="designation" id="designation" required><option value="">Select Designation</option><?php foreach($designations as $item){ ?><option value="<?= htmlspecialchars($item) ?>" <?= ($staff['designation'] ?? '') === $item ? 'selected' : '' ?>><?= htmlspecialchars($item) ?></option><?php } ?><option value="__new__">+ Add New Designation</option></select><input class="form-control mt-2" name="new_designation" id="new_designation" placeholder="Enter new designation" style="display:none;"></div>
                </div>
                <div class="col-md-4">
                    <div class="form-group"><label>Salary (BDT)</label><input class="form-control" name="salary" type="number" min="0" step="0.01" value="<?= htmlspecialchars($_POST['salary'] ?? $staff['salary'] ?? '0.00') ?>" required></div>
                </div>
                <div class="col-md-4">
                    <div class="form-group">
                        <label><?= !empty($staff['photo']) ? 'Change Photo' : 'Photo' ?></label>
                        <div class="d-flex align-items-center">
                            <?php // The current photo (or the newly chosen one) as a small round picture beside the box. ?>
                            <img id="staff-photo-preview"<?= !empty($staff['photo']) ? ' src="../' . htmlspecialchars($staff['photo']) . '"' : '' ?> class="mr-2<?= empty($staff['photo']) ? ' d-none' : '' ?>" alt="Staff Photo" style="width:38px;height:38px;object-fit:cover;border-radius:50%;flex:0 0 auto">
                            <input class="form-control" name="photo" type="file" accept="image/jpeg,image/png,image/webp">
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-group"><label>Email</label><input class="form-control" name="email" type="email" value="<?= htmlspecialchars($staff['email'] ?? '') ?>" placeholder="staff@example.com"></div>
                </div>
                <div class="col-md-6">
                    <div class="form-group"><label>Phone</label><input class="form-control" name="phone" value="<?= htmlspecialchars((string)($staff['phone'] ?? '')) ?>"></div>
                </div>
                <div class="col-12">
                    <div class="form-group"><label>Address</label><textarea class="form-control" name="address" rows="2"><?= htmlspecialchars($staff['address'] ?? '') ?></textarea></div>
                </div>
            </div>
            <button class="btn btn-primary">Update Staff</button>
            <a href="index.php" class="btn btn-secondary">Back</a>
        </form>
    </div>
</div>
<script>document.getElementById('designation').addEventListener('change',function(){const newDesignation=document.getElementById('new_designation');newDesignation.style.display=this.value==='__new__'?'block':'none';newDesignation.required=this.value==='__new__';});(function(){const input=document.querySelector('input[name="photo"][type="file"]'),preview=document.getElementById('staff-photo-preview');if(!input||!preview)return;const original=preview.getAttribute('src')||'';let objectUrl='';input.addEventListener('change',function(){if(objectUrl){URL.revokeObjectURL(objectUrl);objectUrl='';}const file=input.files&&input.files[0];if(file&&/^image\//.test(file.type)){objectUrl=URL.createObjectURL(file);preview.src=objectUrl;preview.classList.remove('d-none');}else if(original){preview.src=original;preview.classList.remove('d-none');}else{preview.removeAttribute('src');preview.classList.add('d-none');}});})();</script>
<?php require_once '../includes/footer.php'; ?>
