<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/branch_context_helper.php';
require_once '../includes/custom_doc_no_helper.php';
require_once '../includes/printing_helper.php';
require_once '../includes/branch_helper.php';
require_once '../includes/invoice_posting_helper.php';
require_once '../includes/super_admin_config.php';
require_once '../includes/customer_due_allocation_helper.php';
require_once '../includes/service_warranty_helper.php';
require_once '../includes/invoice_pad_ui.php';
require_once '../includes/sales_document_helper.php';
require_once '../includes/cheque_helper.php';

$user_id = (int)$_SESSION['user_id'];
ensure_invoice_posting_columns($conn);

$invoice_id = isset($_GET['id'])
    ? (int)$_GET['id']
    : 0;
// Create Invoice → preview (the mouse kept on Pay & Print, or Ctrl+P; assets/js/invoice_preview.js):
// the invoice exactly as it will print, made from the form (POST invoice_preview=1). Nothing is
// read from or written to the invoice tables; the customer's balance is the one they have now.
$print_preview = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !empty($_POST['invoice_preview']);
if($print_preview){
    $invoice_id = 0;
    // The print buttons and the pad editor are not part of a preview.
    ob_start(static function ($html) {
        $pos = stripos($html, '</head>');
        return $pos === false ? $html : substr($html, 0, $pos) . '<style>.toolbar,.inv-set,.inv-box-tool,.invoice-pad-panel{display:none!important}</style>' . substr($html, $pos);
    });
}else{
    require_branch_record_access($conn, 'invoices', $invoice_id, 'invoice_list.php');
}

// The preview's invoice row: every column of invoices, filled from the Create Invoice form.
function invoice_print_preview_row($conn, $user_id)
{
    $row = [];
    $fields = mysqli_query($conn, 'SELECT * FROM invoices LIMIT 0');
    foreach(($fields ? mysqli_fetch_fields($fields) : []) as $field) $row[$field->name] = null;
    $customer_id = (int)($_POST['customer_id'] ?? 0);
    $existing = ($_POST['customer_type'] ?? '') !== 'instant' && $customer_id > 0;
    $customer = null;
    if($existing){
        $stmt = mysqli_prepare($conn, 'SELECT customer_name, phone, address, customer_code FROM customers WHERE id=? AND user_id=? LIMIT 1');
        mysqli_stmt_bind_param($stmt, 'ii', $customer_id, $user_id);
        mysqli_stmt_execute($stmt);
        $customer = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: null;
    }
    $total = round((float)($_POST['grand_total'] ?? 0), 2);
    $received = round((float)($_POST['cash_received'] ?? 0), 2);
    $paid = round((float)($_POST['paid_amount'] ?? 0), 2);
    $due = isset($_POST['due_amount']) && $_POST['due_amount'] !== '' ? round((float)$_POST['due_amount'], 2) : round($total - $paid, 2);
    return array_merge($row, [
        'id' => 0,
        'user_id' => (int)$user_id,
        'branch_id' => function_exists('selected_branch_id') ? (int)selected_branch_id($conn, true) : 0,
        'invoice_no' => 'PREVIEW',
        'invoice_date' => date('Y-m-d'),
        'created_at' => date('Y-m-d H:i:s'),
        'customer_id' => $customer ? $customer_id : 0,
        'customer_name' => $customer ? (string)$customer['customer_name'] : (trim((string)($_POST['customer_name'] ?? '')) !== '' ? trim((string)$_POST['customer_name']) : 'Instant Customer'),
        'phone' => $customer ? (string)$customer['phone'] : trim((string)($_POST['customer_phone'] ?? '')),
        'address' => $customer ? (string)$customer['address'] : trim((string)($_POST['customer_address'] ?? '')),
        'customer_code' => $customer ? (string)$customer['customer_code'] : '',
        'total_amount' => $total,
        'paid_amount' => $paid,
        'due_amount' => $due,
        'cash_received' => $received > 0 ? $received : null,
        'cash_return' => $received > 0 ? max(0, round($received - $total, 2)) : 0,
        'payment_status' => $due <= 0.009 ? 'paid' : ($paid > 0.009 ? 'partial' : 'due'),
        'accounting_status' => 'posted',
        'notes' => trim((string)($_POST['notes'] ?? '')),
        'created_by_type' => 'user',
        'created_by_user_id' => (int)($_SESSION['login_user_id'] ?? $user_id),
        'created_by_name' => (string)($_SESSION['login_name'] ?? ''),
    ]);
}
$reload_parent = isset($_GET['reload_parent'])
    ? trim((string)$_GET['reload_parent'])
    : '';
$reload_parent_url = '';

if($reload_parent === 'invoice_list'){
    $reload_parent_url = 'invoice_list.php';
}elseif($reload_parent === 'create'){
    $reload_parent_url = 'create_invoice.php';
}

$sql = "SELECT
            i.*,
            c.phone,
            c.address,
            c.customer_code
        FROM invoices i
        LEFT JOIN customers c
            ON c.id = i.customer_id
        WHERE i.id=?
        AND i.user_id=?";

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param(
    $stmt,
    "ii",
    $invoice_id,
    $user_id
);

mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);
$invoice = $print_preview ? invoice_print_preview_row($conn, $user_id) : mysqli_fetch_assoc($result);

if(!$invoice){
    die("Invoice Not Found");
}

$GLOBALS['printing_branch_context'] = (int)($invoice['branch_id'] ?? 0);

if(invoice_is_pending($invoice)){
    $post_redirect = "post_invoice.php?id=" . $invoice_id;

    if($reload_parent !== ''){
        $post_redirect .= "&reload_parent=" . urlencode($reload_parent);
    }

    header("Location: " . $post_redirect);
    exit;
}

$sale_amount = (float)$invoice['total_amount'];
// Create Invoice (Cash Box): the cash handed over and the change print in place of Paid.
$cash_box_received = isset($invoice['cash_received']) && $invoice['cash_received'] !== null && (float)$invoice['cash_received'] > 0
    ? (float)$invoice['cash_received']
    : null;
$cash_box_return = (float)($invoice['cash_return'] ?? 0);
$cash_paid_amount = (float)$invoice['paid_amount'];
// An exchange invoice is paid partly by the returned goods' credit, not by cash: that part
// already shows as the customer's credit, so it must not be counted again as Paid.
$exchange_credit_amount = 0.0;
try{
    $exchange_column = mysqli_query($conn, "SHOW COLUMNS FROM sales_refunds LIKE 'exchange_invoice_id'");
    if($exchange_column && mysqli_num_rows($exchange_column) > 0){
        $exchange_stmt = mysqli_prepare($conn, 'SELECT COALESCE(SUM(exchange_amount),0) FROM sales_refunds WHERE user_id=? AND exchange_invoice_id=?');
        mysqli_stmt_bind_param($exchange_stmt, 'ii', $user_id, $invoice_id);
        mysqli_stmt_execute($exchange_stmt);
        $exchange_credit_amount = round((float)(mysqli_fetch_row(mysqli_stmt_get_result($exchange_stmt))[0] ?? 0), 2);
    }
}catch(Throwable $e){
    $exchange_credit_amount = 0.0;
}
if($exchange_credit_amount > 0.009){
    $cash_paid_amount = max(0.0, round($cash_paid_amount - $exchange_credit_amount, 2));
}
$customer_balance_before_invoice = 0.0;
$customer_balance_display_base = 0.0;
// E-shop orders are standalone online orders: never carry the customer's earlier balance.
$is_eshop_invoice = trim((string)($invoice['created_by_type'] ?? '')) === 'eshop';
$is_existing_customer_invoice = (int)($invoice['customer_id'] ?? 0) > 0 && !$is_eshop_invoice;
$source_previous_due_payment_total = 0.0;
$source_invoice_payment_total = 0.0;

if($is_existing_customer_invoice){
    $customer_id = (int)$invoice['customer_id'];
    $customer_balance_before_invoice = customer_signed_balance_total(
        $conn,
        $user_id,
        $customer_id,
        $invoice_id
    );
    $source_previous_due_payment_total = customer_source_invoice_payment_total(
        $conn,
        $user_id,
        $customer_id,
        $invoice_id,
        $invoice['invoice_no']
    );
    $source_invoice_payment_total = customer_source_invoice_all_payment_total(
        $conn,
        $user_id,
        $customer_id,
        $invoice_id,
        $invoice['invoice_no']
    );
    $customer_balance_before_invoice += $source_invoice_payment_total;
    // The balance as it was when the invoice was made: a later invoice, payment or previous due entry
    // must not change an old invoice's print (customer_due_allocation_helper.php).
    if(function_exists('customer_balance_before_invoice') && !$print_preview){
        $customer_balance_before_invoice = customer_balance_before_invoice($conn, $user_id, $customer_id, $invoice_id);
        // Paid: what came with the invoice itself (money that cleared it later, from another invoice or a receipt, is not part of this print).
        $cash_paid_amount = max(0.0, round($cash_paid_amount - customer_invoice_later_payments($conn, $user_id, $customer_id, $invoice_id), 2));
    }
    $customer_balance_display_base = $customer_balance_before_invoice;
}

$previous_due_display_amount = $customer_balance_display_base > 0
    ? $customer_balance_display_base
    : 0.0;
$outstanding_available_amount = $customer_balance_display_base < 0
    ? abs($customer_balance_display_base)
    : 0.0;
$has_previous_due_context = $previous_due_display_amount > 0.01;
$has_outstanding_context = $outstanding_available_amount > 0.01;
$applied_outstanding_to_invoice = min(
    $outstanding_available_amount,
    max($sale_amount - $cash_paid_amount, 0)
);
$balance_context_label = $has_outstanding_context
    ? ($exchange_credit_amount > 0.009 ? 'Return Credit (Exchange)' : 'Advance Amount')
    : 'Previous Due';
