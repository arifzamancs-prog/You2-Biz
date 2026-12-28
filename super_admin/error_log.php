<?php
/*
 * Super Admin → Error Log: what went wrong on the pages (includes/error_log_helper.php).
 * A day at a time; filter by type, company or text; the same problem is shown once with how many
 * times it happened (the last time first). Clear removes a day's log.
 */
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/error_log_helper.php';

require_super_admin_user();
if (empty($_SESSION['sa_error_log_csrf'])) $_SESSION['sa_error_log_csrf'] = bin2hex(random_bytes(32));
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$days = el_days();
$date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date'] ?? '')) ? $_GET['date'] : date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && hash_equals($_SESSION['sa_error_log_csrf'], (string)($_POST['csrf'] ?? ''))) {
    $clear = (string)($_POST['clear'] ?? '');
    if ($clear === 'all') {
        foreach (array_merge(glob(el_dir() . '/errors-*.php') ?: [], glob(el_dir() . '/stats-*.php') ?: []) as $file) @unlink($file);
        el_forget_seen();
    } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $clear)) {
        @unlink(el_file($clear));
        @unlink(el_stats_file($clear));
        el_forget_seen($clear);
    }
    header('Location: error_log.php' . ($clear !== 'all' && $clear !== $date ? '?date=' . urlencode($date) : ''));
    exit;
}

// Seen: the menu badge drops to 0 (only newer problems raise it again).
el_mark_seen();

$types = ['fatal' => ['Fatal', 'danger', 'The page stopped'], 'error' => ['Error', 'warning', 'PHP warning / error'], 'slow' => ['Slow', 'info', 'Page took ' . (int)EL_SLOW_SECONDS . ' s or more'], 'js' => ['JS', 'secondary', 'Browser JavaScript error']];
$type = isset($types[$_GET['type'] ?? '']) ? $_GET['type'] : '';
$q = trim((string)($_GET['q'] ?? ''));

$entries = el_read($date);
$counts = array_fill_keys(array_keys($types), 0);
// Top buttons: how many DIFFERENT problems of each type (how many times each one happened is in
// the Times column).
$seen_groups = [];
foreach ($entries as $entry) {
    $t = (string)($entry['type'] ?? '');
    if (isset($counts[$t]) && !isset($seen_groups[el_group_key($entry)])) { $seen_groups[el_group_key($entry)] = true; $counts[$t]++; }
}
$stats = el_stats($date);
foreach ($counts as $t => $n) $counts[$t] = max($n, (int)($stats['groups'][$t] ?? 0));

