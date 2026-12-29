<?php
/*
 * Admin → Debit/Credit Voucher (Inventory & Sales and Fashion Retail; admin only): vouchers with a
 * customer or a vendor, laid out like Personal Loan.
 *   Debit   : the party is debited (they owe us more)   — its return is Receive.
 *   Credit  : the party is credited (we owe them more)   — its return is Pay.
 *   Receive : money / value received back from the party.
 *   Pay     : money / value paid back to the party.
 * On its own a voucher is a record only: nothing goes to wallets, transactions or the accounts.
 * Post: the voucher goes into the party's main ledger as a Previous Due / Advance entry (the same
 * table the Previous Due/Advance pages use, so every due, advance, list and report follows it):
 *   Customer: Debit and Pay raise what the customer owes (due up / advance down); Credit and
 *             Receive lower it (due down / advance up). The balance may go below zero (advance).
 *   Vendor  : Credit and Receive raise what we owe the vendor; Debit and Pay lower it (a vendor
 *             advance when it goes below zero).
 * Unpost (or delete) takes the entry out again, but not after a payment has been set against it.
 * Tables: dc_vouchers (one row per voucher; posted_due_id = the customer_opening_dues or
 * supplier_opening_dues row while posted).
 */

const DC_VOUCHER_TYPES = ['debit', 'credit', 'receive', 'pay'];

if (!function_exists('project_package_company_type')) require_once __DIR__ . '/project_package_helper.php';
require_once __DIR__ . '/customer_opening_due_helper.php';
require_once __DIR__ . '/supplier_opening_due_helper.php';
if (!function_exists('stock_customer_branch')) require_once __DIR__ . '/stock_module_helper.php';

function dc_voucher_allowed($conn)
{
    if (!is_admin_user() || is_super_admin_user()) return false;
    return in_array(project_package_company_type($conn, (int)($_SESSION['user_id'] ?? 0)), ['Stock Product', 'Fashion house'], true);
}

function dc_voucher_require_access($conn)
{
    if (!dc_voucher_allowed($conn)) {
        header('Location: ' . app_path('dashboard.php?error=Permission denied'));
        exit;
    }
}

