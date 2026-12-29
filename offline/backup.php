<?php
// Offline version → Admin → Backup: a backup is made by itself every day (kept 15 days); here the
// admin makes one now and downloads any of them (to keep on a USB stick or another drive).
// Only in the offline version (includes/offline_mode_helper.php); on live it sends back to the dashboard.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/offline_mode_helper.php';

if (!you2biz_offline_mode() || !is_admin_user()) {
    header('Location: ' . app_path('dashboard.php'));
    exit;
}
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
if (empty($_SESSION['offline_backup_csrf'])) $_SESSION['offline_backup_csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['offline_backup_csrf'];

// Download one backup file.
if (isset($_GET['download'])) {
    $name = basename((string)$_GET['download']);
    $path = you2biz_offline_backup_dir() . '/' . $name;
    if (!preg_match('/^you2biz_[0-9A-Za-z_\-]+\.sql\.gz$/', $name) || !is_file($path)) { http_response_code(404); exit('Backup not found.'); }
    header('Content-Type: application/gzip');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

$message = '';
$message_type = 'success';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'backup_now') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $message = 'The page expired. Please try again.';
        $message_type = 'danger';
    } else {
        [$ok, $info] = you2biz_offline_backup_now($conn, 'manual');
        $message = $ok ? 'Backup made: ' . $info . '. Download it below to keep a copy on a USB stick.' : 'The backup could not be made: ' . $info;
        $message_type = $ok ? 'success' : 'danger';
    }
}
$backups = you2biz_offline_backups();
$size = static fn($b) => $b >= 1048576 ? number_format($b / 1048576, 2) . ' MB' : number_format(max(1, $b / 1024), 0) . ' KB';

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<section class="content"><div class="container-fluid">
<?php if ($message !== '') { ?><div class="alert alert-<?= $message_type; ?>"><?= $h($message); ?></div><?php } ?>
<div class="card card-outline card-primary">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-database mr-2"></i>Backup</h3>
        <div class="card-tools"><form method="post" class="d-inline"><input type="hidden" name="csrf" value="<?= $h($csrf); ?>"><input type="hidden" name="action" value="backup_now"><button class="btn btn-primary btn-sm"><i class="fas fa-save mr-1"></i>Backup now</button></form></div></div>
    <div class="card-body">
        <p class="text-muted mb-2">All your data is on this computer only. A backup is made by itself every day and the last 15 days are kept in <code><?= $h(you2biz_offline_backup_dir()); ?></code>.
            Download a backup now and then and keep it on a USB stick or another drive: if this computer is lost or broken, your data can be brought back only from a backup.</p>
        <div class="table-responsive"><table class="table table-bordered table-striped table-sm" data-table-tools="">
            <thead class="thead-light"><tr><th style="width:50px">SL</th><th>Backup</th><th>Made</th><th class="text-right">Size</th><th style="width:120px">Download</th></tr></thead>
            <tbody>
            <?php $sl = 0; foreach ($backups as $b) { $sl++; ?>
                <tr><td><?= $sl; ?></td><td><?= $h($b['name']); ?><?= strpos($b['name'], '_daily') !== false ? ' <span class="badge badge-light border">Daily</span>' : ''; ?></td><td><?= $h(date('d-m-Y h:i A', $b['time'])); ?></td><td class="text-right"><?= $h($size($b['size'])); ?></td>
                    <td><a href="?download=<?= rawurlencode($b['name']); ?>" class="btn btn-success btn-sm"><i class="fas fa-download mr-1"></i>Download</a></td></tr>
            <?php } if (!$backups) { ?><tr><td colspan="5" class="text-center text-muted">No backup yet. Click Backup now.</td></tr><?php } ?>
            </tbody>
        </table></div>
    </div>
</div>
</div></section>
<?php require_once '../includes/footer.php';
