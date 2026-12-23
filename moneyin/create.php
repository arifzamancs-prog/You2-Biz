<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/wallet_helper.php';
require_once '../includes/transaction_helper.php';
require_once '../includes/branch_context_helper.php';

$message = '';

// Balance Sheet companies: each Money In is Capital (owner money) or Other Income.
require_once '../includes/balance_sheet_helper.php';
$money_type_enabled = balance_sheet_enabled($conn, (int)$_SESSION['user_id']);
if($money_type_enabled) balance_sheet_schema($conn);

// Money In is split into two pages: Capital (owner investment) and Other Income.
$page_money_type = $money_type_enabled && array_key_exists((string)($_GET['type'] ?? ''), balance_sheet_money_types()) ? (string)$_GET['type'] : '';
$page_money_title = $page_money_type === 'other_income' ? 'Other Income' : ($page_money_type === 'capital' ? 'Capital (Owner Investment)' : 'Money In');
$page_money_query = $page_money_type !== '' ? '?type=' . $page_money_type : '';
$selected_money_type = (string)($_POST['money_type'] ?? ($page_money_type !== '' ? $page_money_type : 'capital'));
if($page_money_type !== '') $selected_money_type = $page_money_type;

$user_id = $_SESSION['user_id'];
ensure_branch_accounting_columns($conn, $user_id);
$branch_id = selected_branch_id($conn, true);

if($_SERVER['REQUEST_METHOD'] == 'POST'){

    $wallet_id = (int)$_POST['wallet_id'];
    $txn_date  = date('Y-m-d');
    $amount    = (float)$_POST['amount'];
    $reference = '';
    $note      = trim($_POST['note'] ?? '') ?: 'General';
    $created_by = $_SESSION['login_user_id'] ?? $_SESSION['user_id'];
    $approval_status = 'approved';
    $approved_by = (int)$created_by;
    $approved_at = date('Y-m-d H:i:s');

    $txn_no = generate_short_unique_txn_no($conn, 'TXN', 'money_ins');

    mysqli_begin_transaction($conn);

    try{

        // Money In Insert

        $sql = "INSERT INTO money_ins
        (
            txn_no,
            user_id,
            branch_id,
            wallet_id,
            txn_date,
            amount,
            reference,
            note,
            approval_status,
            created_by,
            approved_by,
            approved_at
        )
        VALUES
        (
            ?,?,?,?,?,?,?,?,?,?,?,?
        )";

        $stmt = mysqli_prepare($conn,$sql);

        mysqli_stmt_bind_param(
            $stmt,
            "siiisdsssiis",
            $txn_no,
            $user_id,
            $branch_id,
            $wallet_id,
            $txn_date,
            $amount,
            $reference,
            $note,
            $approval_status,
            $created_by,
            $approved_by,
            $approved_at
        );

        mysqli_stmt_execute($stmt);

        $money_in_id = mysqli_insert_id($conn);

        if($money_type_enabled){
            $money_type = array_key_exists($selected_money_type, balance_sheet_money_types()) ? $selected_money_type : 'capital';
            mysqli_query($conn, "UPDATE money_ins SET money_type='" . mysqli_real_escape_string($conn, $money_type) . "' WHERE id=" . (int)$money_in_id);
        }

        if($approval_status === 'approved'){

        // Wallet Balance Update

        $sql = "UPDATE wallets
                SET balance = balance + ?
                WHERE id=?
                AND user_id=?";

        $stmt = mysqli_prepare($conn,$sql);

        mysqli_stmt_bind_param(
            $stmt,
            "dii",
            $amount,
            $wallet_id,
            $user_id
        );

        mysqli_stmt_execute($stmt);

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

        $type = 'money_in';

        mysqli_stmt_bind_param(
            $stmt,
            "siiisidss",
            $txn_no,
            $user_id,
            $branch_id,
            $wallet_id,
            $type,
            $money_in_id,
            $amount,
            $note,
            $txn_date
        );

        mysqli_stmt_execute($stmt);

        }

        mysqli_commit($conn);

        header("Location:index.php" . $page_money_query);
        exit;

    }catch(Exception $e){

        mysqli_rollback($conn);

        $message = $e->getMessage();
    }
}

/* Active Wallet List */

$wallets = active_wallets_result($conn, $user_id);

// ?modal=1: only the form, for the popup on the list page (assets/js/modal_create.js).
if (!isset($_GET['modal'])) require_once '../includes/header.php';
if (!isset($_GET['modal'])) require_once '../includes/navbar.php';
if (!isset($_GET['modal'])) require_once '../includes/sidebar.php';

?>

<div class="card">

    <div class="card-header">

        <h3 class="card-title">
            <?= htmlspecialchars($page_money_title); ?> Entry
        </h3>

    </div>

    <div class="card-body">

        <?php if($message){ ?>

            <div class="alert alert-danger">
                <?= htmlspecialchars($message); ?>
            </div>

        <?php } ?>

        <form method="post">

            <div class="form-group">

                <label>Wallet</label>

                <select
                    name="wallet_id"
                    class="form-control"
                    required>

                    <option value="">
                        Select Wallet
                    </option>

                    <?php while($wallet = mysqli_fetch_assoc($wallets)){ ?>

                        <option value="<?= $wallet['id']; ?>">

                            <?= htmlspecialchars($wallet['wallet_name']); ?>

                        </option>

                    <?php } ?>

                </select>

            </div>

            <?php if($money_type_enabled && $page_money_type !== ''){ ?>
                <input type="hidden" name="money_type" value="<?= htmlspecialchars($page_money_type); ?>">
                <p class="text-muted small"><?= $page_money_type === 'capital' ? 'Money the owner puts into the business.' : 'Any other earning of the business (counts as profit). A loan is entered from Balance Sheet &gt; Loans.'; ?></p>
            <?php } elseif($money_type_enabled){ ?>
            <div class="form-group">
                <label>Money In Type</label>
                <select name="money_type" class="form-control" required>
                    <?php foreach(balance_sheet_money_types() as $type_key => $type_label){ ?>
                        <option value="<?= $type_key; ?>" <?= $type_key === $selected_money_type ? 'selected' : ''; ?>><?= htmlspecialchars($type_label); ?></option>
                    <?php } ?>
                </select>
                <small class="text-muted">Capital: money the owner puts into the business. Other Income: any other earning (counts as profit). A loan is entered from Balance Sheet &gt; Loans.</small>
            </div>
            <?php } ?>

            <div class="form-group">

                <label>Amount (BDT)</label>

                <input
                    type="number"
                    step="0.01"
                    min="0.01"
                    name="amount"
                    class="form-control"
                    required>

            </div>

            <div class="form-group">

                <label>Note</label>

                <textarea
                    name="note"
                    class="form-control"
                    rows="4"
                    maxlength="500"></textarea>

            </div>

            <button
                type="submit"
                class="btn btn-primary">

                <i class="fas fa-save"></i>
                Save <?= htmlspecialchars($page_money_type === 'other_income' ? 'Other Income' : ($page_money_type === 'capital' ? 'Capital' : 'Money In')); ?>

            </button>

            <a href="index.php<?= $page_money_query; ?>"
               class="btn btn-secondary">

                Back

            </a>

        </form>

    </div>

</div>

<?php
if (!isset($_GET['modal'])) { require_once '../includes/footer.php'; } elseif (!empty($page_script)) { echo $page_script; }
?>
