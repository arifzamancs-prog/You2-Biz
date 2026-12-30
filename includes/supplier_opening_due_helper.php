<?php

/*
 * Vendor Previous Due (Inventory & Sales / Fashion Retail; Vendors → Previous Due).
 *
 * What the company already owed a vendor before using the software (or any old bill), entered
 * as a supplier_opening_dues row. A negative amount is an advance: the vendor owes the company.
 * Paying it (Pay on the page, a popup) takes the money from a wallet and records it as a
 * supplier_payments row with opening_due_id set and purchase_id 0, oldest entry first.
 *
 * It settles an old debt, not a cost of this period, so no expense row is made for it (the
 * Profit report and the Balance Sheet would otherwise count it twice): the wallet goes down and
 * so does the amount owed. The vendor's ledger, the Vendor Due card and the Balance Sheet's
 * payables include these entries.
 */

require_once __DIR__ . '/schema_cache_helper.php';

function ensure_supplier_opening_due_tables($conn)
{
    if (!schema_once('ensure_supplier_opening_due_tables')) return;
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS supplier_opening_dues (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        branch_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        supplier_id INT NOT NULL,
        due_no VARCHAR(50) NOT NULL,
        entry_date DATE NOT NULL,
        amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
        paid_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
        due_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
        status VARCHAR(20) NOT NULL DEFAULT 'due',
        notes TEXT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_user_vendor_due_no (user_id, due_no),
        KEY idx_user_supplier_due (user_id, supplier_id, due_amount),
        KEY idx_user_entry_date (user_id, entry_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $column = mysqli_query($conn, "SHOW COLUMNS FROM supplier_payments LIKE 'opening_due_id'");
    if ($column && mysqli_num_rows($column) === 0) {
        mysqli_query($conn, "ALTER TABLE supplier_payments ADD COLUMN opening_due_id INT NULL AFTER purchase_id, ADD KEY idx_supplier_payment_opening_due (opening_due_id)");
    }
}

// True when the table exists (reports and totals stay quiet before the first entry).
function supplier_opening_due_table_exists($conn)
{
    static $exists = null;
    if ($exists === null) {
        $result = mysqli_query($conn, "SHOW TABLES LIKE 'supplier_opening_dues'");
        $exists = $result && mysqli_num_rows($result) > 0;
    }
    return $exists;
}

function generate_supplier_opening_due_no($conn, $user_id)
{
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $due_no = 'VD-' . date('ymdHis') . random_int(10, 99);
        $stmt = mysqli_prepare($conn, 'SELECT COUNT(*) FROM supplier_opening_dues WHERE user_id=? AND due_no=?');
        mysqli_stmt_bind_param($stmt, 'is', $user_id, $due_no);
        mysqli_stmt_execute($stmt);
        if ((int)(mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0] ?? 0) === 0) return $due_no;
    }
    return 'VD-' . date('ymdHis') . random_int(100, 999);
}

// A vendor's open previous due entries, oldest first.
function supplier_opening_due_open_entries($conn, $user_id, $supplier_id)
{
    $stmt = mysqli_prepare($conn, 'SELECT * FROM supplier_opening_dues WHERE user_id=? AND supplier_id=? AND due_amount > 0.009 ORDER BY entry_date ASC, id ASC');
    mysqli_stmt_bind_param($stmt, 'ii', $user_id, $supplier_id);
    mysqli_stmt_execute($stmt);
    return mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
}

/*
 * Pays a vendor's previous due from one wallet, oldest entry first. Call inside a transaction.
 * Returns the supplier_payments ids made (one per entry paid).
 */
