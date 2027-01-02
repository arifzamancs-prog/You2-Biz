<?php
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/staff_attendance_helper.php';

if(!is_manager_user() || current_manager_staff_id($conn) <= 0){
    header('Location: ' . app_path('dashboard.php?error=Leave application is available for staff accounts only'));
    exit;
}

$user_id = (int)$_SESSION['user_id'];
$staff_id = (int)current_manager_staff_id($conn);
$login_user_id = (int)($_SESSION['login_user_id'] ?? 0);
ensure_staff_attendance_tables($conn);
$error = '';
$editing_application = null;
if(empty($_SESSION['leave_application_csrf'])) $_SESSION['leave_application_csrf'] = bin2hex(random_bytes(16));
$leave_token = $_SESSION['leave_application_csrf'];
// The photo may be at most 1 MB (user, 2027-01-02); it is kept as sent, so it opens sharp.
const LEAVE_PHOTO_MAX_BYTES = 1048576;

// Edit: a pending application (changed, stays pending) or a rejected one (resubmitted as pending).
if(!empty($_GET['edit'])){
    $edit_id = (int)$_GET['edit'];
    $edit_stmt = mysqli_prepare($conn, "SELECT * FROM staff_leave_applications WHERE id=? AND user_id=? AND staff_id=? AND status IN ('pending','rejected') LIMIT 1");
    mysqli_stmt_bind_param($edit_stmt, 'iii', $edit_id, $user_id, $staff_id);
    mysqli_stmt_execute($edit_stmt);
    $editing_application = mysqli_fetch_assoc(mysqli_stmt_get_result($edit_stmt)) ?: null;
}

// Save the application photo as sent (at most 1 MB, JPG / PNG / WEBP) so it opens in good resolution,
// plus a small "_t.jpg" copy for the list. $target_base: the path without extension. Returns
// [error, saved path relative to the app].
function leave_application_save_photo($upload, $target_base){
    $code = (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE);
    if($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE || (int)($upload['size'] ?? 0) > LEAVE_PHOTO_MAX_BYTES) return ['Application photo must be 1 MB or smaller.', ''];
    if(empty($upload['tmp_name']) || !is_uploaded_file($upload['tmp_name'])) return ['Please select an application photo.', ''];
    $image_info = @getimagesize($upload['tmp_name']);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if(!$image_info || !isset($types[$image_info[2]])) return ['Only JPG, PNG or WEBP photos are allowed.', ''];
    $target = $target_base . '.' . $types[$image_info[2]];
    if(!move_uploaded_file($upload['tmp_name'], $target)) return ['Application photo could not be saved.', ''];
    leave_application_make_thumb($target, $image_info[2]);
    return ['', 'uploads/leave_applications/' . basename($target)];
}

// The list's small copy (about 160 px); without GD the list shows the photo itself, scaled down.
function leave_application_make_thumb($path, $type){
    if(!function_exists('imagecreatetruecolor')) return;
    $source = $type === IMAGETYPE_JPEG ? @imagecreatefromjpeg($path) : ($type === IMAGETYPE_PNG ? @imagecreatefrompng($path) : (function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false));
    if(!$source) return;
    $w = imagesx($source); $h = imagesy($source);
    $scale = min(1, 160 / max($w, $h));
    $tw = max(1, (int)round($w * $scale)); $th = max(1, (int)round($h * $scale));
    $canvas = imagecreatetruecolor($tw, $th);
    imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
    imagecopyresampled($canvas, $source, 0, 0, 0, 0, $tw, $th, $w, $h);
    imagejpeg($canvas, leave_application_thumb_path($path), 82);
    imagedestroy($canvas); imagedestroy($source);
}

function leave_application_thumb_path($path){
    return preg_replace('/\.[a-z0-9]+$/i', '', $path) . '_t.jpg';
}

function leave_application_delete_photo($relative){
    if((string)$relative === '') return;
    $full = dirname(__DIR__) . '/' . $relative;
    @unlink($full);
    @unlink(leave_application_thumb_path($full));
}

