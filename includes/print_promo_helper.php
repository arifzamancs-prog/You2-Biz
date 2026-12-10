<?php

// Promotional / special message printed at the bottom of the sales invoice, just above
// "Thank you". A company setting (Printing Option), Inactive by default.

const PRINT_PROMO_MAX_LENGTH = 300;

function print_promo_ensure_columns($conn)
{
    static $done = false;

    if($done){
        return;
    }

    $done = true;

    if(function_exists('schema_once') && !schema_once('print_promo_columns')){
        return;
    }

    $columns = [
        'print_promo_status' => "ALTER TABLE users ADD COLUMN print_promo_status VARCHAR(20) NOT NULL DEFAULT 'inactive'",
        'print_promo_message' => "ALTER TABLE users ADD COLUMN print_promo_message TEXT NULL",
    ];

    foreach($columns as $column => $alter_sql){
        $result = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE '{$column}'");

        if($result && mysqli_num_rows($result) === 0){
            mysqli_query($conn, $alter_sql);
        }
    }
}

// ['status' => 'active'|'inactive', 'message' => text] for the logged-in company.
function print_promo_settings($conn)
{
    $settings = ['status' => 'inactive', 'message' => ''];
    $company_id = (int)($_SESSION['user_id'] ?? 0);

    if($company_id <= 0){
        return $settings;
    }

    print_promo_ensure_columns($conn);
    $result = mysqli_query($conn, "SELECT print_promo_status, print_promo_message FROM users WHERE id={$company_id} LIMIT 1");
    $row = $result ? mysqli_fetch_assoc($result) : null;

    if($row){
        $settings['status'] = ($row['print_promo_status'] ?? '') === 'active' ? 'active' : 'inactive';
        $settings['message'] = (string)($row['print_promo_message'] ?? '');
    }

    return $settings;
}

function save_print_promo_settings($conn, $status, $message)
{
    $company_id = (int)($_SESSION['user_id'] ?? 0);

    if($company_id <= 0){
        return false;
    }

    print_promo_ensure_columns($conn);
    $status = $status === 'active' ? 'active' : 'inactive';
    $message = mb_substr(trim(str_replace("\r\n", "\n", (string)$message)), 0, PRINT_PROMO_MAX_LENGTH);
    $stmt = mysqli_prepare($conn, 'UPDATE users SET print_promo_status=?, print_promo_message=? WHERE id=?');

    if(!$stmt){
        return false;
    }

    mysqli_stmt_bind_param($stmt, 'ssi', $status, $message, $company_id);

    return mysqli_stmt_execute($stmt);
}

// The bordered, centered message box for a print, or '' when it is off or empty.
// $compact: smaller type for thermal (POS) receipts.
function print_promo_html($conn, $compact = false)
{
    $settings = print_promo_settings($conn);

    if($settings['status'] !== 'active' || trim($settings['message']) === ''){
        return '';
    }

    $style = $compact
        ? 'border:1px solid #000;border-radius:3px;padding:4px 6px;margin:6px 0;text-align:center;font-size:11px;line-height:1.3;color:#000;word-wrap:break-word;overflow-wrap:anywhere'
        : 'border:1px solid #000;border-radius:4px;padding:8px 12px;margin:10px 0;text-align:center;font-size:13px;line-height:1.4;color:#000;word-wrap:break-word;overflow-wrap:anywhere;page-break-inside:avoid';

    return '<div class="print-promo-message" style="' . $style . '">' . nl2br(htmlspecialchars($settings['message'])) . '</div>';
}

// VAT registration number printed under the company contact on invoices.
// A company setting (Printing Option), Inactive by default.
const PRINT_VAT_MAX_LENGTH = 50;

