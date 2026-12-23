<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/branch_context_helper.php';

$user_id = $_SESSION['user_id'];
ensure_branch_accounting_columns($conn, $user_id);
$branch_scope = branch_scope_sql($conn, 'm');

$sql = "SELECT
            m.*,
            w.wallet_name
        FROM money_ins m
        LEFT JOIN wallets w
        ON w.id = m.wallet_id
        AND w.user_id = m.user_id
        WHERE m.user_id=?
        {$branch_scope}
        ORDER BY m.id DESC";

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param(
    $stmt,
    "i",
    $user_id
);

mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);

// Balance Sheet companies: each Money In is Capital (owner money) or Other Income.
require_once '../includes/balance_sheet_helper.php';
$money_type_enabled = balance_sheet_enabled($conn, (int)$_SESSION['user_id']);
if($money_type_enabled) balance_sheet_schema($conn);

// Money In is split into two pages: Capital (owner investment) and Other Income.
$page_money_type = $money_type_enabled && array_key_exists((string)($_GET['type'] ?? ''), balance_sheet_money_types()) ? (string)$_GET['type'] : '';
$page_money_title = $page_money_type === 'other_income' ? 'Other Income' : ($page_money_type === 'capital' ? 'Capital (Owner Investment)' : 'Money In');
$page_money_query = $page_money_type !== '' ? '?type=' . $page_money_type : '';
if($page_money_type !== ''){
    // Same list, only the entries of this page's kind.
    $type_stmt = mysqli_prepare($conn, str_replace('ORDER BY m.id DESC', "AND COALESCE(m.money_type,'capital')=? ORDER BY m.id DESC", $sql));
    mysqli_stmt_bind_param($type_stmt, "is", $user_id, $page_money_type);
    mysqli_stmt_execute($type_stmt);
    $result = mysqli_stmt_get_result($type_stmt);
}

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

?>

<div class="card">

    <div class="card-header">

        <h3 class="card-title">
            <?= htmlspecialchars($page_money_title); ?> List
        </h3>

        <div class="card-tools">

            <a href="create.php<?= $page_money_query; ?>" data-modal-title="Add <?= htmlspecialchars($page_money_type === 'other_income' ? 'Other Income' : ($page_money_type === 'capital' ? 'Capital' : 'Money In')); ?>"
               class="btn btn-primary btn-sm">

                <i class="fas fa-plus"></i>
                Add <?= htmlspecialchars($page_money_type === 'other_income' ? 'Other Income' : ($page_money_type === 'capital' ? 'Capital' : 'Money In')); ?>

            </a>

        </div>

    </div>

    <div class="card-body">

        <table
            id="example1"
            class="table table-bordered table-striped">

            <thead>

            <tr>
                <th>Date</th>
                <th>Wallet</th>
                <th>Amount</th>
                <?php if($money_type_enabled){ ?><th>Type</th><?php } ?>
                <th>Status</th>
                <th>Note</th>
                <?php if(manager_can_modify()){ ?>
                    <th>Action</th>
                <?php } ?>
            </tr>

            </thead>

            <tbody>

            <?php while($row=mysqli_fetch_assoc($result)){ ?>

            <tr>

                <td>
                    <?= htmlspecialchars(app_date($row['txn_date'])); ?>
                </td>

                <td>
                    <?= htmlspecialchars($row['wallet_name'] ?: ('Missing Wallet #' . (int)$row['wallet_id'])); ?>
                </td>

                <td>
                    BDT <?= number_format($row['amount'],2); ?>
                </td>

                <?php if($money_type_enabled){ ?>
                <td>
                    <?php $row_type = (string)($row['money_type'] ?? 'capital'); ?>
                    <span class="badge <?= $row_type === 'other_income' ? 'badge-info' : 'badge-primary'; ?>"><?= $row_type === 'other_income' ? 'Other Income' : 'Capital'; ?></span>
                </td>
                <?php } ?>

                <td>
                    <?php if(($row['approval_status'] ?? 'pending') === 'pending' || empty($row['approval_status'])){ ?>
                        <span class="badge badge-warning">Pending</span>
                    <?php }elseif(($row['approval_status'] ?? 'approved') === 'rejected'){ ?>
                        <span class="badge badge-danger">Rejected</span>
                    <?php }else{ ?>
                        <span class="badge badge-success">Approved</span>
                    <?php } ?>
                </td>

                <td>
                    <?= htmlspecialchars($row['note']); ?>
                </td>

                    <?php if(manager_can_modify()){ ?>
                <td>
                        <a href="edit.php?id=<?= (int)$row['id']; ?>" class="btn btn-warning btn-sm" title="Edit Money In" data-modal-title="Edit Money In" aria-label="Edit Money In">
                            <i class="fas fa-edit"></i>
                        </a>
                        <a href="delete.php?id=<?= (int)$row['id']; ?>"
                           class="btn btn-danger btn-sm" title="Delete Money In" aria-label="Delete Money In"
                           onclick="return confirm('Delete this money in entry?')">
                            <i class="fas fa-trash"></i>
                        </a>
                </td>
                    <?php } ?>

            </tr>

            <?php } ?>

            </tbody>

        </table>

    </div>

</div>

<?php // Add / Edit open in a popup (AJAX); the list reloads after a save. ?>
<script src="<?= htmlspecialchars(app_path('assets/js/modal_create.js') . '?v=' . @filemtime(dirname(__DIR__) . '/assets/js/modal_create.js')); ?>"></script>
<?php
require_once '../includes/footer.php';
?>
