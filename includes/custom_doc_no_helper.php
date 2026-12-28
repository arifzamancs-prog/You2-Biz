<?php
/*
 * "Use customized Bill No. as auto Invoice No." (Admin → Invoice Settings), Inactive by default.
 * Active: Create Invoice gets a Bill No. box right of PO No. (the next Bill No. filled in; left empty, the
 * next one is used all the same). The invoice keeps its INV-… number and gets its Bill No. ("Bill-101",
 * invoices.bill_no) beside it: Invoice No / Bill No columns in the lists; the print shows the Bill No.
 * and its barcode. Invoices made earlier with "Bill-101" as their invoice number (custom_bill_no = 1)
 * count as having that Bill No.
 * Quotation / Challan get a Quotation No. / Challan No. box the same way (empty: QT-/DC- number).
 */

function custom_doc_no_schema($conn)
{
    if (!schema_once('custom_doc_no_column')) {
        // Older Bill-101 invoices: split once (after the bill_no column exists).
        if (schema_once('custom_doc_no_split_v1')) custom_doc_no_split_legacy($conn);
        return;
    }
    $result = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'custom_doc_no'");
    if ($result && mysqli_num_rows($result) === 0) {
        mysqli_query($conn, "ALTER TABLE users ADD COLUMN custom_doc_no TINYINT(1) NOT NULL DEFAULT 0");
    }
    // An invoice numbered from a Bill No. (saved as "Bill-101").
    $result = mysqli_query($conn, "SHOW COLUMNS FROM invoices LIKE 'custom_bill_no'");
    if ($result && mysqli_num_rows($result) === 0) {
        mysqli_query($conn, "ALTER TABLE invoices ADD COLUMN custom_bill_no TINYINT(1) NOT NULL DEFAULT 0");
    }
    // The invoice's Bill No. (Bill-101), kept beside its INV- number.
    $result = mysqli_query($conn, "SHOW COLUMNS FROM invoices LIKE 'bill_no'");
    if ($result && mysqli_num_rows($result) === 0) {
        mysqli_query($conn, "ALTER TABLE invoices ADD COLUMN bill_no VARCHAR(50) NULL DEFAULT NULL, ADD INDEX idx_invoice_bill_no (user_id, bill_no)");
    }
    if (schema_once('custom_doc_no_split_v1')) custom_doc_no_split_legacy($conn);
    // A quotation / challan numbered from the box (so the next ones count on from it).
    $table = mysqli_query($conn, "SHOW TABLES LIKE 'sales_documents'");
    if ($table && mysqli_num_rows($table) > 0) {
        $result = mysqli_query($conn, "SHOW COLUMNS FROM sales_documents LIKE 'custom_no'");
        if ($result && mysqli_num_rows($result) === 0) {
            mysqli_query($conn, "ALTER TABLE sales_documents ADD COLUMN custom_no TINYINT(1) NOT NULL DEFAULT 0");
        }
    }
}

