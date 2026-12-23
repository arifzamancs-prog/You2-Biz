<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/purchase_return_helper.php';

$cid = (int)$_SESSION['user_id'];

if(is_agent_user() || !manager_has_permission('suppliers')){
    header('Location: index.php');
    exit;
}

ensure_fifo_inventory_tables($conn);
purchase_return_schema($conn);
$branch_scope = selected_branch_id($conn, false);
// Multi Branch: vendor purchases are stocked in Main Warehouse, so Head Office also finds and
// lists the warehouse's purchases (as the Dashboard counts them). Other branches: their own.
$purchase_branch_ids = $branch_scope > 0 ? [(int)$branch_scope] : [];
if($branch_scope > 0){
    $scope_branch = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT is_head_office FROM branches WHERE id=' . (int)$branch_scope . ' AND user_id=' . $cid . ' LIMIT 1'));
    if(!empty($scope_branch['is_head_office'])){
        $warehouse_row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id FROM branches WHERE user_id=" . $cid . " AND is_head_office=0 AND branch_name='Main Warehouse' LIMIT 1"));
        if(!empty($warehouse_row['id'])) $purchase_branch_ids[] = (int)$warehouse_row['id'];
    }
}
$purchase_branch_sql = static fn($column) => $purchase_branch_ids ? ' AND ' . $column . ' IN (' . implode(',', $purchase_branch_ids) . ')' : '';
$find = trim((string)($_GET['purchase_no'] ?? ''));
$find_error = '';
$find_matches = [];

// Find a purchase by number and open its return form. Not a number: the purchases of that
// vendor name, mobile number or amount; one opens at once, several are listed to pick from.
if($find !== ''){
    $sql = 'SELECT id FROM purchases WHERE user_id=? AND purchase_no=?' . $purchase_branch_sql('branch_id');
    $types = 'is';
    $params = [$cid, $find];
    $found = purchase_return_rows($conn, $sql . ' LIMIT 1', $types, $params);
    if($found){
        header('Location: purchase_return_create.php?purchase_id=' . (int)$found[0]['id']);
        exit;
    }
    $where = [];
    $types = 'i';
    $params = [$cid];
    $like = '%' . $find . '%';
    $where[] = 'p.purchase_no LIKE ?'; $types .= 's'; $params[] = $like;
    $where[] = 's.supplier_name LIKE ?'; $types .= 's'; $params[] = $like;
    $digits = preg_replace('/\D+/', '', $find);
    if(strlen($digits) >= 5 && preg_match('/^[\d\s+()-]+$/', $find)){
        // Mobile number in any form (01XXXXXXXXX, +880 1X XXXX XXXX …): compare the digits.
        $core = preg_replace('/^(?:880|0)/', '', $digits);
        $where[] = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(s.phone,''),' ',''),'-',''),'+',''),'(',''),')','') LIKE ?";
        $types .= 's'; $params[] = '%' . $core . '%';
    }
    $amount = str_replace(',', '', $find);
    if(is_numeric($amount)){
        $where[] = 'ABS(p.total_amount-?)<0.005'; $types .= 'd'; $params[] = (float)$amount;
    }
    $find_matches = purchase_return_rows(
        $conn,
        'SELECT p.id, p.purchase_no, p.purchase_date, p.total_amount, s.supplier_name, s.phone FROM purchases p LEFT JOIN suppliers s ON s.id=p.supplier_id
         WHERE p.user_id=?' . $purchase_branch_sql('p.branch_id') . ' AND (' . implode(' OR ', $where) . ') ORDER BY p.id DESC LIMIT 50',
        $types,
        $params
    );
    if(count($find_matches) === 1){
        header('Location: purchase_return_create.php?purchase_id=' . (int)$find_matches[0]['id']);
        exit;
    }
    if(!$find_matches){
        $find_error = 'No purchase found for "' . $find . '".';
        // The purchase exists but in another location: say where, so the user can switch to it.
        $elsewhere = purchase_return_rows($conn, 'SELECT p.id, b.branch_name, b.is_head_office FROM purchases p LEFT JOIN branches b ON b.id=p.branch_id AND b.user_id=p.user_id WHERE p.user_id=? AND p.purchase_no=? LIMIT 1', 'is', [$cid, $find]);
        if($elsewhere){
            $where_name = !empty($elsewhere[0]['is_head_office']) ? 'Head Office' : (string)($elsewhere[0]['branch_name'] ?? 'another branch');
            $switch_to = $where_name === 'Main Warehouse' ? 'Head Office (it sees the Main Warehouse purchases)' : $where_name;
            $find_error = '"' . $find . '" was purchased into ' . $where_name . '. Select ' . $switch_to . ' from the branch list at the top to return it.';
        }
    }
}

$returns = purchase_return_list($conn, $cid, count($purchase_branch_ids) === 1 ? $purchase_branch_ids[0] : 0);
if(count($purchase_branch_ids) > 1){
    $returns = array_values(array_filter($returns, fn($row) => in_array((int)($row['branch_id'] ?? 0), $purchase_branch_ids, true)));
}
$recent_sql = 'SELECT p.purchase_no, p.total_amount, s.supplier_name, s.phone FROM purchases p LEFT JOIN suppliers s ON s.id=p.supplier_id WHERE p.user_id=?' . $purchase_branch_sql('p.branch_id') . ' ORDER BY p.id DESC LIMIT 300';
$recent = purchase_return_rows($conn, $recent_sql, 'i', [$cid]);
$message = $_SESSION['purchase_return_error'] ?? '';
unset($_SESSION['purchase_return_error']);
$saved = $_SESSION['purchase_return_saved'] ?? '';
unset($_SESSION['purchase_return_saved']);

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>

