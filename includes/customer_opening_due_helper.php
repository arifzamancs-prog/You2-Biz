<?php

require_once __DIR__ . '/schema_cache_helper.php';

function ensure_customer_opening_due_tables($conn)
{
    if(!schema_once('ensure_customer_opening_due_tables')) return;
    static $ensured = false;

    if($ensured){
        return;
    }

    mysqli_query(
        $conn,
        "CREATE TABLE IF NOT EXISTS customer_opening_dues (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            customer_id INT NOT NULL,
            due_no VARCHAR(50) NOT NULL,
            entry_date DATE NOT NULL,
            amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            paid_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            due_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            status VARCHAR(20) NOT NULL DEFAULT 'due',
            notes TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_user_due_no (user_id, due_no),
            KEY idx_user_customer_due (user_id, customer_id, due_amount),
            KEY idx_user_entry_date (user_id, entry_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    $column_result = mysqli_query(
        $conn,
        "SHOW COLUMNS FROM customer_payments LIKE 'opening_due_id'"
    );

    if($column_result && mysqli_num_rows($column_result) === 0){
        mysqli_query(
            $conn,
            "ALTER TABLE customer_payments
             ADD COLUMN opening_due_id INT NULL AFTER invoice_id"
        );
    }

    // One due collection can pay several entries; receipt_no groups them for the money receipt.
    $column_result = mysqli_query(
        $conn,
        "SHOW COLUMNS FROM customer_payments LIKE 'receipt_no'"
    );

    if($column_result && mysqli_num_rows($column_result) === 0){
        mysqli_query(
            $conn,
            "ALTER TABLE customer_payments
             ADD COLUMN receipt_no VARCHAR(50) NULL,
             ADD KEY idx_user_receipt_no (user_id, receipt_no)"
        );
    }

    $ensured = true;
}

function generate_customer_opening_due_no($conn)
{
    ensure_customer_opening_due_tables($conn);

    for($attempt = 0; $attempt < 10; $attempt++){
        $due_no = 'OD-' . date('ymdHis') . random_int(10, 99);

        $stmt = mysqli_prepare(
            $conn,
            "SELECT COUNT(*) AS total_count
             FROM customer_opening_dues
             WHERE user_id=?
             AND due_no=?"
        );

        if(!$stmt){
            return $due_no;
        }

        $user_id = (int)($_SESSION['user_id'] ?? 0);
        mysqli_stmt_bind_param($stmt, "is", $user_id, $due_no);
        mysqli_stmt_execute($stmt);
        $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

        if((int)($row['total_count'] ?? 0) === 0){
            return $due_no;
        }
    }

    return 'OD-' . date('ymdHis') . random_int(100, 999);
}


// Customer Previous Due / Advance list → Del (user, 2027-01-02). Why an entry cannot be deleted
// ('' = it can): one made from a Debit/Credit Voucher is deleted there; a paid one (part or all),
// or one a payment / return points at, keeps its payments (delete them first).
function customer_opening_due_delete_block($conn, $user_id, array $entry)
{
    $user_id = (int)$user_id;
    $id = (int)$entry['id'];
    $dc = mysqli_query($conn, "SHOW TABLES LIKE 'dc_vouchers'");
    if ($dc && mysqli_num_rows($dc) > 0) {
        $voucher = mysqli_fetch_row(mysqli_query($conn, "SELECT voucher_no FROM dc_vouchers WHERE user_id={$user_id} AND party_type='customer' AND posted=1 AND posted_due_id={$id} LIMIT 1"));
        if ($voucher) return 'Made from Debit/Credit Voucher ' . $voucher[0] . ': delete it there.';
    }
    $paid = (int)mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM customer_payments WHERE user_id={$user_id} AND opening_due_id={$id}"))[0];
    if ($paid > 0 || abs((float)$entry['paid_amount']) > 0.004 || abs((float)$entry['due_amount'] - (float)$entry['amount']) > 0.004) {
        return 'Already paid (part or all): delete its payment from the ledger first.';
    }
    return '';
}

// A customer's previous due / advance entries, newest first, each with why it cannot be deleted.
function customer_opening_due_entries($conn, $user_id, $customer_id)
{
    $rows = [];
    $result = mysqli_query($conn, 'SELECT id, due_no, entry_date, amount, paid_amount, due_amount, notes FROM customer_opening_dues WHERE user_id=' . (int)$user_id . ' AND customer_id=' . (int)$customer_id . ' ORDER BY entry_date DESC, id DESC');
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $rows[] = [
            'id' => (int)$row['id'],
            'no' => (string)$row['due_no'],
            'date' => (string)$row['entry_date'],
            'type' => (float)$row['amount'] < 0 ? 'advance' : 'due',
            'amount' => abs((float)$row['amount']),
            'paid' => (float)$row['paid_amount'],
            'notes' => (string)($row['notes'] ?? ''),
            'delete_block' => customer_opening_due_delete_block($conn, $user_id, $row),
        ];
    }
    return $rows;
}

// Deletes one entry (inside a transaction).
function customer_opening_due_delete($conn, $user_id, $id)
{
    $user_id = (int)$user_id;
    $id = (int)$id;
    $entry = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM customer_opening_dues WHERE id={$id} AND user_id={$user_id} LIMIT 1 FOR UPDATE"));
    if (!$entry) throw new RuntimeException('The entry was not found.');
    $reason = customer_opening_due_delete_block($conn, $user_id, $entry);
    if ($reason !== '') throw new RuntimeException($reason);
    mysqli_query($conn, "DELETE FROM customer_opening_dues WHERE id={$id} AND user_id={$user_id}");
}