// Invoices made earlier with "Bill-101" as their invoice number: they get an INV- number of their own
// and keep "Bill-101" as their Bill No. The number is also written in the company's other records
// (payments, wallet transactions, notes): there it is changed to the new INV- number too, as a whole
// word only (Bill-10 is not changed inside Bill-101). Runs once for each such invoice.
function custom_doc_no_split_legacy($conn)
{
    $legacy = mysqli_query($conn, "SELECT id, user_id, invoice_no, created_at FROM invoices WHERE custom_bill_no=1 AND (bill_no IS NULL OR bill_no='') AND invoice_no LIKE 'Bill-%' ORDER BY id LIMIT 200");
    if (!$legacy || mysqli_num_rows($legacy) === 0) return;
    // Text columns of tables that belong to a company (user_id) and have an id.
    $tables = [];
    $db = (string)(mysqli_fetch_row(mysqli_query($conn, 'SELECT DATABASE()'))[0] ?? '');
    $cols = mysqli_query($conn, "SELECT c.TABLE_NAME, c.COLUMN_NAME FROM information_schema.COLUMNS c
        WHERE c.TABLE_SCHEMA='" . mysqli_real_escape_string($conn, $db) . "' AND c.DATA_TYPE IN ('varchar','char','text','tinytext','mediumtext','longtext')
        AND c.TABLE_NAME<>'invoices'
        AND EXISTS (SELECT 1 FROM information_schema.COLUMNS u WHERE u.TABLE_SCHEMA=c.TABLE_SCHEMA AND u.TABLE_NAME=c.TABLE_NAME AND u.COLUMN_NAME='user_id')
        AND EXISTS (SELECT 1 FROM information_schema.COLUMNS k WHERE k.TABLE_SCHEMA=c.TABLE_SCHEMA AND k.TABLE_NAME=c.TABLE_NAME AND k.COLUMN_NAME='id')");
    while ($cols && ($col = mysqli_fetch_row($cols))) $tables[$col[0]][] = $col[1];
    $exists = mysqli_prepare($conn, 'SELECT (SELECT COUNT(*) FROM invoices WHERE invoice_no=?) + (SELECT COUNT(*) FROM transactions WHERE txn_no=?)');
    while ($row = mysqli_fetch_assoc($legacy)) {
        $old = (string)$row['invoice_no'];
        $company = (int)$row['user_id'];
        $stamp = strtotime((string)$row['created_at']) ?: time();
        $new = '';
        for ($try = 0; $try < 50; $try++) {
            $candidate = 'INV-' . date('ymdHis', $stamp + $try) . random_int(10, 99);
            mysqli_stmt_bind_param($exists, 'ss', $candidate, $candidate);
            mysqli_stmt_execute($exists);
            if ((int)(mysqli_fetch_row(mysqli_stmt_get_result($exists))[0] ?? 0) === 0) { $new = $candidate; break; }
        }
        if ($new === '') continue;
        $pattern = '/(?<![0-9A-Za-z])' . preg_quote($old, '/') . '(?![0-9A-Za-z])/';
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $old) . '%';
        mysqli_begin_transaction($conn);
        try {
            foreach ($tables as $table => $columns) {
                foreach ($columns as $column) {
                    $sel = mysqli_prepare($conn, "SELECT id, `{$column}` FROM `{$table}` WHERE user_id=? AND `{$column}` LIKE ?");
                    if (!$sel) continue;
                    mysqli_stmt_bind_param($sel, 'is', $company, $like);
                    mysqli_stmt_execute($sel);
                    $found = mysqli_stmt_get_result($sel);
                    while ($found && ($hit = mysqli_fetch_row($found))) {
                        $value = preg_replace($pattern, $new, (string)$hit[1]);
                        if ($value === (string)$hit[1]) continue;
                        $upd = mysqli_prepare($conn, "UPDATE `{$table}` SET `{$column}`=? WHERE id=? AND user_id=?");
                        $hit_id = (int)$hit[0];
                        mysqli_stmt_bind_param($upd, 'sii', $value, $hit_id, $company);
                        mysqli_stmt_execute($upd);
                    }
                }
            }
            $inv = mysqli_prepare($conn, 'UPDATE invoices SET invoice_no=?, bill_no=? WHERE id=? AND user_id=?');
            $invoice_id = (int)$row['id'];
            mysqli_stmt_bind_param($inv, 'ssii', $new, $old, $invoice_id, $company);
            mysqli_stmt_execute($inv);
            mysqli_commit($conn);
        } catch (Throwable $e) {
            mysqli_rollback($conn);
        }
    }
}

// The number after $value: its last digits go up by 1, keeping their width (A-009 → A-010).
function custom_doc_no_increment($value)
{
    if (preg_match('/^(.*?)(\d+)$/', (string)$value, $m)) {
        return $m[1] . str_pad((string)((int)$m[2] + 1), strlen($m[2]), '0', STR_PAD_LEFT);
    }
    return $value . '1';
}

// The Bill No. that comes next (without "Bill-"): one more than the company's last customized
// Bill No., skipping numbers already used. '' when no Bill No. was given yet (auto INV- number).
function custom_doc_no_next_bill($conn, $user_id)
{
    custom_doc_no_schema($conn);
    $row = mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(NULLIF(bill_no,''), invoice_no) FROM invoices WHERE user_id=" . (int)$user_id . " AND (custom_bill_no=1 OR (bill_no IS NOT NULL AND bill_no<>'')) ORDER BY id DESC LIMIT 1"));
    if (!$row) return '';
    $next = preg_replace('/^BILL-/i', '', (string)$row[0]);
    $check = custom_doc_no_bill_check($conn, $user_id);
    for ($try = 0; $try < 500; $try++) {
        $next = custom_doc_no_increment($next);
        $full = 'Bill-' . $next;
        mysqli_stmt_bind_param($check, 'iss', $user_id, $full, $full);
        mysqli_stmt_execute($check);
        if ((int)(mysqli_fetch_row(mysqli_stmt_get_result($check))[0] ?? 0) === 0) return $next;
    }
    return '';
}