$balance_context_amount = $has_outstanding_context
    ? $outstanding_available_amount
    : $previous_due_display_amount;
$sale_with_previous_due = $has_outstanding_context
    ? ($sale_amount - $outstanding_available_amount)
    : ($sale_amount + $previous_due_display_amount);
$sale_with_previous_due_label = $sale_with_previous_due < -0.01
    ? 'Total(Advance)'
    : 'Total';
$sale_with_previous_due_display = abs($sale_with_previous_due);
$has_sale_amount = $sale_amount > 0.01;
$total_due_amount = $sale_with_previous_due - $cash_paid_amount;
$is_due_payment_voucher = !$has_sale_amount && $previous_due_display_amount > 0.01;
$calculated_balance_after_paid = $is_existing_customer_invoice
    ? ($customer_balance_display_base + $sale_amount - $cash_paid_amount)
    : ($sale_with_previous_due - $cash_paid_amount);
$total_balance_label = $calculated_balance_after_paid < -0.01 || ((float)$invoice['due_amount']) < 0
    ? 'Advance Amount'
    : 'Total Due';
$total_balance_display = abs($calculated_balance_after_paid);
$invoice_due_label = ((float)$invoice['due_amount']) < 0 ? 'Advance Amount' : 'Total Due';
$invoice_due_display = abs((float)$invoice['due_amount']);
if(!$is_existing_customer_invoice && !$has_previous_due_context && $invoice_due_display > 0.01){
    $total_balance_label = $invoice_due_label;
    $total_balance_display = $invoice_due_display;
}

$has_due_context = $balance_context_amount > 0.01;
$show_existing_due_layout = $is_existing_customer_invoice &&
    $has_sale_amount &&
    (
        $has_previous_due_context ||
        $has_due_context ||
        $invoice_due_display > 0.01 ||
        $source_previous_due_payment_total > 0.01
    );
$show_balance_context_line = $has_due_context || $show_existing_due_layout;
$show_due_total_line = (($has_previous_due_context || $has_due_context) && $has_sale_amount) ||
    $show_existing_due_layout;
$show_balance_line = $has_previous_due_context ||
    $has_due_context ||
    $invoice_due_display > 0.01 ||
    $show_existing_due_layout;

$sql = "SELECT
            name,
            address,
            email,
            phone
        FROM users
        WHERE id=?";

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param(
    $stmt,
    "i",
    $user_id
);

mysqli_stmt_execute($stmt);

$profile_result = mysqli_stmt_get_result($stmt);
$profile = mysqli_fetch_assoc($profile_result);

$sql = "SELECT
            ii.*,
            p.product_name,
            p.sku,
            p.sub_category
        FROM invoice_items ii
        LEFT JOIN products p
            ON p.id = ii.product_id
        WHERE ii.invoice_id=?";

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param(
    $stmt,
    "i",
    $invoice_id
);

mysqli_stmt_execute($stmt);

$items_result = mysqli_stmt_get_result($stmt);
$items = [];

while(!$print_preview && ($row = mysqli_fetch_assoc($items_result))){
    $items[] = $row;
}
// Preview: the form's lines (price as typed, the line total after its product discount).
if($print_preview){
    $preview_ids = array_values(array_filter(array_map('intval', (array)($_POST['product_id'] ?? []))));
    $preview_products = [];
    if($preview_ids){
        $preview_result = mysqli_query($conn, 'SELECT id, product_name, sku, sub_category FROM products WHERE user_id=' . (int)$user_id . ' AND id IN (' . implode(',', $preview_ids) . ')');
        while($preview_result && ($preview_row = mysqli_fetch_assoc($preview_result))) $preview_products[(int)$preview_row['id']] = $preview_row;
    }
    foreach((array)($_POST['product_id'] ?? []) as $line => $product_id){
        $product_id = (int)$product_id;
        if($product_id <= 0 || !isset($preview_products[$product_id])) continue;
        $quantity = (float)($_POST['qty'][$line] ?? 0);
        $price = round((float)($_POST['price'][$line] ?? 0), 2);
        $line_total = round((float)($_POST['line_total'][$line] ?? ($price * $quantity)), 2);
        $items[] = [
            'id' => 0, 'invoice_id' => 0, 'product_id' => $product_id,
            'product_name' => $preview_products[$product_id]['product_name'], 'sku' => $preview_products[$product_id]['sku'], 'sub_category' => $preview_products[$product_id]['sub_category'],
            'variant_name' => trim((string)($_POST['variant_name'][$line] ?? '')), 'quantity' => $quantity,
            'unit_price' => $quantity != 0.0 ? round($line_total / $quantity, 4) : $price, 'total_price' => $line_total,
            'serial_no' => '', 'warranty_months' => 0, 'preview_price' => $price,
        ];
    }
}

// POS receipt: product discount of each line (product charges of type "less").
// Price = unit price before that discount; Dis = discount of the whole line.
$pos_line_discounts = [];
$pos_item_ids = array_filter(array_map('intval', array_column($items, 'id')));
$pos_charge_table = mysqli_query($conn, "SHOW TABLES LIKE 'invoice_item_charges'");
if($pos_item_ids && $pos_charge_table && mysqli_num_rows($pos_charge_table) > 0){
    $pos_discount_result = mysqli_query($conn, "SELECT invoice_item_id, SUM(amount_per_unit) AS per_unit FROM invoice_item_charges WHERE charge_type='less' AND invoice_item_id IN (" . implode(',', $pos_item_ids) . ") GROUP BY invoice_item_id");
    while($pos_discount_result && ($pos_discount_row = mysqli_fetch_assoc($pos_discount_result))){
        $pos_line_discounts[(int)$pos_discount_row['invoice_item_id']] = (float)$pos_discount_row['per_unit'];
    }
}
$pos_show_discount = false;
foreach($items as $pos_index => $pos_item){
    $pos_per_unit = $pos_line_discounts[(int)($pos_item['id'] ?? 0)] ?? 0.0;
    if(isset($pos_item['preview_price'])){
        // Preview: the price as typed and the product discount taken off the line.
        $pos_per_unit = max(0, (float)$pos_item['preview_price'] - (float)$pos_item['unit_price']);
    }
    $items[$pos_index]['pos_price'] = (float)$pos_item['unit_price'] + $pos_per_unit;
    $items[$pos_index]['pos_discount'] = round($pos_per_unit * abs((float)$pos_item['quantity']), 2);
    if($items[$pos_index]['pos_discount'] > 0.004){
        $pos_show_discount = true;
    }
}

// Printed lines: a product written more than once at the same price is one line (Qty and Total
// added up), its variants shown under it as "V1[2], V2[4]". Returned / given lines,
// and lines with a serial number or warranty, stay as they are.
$print_items = [];
foreach($items as $item){
    $unit_price = round((float)$item['unit_price'], 2);
    $own_line = (int)$item['product_id'] <= 0 || (float)$item['quantity'] <= 0 || $unit_price == 0.0
        || trim((string)($item['serial_no'] ?? '')) !== '' || (int)($item['warranty_months'] ?? 0) > 0;
    $key = $own_line ? 'line' . count($print_items) : (int)$item['product_id'] . '|' . $unit_price . '|' . round((float)($item['pos_price'] ?? $unit_price), 2);
    if(!isset($print_items[$key])){
        $print_items[$key] = $item + ['print_variants' => []];
        if(!$own_line){
            $print_items[$key]['quantity'] = 0;
            $print_items[$key]['total_price'] = 0;
            $print_items[$key]['pos_discount'] = 0;
            $print_items[$key]['variant_name'] = '';
        }
    }
    if($own_line) continue;
    $print_items[$key]['quantity'] += (float)$item['quantity'];
    $print_items[$key]['total_price'] += (float)$item['total_price'];
    $print_items[$key]['pos_discount'] += (float)($item['pos_discount'] ?? 0);
    $variant = trim((string)($item['variant_name'] ?? ''));
    if($variant !== '') $print_items[$key]['print_variants'][$variant] = ($print_items[$key]['print_variants'][$variant] ?? 0) + (float)$item['quantity'];
}
$print_items = array_values($print_items);
// Sell by Pcs/Pair/Set: each line's unit after its quantity ("7 Pair"); nothing when the setting is off.
require_once '../includes/qty_unit_helper.php';
$qty_units = qty_unit_print_map($conn, (int)$user_id, array_column($items, 'product_id'));
// Sale by Model on (the Model column on Create Invoice): the lines also show the Brand (the
// product's Sub Cat.) and the Code, right of Product.
require_once '../includes/sale_by_model_helper.php';
$print_brand_code = sale_by_model_enabled($conn, (int)$user_id);
// The product's Model (Purchase Details) goes small under the Brand, as "[Model: ...]".
$print_model_map = $print_brand_code ? sale_by_model_map($conn, (int)$user_id) : [];
// A line has a Model: the Code column becomes the Model column (and Model leaves the Brand cell).
$print_model_column = $print_brand_code && array_filter($print_items, fn($pi) => ($print_model_map[(int)($pi['product_id'] ?? 0)] ?? '') !== '');

// "V1[2], V2[4]" under a joined product with variants ('' otherwise); the Code is not printed.
function invoice_print_variant_line($item)
{
    if(empty($item['print_variants'])) return '';
    $parts = [];
    foreach($item['print_variants'] as $name => $qty){
        $parts[] = $name . '[' . rtrim(rtrim(number_format((float)$qty, 3, '.', ','), '0'), '.') . ']';
    }
    return implode(', ', $parts);
}

$returnable_summary = [];

