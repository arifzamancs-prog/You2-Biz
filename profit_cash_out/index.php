<?php
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/wallet_helper.php';
require_once '../includes/transaction_helper.php';
require_once '../includes/profit_cash_out_helper.php';

require_admin_user();
$user_id = (int)$_SESSION['user_id'];
ensure_default_cash_wallet($conn, $user_id);
ensure_profit_cash_out_table($conn);
ensure_profit_cash_direction_column($conn);
$error = '';

if($_SERVER['REQUEST_METHOD'] === 'POST'){
    $wallet_id = (int)($_POST['wallet_id'] ?? 0);
    // Cash In puts the owner's money into the wallet; Cash Out takes it out.
    $direction = profit_cash_direction((string)($_POST['direction'] ?? 'out'));
    $amount = (float)($_POST['amount'] ?? 0);
    $txn_date = trim($_POST['txn_date'] ?? date('Y-m-d'));
    $note = trim($_POST['note'] ?? '') ?: 'General';
    $admin_password = (string)($_POST['admin_password'] ?? '');
    $created_by = (int)($_SESSION['login_user_id'] ?? $user_id);

    $password_stmt = mysqli_prepare($conn, "SELECT password FROM users WHERE id=? AND role='admin' LIMIT 1");
    mysqli_stmt_bind_param($password_stmt, 'i', $user_id);
    mysqli_stmt_execute($password_stmt);
    $admin_user = mysqli_fetch_assoc(mysqli_stmt_get_result($password_stmt));

    if(!$admin_user || $admin_password === '' || !password_verify($admin_password, $admin_user['password'])){
        $error = 'Admin password is incorrect.';
    }elseif($wallet_id <= 0 || $amount <= 0 || $txn_date === ''){
        $error = 'Select a wallet and enter a valid amount.';
    }else{
        ensure_profit_cash_out_transaction_type($conn);
        mysqli_begin_transaction($conn);
        try{
            $wallet_stmt = mysqli_prepare($conn, "SELECT id FROM wallets WHERE id=? AND user_id=? AND status='active' LIMIT 1");
            mysqli_stmt_bind_param($wallet_stmt, 'ii', $wallet_id, $user_id);
            mysqli_stmt_execute($wallet_stmt);
            if(!mysqli_fetch_assoc(mysqli_stmt_get_result($wallet_stmt))){
                throw new Exception('Selected wallet is not available.');
            }

            $txn_no = generate_short_unique_txn_no($conn, $direction === 'in' ? 'PCI' : 'PCO', 'profit_cash_outs');
            $insert = mysqli_prepare($conn, "INSERT INTO profit_cash_outs (txn_no,user_id,wallet_id,direction,txn_date,amount,note,created_by) VALUES (?,?,?,?,?,?,?,?)");
            mysqli_stmt_bind_param($insert, 'siissdsi', $txn_no, $user_id, $wallet_id, $direction, $txn_date, $amount, $note, $created_by);
            if(!mysqli_stmt_execute($insert)){ throw new Exception(mysqli_stmt_error($insert)); }
            $cash_out_id = (int)mysqli_insert_id($conn);

            profit_cash_apply_wallet($conn, $user_id, $wallet_id, $direction, $amount);
            record_wallet_transaction($conn, $txn_no, $user_id, $wallet_id, profit_cash_transaction_type($direction), $cash_out_id, $amount, $note, $txn_date);
            mysqli_commit($conn);
            header('Location: index.php?success=1'); exit;
        }catch(Exception $exception){
            mysqli_rollback($conn);
            $error = $exception->getMessage();
        }
    }
}

$wallets = active_wallets_for_view_result($conn, $user_id);
$from_date = trim((string)($_GET['from_date'] ?? ''));
$to_date = trim((string)($_GET['to_date'] ?? ''));
$history_branch_id = selected_branch_id($conn, false);

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from_date)) $from_date = '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to_date)) $to_date = '';

$history_where = ["p.user_id={$user_id}"];
if ($from_date !== '') $history_where[] = "p.txn_date >= '" . mysqli_real_escape_string($conn, $from_date) . "'";
if ($to_date !== '') $history_where[] = "p.txn_date <= '" . mysqli_real_escape_string($conn, $to_date) . "'";
if ($history_branch_id > 0) $history_where[] = "w.branch_id={$history_branch_id}";

$history = mysqli_query(
    $conn,
    "SELECT p.*, w.wallet_name, COALESCE(NULLIF(b.branch_name, ''), 'Head Office') AS branch_name
     FROM profit_cash_outs p
     LEFT JOIN wallets w ON w.id=p.wallet_id AND w.user_id=p.user_id
     LEFT JOIN branches b ON b.id=w.branch_id AND b.user_id=w.user_id
     WHERE " . implode(' AND ', $history_where) . "
     ORDER BY p.txn_date DESC, p.id DESC"
);