if($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals($leave_token, (string)($_POST['leave_token'] ?? ''))){
    $error = 'This page expired. Reload it and try again.';
}elseif($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['delete_application'])){
    // Del: only a pending application of this staff member (user, 2027-01-02).
    $delete_id = (int)$_POST['delete_application'];
    $find = mysqli_prepare($conn, "SELECT photo_path FROM staff_leave_applications WHERE id=? AND user_id=? AND staff_id=? AND status='pending' LIMIT 1");
    mysqli_stmt_bind_param($find, 'iii', $delete_id, $user_id, $staff_id);
    mysqli_stmt_execute($find);
    $found = mysqli_fetch_assoc(mysqli_stmt_get_result($find));
    if(!$found){
        $error = 'Only a pending application can be deleted.';
    }else{
        $del = mysqli_prepare($conn, "DELETE FROM staff_leave_applications WHERE id=? AND user_id=? AND staff_id=? AND status='pending'");
        mysqli_stmt_bind_param($del, 'iii', $delete_id, $user_id, $staff_id);
        if(mysqli_stmt_execute($del) && mysqli_stmt_affected_rows($del) > 0){
            leave_application_delete_photo($found['photo_path'] ?? '');
            header('Location: leave_application.php?deleted=1'); exit;
        }
        $error = 'Application could not be deleted.';
    }
}elseif($_SERVER['REQUEST_METHOD'] === 'POST'){
    $application_date = trim($_POST['application_date'] ?? '');
    $leave_type = trim($_POST['leave_type'] ?? '');
    $application_id = (int)($_POST['application_id'] ?? 0);
    if(!preg_match('/^\d{4}-\d{2}-\d{2}$/', $application_date) || !in_array($leave_type, ['late','absent','casual_leave','medical_leave'], true)){
        $error = 'Select a valid date and application type.';
    }elseif($application_id > 0){
        $existing_stmt = mysqli_prepare($conn, "SELECT * FROM staff_leave_applications WHERE id=? AND user_id=? AND staff_id=? AND status IN ('pending','rejected') LIMIT 1");
        mysqli_stmt_bind_param($existing_stmt, 'iii', $application_id, $user_id, $staff_id);
        mysqli_stmt_execute($existing_stmt);
        $existing = mysqli_fetch_assoc(mysqli_stmt_get_result($existing_stmt));
        $editing_application = $existing ?: null;
        if(!$existing){
            $error = 'Only a pending or rejected application can be edited.';
        }else{
            $relative_path = $existing['photo_path'];
            $upload_code = (int)($_FILES['application_photo']['error'] ?? UPLOAD_ERR_NO_FILE);
            $has_new_photo = $upload_code !== UPLOAD_ERR_NO_FILE;
            $was_rejected = $existing['status'] === 'rejected';
            if($has_new_photo){
                $upload_directory = dirname(__DIR__) . '/uploads/leave_applications';
                if(!is_dir($upload_directory) && !mkdir($upload_directory, 0775, true)) $error = 'Application upload folder could not be created.';
                $file_base = $upload_directory . '/leave_' . $user_id . '_' . $staff_id . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(4));
                if($error === '') [$error, $relative_path] = leave_application_save_photo($_FILES['application_photo'], $file_base);
            }
            if($error === ''){
                // pending: the same application changed; rejected: resubmitted (pending again, review cleared)
                $update_stmt = mysqli_prepare($conn, "UPDATE staff_leave_applications SET application_date=?, leave_type=?, photo_path=?, status='pending', reviewed_by=NULL, reviewed_at=NULL, created_at=IF(status='rejected', NOW(), created_at) WHERE id=? AND user_id=? AND staff_id=? AND status IN ('pending','rejected')");
                mysqli_stmt_bind_param($update_stmt, 'sssiii', $application_date, $leave_type, $relative_path, $application_id, $user_id, $staff_id);
                if(mysqli_stmt_execute($update_stmt) && mysqli_stmt_affected_rows($update_stmt) >= 0 && mysqli_stmt_errno($update_stmt) === 0){
                    if($has_new_photo && !empty($existing['photo_path']) && $existing['photo_path'] !== $relative_path) leave_application_delete_photo($existing['photo_path']);
                    header('Location: leave_application.php?' . ($was_rejected ? 'resubmitted=1' : 'updated=1')); exit;
                }
                if($has_new_photo) leave_application_delete_photo($relative_path);
                $error = 'Application could not be saved.';
            }
        }
    }else{
        $upload_directory = dirname(__DIR__) . '/uploads/leave_applications';
        if(!is_dir($upload_directory) && !mkdir($upload_directory, 0775, true)) $error = 'Application upload folder could not be created.';
        $file_base = $upload_directory . '/leave_' . $user_id . '_' . $staff_id . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(4));
        $relative_path = '';
        if($error === '') [$error, $relative_path] = leave_application_save_photo($_FILES['application_photo'] ?? [], $file_base);
        if($error === ''){
            $stmt = mysqli_prepare($conn, 'INSERT INTO staff_leave_applications (user_id,staff_id,login_user_id,application_date,leave_type,photo_path) VALUES (?,?,?,?,?,?)');
            mysqli_stmt_bind_param($stmt, 'iiisss', $user_id, $staff_id, $login_user_id, $application_date, $leave_type, $relative_path);
            if(mysqli_stmt_execute($stmt)){ header('Location: leave_application.php?submitted=1'); exit; }
            leave_application_delete_photo($relative_path); $error = 'Application could not be submitted.';
        }
    }
}

