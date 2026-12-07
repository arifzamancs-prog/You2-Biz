<?php

require_once __DIR__ . '/branch_context_helper.php';
require_once __DIR__ . '/cheque_helper.php';

// SQL that leaves out the Cheque Payment wallet unless the page receives money
// ($GLOBALS['wallet_list_include_cheque'] = true; see cheque_helper.php).
function wallet_list_cheque_sql($alias = 'w')
{
    return !empty($GLOBALS['wallet_list_include_cheque']) ? '' : " AND {$alias}.is_system<>" . CHEQUE_WALLET_FLAG;
}

function ensure_default_cash_wallet($conn, $user_id)
{
    $user_id = (int)$user_id;
    ensure_branch_accounting_columns($conn, $user_id);
    $branch_id = (int)($GLOBALS['stock_wallet_branch_id'] ?? selected_branch_id($conn, true));

    /* Rename legacy system wallets without changing their transaction links. */
    $rename_sql = "UPDATE wallets
                   SET wallet_name='Cash'
                   WHERE user_id=?
                   AND branch_id=?
                   AND wallet_name='Cash Box'
                   AND is_system=1";
    $rename_stmt = mysqli_prepare($conn, $rename_sql);
    mysqli_stmt_bind_param($rename_stmt, "ii", $user_id, $branch_id);
    mysqli_stmt_execute($rename_stmt);

    $sql = "SELECT id, is_system, status
            FROM wallets
            WHERE user_id=?
            AND branch_id=?
            AND wallet_name='Cash'
            ORDER BY is_system DESC, id ASC
            LIMIT 1";

    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($stmt, "ii", $user_id, $branch_id);
    mysqli_stmt_execute($stmt);

    $result = mysqli_stmt_get_result($stmt);
    $wallet = mysqli_fetch_assoc($result);

    if($wallet){
        // The branch also has its Cheque Payment wallet (see cheque_helper.php).
        ensure_cheque_tables($conn);
        ensure_cheque_wallet($conn, $user_id, $branch_id);

        if((int)$wallet['is_system'] !== 1 || $wallet['status'] !== 'active'){
            $update_sql = "UPDATE wallets
                           SET is_system=1,
                               status='active',
                               description='System Default Cash Wallet'
                           WHERE id=?";

            $update_stmt = mysqli_prepare($conn, $update_sql);
            mysqli_stmt_bind_param($update_stmt, "i", $wallet['id']);
            mysqli_stmt_execute($update_stmt);
        }

        return (int)$wallet['id'];
    }

    $insert_sql = "INSERT INTO wallets
                   (
                       user_id,
                       branch_id,
                       wallet_name,
                       description,
                       balance,
                       status,
                       is_system
                   )
                   VALUES
                   (
                       ?,?,
                       'Cash',
                       'System Default Cash Wallet',
                       0,
                       'active',
                       1
                   )";

    $insert_stmt = mysqli_prepare($conn, $insert_sql);
    mysqli_stmt_bind_param($insert_stmt, "ii", $user_id, $branch_id);
    mysqli_stmt_execute($insert_stmt);
    $cash_wallet_id = (int)mysqli_insert_id($conn);

    ensure_cheque_tables($conn);
    ensure_cheque_wallet($conn, $user_id, $branch_id);

    return $cash_wallet_id;
}

function active_wallets_result($conn, $user_id)
{
    $user_id = (int)$user_id;
    $branch_id = (int)($GLOBALS['stock_wallet_branch_id'] ?? selected_branch_id($conn, true));

    ensure_default_cash_wallet($conn, $user_id);

    return mysqli_query(
        $conn,
        "SELECT
            w.id,
            w.wallet_name,
            w.balance,
            w.is_system,
            COALESCE(NULLIF(b.branch_name, ''), 'Head Office') AS branch_name
         FROM wallets w
         LEFT JOIN branches b ON b.id=w.branch_id AND b.user_id=w.user_id
         WHERE w.user_id={$user_id}
         " . ($branch_id > 0 ? "AND w.branch_id={$branch_id}" : '') . "
         AND w.status='active'" . wallet_list_cheque_sql('w') . "
         ORDER BY (w.is_system=1) DESC,
                  w.is_system DESC,
                  w.wallet_name ASC"
    );
}

// Wallets of the branch chosen at the top; "All Branches" lists every branch's wallets
// (grouped by branch). $include_wallet_id keeps an already chosen wallet in the list.
function active_wallets_for_view_result($conn, $user_id, $include_wallet_id = 0)
{
    $user_id = (int)$user_id;
    $include_wallet_id = (int)$include_wallet_id;
    $branch_id = function_exists('selected_branch_id') ? (int)selected_branch_id($conn, false) : 0;
    ensure_default_cash_wallet($conn, $user_id);
    $scope = $branch_id > 0
        ? " AND (w.branch_id={$branch_id}" . ($include_wallet_id > 0 ? " OR w.id={$include_wallet_id}" : '') . ")"
        : '';
    return mysqli_query(
        $conn,
        "SELECT w.id, w.wallet_name, w.balance, w.is_system, w.branch_id,
                COALESCE(NULLIF(b.branch_name, ''), 'Head Office') AS branch_name
         FROM wallets w
         LEFT JOIN branches b ON b.id=w.branch_id AND b.user_id=w.user_id
         WHERE w.user_id={$user_id}{$scope}" . wallet_list_cheque_sql('w') . "
         AND (b.id IS NOT NULL OR w.branch_id=0" . ($include_wallet_id > 0 ? " OR w.id={$include_wallet_id}" : '') . ")
         AND (w.status='active'" . ($include_wallet_id > 0 ? " OR w.id={$include_wallet_id}" : '') . ")
         ORDER BY COALESCE(b.is_head_office, 1) DESC, branch_name ASC, (w.is_system=1) DESC, w.is_system DESC, w.wallet_name ASC"
    );
}

function debit_wallet($conn, $wallet_id, $user_id, $amount)
{
    if (!empty($GLOBALS['stock_request_active']) && $amount > 0) stock_require_wallet($conn, $wallet_id, $user_id, stock_customer_branch($conn));
    if($amount <= 0){
        return;
    }

    $sql = "UPDATE wallets
            SET balance = balance - ?
            WHERE id=?
            AND user_id=?
            AND balance >= ?";

    $stmt = mysqli_prepare($conn,$sql);

    mysqli_stmt_bind_param(
        $stmt,
        "diid",
        $amount,
        $wallet_id,
        $user_id,
        $amount
    );

    if(!mysqli_stmt_execute($stmt)){
        throw new Exception(mysqli_stmt_error($stmt));
    }

    if(mysqli_stmt_affected_rows($stmt) <= 0){
        throw new Exception("Insufficient Wallet Balance");
    }
}

function credit_wallet($conn, $wallet_id, $user_id, $amount)
{
    if (!empty($GLOBALS['stock_request_active']) && $amount > 0) stock_require_wallet($conn, $wallet_id, $user_id, stock_customer_branch($conn));
    if($amount <= 0){
        return;
    }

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

    if(!mysqli_stmt_execute($stmt)){
        throw new Exception(mysqli_stmt_error($stmt));
    }

    if(mysqli_stmt_affected_rows($stmt) <= 0){
        throw new Exception("Wallet Not Found");
    }
}
