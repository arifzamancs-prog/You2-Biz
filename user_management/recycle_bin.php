<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/recycle_bin_helper.php';

// Recycle Bin: deleted invoices, purchases, payments ... kept for 45 days; the admin can restore them.
require_admin_user();
$user_id = (int)$_SESSION['user_id'];
ensure_recycle_bin_table($conn);
recycle_bin_purge($conn, $user_id);

function recycle_bin_admin_password_ok($conn, $user_id, $password)
{
    if ($password === '') return false;
    $stmt = mysqli_prepare($conn, "SELECT password FROM users WHERE id=? AND role='admin' LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    $admin = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    return $admin && password_verify($password, (string)$admin['password']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $entry_id = (int)($_POST['entry_id'] ?? 0);
    if (!hash_equals((string)($_SESSION['recycle_bin_csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) {
        $_SESSION['recycle_bin_flash'] = ['danger', 'The request has expired. Please try again.'];
    } elseif (!recycle_bin_admin_password_ok($conn, $user_id, (string)($_POST['admin_password'] ?? ''))) {
        $_SESSION['recycle_bin_flash'] = ['danger', 'Admin password is incorrect.'];
    } elseif ($action === 'restore') {
        $result = recycle_bin_restore($conn, $user_id, $entry_id);
        $_SESSION['recycle_bin_flash'] = $result[0]
            ? ['success', $result[1], $result[2] ?? '']
            : ['danger', 'Not restored: ' . $result[1]];
    } elseif ($action === 'delete_forever') {
        $_SESSION['recycle_bin_flash'] = recycle_bin_delete_forever($conn, $user_id, $entry_id)
            ? ['success', 'Deleted permanently.']
            : ['danger', 'This item is no longer in the Recycle Bin.'];
    }
    header('Location: recycle_bin.php' . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : ''));
    exit;
}

if (empty($_SESSION['recycle_bin_csrf'])) $_SESSION['recycle_bin_csrf'] = bin2hex(random_bytes(32));
$flash = $_SESSION['recycle_bin_flash'] ?? null;
unset($_SESSION['recycle_bin_flash']);

$types = recycle_bin_types();
$filter_type = (string)($_GET['type'] ?? '');
if (!isset($types[$filter_type])) $filter_type = '';
$filter_branch = (int)($_GET['branch'] ?? 0);
$filter_from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? (string)$_GET['from'] : '';
$filter_to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? (string)$_GET['to'] : '';
$multi_branch = function_exists('company_multi_branch_enabled') && company_multi_branch_enabled($conn, $user_id);
$branches = [];
$result = mysqli_query($conn, "SELECT id, branch_name FROM branches WHERE user_id={$user_id} ORDER BY is_head_office DESC, branch_name");
while ($result && ($row = mysqli_fetch_assoc($result))) $branches[(int)$row['id']] = $row['branch_name'];

$where = "rb.user_id={$user_id}";
if ($filter_type !== '') $where .= " AND rb.item_type='" . mysqli_real_escape_string($conn, $filter_type) . "'";
if ($filter_branch > 0) $where .= " AND rb.branch_id={$filter_branch}";
if ($filter_from !== '') $where .= " AND rb.deleted_at >= '{$filter_from} 00:00:00'";
if ($filter_to !== '') $where .= " AND rb.deleted_at <= '{$filter_to} 23:59:59'";
$entries = [];
$result = mysqli_query($conn, "SELECT rb.id, rb.branch_id, rb.item_type, rb.item_id, rb.ref_no, rb.summary, rb.amount, rb.item_date, rb.deleted_by_name, rb.deleted_at, rb.data FROM recycle_bin rb WHERE {$where} ORDER BY rb.deleted_at DESC, rb.id DESC");
while ($result && ($row = mysqli_fetch_assoc($result))) {
    // What comes back with it (shown in View).
    $data = json_decode((string)$row['data'], true) ?: [];
    $parts = [];
    foreach (($data['removed'] ?? []) as $table => $rows) $parts[] = count($rows) . ' ' . recycle_bin_table_label($table) . (count($rows) === 1 ? '' : ' rows');
    $row['comes_back'] = $parts;
    $row['days_left'] = max(0, RECYCLE_BIN_KEEP_DAYS - (int)floor((time() - strtotime($row['deleted_at'])) / 86400));
    unset($row['data']);
    $entries[] = $row;
}

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>

<style>
    #recycle-table .rb-tight{width:1%;white-space:nowrap}
    #recycle-table .rb-amount{text-align:right}
</style>

<div class="card">
    <div class="card-header py-2">
        <h3 class="card-title"><i class="fas fa-trash-restore mr-2"></i>Recycle Bin</h3>
    </div>
    <div class="card-body">
        <?php if ($flash) { ?>
            <div class="alert alert-<?= htmlspecialchars($flash[0]); ?> py-2 d-flex justify-content-between align-items-center">
                <span><?= htmlspecialchars($flash[1]); ?></span>
                <?php if (!empty($flash[2])) { ?><a href="<?= htmlspecialchars(app_path($flash[2])); ?>" class="btn btn-light btn-sm text-dark" style="text-decoration:none">Open</a><?php } ?>
            </div>
        <?php } ?>
        <p class="text-muted small mb-3">Deleted invoices, purchases, expenses, money in, vendor due payments, transfers and wallet cash outs stay here for <?= RECYCLE_BIN_KEEP_DAYS; ?> days. Restore brings the record back with its own number, date, stock and wallet amounts. After <?= RECYCLE_BIN_KEEP_DAYS; ?> days an item is removed for good.</p>

        <form data-table-filter method="get" class="form-row align-items-end mb-2">
            <div class="col-md-3 form-group mb-2">
                <label class="mb-1">Type</label>
                <select name="type" class="form-control">
                    <option value="">All types</option>
                    <?php foreach ($types as $key => $type) { ?><option value="<?= htmlspecialchars($key); ?>" <?= $filter_type === $key ? 'selected' : ''; ?>><?= htmlspecialchars($type['label']); ?></option><?php } ?>
                </select>
            </div>
            <?php if ($multi_branch) { ?>
            <div class="col-md-3 form-group mb-2">
                <label class="mb-1">Branch</label>
                <select name="branch" class="form-control">
                    <option value="0">All branches</option>
                    <?php foreach ($branches as $id => $name) { ?><option value="<?= (int)$id; ?>" <?= $filter_branch === (int)$id ? 'selected' : ''; ?>><?= htmlspecialchars($name); ?></option><?php } ?>
                </select>
            </div>
            <?php } ?>
            <div class="col-md-2 form-group mb-2"><label class="mb-1">Deleted From</label><input type="date" name="from" class="form-control" value="<?= htmlspecialchars($filter_from); ?>"></div>
            <div class="col-md-2 form-group mb-2"><label class="mb-1">Deleted To</label><input type="date" name="to" class="form-control" value="<?= htmlspecialchars($filter_to); ?>"></div>
            <div class="col-md-2 form-group mb-2">
                <button type="submit" class="btn btn-primary"><i class="fas fa-filter mr-1"></i>Filter</button>
                <?php if ($filter_type !== '' || $filter_branch > 0 || $filter_from !== '' || $filter_to !== '') { ?><a href="recycle_bin.php" class="btn btn-outline-secondary" title="Clear filter"><i class="fas fa-undo-alt"></i></a><?php } ?>
            </div>
        </form>

        <table id="recycle-table" class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th class="rb-tight">Deleted At</th>
                    <th class="rb-tight">Type</th>
                    <th class="rb-tight">Ref No</th>
                    <th>Details</th>
                    <th class="rb-tight rb-amount">Amount</th>
                    <?php if ($multi_branch) { ?><th class="rb-tight">Branch</th><?php } ?>
                    <th class="rb-tight">Deleted By</th>
                    <th class="rb-tight">Days Left</th>
                    <th class="rb-tight">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($entries as $entry) { $label = $types[$entry['item_type']]['label'] ?? $entry['item_type']; ?>
                    <tr>
                        <td class="rb-tight" data-order="<?= htmlspecialchars($entry['deleted_at']); ?>"><?= htmlspecialchars(app_date(substr($entry['deleted_at'], 0, 10))); ?><small class="d-block text-muted"><?= htmlspecialchars(date('h:i A', strtotime($entry['deleted_at']))); ?></small></td>
                        <td class="rb-tight"><span class="badge badge-secondary"><?= htmlspecialchars($label); ?></span></td>
                        <td class="rb-tight"><?= htmlspecialchars($entry['ref_no'] !== '' ? $entry['ref_no'] : '-'); ?><?php if ($entry['item_date']) { ?><small class="d-block text-muted"><?= htmlspecialchars(app_date($entry['item_date'])); ?></small><?php } ?></td>
                        <td><?= htmlspecialchars($entry['summary']); ?></td>
                        <td class="rb-tight rb-amount"><?= number_format((float)$entry['amount'], 2); ?></td>
                        <?php if ($multi_branch) { ?><td class="rb-tight"><?= htmlspecialchars($branches[(int)$entry['branch_id']] ?? '-'); ?></td><?php } ?>
                        <td class="rb-tight"><?= htmlspecialchars($entry['deleted_by_name'] !== '' ? $entry['deleted_by_name'] : '-'); ?></td>
                        <td class="rb-tight"><span class="badge badge-<?= $entry['days_left'] <= 5 ? 'danger' : 'light'; ?>"><?= (int)$entry['days_left']; ?> days</span></td>
                        <td class="rb-tight">
                            <button type="button" class="btn btn-info btn-sm rb-view"
                                data-label="<?= htmlspecialchars($label); ?>" data-ref="<?= htmlspecialchars($entry['ref_no']); ?>"
                                data-summary="<?= htmlspecialchars($entry['summary']); ?>" data-amount="<?= htmlspecialchars(number_format((float)$entry['amount'], 2)); ?>"
                                data-back="<?= htmlspecialchars(implode(', ', $entry['comes_back'])); ?>" title="View"><i class="fas fa-eye"></i></button>
                            <button type="button" class="btn btn-success btn-sm rb-action" data-action="restore" data-id="<?= (int)$entry['id']; ?>" data-title="Restore <?= htmlspecialchars($label . ' ' . $entry['ref_no']); ?>" title="Restore"><i class="fas fa-undo mr-1"></i>Restore</button>
                            <button type="button" class="btn btn-danger btn-sm rb-action" data-action="delete_forever" data-id="<?= (int)$entry['id']; ?>" data-title="Delete <?= htmlspecialchars($label . ' ' . $entry['ref_no']); ?> permanently" title="Delete permanently"><i class="fas fa-trash"></i></button>
                        </td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
</div>

<div class="modal fade" id="rb-view-modal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document"><div class="modal-content">
        <div class="modal-header py-2"><h5 class="modal-title" id="rb-view-title"></h5><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>
        <div class="modal-body">
            <p class="mb-2" id="rb-view-summary"></p>
            <p class="mb-2"><strong>Amount:</strong> <span id="rb-view-amount"></span></p>
            <p class="mb-0 text-muted small"><strong>Comes back on restore:</strong> <span id="rb-view-back"></span>, with the stock and wallet amounts it had.</p>
        </div>
    </div></div>
</div>

<div class="modal fade" id="rb-action-modal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <form method="post" class="modal-content" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['recycle_bin_csrf']); ?>">
            <input type="hidden" name="action" id="rb-action">
            <input type="hidden" name="entry_id" id="rb-entry-id">
            <div class="modal-header py-2"><h5 class="modal-title" id="rb-action-title"></h5><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>
            <div class="modal-body">
                <p class="small text-muted mb-2" id="rb-action-note"></p>
                <label for="rb-password" class="mb-1">Admin Password</label>
                <input type="password" name="admin_password" id="rb-password" class="form-control" autocomplete="current-password" required>
            </div>
            <div class="modal-footer py-2"><button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary" id="rb-action-submit">Confirm</button></div>
        </form>
    </div>
</div>

<?php
$page_script = <<<'HTML'
<script>
$(function () {
    if ($.fn.DataTable) $('#recycle-table').DataTable({order: [[0, 'desc']], autoWidth: false, pageLength: 25, language: {emptyTable: 'The Recycle Bin is empty.'}});
    $(document).on('click', '.rb-view', function () {
        $('#rb-view-title').text(this.dataset.label + ' ' + this.dataset.ref);
        $('#rb-view-summary').text(this.dataset.summary);
        $('#rb-view-amount').text(this.dataset.amount);
        $('#rb-view-back').text(this.dataset.back || 'the record');
        $('#rb-view-modal').modal('show');
    });
    $(document).on('click', '.rb-action', function () {
        var restore = this.dataset.action === 'restore';
        $('#rb-action').val(this.dataset.action);
        $('#rb-entry-id').val(this.dataset.id);
        $('#rb-action-title').text(this.dataset.title);
        $('#rb-action-note').text(restore
            ? 'The record comes back with its own number and date; its stock and wallet amounts are applied again.'
            : 'It is removed for good and cannot be restored.');
        $('#rb-action-submit').attr('class', 'btn ' + (restore ? 'btn-success' : 'btn-danger')).text(restore ? 'Restore' : 'Delete Permanently');
        $('#rb-password').val('');
        $('#rb-action-modal').modal('show');
    });
    $('#rb-action-modal').on('shown.bs.modal', function () { $('#rb-password').trigger('focus'); });
});
</script>
HTML;
require_once '../includes/footer.php';
?>