$history_stmt = mysqli_prepare($conn, 'SELECT * FROM staff_leave_applications WHERE user_id=? AND staff_id=? ORDER BY created_at DESC LIMIT 20');
mysqli_stmt_bind_param($history_stmt, 'ii', $user_id, $staff_id); mysqli_stmt_execute($history_stmt); $applications = mysqli_stmt_get_result($history_stmt);
require_once '../includes/header.php'; require_once '../includes/navbar.php'; require_once '../includes/sidebar.php';
?>
<div class="card"><div class="card-header"><h3 class="card-title"><i class="fas fa-file-medical mr-2"></i>Leave Application</h3></div><div class="card-body">
<?php if(isset($_GET['submitted'])){ ?><div class="alert alert-success">Application submitted and waiting for approval.</div><script>history.replaceState&&history.replaceState({},document.title,'leave_application.php');</script><?php } ?>
<?php if(isset($_GET['resubmitted'])){ ?><div class="alert alert-success">Application resubmitted and waiting for approval.</div><script>history.replaceState&&history.replaceState({},document.title,'leave_application.php');</script><?php } ?>
<?php if(isset($_GET['updated'])){ ?><div class="alert alert-success">Application updated and still waiting for approval.</div><script>history.replaceState&&history.replaceState({},document.title,'leave_application.php');</script><?php } ?>
<?php if(isset($_GET['deleted'])){ ?><div class="alert alert-success">Application deleted.</div><script>history.replaceState&&history.replaceState({},document.title,'leave_application.php');</script><?php } ?>
<?php if($error){ ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php } ?>
<?php $editing_pending = $editing_application && $editing_application['status'] === 'pending'; ?>
<form method="post" enctype="multipart/form-data" class="row" id="leave-application-form">
 <input type="hidden" name="leave_token" value="<?= htmlspecialchars($leave_token) ?>">
 <input type="hidden" name="application_id" value="<?= (int)($editing_application['id'] ?? 0) ?>">
 <div class="col-md-4 form-group"><label>Date</label><input type="date" name="application_date" value="<?= htmlspecialchars($_POST['application_date'] ?? ($editing_application['application_date'] ?? date('Y-m-d'))) ?>" class="form-control" required></div>
 <div class="col-md-4 form-group"><label>Application Type</label><?php $selected_leave_type = $_POST['leave_type'] ?? ($editing_application['leave_type'] ?? ''); ?><select name="leave_type" class="form-control" required><option value="">Select type</option><option value="late" <?= $selected_leave_type==='late'?'selected':'' ?>>Late</option><option value="absent" <?= $selected_leave_type==='absent'?'selected':'' ?>>Absent</option><option value="casual_leave" <?= $selected_leave_type==='casual_leave'?'selected':'' ?>>Casual Leave</option><option value="medical_leave" <?= $selected_leave_type==='medical_leave'?'selected':'' ?>>Medical Leave</option></select></div>
 <div class="col-md-4 form-group"><label>Application Photo <small class="text-muted">(max 1 MB)</small></label><input type="file" name="application_photo" id="application_photo" accept="image/jpeg,image/png,image/webp" class="form-control" <?= $editing_application ? '' : 'required' ?>><small class="text-danger d-none" id="application-photo-size">The photo must be 1 MB or smaller.</small><?php if($editing_application){ ?><small class="text-muted d-block">Leave empty to keep the current photo.</small><?php } ?></div>
 <div class="col-12"><button class="btn btn-primary"><i class="fas fa-paper-plane"></i> <?= $editing_pending ? 'Update Application' : ($editing_application ? 'Update & Resubmit Application' : 'Submit Application') ?></button><?php if($editing_application){ ?><a href="leave_application.php" class="btn btn-secondary ml-2">Cancel Edit</a><?php } ?></div>