function supplier_opening_due_pay($conn, $user_id, $supplier_id, $amount, $wallet_id, $note = '')
{
    require_once __DIR__ . '/wallet_helper.php';
    require_once __DIR__ . '/transaction_helper.php';
    $user_id = (int)$user_id;
    $supplier_id = (int)$supplier_id;
    $wallet_id = (int)$wallet_id;
    $amount = round((float)$amount, 2);
    if (!is_finite($amount) || $amount <= 0) throw new Exception('Invalid amount.');

    $entries = [];
    $stmt = mysqli_prepare($conn, 'SELECT * FROM supplier_opening_dues WHERE user_id=? AND supplier_id=? AND due_amount > 0.009 ORDER BY entry_date ASC, id ASC FOR UPDATE');
    mysqli_stmt_bind_param($stmt, 'ii', $user_id, $supplier_id);
    mysqli_stmt_execute($stmt);
    $entries = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    $open = array_sum(array_map(fn($row) => (float)$row['due_amount'], $entries));
    if (!$entries) throw new Exception('This vendor has no previous due.');
    if ($amount > $open + 0.009) throw new Exception('Amount is more than the previous due (' . number_format($open, 2) . ').');

    $branch_id = (int)stock_customer_branch($conn);
    $stmt = mysqli_prepare($conn, "SELECT balance FROM wallets WHERE id=? AND user_id=? AND status='active' FOR UPDATE");
    mysqli_stmt_bind_param($stmt, 'ii', $wallet_id, $user_id);
    mysqli_stmt_execute($stmt);
    $wallet = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    if (!$wallet) throw new Exception('Wallet not found.');
    stock_require_wallet($conn, $wallet_id, $user_id, $branch_id);
    if ($amount > (float)$wallet['balance'] + 0.009) throw new Exception('Insufficient wallet balance.');

    $vendor = mysqli_fetch_row(mysqli_query($conn, 'SELECT supplier_name FROM suppliers WHERE id=' . $supplier_id . ' AND user_id=' . $user_id . ' LIMIT 1'));
    $txn_no = generate_short_unique_txn_no($conn, 'SPAY');
    $left = $amount;
    $ids = [];
    $line = 0;
    foreach ($entries as $entry) {
        if ($left <= 0.009) break;
        $part = round(min($left, (float)$entry['due_amount']), 2);
        $entry_id = (int)$entry['id'];
        $paid = round((float)$entry['paid_amount'] + $part, 2);
        $due = round((float)$entry['due_amount'] - $part, 2);
        $status = $due <= 0.009 ? 'paid' : 'partial';
        mysqli_query($conn, "UPDATE supplier_opening_dues SET paid_amount={$paid}, due_amount={$due}, status='{$status}' WHERE id={$entry_id} AND user_id={$user_id}");

        $line_note = trim('Previous Due Payment - ' . $entry['due_no'] . ($note !== '' ? ' - ' . $note : ''));
        $zero = 0;
        $date = date('Y-m-d');
        $ins = mysqli_prepare($conn, 'INSERT INTO supplier_payments (branch_id, user_id, supplier_id, purchase_id, opening_due_id, wallet_id, amount, payment_date, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($ins, 'iiiiiidss', $branch_id, $user_id, $supplier_id, $zero, $entry_id, $wallet_id, $part, $date, $line_note);
        if (!mysqli_stmt_execute($ins)) throw new Exception('Could not save the payment.');
        $payment_id = (int)mysqli_insert_id($conn);

        debit_wallet($conn, $wallet_id, $user_id, $part);
        $line++;
        record_wallet_transaction($conn, $line === 1 ? $txn_no : $txn_no . '-' . $line, $user_id, $wallet_id, 'supplier_payment', $payment_id, $part,
            supplier_display_text('Supplier') . ' Previous Due Payment - ' . $entry['due_no'] . ' - ' . (string)($vendor[0] ?? ''), $date);
        $ids[] = $payment_id;
        $left = round($left - $part, 2);
    }
    return $ids;
}

// A vendor's open dues, oldest first: purchases with a due and previous due entries.
// Each: type (purchase / opening_due), id, ref, date, paid, due.
function vendor_due_open_items($conn, $user_id, $supplier_id, $for_update = false)
{
    $user_id = (int)$user_id;
    $supplier_id = (int)$supplier_id;
    $lock = $for_update ? ' FOR UPDATE' : '';
    $items = [];
    $result = mysqli_query($conn, "SELECT id, purchase_no, purchase_date, created_at, paid_amount, due_amount FROM purchases WHERE user_id={$user_id} AND supplier_id={$supplier_id} AND due_amount > 0.009 ORDER BY purchase_date ASC, id ASC{$lock}");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $items[] = ['type' => 'purchase', 'id' => (int)$row['id'], 'ref' => (string)$row['purchase_no'], 'date' => (string)($row['purchase_date'] ?: substr((string)$row['created_at'], 0, 10)), 'paid' => (float)$row['paid_amount'], 'due' => (float)$row['due_amount']];
    }
    $result = mysqli_query($conn, "SELECT id, due_no, entry_date, paid_amount, due_amount FROM supplier_opening_dues WHERE user_id={$user_id} AND supplier_id={$supplier_id} AND due_amount > 0.009 ORDER BY entry_date ASC, id ASC{$lock}");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $items[] = ['type' => 'opening_due', 'id' => (int)$row['id'], 'ref' => (string)$row['due_no'], 'date' => (string)$row['entry_date'], 'paid' => (float)$row['paid_amount'], 'due' => (float)$row['due_amount']];
    }
    usort($items, fn($x, $y) => [$x['date'], $x['type'] === 'purchase' ? 0 : 1, $x['id']] <=> [$y['date'], $y['type'] === 'purchase' ? 0 : 1, $y['id']]);
    return $items;
}

