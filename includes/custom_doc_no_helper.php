<?php
/*
 * "Use customized Bill No. as auto Invoice No." (Admin → Invoice Settings), Inactive by default.
 * Active: Create Invoice gets a Bill No. box right of PO No.; a value there (101) becomes the invoice's
 * number "Bill-101" (and so its barcode) in place of the auto INV-… number. Empty: the auto number as before.
 * Quotation / Challan get a Quotation No. / Challan No. box the same way (empty: QT-/DC- number).
 */

function custom_doc_no_schema($conn)
{
    if (!schema_once('custom_doc_no_column')) return;
    $result = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'custom_doc_no'");
    if ($result && mysqli_num_rows($result) === 0) {
        mysqli_query($conn, "ALTER TABLE users ADD COLUMN custom_doc_no TINYINT(1) NOT NULL DEFAULT 0");
    }
    // An invoice numbered from a Bill No. (saved as "Bill-101").
    $result = mysqli_query($conn, "SHOW COLUMNS FROM invoices LIKE 'custom_bill_no'");
    if ($result && mysqli_num_rows($result) === 0) {
        mysqli_query($conn, "ALTER TABLE invoices ADD COLUMN custom_bill_no TINYINT(1) NOT NULL DEFAULT 0");
    }
    // A quotation / challan numbered from the box (so the next ones count on from it).
    $table = mysqli_query($conn, "SHOW TABLES LIKE 'sales_documents'");
    if ($table && mysqli_num_rows($table) > 0) {
        $result = mysqli_query($conn, "SHOW COLUMNS FROM sales_documents LIKE 'custom_no'");
        if ($result && mysqli_num_rows($result) === 0) {
            mysqli_query($conn, "ALTER TABLE sales_documents ADD COLUMN custom_no TINYINT(1) NOT NULL DEFAULT 0");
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
    $row = mysqli_fetch_row(mysqli_query($conn, 'SELECT invoice_no FROM invoices WHERE user_id=' . (int)$user_id . ' AND custom_bill_no=1 ORDER BY id DESC LIMIT 1'));
    if (!$row) return '';
    $next = preg_replace('/^BILL-/i', '', (string)$row[0]);
    $check = mysqli_prepare($conn, 'SELECT (SELECT COUNT(*) FROM invoices WHERE invoice_no=?) + (SELECT COUNT(*) FROM transactions WHERE txn_no=?)');
    for ($try = 0; $try < 500; $try++) {
        $next = custom_doc_no_increment($next);
        $full = 'Bill-' . $next;
        mysqli_stmt_bind_param($check, 'ss', $full, $full);
        mysqli_stmt_execute($check);
        if ((int)(mysqli_fetch_row(mysqli_stmt_get_result($check))[0] ?? 0) === 0) return $next;
    }
    return '';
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