// Active and the Bill No. box left empty: the next Bill No. all the same (the last one + 1, or 1 for
// the company's first), so every new invoice has a Bill No. (and its barcode). Without "Bill-".
function custom_doc_no_auto_bill($conn, $user_id)
{
    $next = custom_doc_no_next_bill($conn, $user_id);
    if ($next !== '') return $next;
    $check = custom_doc_no_bill_check($conn, $user_id);
    for ($number = 1; $number < 100000; $number++) {
        $full = 'Bill-' . $number;
        mysqli_stmt_bind_param($check, 'iss', $user_id, $full, $full);
        mysqli_stmt_execute($check);
        if ((int)(mysqli_fetch_row(mysqli_stmt_get_result($check))[0] ?? 0) === 0) return (string)$number;
    }
    return '';
}

// Is this Bill No. taken in the company (as a Bill No., or as an older invoice's number)? Bind: i s s.
function custom_doc_no_bill_check($conn, $user_id)
{
    custom_doc_no_schema($conn);
    return mysqli_prepare($conn, 'SELECT COUNT(*) FROM invoices WHERE user_id=? AND (bill_no=? OR invoice_no=?)');
}

// The invoice's Bill No.: its own (bill_no), or its number when it was made from a Bill No. earlier.
function custom_doc_no_bill_of(array $invoice)
{
    $bill = trim((string)($invoice['bill_no'] ?? ''));
    if ($bill !== '') return $bill;
    return (int)($invoice['custom_bill_no'] ?? 0) === 1 ? (string)($invoice['invoice_no'] ?? '') : '';
}

// The Quotation No. / Challan No. that comes next: one more than the company's last one written
// in the box (of that type), skipping numbers already used. '' when none was written yet.
function custom_doc_no_next_document($conn, $user_id, $type)
{
    custom_doc_no_schema($conn);
    $user_id = (int)$user_id;
    $type = mysqli_real_escape_string($conn, (string)$type);
    $row = mysqli_fetch_row(mysqli_query($conn, "SELECT doc_no FROM sales_documents WHERE user_id={$user_id} AND doc_type='{$type}' AND custom_no=1 ORDER BY id DESC LIMIT 1"));
    if (!$row) return '';
    $next = (string)$row[0];
    $check = mysqli_prepare($conn, 'SELECT 1 FROM sales_documents WHERE user_id=? AND doc_no=? LIMIT 1');
    for ($try = 0; $try < 500; $try++) {
        $next = custom_doc_no_increment($next);
        mysqli_stmt_bind_param($check, 'is', $user_id, $next);
        mysqli_stmt_execute($check);
        if (!mysqli_fetch_row(mysqli_stmt_get_result($check))) return $next;
    }
    return '';
}

function custom_doc_no_enabled($conn, $user_id)
{
    custom_doc_no_schema($conn);
    $row = mysqli_fetch_row(mysqli_query($conn, 'SELECT custom_doc_no FROM users WHERE id=' . (int)$user_id . ' LIMIT 1'));
    return (int)($row[0] ?? 0) === 1;
}

function custom_doc_no_save($conn, $user_id, $on)
{
    custom_doc_no_schema($conn);
    $value = $on ? 1 : 0;
    $user_id = (int)$user_id;
    $stmt = mysqli_prepare($conn, 'UPDATE users SET custom_doc_no=? WHERE id=?');
    mysqli_stmt_bind_param($stmt, 'ii', $value, $user_id);
    return mysqli_stmt_execute($stmt);
}

function custom_doc_no_clean($value)
{
    return strtoupper(trim((string)$value));
}

// '' when the number can be used, otherwise the reason. Letters, numbers, - _ / . only (it is
// printed as a barcode), at most $max characters.
function custom_doc_no_problem($value, $max, $label)
{
    if ($value === '') return '';
    if (strlen($value) > $max || !preg_match('/^[A-Z0-9][A-Z0-9_\/.\-]*$/', $value)) {
        return $label . ' may contain only letters, numbers, - _ / . (at most ' . (int)$max . ' characters).';
    }
    return '';
}

function custom_doc_no_input_html($label, $name, $value = '', $max = 40, $class = 'input-group ml-md-2', $placeholder = 'Optional')
{
    // The number is written in capitals; the "Optional" hint stays as it is.
    return '<style>.cdn-input::placeholder{text-transform:none}</style><div class="' . htmlspecialchars($class) . '" style="max-width:260px">
            <div class="input-group-prepend"><span class="input-group-text">' . htmlspecialchars($label) . '</span></div>
            <input type="text" name="' . htmlspecialchars($name) . '" maxlength="' . (int)$max . '" class="form-control text-uppercase cdn-input" placeholder="' . htmlspecialchars($placeholder) . '" autocomplete="off" pattern="[A-Za-z0-9][A-Za-z0-9_\/.\-]*" title="Letters, numbers, - _ / ." value="' . htmlspecialchars((string)$value) . '">
        </div>';
}