function print_vat_ensure_columns($conn)
{
    static $done = false;
    if($done){
        return;
    }
    $done = true;
    if(function_exists('schema_once') && !schema_once('print_vat_columns')){
        return;
    }
    $columns = [
        'print_vat_status' => "ALTER TABLE users ADD COLUMN print_vat_status VARCHAR(20) NOT NULL DEFAULT 'inactive'",
        'print_vat_reg_no' => "ALTER TABLE users ADD COLUMN print_vat_reg_no VARCHAR(50) NOT NULL DEFAULT ''",
    ];
    foreach($columns as $column => $alter_sql){
        $result = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE '{$column}'");
        if($result && mysqli_num_rows($result) === 0){
            mysqli_query($conn, $alter_sql);
        }
    }
}

// ['status' => 'active'|'inactive', 'reg_no' => text] for the logged-in company.
function print_vat_settings($conn)
{
    $settings = ['status' => 'inactive', 'reg_no' => ''];
    $company_id = (int)($_SESSION['user_id'] ?? 0);
    if($company_id <= 0){
        return $settings;
    }
    print_vat_ensure_columns($conn);
    $result = mysqli_query($conn, "SELECT print_vat_status, print_vat_reg_no FROM users WHERE id={$company_id} LIMIT 1");
    $row = $result ? mysqli_fetch_assoc($result) : null;
    if($row){
        $settings['status'] = ($row['print_vat_status'] ?? '') === 'active' ? 'active' : 'inactive';
        $settings['reg_no'] = (string)($row['print_vat_reg_no'] ?? '');
    }
    return $settings;
}

function save_print_vat_settings($conn, $status, $reg_no)
{
    $company_id = (int)($_SESSION['user_id'] ?? 0);
    if($company_id <= 0){
        return false;
    }
    print_vat_ensure_columns($conn);
    $status = $status === 'active' ? 'active' : 'inactive';
    $reg_no = mb_substr(trim(preg_replace('/\s+/', ' ', (string)$reg_no)), 0, PRINT_VAT_MAX_LENGTH);
    $stmt = mysqli_prepare($conn, 'UPDATE users SET print_vat_status=?, print_vat_reg_no=? WHERE id=?');
    if(!$stmt){
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'ssi', $status, $reg_no, $company_id);
    return mysqli_stmt_execute($stmt);
}

// "VAT Reg. No: 000123456-0101", or '' when it is off or empty.
function print_vat_text($conn)
{
    $settings = print_vat_settings($conn);
    if($settings['status'] !== 'active' || trim($settings['reg_no']) === ''){
        return '';
    }
    return 'VAT Reg. No: ' . trim($settings['reg_no']);
}

// Closing line printed at the bottom of invoices ("Thank you for your cooperation." by default).
const PRINT_THANKS_DEFAULT = 'Thank you for your cooperation.';
const PRINT_THANKS_MAX_LENGTH = 150;

function print_thanks_ensure_column($conn)
{
    static $done = false;
    if($done){
        return;
    }
    $done = true;
    if(function_exists('schema_once') && !schema_once('print_thanks_column')){
        return;
    }
    $result = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'print_thanks_text'");
    if($result && mysqli_num_rows($result) === 0){
        mysqli_query($conn, "ALTER TABLE users ADD COLUMN print_thanks_text VARCHAR(150) NOT NULL DEFAULT ''");
    }
}

// The saved custom text ('' = use the default).
function print_thanks_custom_text($conn)
{
    $company_id = (int)($_SESSION['user_id'] ?? 0);
    if($company_id <= 0){
        return '';
    }
    print_thanks_ensure_column($conn);
    $result = mysqli_query($conn, "SELECT print_thanks_text FROM users WHERE id={$company_id} LIMIT 1");
    $row = $result ? mysqli_fetch_assoc($result) : null;
    return trim((string)($row['print_thanks_text'] ?? ''));
}

// Text to print: the company's own text, or the default.
function print_thanks_text($conn)
{
    $text = print_thanks_custom_text($conn);
    return $text !== '' ? $text : PRINT_THANKS_DEFAULT;
}

