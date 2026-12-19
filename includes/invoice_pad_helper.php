<?php

/*
 * Invoice Settings (Print Invoice page, General A4 print): the invoice can be printed on the
 * company's own pad image (fitted to the whole A4 sheet) instead of the normal header, and
 * images (seal, signature, stamp…) can be placed anywhere on the sheet by mouse.
 * The space kept clear of the pad's printed parts is Pad Print's Writing space.
 * Quotation and Delivery Challan prints have the same tools with their own settings ($kind).
 */

require_once __DIR__ . '/printing_helper.php';
require_once __DIR__ . '/pad_print_helper.php';

const INVOICE_PAD_MAX_OBJECTS = 10;
// partner: the Partner Ledger print (its shared link shows the same settings).
const INVOICE_PAD_KINDS = ['invoice', 'quotation', 'challan', 'purchase', 'partner'];

function invoice_pad_kind($kind)
{
    return in_array($kind, INVOICE_PAD_KINDS, true) ? $kind : 'invoice';
}

// Columns {kind}_pad_file / _objects / _stamps / _boxes on users.
function invoice_pad_ensure_columns($conn, $kind = 'invoice')
{
    static $done = [];
    $kind = invoice_pad_kind($kind);
    if (isset($done[$kind])) return;
    $done[$kind] = true;
    foreach (["{$kind}_pad_file" => "VARCHAR(255) NOT NULL DEFAULT ''", "{$kind}_pad_objects" => 'TEXT NULL', "{$kind}_pad_stamps" => 'TEXT NULL', "{$kind}_pad_boxes" => 'MEDIUMTEXT NULL'] as $column => $definition) {
        $result = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE '{$column}'");
        if ($result && mysqli_num_rows($result) === 0) {
            mysqli_query($conn, "ALTER TABLE users ADD COLUMN {$column} {$definition}");
        }
    }
}

// file ('' = normal invoice header), url, objects, and the clear spaces (mm) from Pad Print.
function invoice_pad_settings($conn, $company_id, $kind = 'invoice')
{
    $kind = invoice_pad_kind($kind);
    invoice_pad_ensure_columns($conn, $kind);
    $company_id = (int)$company_id;
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT {$kind}_pad_file AS f, {$kind}_pad_objects AS o, {$kind}_pad_stamps AS s, {$kind}_pad_boxes AS b FROM users WHERE id={$company_id} LIMIT 1")) ?: [];
    $file = basename((string)($row['f'] ?? ''));
    if ($file !== '' && (strpos($file, $kind . '-pad-' . $company_id . '-') !== 0 || !is_file(printing_upload_dir_path() . '/' . $file))) $file = '';
    $objects = json_decode((string)($row['o'] ?? ''), true);
    $space = pad_print_settings($conn, $company_id);
    return [
        'file' => $file,
        'url' => $file !== '' ? printing_file_url($file) : '',
        'kind' => $kind,
        'objects' => invoice_pad_clean_objects($company_id, is_array($objects) ? $objects : [], $kind),
        // Moveable text (T): [x, y, w, html] in mm, cleaned as on Pad Print.
        'boxes' => pad_print_clean_boxes((string)($row['b'] ?? '')),
        'stamps' => invoice_pad_clean_stamps(json_decode((string)($row['s'] ?? ''), true)),
        'top' => $space['top'],
        'bottom' => $space['bottom'],
        'side' => $space['side'],
    ];
}

// The company's uploaded invoice pads, newest first: [file, url].
function invoice_pad_recent_files($company_id, $kind = 'invoice')
{
    $files = glob(printing_upload_dir_path() . '/' . invoice_pad_kind($kind) . '-pad-' . (int)$company_id . '-*') ?: [];
    usort($files, fn($a, $b) => filemtime($b) <=> filemtime($a));
    return array_map(fn($path) => ['file' => basename($path), 'url' => printing_file_url(basename($path))], $files);
}