require_once '../includes/header.php'; require_once '../includes/navbar.php'; require_once '../includes/sidebar.php';
?>
<div class="card"><div class="card-header"><h3 class="card-title"><i class="fas fa-hand-holding-usd mr-2"></i>Wallet Cash In/Out</h3></div><div class="card-body">
<?php if(isset($_GET['success'])){ ?><div class="alert alert-success">Saved, and the wallet balance is updated.</div><script>if(window.history&&window.history.replaceState){window.history.replaceState({},document.title,window.location.pathname);}</script><?php } ?>
<?php if(isset($_GET['updated'])){ ?><div class="alert alert-success">Entry updated and the wallet balance adjusted.</div><?php } ?>
<?php if(isset($_GET['deleted'])){ ?><div class="alert alert-success">Entry deleted and the wallet balance turned back.</div><?php } ?>
<?php if(isset($_GET['error'])){ ?><div class="alert alert-danger"><?= htmlspecialchars((string)$_GET['error']); ?></div><?php } ?>
<?php if($error !== ''){ ?><div class="alert alert-danger"><?=htmlspecialchars($error)?></div><?php } ?>
<div class="alert alert-info">The owner's money put into a wallet (<strong>Cash In</strong>) or taken out of it (<strong>Cash Out</strong>). Only the wallet balance changes and a transaction is kept; it is <strong>not income or expense</strong> and does not affect profit.</div>
<form method="post"><div class="row"><div class="col-md-2 form-group"><label>Type</label><select class="form-control" name="direction" id="cash-direction"><option value="out" <?= ($_POST['direction'] ?? 'out') !== 'in' ? 'selected' : ''; ?>>Cash Out</option><option value="in" <?= ($_POST['direction'] ?? '') === 'in' ? 'selected' : ''; ?>>Cash In</option></select></div><div class="col-md-4 form-group"><label>Wallet</label><select class="form-control" name="wallet_id" required><option value="">Select Wallet</option><?php while($wallet=mysqli_fetch_assoc($wallets)){ ?><option value="<?=$wallet['id']?>"><?=htmlspecialchars($wallet['wallet_name'])?> — <?=htmlspecialchars($wallet['branch_name'])?> — BDT <?=number_format((float)$wallet['balance'],2)?></option><?php } ?></select></div><div class="col-md-3 form-group"><label>Amount</label><input type="number" min="0.01" step="0.01" class="form-control" name="amount" required></div><div class="col-md-3 form-group"><label>Date</label><input type="date" class="form-control" name="txn_date" value="<?=date('Y-m-d')?>" required></div></div><div class="row"><div class="col-md-6 form-group"><label>Admin Password</label><input type="password" class="form-control" name="admin_password" autocomplete="current-password" required></div></div><div class="form-group"><label>Note</label><textarea class="form-control" name="note" rows="2" placeholder="Optional note"></textarea></div><button class="btn btn-primary" id="cash-direction-save">Save Cash Out</button></form>
</div></div>
<script>document.addEventListener('DOMContentLoaded',function(){var w=document.querySelector('select[name="wallet_id"]'),a=document.querySelector('input[name="amount"]');if(a){a.value='0';}if(w&&a){w.addEventListener('change',function(){a.value='0';});}
// The button names what is saved.
var d=document.getElementById('cash-direction'),b=document.getElementById('cash-direction-save');if(d&&b){var t=function(){b.textContent=d.value==='in'?'Save Cash In':'Save Cash Out';b.className='btn '+(d.value==='in'?'btn-success':'btn-primary');};d.addEventListener('change',t);t();}});</script>
<div class="card"><div class="card-header"><h3 class="card-title">Wallet Cash In/Out History</h3></div><div class="card-body">
<form data-table-filter method="get" class="mb-3"><div class="row align-items-end"><div class="col-md-4 form-group mb-md-0"><label>From Date</label><input type="date" class="form-control" name="from_date" value="<?= htmlspecialchars($from_date) ?>"></div><div class="col-md-4 form-group mb-md-0"><label>To Date</label><input type="date" class="form-control" name="to_date" value="<?= htmlspecialchars($to_date) ?>"></div><div class="col-md-4 form-group mb-md-0"><button class="btn btn-primary"><i class="fas fa-search"></i> Search</button></div></div></form>
<table id="example1" class="table table-bordered table-striped"><thead><tr><th>SL</th><th>Transaction No.</th><th>Date</th><th>Branch</th><th>Wallet</th><th>Type</th><th>Amount</th><th>Note</th><th width="120">Action</th></tr></thead><tbody><?php $sl = 1; while($row=mysqli_fetch_assoc($history)){ ?><tr><td><?= $sl++ ?></td><td><?=htmlspecialchars($row['txn_no'])?></td><td><?=htmlspecialchars(app_date($row['txn_date']))?></td><td><?=htmlspecialchars($row['branch_name'])?></td><td><?=htmlspecialchars($row['wallet_name'] ?: ('Missing Wallet #' . (int)$row['wallet_id']))?></td><?php $is_in = profit_cash_direction($row['direction'] ?? 'out') === 'in'; ?><td><span class="badge badge-<?= $is_in ? 'success' : 'danger'; ?>"><?= $is_in ? 'Cash In' : 'Cash Out'; ?></span></td><td class="<?= $is_in ? 'text-success' : 'text-danger'; ?>"><?= $is_in ? '+' : '−'; ?> BDT <?=number_format((float)$row['amount'],2)?></td><td><?=htmlspecialchars($row['note'] ?? '')?></td><td><a href="edit.php?id=<?= (int)$row['id']; ?>" class="btn btn-warning btn-sm" title="Edit" aria-label="Edit"><i class="fas fa-edit"></i></a> <a href="delete.php?id=<?= (int)$row['id']; ?>" class="btn btn-danger btn-sm" title="Delete" aria-label="Delete" onclick="return confirm('Delete this entry? The wallet balance is turned back.');"><i class="fas fa-trash"></i></a></td></tr><?php } ?></tbody></table></div></div>
<?php
$page_script = ($page_script ?? '') . <<<'HTML'
<script>
// Wallet box: type to find a wallet (all branches' wallets when All Branches is chosen).
$(function () {
    var box = $('select[name="wallet_id"]');
    if (box.length && $.fn.select2) box.select2({theme: 'bootstrap4', width: '100%', placeholder: 'Search wallet or branch'});
});
</script>
HTML;
require_once '../includes/footer.php';
?>
