<?php
// Fixed Assets: furniture, computers, vehicles... Bought from a wallet (the money leaves the
// wallet) or already owned (counted as starting capital). Value falls each year by the
// depreciation rate (straight line); the remaining book value is an asset on the Balance Sheet.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/branch_context_helper.php';
require_once '../includes/balance_sheet_helper.php';

balance_sheet_require_access($conn);
balance_sheet_schema($conn);

$user_id = (int)$_SESSION['user_id'];
$actor_id = (int)($_SESSION['login_user_id'] ?? $user_id);
ensure_branch_accounting_columns($conn, $user_id);
$can_modify = !function_exists('manager_can_modify') || manager_can_modify();

if (empty($_SESSION['accounts_token'])) $_SESSION['accounts_token'] = bin2hex(random_bytes(32));
$token = $_SESSION['accounts_token'];
$flash = $_SESSION['fixed_assets_flash'] ?? null;
unset($_SESSION['fixed_assets_flash']);
$error = '';

$valid_date = static function ($value) {
    $d = DateTime::createFromFormat('!Y-m-d', (string)$value);
    return $d && $d->format('Y-m-d') === $value ? $value : '';
};
$asset_row = static function ($conn, $user_id, $asset_id) {
    $stmt = mysqli_prepare($conn, 'SELECT * FROM company_fixed_assets WHERE id=? AND user_id=? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 'ii', $asset_id, $user_id);
    mysqli_stmt_execute($stmt);
    return mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
};

$edit = isset($_GET['edit']) ? $asset_row($conn, $user_id, (int)$_GET['edit']) : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if (!$can_modify) throw new Exception('You do not have permission to change fixed assets.');
        if (!hash_equals($token, (string)($_POST['token'] ?? ''))) throw new Exception('Please reload the page and try again.');
        mysqli_begin_transaction($conn);

        $name = trim((string)($_POST['asset_name'] ?? ''));
        $category = trim((string)($_POST['category'] ?? ''));
        $rate = round((float)($_POST['depreciation_rate'] ?? 0), 2);
        $note = trim((string)($_POST['note'] ?? ''));

        if ($action === 'add_asset') {
            $date = $valid_date($_POST['purchase_date'] ?? '');
            $cost = round((float)($_POST['cost'] ?? 0), 2);
            $wallet_id = (int)($_POST['wallet_id'] ?? 0); // 0 = already owned, no payment now
            if ($name === '' || $date === '' || $cost <= 0) throw new Exception('Asset name, date and cost are required.');
            if ($rate < 0 || $rate > 100) throw new Exception('Depreciation must be between 0 and 100 percent a year.');

            $asset_no = generate_short_unique_txn_no($conn, 'FA', 'company_fixed_assets', 'asset_no');
            $wallet_value = $wallet_id > 0 ? $wallet_id : null;
            $stmt = mysqli_prepare($conn, 'INSERT INTO company_fixed_assets (user_id, asset_no, asset_name, category, purchase_date, cost, depreciation_rate, wallet_id, note, created_by) VALUES (?,?,?,?,?,?,?,?,?,?)');
            mysqli_stmt_bind_param($stmt, 'issssddisi', $user_id, $asset_no, $name, $category, $date, $cost, $rate, $wallet_value, $note, $actor_id);
            mysqli_stmt_execute($stmt);
            $asset_id = (int)mysqli_insert_id($conn);

            if ($wallet_id > 0) {
                debit_wallet($conn, $wallet_id, $user_id, $cost);
                record_wallet_transaction($conn, $asset_no, $user_id, $wallet_id, 'fixed_asset', $asset_id, $cost, 'Fixed asset: ' . $name, $date);
            }
            $done = 'Fixed asset "' . $name . '" saved.' . ($wallet_id > 0 ? ' BDT ' . number_format($cost, 2) . ' paid from the wallet.' : '');

        } elseif ($action === 'update_asset') {
            $asset = $asset_row($conn, $user_id, (int)($_POST['asset_id'] ?? 0));
            if (!$asset) throw new Exception('Fixed asset not found.');
            if ($name === '') throw new Exception('Asset name is required.');
            if ($rate < 0 || $rate > 100) throw new Exception('Depreciation must be between 0 and 100 percent a year.');
            $asset_id = (int)$asset['id'];
            $stmt = mysqli_prepare($conn, 'UPDATE company_fixed_assets SET asset_name=?, category=?, depreciation_rate=?, note=? WHERE id=? AND user_id=?');
            mysqli_stmt_bind_param($stmt, 'ssdsii', $name, $category, $rate, $note, $asset_id, $user_id);
            mysqli_stmt_execute($stmt);
            $done = 'Fixed asset "' . $name . '" updated.';

        } elseif ($action === 'delete_asset') {
            $asset = $asset_row($conn, $user_id, (int)($_POST['asset_id'] ?? 0));
            if (!$asset) throw new Exception('Fixed asset not found.');
            if ((int)$asset['wallet_id'] > 0) {
                credit_wallet($conn, (int)$asset['wallet_id'], $user_id, (float)$asset['cost']);
                $stmt = mysqli_prepare($conn, "DELETE FROM transactions WHERE user_id=? AND transaction_type='fixed_asset' AND reference_id=?");
                $asset_id = (int)$asset['id'];
                mysqli_stmt_bind_param($stmt, 'ii', $user_id, $asset_id);
                mysqli_stmt_execute($stmt);
            }
            mysqli_query($conn, 'DELETE FROM company_fixed_assets WHERE id=' . (int)$asset['id'] . ' AND user_id=' . $user_id);
            $done = 'Fixed asset deleted' . ((int)$asset['wallet_id'] > 0 ? '; its cost is back in the wallet.' : '.');

        } else {
            throw new Exception('Invalid action.');
        }

        mysqli_commit($conn);
        $_SESSION['fixed_assets_flash'] = $done;
        header('Location: fixed_assets.php');
        exit;
    } catch (Throwable $e) {
        try { mysqli_rollback($conn); } catch (Throwable $ignored) {}
        $error = $e->getMessage();
    }
}