</form>
<?php
// The list's small photo: the "_t.jpg" copy when there is one (older applications have only the photo).
$leave_thumb_url = static function($relative){
    $relative = (string)$relative;
    if($relative === '' || !is_file(dirname(__DIR__) . '/' . $relative)) return '';
    $thumb = leave_application_thumb_path($relative);
    return '../' . (is_file(dirname(__DIR__) . '/' . $thumb) ? $thumb : $relative);
};
?>
<hr><h4>Application History</h4><div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>Date</th><th>Type</th><th>Photo</th><th>Status</th><th>Submitted</th><th>Action</th></tr></thead><tbody>
<?php if(mysqli_num_rows($applications)===0){ ?><tr><td colspan="6" class="text-center text-muted">No application submitted yet.</td></tr><?php } ?>
<?php while($row=mysqli_fetch_assoc($applications)){ $thumb = $leave_thumb_url($row['photo_path'] ?? ''); ?>
<tr>
 <td><?= date('d-m-Y',strtotime($row['application_date'])) ?></td>
 <td><?= htmlspecialchars(ucwords(str_replace('_',' ',$row['leave_type']))) ?></td>
 <td><?php if($thumb !== ''){ ?><button type="button" class="leave-photo-open" data-photo="<?= htmlspecialchars('../' . $row['photo_path']) ?>" title="Click to view the photo" style="border:0;padding:0;background:none;cursor:zoom-in"><img src="<?= htmlspecialchars($thumb) ?>" alt="Application photo" loading="lazy" style="width:48px;height:48px;object-fit:cover;border-radius:4px;border:1px solid #dee2e6"></button><?php } else { ?><span class="text-muted">-</span><?php } ?></td>
 <td><span class="badge badge-<?= $row['status']==='approved'?'success':($row['status']==='rejected'?'danger':'warning') ?>"><?= htmlspecialchars(ucfirst($row['status'])) ?></span></td>
 <td><?= date('d-m-Y',strtotime($row['created_at'])) ?></td>
 <td class="text-nowrap">
  <?php if($row['status']==='pending'){ ?>
   <a href="leave_application.php?edit=<?= (int)$row['id'] ?>" class="btn btn-info btn-sm" title="Edit"><i class="fas fa-edit"></i> Edit</a>
   <form method="post" class="d-inline" onsubmit="return confirm('Delete this application?');"><input type="hidden" name="leave_token" value="<?= htmlspecialchars($leave_token) ?>"><input type="hidden" name="delete_application" value="<?= (int)$row['id'] ?>"><?php // title not "Delete": staff logins lose delete buttons (includes/footer.php); this one is their own pending application ?><button class="btn btn-danger btn-sm" title="Del"><i class="fas fa-trash"></i> Del</button></form>
  <?php } elseif($row['status']==='rejected'){ ?>
   <a href="leave_application.php?edit=<?= (int)$row['id'] ?>" class="btn btn-warning btn-sm"><i class="fas fa-edit"></i> Edit & Resubmit</a>
  <?php } else { ?>-<?php } ?>
 </td>
</tr>
<?php } ?>
</tbody></table></div>
</div></div>
<script>
(function(){
    // 1 MB limit checked as soon as a photo is chosen (the server checks it too).
    var input = document.getElementById('application_photo'), note = document.getElementById('application-photo-size');
    if (input) input.addEventListener('change', function(){
        var big = input.files && input.files[0] && input.files[0].size > <?= LEAVE_PHOTO_MAX_BYTES ?>;
        note.classList.toggle('d-none', !big);
        input.setCustomValidity(big ? 'The photo must be 1 MB or smaller.' : '');
        if (big) input.value = '';
    });
    // The photo over the page, as large as the screen allows (user, 2027-01-02). A click on the photo
    // shows it in its own full size (scroll to read it), a second click fits it again; a click beside
    // the photo or Esc closes it.
    document.addEventListener('click', function(ev){
        var btn = ev.target.closest('.leave-photo-open');
        if (!btn) return;
        var box = document.createElement('div');
        box.style.cssText = 'position:fixed;inset:0;z-index:20000;background:rgba(0,0,0,.85);overflow:auto;cursor:zoom-out;text-align:center;padding:2vh 2vw';
        var img = document.createElement('img');
        img.src = btn.getAttribute('data-photo'); img.alt = 'Application photo'; img.title = 'Click to zoom';
        var fit = 'height:92vh;width:auto;max-width:96vw;object-fit:contain;cursor:zoom-in;';
        var full = 'max-width:none;max-height:none;cursor:zoom-out;';
        var base = 'display:inline-block;background:#fff;box-shadow:0 8px 30px rgba(0,0,0,.5);';
        var zoomed = false;
        img.style.cssText = base + fit;
        img.addEventListener('click', function(e){
            e.stopPropagation();
            zoomed = !zoomed;
            // full size: at least twice the fitted size, so a small photo also grows
            img.style.cssText = base + (zoomed ? full + 'width:' + Math.max(img.naturalWidth, img.clientWidth * 2) + 'px;height:auto;' : fit);
        });
        box.appendChild(img);
        var close = function(){ box.remove(); document.removeEventListener('keydown', onKey); };
        var onKey = function(e){ if (e.key === 'Escape') close(); };
        box.addEventListener('click', close);
        document.addEventListener('keydown', onKey);
        document.body.appendChild(box);
    });
})();
</script>
<?php require_once '../includes/footer.php'; ?>