if((int)($invoice['customer_id'] ?? 0) > 0){
    $returnable_sql = "SELECT
                           ii.product_id,
                           p.product_name,
                           SUM(
                               CASE
                                   WHEN i.id <> ?
                                   AND (
                                       i.invoice_date < ?
                                       OR (i.invoice_date = ? AND i.id < ?)
                                   )
                                   AND ii.quantity > 0
                                   THEN ii.quantity
                                   ELSE 0
                               END
                           ) AS previous_given_qty,
                           SUM(
                               CASE
                                   WHEN i.id <> ?
                                   AND (
                                       i.invoice_date < ?
                                       OR (i.invoice_date = ? AND i.id < ?)
                                   )
                                   AND ii.quantity < 0
                                   THEN ABS(ii.quantity)
                                   ELSE 0
                               END
                           ) AS previous_returned_qty,
                           SUM(
                               CASE
                                   WHEN i.id = ?
                                   AND ii.quantity > 0
                                   THEN ii.quantity
                                   ELSE 0
                               END
                           ) AS current_given_qty,
                           SUM(
                               CASE
                                   WHEN i.id = ?
                                   AND ii.quantity < 0
                                   THEN ABS(ii.quantity)
                                   ELSE 0
                               END
                           ) AS current_returned_qty
                       FROM invoice_items ii
                       INNER JOIN invoices i
                           ON i.id = ii.invoice_id
                       LEFT JOIN products p
                           ON p.id = ii.product_id
                       WHERE i.customer_id=?
                       AND i.user_id=?
                       AND i.accounting_status='posted'
                       AND ii.unit_price = 0
                       AND (
                           i.invoice_date < ?
                           OR (i.invoice_date = ? AND i.id <= ?)
                       )
                       GROUP BY ii.product_id, p.product_name
                       ORDER BY p.product_name ASC";

    $returnable_stmt = mysqli_prepare($conn, $returnable_sql);

    if($returnable_stmt){
        $invoice_date = (string)($invoice['invoice_date'] ?? '');
        $customer_id = (int)$invoice['customer_id'];

        mysqli_stmt_bind_param(
            $returnable_stmt,
            "issiissiiiiissi",
            $invoice_id,
            $invoice_date,
            $invoice_date,
            $invoice_id,
            $invoice_id,
            $invoice_date,
            $invoice_date,
            $invoice_id,
            $invoice_id,
            $invoice_id,
            $customer_id,
            $user_id,
            $invoice_date,
            $invoice_date,
            $invoice_id
        );

        mysqli_stmt_execute($returnable_stmt);
        $returnable_result = mysqli_stmt_get_result($returnable_stmt);

        while($row = mysqli_fetch_assoc($returnable_result)){
            $previous_given_qty = (float)($row['previous_given_qty'] ?? 0);
            $previous_returned_qty = (float)($row['previous_returned_qty'] ?? 0);
            $current_given_qty = (float)($row['current_given_qty'] ?? 0);
            $current_returned_qty = (float)($row['current_returned_qty'] ?? 0);
            $previous_remaining_qty = $previous_given_qty - $previous_returned_qty;
            $current_remaining_qty = $previous_remaining_qty + $current_given_qty - $current_returned_qty;

            if(
                abs($previous_remaining_qty) < 0.00001 &&
                abs($current_given_qty) < 0.00001 &&
                abs($current_returned_qty) < 0.00001 &&
                abs($current_remaining_qty) < 0.00001
            ){
                continue;
            }

            $returnable_summary[] = [
                'product_name' => (string)($row['product_name'] ?? 'Returnable Product'),
                'previous_remaining_qty' => $previous_remaining_qty,
                'current_given_qty' => $current_given_qty,
                'current_returned_qty' => $current_returned_qty,
                'current_remaining_qty' => $current_remaining_qty,
            ];
        }
    }
}

$sql = "SELECT
            ic.amount,
            ict.charge_name,
            ict.charge_type
        FROM invoice_charges ic
        LEFT JOIN invoice_charge_types ict
            ON ict.id = ic.charge_type_id
        WHERE ic.invoice_id=?";

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param(
    $stmt,
    "i",
    $invoice_id
);

mysqli_stmt_execute($stmt);

$charges_result = mysqli_stmt_get_result($stmt);
$charges = [];

while(!$print_preview && ($row = mysqli_fetch_assoc($charges_result))){
    $charges[] = $row;
}
// Preview: the form's charges (Discount, Transport …); a % charge is worked out on the lines' total.
if($print_preview){
    $preview_subtotal = array_sum(array_map(static fn($item) => (float)$item['total_price'], $items));
    $preview_types = [];
    $preview_result = mysqli_query($conn, 'SELECT id, charge_name, charge_type, charge_value_type FROM invoice_charge_types WHERE user_id=' . (int)$user_id);
    while($preview_result && ($preview_row = mysqli_fetch_assoc($preview_result))) $preview_types[(int)$preview_row['id']] = $preview_row;
    foreach((array)($_POST['charge_id'] ?? []) as $line => $charge_type_id){
        $type = $preview_types[(int)$charge_type_id] ?? null;
        $value = (float)($_POST['charge_amount'][$line] ?? 0);
        if(!$type || abs($value) < 0.004) continue;
        $amount = ($type['charge_value_type'] ?? 'fixed') === 'percent' ? round($preview_subtotal * $value / 100, 2) : round($value, 2);
        $charges[] = ['amount' => $amount, 'charge_name' => $type['charge_name'], 'charge_type' => $type['charge_type']];
    }
}

if(is_super_admin_user() && empty($profile)){
    $account_name = defined('SUPER_ADMIN_NAME') ? SUPER_ADMIN_NAME : 'Account';
    $account_address = defined('SUPER_ADMIN_PROFILE_ADDRESS') ? SUPER_ADMIN_PROFILE_ADDRESS : '';
    $account_phone = defined('SUPER_ADMIN_PROFILE_PHONE') ? SUPER_ADMIN_PROFILE_PHONE : '';
    $account_email = function_exists('super_admin_notify_email') ? super_admin_notify_email() : '';
}else{
    $account_name = $profile['name'] ?? 'Account';
    $account_address = $profile['address'] ?? '';
    $account_phone = $profile['phone'] ?? '';
    $account_email = $profile['email'] ?? '';
}
// Multi-branch: address and phone of the invoice's branch.
if($print_branch_contact = printing_branch_contact($conn, (int)($invoice['branch_id'] ?? 0))){
    $account_address = $print_branch_contact['address'];
    $account_phone = $print_branch_contact['phone'];
}
$account_website = is_super_admin_user() && empty($profile) ? '' : company_profile_website($conn, (int)$user_id);
// My Profile switches: Email / Website can be kept off invoices.
if(!(is_super_admin_user() && empty($profile))){
    $invoice_contact_visibility = company_invoice_contact_visibility($conn, (int)$user_id);
    if(!$invoice_contact_visibility['email']) $account_email = '';
    if(!$invoice_contact_visibility['website']) $account_website = '';
}

$status_class = [
    'paid' => 'status-paid',
    'partial' => 'status-partial',
    'due' => 'status-due'
];

$status_label = [
    'paid' => 'Paid',
    'partial' => 'Partial',
    'due' => 'Due'
];

$invoice_created_by_text = '';
$creator_type = '';
$hide_invoice_notes = !should_print_invoice_notes($conn);

if(!empty($invoice['created_by_name'] ?? '')){
    $creator_type = trim((string)($invoice['created_by_type'] ?? ''));
    $creator_name = trim((string)$invoice['created_by_name']);

    if(should_print_invoice_created_by($conn) && in_array($creator_type, ['Agent', 'Manager'], true)){
        $invoice_created_by_text = 'Invoice created by ' . $creator_name;
    }

    if($creator_type === 'Agent'){
        $hide_invoice_notes = true;
    }
}

function invoice_product_display($product_name, $quantity, $unit_price)
{
    $quantity_value = (float)$quantity;

    if((float)$unit_price == 0.0){
        // A free (0 price) line shows no "(Given)"; a returned one still says "(Return)".
        return $product_name . ($quantity_value < 0 ? ' (Return)' : '');
    }

    return $product_name;
}

// Printed item name: "Shirt (Size: M)". The "(Size: M)" part never breaks, so a long name
// pushes it whole onto the next line.
function invoice_print_item_name_html($item)
{
    $variant = trim((string)($item['variant_name'] ?? ''));
    $suffix = invoice_product_display('', $item['quantity'], $item['unit_price']);

    return htmlspecialchars((string)($item['product_name'] ?? ''))
        . ($variant !== '' ? ' <span style="display:inline-block;white-space:nowrap">(Size: ' . htmlspecialchars($variant) . ')</span>' : '')
        . htmlspecialchars($suffix);
}

// POS price: decimals only when needed (1,580 / 33.50).
function pos_price_text($value)
{
    $value = round((float)$value, 2);
    return abs($value - round($value)) < 0.005 ? number_format($value, 0) : number_format($value, 2);
}

function invoice_qty_display($quantity, $unit_price)
{
    $quantity_value = (float)$quantity;

    if((float)$unit_price == 0.0){
        $quantity_value = abs($quantity_value);
    }

    return rtrim(rtrim(number_format($quantity_value, 2, '.', ''), '0'), '.');
}

function invoice_plain_qty_display($quantity)
{
    return rtrim(rtrim(number_format((float)$quantity, 2, '.', ''), '0'), '.');
}

function invoice_print_datetime_display($invoice)
{
    $invoice_no = (string)($invoice['invoice_no'] ?? '');

    if(preg_match('/INV-(\d{14})/', $invoice_no, $matches)){
        $format = str_starts_with($matches[1], '20') ? 'YmdHis' : 'ymdHis';
        $value = $format === 'YmdHis' ? $matches[1] : substr($matches[1], 0, 12);
        $time = DateTime::createFromFormat($format, $value);

        if($time instanceof DateTime){
            return $time->format('d-m-Y h:i A');
        }
    }

    if(!empty($invoice['created_at'] ?? '')){
        return app_datetime($invoice['created_at']);
    }

    return app_date($invoice['invoice_date'] ?? '');
}

