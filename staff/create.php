<?php
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/staff_helper.php';
require_once '../includes/customer_form_helper.php';
require_once '../includes/branch_helper.php';

require_create_staff_access();
ensure_staff_table($conn);

$user_id = (int)$_SESSION['user_id'];
ensure_head_office_branch($conn, $user_id);
$multi_branch_enabled = company_multi_branch_enabled($conn, $user_id);
$branch_access_sql = $multi_branch_enabled ? '' : ' AND is_head_office=1';
$message = '';
$message_type = 'success';
$staff_code = trim($_POST['staff_code'] ?? '');
$photo = '';

if(isset($_GET['delete_designation'])){
    delete_staff_designation($conn, $user_id, (int)$_GET['delete_designation']);
    header('Location:create.php');
    exit;
}

if($_SERVER['REQUEST_METHOD'] === 'POST'){
    $staff_code = trim($_POST['staff_code'] ?? '');
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $designation = staff_submitted_designation();
    $branch_id = (int)($_POST['branch_id'] ?? 0);
    if (!$multi_branch_enabled) {
        $head_stmt = mysqli_prepare($conn, 'SELECT id FROM branches WHERE user_id=? AND is_head_office=1 LIMIT 1');
        mysqli_stmt_bind_param($head_stmt, 'i', $user_id);
        mysqli_stmt_execute($head_stmt);
        $branch_id = (int)(mysqli_fetch_assoc(mysqli_stmt_get_result($head_stmt))['id'] ?? 0);
    }
    $salary = trim($_POST['salary'] ?? '0');
    $upload_message = '';
    $photo = customer_form_upload_photo($_FILES['photo'] ?? null, $user_id, 'staff_photo', $upload_message, true);

    if($upload_message !== ''){
        $message = $upload_message;
        $message_type = 'danger';
    }elseif($staff_code === ''){
        $message = 'Staff ID is required.';
        $message_type = 'danger';
    }elseif($name === ''){
        $message = 'Staff name is required.';
        $message_type = 'danger';
    }elseif($designation === ''){
        $message = 'Please select or enter a designation.';
        $message_type = 'danger';
    }elseif($branch_id <= 0){
        $message = 'Please select a branch.';
        $message_type = 'danger';
    }elseif($salary === '' || !is_numeric($salary) || (float)$salary < 0){
        $message = 'Please enter a valid salary.';
        $message_type = 'danger';
    }else{
        $branch_stmt = mysqli_prepare($conn, "SELECT id FROM branches WHERE id=? AND user_id=? AND status='active'{$branch_access_sql} LIMIT 1");
        mysqli_stmt_bind_param($branch_stmt, 'ii', $branch_id, $user_id);
        mysqli_stmt_execute($branch_stmt);
        $selected_branch = mysqli_fetch_assoc(mysqli_stmt_get_result($branch_stmt));
        if(!$selected_branch){
            $message = 'Selected branch was not found.';
            $message_type = 'danger';
        }else{
        $code_stmt = mysqli_prepare($conn, "SELECT id FROM staff WHERE user_id=? AND staff_code=? LIMIT 1");
        mysqli_stmt_bind_param($code_stmt, 'is', $user_id, $staff_code);
        mysqli_stmt_execute($code_stmt);
        $code_result = mysqli_stmt_get_result($code_stmt);
        if($code_result && mysqli_num_rows($code_result) > 0){
            $message = 'Staff ID already exists.';
            $message_type = 'danger';
        }else{
            $salary = round((float)$salary, 2);
            create_staff_designation($conn, $user_id, $designation);
            $stmt = mysqli_prepare($conn, "INSERT INTO staff(user_id,staff_code,photo,name,email,phone,address,designation,branch_id,salary) VALUES(?,?,?,?,?,?,?,?,?,?)");
            mysqli_stmt_bind_param($stmt, 'isssssssid', $user_id, $staff_code, $photo, $name, $email, $phone, $address, $designation, $branch_id, $salary);
            mysqli_stmt_execute($stmt);
            header('Location:index.php');
            exit;
        }
        }
    }
}

