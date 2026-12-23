<?php
/*
 * Invoice PO No. (optional): a box right of Scan barcode on Create Invoice (and on Edit Invoice).
 * When filled, the invoice print shows "PO No." under Phone in Bill To; empty, no line at all.
 * PO Name (optional), left of PO No., works the same way (its line above PO No.).
 */

function invoice_po_schema($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    $column = mysqli_query($conn, "SHOW COLUMNS FROM invoices LIKE 'po_no'");
    if ($column && mysqli_num_rows($column) === 0) {
        mysqli_query($conn, "ALTER TABLE invoices ADD COLUMN po_no VARCHAR(100) NOT NULL DEFAULT ''");
    }
    $column = mysqli_query($conn, "SHOW COLUMNS FROM invoices LIKE 'po_name'");
    if ($column && mysqli_num_rows($column) === 0) {
        mysqli_query($conn, "ALTER TABLE invoices ADD COLUMN po_name VARCHAR(100) NOT NULL DEFAULT ''");
    }
}

function invoice_po_name_input_html($value = '')
{
    return '<div class="input-group ml-md-2" style="max-width:260px">
            <div class="input-group-prepend"><span class="input-group-text">PO Name</span></div>
            <input type="text" name="po_name" maxlength="100" class="form-control" placeholder="Optional" autocomplete="off" value="' . htmlspecialchars((string)$value) . '">
        </div>';
}

function invoice_po_name_save($conn, $user_id, $invoice_id, $value)
{
    invoice_po_schema($conn);
    $value = invoice_po_clean($value);
    $user_id = (int)$user_id;
    $invoice_id = (int)$invoice_id;
    $stmt = mysqli_prepare($conn, 'UPDATE invoices SET po_name=? WHERE id=? AND user_id=?');
    mysqli_stmt_bind_param($stmt, 'sii', $value, $invoice_id, $user_id);
    return mysqli_stmt_execute($stmt);
}

function invoice_po_name_get($conn, $user_id, $invoice_id)
{
    invoice_po_schema($conn);
    $row = mysqli_fetch_row(mysqli_query($conn, 'SELECT po_name FROM invoices WHERE id=' . (int)$invoice_id . ' AND user_id=' . (int)$user_id . ' LIMIT 1'));
    return trim((string)($row[0] ?? ''));
}

function invoice_po_clean($value)
{
    return mb_substr(trim((string)$value), 0, 100);
}

function invoice_po_input_html($value = '')
{
    return '<div class="input-group ml-md-2" style="max-width:260px">
            <div class="input-group-prepend"><span class="input-group-text">PO No.</span></div>
            <input type="text" name="po_no" maxlength="100" class="form-control" placeholder="Optional" autocomplete="off" value="' . htmlspecialchars((string)$value) . '">
        </div>';
}

function invoice_po_save($conn, $user_id, $invoice_id, $value)
{
    invoice_po_schema($conn);
    $value = invoice_po_clean($value);
    $user_id = (int)$user_id;
    $invoice_id = (int)$invoice_id;
    $stmt = mysqli_prepare($conn, 'UPDATE invoices SET po_no=? WHERE id=? AND user_id=?');
    mysqli_stmt_bind_param($stmt, 'sii', $value, $invoice_id, $user_id);
    return mysqli_stmt_execute($stmt);
}

function invoice_po_get($conn, $user_id, $invoice_id)
{
    invoice_po_schema($conn);
    $row = mysqli_fetch_row(mysqli_query($conn, 'SELECT po_no FROM invoices WHERE id=' . (int)$invoice_id . ' AND user_id=' . (int)$user_id . ' LIMIT 1'));
    return trim((string)($row[0] ?? ''));
}