// Saves the pad in use ('' = normal header); the last 3 uploaded pads stay to choose from.
function invoice_pad_save_file($conn, $company_id, $file, $kind = 'invoice')
{
    $kind = invoice_pad_kind($kind);
    invoice_pad_ensure_columns($conn, $kind);
    $company_id = (int)$company_id;
    $file = basename((string)$file);
    if ($file !== '' && !in_array($file, array_column(invoice_pad_recent_files($company_id, $kind), 'file'), true)) return false;
    $stmt = mysqli_prepare($conn, "UPDATE users SET {$kind}_pad_file=? WHERE id=?");
    mysqli_stmt_bind_param($stmt, 'si', $file, $company_id);
    $ok = mysqli_stmt_execute($stmt);
    if ($ok) {
        foreach (array_slice(invoice_pad_recent_files($company_id, $kind), 3) as $old) {
            if ($old['file'] !== $file) @unlink(printing_upload_dir_path() . '/' . $old['file']);
        }
    }
    return $ok;
}

// Objects: [file, x, y, w] in mm from the sheet's top-left; only the company's own images that exist.
function invoice_pad_clean_objects($company_id, array $list, $kind = 'invoice')
{
    $clean = [];
    $prefix = invoice_pad_kind($kind) . '-object-' . (int)$company_id . '-';
    foreach ($list as $item) {
        if (!is_array($item)) continue;
        $file = basename((string)($item['file'] ?? ''));
        if (strpos($file, $prefix) !== 0 || !is_file(printing_upload_dir_path() . '/' . $file)) continue;
        $num = fn($key, $min, $max, $default) => round(max($min, min($max, is_numeric($item[$key] ?? null) ? (float)$item[$key] : $default)), 1);
        $clean[] = [
            'file' => $file,
            'url' => printing_file_url($file),
            'x' => $num('x', -100, 400, 85),
            'y' => $num('y', -100, 600, 120),
            'w' => $num('w', 5, 400, 40),
        ];
        if (count($clean) >= INVOICE_PAD_MAX_OBJECTS) break;
    }
    return $clean;
}

// Saves the objects; images taken off the invoice leave the folder.
function invoice_pad_objects_save($conn, $company_id, array $list, $kind = 'invoice')
{
    $kind = invoice_pad_kind($kind);
    invoice_pad_ensure_columns($conn, $kind);
    $company_id = (int)$company_id;
    $clean = invoice_pad_clean_objects($company_id, $list, $kind);
    $json = json_encode(array_map(fn($o) => ['file' => $o['file'], 'x' => $o['x'], 'y' => $o['y'], 'w' => $o['w']], $clean));
    $stmt = mysqli_prepare($conn, "UPDATE users SET {$kind}_pad_objects=? WHERE id=?");
    mysqli_stmt_bind_param($stmt, 'si', $json, $company_id);
    mysqli_stmt_execute($stmt);
    $keep = array_column($clean, 'file');
    foreach (glob(printing_upload_dir_path() . '/' . $kind . '-object-' . $company_id . '-*') ?: [] as $path) {
        if (!in_array(basename($path), $keep, true)) @unlink($path);
    }
    return $clean;
}

/*
 * Company seal and PAID seal (from Printing Option): once moved by mouse they keep their own
 * place and width on the sheet: ['seal' => [x, y, w], 'paid' => [x, y, w]] in mm.
 */