// Tables (and the Previous Due tables a post writes to). Never inside a transaction.
function dc_voucher_tables($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS dc_vouchers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        branch_id INT NOT NULL DEFAULT 0,
        party_type VARCHAR(10) NOT NULL,
        party_id INT NOT NULL,
        entry_type VARCHAR(10) NOT NULL,
        voucher_no VARCHAR(30) NOT NULL DEFAULT '',
        amount DECIMAL(14,2) NOT NULL DEFAULT 0,
        entry_date DATE NOT NULL,
        note TEXT NULL,
        posted TINYINT(1) NOT NULL DEFAULT 0,
        posted_due_id INT NULL,
        posted_at DATETIME NULL,
        posted_by INT NOT NULL DEFAULT 0,
        created_by INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_user_date (user_id, entry_date),
        KEY idx_party (user_id, party_type, party_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ensure_customer_opening_due_tables($conn);
    ensure_supplier_opening_due_tables($conn);
    // Customer ID / Vendor ID columns (shown beside the names).
    if (!function_exists('ensure_contact_code_columns')) require_once __DIR__ . '/contact_code_helper.php';
    if (!function_exists('ensure_supplier_code_column')) require_once __DIR__ . '/supplier_helper.php';
    ensure_contact_code_columns($conn);
    ensure_supplier_code_column($conn);
}

function dc_voucher_type_label($type)
{
    return ['debit' => 'Debit', 'credit' => 'Credit', 'receive' => 'Receive', 'pay' => 'Pay'][$type] ?? 'Debit';
}

// +1: the party owes us more (Debit, Pay); −1: we owe the party more (Credit, Receive).
function dc_voucher_sign($type)
{
    return in_array($type, ['debit', 'pay'], true) ? 1 : -1;
}

function dc_voucher_is_return($type)
{
    return $type === 'receive' || $type === 'pay';
}

// The amount a post writes to the party's Previous Due / Advance (+ due, − advance).
function dc_voucher_ledger_amount($party_type, $type, $amount)
{
    $owe_us = dc_voucher_sign($type) * round((float)$amount, 2);
    // A customer's due is what they owe us; a vendor's due is what we owe them.
    return $party_type === 'vendor' ? -$owe_us : $owe_us;
}

// Next voucher no of the company for this type: DV-0001 (Debit), CV-0001 (Credit),
// RV-0001 (Receive), PV-0001 (Pay).
function dc_voucher_next_no($conn, $user_id, $type)
{
    $prefix = ['debit' => 'DV-', 'credit' => 'CV-', 'receive' => 'RV-', 'pay' => 'PV-'][$type] ?? 'DV-';
    $stmt = mysqli_prepare($conn, 'SELECT voucher_no FROM dc_vouchers WHERE user_id=? AND entry_type=? ORDER BY id DESC LIMIT 1');
    mysqli_stmt_bind_param($stmt, 'is', $user_id, $type);
    mysqli_stmt_execute($stmt);
    $last = mysqli_fetch_row(mysqli_stmt_get_result($stmt));
    $next = $last && preg_match('/(\d+)$/', (string)$last[0], $m) ? (int)$m[1] + 1 : 1;
    return $prefix . str_pad((string)$next, 4, '0', STR_PAD_LEFT);
}

function dc_voucher_vendor_word()
{
    return function_exists('supplier_display_text') ? supplier_display_text('Supplier') : 'Vendor';
}

// The company's customers and vendors: ['customer' => [id => row], 'vendor' => [id => row]].
function dc_voucher_parties($conn, $user_id)
{
    $user_id = (int)$user_id;
    $parties = ['customer' => [], 'vendor' => []];
    $rows = mysqli_query($conn, "SELECT id, customer_name AS name, customer_code AS code, phone, address FROM customers WHERE user_id={$user_id} ORDER BY customer_name ASC");
    while ($rows && ($row = mysqli_fetch_assoc($rows))) $parties['customer'][(int)$row['id']] = $row;
    $rows = mysqli_query($conn, "SELECT id, supplier_name AS name, supplier_code AS code, phone, address FROM suppliers WHERE user_id={$user_id} ORDER BY supplier_name ASC");
    while ($rows && ($row = mysqli_fetch_assoc($rows))) $parties['vendor'][(int)$row['id']] = $row;
    return $parties;
}

// Name [CODE] [Phone: …]
function dc_voucher_party_text(array $party)
{
    $text = trim((string)($party['name'] ?? ''));
    if (trim((string)($party['code'] ?? '')) !== '') $text .= ' [' . trim((string)$party['code']) . ']';
    if (trim((string)($party['phone'] ?? '')) !== '') $text .= ' [Phone: ' . trim((string)$party['phone']) . ']';
    return $text;
}

// Each party's voucher totals: "customer-12" => debit, credit, received, paid, balance
// (+ they owe us, − we owe them). All vouchers, posted or not.
function dc_voucher_party_totals($conn, $user_id)
{
    $totals = [];
    $stmt = mysqli_prepare($conn, "SELECT party_type, party_id,
            SUM(CASE WHEN entry_type='debit' THEN amount ELSE 0 END) AS debit,
            SUM(CASE WHEN entry_type='credit' THEN amount ELSE 0 END) AS credit,
            SUM(CASE WHEN entry_type='receive' THEN amount ELSE 0 END) AS received,
            SUM(CASE WHEN entry_type='pay' THEN amount ELSE 0 END) AS paid
        FROM dc_vouchers WHERE user_id=? GROUP BY party_type, party_id");
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($result)) {
        $t = ['debit' => (float)$row['debit'], 'credit' => (float)$row['credit'], 'received' => (float)$row['received'], 'paid' => (float)$row['paid']];
        $t['balance'] = round($t['debit'] + $t['paid'] - $t['credit'] - $t['received'], 2);
        $totals[$row['party_type'] . '-' . (int)$row['party_id']] = $t;
    }
    return $totals;
}

function dc_voucher_empty_totals()
{
    return ['debit' => 0.0, 'credit' => 0.0, 'received' => 0.0, 'paid' => 0.0, 'balance' => 0.0];
}

// "customer-12" -> ['customer', 12]; anything else -> ['', 0].
function dc_voucher_parse_party($value)
{
    return preg_match('/^(customer|vendor)-(\d+)$/', (string)$value, $m) ? [$m[1], (int)$m[2]] : ['', 0];
}

// The list filters from the query string (the page and its print use the same ones).
function dc_voucher_filters(array $query)
{
    $date_ok = static fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) ? (string)$v : '';
    [$party_type, $party_id] = dc_voucher_parse_party($query['party'] ?? '');
    return [
        'type' => in_array($query['type'] ?? '', DC_VOUCHER_TYPES, true) ? $query['type'] : '',
        'party' => $party_id > 0 ? $party_type . '-' . $party_id : '',
        'posted' => in_array($query['posted'] ?? '', ['yes', 'no'], true) ? $query['posted'] : '',
        'from' => $date_ok($query['from'] ?? ''),
        'to' => $date_ok($query['to'] ?? ''),
        'q' => trim((string)($query['q'] ?? '')),
    ];
}

