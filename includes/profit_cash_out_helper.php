<?php

function ensure_profit_cash_out_table($conn)
{
    // Creating the ledger table is required to render the page.  Do not alter
    // the shared transactions table during a normal page view: old live
    // databases can reject that migration and make the entire page fail.
    mysqli_query(
        $conn,
        "CREATE TABLE IF NOT EXISTS profit_cash_outs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            txn_no VARCHAR(100) NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            wallet_id BIGINT UNSIGNED NOT NULL,
            txn_date DATE NOT NULL,
            amount DOUBLE NOT NULL DEFAULT 0,
            note VARCHAR(500) NULL,
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_profit_cash_out_txn (txn_no),
            INDEX idx_profit_cash_out_user_date (user_id, txn_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
}

function ensure_profit_cash_out_transaction_type($conn)
{
    $transaction_type = mysqli_query($conn, "SHOW COLUMNS FROM transactions LIKE 'transaction_type'");
    $transaction_type_row = $transaction_type ? mysqli_fetch_assoc($transaction_type) : null;
    if($transaction_type_row && stripos((string)($transaction_type_row['Type'] ?? ''), 'enum(') === 0){
        // Preserve all existing transaction values on live databases; the
        // previous narrow ENUM caused data-truncation during ALTER TABLE.
        mysqli_query($conn, "ALTER TABLE transactions MODIFY transaction_type VARCHAR(50) NOT NULL");
    }
}

/*
 * Wallet Cash In/Out: the owner puts money into a wallet (in) or takes it out (out). Only the
 * wallet balance changes; it is never income, expense or profit. Each entry keeps its own
 * wallet transaction (profit_cash_in / profit_cash_out). Older entries are all "out".
 */
function ensure_profit_cash_direction_column($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    ensure_profit_cash_out_table($conn);
    $column = mysqli_query($conn, "SHOW COLUMNS FROM profit_cash_outs LIKE 'direction'");
    if ($column && mysqli_num_rows($column) === 0) {
        mysqli_query($conn, "ALTER TABLE profit_cash_outs ADD COLUMN direction VARCHAR(3) NOT NULL DEFAULT 'out' AFTER wallet_id");
    }
}

function profit_cash_direction($value)
{
    return $value === 'in' ? 'in' : 'out';
}

function profit_cash_transaction_type($direction)
{
    return profit_cash_direction($direction) === 'in' ? 'profit_cash_in' : 'profit_cash_out';
}

function profit_cash_direction_label($direction)
{
    return profit_cash_direction($direction) === 'in' ? 'Cash In' : 'Cash Out';
}

// Puts an entry's money into its wallet ($apply) or takes it back out (!$apply).
function profit_cash_apply_wallet($conn, $user_id, $wallet_id, $direction, $amount, $apply = true)
{
    $adds = (profit_cash_direction($direction) === 'in') === (bool)$apply;
    if ($adds) {
        credit_wallet($conn, (int)$wallet_id, (int)$user_id, (float)$amount);
        return;
    }
    $balance = mysqli_fetch_row(mysqli_query($conn, 'SELECT balance FROM wallets WHERE id=' . (int)$wallet_id . ' AND user_id=' . (int)$user_id . ' FOR UPDATE'));
    if (!$balance || (float)$balance[0] + 0.004 < (float)$amount) {
        throw new Exception('Not enough balance in the wallet for this.');
    }
    debit_wallet($conn, (int)$wallet_id, (int)$user_id, (float)$amount);
}