$custom_printing = is_custom_printing($conn);
$custom_size = current_printing_custom_size($conn);
$custom_top_margin = current_printing_custom_top_margin($conn);
$general_top_margin = current_printing_general_top_margin($conn);
$use_general_top_margin = should_use_general_top_margin($conn);
$custom_page_size = $custom_size['width'] . 'in ' . $custom_size['height'] . 'in';
$custom_page_width = $custom_size['width'] . 'in';
$custom_page_min_height = $custom_size['height'] . 'in';
$custom_page_margin = $custom_top_margin . 'in 12mm 12mm 12mm';
$general_page_margin = $general_top_margin . 'in 12mm 12mm 12mm';
$general_printing = current_printing_option($conn) === 'general';
$general_page_padding_top = $use_general_top_margin ? ($general_top_margin . 'in') : '22mm';
$screen_page_padding = $custom_printing
    ? ($custom_top_margin . 'in 18mm 22mm')
    : ($general_printing ? ($general_page_padding_top . ' 18mm 22mm') : '22mm 18mm');
$company_seal_url = current_company_seal_url($conn);
$paid_seal_url = current_paid_seal_url($conn);
$company_logo_url = current_print_company_logo_url($conn);
// Brands (turned on by Super Admin): the branch's brand name and logo replace the company's.
if($print_brand = branch_brand_print_identity($conn, (int)$user_id, (int)($invoice['branch_id'] ?? 0))){
    $account_name = $print_brand['name'];
    if($print_brand['logo_url'] !== '') $company_logo_url = $print_brand['logo_url'];
}
$show_company_profile = should_print_company_profile($conn);
// Company profile hidden: the company's own header image takes its place (if uploaded).
$invoice_header_url = $show_company_profile ? '' : print_invoice_header_url($conn);
$show_general_company_logo = $general_printing && should_print_company_logo($conn) && $company_logo_url !== '';
// POS receipt: the logo sits at the very top when logo printing is active.
$show_pos_company_logo = should_print_company_logo($conn) && $company_logo_url !== '';
$show_general_company_seal = $general_printing && should_print_company_seal($conn) && $company_seal_url !== '';
$show_invoice_barcode = should_print_invoice_barcode($conn);
$show_general_paid_seal = $general_printing && should_print_paid_seal($conn) && $paid_seal_url !== '' && (($invoice['payment_status'] ?? '') === 'paid' || $total_due_amount <= 0.009);

// Invoice Settings (General A4 print): the company's own pad behind the whole sheet and/or
// objects (seal, signature…) placed by mouse. Then the sheet prints edge to edge (@page margin 0)
// and the invoice keeps clear of the pad's printed parts (Pad Print's Writing space).
// Bill No. as Invoice No. (Super Admin): the invoice's Bill No. (Bill-101) is printed, and barcoded,
// in place of its INV- number; an invoice without one shows its INV- number.
$print_bill_no = custom_doc_no_bill_of($invoice);
$print_doc_no = $print_bill_no !== '' ? $print_bill_no : (string)$invoice['invoice_no'];
$invoice_pad_ui = invoice_pad_ui(
    $conn, $user_id, 'invoice', $general_printing || $custom_printing,
    $custom_printing
        ? ['top' => round((float)$custom_top_margin * 25.4, 1), 'side' => 18, 'bottom' => 22]
        : ['top' => $use_general_top_margin ? round($general_top_margin * 25.4, 1) : 22, 'side' => 18, 'bottom' => 22],
    array_filter(['seal' => $show_general_company_seal ? $company_seal_url : '', 'paid' => $show_general_paid_seal ? $paid_seal_url : '']),
    // Custom Size: the sheet is the custom paper.
    $custom_printing ? ['w' => (float)$custom_size['width'] * 25.4, 'h' => (float)$custom_size['height'] * 25.4] : ['w' => 210, 'h' => 297],
    // Default layout: signatures, thank-you and Powered by at the foot of the paper.
    true
);
if($invoice_pad_ui['image']){
    // The pad already carries the company header.
    $show_company_profile = false;
    $invoice_header_url = '';
}
// Sales Invoice block and Paid badge can be moved with Move Objects (nothing else moves).
$invoice_part_style = fn($key) => invoice_pad_ui_part_attr($invoice_pad_ui, $key);
$grid_company_seal = $show_general_company_seal && !invoice_pad_ui_stamp_on_sheet($invoice_pad_ui, 'seal');
$grid_paid_seal = $show_general_paid_seal && !invoice_pad_ui_stamp_on_sheet($invoice_pad_ui, 'paid');
// Invoice Settings → Traditional Style: the invoice body in the Bill layout (A4 / Custom Size only).
$bill_style = !empty($invoice_pad_ui['pad']['stamps']['bill_style']);
// Invoice Settings → Total Amount Only: the price block shows only the Total Amount (the invoice's
// total, with VAT / discount / other charges); Previous Due, Paid, Due and the Paid / Due badge are
// not printed. Print only: the ledger and dues are worked out as always.
$net_only = !empty($invoice_pad_ui['pad']['stamps']['net_only']);