$assets = [];
$totals = ['cost' => 0.0, 'depreciation' => 0.0, 'book_value' => 0.0];
$result = mysqli_query($conn, "SELECT a.*, w.wallet_name FROM company_fixed_assets a LEFT JOIN wallets w ON w.id=a.wallet_id WHERE a.user_id={$user_id} ORDER BY a.purchase_date DESC, a.id DESC");
while ($result && ($row = mysqli_fetch_assoc($result))) {
    $row += balance_sheet_asset_values($row);
    foreach ($totals as $key => $value) $totals[$key] += $row[$key];
    $assets[] = $row;
}
$categories = [];
$result = mysqli_query($conn, "SELECT DISTINCT category FROM company_fixed_assets WHERE user_id={$user_id} AND category<>'' ORDER BY category");
while ($result && ($row = mysqli_fetch_row($result))) $categories[] = $row[0];
foreach (['Furniture', 'Computer & IT', 'Machinery', 'Vehicle', 'Shop Decoration', 'Electronics'] as $suggested) {
    if (!in_array($suggested, $categories, true)) $categories[] = $suggested;
}

$wallet_options = [];
$wallet_result = active_wallets_result($conn, $user_id);
while ($wallet_result && ($wallet = mysqli_fetch_assoc($wallet_result))) $wallet_options[] = $wallet;

$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$money = static fn($v) => number_format((float)$v, 2);
$form = $edit ?: [];

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<section class="content"><div class="container-fluid">

<?php if ($flash) { ?><div class="alert alert-success"><?= $h($flash) ?></div><?php } ?>
<?php if ($error !== '') { ?><div class="alert alert-danger"><?= $h($error) ?></div><?php } ?>

<div class="row">
    <div class="col-6 col-lg-4"><div class="small-box bg-info"><div class="inner"><h4>BDT <?= $money($totals['cost']) ?></h4><p>Total Cost · <?= count($assets) ?> assets</p></div><div class="icon"><i class="fas fa-couch"></i></div></div></div>
    <div class="col-6 col-lg-4"><div class="small-box bg-warning"><div class="inner"><h4>BDT <?= $money($totals['depreciation']) ?></h4><p>Depreciation So Far</p></div><div class="icon"><i class="fas fa-chart-line"></i></div></div></div>
    <div class="col-12 col-lg-4"><div class="small-box bg-success"><div class="inner"><h4>BDT <?= $money($totals['book_value']) ?></h4><p>Present Value</p></div><div class="icon"><i class="fas fa-building"></i></div></div></div>
</div>