// The same problem (type, message, place) once, with how many times and the companies / pages.
$groups = [];
foreach ($entries as $entry) {
    if ($type !== '' && ($entry['type'] ?? '') !== $type) continue;
    if ($q !== '' && stripos(json_encode($entry, JSON_UNESCAPED_UNICODE), $q) === false) continue;
    $key = el_group_key($entry);
    if (!isset($groups[$key])) {
        $groups[$key] = ['last' => $entry, 'count' => 0, 'counted' => (int)($stats['keys'][$key] ?? 0), 'companies' => [], 'pages' => [], 'max_ms' => 0];
    }
    $groups[$key]['count']++;
    if (!empty($entry['company_id'])) $groups[$key]['companies'][(int)$entry['company_id']] = trim(($entry['company'] ?? '') . ' #' . (int)$entry['company_id']);
    if (!empty($entry['url'])) $groups[$key]['pages'][strtok((string)$entry['url'], '?')] = true;
    $groups[$key]['max_ms'] = max($groups[$key]['max_ms'], (int)($entry['ms'] ?? 0));
}

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<style>
.el-msg{font-family:Consolas,monospace;font-size:12.5px;word-break:break-word;white-space:pre-wrap}
.el-meta{font-size:12px;color:#6c757d}
.el-table td{vertical-align:top}
.el-count{font-weight:700;font-size:15px}
</style>
<section class="content pt-2"><div class="container-fluid">
<div class="card">
    <div class="card-header py-2 d-flex flex-wrap align-items-center" style="gap:.5rem">
        <h3 class="card-title mb-0"><i class="fas fa-bug mr-2 text-danger"></i>Error Log</h3>
        <form method="get" class="ml-auto d-flex flex-wrap align-items-center" style="gap:.4rem">
            <select name="date" class="form-control form-control-sm" style="width:170px" onchange="this.form.submit()">
                <?php if (!in_array(date('Y-m-d'), $days, true)) { ?><option value="<?= $h(date('Y-m-d')) ?>"><?= $h(app_date(date('Y-m-d'))) ?> (today)</option><?php } ?>
                <?php foreach ($days as $day) { ?><option value="<?= $h($day) ?>"<?= $day === $date ? ' selected' : '' ?>><?= $h(app_date($day)) ?><?= $day === date('Y-m-d') ? ' (today)' : '' ?></option><?php } ?>
            </select>
            <select name="type" class="form-control form-control-sm" style="width:130px" onchange="this.form.submit()">
                <option value="">All types</option>
                <?php foreach ($types as $key => $info) { ?><option value="<?= $h($key) ?>"<?= $type === $key ? ' selected' : '' ?>><?= $h($info[0]) ?> (<?= (int)$counts[$key] ?>)</option><?php } ?>
            </select>
            <input type="search" name="q" value="<?= $h($q) ?>" class="form-control form-control-sm" style="width:200px" placeholder="Company, page or text">
            <button class="btn btn-sm btn-primary"><i class="fas fa-search"></i></button>
        </form>
    </div>
    <div class="card-body py-2">
        <div class="d-flex flex-wrap mb-2" style="gap:.5rem">
            <?php foreach ($types as $key => $info) { ?>
                <a href="?date=<?= $h($date) ?>&type=<?= $h($key) ?>" class="btn btn-sm btn-outline-<?= $h($info[1]) ?>" title="<?= $h($info[2]) ?>"><?= $h($info[0]) ?> <span class="badge badge-<?= $h($info[1]) ?> ml-1"><?= (int)$counts[$key] ?></span></a>
            <?php } ?>
            <form method="post" class="ml-auto d-flex" style="gap:.4rem" onsubmit="return confirm('Clear the log?');">
                <input type="hidden" name="csrf" value="<?= $h($_SESSION['sa_error_log_csrf']) ?>">
                <button name="clear" value="<?= $h($date) ?>" class="btn btn-sm btn-outline-danger"><i class="fas fa-trash mr-1"></i>Clear this day</button>
                <button name="clear" value="all" class="btn btn-sm btn-outline-danger">Clear all</button>
            </form>
        </div>
        <?php if (!$groups) { ?>
            <div class="alert alert-success mb-0"><i class="fas fa-check-circle mr-1"></i>No problem recorded<?= $type !== '' || $q !== '' ? ' for this filter' : '' ?> on <?= $h(app_date($date)) ?>.</div>
        <?php } else { ?>
        <div class="table-responsive"><table class="table table-sm table-bordered el-table mb-0">
            <thead class="thead-light"><tr><th style="width:90px">Last time</th><th style="width:70px">Type</th><th>Problem</th><th style="width:28%">Where</th><th style="width:70px" class="text-center">Times</th></tr></thead>
            <tbody>
            <?php foreach ($groups as $group) { $e = $group['last']; $info = $types[$e['type'] ?? ''] ?? ['?', 'light', '']; ?>
                <tr>
                    <td class="text-nowrap"><?= $h(substr((string)($e['t'] ?? ''), 11, 8)) ?></td>
                    <td><span class="badge badge-<?= $h($info[1]) ?>"><?= $h($info[0]) ?></span></td>
                    <td>
                        <div class="el-msg"><?= $h($e['msg'] ?? '') ?></div>
                        <?php if (!empty($e['file'])) { ?><div class="el-meta"><i class="far fa-file-code mr-1"></i><?= $h($e['file']) ?><?= !empty($e['line']) ? ' : line ' . (int)$e['line'] : '' ?></div><?php } ?>
                        <?php if (($e['type'] ?? '') === 'slow') { ?><div class="el-meta">Slowest: <?= number_format($group['max_ms'] / 1000, 1) ?> s</div><?php } ?>
                    </td>
                    <td class="el-meta">
                        <?php foreach (array_slice(array_keys($group['pages']), 0, 3) as $page) { ?><div><i class="fas fa-link mr-1"></i><?= $h($page) ?></div><?php } ?>
                        <?php if ($group['companies']) { ?><div><i class="fas fa-building mr-1"></i><?= $h(implode(', ', array_slice($group['companies'], 0, 3))) ?><?= count($group['companies']) > 3 ? ' +' . (count($group['companies']) - 3) : '' ?></div><?php } ?>
                        <?php if (!empty($e['user'])) { ?><div><i class="fas fa-user mr-1"></i><?= $h($e['user']) ?></div><?php } ?>
                        <div><i class="fas fa-network-wired mr-1"></i><?= $h($e['ip'] ?? '') ?> · <?= $h($e['method'] ?? '') ?></div>
                    </td>
                    <td class="text-center el-count"><?= max((int)$group['count'], (int)$group['counted']) ?></td>
                </tr>
            <?php } ?>
            </tbody>
        </table></div>
        <?php } ?>
    </div>
</div>
</div></section>
<?php require_once '../includes/footer.php'; ?>