<div class="card">

<div class="card-header">
    <h3 class="card-title">Purchase Return</h3>
    <a class="float-right" href="index.php">Purchases</a>
</div>

<div class="card-body">

<?php if($saved !== ''){ ?><div class="alert alert-success"><?= purchase_return_h($saved); ?></div><?php } ?>
<?php if($message !== ''){ ?><div class="alert alert-danger"><?= purchase_return_h($message); ?></div><?php } ?>
<?php if($find_error !== ''){ ?><div class="alert alert-danger"><?= purchase_return_h($find_error); ?></div><?php } ?>

<form method="get" class="mb-3">
    <div class="input-group" style="max-width:720px;">
        <input type="text" id="purchase_no" name="purchase_no" aria-label="Purchase no, vendor name, mobile no or amount" class="form-control" list="returnPurchases" required
               placeholder="Type purchase no, <?= purchase_return_h(strtolower(supplier_display_text('Supplier'))); ?> name, mobile no or amount" value="<?= purchase_return_h($find); ?>">
        <datalist id="returnPurchases">
            <?php foreach($recent as $row){ ?>
                <option value="<?= purchase_return_h($row['purchase_no']); ?>"><?= purchase_return_h(($row['supplier_name'] ?? '') . (trim((string)($row['phone'] ?? '')) !== '' ? ' - ' . $row['phone'] : '') . ' - ' . number_format((float)$row['total_amount'], 2)); ?></option>
            <?php } ?>
        </datalist>
        <div class="input-group-append">
            <button type="submit" class="btn btn-primary"><i class="fas fa-undo"></i> Return to <?= purchase_return_h(supplier_display_text('Supplier')); ?></button>
        </div>
    </div>
    <small class="text-muted">Only products from that purchase which are still in stock (not sold or used) can be returned.</small>
</form>

<?php if(count($find_matches) > 1){ ?>
<div class="card card-outline card-primary mb-3" style="max-width:720px;">
    <div class="card-header py-2"><strong><?= count($find_matches); ?> purchases found for "<?= purchase_return_h($find); ?>"</strong> <small class="text-muted">- pick one</small></div>
    <div class="card-body p-0"><div class="table-responsive"><table class="table table-sm table-hover mb-0">
        <thead><tr><th>Purchase No</th><th>Date</th><th><?= purchase_return_h(supplier_display_text('Supplier')); ?></th><th class="text-right">Total</th><th></th></tr></thead>
        <tbody>
        <?php foreach($find_matches as $match){ ?>
            <tr>
                <td><?= purchase_return_h($match['purchase_no']); ?></td>
                <td><?= purchase_return_h(date('d-m-Y', strtotime((string)$match['purchase_date']))); ?></td>
                <td><?= purchase_return_h($match['supplier_name'] ?? ''); ?><?php if(trim((string)($match['phone'] ?? '')) !== ''){ ?><br><small class="text-muted"><?= purchase_return_h($match['phone']); ?></small><?php } ?></td>
                <td class="text-right"><?= number_format((float)$match['total_amount'], 2); ?></td>
                <td class="text-right"><a class="btn btn-primary btn-xs" href="purchase_return_create.php?purchase_id=<?= (int)$match['id']; ?>"><i class="fas fa-undo"></i> Return</a></td>
            </tr>
        <?php } ?>
        </tbody>
    </table></div></div>
</div>
<?php } ?>

<div class="table-responsive">
<table id="example1" data-desktop-table="true" class="table table-bordered table-striped">
    <thead>
    <tr>
        <th>Return No</th>
        <th>Date</th>
        <th>Purchase No</th>
        <th><?= purchase_return_h(supplier_display_text('Supplier')); ?></th>
        <th>Total</th>
        <th>Due Deducted</th>
        <th>Cash Refund</th>
        <th>Action</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach($returns as $row){ ?>
        <tr>
            <td><?= purchase_return_h($row['return_no']); ?></td>
            <td><?= purchase_return_h(app_date($row['return_date'])); ?></td>
            <td><a href="view.php?id=<?= (int)$row['purchase_id']; ?>"><?= purchase_return_h($row['purchase_no']); ?></a></td>
            <td><?= purchase_return_h($row['supplier_name']); ?></td>
            <td><?= number_format((float)$row['total_amount'], 2); ?></td>
            <td><?= number_format((float)$row['due_adjusted'], 2); ?></td>
            <td><?= number_format((float)$row['cash_refund'], 2); ?><?= (float)$row['cash_refund'] > 0 && !empty($row['wallet_name']) ? '<br><small class="text-muted">' . purchase_return_h($row['wallet_name']) . '</small>' : ''; ?></td>
            <td><a href="purchase_return_print.php?id=<?= (int)$row['id']; ?>" target="_blank" class="btn btn-success btn-sm">Print</a></td>
        </tr>
    <?php } ?>
    </tbody>
</table>
</div>

</div>

</div>

<?php require_once '../includes/footer.php'; ?>