if(is_pos_printing($conn)){
    // Thermal receipt: a logo made for a dark background prints in solid black (a branch brand's
    // own logo stays as it is).
    $pos_logo_url = !empty($print_brand['logo_url']) ? $company_logo_url : current_print_company_logo_url($conn, 'pos');
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>POS Invoice <?= htmlspecialchars($invoice['invoice_no']); ?></title>

<style>
/* Dark header bars and the Total Due row print exactly as on screen; without this, browsers drop
   background colours when printing and their white text comes out faded on white paper. */
*{-webkit-print-color-adjust:exact;print-color-adjust:exact}
@page{
    /* `80mm auto` is not a valid Chrome page-size value. Chrome then falls
       back to A4, leaving a large blank area below a POS receipt. The height
       is replaced with the measured receipt height before each print. */
    size:<?= printing_pos_width_css($conn); ?> 120mm;
    margin:<?= printing_pos_margin_css($conn); ?>;
}

*{
    box-sizing:border-box;
}

body{
    background:#f5f5f5;
    color:#111;
    font-family:Arial, Helvetica, sans-serif;
    font-size:12px;
    line-height:1.35;
    margin:0;
}

.receipt{
    background:#fff;
    margin:12px auto;
    padding:8px;
    width:<?= printing_pos_width_css($conn); ?>;
}

.toolbar{
    margin:12px auto 0;
    text-align:right;
    width:<?= printing_pos_width_css($conn); ?>;
}

.btn{
    background:#111827;
    border:0;
    border-radius:4px;
    color:#fff;
    cursor:pointer;
    padding:7px 12px;
}

.text-center{
    text-align:center;
}

.text-right{
    text-align:right;
}

.muted{
    color:#555;
}

h1{
    font-size:16px;
    margin:0 0 3px;
}

.title{
    border-bottom:1px dashed #111;
    border-top:1px dashed #111;
    font-weight:bold;
    margin:8px 0;
    padding:5px 0;
    text-align:center;
    text-transform:uppercase;
}

.line{
    display:flex;
    justify-content:space-between;
    gap:8px;
}

table{
    border-collapse:collapse;
    margin-top:8px;
    width:100%;
}

th,
td{
    border-bottom:1px dashed #bbb;
    padding:4px 0;
    vertical-align:top;
}

th{
    font-size:11px;
    text-align:left;
}

.summary td{
    border:0;
    padding:2px 0;
}

/* Item lines: the name wraps, numbers stay on one line with a gap between columns. */
.pos-items td.item{word-break:break-word;overflow-wrap:anywhere}
.pos-items th.num,.pos-items td.num{text-align:center;white-space:nowrap;padding:4px 0 4px 8px}

.grand td{
    border-top:1px dashed #111;
    font-size:14px;
    font-weight:bold;
    padding-top:5px;
}

.invoice-barcode-wrap{
    margin:10px 0 0;
}

.invoice-barcode-wrap svg{
    margin:0 auto;
}

.footer{
    border-top:1px dashed #111;
    margin-top:10px;
    padding-top:8px;
    text-align:center;
}

@media print{
    body{
        background:#fff;
    }

    .toolbar{
        display:none;
    }

    .receipt{
        margin:0;
        padding:0;
        width:auto;
    }
}
<?= printing_pos_narrow_css($conn, 'body', 1); ?>
</style>
<?php if($reload_parent_url !== ''){ ?>
<script>
window.addEventListener('load', function () {
    if (window.opener && !window.opener.closed) {
        window.opener.location = <?= json_encode($reload_parent_url); ?>;
    }
});
</script>
<?php } ?>
<script>
function preparePosPrintPage() {
    const receipt = document.querySelector('.receipt');
    if (!receipt) return;

    // CSS pixels are 96 DPI in Chrome. Include the printed page margins and
    // use a small safety buffer so the footer is never clipped.
    const heightMm = Math.max(65, Math.ceil(receipt.scrollHeight * 25.4 / 96) + 12);
    let pageStyle = document.getElementById('pos-print-page-size');
    if (!pageStyle) {
        pageStyle = document.createElement('style');
        pageStyle.id = 'pos-print-page-size';
        document.head.appendChild(pageStyle);
    }
    pageStyle.textContent = '@page { size: ' + <?= json_encode(printing_pos_width_css($conn)); ?> + ' ' + heightMm + 'mm; margin: ' + <?= json_encode(printing_pos_margin_css($conn)); ?> + '; }';
}

window.addEventListener('load', preparePosPrintPage);
</script>
</head>

<body>

<div class="toolbar">
    <button class="btn" onclick="preparePosPrintPage(); window.print()">Print Invoice</button>
</div>

<main class="receipt">
    <?php if($show_pos_company_logo){ ?>
    <div class="text-center" style="margin-bottom:6px">
        <img src="<?= htmlspecialchars($pos_logo_url); ?>" alt="Company Logo" style="max-width:60%;max-height:70px;object-fit:contain">
    </div>
    <?php } ?>
    <?php if($show_company_profile){ ?>
    <div class="text-center">
        <h1><?= htmlspecialchars($account_name); ?></h1>
        <?php if(!empty($account_address) && $account_address != 'None'){ ?>
            <div class="muted"><?= htmlspecialchars($account_address); ?></div>
        <?php } ?>
        <?php $pos_contact = array_filter([
            !empty($account_phone) && $account_phone !== 'None' ? 'Phone: ' . $account_phone : '',
            !empty($account_email) && $account_email !== 'None' ? 'Email: ' . $account_email : '',
            // No email: the website joins the phone line instead of its own line.
            (empty($account_email) || $account_email === 'None') && $account_website !== '' ? 'Website: ' . $account_website : '',
        ]); ?>
        <?php if($pos_contact){ ?>
            <div class="muted"><?= htmlspecialchars(implode(', ', $pos_contact)); ?></div>
        <?php } ?>
        <?php if($account_website !== '' && !empty($account_email) && $account_email !== 'None'){ ?>
            <div class="muted">Website: <?= htmlspecialchars($account_website); ?></div>
        <?php } ?>
        <?php if(($pos_vat_text = print_vat_text($conn)) !== ''){ ?>
            <div style="display:inline-block;margin-top:3px;padding:1px 6px;border:1px solid #000;border-radius:3px;font-size:12px;color:#000"><strong>VAT Reg. No:</strong> <?= htmlspecialchars(substr($pos_vat_text, strlen('VAT Reg. No: '))); ?></div>
        <?php } ?>
    </div>
    <?php } ?>

    <div class="title">Sales Invoice</div>

    <div class="line">
        <span><?= $print_bill_no !== '' ? 'Bill No.' : 'Invoice'; ?></span>
        <strong><?= htmlspecialchars($print_doc_no); ?></strong>
    </div>
    <div class="line">
        <span>Date</span>
        <span><?= htmlspecialchars(invoice_print_datetime_display($invoice)); ?></span>
    </div>
    <?php // Create Invoice(DO): the DO No.s sold on this invoice (bold on the receipt). ?>
    <?php require_once __DIR__ . '/../includes/do_sales_helper.php'; $pos_do_nos = do_sales_invoice_do_nos($conn, $invoice_id); if($pos_do_nos !== ''){ ?>
    <div class="line"><span>DO No.</span><strong><?= htmlspecialchars($pos_do_nos); ?></strong></div>
    <?php } ?>
    <div class="line">
        <span>Customer</span>
        <span><?= htmlspecialchars($invoice['customer_name']); ?></span>
    </div>
    <?php if(!empty($invoice['phone'])){ ?>
        <div class="line">
            <span>Phone</span>
            <span><?= htmlspecialchars($invoice['phone']); ?></span>
        </div>
    <?php } ?>

    <table class="pos-items">
        <thead>
        <tr>
            <th>Item</th>
            <th class="num">Qty</th>
            <th class="num">Price</th>
            <?php if($pos_show_discount){ ?><th class="num">Dis</th><?php } ?>
            <th class="num">Total</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach($print_items as $item){ ?>
            <tr>
                <td class="item"><?= invoice_print_item_name_html($item); ?><?php $iv_line = invoice_print_variant_line($item); if($iv_line !== ''){ ?><br><small style="color:#000"><?= htmlspecialchars($iv_line); ?></small><?php } ?><?php $iw_text = function_exists('invoice_item_warranty_text') ? invoice_item_warranty_text($item, $invoice['invoice_date']) : ''; if($iw_text !== ''){ ?><br><small><?= htmlspecialchars($iw_text); ?></small><?php } ?></td>
                <td class="num"><?= htmlspecialchars(invoice_qty_display($item['quantity'], $item['unit_price']) . qty_unit_suffix($qty_units, $item['product_id'] ?? 0)); ?></td>
                <td class="num"><?= pos_price_text($item['pos_price'] ?? $item['unit_price']); ?></td>
                <?php if($pos_show_discount){ ?><td class="num"><?= ($item['pos_discount'] ?? 0) > 0.004 ? number_format($item['pos_discount'],2) : ''; ?></td><?php } ?>
                <td class="num"><?= number_format($item['total_price'],2); ?></td>
            </tr>
        <?php } ?>
        </tbody>
    </table>

    <?php if(!empty($charges)){ ?>
        <table class="summary">
            <?php foreach($charges as $charge){ ?>
                <tr>
                    <td><?= htmlspecialchars($charge['charge_name']); ?></td>
                    <td class="text-right"><?= number_format($charge['amount'],2); ?></td>
                </tr>
            <?php } ?>
        </table>
    <?php } ?>

    <table class="summary">
        <tr<?= $is_eshop_invoice ? ' class="grand"' : ''; ?>>
            <td><?= $is_eshop_invoice ? 'Total' : 'Net Amount'; ?></td>
            <td class="text-right">BDT <?= number_format($sale_amount,2); ?></td>
        </tr>
        <?php if($show_balance_context_line){ ?>
        <tr>
            <td><?= htmlspecialchars($balance_context_label); ?></td>
            <td class="text-right">BDT <?= number_format($balance_context_amount,2); ?></td>
        </tr>
        <?php if($show_due_total_line){ ?>
        <tr>
            <td><?= htmlspecialchars($sale_with_previous_due_label); ?></td>
            <td class="text-right">BDT <?= number_format($sale_with_previous_due_display,2); ?></td>
        </tr>
        <?php } ?>
        <?php } ?>
        <?php if(!$is_eshop_invoice && $cash_box_received !== null){ ?><tr>
            <td>Received</td>
            <td class="text-right">BDT <?= number_format($cash_box_received,2); ?></td>
        </tr>
        <tr>
            <td>Return</td>
            <td class="text-right">BDT <?= number_format($cash_box_return,2); ?></td>
        </tr><?php }elseif(!$is_eshop_invoice){ ?><tr>
            <td>Paid</td>
            <td class="text-right">BDT <?= number_format($cash_paid_amount,2); ?></td>
        </tr><?php } ?><?php if(!$is_eshop_invoice){ ?>
        <?php if($show_balance_line){ ?>
        <tr class="grand">
            <td><?= htmlspecialchars($total_balance_label); ?></td>
            <td class="text-right">BDT <?= number_format($total_balance_display,2); ?></td>
        </tr>
        <?php } ?><?php } ?>
    </table>

    <?php if(!$hide_invoice_notes && !empty($invoice['notes'])){ ?>
        <p><strong>Notes:</strong> <?= nl2br(htmlspecialchars($invoice['notes'])); ?></p>
    <?php } ?>

    <?php if($invoice_created_by_text !== ''){ ?>
        <p><strong><?= htmlspecialchars($invoice_created_by_text); ?></strong></p>
    <?php } ?>

    <?= print_promo_html($conn, true); ?>

    <?php if($show_invoice_barcode){ ?>
    <div class="invoice-barcode-wrap">
        <?= printing_invoice_barcode_html($print_doc_no, 0.9, 36); ?>
    </div>
    <?php } ?>

    <div class="footer">
        <?= htmlspecialchars(print_thanks_text($conn)); ?>
    </div>
<?= printing_powered_by_html(); ?>
</main>

</body>
</html>
<?php
    exit;
}

?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>Invoice <?= htmlspecialchars($invoice['invoice_no']); ?></title>

<style>
/* Dark header bars and the Total Due row print exactly as on screen; without this, browsers drop
   background colours when printing and their white text comes out faded on white paper. */
*{-webkit-print-color-adjust:exact;print-color-adjust:exact}
@page{
    size:<?= $custom_printing ? htmlspecialchars($custom_page_size) : 'A4'; ?>;
    margin:<?= $custom_printing ? htmlspecialchars($custom_page_margin) : ($use_general_top_margin ? htmlspecialchars($general_page_margin) : '12mm'); ?>;
}

*{
    box-sizing:border-box;
}

body{
    margin:0;
    background:#eef1f5;
    color:#1f2933;
    font-family:Arial, Helvetica, sans-serif;
    font-size:15px;
    line-height:1.45;
}

.page{
    width:<?= $custom_printing ? htmlspecialchars($custom_page_width) : '210mm'; ?>;
    min-height:<?= $custom_printing ? htmlspecialchars($custom_page_min_height) : '297mm'; ?>;
    margin:18px auto;
    background:#fff;
    padding:<?= htmlspecialchars($screen_page_padding); ?>;
    box-shadow:0 8px 28px rgba(15,23,42,.16);
}

.toolbar{
    width:<?= $custom_printing ? htmlspecialchars($custom_page_width) : '210mm'; ?>;
    margin:18px auto 0;
    text-align:right;
}

.btn{
    border:0;
    border-radius:4px;
    background:#2563eb;
    color:#fff;
    cursor:pointer;
    font-size:13px;
    padding:8px 14px;
}

.company-head{
    align-items:center;
    display:flex;
    gap:12px;
    margin-bottom:6px;
}

.company-logo-print{
    flex:0 0 auto;
    max-height:54px;
    max-width:72px;
    object-fit:contain;
}

.topbar{
    display:flex;
    justify-content:space-between;
    gap:24px;
    padding-bottom:18px;
}