/*
 * Pays a vendor's dues from one wallet, oldest first: purchases (as a purchase payment: the
 * purchase's paid / due, a supplier payment, wallet and the Supplier Payment expense) and previous
 * due entries (as a previous-due payment, no expense). Call inside a transaction; run
 * ensure_expense_support_tables() before it. Returns the supplier_payments ids made.
 */
function vendor_due_pay_all($conn, $user_id, $supplier_id, $amount, $wallet_id, $note = '')
{
    require_once __DIR__ . '/wallet_helper.php';
    require_once __DIR__ . '/transaction_helper.php';
    require_once __DIR__ . '/expense_helper.php';
    $user_id = (int)$user_id;
    $supplier_id = (int)$supplier_id;
    $wallet_id = (int)$wallet_id;
    $amount = round((float)$amount, 2);
    if (!is_finite($amount) || $amount <= 0) throw new Exception('Invalid amount.');

    $items = vendor_due_open_items($conn, $user_id, $supplier_id, true);
    $open = round(array_sum(array_column($items, 'due')), 2);
    if (!$items) throw new Exception('This vendor has nothing due.');
    if ($amount > $open + 0.009) throw new Exception('Amount is more than the due (' . number_format($open, 2) . ').');

    $branch_id = (int)stock_customer_branch($conn);
    $stmt = mysqli_prepare($conn, "SELECT balance FROM wallets WHERE id=? AND user_id=? AND status='active' FOR UPDATE");
    mysqli_stmt_bind_param($stmt, 'ii', $wallet_id, $user_id);
    mysqli_stmt_execute($stmt);
    $wallet = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    if (!$wallet) throw new Exception('Wallet not found.');
    stock_require_wallet($conn, $wallet_id, $user_id, $branch_id);
    if ($amount > (float)$wallet['balance'] + 0.009) throw new Exception('Insufficient wallet balance.');

    $vendor = mysqli_fetch_row(mysqli_query($conn, 'SELECT supplier_name FROM suppliers WHERE id=' . $supplier_id . ' AND user_id=' . $user_id . ' LIMIT 1'));
    $txn_no = generate_short_unique_txn_no($conn, 'SPAY');
    $date = date('Y-m-d');
    $left = $amount;
    $ids = [];
    $line = 0;
    foreach ($items as $item) {
        if ($left <= 0.009) break;
        $part = round(min($left, $item['due']), 2);
        $paid = round($item['paid'] + $part, 2);
        $due = round($item['due'] - $part, 2);
        $status = $due <= 0.009 ? 'paid' : 'partial';
        if ($due <= 0.009) $due = 0.0;
        $line++;
        $line_txn = $line === 1 ? $txn_no : $txn_no . '-' . $line;
        if ($item['type'] === 'purchase') {
            mysqli_query($conn, "UPDATE purchases SET paid_amount={$paid}, due_amount={$due}, payment_status='{$status}' WHERE id={$item['id']} AND user_id={$user_id}");
            $label = supplier_display_text('Supplier Due Payment - ') . $item['ref'];
            $ins = mysqli_prepare($conn, 'INSERT INTO supplier_payments (branch_id, user_id, supplier_id, purchase_id, wallet_id, amount, payment_date, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($ins, 'iiiiidss', $branch_id, $user_id, $supplier_id, $item['id'], $wallet_id, $part, $date, $note);
            if (!mysqli_stmt_execute($ins)) throw new Exception('Could not save the payment.');
            $payment_id = (int)mysqli_insert_id($conn);
            debit_wallet($conn, $wallet_id, $user_id, $part);
            record_wallet_transaction($conn, $line_txn, $user_id, $wallet_id, 'supplier_payment', $payment_id, $part, $label, $date);
            record_supplier_payment_expense($conn, $user_id, $wallet_id, $part, $date, $label, 'supplier_payment', $payment_id);
        } else {
            mysqli_query($conn, "UPDATE supplier_opening_dues SET paid_amount={$paid}, due_amount={$due}, status='{$status}' WHERE id={$item['id']} AND user_id={$user_id}");
            $line_note = trim('Previous Due Payment - ' . $item['ref'] . ($note !== '' ? ' - ' . $note : ''));
            $zero = 0;
            $ins = mysqli_prepare($conn, 'INSERT INTO supplier_payments (branch_id, user_id, supplier_id, purchase_id, opening_due_id, wallet_id, amount, payment_date, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($ins, 'iiiiiidss', $branch_id, $user_id, $supplier_id, $zero, $item['id'], $wallet_id, $part, $date, $line_note);
            if (!mysqli_stmt_execute($ins)) throw new Exception('Could not save the payment.');
            $payment_id = (int)mysqli_insert_id($conn);
            debit_wallet($conn, $wallet_id, $user_id, $part);
            record_wallet_transaction($conn, $line_txn, $user_id, $wallet_id, 'supplier_payment', $payment_id, $part,
                supplier_display_text('Supplier') . ' Previous Due Payment - ' . $item['ref'] . ' - ' . (string)($vendor[0] ?? ''), $date);
        }
        $ids[] = $payment_id;
        $left = round($left - $part, 2);
    }
    return $ids;
}
// A deleted previous-due payment gives its amount back to the entry it paid.
function supplier_opening_due_unpay($conn, $user_id, array $payment)
{
    $entry_id = (int)($payment['opening_due_id'] ?? 0);
    if ($entry_id <= 0) return;
    $amount = round((float)$payment['amount'], 2);
    mysqli_query($conn, "UPDATE supplier_opening_dues SET paid_amount=GREATEST(0, paid_amount-{$amount}), due_amount=due_amount+{$amount},
        status=CASE WHEN GREATEST(0, paid_amount) <= 0.009 THEN 'due' ELSE 'partial' END WHERE id={$entry_id} AND user_id=" . (int)$user_id);
}

// Previous Due / Advance list → Edit / Delete of one entry. Why it cannot be changed here ('' = it
// can): one made from a Debit/Credit Voucher is changed there; a paid one (part or all) is not
// deleted (delete the payment first) and its amount cannot go below what was paid.
function supplier_opening_due_block_reason($conn, $user_id, array $entry, $for_delete)
{
    $user_id = (int)$user_id;
    $id = (int)$entry['id'];
    $dc = mysqli_query($conn, "SHOW TABLES LIKE 'dc_vouchers'");
    if ($dc && mysqli_num_rows($dc) > 0) {
        $voucher = mysqli_fetch_row(mysqli_query($conn, "SELECT voucher_no FROM dc_vouchers WHERE user_id={$user_id} AND party_type='vendor' AND posted=1 AND posted_due_id={$id} LIMIT 1"));
        if ($voucher) return 'Made from Debit/Credit Voucher ' . $voucher[0] . ': change it there.';
    }
    if ($for_delete) {
        $paid = (int)mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM supplier_payments WHERE user_id={$user_id} AND opening_due_id={$id}"))[0];
        if ($paid > 0 || abs((float)$entry['paid_amount']) > 0.004) return 'Already paid (part or all): delete its payment from the ledger first.';
    }
    return '';
}

// A vendor's previous due / advance entries, newest first, each with why it cannot be edited or
// deleted ('' = it can).
function supplier_opening_due_entries_for_edit($conn, $user_id, $supplier_id)
{
    $rows = [];
    $result = mysqli_query($conn, 'SELECT id, due_no, entry_date, amount, paid_amount, due_amount, notes FROM supplier_opening_dues WHERE user_id=' . (int)$user_id . ' AND supplier_id=' . (int)$supplier_id . ' ORDER BY entry_date DESC, id DESC');
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $rows[] = [
            'id' => (int)$row['id'],
            'no' => (string)$row['due_no'],
            'date' => (string)$row['entry_date'],
            'type' => (float)$row['amount'] < 0 ? 'advance' : 'due',
            'amount' => abs((float)$row['amount']),
            'paid' => (float)$row['paid_amount'],
            'notes' => (string)($row['notes'] ?? ''),
            'edit_block' => supplier_opening_due_block_reason($conn, $user_id, $row, false),
            'delete_block' => supplier_opening_due_block_reason($conn, $user_id, $row, true),
        ];
    }
    return $rows;
}

// Changes one entry: type, amount, date, note. A paid due keeps its payments: it stays a due and
// its amount is not less than what was paid.
function supplier_opening_due_update($conn, $user_id, $id, $type, $amount, $date, $notes)
{
    $user_id = (int)$user_id;
    $id = (int)$id;
    $entry = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM supplier_opening_dues WHERE id={$id} AND user_id={$user_id} LIMIT 1 FOR UPDATE"));
    if (!$entry) throw new RuntimeException('The entry was not found.');
    $reason = supplier_opening_due_block_reason($conn, $user_id, $entry, false);
    if ($reason !== '') throw new RuntimeException($reason);
    $amount = round(abs((float)$amount), 2);
    if (!is_finite($amount) || $amount < 0.01) throw new RuntimeException('Amount cannot be zero.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$date)) throw new RuntimeException('Invalid date.');
    $paid = round((float)$entry['paid_amount'], 2);
    if ($type === 'advance') {
        if ($paid > 0.004) throw new RuntimeException('Already paid (part or all): it cannot be made an advance.');
        $signed = -$amount;
    } else {
        if ($amount < $paid - 0.004) throw new RuntimeException('BDT ' . number_format($paid, 2) . ' of it is already paid: the amount cannot be less than that.');
        $signed = $amount;
    }
    $due = round($signed - ($signed > 0 ? $paid : 0), 2);
    $status = $signed < 0 ? 'advance' : ($paid <= 0.004 ? 'due' : ($due <= 0.004 ? 'paid' : 'partial'));
    $notes = mb_substr(trim((string)$notes), 0, 1000);
    $stmt = mysqli_prepare($conn, 'UPDATE supplier_opening_dues SET entry_date=?, amount=?, due_amount=?, status=?, notes=? WHERE id=? AND user_id=?');
    mysqli_stmt_bind_param($stmt, 'sddssii', $date, $signed, $due, $status, $notes, $id, $user_id);
    if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Could not save the entry.');
}

function supplier_opening_due_delete($conn, $user_id, $id)
{
    $user_id = (int)$user_id;
    $id = (int)$id;
    $entry = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM supplier_opening_dues WHERE id={$id} AND user_id={$user_id} LIMIT 1 FOR UPDATE"));
    if (!$entry) throw new RuntimeException('The entry was not found.');
    $reason = supplier_opening_due_block_reason($conn, $user_id, $entry, true);
    if ($reason !== '') throw new RuntimeException($reason);
    mysqli_query($conn, "DELETE FROM supplier_opening_dues WHERE id={$id} AND user_id={$user_id}");
}
