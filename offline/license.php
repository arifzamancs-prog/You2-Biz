<?php
// Offline version → Admin → License: this PC's ID and the license key. Without a good key only this
// page opens (includes/offline_license_helper.php). Only in the offline version.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/offline_license_helper.php';

if (!you2biz_offline_mode()) {
    header('Location: ' . app_path('dashboard.php'));
    exit;
}
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
if (empty($_SESSION['offline_license_csrf'])) $_SESSION['offline_license_csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['offline_license_csrf'];
$message = '';
$message_type = 'danger';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_key') {
    $key = (string)($_POST['license_key'] ?? '');
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) $message = 'The page expired. Please try again.';
    elseif (!is_admin_user()) $message = 'Only the admin can enter the license key.';
    else {
        $check = you2biz_license_check($conn, $key);
        if ($check['ok']) {
            you2biz_license_save_key($conn, $key);
            you2biz_license_check($conn, null, true);
            $message = 'License saved. Valid till ' . date('d-m-Y', strtotime($check['expiry'])) . '.';
            $message_type = 'success';
        } else {
            $message = 'Not saved: ' . $check['reason'];
        }
    }
}
$state = you2biz_license_check($conn);
$pc_id = you2biz_license_pc_id();
$company_name = (string)(mysqli_fetch_row(mysqli_query($conn, 'SELECT name FROM users WHERE id=' . (int)($_SESSION['user_id'] ?? 0) . ' LIMIT 1'))[0] ?? '');

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<section class="content"><div class="container-fluid">
<?php if ($message !== '') { ?><div class="alert alert-<?= $message_type; ?>"><?= $h($message); ?></div><?php } ?>
<div class="row"><div class="col-lg-8">
<div class="card card-outline <?= $state['ok'] ? 'card-success' : 'card-danger'; ?>">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-key mr-2"></i>License</h3></div>
    <div class="card-body">
        <?php if ($state['ok']) { ?>
            <div class="alert alert-success mb-3"><i class="fas fa-check-circle mr-1"></i>Licensed to <strong><?= $h($state['company']); ?></strong>, valid till <strong><?= $h(date('d-m-Y', strtotime($state['expiry']))); ?></strong> (<?= (int)$state['days_left']; ?> day<?= $state['days_left'] === 1 ? '' : 's'; ?> left).</div>
        <?php } else { ?>
            <div class="alert alert-warning mb-3"><i class="fas fa-lock mr-1"></i><?= $h($state['reason']); ?> You2 Biz opens again when a good license key is entered below.</div>
        <?php } ?>
        <label class="mb-1">This PC's ID</label>
        <div class="input-group mb-1" style="max-width:420px">
            <input type="text" class="form-control font-weight-bold" id="pc-id" value="<?= $h($pc_id); ?>" readonly style="font-family:Consolas,monospace;letter-spacing:1px">
            <div class="input-group-append"><button type="button" class="btn btn-outline-secondary" onclick="var i=document.getElementById('pc-id');i.select();document.execCommand('copy');this.textContent='Copied';">Copy</button></div>
        </div>
        <p class="text-muted small mb-3">Send this PC ID and the company name (<?= $h($company_name); ?>) to You2 Technologies to get the license key (or a new one when it expires).</p>
        <form method="post" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= $h($csrf); ?>">
            <input type="hidden" name="action" value="save_key">
            <label class="mb-1">License key</label>
            <textarea name="license_key" class="form-control mb-2" rows="4" style="font-family:Consolas,monospace;font-size:12px" placeholder="Paste the license key here" <?= is_admin_user() ? '' : 'disabled'; ?>></textarea>
            <?php if (is_admin_user()) { ?><button class="btn btn-primary"><i class="fas fa-save mr-1"></i>Save License</button><?php } else { ?><small class="text-muted">Only the admin can enter the license key.</small><?php } ?>
            <a href="<?= $h(app_path('logout.php')); ?>" class="btn btn-light ml-1">Logout</a>
        </form>
    </div>
</div>
</div></div>
</div></section>
<?php require_once '../includes/footer.php';