$designations = staff_designations($conn, $user_id);
$designation_rows = staff_designation_rows($conn, $user_id);
$branches_stmt = mysqli_prepare($conn, "SELECT id, branch_name, is_head_office FROM branches WHERE user_id=? AND status='active'{$branch_access_sql} ORDER BY is_head_office DESC, branch_name ASC");
mysqli_stmt_bind_param($branches_stmt, 'i', $user_id);
mysqli_stmt_execute($branches_stmt);
$branches_result = mysqli_stmt_get_result($branches_stmt);
$staff_codes = [];
$staff_codes_stmt = mysqli_prepare(
    $conn,
    "SELECT staff_code
     FROM staff
     WHERE user_id=?
     AND staff_code IS NOT NULL
     AND TRIM(staff_code) <> ''
     ORDER BY id DESC"
);
mysqli_stmt_bind_param($staff_codes_stmt, 'i', $user_id);
mysqli_stmt_execute($staff_codes_stmt);
$staff_codes_result = mysqli_stmt_get_result($staff_codes_stmt);
while($staff_codes_result && $code_row = mysqli_fetch_assoc($staff_codes_result)){
    $code = trim((string)($code_row['staff_code'] ?? ''));
    if($code !== ''){
        $staff_codes[] = $code;
    }
}
$last_staff_code = $staff_codes[0] ?? '';
// A new form starts with the last Staff ID plus one; the admin can change it.
if($_SERVER['REQUEST_METHOD'] !== 'POST' && $staff_code === '' && $last_staff_code !== ''){
    require_once '../includes/code_sequence_helper.php';
    $staff_codes_lower = array_map('mb_strtolower', $staff_codes);
    $staff_code = code_sequence_next($last_staff_code, function($code) use ($staff_codes_lower){ return in_array(mb_strtolower($code), $staff_codes_lower, true); });
}

// ?modal=1: only the form, opened in the Add popup on the list page (assets/js/modal_create.js).
$modal_form = isset($_GET['modal']);
if (!$modal_form) {
    require_once '../includes/header.php';
    require_once '../includes/navbar.php';
    require_once '../includes/sidebar.php';
}
?>
<style>
    /* Compact form: fits on one screen without scrolling. */
    .staff-form .form-group{margin-bottom:.6rem}
    .staff-form label{margin-bottom:.2rem}
</style>
<div class="card">
    <div class="card-header py-2"><h3 class="card-title">Create Staff</h3></div>
    <div class="card-body py-3">
        <?php if($message !== ''){ ?><div class="alert alert-<?= htmlspecialchars($message_type); ?> py-2"><?= htmlspecialchars($message); ?></div><?php } ?>
        <form method="post" enctype="multipart/form-data" class="staff-form">
            <div class="row">
                <div class="col-md-3">
                    <div class="form-group">
                        <label>Staff ID <span class="text-danger">*</span></label>
                        <input class="form-control" name="staff_code" id="staff_code" value="<?= htmlspecialchars($staff_code); ?>" required>
                        <?php // Empty until the ID is typed: then "available", "already exists" or "required". ?>
                        <small id="staff_code_status" class="d-block mt-1 text-muted"></small>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-group"><label>Name</label><input class="form-control" name="name" value="<?= htmlspecialchars($_POST['name'] ?? ''); ?>" required></div>
                </div>
                <div class="col-md-3">
                    <div class="form-group">
                        <label>Branch <span class="text-danger">*</span></label>
                        <select class="form-control" name="branch_id" required>
                            <option value="">Select Branch</option>
                            <?php while($branch = mysqli_fetch_assoc($branches_result)){ ?>
                                <option value="<?= (int)$branch['id']; ?>" <?= (int)($_POST['branch_id'] ?? 0) === (int)$branch['id'] ? 'selected' : ''; ?>>
                                    <?= htmlspecialchars($branch['branch_name']); ?>
                                </option>
                            <?php } ?>
                        </select>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="form-group">
                        <label>Designation</label>
                        <select class="form-control" name="designation" id="designation" required>
                            <option value="">Select Designation</option>
                            <?php foreach($designations as $item){ ?>
                                <option value="<?= htmlspecialchars($item) ?>" <?= ($_POST['designation'] ?? '') === $item ? 'selected' : ''; ?>><?= htmlspecialchars($item) ?></option>
                            <?php } ?>
                            <option value="__new__">+ Add New Designation</option>
                        </select>
                        <input class="form-control mt-2" name="new_designation" id="new_designation" placeholder="Enter new designation" style="display:none;">
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="form-group"><label>Salary (BDT)</label><input class="form-control" name="salary" type="number" min="0" step="0.01" value="<?= htmlspecialchars($_POST['salary'] ?? '0.00') ?>" required></div>
                </div>
                <div class="col-md-4">
                    <div class="form-group">
                        <label>Photo</label>
                        <div class="d-flex align-items-center">
                            <img id="staff-photo-preview" class="d-none mr-2" alt="Selected staff photo" style="width:38px;height:38px;object-fit:cover;border-radius:50%;flex:0 0 auto">
                            <input class="form-control" name="photo" type="file" accept="image/jpeg,image/png,image/webp">
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="form-group"><label>Email</label><input class="form-control" name="email" type="email" placeholder="staff@example.com" value="<?= htmlspecialchars($_POST['email'] ?? ''); ?>"></div>
                </div>
                <div class="col-md-6">
                    <div class="form-group"><label>Phone</label><input class="form-control" name="phone" value="<?= htmlspecialchars($_POST['phone'] ?? ''); ?>"></div>
                </div>
                <div class="col-12">
                    <div class="form-group"><label>Address</label><textarea class="form-control" name="address" rows="2"><?= htmlspecialchars($_POST['address'] ?? ''); ?></textarea></div>
                </div>
            </div>
            <button class="btn btn-primary">Save Staff</button>
            <a href="index.php" class="btn btn-secondary">Back</a>
        </form>
    </div>
