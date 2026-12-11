<?php

// Super Admin → System Update: turns the emergency system update on or off (maintenance_helper.php).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/maintenance_helper.php';

require_super_admin_user();

if (empty($_SESSION['system_update_csrf'])) $_SESSION['system_update_csrf'] = bin2hex(random_bytes(32));
$message = (string)($_SESSION['system_update_flash'] ?? '');
$message_type = (string)($_SESSION['system_update_flash_type'] ?? 'success');
unset($_SESSION['system_update_flash'], $_SESSION['system_update_flash_type']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['system_update_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $_SESSION['system_update_flash'] = 'Request could not be verified. Please try again.';
        $_SESSION['system_update_flash_type'] = 'danger';
    } elseif (($_POST['status'] ?? '') === 'minutes') {
        // While it is on: the time left, counted again from now (shown on the login page).
        $minutes = max(0, min(10080, (int)($_POST['minutes'] ?? 0)));
        if (maintenance_set_minutes_left($minutes)) {
            $_SESSION['system_update_flash'] = $minutes > 0
                ? 'Time left set to ' . $minutes . ' minute' . ($minutes === 1 ? '' : 's') . ' from now. The login page counts it down.'
                : 'Time left removed. The login page shows how long the update has run.';
            $_SESSION['system_update_flash_type'] = 'success';
        } else {
            $_SESSION['system_update_flash'] = 'The system update is not on.';
            $_SESSION['system_update_flash_type'] = 'danger';
        }
    } else {
        $turn_on = ($_POST['status'] ?? '') === 'on';
        $minutes = max(0, min(10080, (int)($_POST['minutes'] ?? 0)));
        if (maintenance_set($turn_on, $minutes)) {
            $_SESSION['system_update_flash'] = $turn_on
                ? 'System update is ON. Logged-in users see the warning and are logged out after 30 seconds; login, register and password pages are closed.'
                : 'System update is OFF. Everyone can log in again.';
            $_SESSION['system_update_flash_type'] = $turn_on ? 'warning' : 'success';
        } else {
            $_SESSION['system_update_flash'] = 'The setting could not be saved (the uploads/system folder is not writable).';
            $_SESSION['system_update_flash_type'] = 'danger';
        }
    }
    header('Location: system_update.php');
    exit;
}

$state = maintenance_state();
$times = maintenance_times();
// Turned off by itself when the time left was over (shown once, for 10 minutes).
$auto_off_at = (int)((json_decode((string)@file_get_contents(maintenance_file()), true) ?: [])['auto_off_at'] ?? 0);
if (!$state['active'] && $auto_off_at > time() - 600 && $message === '') {
    $message = 'The time left was over, so the system update turned OFF by itself at ' . date('h:i:s A', $auto_off_at) . '. Everyone can log in again.';
    $message_type = 'info';
}
$admin_login_url = app_url('admin');

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>

