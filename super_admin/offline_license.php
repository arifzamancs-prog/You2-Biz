<?php
// Super Admin → company → Tools → Offline License: makes the license key of a company's offline copy
// for one PC (its PC ID from Admin → License of that copy) and an expiry date. The keys given are
// listed. The private key never leaves this server (includes/offline_license_helper.php).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/offline_license_helper.php';

require_super_admin_user();
$company_id = (int)($_GET['company_id'] ?? $_POST['company_id'] ?? 0);
$company = $company_id > 0 ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, name FROM users WHERE id={$company_id} AND role='admin' LIMIT 1")) : null;
if (!$company) die('Company not found.');
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
mysqli_query($conn, "CREATE TABLE IF NOT EXISTS offline_licenses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    company_id INT NOT NULL,
    pc_id VARCHAR(20) NOT NULL,
    expiry DATE NOT NULL,
    license_key TEXT NOT NULL,
    note VARCHAR(255) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_company (company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
if (empty($_SESSION['offline_license_admin_csrf'])) $_SESSION['offline_license_admin_csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['offline_license_admin_csrf'];

$message = '';
$made_key = '';
$form = ['pc_id' => '', 'expiry' => date('Y-m-d', strtotime('+1 year')), 'note' => ''];
// Renewing (a new key before the old one ends): the PC of this company's last key, valid one year
// more from the later of today and that key's expiry.
$last_key = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT pc_id, expiry FROM offline_licenses WHERE company_id=' . (int)$company_id . ' ORDER BY id DESC LIMIT 1'));
if ($last_key) {
    $form['pc_id'] = (string)$last_key['pc_id'];
    $form['expiry'] = date('Y-m-d', strtotime(max(date('Y-m-d'), (string)$last_key['expiry']) . ' +1 year'));
    $form['note'] = 'Renewal';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form = ['pc_id' => you2biz_license_clean_pc_id($_POST['pc_id'] ?? ''), 'expiry' => (string)($_POST['expiry'] ?? ''), 'note' => mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255)];
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) $message = 'The page expired. Please try again.';
    elseif ($form['pc_id'] === '') $message = 'Enter the PC ID (16 letters / numbers, as shown on the offline copy\'s License page).';
    elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $form['expiry']) || $form['expiry'] < date('Y-m-d')) $message = 'Choose an expiry date from today on.';
    else {
        try {
            $made_key = you2biz_license_make($company_id, $company['name'], $form['pc_id'], $form['expiry']);
            $stmt = mysqli_prepare($conn, 'INSERT INTO offline_licenses (company_id, pc_id, expiry, license_key, note) VALUES (?,?,?,?,?)');
            mysqli_stmt_bind_param($stmt, 'issss', $company_id, $form['pc_id'], $form['expiry'], $made_key, $form['note']);
            mysqli_stmt_execute($stmt);
        } catch (Throwable $e) {
            $message = $e->getMessage();
        }
    }
}
$given = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM offline_licenses WHERE company_id={$company_id} ORDER BY id DESC LIMIT 50"), MYSQLI_ASSOC);

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<section class="content"><div class="container-fluid">
<div class="card card-outline card-dark">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-key mr-2"></i>Offline License — <?= $h($company['name']); ?> (ID <?= (int)$company_id; ?>)</h3>
        <div class="card-tools"><a href="index.php" class="btn btn-light btn-sm"><i class="fas fa-arrow-left mr-1"></i>Super Admin</a></div></div>
    <div class="card-body">
        <?php if ($message !== '') { ?><div class="alert alert-danger"><?= $h($message); ?></div><?php } ?>
        <?php if ($made_key !== '') { ?>
            <div class="alert alert-success"><i class="fas fa-check-circle mr-1"></i>License key for PC <strong><?= $h($form['pc_id']); ?></strong>, valid till <strong><?= $h(date('d-m-Y', strtotime($form['expiry']))); ?></strong>. Send it to the client: Admin → License → paste → Save.</div>
            <div class="input-group mb-3"><textarea id="made-key" class="form-control" rows="3" readonly style="font-family:Consolas,monospace;font-size:12px"><?= $h($made_key); ?></textarea>
                <div class="input-group-append"><button type="button" class="btn btn-primary" onclick="var t=document.getElementById('made-key');t.select();document.execCommand('copy');this.textContent='Copied';">Copy</button></div></div>
        <?php } ?>
        <form method="post" class="form-row align-items-end" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= $h($csrf); ?>">
            <input type="hidden" name="company_id" value="<?= (int)$company_id; ?>">
            <div class="col-md-3 form-group"><label>PC ID</label><input type="text" name="pc_id" class="form-control" maxlength="24" value="<?= $h($form['pc_id']); ?>" placeholder="XXXX-XXXX-XXXX-XXXX" style="font-family:Consolas,monospace" required></div>
            <div class="col-md-2 form-group"><label>Valid till</label><input type="date" name="expiry" class="form-control" value="<?= $h($form['expiry']); ?>" min="<?= date('Y-m-d'); ?>" required></div>
            <div class="col-md-4 form-group"><label>Note</label><input type="text" name="note" class="form-control" maxlength="255" value="<?= $h($form['note']); ?>" placeholder="Optional (e.g. shop counter PC, 1 year paid)"></div>
            <div class="col-md-3 form-group"><button class="btn btn-dark btn-block"><i class="fas fa-key mr-1"></i>Make License Key</button></div>
        </form>
        <p class="text-muted small mb-3">The key works only for this company, on that PC, until the date. A new key (same PC, later date) renews it. Keep a copy of the private key file <code><?= $h(you2biz_license_key_dir()); ?>/offline_license_private.pem</code>: without it no new key can be made for copies already given.</p>
        <h6 class="font-weight-bold">Keys given</h6>
        <div class="table-responsive"><table class="table table-bordered table-striped table-sm" data-table-tools="">
            <thead class="thead-light"><tr><th>Made</th><th>PC ID</th><th>Valid till</th><th>Note</th><th>Key</th></tr></thead>
            <tbody>
            <?php foreach ($given as $g) { ?>
                <tr><td class="text-nowrap"><?= $h(date('d-m-Y h:i A', strtotime($g['created_at']))); ?></td><td style="font-family:Consolas,monospace"><?= $h($g['pc_id']); ?></td>
                    <td class="text-nowrap <?= $g['expiry'] < date('Y-m-d') ? 'text-danger' : ''; ?>"><?= $h(date('d-m-Y', strtotime($g['expiry']))); ?></td><td><?= $h($g['note']); ?></td>
                    <td><input type="text" class="form-control form-control-sm" readonly value="<?= $h($g['license_key']); ?>" onclick="this.select()" style="font-family:Consolas,monospace;font-size:11px"></td></tr>
            <?php } if (!$given) { ?><tr><td colspan="5" class="text-center text-muted">No key given yet.</td></tr><?php } ?>
            </tbody>
        </table></div>
    </div>
</div>
</div></section>
<?php require_once '../includes/footer.php';
