<?php
/*
 * Super Admin → Live Support Log: every Live Support request of the last LS_KEEP_DAYS days —
 * who was asked, the answer, how long it ran, who ended it, the pages opened on both sides and
 * what the agent changed (each form sent during the session).
 */
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/live_support_helper.php';

require_super_admin_user();
ls_schema($conn);
ls_cleanup($conn);
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$q = trim((string)($_GET['q'] ?? ''));
$where = '1=1';
$params = [];
if ($q !== '') {
    $where .= ' AND (company_name LIKE ? OR target_name LIKE ? OR company_id = ?)';
    $like = '%' . $q . '%';
    $params = [$like, $like, (int)$q];
}
$stmt = mysqli_prepare($conn, "SELECT * FROM live_support_sessions WHERE {$where} ORDER BY id DESC LIMIT 200");
if ($params) mysqli_stmt_bind_param($stmt, 'ssi', ...$params);
mysqli_stmt_execute($stmt);
$sessions = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);

$events = [];
if ($sessions) {
    $ids = implode(',', array_map(fn($s) => (int)$s['id'], $sessions));
    $res = mysqli_query($conn, "SELECT * FROM live_support_events WHERE session_id IN ({$ids}) ORDER BY id");
    while ($res && ($e = mysqli_fetch_assoc($res))) $events[(int)$e['session_id']][] = $e;
}

