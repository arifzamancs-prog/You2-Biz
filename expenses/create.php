<?php

error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/wallet_helper.php';
require_once '../includes/transaction_helper.php';
require_once '../includes/staff_helper.php';
require_once '../includes/expense_helper.php';
require_once '../includes/branch_context_helper.php';

$message = '';

$user_id = (int)$_SESSION['user_id'];
ensure_branch_accounting_columns($conn, $user_id);
$branch_id = selected_branch_id($conn, true);

ensure_default_cash_wallet($conn, $user_id);
ensure_staff_table($conn);
ensure_expense_support_tables($conn, $user_id);

$receiver_scope = expense_receiver_scope_sql($conn, $user_id, $branch_id);

if($_SERVER['REQUEST_METHOD'] == 'POST'){

    $wallet_id   = (int)$_POST['wallet_id'];
    $category_id = (int)$_POST['category_id'];
    $receiver    = (string)($_POST['staff_id'] ?? '');
    $receiver_type = ($receiver === 'admin' && expense_receiver_can_pick_admin()) ? 'admin' : 'staff';
    $staff_id    = $receiver_type === 'admin' ? 0 : (int)$receiver;
    $txn_date    = date('Y-m-d');
    $amount      = (float)$_POST['amount'];
    $note        = trim($_POST['note']);
    $created_by = $_SESSION['login_user_id'] ?? $_SESSION['user_id'];
    $needs_approval = is_manager_user() || ((int)$created_by !== (int)$user_id);
    $approval_status = $needs_approval ? 'pending' : 'approved';
    $approved_by = $needs_approval ? null : $created_by;
    $approved_at = $needs_approval ? null : date('Y-m-d H:i:s');

    // Wallet Balance Check

    $sql = "SELECT balance
            FROM wallets
            WHERE id=?
            AND user_id=?
            AND branch_id=?";

    $stmt = mysqli_prepare($conn,$sql);

    mysqli_stmt_bind_param(
        $stmt,
        "iii",
        $wallet_id,
        $user_id,
        $branch_id
    );

    mysqli_stmt_execute($stmt);

    $result = mysqli_stmt_get_result($stmt);

    $wallet = mysqli_fetch_assoc($result);

    $receiver_allowed = $receiver_type === 'admin';
    if (!$receiver_allowed) {
        $receiver_stmt = mysqli_prepare($conn, "SELECT s.id FROM staff s WHERE {$receiver_scope} AND s.id=? LIMIT 1");
        mysqli_stmt_bind_param($receiver_stmt, 'i', $staff_id);
        mysqli_stmt_execute($receiver_stmt);
        $receiver_allowed = mysqli_num_rows(mysqli_stmt_get_result($receiver_stmt)) > 0;
        mysqli_stmt_close($receiver_stmt);
    }

    if (!$receiver_allowed) {
        $message = 'Select an available receiver assigned to this branch.';
    }elseif(!$wallet){

        $message = "Wallet Not Found";

    }else{

        $current_balance = (float)$wallet['balance'];

        if($approval_status === 'approved' && $amount > $current_balance){

            $message = "Insufficient Balance";

        }else{

            $txn_no = generate_short_unique_txn_no($conn, 'TXN', 'expenses');

            mysqli_begin_transaction($conn);

            try{

                // Expense Insert

                $sql = "INSERT INTO expenses
                (
                    txn_no,
                    user_id,
                    branch_id,
                    wallet_id,
                    category_id,
                    staff_id,
                    receiver_type,
                    txn_date,
                    amount,
                    note,
                    approval_status,
                    created_by,
                    approved_by,
                    approved_at
                )
                VALUES
                (
                    ?,?,?,?,?,?,?,?,?,?,?,?,?,?
                )";

                $stmt = mysqli_prepare($conn,$sql);

                mysqli_stmt_bind_param(
                    $stmt,
                    "siiiiissdssiis",
                    $txn_no,
                    $user_id,
                    $branch_id,
                    $wallet_id,
                    $category_id,
                    $staff_id,
                    $receiver_type,
                    $txn_date,
                    $amount,
                    $note,
                    $approval_status,
                    $created_by,
                    $approved_by,
                    $approved_at
                );

                mysqli_stmt_execute($stmt);

                $expense_id = mysqli_insert_id($conn);

                if($approval_status === 'approved'){

                // Wallet Minus

                debit_wallet(
                    $conn,
                    $wallet_id,
                    $user_id,
                    $amount
                );

                // Transaction History

                $sql = "INSERT INTO transactions
                (
                    txn_no,
                    user_id,
                    branch_id,
                    wallet_id,
                    transaction_type,
                    reference_id,
                    amount,
                    note,
                    txn_date
                )
                VALUES
                (
                    ?,?,?,?,?,?,?,?,?
                )";

                $stmt = mysqli_prepare($conn,$sql);

                $type = 'expense';

                mysqli_stmt_bind_param(
                    $stmt,
                    "siiisidss",
                    $txn_no,
                    $user_id,
                    $branch_id,
                    $wallet_id,
                    $type,
                    $expense_id,
                    $amount,
                    $note,
                    $txn_date
                );

                mysqli_stmt_execute($stmt);

                }

                mysqli_commit($conn);

                header("Location:index.php");
                exit;

            }catch(Exception $e){

                mysqli_rollback($conn);

                $message = $e->getMessage();
            }
        }
    }
}

