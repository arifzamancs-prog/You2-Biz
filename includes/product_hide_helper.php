<?php
/*
 * Product → Status "Hide from list" (products.status = 'hidden'). Chosen on Edit Product with a
 * warning and the company admin's password. A hidden product is left out of every list and
 * picker: Products, stock pages, dashboard counts, Create Invoice, Purchase, Partner Shop,
 * Quotation… (those already take only Active products). Old invoices, purchases and ledgers keep
 * showing its name. Products → "Hidden products" lists them, to bring one back (Edit → Active).
 */

require_once __DIR__ . '/schema_cache_helper.php';

function product_hide_schema($conn)
{
    if (!schema_once('product_hide_status')) return;
    $column = mysqli_fetch_assoc(mysqli_query($conn, "SHOW COLUMNS FROM products LIKE 'status'"));
    if ($column && stripos((string)$column['Type'], "'hidden'") === false) {
        mysqli_query($conn, "ALTER TABLE products MODIFY status ENUM('active','inactive','hidden') NULL DEFAULT 'active'");
    }
}

// " AND …" leaving hidden products out ($alias: the products table alias, '' for none).
function product_not_hidden_sql($alias = 'p')
{
    $column = ($alias !== '' ? $alias . '.' : '') . 'status';
    return " AND COALESCE({$column}, 'active')<>'hidden'";
}

// The company admin's own login password (the one a hide needs).
function product_hide_password_ok($conn, $company_id, $password)
{
    $password = (string)$password;
    if ($password === '') return false;
    $company_id = (int)$company_id;
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT password FROM users WHERE id={$company_id} AND role='admin' LIMIT 1"));
    return $row && password_verify($password, (string)$row['password']);
}