.company h1{
    color:#111827;
    font-size:26px;
    letter-spacing:.3px;
    margin:0 0 6px;
}

.muted{
    color:#5f6b7a;
}

.header-line{border-top:2px solid #111827;height:0;padding-bottom:6px;margin-bottom:-6px}

.invoice-title{
    text-align:right;
    /* Stays on the right even when the company profile is hidden. */
    margin-left:auto;
    flex:0 0 auto;
}

/* Header image: fills the space left of the invoice title, never stretched. */
.invoice-header-image{
    flex:1 1 auto;
    min-width:0;
    display:flex;
    align-items:center;
    height:38mm;
}

.invoice-header-image img{
    max-width:100%;
    max-height:100%;
    object-fit:contain;
    object-position:left center;
    display:block;
}

.invoice-barcode-wrap{
    margin-top:6px;
}

.invoice-barcode-wrap svg{
    margin-left:auto;
}

.invoice-meta{
    display:flex;
    align-items:center;
    justify-content:flex-end;
}

/* Made from a challan with an SCM Name: its box fills the space right of Bill To, the status
   stays at its right, level with the middle. */
.invoice-meta.has-scm{
    align-items:stretch;
    gap:14px;
}

.invoice-meta.has-scm .scm-panel{
    flex:1 1 auto;
}

.invoice-meta.has-scm .status{
    align-self:center;
}

.invoice-title h2{
    color:#111827;
    font-size:24px;
    margin:0 0 8px;
    text-transform:uppercase;
}

.status{
    border-radius:999px;
    display:inline-block;
    font-size:12px;
    font-weight:bold;
    padding:4px 10px;
}

.status-paid{
    background:#dcfce7;
    color:#166534;
}

.status-partial{
    background:#fef3c7;
    color:#92400e;
}

.status-due{
    background:#fee2e2;
    color:#991b1b;
}

.info-grid{
    display:grid;
    grid-template-columns:1fr 1fr;
    gap:18px;
    margin-top:22px;
}

.panel{
    border:1px solid #111827;
    border-radius:6px;
    padding:14px;
}

.panel-title{
    color:#111827;
    font-size:14px;
    font-weight:bold;
    letter-spacing:.5px;
    margin-bottom:10px;
    text-transform:uppercase;
}

.line{
    display:flex;
    justify-content:space-between;
    gap:14px;
    padding:3px 0;
}

.label{
    color:#5f6b7a;
}

.value{
    color:#111827;
    font-weight:bold;
    text-align:right;
}

/* Party box lines read "Customer : name": labels in one column, colons lined up. */
.panel .line{
    justify-content:flex-start;
}

.panel .label{
    display:flex;
    flex:0 0 90px;
    justify-content:space-between;
}

.panel .label::after{
    content:":";
    padding-left:4px;
}

.panel .value{
    text-align:left;
}

table{
    border-collapse:collapse;
    width:100%;
}

.items{
    margin-top:22px;
}

/* Amount columns stay on one line ("BDT 2,767,500.00"). */
.items td.text-right{
    white-space:nowrap;
}

/* Table headings (SL, Product, Qty...): plain, no black fill and not bold; a line above and
   below keeps them apart from the rows. */
th{
    background:none;
    color:#111827;
    font-size:14px;
    font-weight:normal;
    letter-spacing:.3px;
    padding:9px 8px;
    text-align:left;
    text-transform:uppercase;
    border-top:1px solid #111827;
    border-bottom:1px solid #111827;
}

td{
    /* Clear black lines on paper. */
    border-bottom:1px solid #111827;
    padding:9px 8px;
    vertical-align:top;
}

.text-right{
    text-align:right;
}

.text-center{
    text-align:center;
}

.summary{
    display:flex;
    justify-content:flex-end;
    margin-top:18px;
}

.summary table{
    width:42%;
}

/* Cheque payment: its details in the empty space left of the payment summary. */
.summary.has-cheque{
    justify-content:space-between;
    align-items:flex-start;
    gap:24px;
}

.cheque-box{
    width:46%;
    border:1px solid #111827;
    border-left:4px solid #0ea5e9;
    padding:8px 12px;
}

.cheque-box-title{
    font-weight:bold;
    color:#0369a1;
    margin-bottom:4px;
}

.summary .cheque-box table{
    width:100%;
}

.summary .cheque-box td{
    border:0;
    padding:2px 0;
}

.summary .cheque-box td:first-child{
    color:#6b7280;
    width:40%;
}

.summary .cheque-box td:last-child{
    font-weight:bold;
}

.summary td{
    border:1px solid #111827;
}

.summary .grand td{
    background:none;
    color:#111827;
    font-size:15px;
    font-weight:bold;
}

.notes{
    border-left:4px solid #2563eb;
    color:#374151;
    margin-top:18px;
    padding:8px 12px;
}

.stamp-grid{
    display:grid;
    grid-template-columns:repeat(2, minmax(0, 1fr));
    gap:24px;
    margin-top:26px;
}

.stamp-card{
    min-height:130px;
    text-align:center;
}

.stamp-card img{
    max-height:110px;
    max-width:100%;
    object-fit:contain;
}

.stamp-card.paid img{
    opacity:.9;
}

.signatures{
    display:grid;
    grid-template-columns:1fr 1fr;
    gap:64px;
    /* Room above the lines to sign by hand. */
    margin-top:90px;
}

.signature-line{
    border-top:1px solid #111827;
    padding-top:8px;
    text-align:center;
}

/* Shared invoice link: "Digitally Signed" with a tick, just above the Authorized Signature line. */
.signature-line{position:relative}
.digital-sign{position:absolute;left:0;right:0;bottom:100%;margin-bottom:7px;display:flex;align-items:center;justify-content:center;gap:6px;color:#15803d;font-weight:700;font-size:14px;letter-spacing:.2px}
.digital-sign-tick{display:inline-flex;align-items:center;justify-content:center;width:20px;height:20px;border-radius:50%;background:#16a34a;color:#fff;font-size:12px;line-height:1;-webkit-print-color-adjust:exact;print-color-adjust:exact}

/* Default place of the foot block (Move Objects shifts the parts from here): signatures about
   15 mm and the thank-you note 8 mm above the foot of the sheet. */
.signatures{margin-bottom:calc(28px + 6.1mm)}
.signatures .signature-line:first-child{margin:.8mm -.9mm 0 .9mm}
.signatures .signature-line:last-child{margin:0 .5mm 0 -.5mm}
.print-end > [data-move="thanks"]{margin:0 -.7mm 8.2mm .7mm}

/* Signatures, thank-you note and powered-by always stay on the same page. */
.print-end{
    break-inside:avoid;
    page-break-inside:avoid;
}

.footer-note{
    color:#6b7280;
    font-size:12px;
    margin-top:28px;
    text-align:center;
}

@media print{
    body{
        background:#fff;
    }

    .toolbar{
        display:none;
    }

    .page{
        box-shadow:none;
        margin:0;
        min-height:auto;
        padding:0;
        width:auto;
    }
}
</style>
<?php if($reload_parent_url !== ''){ ?>
<script>
window.addEventListener('load', function () {
    if (window.opener && !window.opener.closed) {
        window.opener.location = <?= json_encode($reload_parent_url); ?>;
    }
});
</script>
<?php } ?>
<?= invoice_pad_ui_head($invoice_pad_ui); ?>
<?php if(!$invoice_pad_ui['on']){ ?>
<?= printing_fit_one_page_html('.page', printing_fit_area_mm($conn)); ?>
<?php } ?>
</head>

<body>

<div class="toolbar">
    <?= invoice_pad_ui_button($invoice_pad_ui); ?>
    <button class="btn" onclick="window.print()">Print Invoice</button>
</div>
<?= invoice_pad_ui_panel($invoice_pad_ui); ?>

<main class="page">
<?= invoice_pad_ui_layer($invoice_pad_ui); ?>
<div class="page-body">

    <?php if(!$bill_style || $show_company_profile || $invoice_header_url !== ''){ ?>
    <section class="topbar">
        <?php if($show_company_profile){ ?>
        <div class="company"<?= invoice_pad_ui_part_attr($invoice_pad_ui, 'company'); ?>>
            <div class="company-head">
                <?php if($show_general_company_logo){ ?>
                    <img
                        src="<?= htmlspecialchars($company_logo_url); ?>"
                        alt="Company Logo"
                        class="company-logo-print">
                <?php } ?>

                <h1><?= htmlspecialchars($account_name); ?></h1>
            </div>

            <?php if(!empty($account_address) && $account_address != 'None'){ ?>
                <div class="muted"><?= htmlspecialchars($account_address); ?></div>
            <?php } ?>

            <div class="muted">
                <?php if(!empty($account_phone)){ ?>
                    Phone: <?= htmlspecialchars($account_phone); ?>
                <?php } ?>
                <?php if(!empty($account_email)){ ?>
                    <?= !empty($account_phone) ? ' | ' : ''; ?>
                    Email: <?= htmlspecialchars($account_email); ?>
                <?php } ?>
            </div>
            <?php if($account_website !== ''){ ?>
                <div class="muted">Website: <?= htmlspecialchars($account_website); ?></div>
            <?php } ?>
            <?php if(($account_vat_text = print_vat_text($conn)) !== ''){ ?>
                <div style="display:inline-block;margin-top:6px;padding:2px 10px;border:1px solid #1f2933;border-radius:4px;font-size:12px;color:#1f2933"><strong>VAT Reg. No:</strong> <?= htmlspecialchars(substr($account_vat_text, strlen('VAT Reg. No: '))); ?></div>
            <?php } ?>
        </div>
        <?php }elseif($invoice_header_url !== ''){ ?>
        <div class="invoice-header-image"<?= invoice_pad_ui_part_attr($invoice_pad_ui, 'header', true); ?>><img src="<?= htmlspecialchars($invoice_header_url); ?>" alt="Invoice Header"<?= invoice_pad_ui_part_img_style($invoice_pad_ui, 'header'); ?>></div>
        <?= print_invoice_header_fit_script('.invoice-header-image', '.topbar', '.invoice-title'); ?>
        <?php } ?>

        <?php if(!$bill_style){ ?>
        <?php
        // Its parts (user, 2027-01-02): Sales Invoice, the date line (and its "Date :" on its own),
        // the invoice no., Ref and the barcode, each moved on its own and removed with × (Move
        // Objects). Sales Invoice keeps its own × (the heading, which takes no., Ref, barcode with it).
        $tt_part = fn($key) => invoice_pad_ui_part_attr($invoice_pad_ui, $key) . invoice_pad_ui_remove_attr($invoice_pad_ui, $key);
        ?>
        <div class="invoice-title"<?= $invoice_part_style('title'); ?>>
            <h2<?= invoice_pad_ui_heading_attr($invoice_pad_ui); ?><?= invoice_pad_ui_part_attr($invoice_pad_ui, 'tt_head'); ?>>Sales Invoice</h2>
            <div<?= $tt_part('tt_date'); ?>><span class="muted"<?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'tt_date_l'); ?>>Date :</span> <strong><?= htmlspecialchars(app_date($invoice['invoice_date'] ?? '')); ?></strong></div>
            <div data-heading-part<?= $tt_part('tt_no'); ?>><strong><?= htmlspecialchars($print_doc_no); ?></strong></div>
            <?php if(($invoice_challan_no = sales_document_invoice_challan_no($conn, $user_id, $invoice_id)) !== ''){ ?>
            <div data-heading-part<?= $tt_part('tt_ref'); ?>><span class="muted">Ref :</span> <strong><?= htmlspecialchars($invoice_challan_no); ?></strong></div>
            <?php } ?>
            <?php if($show_invoice_barcode){ ?>
            <div class="invoice-barcode-wrap" data-heading-part<?= $tt_part('tt_bar'); ?>>
                <?= printing_invoice_barcode_html($print_doc_no, 1, 40); ?>
            </div>
            <?php } ?>
        </div>
        <?php } ?>

    </section>
    <?php } ?>
    <?php if($bill_style){ include __DIR__ . '/print_invoice_bill_style.php'; }else{ ?>
    <?php // The line under the header: its own part, so Move Objects can move / resize it. ?>
    <div class="header-line"<?= invoice_pad_ui_part_attr($invoice_pad_ui, 'hline'); ?><?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'hline'); ?>></div>

    <section class="info-grid">

        <div class="panel"<?= invoice_pad_ui_part_attr($invoice_pad_ui, 'billto'); ?>>
            <?php
            // Bill To parts (user, 2027-01-02): the title, and each label (Customer, Phone, Address) and
            // its value, moved on their own and removed with × (Move Objects).
            $bt_part = fn($key) => invoice_pad_ui_part_attr($invoice_pad_ui, $key) . invoice_pad_ui_remove_attr($invoice_pad_ui, $key);
            ?>
            <div class="panel-title"<?= $bt_part('btt'); ?>>Bill To</div>

            <div class="line">
                <span class="label"<?= $bt_part('btl_customer'); ?>>Customer</span>
                <span class="value"<?= $bt_part('btv_customer'); ?>><?= htmlspecialchars($invoice['customer_name']); ?></span>
            </div>
            <?php
            // Made from a challan: PO Name, PO No, PR No under the customer; SCM Name and Delivery
            // Address after the address (only the filled ones).
            $bill_challan_lines = sales_document_challan_extra_lines(sales_document_invoice_challan($conn, $user_id, $invoice_id));
            // SCM Name: its own box right of Bill To (as on the challan print).
            $bill_challan_scm = $bill_challan_lines['SCM Name'] ?? '';
            unset($bill_challan_lines['SCM Name']);
            $bill_challan_after = array_diff_key($bill_challan_lines, array_flip(['PO Name', 'PO No', 'PR No']));
            foreach(array_diff_key($bill_challan_lines, $bill_challan_after) as $challan_label => $challan_value){ ?>
            <div class="line"<?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'bt_' . strtolower(str_replace(' ', '_', $challan_label))); ?>>
                <span class="label"><?= htmlspecialchars($challan_label); ?></span>
                <span class="value"><?= htmlspecialchars($challan_value); ?></span>
            </div>
            <?php } ?>

            <?php // PO Name / PO No / PR No, Phone, Address: each removable with × (Move Objects). ?>
            <div class="line"<?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'bt_phone'); ?>>
                <span class="label"<?= $bt_part('btl_phone'); ?>>Phone</span>
                <span class="value"<?= $bt_part('btv_phone'); ?>><?= htmlspecialchars((string)($invoice['phone'] ?? '')); ?></span>
            </div>
            <?php
            // PO No. typed on the invoice: under Phone, only when filled (a challan's own PO No is above).
            require_once __DIR__ . '/../includes/invoice_po_helper.php';
            $invoice_po_no = isset($bill_challan_lines['PO No']) ? '' : invoice_po_get($conn, $user_id, $invoice_id);
            // PO Name typed on the invoice: above PO No., only when filled.
            $invoice_po_name = isset($bill_challan_lines['PO Name']) ? '' : invoice_po_name_get($conn, $user_id, $invoice_id);
            if($invoice_po_name !== ''){ ?>
            <div class="line"<?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'bt_po_name'); ?>>
                <span class="label">PO Name</span>
                <span class="value"><?= htmlspecialchars($invoice_po_name); ?></span>
            </div>
            <?php }
            if($invoice_po_no !== ''){ ?>
            <div class="line"<?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'bt_po_no'); ?>>
                <span class="label">PO No.</span>
                <span class="value"><?= htmlspecialchars($invoice_po_no); ?></span>
            </div>
            <?php }
            // Create Invoice(DO): the DO No.s sold on this invoice, highlighted.
            require_once __DIR__ . '/../includes/do_sales_helper.php';
            $invoice_do_nos = do_sales_invoice_do_nos($conn, $invoice_id);
            if($invoice_do_nos !== ''){ ?>
            <div class="line">
                <span class="label">DO No.</span>
                <span class="value"><strong style="background:#fff3cd;border:1px solid #f0c36d;border-radius:3px;padding:0 6px;-webkit-print-color-adjust:exact;print-color-adjust:exact"><?= htmlspecialchars($invoice_do_nos); ?></strong></span>
            </div>
            <?php } ?>

            <div class="line"<?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'bt_address'); ?>>
                <span class="label"<?= $bt_part('btl_address'); ?>>Address</span>
                <span class="value"<?= $bt_part('btv_address'); ?>><?= htmlspecialchars((string)($invoice['address'] ?? '')); ?></span>
            </div>
            <?php foreach($bill_challan_after as $challan_label => $challan_value){ ?>
            <div class="line">
                <span class="label"><?= htmlspecialchars($challan_label); ?></span>
                <span class="value"><?= htmlspecialchars($challan_value); ?></span>
            </div>
            <?php } ?>
        </div>

        <?php // Paid / Due status: right of Bill To, level with the middle of its box. ?>
        <div class="invoice-meta<?= $bill_challan_scm !== '' ? ' has-scm' : ''; ?>">
            <?php if($bill_challan_scm !== ''){ ?>
            <div class="panel scm-panel"<?= invoice_pad_ui_part_attr($invoice_pad_ui, 'scm'); ?><?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'scm'); ?>>
                <div class="panel-title">SCM Name</div>
                <div><strong><?= htmlspecialchars($bill_challan_scm); ?></strong></div>
            </div>
            <?php } ?>
            <?php if(!$is_eshop_invoice && !$net_only){ ?>
            <span class="status <?= $status_class[$invoice['payment_status']] ?? 'status-due'; ?>"<?= $invoice_part_style('status'); ?><?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'status'); ?>>
                <?= $status_label[$invoice['payment_status']] ?? 'Due'; ?>
            </span>
            <?php } ?>
        </div>

    </section>

    <?php
    // "BDT " before the amounts below: Move Objects shows × on each; any one removes them all
    // (↺ brings them back), saved as cur_off (user, 2027-01-02).
    $inv_cur_n = 0;
    $inv_cur = function () use (&$inv_cur_n, $invoice_pad_ui) {
        return '<span class="inv-cur"' . invoice_pad_ui_remove_attr($invoice_pad_ui, 'cur') . '>BDT </span>';
    };
    ?>
    <?php // The products table (SL, Product, Qty…): its own part, so Move Objects can move / resize it. ?>
    <table class="items"<?= invoice_pad_ui_part_attr($invoice_pad_ui, 'items'); ?><?= invoice_pad_ui_cols_attr($invoice_pad_ui, 'items'); ?>>
        <thead>
        <tr>
            <th<?= invoice_pad_ui_col('sl'); ?> style="width:7%;">SL</th>
            <th<?= invoice_pad_ui_col('product'); ?>>Product</th>
            <?php if($print_brand_code){ ?><th<?= invoice_pad_ui_col('brand'); ?> style="width:14%;text-align:center">Brand</th><th<?= invoice_pad_ui_col('code'); ?> style="width:12%;text-align:center"><?= $print_model_column ? 'Model' : 'Code'; ?></th><?php } ?>
            <th<?= invoice_pad_ui_col('qty'); ?> class="text-right" style="width:15%;">Qty</th>
            <?php // A product discount (Dis on Create Invoice): the price before it, then the price after it. ?>
            <th<?= invoice_pad_ui_col('price'); ?> class="text-right" style="width:<?= $pos_show_discount ? '14' : '18'; ?>%;">Unit Price</th>
            <?php if($pos_show_discount){ ?><th<?= invoice_pad_ui_col('after'); ?> class="text-right" style="width:14%;">After Dis.</th><?php } ?>
            <th<?= invoice_pad_ui_col('total'); ?> class="text-right" style="width:18%;">Total</th>
        </tr>
        </thead>
        <tbody>
        <?php if(empty($items)){ ?>
        <tr>
            <td colspan="<?= ($print_brand_code ? 7 : 5) + ($pos_show_discount ? 1 : 0); ?>" class="text-center muted">No invoice items found.</td>
        </tr>
        <?php } ?>

        <?php foreach($print_items as $index => $item){ ?>
        <tr>
            <td><?= $index + 1; ?></td>
            <td>
                <?= invoice_print_item_name_html($item); ?>
                <?php $iv_line = invoice_print_variant_line($item); if($iv_line !== ''){ ?><div style="font-size:85%;color:#000"><?= htmlspecialchars($iv_line); ?></div><?php } ?>
                <?php $iw_text = function_exists('invoice_item_warranty_text') ? invoice_item_warranty_text($item, $invoice['invoice_date']) : ''; if($iw_text !== ''){ ?><br><small><?= htmlspecialchars($iw_text); ?></small><?php } ?>
            </td>
            <?php if($print_brand_code){ ?><td style="text-align:center"><?= htmlspecialchars(trim((string)($item['sub_category'] ?? ''))); ?><?php $ip_model = $print_model_map[(int)($item['product_id'] ?? 0)] ?? ''; if($ip_model !== '' && !$print_model_column){ ?><div style="font-size:80%;color:#000">[Model: <?= htmlspecialchars($ip_model); ?>]</div><?php } ?></td><td style="text-align:center"><?= htmlspecialchars($print_model_column ? $ip_model : trim((string)($item['sku'] ?? ''))); ?></td><?php } ?>
            <td class="text-right"><?= htmlspecialchars(invoice_qty_display($item['quantity'], $item['unit_price']) . qty_unit_suffix($qty_units, $item['product_id'] ?? 0)); ?></td>
            <?php if($pos_show_discount){ $iv_before = (float)($item['pos_price'] ?? $item['unit_price']); ?>
            <td class="text-right"><?= $inv_cur(); ?><?= number_format($iv_before,2); ?></td>
            <td class="text-right"><?= abs($iv_before - (float)$item['unit_price']) > 0.004 ? $inv_cur() . number_format($item['unit_price'],2) : '-'; ?></td>
            <?php }else{ ?>
            <td class="text-right"><?= $inv_cur(); ?><?= number_format($item['unit_price'],2); ?></td>
            <?php } ?>
            <td class="text-right"><?= $inv_cur(); ?><?= number_format($item['total_price'],2); ?></td>
        </tr>
        <?php } ?>
        </tbody>
    </table>

    <?php if(!empty($charges)){ ?>
    <table class="items">
        <thead>
        <tr>
            <th>Charge</th>
            <th style="width:20%;">Type</th>
            <th class="text-right" style="width:22%;">Amount</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach($charges as $charge){ ?>
        <tr>
            <td><?= htmlspecialchars($charge['charge_name']); ?></td>
            <td><?= htmlspecialchars(ucfirst($charge['charge_type'])); ?></td>
            <td class="text-right"><?= $inv_cur(); ?><?= number_format($charge['amount'],2); ?></td>
        </tr>
        <?php } ?>
        </tbody>
    </table>
    <?php } ?>

    <?php $invoice_cheque = function_exists('cheque_print_details') ? cheque_print_details($conn, $user_id, 'invoice', $invoice_id) : null; ?>
    <?php // The price block: its own part, so Move Objects can move / resize it. ?>
    <section class="summary<?= $invoice_cheque ? ' has-cheque' : ''; ?>"<?= invoice_pad_ui_part_attr($invoice_pad_ui, 'summary'); ?>>
        <?php if($invoice_cheque){ ?>
        <div class="cheque-box">
            <div class="cheque-box-title">Cheque Payment</div>
            <table>
                <tr><td>Cheque No.</td><td><?= htmlspecialchars($invoice_cheque['cheque_no']); ?></td></tr>
                <tr><td>Cheque Date</td><td><?= htmlspecialchars($invoice_cheque['cheque_date']); ?></td></tr>
                <?php if($invoice_cheque['bank_name'] !== ''){ ?><tr><td>Bank</td><td><?= htmlspecialchars($invoice_cheque['bank_name']); ?></td></tr><?php } ?>
                <?php if($invoice_cheque['amount'] !== null){ ?><tr><td>Amount</td><td><?= $inv_cur(); ?><?= number_format($invoice_cheque['amount'], 2); ?></td></tr><?php } ?>
            </table>
        </div>
        <?php } ?>
        <?php // Each row (Net Amount, Previous Due, Total, Paid / Received, Return, Due…) removable with × (Move Objects). ?>
        <table>
            <?php // Total Amount Only: this is the one row, always printed (its × is not offered). ?>
            <tr<?= ($is_eshop_invoice || $net_only) ? ' class="grand"' : ''; ?><?= $net_only ? '' : invoice_pad_ui_remove_attr($invoice_pad_ui, 'sum_net'); ?>>
                <td><?= $is_eshop_invoice ? 'Total' : ($net_only ? 'Total Amount' : 'Net Amount'); ?></td>
                <td class="text-right"><?= $inv_cur(); ?><?= number_format($sale_amount,2); ?></td>
            </tr>
            <?php if(!$net_only){ ?>
            <?php if($show_balance_context_line){ ?>
            <tr<?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'sum_prev'); ?>>
                <td><?= htmlspecialchars($balance_context_label); ?></td>
                <td class="text-right"><?= $inv_cur(); ?><?= number_format($balance_context_amount,2); ?></td>
            </tr>
            <?php if($show_due_total_line){ ?>
            <tr<?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'sum_total'); ?>>
                <td><?= htmlspecialchars($sale_with_previous_due_label); ?></td>
                <td class="text-right"><?= $inv_cur(); ?><?= number_format($sale_with_previous_due_display,2); ?></td>
            </tr>
            <?php } ?>
            <?php } ?>
            <?php if(!$is_eshop_invoice && $cash_box_received !== null){ ?><tr<?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'sum_received'); ?>>
                <td>Received</td>
                <td class="text-right"><?= $inv_cur(); ?><?= number_format($cash_box_received,2); ?></td>
            </tr>
            <tr<?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'sum_return'); ?>>
                <td>Return</td>
                <td class="text-right"><?= $inv_cur(); ?><?= number_format($cash_box_return,2); ?></td>
            </tr><?php }elseif(!$is_eshop_invoice){ ?><tr<?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'sum_paid'); ?>>
                <td>Paid</td>
                <td class="text-right"><?= $inv_cur(); ?><?= number_format($cash_paid_amount,2); ?></td>
            </tr><?php } ?><?php if(!$is_eshop_invoice){ ?>
            <?php if($show_balance_line){ ?>
            <tr class="grand"<?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'sum_due'); ?>>
                <td><?= htmlspecialchars($total_balance_label); ?></td>
                <td class="text-right"><?= $inv_cur(); ?><?= number_format($total_balance_display,2); ?></td>
            </tr>
            <?php } ?><?php } ?>
            <?php } // net only ?>
        </table>
    </section>

    <?php if(!$hide_invoice_notes && !empty($invoice['notes'])){ ?>
    <section class="notes">
        <strong>Notes:</strong>
        <?= nl2br(htmlspecialchars($invoice['notes'])); ?>
    </section>
    <?php } ?>

    <?php if($invoice_created_by_text !== ''){ ?>
    <section class="notes">
        <strong><?= htmlspecialchars($invoice_created_by_text); ?></strong>
    </section>
    <?php } ?>

    <?php if($grid_company_seal || $grid_paid_seal){ ?>
    <section class="stamp-grid">
        <?php if($grid_company_seal){ ?>
        <div class="stamp-card">
            <img src="<?= htmlspecialchars($company_seal_url); ?>" alt="Company Seal" data-stamp="seal">
        </div>
        <?php } ?>

        <?php if($grid_paid_seal){ ?>
        <div class="stamp-card paid">
            <img src="<?= htmlspecialchars($paid_seal_url); ?>" alt="Paid Seal" data-stamp="paid">
        </div>
        <?php } ?>
    </section>
    <?php } ?>

    <div class="print-end">
    <section class="signatures">
        <div class="signature-line"<?= invoice_pad_ui_part_attr($invoice_pad_ui, 'sign1'); ?><?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'sign1'); ?>>Customer Signature</div>
        <div class="signature-line"<?= invoice_pad_ui_part_attr($invoice_pad_ui, 'sign2'); ?><?= invoice_pad_ui_remove_attr($invoice_pad_ui, 'sign2'); ?>><?php if(defined('INVOICE_PUBLIC_VIEW')){ // The invoice opened from its shared link: signed by the company. ?><span class="digital-sign"><span class="digital-sign-tick">&#10004;</span>Digitally Signed</span><?php } ?>Authorized Signature</div>
    </section>

    <?= print_promo_html($conn); ?>

    <?php // Thank-you note and Powered by: moved together as one part. ?>
    <div<?= invoice_pad_ui_part_attr($invoice_pad_ui, 'thanks'); ?>>
    <div class="footer-note">
        <?= htmlspecialchars(print_thanks_text($conn)); ?>
    </div>

<?= printing_powered_by_html(); ?>
    </div>
    </div>
    <?php } ?>
</div>
</main>
<?= invoice_pad_ui_script($invoice_pad_ui); ?>

</body>
</html>