/*
 * Voucher rows with the party's name, phone and whether the post is still in the ledger
 * (posted_live: posted and its Previous Due row still there).
 */
function dc_voucher_rows($conn, $user_id, array $filters)
{
    $where = 'v.user_id=?';
    $types = 'i';
    $params = [$user_id];
    if ($filters['type'] !== '') { $where .= ' AND v.entry_type=?'; $types .= 's'; $params[] = $filters['type']; }
    if ($filters['party'] !== '') {
        [$party_type, $party_id] = dc_voucher_parse_party($filters['party']);
        $where .= ' AND v.party_type=? AND v.party_id=?'; $types .= 'si'; $params[] = $party_type; $params[] = $party_id;
    }
    if ($filters['posted'] === 'yes') $where .= ' AND v.posted=1';
    if ($filters['posted'] === 'no') $where .= ' AND v.posted=0';
    if ($filters['from'] !== '') { $where .= ' AND v.entry_date>=?'; $types .= 's'; $params[] = $filters['from']; }
    if ($filters['to'] !== '') { $where .= ' AND v.entry_date<=?'; $types .= 's'; $params[] = $filters['to']; }
    if ($filters['q'] !== '') {
        $where .= ' AND (COALESCE(c.customer_name, s.supplier_name) LIKE ? OR COALESCE(c.phone, s.phone) LIKE ? OR v.voucher_no LIKE ? OR v.note LIKE ?)';
        $like = '%' . $filters['q'] . '%';
        $types .= 'ssss';
        array_push($params, $like, $like, $like, $like);
    }
    $stmt = mysqli_prepare($conn, "SELECT v.*,
            COALESCE(c.customer_name, s.supplier_name) AS name,
            COALESCE(c.customer_code, s.supplier_code) AS code,
            COALESCE(c.phone, s.phone) AS phone,
            COALESCE(c.address, s.address) AS address,
            (v.posted=1 AND COALESCE(cod.id, sod.id) IS NOT NULL) AS posted_live
        FROM dc_vouchers v
        LEFT JOIN customers c ON v.party_type='customer' AND c.id=v.party_id AND c.user_id=v.user_id
        LEFT JOIN suppliers s ON v.party_type='vendor' AND s.id=v.party_id AND s.user_id=v.user_id
        LEFT JOIN customer_opening_dues cod ON v.party_type='customer' AND cod.id=v.posted_due_id AND cod.user_id=v.user_id
        LEFT JOIN supplier_opening_dues sod ON v.party_type='vendor' AND sod.id=v.posted_due_id AND sod.user_id=v.user_id
        WHERE {$where} ORDER BY v.entry_date DESC, v.id DESC");
    mysqli_stmt_bind_param($stmt, $types, ...$params);
    mysqli_stmt_execute($stmt);
    return mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
}

function dc_voucher_get($conn, $user_id, $id)
{
    foreach (dc_voucher_rows_by_id($conn, $user_id, (int)$id) as $row) return $row;
    return null;
}

function dc_voucher_rows_by_id($conn, $user_id, $id)
{
    $stmt = mysqli_prepare($conn, "SELECT v.*,
            COALESCE(c.customer_name, s.supplier_name) AS name,
            COALESCE(c.customer_code, s.supplier_code) AS code,
            COALESCE(c.phone, s.phone) AS phone,
            COALESCE(c.address, s.address) AS address,
            (v.posted=1 AND COALESCE(cod.id, sod.id) IS NOT NULL) AS posted_live
        FROM dc_vouchers v
        LEFT JOIN customers c ON v.party_type='customer' AND c.id=v.party_id AND c.user_id=v.user_id
        LEFT JOIN suppliers s ON v.party_type='vendor' AND s.id=v.party_id AND s.user_id=v.user_id
        LEFT JOIN customer_opening_dues cod ON v.party_type='customer' AND cod.id=v.posted_due_id AND cod.user_id=v.user_id
        LEFT JOIN supplier_opening_dues sod ON v.party_type='vendor' AND sod.id=v.posted_due_id AND sod.user_id=v.user_id
        WHERE v.id=? AND v.user_id=? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'ii', $id, $user_id);
    mysqli_stmt_execute($stmt);
    return mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
}

/*
 * Post: writes the voucher into the party's main ledger (Previous Due / Advance entry).
 * Returns '' when done, else the reason it was not.
 */
function dc_voucher_post($conn, $user_id, $id, $posted_by)
{
    $user_id = (int)$user_id;
    $id = (int)$id;
    mysqli_begin_transaction($conn);
    try {
        $stmt = mysqli_prepare($conn, 'SELECT * FROM dc_vouchers WHERE id=? AND user_id=? LIMIT 1 FOR UPDATE');
        mysqli_stmt_bind_param($stmt, 'ii', $id, $user_id);
        mysqli_stmt_execute($stmt);
        $v = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        if (!$v) throw new RuntimeException('Voucher not found.');
        $table = $v['party_type'] === 'vendor' ? 'supplier_opening_dues' : 'customer_opening_dues';
        if ((int)$v['posted'] === 1 && (int)$v['posted_due_id'] > 0) {
            $still = mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM {$table} WHERE id=" . (int)$v['posted_due_id'] . " AND user_id={$user_id} LIMIT 1"));
            if ($still) throw new RuntimeException('This voucher is already posted.');
        }
        $party_table = $v['party_type'] === 'vendor' ? 'suppliers' : 'customers';
        $party = mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM {$party_table} WHERE id=" . (int)$v['party_id'] . " AND user_id={$user_id} LIMIT 1"));
        if (!$party) throw new RuntimeException('The customer / vendor of this voucher was not found.');

        $amount = dc_voucher_ledger_amount($v['party_type'], $v['entry_type'], $v['amount']);
        $status = $amount < 0 ? 'advance' : 'due';
        $branch_id = (int)$v['branch_id'] > 0 ? (int)$v['branch_id'] : (int)stock_customer_branch($conn);
        $notes = dc_voucher_type_label($v['entry_type']) . ' Voucher ' . $v['voucher_no'] . (trim((string)$v['note']) !== '' ? ' - ' . trim((string)$v['note']) : '');
        $due_no = $v['voucher_no'];
        // The due no is unique in the company: a number already used there gets a suffix.
        $taken = mysqli_prepare($conn, "SELECT COUNT(*) FROM {$table} WHERE user_id=? AND due_no=?");
        for ($n = 1; $n < 50; $n++) {
            mysqli_stmt_bind_param($taken, 'is', $user_id, $due_no);
            mysqli_stmt_execute($taken);
            if ((int)mysqli_fetch_row(mysqli_stmt_get_result($taken))[0] === 0) break;
            $due_no = $v['voucher_no'] . '-' . ($n + 1);
        }
        if ($v['party_type'] === 'vendor') {
            $ins = mysqli_prepare($conn, 'INSERT INTO supplier_opening_dues (user_id, branch_id, supplier_id, due_no, entry_date, amount, paid_amount, due_amount, status, notes) VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?)');
            mysqli_stmt_bind_param($ins, 'iiissddss', $user_id, $branch_id, $v['party_id'], $due_no, $v['entry_date'], $amount, $amount, $status, $notes);
        } else {
            $ins = mysqli_prepare($conn, 'INSERT INTO customer_opening_dues (branch_id, user_id, customer_id, due_no, entry_date, amount, paid_amount, due_amount, status, notes) VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?)');
            mysqli_stmt_bind_param($ins, 'iiissddss', $branch_id, $user_id, $v['party_id'], $due_no, $v['entry_date'], $amount, $amount, $status, $notes);
        }
        if (!mysqli_stmt_execute($ins)) throw new RuntimeException('Could not post. Try again.');
        $due_id = (int)mysqli_insert_id($conn);
        $posted_by = (int)$posted_by;
        $up = mysqli_prepare($conn, 'UPDATE dc_vouchers SET posted=1, posted_due_id=?, posted_at=NOW(), posted_by=? WHERE id=? AND user_id=?');
        mysqli_stmt_bind_param($up, 'iiii', $due_id, $posted_by, $id, $user_id);
        mysqli_stmt_execute($up);
        mysqli_commit($conn);
        return '';
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        return $e instanceof RuntimeException ? $e->getMessage() : 'Could not post. Try again.';
    }
}

/*
 * Unpost: takes the voucher's entry out of the party's ledger. Not after a payment was set
 * against it (a receipt / payment on that Previous Due, or a part of it paid).
 * Returns '' when done (or nothing was posted), else the reason.
 */
function dc_voucher_unpost($conn, $user_id, $id, $in_transaction = false)
{
    $user_id = (int)$user_id;
    $id = (int)$id;
    if (!$in_transaction) mysqli_begin_transaction($conn);
    try {
        $stmt = mysqli_prepare($conn, 'SELECT * FROM dc_vouchers WHERE id=? AND user_id=? LIMIT 1 FOR UPDATE');
        mysqli_stmt_bind_param($stmt, 'ii', $id, $user_id);
        mysqli_stmt_execute($stmt);
        $v = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        if (!$v) throw new RuntimeException('Voucher not found.');
        $due_id = (int)$v['posted_due_id'];
        if ((int)$v['posted'] === 1 && $due_id > 0) {
            $vendor = $v['party_type'] === 'vendor';
            $table = $vendor ? 'supplier_opening_dues' : 'customer_opening_dues';
            $due = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, paid_amount FROM {$table} WHERE id={$due_id} AND user_id={$user_id} LIMIT 1 FOR UPDATE"));
            if ($due) {
                $pay_table = $vendor ? 'supplier_payments' : 'customer_payments';
                $linked = 0;
                $col = mysqli_query($conn, "SHOW COLUMNS FROM {$pay_table} LIKE 'opening_due_id'");
                if ($col && mysqli_num_rows($col) > 0) {
                    $linked = (int)mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM {$pay_table} WHERE user_id={$user_id} AND opening_due_id={$due_id}"))[0];
                }
                if ($linked > 0 || abs((float)$due['paid_amount']) > 0.004) {
                    throw new RuntimeException('A payment has been set against this voucher in the ' . ($vendor ? dc_voucher_vendor_word() : 'customer') . ' ledger, so it cannot be unposted or deleted.');
                }
                mysqli_query($conn, "DELETE FROM {$table} WHERE id={$due_id} AND user_id={$user_id} LIMIT 1");
            }
        }
        mysqli_query($conn, "UPDATE dc_vouchers SET posted=0, posted_due_id=NULL, posted_at=NULL, posted_by=0 WHERE id={$id} AND user_id={$user_id}");
        if (!$in_transaction) mysqli_commit($conn);
        return '';
    } catch (Throwable $e) {
        if (!$in_transaction) mysqli_rollback($conn);
        return $e instanceof RuntimeException ? $e->getMessage() : 'Could not unpost. Try again.';
    }
}

// Delete: unposts first (same rule), then removes the voucher.
function dc_voucher_delete($conn, $user_id, $id)
{
    mysqli_begin_transaction($conn);
    $error = dc_voucher_unpost($conn, $user_id, $id, true);
    if ($error !== '') { mysqli_rollback($conn); return $error; }
    $stmt = mysqli_prepare($conn, 'DELETE FROM dc_vouchers WHERE id=? AND user_id=?');
    $user_id = (int)$user_id;
    $id = (int)$id;
    mysqli_stmt_bind_param($stmt, 'ii', $id, $user_id);
    mysqli_stmt_execute($stmt);
    mysqli_commit($conn);
    return '';
}

function dc_voucher_money($value)
{
    return number_format((float)$value, 2);
}

function dc_voucher_company($conn, $user_id)
{
    $stmt = mysqli_prepare($conn, 'SELECT name, address, phone, email FROM users WHERE id=? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    return mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: [];
}

// The party's main ledger page.
function dc_voucher_ledger_url($party_type, $party_id)
{
    return $party_type === 'vendor'
        ? app_path('suppliers/supplier_ledger.php?id=' . (int)$party_id)
        : app_path('customers/customer_ledger.php?id=' . (int)$party_id);
}
