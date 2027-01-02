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
// distribution: the Wholesale Distribution sheet print (Daily Work Report).
const INVOICE_PAD_KINDS = ['invoice', 'quotation', 'challan', 'purchase', 'partner', 'distribution'];

function invoice_pad_kind($kind)
{
    return in_array($kind, INVOICE_PAD_KINDS, true) ? $kind : 'invoice';
}

// Columns {kind}_pad_file / _objects / _stamps / _boxes / _history on users.
function invoice_pad_ensure_columns($conn, $kind = 'invoice')
{
    static $done = [];
    $kind = invoice_pad_kind($kind);
    if (isset($done[$kind])) return;
    $done[$kind] = true;
    foreach (["{$kind}_pad_file" => "VARCHAR(255) NOT NULL DEFAULT ''", "{$kind}_pad_objects" => 'TEXT NULL', "{$kind}_pad_stamps" => 'TEXT NULL', "{$kind}_pad_boxes" => 'MEDIUMTEXT NULL', "{$kind}_pad_history" => 'MEDIUMTEXT NULL'] as $column => $definition) {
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
        $in_history = invoice_pad_history_files($conn, $company_id, $kind);
        foreach (array_slice(invoice_pad_recent_files($company_id, $kind), 3) as $old) {
            if ($old['file'] !== $file && !in_array($old['file'], $in_history, true)) @unlink(printing_upload_dir_path() . '/' . $old['file']);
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
    // Images of saved settings in the history stay, so those settings can be brought back.
    $keep = array_merge(array_column($clean, 'file'), invoice_pad_history_files($conn, $company_id, $kind));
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
    // Paid, Due… / Grand Total); items: the products table (SL, Product, Qty…); billsum: the totals
    // block of the Traditional (bill) style.
    foreach (['seal', 'paid', 'title', 'status', 'header', 'company', 'sign1', 'sign2', 'sign3', 'thanks', 'powered', 'hline', 'billto', 'box2', 'scm', 'summary', 'items', 'ctotal', 'billsum', 'billgrid', 'btt', 'btl_customer', 'btv_customer', 'btl_phone', 'btv_phone', 'btl_address', 'btv_address', 'tt_head', 'tt_date', 'tt_no', 'tt_ref', 'tt_bar'] as $key) {
        $item = $list[$key] ?? null;
        if (!is_array($item)) continue;
        $num = fn($k, $min, $max, $default) => round(max($min, min($max, is_numeric($item[$k] ?? null) ? (float)$item[$k] : $default)), 1);
        $clean[$key] = ['x' => $num('x', in_array($key, ['seal', 'paid'], true) ? -100 : -200, 400, 40), 'y' => $num('y', in_array($key, ['seal', 'paid'], true) ? -100 : -300, 600, 200), 'w' => $num('w', 5, 400, 30)];
        // k: a part made shorter / taller only (billgrid: the bill products table): its rows and
        // text scale, so every invoice, long or short, gets the same row size.
        if (is_numeric($item['k'] ?? null)) $clean[$key]['k'] = round(max(0.35, min(1.6, (float)$item['k'])), 3);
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
    // cur: "BDT " before the A4 invoice's amounts (any one × removes them all).
    // btt / btl_* / btv_*: the Bill To title and each label / value (Customer, Phone, Address):
    // moved (their x, y above) and removed with ×.
    // tt_*: the Sales Invoice block's parts (tt_head moved only, it has the heading ×; tt_date,
    // tt_no, tt_ref, tt_bar moved and removed; tt_date_l: "Date :" removed).
    // ctotal: the Challan's "Total items · Total quantity" line (moved, or removed with ×).
    foreach (['hline', 'ctotal', 'scm', 'sign1', 'sign2', 'sign3', 'to_name', 'to_phone', 'to_address', 'bt_po_name', 'bt_po_no', 'bt_pr_no', 'bt_phone', 'bt_address', 'status', 'sum_net', 'sum_prev', 'sum_total', 'sum_received', 'sum_return', 'sum_paid', 'sum_due', 'sum_subtotal', 'sum_line', 'sum_grand', 'cur', 'btt', 'btl_customer', 'btv_customer', 'btl_phone', 'btv_phone', 'btl_address', 'btv_address', 'tt_date', 'tt_date_l', 'tt_no', 'tt_ref', 'tt_bar'] as $key) {
        if (!empty($list[$key . '_off'])) {
            $clean[$key . '_off'] = 1;
        }
    }
    // bill_style: Sales Invoice printed in the Bill layout (Bill No / Buyer / Quantity-Description
    // grid / Transportation…Total Due / Received By), see sales/print_invoice_bill_style.php.
    if (!empty($list['bill_style'])) {
        $clean['bill_style'] = 1;
    }
    // cols: a print table's columns (items: the A4 products table, bill: the Traditional Style grid):
    // {table: {column: {off: 1 (removed with ×), w: width in % of the table}}}.
    if (!empty($list['cols']) && is_array($list['cols'])) {
        foreach (['items', 'bill'] as $table) {
            $cols = $list['cols'][$table] ?? null;
            if (!is_array($cols)) continue;
            foreach (array_slice($cols, 0, 20, true) as $col => $set) {
                if (!is_array($set) || !preg_match('/^[a-z_]{1,20}$/', (string)$col)) continue;
                $one = [];
                if (!empty($set['off'])) $one['off'] = 1;
                if (isset($set['w']) && is_numeric($set['w'])) $one['w'] = round(max(2, min(95, (float)$set['w'])), 2);
                if ($one) $clean['cols'][$table][$col] = $one;
            }
        }
    }
    // net_only: the Sales Invoice prints only the Total Amount (the total with its charges): no
    // Previous Due, Paid, Due rows or Paid / Due badge. Print only; the ledger is not changed.
    if (!empty($list['net_only'])) {
        $clean['net_only'] = 1;
    }
    // save_paper: a print of more than one page uses less paper: the next pages keep only the normal
    // top margin (not page 1's header room) and the foot (signatures) follows the content.
    if (!empty($list['save_paper'])) {
        $clean['save_paper'] = 1;
    }
    // paper: the page size chosen in Invoice Settings (mm). The layout stays as made for its own
    // sheet and is scaled to fit this paper, keeping its proportions.
    if (!empty($list['paper']) && is_array($list['paper']) && is_numeric($list['paper']['w'] ?? null) && is_numeric($list['paper']['h'] ?? null)) {
        $clean['paper'] = ['w' => round(max(50, min(600, (float)$list['paper']['w'])), 1), 'h' => round(max(50, min(900, (float)$list['paper']['h'])), 1)];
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

/*
 * History of saved settings (Reset can bring one back): newest first, the last
 * INVOICE_PAD_HISTORY_MAX saves plus the newest settings from before a reset. Each: at (Y-m-d H:i:s), label (saved / before_reset / before_restore),
 * and the print's settings as stored: file, objects, stamps, boxes.
 */
const INVOICE_PAD_HISTORY_MAX = 3;

function invoice_pad_history($conn, $company_id, $kind = 'invoice')
{
    $kind = invoice_pad_kind($kind);
    invoice_pad_ensure_columns($conn, $kind);
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT {$kind}_pad_history AS h FROM users WHERE id=" . (int)$company_id . " LIMIT 1")) ?: [];
    $list = json_decode((string)($row['h'] ?? ''), true);
    return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
}

// The settings of the print as they are stored now.
function invoice_pad_snapshot($conn, $company_id, $kind = 'invoice')
{
    $kind = invoice_pad_kind($kind);
    invoice_pad_ensure_columns($conn, $kind);
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT {$kind}_pad_file AS f, {$kind}_pad_objects AS o, {$kind}_pad_stamps AS s, {$kind}_pad_boxes AS b FROM users WHERE id=" . (int)$company_id . " LIMIT 1")) ?: [];
    return ['file' => (string)($row['f'] ?? ''), 'objects' => (string)($row['o'] ?? ''), 'stamps' => (string)($row['s'] ?? ''), 'boxes' => (string)($row['b'] ?? '')];
}

// Default settings: no pad, no objects or text, nothing moved (Traditional Style aside).
function invoice_pad_snapshot_is_default(array $snap)
{
    $objects = json_decode($snap['objects'], true);
    $boxes = json_decode($snap['boxes'], true);
    $stamps = json_decode($snap['stamps'], true);
    if (is_array($stamps)) unset($stamps['bill_style']);
    return $snap['file'] === '' && empty($objects) && empty($boxes) && empty($stamps);
}

// Adds the present settings to the history (not when they are the same as the newest entry or
// still the default ones).
function invoice_pad_history_push($conn, $company_id, $kind, $label)
{
    $kind = invoice_pad_kind($kind);
    $snap = invoice_pad_snapshot($conn, $company_id, $kind);
    if (invoice_pad_snapshot_is_default($snap)) return;
    $list = invoice_pad_history($conn, $company_id, $kind);
    $same = function ($a) use ($snap) {
        foreach (['file', 'objects', 'stamps', 'boxes'] as $key) if ((string)($a[$key] ?? '') !== $snap[$key]) return false;
        return true;
    };
    if ($list && $same($list[0])) {
        // The same settings saved again: only the newest entry's time and label change.
        if ($label === 'saved') { $list[0]['at'] = date('Y-m-d H:i:s'); $list[0]['label'] = 'saved'; }
    } else {
        array_unshift($list, ['at' => date('Y-m-d H:i:s'), 'label' => $label] + $snap);
    }
    // Keep the last saves and only the newest settings from before a reset.
    $kept = [];
    $saves = 0;
    $before = 0;
    foreach ($list as $entry) {
        if (($entry['label'] ?? 'saved') === 'saved') {
            if (++$saves > INVOICE_PAD_HISTORY_MAX) continue;
        } elseif (++$before > 1) {
            continue;
        }
        $kept[] = $entry;
    }
    $json = json_encode($kept, JSON_UNESCAPED_UNICODE);
    $stmt = mysqli_prepare($conn, "UPDATE users SET {$kind}_pad_history=? WHERE id=?");
    $company_id = (int)$company_id;
    mysqli_stmt_bind_param($stmt, 'si', $json, $company_id);
    mysqli_stmt_execute($stmt);
}

// Pad and object image files used by the history (kept on disk).
function invoice_pad_history_files($conn, $company_id, $kind = 'invoice')
{
    $files = [];
    foreach (invoice_pad_history($conn, $company_id, $kind) as $entry) {
        if (($entry['file'] ?? '') !== '') $files[] = basename((string)$entry['file']);
        $objects = json_decode((string)($entry['objects'] ?? ''), true);
        foreach (is_array($objects) ? $objects : [] as $object) {
            if (is_array($object) && ($object['file'] ?? '') !== '') $files[] = basename((string)$object['file']);
        }
    }
    return array_values(array_unique($files));
}

// Brings back history entry $index (false when there is none).
function invoice_pad_history_restore($conn, $company_id, $kind, $index)
{
    $kind = invoice_pad_kind($kind);
    $company_id = (int)$company_id;
    $entry = invoice_pad_history($conn, $company_id, $kind)[(int)$index] ?? null;
    if (!$entry) return false;
    $file = basename((string)($entry['file'] ?? ''));
    if ($file !== '' && (strpos($file, $kind . '-pad-' . $company_id . '-') !== 0 || !is_file(printing_upload_dir_path() . '/' . $file))) $file = '';
    $stmt = mysqli_prepare($conn, "UPDATE users SET {$kind}_pad_file=? WHERE id=?");
    mysqli_stmt_bind_param($stmt, 'si', $file, $company_id);
    mysqli_stmt_execute($stmt);
    $objects = json_decode((string)($entry['objects'] ?? ''), true);
    invoice_pad_objects_save($conn, $company_id, is_array($objects) ? $objects : [], $kind);
    invoice_pad_stamps_save($conn, $company_id, json_decode((string)($entry['stamps'] ?? ''), true), $kind);
    invoice_pad_boxes_save($conn, $company_id, (string)($entry['boxes'] ?? '') !== '' ? (string)$entry['boxes'] : '[]', $kind);
    return true;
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
