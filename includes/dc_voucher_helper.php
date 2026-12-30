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
 * Post can also move the money through a wallet (the form's wallet box): Credit and Receive put it
 * into the wallet, Debit and Pay take it out (transactions dc_voucher_in / dc_voucher_out).
 * Cheque (customer and vendor alike): Credit / Receive by cheque goes into the Cheque Payment
 * wallet as a received cheque; Debit / Pay by cheque is an issued cheque, no wallet moves until it
 * is passed in Wallets -> Cheques (then the chosen wallet pays it). A bounced cheque reverses the
 * voucher's ledger entry for that amount.
 * Unpost (or delete) takes the entry out again — the wallet too — but not after a payment has
 * been set against it.
 * Tables: dc_vouchers (one row per voucher; posted_due_id = the customer_opening_dues or
 * supplier_opening_dues row while posted).
 */

const DC_VOUCHER_TYPES = ['debit', 'credit', 'receive', 'pay'];

if (!function_exists('project_package_company_type')) require_once __DIR__ . '/project_package_helper.php';
require_once __DIR__ . '/customer_opening_due_helper.php';
require_once __DIR__ . '/supplier_opening_due_helper.php';
if (!function_exists('stock_customer_branch')) require_once __DIR__ . '/stock_module_helper.php';
if (!function_exists('credit_wallet')) require_once __DIR__ . '/wallet_helper.php';
if (!function_exists('record_wallet_transaction')) require_once __DIR__ . '/transaction_helper.php';
if (!function_exists('multi_wallet_post_splits')) require_once __DIR__ . '/wallet_split_helper.php';
if (!function_exists('is_cheque_wallet')) require_once __DIR__ . '/cheque_helper.php';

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
    // Multi-wallet splits and cheques (a post may use them); made before any transaction.
    ensure_wallet_splits_table($conn);
    ensure_cheque_tables($conn);
    ensure_cheque_direction_column($conn);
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
    // The wallet a post moved the money through (0 / NULL = ledger only).
    $wallet_column = mysqli_query($conn, "SHOW COLUMNS FROM dc_vouchers LIKE 'wallet_id'");
    if ($wallet_column && mysqli_num_rows($wallet_column) === 0) mysqli_query($conn, 'ALTER TABLE dc_vouchers ADD COLUMN wallet_id INT NULL DEFAULT NULL AFTER posted_by');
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
            (v.posted=1 AND COALESCE(cod.id, sod.id) IS NOT NULL) AS posted_live,
            w.wallet_name
        FROM dc_vouchers v
        LEFT JOIN wallets w ON w.id=v.wallet_id AND w.user_id=v.user_id
        LEFT JOIN customers c ON v.party_type='customer' AND c.id=v.party_id AND c.user_id=v.user_id
        LEFT JOIN suppliers s ON v.party_type='vendor' AND s.id=v.party_id AND s.user_id=v.user_id
        LEFT JOIN customer_opening_dues cod ON v.party_type='customer' AND cod.id=v.posted_due_id AND cod.user_id=v.user_id
        LEFT JOIN supplier_opening_dues sod ON v.party_type='vendor' AND sod.id=v.posted_due_id AND sod.user_id=v.user_id
        WHERE {$where} ORDER BY v.entry_date DESC, v.id DESC");
    mysqli_stmt_bind_param($stmt, $types, ...$params);
    mysqli_stmt_execute($stmt);
    return mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
}

