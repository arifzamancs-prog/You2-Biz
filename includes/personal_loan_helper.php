<?php
/*
 * Admin → Personal Loan: money the owner gives to (Give) or takes from (Take) a person, with the
 * return date and a note. A record book only: it is never posted to wallets, transactions, the
 * ledgers or the Balance Sheet. Admin only, every company type except Car Parking.
 * Tables: personal_loan_persons (who), personal_loans (each entry, with its voucher no).
 * Entry types: give (loan given), take (loan taken), return_in (a given loan paid back to the owner:
 * Received Back), return_out (a taken loan paid back by the owner: Paid Back).
 * A person's balance = given + paid back − taken − received back (+ to get back, − to give back).
 */

const PERSONAL_LOAN_TYPES = ['give', 'take', 'return_in', 'return_out'];

if (!function_exists('project_package_company_type')) require_once __DIR__ . '/project_package_helper.php';

function personal_loan_allowed($conn)
{
    if (!is_admin_user() || is_super_admin_user()) return false;
    return project_package_company_type($conn, (int)($_SESSION['user_id'] ?? 0)) !== 'Car Parking';
}

function personal_loan_require_access($conn)
{
    if (!personal_loan_allowed($conn)) {
        header('Location: ' . app_path('dashboard.php?error=Permission denied'));
        exit;
    }
}

