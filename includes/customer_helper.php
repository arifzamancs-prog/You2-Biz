<?php

// Inventory & Sales, Fashion retail and Restaurant & Cafe use the You2 Wallet
// customer module (customers/simple/): a required Customer ID (CUS-0001),
// Ledger and Print Ledger. Other company types keep the full Biz module.
function customer_uses_wallet_module()
{
    $type = function_exists('normalize_company_type')
        ? normalize_company_type($_SESSION['company_type'] ?? '')
        : (string)($_SESSION['company_type'] ?? '');

    return in_array($type, ['Stock Product', 'Fashion house', 'Restaurant & Cafe'], true);
}

// The Wallet-style page to load instead, or '' for the full Biz module. The caller
// requires it at file level so the page keeps the global $conn, header and footer.
function customer_wallet_module_page($page)
{
    return customer_uses_wallet_module() ? __DIR__ . '/../customers/simple/' . basename($page) : '';
}

function customer_has_transactions($conn, $customer_id, $user_id)
{
    $customer_id = (int)$customer_id;
    $user_id = (int)$user_id;

    if($customer_id <= 0 || $user_id <= 0){
        return false;
    }

    foreach(['invoices', 'customer_payments', 'customer_opening_dues', 'booking_invoices'] as $table){
        $table_result = mysqli_query($conn, "SHOW TABLES LIKE '" . $table . "'");
        if(!$table_result || mysqli_num_rows($table_result) === 0){
            continue;
        }

        $stmt = mysqli_prepare(
            $conn,
            "SELECT id FROM " . $table . " WHERE customer_id=? AND user_id=? LIMIT 1"
        );

        if(!$stmt){
            continue;
        }

        mysqli_stmt_bind_param($stmt, 'ii', $customer_id, $user_id);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);

        if($result && mysqli_num_rows($result) > 0){
            return true;
        }
    }

    return false;
}

// Customer Note: an optional note kept with the customer (Add / Edit Customer), shown
// under the name on the Customer list (see contact_note_helper.php).
require_once __DIR__ . '/contact_note_helper.php';

function ensure_customer_note_column($conn)
{
    ensure_contact_note_column($conn, 'customers', 'customer_note');
}

// Customer form: Company Name and T&T No. (land phone), both optional.
function ensure_customer_company_columns($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    foreach (['company_name' => 'VARCHAR(150) NULL', 'tnt_no' => 'VARCHAR(40) NULL'] as $column => $type) {
        $exists = mysqli_query($conn, "SHOW COLUMNS FROM customers LIKE '{$column}'");
        if ($exists && mysqli_num_rows($exists) === 0) mysqli_query($conn, "ALTER TABLE customers ADD COLUMN {$column} {$type}");
    }
}

// Company Name / T&T No. from the form: trimmed; T&T keeps only digits, spaces and + - ( ).
function customer_company_from_post()
{
    $company = mb_substr(trim(preg_replace('/\s+/', ' ', (string)($_POST['company_name'] ?? ''))), 0, 150);
    $tnt = mb_substr(trim(preg_replace('/[^0-9+\-() ]/', '', (string)($_POST['tnt_no'] ?? ''))), 0, 40);
    return [$company, $tnt];
}

function customer_note_field_html($note)
{
    return contact_note_field_html('customer_note', $note, 'Write a note about this customer');
}

function customer_note_from_post()
{
    return contact_note_from_post('customer_note');
}