<div class="row">
    <div class="col-lg-7">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title"><i class="fas fa-tools mr-2"></i>System Update</h3>
            </div>
            <div class="card-body">
                <?php if ($message !== '') { ?>
                    <div class="alert alert-<?= htmlspecialchars($message_type); ?>"><?= htmlspecialchars($message); ?></div>
                <?php } ?>

                <p class="mb-2">
                    Status:
                    <?php if ($state['active']) { ?>
                        <span class="badge badge-danger px-2 py-1">ON</span>
                        <small class="text-muted ml-1">since <?= htmlspecialchars(date('d-m-Y h:i A', $state['started_at'])); ?></small>
                    <?php } else { ?>
                        <span class="badge badge-success px-2 py-1">OFF</span>
                    <?php } ?>
                </p>

                <?php if ($state['active']) { ?>
                <!-- Running time counts up; the time left (if given) counts down, as on the login page. -->
                <div class="row text-center mb-3" id="update-timers">
                    <div class="col-6">
                        <div class="border rounded p-2">
                            <small class="text-muted text-uppercase d-block">Running for</small>
                            <strong class="h4 mb-0 d-block" id="update-elapsed">--:--</strong>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="border rounded p-2">
                            <small class="text-muted text-uppercase d-block">Time left (shown on login page)</small>
                            <strong class="h4 mb-0 d-block text-info" id="update-left">--:--</strong>
                        </div>
                    </div>
                </div>

                <form method="post" class="form-inline mb-3">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['system_update_csrf']); ?>">
                    <input type="hidden" name="status" value="minutes">
                    <label class="mr-2" for="update-minutes-left">Time left from now</label>
                    <input type="number" min="0" max="10080" step="1" name="minutes" id="update-minutes-left" class="form-control form-control-sm mr-2" style="width:110px" value="<?= $times['remaining'] !== null ? (int)ceil($times['remaining'] / 60) : ''; ?>" placeholder="minutes">
                    <span class="mr-2 text-muted small">minutes</span>
                    <button type="submit" class="btn btn-sm btn-info"><i class="fas fa-clock mr-1"></i>Set</button>
                    <small class="text-muted ml-2">0 or empty: no countdown, the login page shows the running time.</small>
                </form>
                <?php } ?>

                <div class="text-muted small mb-3">
                    While it is ON:
                    <ul class="mb-0 pl-3">
                        <li>Every logged-in user (all but you) gets a locked screen: <em>"<?= htmlspecialchars(maintenance_logged_in_message()); ?>"</em> with a 30-second countdown, then is logged out. Nothing can be saved meanwhile.</li>
                        <li>Login, Register and Forgot / Reset Password take no input and show: <em>"<?= htmlspecialchars(maintenance_public_message()); ?>"</em></li>
                        <li>You stay logged in. To log in again while it is ON, use <a href="<?= htmlspecialchars($admin_login_url); ?>" target="_blank"><?= htmlspecialchars($admin_login_url); ?></a> (only the Super Admin login works there).</li>
                    </ul>
                </div>

                <form method="post" class="d-inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode($state['active'] ? 'Turn the system update OFF? Everyone can log in again.' : 'Turn the system update ON? All logged-in users will be logged out after 30 seconds.'), ENT_QUOTES); ?>);">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['system_update_csrf']); ?>">
                    <?php if ($state['active']) { ?>
                        <input type="hidden" name="status" value="off">
                        <button type="submit" class="btn btn-success"><i class="fas fa-play mr-1"></i>Turn OFF (back to normal)</button>
                    <?php } else { ?>
                        <input type="hidden" name="status" value="on">
                        <div class="form-inline mb-2">
                            <label class="mr-2" for="update-minutes">Expected update time</label>
                            <input type="number" min="0" max="10080" step="1" name="minutes" id="update-minutes" class="form-control form-control-sm mr-2" style="width:110px" placeholder="minutes">
                            <span class="text-muted small">minutes (optional; the login page counts it down)</span>
                        </div>
                        <button type="submit" class="btn btn-danger"><i class="fas fa-power-off mr-1"></i>Turn ON (emergency update)</button>
                    <?php } ?>
                </form>
            </div>
        </div>
    </div>
</div>

<?php if ($state['active']) { ?>
<script>
(function () {
    var times = <?= json_encode($times); ?>, at = Date.now(), reloading = false;
    function fmt(s) {
        s = Math.max(0, Math.floor(s));
        var h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), x = s % 60;
        return (h ? h + ':' + (m < 10 ? '0' : '') : '') + m + ':' + (x < 10 ? '0' : '') + x;
    }
    function draw() {
        var gone = (Date.now() - at) / 1000;
        document.getElementById('update-elapsed').textContent = fmt(times.elapsed + gone);
        document.getElementById('update-left').textContent = times.remaining === null
            ? 'Not set'
            : (times.remaining - gone > 0 ? fmt(times.remaining - gone) : 'Time is up');
        // The update turns off by itself 5 seconds after the time left is over: show it.
        if (times.remaining !== null && times.remaining - gone < -6 && !reloading) { reloading = true; location.reload(); }
    }
    draw();
    setInterval(draw, 1000);
})();
</script>
<?php } ?>
<?php require_once '../includes/footer.php'; ?>