function personal_loan_tables($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS personal_loan_persons (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        name VARCHAR(150) NOT NULL,
        relation VARCHAR(100) NOT NULL DEFAULT '',
        phone VARCHAR(40) NOT NULL DEFAULT '',
        address VARCHAR(255) NOT NULL DEFAULT '',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS personal_loans (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        person_id INT NOT NULL,
        loan_type VARCHAR(10) NOT NULL,
        voucher_no VARCHAR(30) NOT NULL DEFAULT '',
        amount DECIMAL(14,2) NOT NULL DEFAULT 0,
        loan_date DATE NOT NULL,
        return_date DATE NULL,
        note TEXT NULL,
        created_by INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_user_date (user_id, loan_date),
        KEY idx_person (person_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function personal_loan_type_label($type)
{
    return ['give' => 'Give', 'take' => 'Take', 'return_in' => 'Received Back', 'return_out' => 'Paid Back'][$type] ?? 'Give';
}

// +1: adds to what the person is to give back (give, paid back); −1: takes from it (take, received back).
function personal_loan_sign($type)
{
    return in_array($type, ['give', 'return_out'], true) ? 1 : -1;
}

function personal_loan_is_return($type)
{
    return $type === 'return_in' || $type === 'return_out';
}

// Next voucher no of the company for this type: PLG-0001 (Give), PLT-0001 (Take),
// PRR-0001 (Received Back), PRP-0001 (Paid Back).
function personal_loan_next_voucher($conn, $user_id, $type)
{
    $prefix = ['give' => 'PLG-', 'take' => 'PLT-', 'return_in' => 'PRR-', 'return_out' => 'PRP-'][$type] ?? 'PLG-';
    $stmt = mysqli_prepare($conn, "SELECT voucher_no FROM personal_loans WHERE user_id=? AND loan_type=? ORDER BY id DESC LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'is', $user_id, $type);
    mysqli_stmt_execute($stmt);
    $last = mysqli_fetch_row(mysqli_stmt_get_result($stmt));
    $next = $last && preg_match('/(\d+)$/', (string)$last[0], $m) ? (int)$m[1] + 1 : 1;
    return $prefix . str_pad((string)$next, 4, '0', STR_PAD_LEFT);
}

function personal_loan_persons($conn, $user_id)
{
    $rows = [];
    $stmt = mysqli_prepare($conn, "SELECT * FROM personal_loan_persons WHERE user_id=? ORDER BY name ASC");
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($result)) $rows[(int)$row['id']] = $row;
    return $rows;
}

// Each person's totals: given, taken, received back, paid back and the balance
// (+ they are to give back, − the owner is to give back).
function personal_loan_person_totals($conn, $user_id)
{
    $totals = [];
    $stmt = mysqli_prepare($conn, "SELECT person_id,
            SUM(CASE WHEN loan_type='give' THEN amount ELSE 0 END) AS given,
            SUM(CASE WHEN loan_type='take' THEN amount ELSE 0 END) AS taken,
            SUM(CASE WHEN loan_type='return_in' THEN amount ELSE 0 END) AS received,
            SUM(CASE WHEN loan_type='return_out' THEN amount ELSE 0 END) AS paid
        FROM personal_loans WHERE user_id=? GROUP BY person_id");
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($result)) {
        $t = ['given' => (float)$row['given'], 'taken' => (float)$row['taken'], 'received' => (float)$row['received'], 'paid' => (float)$row['paid']];
        $t['balance'] = round($t['given'] + $t['paid'] - $t['taken'] - $t['received'], 2);
        $totals[(int)$row['person_id']] = $t;
    }
    return $totals;
}

function personal_loan_empty_totals()
{
    return ['given' => 0.0, 'taken' => 0.0, 'received' => 0.0, 'paid' => 0.0, 'balance' => 0.0];
}

// The list filters from the query string (the page and its print use the same ones).
function personal_loan_filters(array $query)
{
    $date_ok = static fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) ? (string)$v : '';
    return [
        'type' => in_array($query['type'] ?? '', PERSONAL_LOAN_TYPES, true) ? $query['type'] : '',
        'person' => max(0, (int)($query['person'] ?? 0)),
        'from' => $date_ok($query['from'] ?? ''),
        'to' => $date_ok($query['to'] ?? ''),
        'q' => trim((string)($query['q'] ?? '')),
    ];
}

// $kinds: the entry types listed (Personal Loan: give, take; Loan Return: return_in, return_out).
function personal_loan_rows($conn, $user_id, array $filters, array $kinds = ['give', 'take'])
{
    $kinds = array_values(array_intersect($kinds, PERSONAL_LOAN_TYPES)) ?: ['give', 'take'];
    $where = 'l.user_id=? AND l.loan_type IN (' . implode(',', array_fill(0, count($kinds), '?')) . ')';
    $types = 'i' . str_repeat('s', count($kinds));
    $params = array_merge([$user_id], $kinds);
    if ($filters['type'] !== '') { $where .= ' AND l.loan_type=?'; $types .= 's'; $params[] = $filters['type']; }
    if ($filters['person'] > 0) { $where .= ' AND l.person_id=?'; $types .= 'i'; $params[] = $filters['person']; }
    if ($filters['from'] !== '') { $where .= ' AND l.loan_date>=?'; $types .= 's'; $params[] = $filters['from']; }
    if ($filters['to'] !== '') { $where .= ' AND l.loan_date<=?'; $types .= 's'; $params[] = $filters['to']; }
    if ($filters['q'] !== '') {
        $where .= ' AND (p.name LIKE ? OR p.phone LIKE ? OR p.relation LIKE ? OR l.voucher_no LIKE ? OR l.note LIKE ?)';
        $like = '%' . $filters['q'] . '%';
        $types .= 'sssss';
        array_push($params, $like, $like, $like, $like, $like);
    }
    $stmt = mysqli_prepare($conn, "SELECT l.*, p.name, p.relation, p.phone, p.address
        FROM personal_loans l LEFT JOIN personal_loan_persons p ON p.id=l.person_id AND p.user_id=l.user_id
        WHERE {$where} ORDER BY l.loan_date DESC, l.id DESC");
    mysqli_stmt_bind_param($stmt, $types, ...$params);
    mysqli_stmt_execute($stmt);
    return mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
}

function personal_loan_money($value)
{
    return number_format((float)$value, 2);
}

// Name (Relation) [Phone: …] (the person dropdowns and the print).
function personal_loan_person_text(array $person)
{
    $text = trim((string)($person['name'] ?? ''));
    if (trim((string)($person['relation'] ?? '')) !== '') $text .= ' (' . trim((string)$person['relation']) . ')';
    if (trim((string)($person['phone'] ?? '')) !== '') $text .= ' [Phone: ' . trim((string)$person['phone']) . ']';
    return $text;
}

function personal_loan_company($conn, $user_id)
{
    $stmt = mysqli_prepare($conn, 'SELECT name, address, phone, email FROM users WHERE id=? LIMIT 1');
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    return mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: [];
}
