<?php
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/app_config.php';
require_once '../includes/system_notice_helper.php';

require_super_admin_user();
ensure_system_notice_table($conn);

$audiences = system_notice_audiences();
if (empty($_SESSION['system_notice_token'])) $_SESSION['system_notice_token'] = bin2hex(random_bytes(32));
$token = $_SESSION['system_notice_token'];
$message = $_SESSION['system_notice_flash'] ?? '';
unset($_SESSION['system_notice_flash']);
$error = '';
$edit = null;

$id = (int)($_POST['notice_id'] ?? $_GET['edit'] ?? 0);
if ($id > 0) {
    $stmt = mysqli_prepare($conn, 'SELECT * FROM system_notices WHERE id=?');
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $edit = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
}

$audience = $edit['audience'] ?? ($_GET['audience'] ?? 'login');
if (!isset($audiences[$audience])) $audience = 'login';
$title = $edit['title'] ?? '';
$body = $edit['message'] ?? '';
$show_from = $edit['show_from'] ?? '';
$show_to = $edit['show_to'] ?? '';
$image_path = (string)($edit['image_path'] ?? '');
$video_url = (string)($edit['video_url'] ?? '');

// '' for an empty field, the date for a valid one, false for anything else.
function system_notice_date_input($value)
{
    $value = trim((string)$value);
    if ($value === '') return '';
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $value : false;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $title = trim((string)($_POST['title'] ?? $title));
    $body = trim((string)($_POST['message'] ?? $body));
    if (isset($_POST['audience'])) $audience = (string)$_POST['audience'];
    if (in_array($action, ['publish', 'update'], true)) {
        $video_url = trim((string)($_POST['video_url'] ?? ''));
        $show_from = system_notice_date_input($_POST['show_from'] ?? '');
        $show_to = system_notice_date_input($_POST['show_to'] ?? '');
    }
    // Photo: a new upload replaces the saved one; "Remove photo" drops it.
    $old_image = (string)($edit['image_path'] ?? '');
    $new_image = '';
    $photo_error = '';
    $remove_image = !empty($_POST['remove_photo']);
    if (in_array($action, ['publish', 'update'], true) && hash_equals($token, (string)($_POST['token'] ?? ''))) {
        $new_image = system_notice_save_image($_FILES['photo'] ?? null, $photo_error);
    }
    if ($new_image !== '') {
        $image_path = $new_image;
    } elseif ($action === 'publish') {
        $image_path = '';
    } elseif ($action === 'update') {
        $image_path = $remove_image ? '' : $old_image;
    } else {
        $image_path = $old_image;
    }

    if (!hash_equals($token, (string)($_POST['token'] ?? ''))) {
        $error = 'Please reload the page and try again.';
    } elseif (!in_array($action, ['publish', 'update', 'show', 'hide', 'delete'], true)) {
        $error = 'Invalid action.';
    } elseif (!isset($audiences[$audience])) {
        $error = 'Select where the notice is shown.';
    } elseif ($action !== 'publish' && !$edit) {
        $error = 'Notice not found.';
    } elseif ($photo_error !== '') {
        $error = $photo_error;
    } elseif (in_array($action, ['publish', 'update'], true) && $title === '') {
        $error = 'Title is required.';
    } elseif (in_array($action, ['publish', 'update'], true) && $video_url !== '' && system_notice_youtube_id($video_url) === '') {
        $error = 'Enter a YouTube video link (for example https://youtu.be/… or https://www.youtube.com/watch?v=…).';
    } elseif (in_array($action, ['publish', 'update'], true) && $body === '' && $image_path === '' && $video_url === '') {
        $error = 'Write the notice text, or add a photo or a video.';
    } elseif ($show_from === false || $show_to === false) {
        $error = 'Enter valid From and To dates.';
    } elseif ($show_from !== '' && $show_to !== '' && $show_from > $show_to) {
        $error = 'From date must be on or before To date.';
    } else {
        if ($edit && $action !== 'update') {
            $audience = $edit['audience'];
            $show_from = (string)($edit['show_from'] ?? '');
            $show_to = (string)($edit['show_to'] ?? '');
        }
        $from_value = $show_from === '' ? null : $show_from;
        $to_value = $show_to === '' ? null : $show_to;
        mysqli_begin_transaction($conn);
        try {
            // One visible notice per place and day: showing one hides the others of that
            // place whose dates overlap it. Notices on other dates stay as they are.
            if ($action === 'publish' || $action === 'show' || ($action === 'update' && $edit['status'] === 'active')) {
                $overlap_from = $from_value ?? '1000-01-01';
                $overlap_to = $to_value ?? '9999-12-31';
                $stmt = mysqli_prepare($conn, "UPDATE system_notices SET status='inactive'
                    WHERE audience=? AND status='active' AND id<>?
                    AND COALESCE(show_from, '1000-01-01') <= ? AND COALESCE(show_to, '9999-12-31') >= ?");
                mysqli_stmt_bind_param($stmt, 'siss', $audience, $id, $overlap_to, $overlap_from);
                if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Cannot hide previous notice.');
            }
            if ($action === 'publish') {
                $image_value = $image_path === '' ? null : $image_path;
                $video_value = $video_url === '' ? null : $video_url;
                $stmt = mysqli_prepare($conn, 'INSERT INTO system_notices (audience,title,message,image_path,video_url,show_from,show_to) VALUES (?,?,?,?,?,?,?)');
                mysqli_stmt_bind_param($stmt, 'sssssss', $audience, $title, $body, $image_value, $video_value, $from_value, $to_value);
                $flash = 'Notice published successfully.';
            } elseif ($action === 'update') {
                $image_value = $image_path === '' ? null : $image_path;
                $video_value = $video_url === '' ? null : $video_url;
                $stmt = mysqli_prepare($conn, 'UPDATE system_notices SET audience=?, title=?, message=?, image_path=?, video_url=?, show_from=?, show_to=? WHERE id=?');
                mysqli_stmt_bind_param($stmt, 'sssssssi', $audience, $title, $body, $image_value, $video_value, $from_value, $to_value, $id);
                $flash = 'Notice updated successfully.';
            } elseif ($action === 'delete') {
                $stmt = mysqli_prepare($conn, 'DELETE FROM system_notices WHERE id=?');
                mysqli_stmt_bind_param($stmt, 'i', $id);
                $flash = 'Notice deleted.';
            } else {
                $status = $action === 'show' ? 'active' : 'inactive';
                $stmt = mysqli_prepare($conn, 'UPDATE system_notices SET status=? WHERE id=?');
                mysqli_stmt_bind_param($stmt, 'si', $status, $id);
                $flash = $action === 'show' ? 'Notice is now shown.' : 'Notice hidden.';
            }
            if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Cannot save notice.');
            mysqli_commit($conn);
            // The old photo file goes once it is replaced, removed, or its notice is deleted.
            if ($old_image !== '' && ($action === 'delete' || ($action === 'update' && $image_path !== $old_image))) {
                system_notice_delete_image($old_image);
            }
            $_SESSION['system_notice_flash'] = $flash;
            header('Location: notice_publish.php');
            exit;
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            $error = 'Unable to save the notice. Please try again.';
        }
    }
    // A photo uploaded with a form that was not saved is not kept.
    if ($error !== '' && $new_image !== '') {
        system_notice_delete_image($new_image);
        $image_path = (string)($edit['image_path'] ?? '');
    }
}

$notices = mysqli_query($conn, 'SELECT * FROM system_notices ORDER BY published_at DESC, id DESC');

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<div class="row">
 <div class="col-lg-4"><div class="card">
  <div class="card-header"><h3 class="card-title"><?= $edit ? 'Edit Notice' : 'Publish Notice' ?></h3></div>
  <form method="post" enctype="multipart/form-data">
   <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
   <input type="hidden" name="action" value="<?= $edit ? 'update' : 'publish' ?>">
   <?php if ($edit): ?><input type="hidden" name="notice_id" value="<?= (int)$edit['id'] ?>"><?php endif; ?>
   <div class="card-body">
    <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <div class="form-group">
     <label>Show On</label>
     <div>
      <?php foreach ($audiences as $key => $label): ?>
       <div class="custom-control custom-radio custom-control-inline">
        <input type="radio" class="custom-control-input" id="audience_<?= $key ?>" name="audience" value="<?= $key ?>" <?= $audience === $key ? 'checked' : '' ?>>
        <label class="custom-control-label" for="audience_<?= $key ?>"><?= htmlspecialchars($label) ?></label>
       </div>
      <?php endforeach; ?>
     </div>
     <small class="text-muted d-block mt-1">Before Login: everyone who opens the login page sees it. After Login: only company admins see it, once, after logging in (not staff or managers).</small>
    </div>
    <div class="form-group"><label for="noticeTitle">Title</label><input id="noticeTitle" name="title" required maxlength="180" class="form-control" value="<?= htmlspecialchars($title) ?>"></div>
    <div class="form-group"><label for="noticeMessage">Notice <small class="text-muted">(text, photo, video, or any of them)</small></label><textarea id="noticeMessage" name="message" class="form-control" rows="5" placeholder="Notice text (optional when a photo or video is added)"><?= htmlspecialchars($body) ?></textarea></div>
    <div class="form-group">
     <label for="noticePhoto">Photo <small class="text-muted">(Optional · JPG, PNG, GIF or WEBP, up to 5 MB)</small></label>
     <label class="notice-drop" id="noticeDrop" for="noticePhoto">
      <input type="file" id="noticePhoto" name="photo" accept="image/jpeg,image/png,image/gif,image/webp" class="d-none">
      <span class="notice-drop-hint"><i class="fas fa-cloud-upload-alt fa-2x d-block mb-1"></i>Drag &amp; drop a photo here, or click to choose</span>
      <img id="noticePhotoPreview" alt="Notice photo" class="<?= $image_path !== '' ? '' : 'd-none' ?>" src="<?= $image_path !== '' ? htmlspecialchars(system_notice_image_url($image_path)) : '' ?>">
     </label>
     <div class="d-flex align-items-center mt-1">
      <small class="text-muted mr-auto" id="noticePhotoName"><?= $image_path !== '' ? 'Saved photo' : '' ?></small>
      <?php if ($edit && $image_path !== ''): ?>
       <div class="custom-control custom-checkbox"><input type="checkbox" class="custom-control-input" id="noticeRemovePhoto" name="remove_photo" value="1"><label class="custom-control-label text-danger small" for="noticeRemovePhoto">Remove photo</label></div>
      <?php endif; ?>
      <button type="button" class="btn btn-link btn-sm text-danger p-0 ml-2 d-none" id="noticePhotoClear">Clear chosen photo</button>
     </div>
    </div>
    <div class="form-group"><label for="noticeVideo">YouTube Video <small class="text-muted">(Optional · paste the video link)</small></label><input type="url" id="noticeVideo" name="video_url" class="form-control" maxlength="255" placeholder="https://youtu.be/… or https://www.youtube.com/watch?v=…" value="<?= htmlspecialchars((string)$video_url) ?>"><small class="text-muted">The video plays inside the notice.</small></div>
    <div class="form-row">
     <div class="form-group col-sm-6 mb-1"><label for="noticeFrom">Show From <small class="text-muted">(Optional)</small></label><input type="date" id="noticeFrom" name="show_from" class="form-control" value="<?= htmlspecialchars((string)$show_from) ?>"></div>
     <div class="form-group col-sm-6 mb-1"><label for="noticeTo">Show To <small class="text-muted">(Optional)</small></label><input type="date" id="noticeTo" name="show_to" class="form-control" value="<?= htmlspecialchars((string)$show_to) ?>"></div>
    </div>
    <small class="text-muted d-block">The notice shows from the start of the From day to the end of the To day. Leave both empty to show it until you hide it.</small>
   </div>
   <div class="card-footer">
    <button type="submit" class="btn btn-primary"><i class="fas <?= $edit ? 'fa-save' : 'fa-bullhorn' ?>"></i> <?= $edit ? 'Update Notice' : 'Publish Notice' ?></button>
    <?php if ($edit): ?><a href="notice_publish.php" class="btn btn-secondary">Cancel</a><?php endif; ?>
   </div>
  </form>
 </div></div>
 <div class="col-lg-8"><div class="card">
  <div class="card-header"><h3 class="card-title">Published Notices</h3></div>
  <div class="card-body table-responsive"><table class="table table-bordered notice-table">
   <thead><tr><th class="notice-sl">SL</th><th class="notice-where">Show On</th><th class="notice-title">Title</th><th class="notice-message">Notice</th><th class="notice-published">Show Dates</th><th class="notice-action">Action</th></tr></thead>
   <tbody>
   <?php $sl = 1; while ($row = mysqli_fetch_assoc($notices)): $active = $row['status'] === 'active'; ?>
    <tr>
     <td><?= $sl++ ?></td>
     <?php
     $state_badges = ['visible' => ['badge-success', 'Visible'], 'scheduled' => ['badge-warning', 'Scheduled'], 'expired' => ['badge-secondary', 'Expired'], 'hidden' => ['badge-light border', 'Hidden']];
     $state_badge = $state_badges[system_notice_state($row)];
     ?>
     <td><span class="badge <?= $row['audience'] === 'login' ? 'badge-info' : 'badge-primary' ?>"><?= htmlspecialchars($audiences[$row['audience']] ?? $row['audience']) ?></span><br><span class="badge <?= $state_badge[0] ?> mt-1"><?= $state_badge[1] ?></span></td>
     <td><?= htmlspecialchars($row['title']) ?></td>
     <td>
      <?php if (!empty($row['image_path'])): ?><img src="<?= htmlspecialchars(system_notice_image_url($row['image_path'])) ?>" alt="" class="notice-thumb mb-1"><?php endif; ?>
      <?php if (!empty($row['video_url'])): ?><div class="mb-1"><a href="<?= htmlspecialchars($row['video_url']) ?>" target="_blank" rel="noopener" class="small"><i class="fab fa-youtube text-danger mr-1"></i>Video</a></div><?php endif; ?>
      <?= nl2br(htmlspecialchars($row['message'])) ?>
     </td>
     <td class="small">
      <?php if (empty($row['show_from']) && empty($row['show_to'])): ?>Always<?php else: ?>
       <?= !empty($row['show_from']) ? htmlspecialchars(date('d-m-Y', strtotime($row['show_from']))) : 'Any day' ?><br>to <?= !empty($row['show_to']) ? htmlspecialchars(date('d-m-Y', strtotime($row['show_to']))) : 'Any day' ?>
      <?php endif; ?>
      <div class="text-muted">Published <?= htmlspecialchars(date('d-m-Y', strtotime($row['published_at']))) ?></div>
     </td>
     <td>
      <a href="?edit=<?= (int)$row['id'] ?>" class="btn btn-info btn-sm mb-1" title="Edit" aria-label="Edit notice"><i class="fas fa-edit"></i></a>
      <form method="post" class="d-inline">
       <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
       <input type="hidden" name="action" value="<?= $active ? 'hide' : 'show' ?>">
       <input type="hidden" name="notice_id" value="<?= (int)$row['id'] ?>">
       <button type="submit" class="btn <?= $active ? 'btn-warning' : 'btn-success' ?> btn-sm mb-1" title="<?= $active ? 'Hide' : 'Show' ?>"><i class="fas <?= $active ? 'fa-eye-slash' : 'fa-eye' ?>"></i></button>
      </form>
      <form method="post" class="d-inline" onsubmit="return confirm('Delete this notice?');">
       <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
       <input type="hidden" name="action" value="delete">
       <input type="hidden" name="notice_id" value="<?= (int)$row['id'] ?>">
       <button type="submit" class="btn btn-danger btn-sm mb-1" title="Delete" aria-label="Delete notice"><i class="fas fa-trash"></i></button>
      </form>
     </td>
    </tr>
   <?php endwhile; ?>
   </tbody>
  </table></div>
 </div></div>
</div>
<style>
.notice-table { table-layout: fixed; }
.notice-table .notice-sl { width: 50px; min-width: 50px; white-space: nowrap; }
.notice-table .notice-where { width: 14%; }
.notice-table .notice-title { width: 18%; }
.notice-table .notice-message { width: 34%; }
.notice-table .notice-published { width: 13%; }
.notice-table .notice-action { width: 15%; }
.notice-table td:nth-child(3), .notice-table td:nth-child(4) { overflow-wrap: anywhere; }
.notice-thumb { display: block; max-width: 100%; max-height: 90px; border-radius: 4px; border: 1px solid #dee2e6; }
/* Photo drop area: click to choose, or drop a photo on it. */
.notice-drop { display: flex; flex-direction: column; align-items: center; justify-content: center; min-height: 130px; margin: 0; padding: 12px; border: 2px dashed #ced4da; border-radius: 8px; background: #f8f9fa; color: #6c757d; text-align: center; cursor: pointer; font-weight: normal; transition: border-color .15s, background-color .15s; }
.notice-drop:hover, .notice-drop.is-over { border-color: #007bff; background: #eaf4ff; color: #007bff; }
.notice-drop img { max-width: 100%; max-height: 220px; border-radius: 6px; margin-top: 8px; }
.notice-drop.has-photo .notice-drop-hint { font-size: .8rem; }
.notice-drop.has-photo .notice-drop-hint .fa-2x { display: none !important; }
</style>
<script>
// Notice photo: click the box to choose a photo, or drag and drop one onto it; a preview shows.
(function () {
    var drop = document.getElementById('noticeDrop'), input = document.getElementById('noticePhoto');
    var preview = document.getElementById('noticePhotoPreview'), name = document.getElementById('noticePhotoName');
    var clear = document.getElementById('noticePhotoClear'), remove = document.getElementById('noticeRemovePhoto');
    if (!drop || !input) return;
    var saved = preview.getAttribute('src') || '';
    if (saved) drop.classList.add('has-photo');
    function show(file) {
        if (!file) {
            preview.src = saved; preview.classList.toggle('d-none', !saved || (remove && remove.checked));
            drop.classList.toggle('has-photo', !!saved && !(remove && remove.checked));
            name.textContent = saved && !(remove && remove.checked) ? 'Saved photo' : '';
            clear.classList.add('d-none');
            return;
        }
        if (!/^image\/(jpeg|png|gif|webp)$/.test(file.type)) { alert('Use a JPG, PNG, GIF or WEBP photo.'); input.value = ''; show(null); return; }
        if (file.size > 5 * 1024 * 1024) { alert('The photo must be 5 MB or smaller.'); input.value = ''; show(null); return; }
        var reader = new FileReader();
        reader.onload = function () { preview.src = reader.result; preview.classList.remove('d-none'); };
        reader.readAsDataURL(file);
        drop.classList.add('has-photo');
        name.textContent = file.name + ' (' + Math.round(file.size / 1024) + ' KB)';
        clear.classList.remove('d-none');
        if (remove) remove.checked = false;
    }
    input.addEventListener('change', function () { show(input.files[0]); });
    ['dragenter', 'dragover'].forEach(function (type) {
        drop.addEventListener(type, function (event) { event.preventDefault(); drop.classList.add('is-over'); });
    });
    ['dragleave', 'drop'].forEach(function (type) {
        drop.addEventListener(type, function (event) { event.preventDefault(); drop.classList.remove('is-over'); });
    });
    drop.addEventListener('drop', function (event) {
        var files = event.dataTransfer && event.dataTransfer.files;
        if (!files || !files.length) return;
        var transfer = new DataTransfer();
        transfer.items.add(files[0]);
        input.files = transfer.files;
        show(files[0]);
    });
    clear.addEventListener('click', function () { input.value = ''; show(null); });
    if (remove) remove.addEventListener('change', function () { if (remove.checked) input.value = ''; show(null); });
})();
</script>
<?php require_once '../includes/footer.php'; ?>