</div>

<?php if (!$modal_form) { // The Add popup shows only the form. ?>
<div class="card">
    <div class="card-header"><h3 class="card-title">Designation List</h3></div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-bordered table-striped">
                <thead>
                    <tr>
                        <th>Designation</th>
                        <th>Type</th>
                        <th width="160">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($designation_rows as $row): ?>
                        <tr>
                            <td><?= htmlspecialchars($row['designation_name']); ?></td>
                            <td><?= (int)$row['is_default'] === 1 ? 'Default' : 'Custom'; ?></td>
                            <td>
                                <?php if((int)$row['is_default'] === 1): ?>
                                    <span class="text-muted small">Fixed</span>
                                <?php elseif($row['can_delete']): ?>
                                    <a class="btn btn-danger btn-sm" href="create.php?delete_designation=<?= (int)$row['id']; ?>" onclick="return confirm('Delete this designation?')">Delete</a>
                                <?php else: ?>
                                    <span class="text-muted small">In use</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php } ?>

<script>
// In its own scope: the Create Staff popup can load this page again (no "already declared").
(function(){
document.getElementById('designation').addEventListener('change', function () {
    const newDesignation = document.getElementById('new_designation');
    newDesignation.style.display = this.value === '__new__' ? 'block' : 'none';
    newDesignation.required = this.value === '__new__';
});

const existingStaffCodes = <?= json_encode(array_values(array_map('strtolower', $staff_codes))); ?>;
const staffCode = document.getElementById('staff_code');
const staffCodeStatus = document.getElementById('staff_code_status');

function updateStaffCodeStatus() {
    const rawValue = String(staffCode.value || '').trim();
    const normalizedValue = rawValue.toLowerCase();
    if(rawValue === '') {
        staffCodeStatus.textContent = 'Staff ID is required.';
        staffCodeStatus.className = 'd-block mt-1 text-danger';
        return;
    }
    if(existingStaffCodes.includes(normalizedValue)) {
        staffCodeStatus.textContent = 'This Staff ID already exists.';
        staffCodeStatus.className = 'd-block mt-1 text-danger';
        return;
    }
    staffCodeStatus.textContent = 'Staff ID is available.';
    staffCodeStatus.className = 'd-block mt-1 text-success';
}

staffCode.addEventListener('input', updateStaffCodeStatus);
staffCode.addEventListener('blur', updateStaffCodeStatus);
(function(){const input=document.querySelector('input[name="photo"][type="file"]'),preview=document.getElementById('staff-photo-preview');if(!input||!preview)return;const original=preview.getAttribute('src')||'';let objectUrl='';input.addEventListener('change',function(){if(objectUrl){URL.revokeObjectURL(objectUrl);objectUrl='';}const file=input.files&&input.files[0];if(file&&/^image\//.test(file.type)){objectUrl=URL.createObjectURL(file);preview.src=objectUrl;preview.classList.remove('d-none');}else if(original){preview.src=original;preview.classList.remove('d-none');}else{preview.removeAttribute('src');preview.classList.add('d-none');}});})();
})();
</script>
<?php if (!$modal_form) require_once '../includes/footer.php'; ?>