$status_info = [
    'requested' => ['Waiting', 'secondary'], 'active' => ['Running', 'primary'], 'ended' => ['Accepted', 'success'],
    'rejected' => ['Rejected', 'danger'], 'no_answer' => ['No answer', 'warning'], 'cancelled' => ['Cancelled', 'light'],
];
$ended_by = ['agent' => 'Live Support', 'client' => 'User', 'timeout' => 'Connection lost'];
// "sales/update_invoice.php?id=5" → "Update invoice (sales) · id=5"
$page_name = static function ($page) {
    $path = (string)parse_url((string)$page, PHP_URL_PATH);
    $query = (string)parse_url((string)$page, PHP_URL_QUERY);
    $name = ucfirst(str_replace('_', ' ', basename($path, '.php')));
    $folder = trim(dirname($path), '/.');
    return $name . ($folder !== '' ? ' (' . $folder . ')' : '') . ($query !== '' ? ' · ' . mb_substr($query, 0, 80) : '');
};
$duration = static function ($from, $to) {
    if (!$from || !$to) return '';
    $seconds = max(0, strtotime($to) - strtotime($from));
    return $seconds >= 3600 ? floor($seconds / 3600) . ' h ' . floor($seconds % 3600 / 60) . ' min' : floor($seconds / 60) . ' min ' . ($seconds % 60) . ' s';
};

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<style>
.ls-log td{vertical-align:top;font-size:13.5px}
.ls-log .ls-sub{font-size:12px;color:#6c757d}
.ls-events{font-size:12.5px;margin:0;padding-left:0;list-style:none}
.ls-events li{padding:1px 0}
.ls-events .ls-time{color:#6c757d;font-family:Consolas,monospace;margin-right:6px}
.ls-change{color:#c0392b;font-weight:600}
</style>
<section class="content pt-2"><div class="container-fluid">
<div class="card">
    <div class="card-header py-2 d-flex flex-wrap align-items-center" style="gap:.5rem">
        <h3 class="card-title mb-0"><i class="fas fa-headset mr-2 text-primary"></i>Live Support Log</h3>
        <form method="get" class="ml-auto d-flex" style="gap:.4rem">
            <input type="text" name="q" value="<?= $h($q) ?>" class="form-control form-control-sm" style="width:220px" placeholder="Company, user or company ID">
            <button class="btn btn-sm btn-primary"><i class="fas fa-search"></i></button>
        </form>
    </div>
    <div class="card-body p-2">
        <?php if (!$sessions) { ?>
            <div class="alert alert-light border mb-0">No Live Support session yet. Start one from Super Admin → a company card → <strong>Live Support</strong>.</div>
        <?php } else { ?>
        <div class="table-responsive"><table class="table table-sm table-bordered ls-log mb-0">
            <thead class="thead-light"><tr><th style="width:130px">Requested</th><th>Company / User</th><th style="width:100px">Result</th><th style="width:150px">Time</th><th>Pages &amp; changes</th></tr></thead>
            <tbody>
            <?php foreach ($sessions as $s) {
                $info = $status_info[$s['status']] ?? [$s['status'], 'light'];
                $list = $events[(int)$s['id']] ?? [];
                $changes = count(array_filter($list, fn($e) => $e['kind'] === 'change'));
            ?>
                <tr>
                    <td class="text-nowrap"><?= $h(app_date(substr((string)$s['requested_at'], 0, 10))) ?><div class="ls-sub"><?= $h(substr((string)$s['requested_at'], 11, 8)) ?></div></td>
                    <td>
                        <strong><?= $h($s['company_name']) ?></strong> <span class="ls-sub">[ID: <?= (int)$s['company_id'] ?>]</span>
                        <div><i class="fas fa-user mr-1 text-muted"></i><?= $h($s['target_name']) ?> <span class="ls-sub">· <?= $h(ucfirst($s['target_role'] === 'manager' ? 'staff' : $s['target_role'])) ?><?= $s['target_branch'] !== '' ? ' · ' . $h($s['target_branch']) : '' ?></span></div>
                        <div class="ls-sub"><i class="fas fa-network-wired mr-1"></i>You: <?= $h($s['agent_ip']) ?><?= $s['client_ip'] !== '' ? ' · User: ' . $h($s['client_ip']) : '' ?></div>
                    </td>
                    <td><span class="badge badge-<?= $h($info[1]) ?>"><?= $h($info[0]) ?></span></td>
                    <td class="ls-sub">
                        <?php if ($s['answered_at'] && in_array($s['status'], ['active', 'ended'], true)) { ?>
                            <?= $h(substr((string)$s['answered_at'], 11, 5)) ?> – <?= $s['ended_at'] ? $h(substr((string)$s['ended_at'], 11, 5)) : 'now' ?>
                            <?php if ($s['ended_at']) { ?><div><strong class="text-dark"><?= $h($duration($s['answered_at'], $s['ended_at'])) ?></strong></div><?php } ?>
                            <?php if ($s['ended_by'] !== '') { ?><div>Ended by: <?= $h($ended_by[$s['ended_by']] ?? $s['ended_by']) ?></div><?php } ?>
                        <?php } ?>
                    </td>
                    <td>
                        <?php if ($list) { ?>
                            <details>
                                <summary class="ls-sub"><?= count($list) - $changes ?> page<?= count($list) - $changes === 1 ? '' : 's' ?><?= $changes ? ' · <span class="ls-change">' . $changes . ' change' . ($changes === 1 ? '' : 's') . '</span>' : '' ?></summary>
                                <ul class="ls-events mt-1">
                                <?php foreach ($list as $e) { ?>
                                    <li><span class="ls-time"><?= $h(substr((string)$e['created_at'], 11, 8)) ?></span>
                                        <?php if ($e['kind'] === 'change') { ?><span class="ls-change"><i class="fas fa-pen mr-1"></i>Live Support changed:</span>
                                        <?php } else { ?><span class="ls-sub"><?= $e['side'] === 'agent' ? 'Live Support' : 'User' ?> opened:</span><?php } ?>
                                        <?= $h($page_name($e['page'])) ?></li>
                                <?php } ?>
                                </ul>
                            </details>
                        <?php } else { ?><span class="ls-sub">—</span><?php } ?>
                    </td>
                </tr>
            <?php } ?>
            </tbody>
        </table></div>
        <?php } ?>
    </div>
</div>
</div></section>
<?php require_once '../includes/footer.php'; ?>