<div class="row">
<?php if ($can_modify) { ?>
    <div class="col-lg-4">
        <div class="card card-outline card-primary"><div class="card-header"><h3 class="card-title"><i class="fas <?= $edit ? 'fa-edit' : 'fa-plus-circle' ?> mr-1"></i><?= $edit ? 'Edit Fixed Asset' : 'Add Fixed Asset' ?></h3></div>
        <form method="post"><div class="card-body">
            <input type="hidden" name="token" value="<?= $h($token) ?>">
            <input type="hidden" name="action" value="<?= $edit ? 'update_asset' : 'add_asset' ?>">
            <?php if ($edit) { ?><input type="hidden" name="asset_id" value="<?= (int)$edit['id'] ?>"><?php } ?>
            <div class="form-group"><label for="asset_name">Asset Name</label><input id="asset_name" name="asset_name" class="form-control" maxlength="150" value="<?= $h($form['asset_name'] ?? '') ?>" placeholder="e.g. Glass showcase" required></div>
            <div class="form-group"><label for="asset_category">Category</label><input id="asset_category" name="category" class="form-control" maxlength="100" list="asset_categories" value="<?= $h($form['category'] ?? '') ?>"><datalist id="asset_categories"><?php foreach ($categories as $category) { ?><option value="<?= $h($category) ?>"><?php } ?></datalist></div>
            <?php if (!$edit) { ?>
            <div class="form-group"><label for="asset_date">Purchase Date</label><input id="asset_date" type="date" name="purchase_date" class="form-control" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required></div>
            <div class="form-group"><label for="asset_cost">Cost (BDT)</label><input id="asset_cost" type="number" step="0.01" min="0.01" name="cost" class="form-control" required></div>
            <div class="form-group"><label for="asset_wallet">Paid From</label><select id="asset_wallet" name="wallet_id" class="form-control">
                <option value="0">Already owned — no payment now (counts as starting capital)</option>
                <?php foreach ($wallet_options as $wallet) { ?><option value="<?= (int)$wallet['id'] ?>"><?= $h($wallet['wallet_name']) ?> (BDT <?= $money($wallet['balance']) ?>)</option><?php } ?>
            </select></div>
            <?php } else { ?>
            <p class="small text-muted">Date (<?= $h(app_date($edit['purchase_date'])) ?>), cost (BDT <?= $money($edit['cost']) ?>) and payment cannot change; delete and add again to correct them.</p>
            <?php } ?>
            <div class="form-group"><label for="asset_rate">Depreciation (% per year)</label><input id="asset_rate" type="number" step="0.01" min="0" max="100" name="depreciation_rate" class="form-control" value="<?= $h($form['depreciation_rate'] ?? '10') ?>"><small class="text-muted">How much of the cost its value falls each year, e.g. 10% for furniture, 25% for computers. 0 = no fall.</small></div>
            <div class="form-group mb-0"><label for="asset_note">Note <small class="text-muted">(Optional)</small></label><input id="asset_note" name="note" class="form-control" maxlength="500" value="<?= $h($form['note'] ?? '') ?>"></div>
        </div><div class="card-footer"><button class="btn btn-primary"><i class="fas fa-save mr-1"></i><?= $edit ? 'Update Asset' : 'Save Asset' ?></button><?php if ($edit) { ?> <a href="fixed_assets.php" class="btn btn-secondary">Cancel</a><?php } ?></div></form></div>
    </div>
<?php } ?>
    <div class="<?= $can_modify ? 'col-lg-8' : 'col-12' ?>">
        <div class="card"><div class="card-header"><h3 class="card-title"><i class="fas fa-building mr-1"></i>Fixed Assets</h3></div><div class="card-body table-responsive p-0">
        <table class="table table-bordered table-striped table-sm mb-0"><thead><tr><th>Asset</th><th>Bought</th><th>Paid From</th><th class="text-right">Cost</th><th class="text-right">Dep. / yr</th><th class="text-right">Depreciation</th><th class="text-right">Present Value</th><?php if ($can_modify) { ?><th>Action</th><?php } ?></tr></thead><tbody>
        <?php foreach ($assets as $asset) { ?>
        <tr>
            <td><strong><?= $h($asset['asset_name']) ?></strong><?= $asset['category'] ? '<div class="small text-muted">' . $h($asset['category']) . '</div>' : '' ?><?= $asset['note'] ? '<div class="small text-muted">' . $h($asset['note']) . '</div>' : '' ?></td>
            <td><?= $h(app_date($asset['purchase_date'])) ?></td>
            <td><?= (int)$asset['wallet_id'] > 0 ? $h($asset['wallet_name'] ?: 'Wallet') : '<span class="badge badge-light border">Already owned</span>' ?></td>
            <td class="text-right"><?= $money($asset['cost']) ?></td><td class="text-right"><?= rtrim(rtrim(number_format((float)$asset['depreciation_rate'], 2), '0'), '.') ?>%</td>
            <td class="text-right"><?= $money($asset['depreciation']) ?></td><td class="text-right font-weight-bold"><?= $money($asset['book_value']) ?></td>
            <?php if ($can_modify) { ?><td class="text-nowrap"><a href="?edit=<?= (int)$asset['id'] ?>" class="btn btn-warning btn-sm" title="Edit asset" aria-label="Edit asset"><i class="fas fa-edit"></i></a>
                <form method="post" class="d-inline" onsubmit="return confirm('<?= (int)$asset['wallet_id'] > 0 ? 'Delete this asset? Its cost goes back to the wallet.' : 'Delete this asset?' ?>');"><input type="hidden" name="token" value="<?= $h($token) ?>"><input type="hidden" name="action" value="delete_asset"><input type="hidden" name="asset_id" value="<?= (int)$asset['id'] ?>"><button class="btn btn-danger btn-sm" title="Delete asset" aria-label="Delete asset"><i class="fas fa-trash"></i></button></form></td><?php } ?>
        </tr>
        <?php } if (!$assets) { ?><tr><td colspan="<?= $can_modify ? 8 : 7 ?>" class="text-center text-muted py-3">No fixed asset yet.</td></tr><?php } ?>
        </tbody><?php if ($assets) { ?><tfoot><tr><th colspan="3">Total</th><th class="text-right"><?= $money($totals['cost']) ?></th><th></th><th class="text-right"><?= $money($totals['depreciation']) ?></th><th class="text-right"><?= $money($totals['book_value']) ?></th><?php if ($can_modify) { ?><th></th><?php } ?></tr></tfoot><?php } ?></table>
        </div></div>
    </div>
</div>

</div></section>
<?php require_once '../includes/footer.php'; ?>