// What a posted voucher moved through: the wallet name, "Cash: 60.00, AIBL: 40.00" (Multi-wallet) or ''.
function dc_voucher_wallet_text($conn, $user_id, array $row)
{
    if (trim((string)($row['wallet_name'] ?? '')) !== '') return (string)$row['wallet_name'];
    return empty($row['posted_live']) ? '' : wallet_splits_label($conn, $user_id, 'dc_voucher', (int)$row['id']);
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
            (v.posted=1 AND COALESCE(cod.id, sod.id) IS NOT NULL) AS posted_live,
            w.wallet_name
        FROM dc_vouchers v
        LEFT JOIN wallets w ON w.id=v.wallet_id AND w.user_id=v.user_id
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
// The company's active wallets for the wallet box (cheque wallets left out).
function dc_voucher_wallets($conn, $user_id)
{
    $user_id = (int)$user_id;
    return mysqli_fetch_all(mysqli_query($conn, "SELECT w.id, w.wallet_name, w.balance, w.branch_id, b.branch_name FROM wallets w LEFT JOIN branches b ON b.id=w.branch_id AND b.user_id=w.user_id
        WHERE w.user_id={$user_id} AND w.status='active' AND w.is_system<>2 ORDER BY b.is_head_office DESC, b.branch_name, w.is_system DESC, w.wallet_name"), MYSQLI_ASSOC);
}

// Credit and Receive bring money in; Debit and Pay send it out.
function dc_voucher_money_in($type)
{
    return dc_voucher_sign($type) < 0;
}

// $base, or $base-2, $base-3 … : the due no is unique in the company.
function dc_voucher_unique_due_no($conn, $table, $user_id, $base)
{
    $due_no = $base;
    $taken = mysqli_prepare($conn, "SELECT COUNT(*) FROM {$table} WHERE user_id=? AND due_no=?");
    for ($n = 1; $n < 50; $n++) {
        mysqli_stmt_bind_param($taken, 'is', $user_id, $due_no);
        mysqli_stmt_execute($taken);
        if ((int)mysqli_fetch_row(mysqli_stmt_get_result($taken))[0] === 0) break;
        $due_no = $base . '-' . ($n + 1);
    }
    return $due_no;
}

/*
 * A cheque of a voucher bounced (Wallets -> Cheques; customer and vendor alike): the voucher's
 * ledger entry is reversed for the cheque's amount with a new Previous Due / Advance entry.
 * Runs inside the caller's transaction. Returns [due_id, status note].
 */
function dc_voucher_cheque_bounce_ledger($conn, $user_id, array $cheque, $label)
{
    $user_id = (int)$user_id;
    $v = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM dc_vouchers WHERE id=' . (int)$cheque['reference_id'] . " AND user_id={$user_id} LIMIT 1"));
    if (!$v) throw new RuntimeException('The voucher of this cheque was not found.');
    $vendor = $v['party_type'] === 'vendor';
    $table = $vendor ? 'supplier_opening_dues' : 'customer_opening_dues';
    $amount = -dc_voucher_ledger_amount($v['party_type'], $v['entry_type'], $cheque['amount']);
    $status = $amount < 0 ? 'advance' : 'due';
    $branch_id = (int)$cheque['branch_id'];
    $due_no = dc_voucher_unique_due_no($conn, $table, $user_id, $v['voucher_no'] . '-B');
    $notes = $label . ' bounced (' . dc_voucher_type_label($v['entry_type']) . ' Voucher ' . $v['voucher_no'] . ')';
    $today = date('Y-m-d');
    $party_id = (int)$v['party_id'];
    if ($vendor) {
        $ins = mysqli_prepare($conn, 'INSERT INTO supplier_opening_dues (user_id, branch_id, supplier_id, due_no, entry_date, amount, paid_amount, due_amount, status, notes) VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?)');
        mysqli_stmt_bind_param($ins, 'iiissddss', $user_id, $branch_id, $party_id, $due_no, $today, $amount, $amount, $status, $notes);
    } else {
        $ins = mysqli_prepare($conn, 'INSERT INTO customer_opening_dues (branch_id, user_id, customer_id, due_no, entry_date, amount, paid_amount, due_amount, status, notes) VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?)');
        mysqli_stmt_bind_param($ins, 'iiissddss', $branch_id, $user_id, $party_id, $due_no, $today, $amount, $amount, $status, $notes);
    }
    if (!mysqli_stmt_execute($ins)) throw new RuntimeException('The ledger entry for the bounce could not be added.');
    return [(int)mysqli_insert_id($conn), 'Voucher ' . $v['voucher_no'] . ' reversed in the ' . ($vendor ? dc_voucher_vendor_word() : 'customer') . ' ledger (' . $due_no . ')'];
}

function dc_voucher_post($conn, $user_id, $id, $posted_by, $wallet_id = 0)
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
        // The due no is unique in the company: a number already used there gets a suffix.
        $due_no = dc_voucher_unique_due_no($conn, $table, $user_id, $v['voucher_no']);
        if ($v['party_type'] === 'vendor') {
            $ins = mysqli_prepare($conn, 'INSERT INTO supplier_opening_dues (user_id, branch_id, supplier_id, due_no, entry_date, amount, paid_amount, due_amount, status, notes) VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?)');
            mysqli_stmt_bind_param($ins, 'iiissddss', $user_id, $branch_id, $v['party_id'], $due_no, $v['entry_date'], $amount, $amount, $status, $notes);
        } else {
            $ins = mysqli_prepare($conn, 'INSERT INTO customer_opening_dues (branch_id, user_id, customer_id, due_no, entry_date, amount, paid_amount, due_amount, status, notes) VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?)');
            mysqli_stmt_bind_param($ins, 'iiissddss', $branch_id, $user_id, $v['party_id'], $due_no, $v['entry_date'], $amount, $amount, $status, $notes);
        }
        if (!mysqli_stmt_execute($ins)) throw new RuntimeException('Could not post. Try again.');
        $due_id = (int)mysqli_insert_id($conn);

        // The money through the chosen wallet (or Multi-wallet): Credit / Receive in, Debit / Pay out.
        // The Cheque Payment wallet: money in becomes a received cheque to pass; money out is an
        // issued cheque (the wallet that pays it is chosen when it is passed).
        $money = round((float)$v['amount'], 2);
        $in = dc_voucher_money_in($v['entry_type']);
        $multi = is_multi_wallet_value($wallet_id);
        $splits = [];
        if ($multi) {
            try {
                // Balances are checked below (an issued cheque part takes nothing now).
                $splits = multi_wallet_post_splits($conn, $user_id, $money, false);
            } catch (Exception $e) {
                throw new RuntimeException($e->getMessage());
            }
        } elseif ((int)$wallet_id > 0) {
            $splits = [(int)$wallet_id => $money];
        }
        $wallet_branch = 0;
        $moved = [];
        foreach ($splits as $split_wallet => $split_amount) {
            $wallet = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, balance, branch_id, wallet_name FROM wallets WHERE id=' . (int)$split_wallet . " AND user_id={$user_id} AND status='active' LIMIT 1 FOR UPDATE"));
            if (!$wallet) throw new RuntimeException('Select an active wallet.');
            $wallet_branch = $wallet_branch ?: (int)$wallet['branch_id'];
            if (!$in && is_cheque_wallet($conn, (int)$split_wallet)) {
                // An issued cheque: kept in Wallets -> Cheques; the money leaves a wallet when it is passed.
                $details = cheque_request_details();
                $error = cheque_details_error($details);
                if ($error !== '') throw new RuntimeException($error);
                cheque_issue_record($conn, $user_id, (int)$wallet['branch_id'], (int)$split_wallet, $v['voucher_no'], 'dc_voucher', $id,
                    $v['party_type'] === 'customer' ? (int)$v['party_id'] : 0, $split_amount, $details);
                continue;
            }
            if (!$in && (float)$wallet['balance'] + 0.004 < $split_amount) throw new RuntimeException('Not enough balance in ' . $wallet['wallet_name'] . ' (BDT ' . number_format((float)$wallet['balance'], 2) . ').');
            if ($in) credit_wallet($conn, (int)$split_wallet, $user_id, $split_amount);
            else debit_wallet($conn, (int)$split_wallet, $user_id, $split_amount);
            $moved[$split_wallet] = $split_amount;
        }
        if ($moved) {
            $party = mysqli_fetch_row(mysqli_query($conn, ($v['party_type'] === 'vendor' ? 'SELECT supplier_name FROM suppliers' : 'SELECT customer_name FROM customers') . ' WHERE id=' . (int)$v['party_id'] . ' LIMIT 1'));
            // One wallet transaction per wallet (a cheque part is kept for Wallets → Cheques by record_wallet_transaction()).
            wallet_splits_record_transactions($conn, $v['voucher_no'], $user_id, $in ? 'dc_voucher_in' : 'dc_voucher_out', $id, $moved,
                dc_voucher_type_label($v['entry_type']) . ' Voucher ' . $v['voucher_no'] . ' - ' . (string)($party[0] ?? '') . (trim((string)$v['note']) !== '' ? ' - ' . trim((string)$v['note']) : ''),
                $v['entry_date'], $wallet_branch);
        }
        if ($multi) wallet_splits_save($conn, $user_id, 'dc_voucher', $id, $splits);

        $posted_by = (int)$posted_by;
        $wallet_save = !$multi && (int)$wallet_id > 0 ? (int)$wallet_id : null;
        $up = mysqli_prepare($conn, 'UPDATE dc_vouchers SET posted=1, posted_due_id=?, posted_at=NOW(), posted_by=?, wallet_id=? WHERE id=? AND user_id=?');
        mysqli_stmt_bind_param($up, 'iiiii', $due_id, $posted_by, $wallet_save, $id, $user_id);
        mysqli_stmt_execute($up);
        mysqli_commit($conn);
        return '';
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        return ($e instanceof RuntimeException || in_array($e->getMessage(), ['Insufficient Wallet Balance'], true) || stripos($e->getMessage(), 'cheque') !== false) ? $e->getMessage() : 'Could not post. Try again.';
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
        // The wallet(s) get back what the post moved (money in comes out again, money out goes back).
        if ((int)$v['posted'] === 1) {
            $splits = wallet_splits_get($conn, $user_id, 'dc_voucher', $id);
            if (!$splits && (int)($v['wallet_id'] ?? 0) > 0) $splits = [(int)$v['wallet_id'] => round((float)$v['amount'], 2)];
            // A cheque already passed or bounced in Wallets → Cheques: undo that there first.
            $cheque_done = (int)mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM cheque_receipts WHERE user_id={$user_id} AND source_type='dc_voucher' AND reference_id={$id} AND status<>'pending'"))[0];
            if ($cheque_done > 0) throw new RuntimeException('Its cheque is already passed or bounced in Wallets → Cheques, so it cannot be unposted or deleted.');
            foreach ($splits as $split_wallet => $split_amount) {
                $split_wallet = (int)$split_wallet;
                // An issued cheque still pending took nothing from the wallet.
                if (!dc_voucher_money_in($v['entry_type']) && is_cheque_wallet($conn, $split_wallet)) continue;
                if (dc_voucher_money_in($v['entry_type'])) {
                    $wallet = mysqli_fetch_assoc(mysqli_query($conn, "SELECT balance, wallet_name FROM wallets WHERE id={$split_wallet} AND user_id={$user_id} LIMIT 1 FOR UPDATE"));
                    if ($wallet && (float)$wallet['balance'] + 0.004 < $split_amount) throw new RuntimeException('Not enough balance in ' . $wallet['wallet_name'] . ' to take back BDT ' . number_format($split_amount, 2) . '.');
                    if ($wallet) debit_wallet($conn, $split_wallet, $user_id, $split_amount);
                } else {
                    credit_wallet($conn, $split_wallet, $user_id, $split_amount);
                }
            }
            mysqli_query($conn, "DELETE FROM transactions WHERE user_id={$user_id} AND transaction_type IN ('dc_voucher_in','dc_voucher_out') AND reference_id={$id}");
            mysqli_query($conn, "DELETE FROM cheque_receipts WHERE user_id={$user_id} AND source_type='dc_voucher' AND reference_id={$id}");
            wallet_splits_delete($conn, $user_id, 'dc_voucher', $id);
        }
        mysqli_query($conn, "UPDATE dc_vouchers SET posted=0, posted_due_id=NULL, posted_at=NULL, posted_by=0, wallet_id=NULL WHERE id={$id} AND user_id={$user_id}");
        if (!$in_transaction) mysqli_commit($conn);
        return '';
    } catch (Throwable $e) {
        if (!$in_transaction) mysqli_rollback($conn);
        return ($e instanceof RuntimeException || $e->getMessage() === 'Insufficient Wallet Balance') ? $e->getMessage() : 'Could not unpost. Try again.';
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