function save_print_thanks_text($conn, $text)
{
    $company_id = (int)($_SESSION['user_id'] ?? 0);
    if($company_id <= 0){
        return false;
    }
    print_thanks_ensure_column($conn);
    $text = mb_substr(trim(preg_replace('/\s+/', ' ', (string)$text)), 0, PRINT_THANKS_MAX_LENGTH);
    if($text === PRINT_THANKS_DEFAULT){
        $text = ''; // keep following the default (and its translation)
    }
    $stmt = mysqli_prepare($conn, 'UPDATE users SET print_thanks_text=? WHERE id=?');
    if(!$stmt){
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'si', $text, $company_id);
    return mysqli_stmt_execute($stmt);
}

/*
 * Invoice header image: printed on the left of the sales invoice, beside the Invoice No and
 * barcode, when "Company Profile on Invoice Header" is Inactive. One per company.
 */
function print_invoice_header_ensure_column($conn)
{
    static $done = false;
    if($done) return;
    $done = true;
    if(function_exists('schema_once') && !schema_once('print_invoice_header_column')) return;
    $result = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'print_invoice_header_file'");
    if($result && mysqli_num_rows($result) === 0){
        mysqli_query($conn, "ALTER TABLE users ADD COLUMN print_invoice_header_file VARCHAR(255) NOT NULL DEFAULT ''");
    }
}

function print_invoice_header_file($conn)
{
    $company_id = (int)($_SESSION['user_id'] ?? 0);
    if($company_id <= 0) return '';
    print_invoice_header_ensure_column($conn);
    $result = mysqli_query($conn, "SELECT print_invoice_header_file FROM users WHERE id={$company_id} LIMIT 1");
    $row = $result ? mysqli_fetch_assoc($result) : null;
    return basename((string)($row['print_invoice_header_file'] ?? ''));
}

// URL of the header image, or '' when there is none.
function print_invoice_header_url($conn)
{
    $file = print_invoice_header_file($conn);
    return $file !== '' && function_exists('printing_file_url') ? printing_file_url($file) : '';
}

// Fits the header image of any size on the left, in the same row as whatever the right side holds
// (title, Invoice No, barcode, dates). Its box is the width left over beside that block and as tall
// as the block (between $min_mm and $max_mm); the image is fitted inside it without stretching.
function print_invoice_header_fit_script($slot, $row, $right, $min_mm = 30, $max_mm = 45)
{
    return '<script>(function(){'
        . 'var mm=96/25.4;'
        . 'function fit(){var slot=document.querySelector(' . json_encode($slot) . '),row=document.querySelector(' . json_encode($row) . ');'
        . 'if(!slot||!row)return;var right=row.querySelector(' . json_encode($right) . ');'
        . 'var rightH=right?right.getBoundingClientRect().height:0;'
        . 'slot.style.height=Math.min(' . (float)$max_mm . '*mm,Math.max(' . (float)$min_mm . '*mm,rightH))+"px";}'
        . 'if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",fit);else fit();'
        . 'window.addEventListener("load",fit);'
        . '})();</script>';
}

// Saves the header file name. The company keeps only one header: the previous file is
// deleted from the folder when it is replaced or removed ('' = remove).
function save_print_invoice_header_file($conn, $filename)
{
    $company_id = (int)($_SESSION['user_id'] ?? 0);
    if($company_id <= 0) return false;
    print_invoice_header_ensure_column($conn);
    $filename = basename((string)$filename);
    $old = print_invoice_header_file($conn);
    $stmt = mysqli_prepare($conn, 'UPDATE users SET print_invoice_header_file=? WHERE id=?');
    if(!$stmt) return false;
    mysqli_stmt_bind_param($stmt, 'si', $filename, $company_id);
    if(!mysqli_stmt_execute($stmt)) return false;
    if($old !== '' && $old !== $filename && strpos($old, 'invoice-header-' . $company_id . '-') === 0 && function_exists('printing_upload_dir_path')){
        $path = printing_upload_dir_path() . '/' . $old;
        if(is_file($path)) @unlink($path);
    }
    return true;
}