function invoice_pad_clean_stamps($list)
{
    $clean = [];
    if (!is_array($list)) return $clean;
    // title: the Sales Invoice block (no, date, barcode); status: the Paid / Due badge (x, y: their
    // shift from their own place).
    // header: the header banner (shifted like title, w = its width).
    // company: the company header (logo, name, address), scaled like title.
    // sign1-3: the signature lines; thanks: the thank-you note with Powered by; powered: Powered by
    // alone (Quotation / Challan).
    // scm: the SCM Name box of an invoice made from a challan; summary: the price block (Net Amount,
    // Paid, Due… / Grand Total); items: the products table (SL, Product, Qty…).
    foreach (['seal', 'paid', 'title', 'status', 'header', 'company', 'sign1', 'sign2', 'sign3', 'thanks', 'powered', 'hline', 'billto', 'box2', 'scm', 'summary', 'items'] as $key) {
        $item = $list[$key] ?? null;
        if (!is_array($item)) continue;
        $num = fn($k, $min, $max, $default) => round(max($min, min($max, is_numeric($item[$k] ?? null) ? (float)$item[$k] : $default)), 1);
        $clean[$key] = ['x' => $num('x', in_array($key, ['seal', 'paid'], true) ? -100 : -200, 400, 40), 'y' => $num('y', in_array($key, ['seal', 'paid'], true) ? -100 : -300, 600, 200), 'w' => $num('w', 5, 400, 30)];
    }
    // heading_off: the print's heading (Sales Invoice, Quotation, Purchase…) is removed; its date,
    // number and barcode stay.
    if (!empty($list['heading_off'])) {
        $clean['heading_off'] = 1;
    }
    // hline_off / scm_off / sign1-3_off / to_*_off: the line under the header, the SCM Name box, a
    // signature (with its line), the Name / Phone / Address line of the Deliver To box, removed with ×.
    // bt_*: a line of the invoice's Bill To box (PO Name, PO No, PR No, Phone, Address); status: the
    // Paid / Due badge; sum_*: a row of the price block (Net Amount, Previous Due, Total, Received,
    // Return, Paid, Due).
    foreach (['hline', 'scm', 'sign1', 'sign2', 'sign3', 'to_name', 'to_phone', 'to_address', 'bt_po_name', 'bt_po_no', 'bt_pr_no', 'bt_phone', 'bt_address', 'status', 'sum_net', 'sum_prev', 'sum_total', 'sum_received', 'sum_return', 'sum_paid', 'sum_due', 'sum_subtotal', 'sum_line', 'sum_grand'] as $key) {
        if (!empty($list[$key . '_off'])) {
            $clean[$key . '_off'] = 1;
        }
    }
    // bill_style: Sales Invoice printed in the Bill layout (Bill No / Buyer / Quantity-Description
    // grid / Transportation…Total Due / Received By), see sales/print_invoice_bill_style.php.
    if (!empty($list['bill_style'])) {
        $clean['bill_style'] = 1;
    }
    // net_only: the Sales Invoice prints only the Total Amount (the total with its charges): no
    // Previous Due, Paid, Due rows or Paid / Due badge. Print only; the ledger is not changed.
    if (!empty($list['net_only'])) {
        $clean['net_only'] = 1;
    }
    return $clean;
}

function invoice_pad_stamps_save($conn, $company_id, $list, $kind = 'invoice')
{
    $kind = invoice_pad_kind($kind);
    invoice_pad_ensure_columns($conn, $kind);
    $company_id = (int)$company_id;
    $clean = invoice_pad_clean_stamps($list);
    $json = $clean ? json_encode($clean) : '';
    $stmt = mysqli_prepare($conn, "UPDATE users SET {$kind}_pad_stamps=? WHERE id=?");
    mysqli_stmt_bind_param($stmt, 'si', $json, $company_id);
    mysqli_stmt_execute($stmt);
    return $clean;
}

function invoice_pad_boxes_save($conn, $company_id, $list, $kind = 'invoice')
{
    $kind = invoice_pad_kind($kind);
    invoice_pad_ensure_columns($conn, $kind);
    $company_id = (int)$company_id;
    $clean = pad_print_clean_boxes($list);
    $json = $clean ? json_encode($clean, JSON_UNESCAPED_UNICODE) : '';
    $stmt = mysqli_prepare($conn, "UPDATE users SET {$kind}_pad_boxes=? WHERE id=?");
    mysqli_stmt_bind_param($stmt, 'si', $json, $company_id);
    mysqli_stmt_execute($stmt);
    return $clean;
}

function invoice_pad_can_edit()
{
    return is_admin_user() || (is_manager_user() && manager_has_permission('admin'));
}

// Traditional Style's Bill No: each invoice's serial number in the company (by creation order):
// [invoice id => number]. With $invoice_id, only that invoice's number (int).
function invoice_bill_no_map($conn, $company_id, $invoice_id = 0)
{
    $company_id = (int)$company_id;
    if ((int)$invoice_id > 0) {
        $stmt = mysqli_prepare($conn, 'SELECT COUNT(*) FROM invoices WHERE user_id=? AND id<=?');
        $invoice_id = (int)$invoice_id;
        mysqli_stmt_bind_param($stmt, 'ii', $company_id, $invoice_id);
        mysqli_stmt_execute($stmt);
        return (int)(mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0] ?? 0);
    }
    $map = [];
    $number = 0;
    $result = mysqli_query($conn, "SELECT id FROM invoices WHERE user_id={$company_id} ORDER BY id");
    while ($result && ($row = mysqli_fetch_row($result))) {
        $map[(int)$row[0]] = ++$number;
    }
    return $map;
}
