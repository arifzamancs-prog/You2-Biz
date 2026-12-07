<?php

require_once __DIR__ . '/branch_context_helper.php';
require_once __DIR__ . '/cheque_helper.php';

function generate_short_unique_txn_no($conn, $prefix, $source_table = '', $source_column = 'txn_no')
{
    $prefix = preg_replace('/[^A-Z0-9-]/i', '', (string)$prefix);
    $source_table = preg_replace('/[^A-Z0-9_]/i', '', (string)$source_table);
    $source_column = preg_replace('/[^A-Z0-9_]/i', '', (string)$source_column);

    for($attempt = 0; $attempt < 10; $attempt++){
        $txn_no = strtoupper($prefix) . '-' . date('ymdHis') . random_int(10, 99);
        $transaction_count = 0;
        $source_count = 0;

        $stmt = mysqli_prepare(
            $conn,
            "SELECT COUNT(*) AS total
             FROM transactions
             WHERE txn_no=?"
        );

        if($stmt){
            mysqli_stmt_bind_param($stmt, "s", $txn_no);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            $row = $result ? mysqli_fetch_assoc($result) : null;
            $transaction_count = (int)($row['total'] ?? 0);
        }

        if($source_table !== '' && $source_column !== ''){
            $stmt = mysqli_prepare(
                $conn,
                "SELECT COUNT(*) AS total
                 FROM `{$source_table}`
                 WHERE `{$source_column}`=?"
            );

            if($stmt){
                mysqli_stmt_bind_param($stmt, "s", $txn_no);
                mysqli_stmt_execute($stmt);
                $result = mysqli_stmt_get_result($stmt);
                $row = $result ? mysqli_fetch_assoc($result) : null;
                $source_count = (int)($row['total'] ?? 0);
            }
        }

        if($transaction_count === 0 && $source_count === 0){
            return $txn_no;
        }
    }

    return strtoupper($prefix) . '-' . date('ymdHis') . random_int(100, 999);
}

function record_wallet_transaction(
    $conn,
    $txn_no,
    $user_id,
    $wallet_id,
    $transaction_type,
    $reference_id,
    $amount,
    $note,
    $txn_date,
    $source_branch_id = 0
){
    ensure_branch_accounting_columns($conn, (int)$user_id);
    $branch_id = (int)$source_branch_id > 0 ? (int)$source_branch_id : (int)($GLOBALS['stock_wallet_branch_id'] ?? selected_branch_id($conn, true));
    if (!empty($GLOBALS['stock_request_active'])) stock_require_wallet($conn, (int)$wallet_id, (int)$user_id, $branch_id);
    if($transaction_type === 'staff_payment'){
        $transaction_type = 'expense';
    }

    $base_txn_no = (string)$txn_no;

    for($attempt = 0; $attempt < 5; $attempt++){
        $txn_no = $attempt === 0
            ? $base_txn_no
            : $base_txn_no . '-' . random_int(1000, 9999);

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

        if(!$stmt){
            throw new Exception(mysqli_error($conn));
        }

        mysqli_stmt_bind_param(
            $stmt,
            "siiisidss",
            $txn_no,
            $user_id,
            $branch_id,
            $wallet_id,
            $transaction_type,
            $reference_id,
            $amount,
            $note,
            $txn_date
        );

        try {
            if(mysqli_stmt_execute($stmt)){
                // Money received into the Cheque Payment wallet: keep the cheque (number, date, bank).
                cheque_after_transaction($conn, (int)mysqli_insert_id($conn), $txn_no, (int)$user_id, $branch_id, (int)$wallet_id, $transaction_type, (int)$reference_id, (float)$amount);
                return;
            }

            $error_no = mysqli_stmt_errno($stmt);
            $error = mysqli_stmt_error($stmt);
        } catch (mysqli_sql_exception $exception) {
            $error_no = (int)$exception->getCode();
            $error = $exception->getMessage();
        }

        if(
            $transaction_type === 'staff_payment' &&
            ($error_no === 1265 || stripos($error, 'transaction_type') !== false)
        ){
            $transaction_type = 'expense';
            continue;
        }

        if($error_no !== 1062){
            throw new Exception($error);
        }

    }

    throw new Exception('Duplicate transaction number. Please try again.');
}