// Wallet List

$wallets = active_wallets_result($conn, $user_id);

// Category List

$categories = mysqli_query(
    $conn,
    "SELECT id,category_name
     FROM categories
     WHERE user_id = $user_id
     AND status='active'
     AND COALESCE(is_hidden, 0)=0
     ORDER BY category_name ASC"
);

$staffs = mysqli_query(
    $conn,
    "SELECT s.id, s.name, s.staff_code
     FROM staff s
     WHERE {$receiver_scope}
     ORDER BY s.name ASC"
);

// ?modal=1: only the form, for the Add Expense popup on the Expense List (assets/js/modal_create.js).
$modal_form = isset($_GET['modal']);
if (!$modal_form) {
    require_once '../includes/header.php';
    require_once '../includes/navbar.php';
    require_once '../includes/sidebar.php';
}

?>

<style>
    /* Compact form like Create Staff: fits on one screen without scrolling. */
    .expense-form .form-group{margin-bottom:.6rem}
    .expense-form label{margin-bottom:.2rem}
</style>
<div class="card">
    <div class="card-header py-2"><h3 class="card-title">Expense Entry</h3></div>
    <div class="card-body py-3">
        <?php if($message){ ?><div class="alert alert-danger py-2"><?= htmlspecialchars($message); ?></div><?php } ?>
        <form method="post" class="expense-form">
            <div class="row">
                <div class="col-md-4">
                    <div class="form-group">
                        <label>Wallet <span class="text-danger">*</span></label>
                        <select id="wallet_id" name="wallet_id" class="form-control" required>
                            <option value="">Select Wallet</option>
                            <?php while($wallet = mysqli_fetch_assoc($wallets)){ ?>
                                <option value="<?= $wallet['id']; ?>" data-balance="<?= number_format((float)$wallet['balance'], 2, '.', ''); ?>" <?= (string)($_POST['wallet_id'] ?? '') === (string)$wallet['id'] ? 'selected' : ''; ?>><?= htmlspecialchars($wallet['wallet_name']); ?></option>
                            <?php } ?>
                        </select>
                        <div id="wallet_balance_group" style="display:none;"><small id="wallet_balance" class="d-block mt-1 font-weight-bold text-muted">BDT 0.00</small></div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="form-group">
                        <label>Category <span class="text-danger">*</span></label>
                        <select name="category_id" class="form-control" required>
                            <option value="">Select Category</option>
                            <?php while($category = mysqli_fetch_assoc($categories)){ ?>
                                <option value="<?= $category['id']; ?>" <?= (string)($_POST['category_id'] ?? '') === (string)$category['id'] ? 'selected' : ''; ?>><?= htmlspecialchars($category['category_name']); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="form-group">
                        <label>Receiver</label>
                        <select name="staff_id" class="form-control">
                            <option value="">Select Staff</option>
                            <?php if(expense_receiver_can_pick_admin()){ ?>
                                <option value="admin" <?= (($_POST['staff_id'] ?? '') === 'admin') ? 'selected' : ''; ?>>Admin</option>
                            <?php } ?>
                            <?php while($staff = mysqli_fetch_assoc($staffs)){ ?>
                                <option value="<?= (int)$staff['id']; ?>" <?= (string)($_POST['staff_id'] ?? '') === (string)$staff['id'] ? 'selected' : ''; ?>><?= htmlspecialchars($staff['name']); ?><?= !empty($staff['staff_code']) ? ' (' . htmlspecialchars($staff['staff_code']) . ')' : ''; ?></option>
                            <?php } ?>
                        </select>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="form-group">
                        <label>Amount (BDT) <span class="text-danger">*</span></label>
                        <input type="number" step="0.01" min="0.01" name="amount" class="form-control" value="<?= htmlspecialchars($_POST['amount'] ?? ''); ?>" required>
                    </div>
                </div>
                <div class="col-md-8">
                    <div class="form-group">
                        <label>Note</label>
                        <textarea name="note" class="form-control" rows="2" maxlength="500"><?= htmlspecialchars($_POST['note'] ?? ''); ?></textarea>
                    </div>
                </div>
            </div>
            <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save Expense</button>
            <a href="index.php" class="btn btn-secondary">Back</a>
        </form>
    </div>
</div>

<?php
$expense_form_script = '
<script>
$(function(){
    function updateWalletBalance(){
        var selected = $("#wallet_id option:selected");
        var walletId = selected.val();
        var balance = parseFloat(selected.data("balance")) || 0;

        if(walletId){
            $("#wallet_balance")
                .text("Present Balance: BDT " + balance.toFixed(2));
            $("#wallet_balance_group").show();
        }else{
            $("#wallet_balance")
                .text("BDT 0.00");
            $("#wallet_balance_group").hide();
        }
    }

    $("#wallet_id").on("change", updateWalletBalance);
    updateWalletBalance();
});
</script>
';
if ($modal_form) {
    echo $expense_form_script; // the popup runs it when the form is shown
} else {
    $page_script = $expense_form_script;
    require_once '../includes/footer.php';
}
?>
