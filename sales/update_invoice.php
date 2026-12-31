<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/transaction_helper.php';
require_once '../includes/wallet_helper.php';
require_once '../includes/wallet_split_helper.php';
// Money comes in: the Cheque Payment wallet is allowed (also as a Multi-wallet part).
$GLOBALS['wallet_list_include_cheque'] = true;
require_once '../includes/invoice_charge_helper.php';
require_once '../includes/invoice_posting_helper.php';
require_once '../includes/customer_due_allocation_helper.php';
require_once '../includes/fifo_inventory_helper.php';
require_once '../includes/pending_invoice_stock_helper.php';
require_once '../includes/negative_stock_helper.php';
require_once '../includes/product_category_helper.php';
require_once '../includes/staff_helper.php';
require_once '../includes/restaurant_table_helper.php';
require_once '../includes/invoice_reference_helper.php';
require_once '../includes/branch_context_helper.php';
require_once '../includes/sales_refund_helper.php';

$user_id = $_SESSION['user_id'];
ensure_invoice_posting_columns($conn);
ensure_invoice_charge_columns($conn);
ensure_fifo_inventory_tables($conn);
ensure_staff_table($conn);
ensure_restaurant_tables_table($conn);
ensure_invoice_reference_columns($conn);
$table_system_is_enabled = table_system_enabled($conn, $user_id);
$restaurant_invoice_reference_enabled = $table_system_is_enabled && restaurant_invoice_reference_enabled($conn, $user_id);
$restaurant_invoice_reference_type = $table_system_is_enabled ? restaurant_invoice_reference_type($conn, $user_id) : 'staff';

if($_SERVER['REQUEST_METHOD'] != 'POST'){
    header("Location: invoice_list.php");
    exit;
}

require_once '../includes/service_warranty_helper.php';
$invoice_warranty_enabled = invoice_warranty_prepare($conn);

// CREATE TABLE must not run inside the transaction.
ensure_wallet_splits_table($conn);
ensure_cheque_tables($conn);

// PO No. (optional): its column is made before the transaction (ALTER TABLE would end it).
require_once '../includes/invoice_po_helper.php';
invoice_po_schema($conn);
// Sale with Any Branch: its columns before the transaction too.
require_once '../includes/sale_any_branch_helper.php';
sale_any_branch_schema($conn);
mysqli_begin_transaction($conn);

try{

    $invoice_id     = (int)$_POST['invoice_id'];
    require_branch_record_access($conn, 'invoices', $invoice_id, 'invoice_list.php');
    // Route Sales: a settled sheet's invoices stay as settled.
    require_once '../includes/route_sales_helper.php';
    if(($route_lock = route_sales_invoice_lock_message($conn, (int)$_SESSION['user_id'], $invoice_id)) !== ''){ header('Location: invoice_list.php?error=' . urlencode($route_lock)); exit; }
    $customer_id    = (int)$_POST['customer_id'];
    // The invoice date can be changed on edit (not to a future day); without a valid
    // posted date the saved one is kept. The wallet entries and the invoice's own payment
    // are written again below with this date.
    $date_stmt = mysqli_prepare($conn, 'SELECT invoice_date FROM invoices WHERE id=? AND user_id=? LIMIT 1');
    mysqli_stmt_bind_param($date_stmt, 'ii', $invoice_id, $user_id);
    mysqli_stmt_execute($date_stmt);
    $invoice_date = (string)(mysqli_fetch_row(mysqli_stmt_get_result($date_stmt))[0] ?? '');
    if($invoice_date === ''){
        throw new Exception('Invoice not found.');
    }
    $posted_invoice_date = trim((string)($_POST['invoice_date'] ?? ''));
    if($posted_invoice_date !== ''){
        $parsed_invoice_date = DateTime::createFromFormat('!Y-m-d', $posted_invoice_date);
        if(!$parsed_invoice_date || $parsed_invoice_date->format('Y-m-d') !== $posted_invoice_date){
            throw new Exception('Enter a valid invoice date.');
        }
        if($posted_invoice_date > date('Y-m-d')){
            throw new Exception('Invoice date cannot be in the future.');
        }
        $invoice_date = $posted_invoice_date;
    }

    // Product charges turn each posted base price into the final unit price.
    // Charges already saved on this invoice stay usable even if hidden since.
    $posted_prices = $_POST['price'] ?? [];
    $item_charge_breakdown = invoice_apply_product_charges(
        invoice_product_charge_types($conn, $user_id, $invoice_id),
        $_POST['product_id'] ?? [],
        $posted_prices,
        $_POST['item_charge'] ?? []
    );
    $_POST['price'] = $posted_prices;
    $_POST['line_total'] = stock_line_totals($_POST['product_id'] ?? [], $_POST['qty'] ?? [], $_POST['price'] ?? []);
    $grand_total = array_sum($_POST['line_total']);
    foreach (($_POST['charge_id'] ?? []) as $key => $charge_id) {
        $amount = (float)($_POST['charge_amount'][$key] ?? 0);
        if (!is_finite($amount) || $amount < 0) throw new Exception('Invalid invoice charge.');
        if ($amount == 0) continue;
        $charge_stmt = mysqli_prepare($conn, 'SELECT charge_type FROM invoice_charge_types WHERE id=? AND user_id=?' . invoice_level_charge_sql());
        mysqli_stmt_bind_param($charge_stmt, 'ii', $charge_id, $user_id);
        mysqli_stmt_execute($charge_stmt);
        $charge = mysqli_fetch_assoc(mysqli_stmt_get_result($charge_stmt));
        if (!$charge) throw new Exception('Invoice charge not found.');
        $grand_total += normalize_charge_type($charge['charge_type']) === 'less' ? -$amount : $amount;
    }
    $paid_amount    = (float)$_POST['paid_amount'];

    if(!is_finite($paid_amount) || $paid_amount < 0){
        throw new Exception("Paid Amount cannot be negative.");
    }

    // Create Invoice (Cash Box) invoice: edited the same way; the cash must cover the Grand Total.
    $cash_box_received = isset($_POST['cash_received']) && trim((string)$_POST['cash_received']) !== ''
        ? round((float)$_POST['cash_received'], 2)
        : null;
    if($cash_box_received !== null && $cash_box_received < round($grand_total, 2)){
        throw new Exception("Receive Amount is less than the Grand Total.");
    }

    $receive_wallet_id =
    (int)($_POST['receive_wallet_id']);
    // Multi-wallet: the paid amount is split over wallets (receive_wallet_id stays 0).
    $receive_multi_wallet = is_multi_wallet_value($_POST['receive_wallet_id'] ?? '');
    $due_amount     = (float)$_POST['due_amount'];

    $payment_status = $_POST['payment_status'];
    $notes          = trim($_POST['notes']);
    $existing_reference_stmt = mysqli_prepare($conn, 'SELECT staff_id, restaurant_table_id FROM invoices WHERE id=? AND user_id=? LIMIT 1');
    mysqli_stmt_bind_param($existing_reference_stmt, 'ii', $invoice_id, $user_id);
    mysqli_stmt_execute($existing_reference_stmt);
    $existing_reference = mysqli_fetch_assoc(mysqli_stmt_get_result($existing_reference_stmt)) ?: [];
    $staff_id       = array_key_exists('staff_id', $_POST) ? (int)$_POST['staff_id'] : (int)($existing_reference['staff_id'] ?? 0);
    $restaurant_table_id = array_key_exists('restaurant_table_id', $_POST) ? (int)$_POST['restaurant_table_id'] : (int)($existing_reference['restaurant_table_id'] ?? 0);
    if(!$table_system_is_enabled){ $staff_id = 0; $restaurant_table_id = 0; }
    $invoice_has_reference = (int)($existing_reference['staff_id'] ?? 0) > 0 || (int)($existing_reference['restaurant_table_id'] ?? 0) > 0;
    if($restaurant_invoice_reference_enabled && $invoice_has_reference && (($restaurant_invoice_reference_type === 'table' && $restaurant_table_id <= 0) || ($restaurant_invoice_reference_type === 'staff' && $staff_id <= 0))){
        throw new Exception('Please select a reference before updating the invoice.');
    }

    if($restaurant_table_id > 0 && $staff_id === 0){
        $table_staff_stmt = mysqli_prepare($conn, "SELECT staff_id FROM restaurant_tables WHERE id=? AND user_id=? AND status='active'");
        mysqli_stmt_bind_param($table_staff_stmt, 'ii', $restaurant_table_id, $user_id);
        mysqli_stmt_execute($table_staff_stmt);
        $table_staff = mysqli_fetch_assoc(mysqli_stmt_get_result($table_staff_stmt));
        $staff_id = (int)($table_staff['staff_id'] ?? 0);
        if($staff_id <= 0) throw new Exception('The selected table is not assigned to a staff member.');
    }
    if($staff_id > 0){
        $stmt = mysqli_prepare($conn, "SELECT id FROM staff WHERE id=? AND user_id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $staff_id, $user_id); mysqli_stmt_execute($stmt);
        if(mysqli_num_rows(mysqli_stmt_get_result($stmt)) === 0){ throw new Exception('Selected staff is not valid.'); }
    }
    if($restaurant_table_id > 0){
        $stmt = mysqli_prepare($conn, "SELECT id FROM restaurant_tables WHERE id=? AND user_id=? AND staff_id=? AND status='active'");
        mysqli_stmt_bind_param($stmt, 'iii', $restaurant_table_id, $user_id, $staff_id); mysqli_stmt_execute($stmt);
        if(mysqli_num_rows(mysqli_stmt_get_result($stmt)) === 0){ throw new Exception('Selected table is not assigned to the selected staff.'); }
    }

    $invoice_sql = mysqli_query(
    $conn,
    "SELECT
    invoice_no,
    customer_id,
    paid_amount,
    receive_wallet_id,
    accounting_status,
    branch_id
FROM invoices
WHERE id={$invoice_id}
AND user_id={$user_id} FOR UPDATE"
);

$invoice_row = mysqli_fetch_assoc($invoice_sql);
sales_refund_protect_invoice($conn,(int)$user_id,$invoice_id);
// Edit Any Invoice: its returns are undone and removed before its lines change.
if(invoice_edit_any_enabled($conn, (int)$user_id)) invoice_edit_any_drop_returns($conn, (int)$user_id, $invoice_id);

if(!$invoice_row){
    throw new Exception("Invoice Not Found.");
}

if(!can_modify_customer_invoice(
    $conn,
    $user_id,
    $invoice_id,
    (int)$invoice_row['customer_id']
)){
    throw new Exception(customer_invoice_modify_lock_message());
}

// Customer changed (Edit Invoice): only from one existing customer to another whose invoices are
// all older than this one (so it becomes their last invoice); Partner Shops are not moved.
$customer_changed = $customer_id !== (int)$invoice_row['customer_id'];
if($customer_changed){
    if((int)$invoice_row['customer_id'] <= 0 || $customer_id <= 0){
        throw new Exception('The customer of this invoice cannot be changed.');
    }
    $new_customer_row = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, customer_name FROM customers WHERE id=' . (int)$customer_id . ' AND user_id=' . (int)$user_id . ' LIMIT 1'));
    if(!$new_customer_row){
        throw new Exception('Select a valid customer.');
    }
    if(latest_existing_customer_invoice_id($conn, $user_id, $customer_id) > (int)$invoice_id){
        throw new Exception($new_customer_row['customer_name'] . ' already has a later invoice, so this invoice cannot be moved to them.');
    }
    if(customer_invoice_is_partner_customer($conn, $user_id, (int)$invoice_row['customer_id']) || customer_invoice_is_partner_customer($conn, $user_id, $customer_id)){
        throw new Exception('A Partner Shop invoice cannot be moved to another customer.');
    }
}

$invoice_no = $invoice_row['invoice_no'];

$old_customer_id = (int)$invoice_row['customer_id'];
$old_paid_amount = (float)$invoice_row['paid_amount'];
$old_wallet_id =
    (int)$invoice_row['receive_wallet_id'];
$is_posted = !invoice_is_pending($invoice_row);

// What each wallet received before this edit, and the new split (if Multi-wallet).
// The wallets of the split must belong to the invoice's branch.
$old_receive_splits = wallet_splits_get($conn, $user_id, 'invoice', $invoice_id);
$receive_splits = ($receive_multi_wallet && $paid_amount > 0)
    ? multi_wallet_post_splits($conn, $user_id, $paid_amount, false, (int)$invoice_row['branch_id'])
    : [];

if($receive_splits){
    wallet_splits_save($conn, $user_id, 'invoice', $invoice_id, $receive_splits);
}elseif($old_receive_splits){
    wallet_splits_delete($conn, $user_id, 'invoice', $invoice_id);
}

// Cheque Payment: a passed / bounced cheque locks the invoice; a new cheque needs its details.
// Part of a Partner Shop settlement: saving would drop its settled payment on one side only.
require_once '../includes/partner_shop_flag_helper.php';
$settle_lock = partner_settlement_lock_message($conn, $user_id, 'invoice', $invoice_id);
if($settle_lock !== ''){
    throw new Exception($settle_lock);
}
$cheque_lock = cheque_document_lock_message($conn, $user_id, 'invoice', $invoice_id);
if($cheque_lock !== ''){
    throw new Exception($cheque_lock);
}
$uses_cheque = $paid_amount > 0 && (is_cheque_wallet($conn, $receive_wallet_id)
    || array_filter(array_keys($receive_splits), fn($wallet_id) => is_cheque_wallet($conn, $wallet_id)));
if($uses_cheque){
    // A cheque is followed up with its customer: not for Instant Customer.
    if($customer_id <= 0){
        throw new Exception("Instant Customer cannot pay by Cheque. Enter the customer (name and phone) or choose another wallet.");
    }
    $cheque_error = cheque_details_error(cheque_request_details());
    if($cheque_error !== ''){
        throw new Exception($cheque_error);
    }
    if(!$is_posted){
        cheque_save_draft($conn, $user_id, 'invoice', $invoice_id, cheque_request_details());
    }
}

// Partner Shop: what a later invoice or a receipt paid on this one is unhooked first and stays
// the partner's payment (a credit that this invoice may use again below); the wallet keeps it.
if($is_posted && customer_invoice_unhook_foreign_payments($conn, $user_id, $old_customer_id)){
    $old_paid_amount = max(0, round($old_paid_amount - customer_invoice_detach_foreign_payments($conn, $user_id, $invoice_id), 2));
}

if($is_posted && $old_customer_id > 0){
    rollback_customer_previous_due_payment_allocation(
        $conn,
        $user_id,
        $old_customer_id,
        $invoice_no
    );
}

$customer_balance_before_invoice = $customer_id > 0
    ? customer_signed_balance_total($conn, $user_id, $customer_id, $invoice_id)
    : 0;
$customer_balance_before_invoice += customer_source_invoice_all_payment_total(
    $conn,
    $user_id,
    $customer_id,
    $invoice_id,
    $invoice_no
);
$previous_due_total = max($customer_balance_before_invoice, 0);
$outstanding_amount_total = abs(min($customer_balance_before_invoice, 0));

// Instant customer: paid in full once posted; a pending invoice may keep less (even 0) until Pay & Print.
if($customer_id === 0 && $is_posted && abs($paid_amount - $grand_total) > 0.01){
    throw new Exception("For instant customers, the Paid Amount must be equal to the Grand Total.");
}
if($customer_id === 0 && !$is_posted && $paid_amount > $grand_total + 0.01){
    throw new Exception("Paid Amount cannot exceed the Grand Total.");
}
// Existing customers may overpay; any extra amount becomes outstanding payable credit.

$current_invoice_cash_payment = min($paid_amount, $grand_total);
$applied_outstanding_amount = min(
    $outstanding_amount_total,
    max($grand_total - $current_invoice_cash_payment, 0)
);
$current_invoice_payment = min(
    $current_invoice_cash_payment + $applied_outstanding_amount,
    $grand_total
);
$remaining_after_current = max(
    ($paid_amount + $applied_outstanding_amount) - $current_invoice_payment,
    0
);
$previous_due_payment = min($remaining_after_current, $previous_due_total);
$outstanding_payable = max($remaining_after_current - $previous_due_payment, 0);
$due_amount = $grand_total - $current_invoice_payment;

if($outstanding_payable > 0.01){
    $due_amount = -$outstanding_payable;
}

if($due_amount <= 0){
    $payment_status = 'paid';
    if(abs($due_amount) <= 0.01){
        $due_amount = 0;
    }
}elseif($current_invoice_cash_payment > 0 || $applied_outstanding_amount > 0){
    $payment_status = 'partial';
}else{
    $payment_status = 'due';
}

    /*
    ==========================================
    OLD STOCK RESTORE
    ==========================================
    */

    // Sale with Any Branch: what the old lines brought from other branches (it is here now).
    $any_branch_old_map = sale_any_branch_saved_map($conn, $invoice_id);

    // The old lines' serials go back to stock; the new lines take theirs again.
    product_serial_release_invoice($conn, $user_id, $invoice_id);

    $sql = "SELECT id, product_id, quantity
            FROM invoice_items
            WHERE invoice_id=?";

    $stmt = mysqli_prepare($conn,$sql);

    mysqli_stmt_bind_param(
        $stmt,
        "i",
        $invoice_id
    );

    mysqli_stmt_execute($stmt);

    $result = mysqli_stmt_get_result($stmt);

    while($row = mysqli_fetch_assoc($result)){

        if(!$is_posted){
            continue;
        }

        if(!product_uses_stock($conn, (int)$row['product_id'], $user_id)){
            continue;
        }

        fifo_inventory_restore_invoice_item($conn, (int)$row['id']);

        $sql2 = "UPDATE products
                 SET current_stock =
                     current_stock + ?
                 WHERE id=?
                 AND user_id=?";

        $stmt2 = mysqli_prepare($conn,$sql2);

        mysqli_stmt_bind_param(
            $stmt2,
            "dii",
            $row['quantity'],
            $row['product_id'],
            $user_id
        );

        mysqli_stmt_execute($stmt2);
    }

    /*
    ==========================================
    DELETE OLD DATA
    ==========================================
    */

    mysqli_query(
    $conn,
    "DELETE FROM customer_payments
     WHERE invoice_id={$invoice_id}"
    );

    invoice_delete_item_charges($conn, $user_id, $invoice_id);

    mysqli_query(
        $conn,
        "DELETE FROM invoice_items
         WHERE invoice_id={$invoice_id}"
    );

    mysqli_query(
        $conn,
        "DELETE FROM invoice_charges
         WHERE invoice_id={$invoice_id}"
    );

mysqli_query(

    $conn,

    "DELETE FROM stock_transactions

     WHERE user_id={$user_id}

     AND reference_no='".$invoice_no."'

     AND transaction_type IN ('stock_out','stock_in')"

);

    /*
    ==========================================
    UPDATE INVOICE
    ==========================================
    */

if(!empty($customer_changed)){
    $new_customer_name = (string)$new_customer_row['customer_name'];
    $name_stmt = mysqli_prepare($conn, 'UPDATE invoices SET customer_name=? WHERE id=? AND user_id=?');
    mysqli_stmt_bind_param($name_stmt, 'sii', $new_customer_name, $invoice_id, $user_id);
    mysqli_stmt_execute($name_stmt);
}
if(isset($_POST['po_no'])) invoice_po_save($conn, (int)$user_id, (int)$invoice_id, $_POST['po_no']);
if(isset($_POST['po_name'])) invoice_po_name_save($conn, (int)$user_id, (int)$invoice_id, $_POST['po_name']);

$sql = "UPDATE invoices SET

            customer_id=?,
            receive_wallet_id=?,
            invoice_date=?,
            total_amount=?,
            notes=?,
            staff_id=?,
            restaurant_table_id=?,
            paid_amount=?,
            due_amount=?,
            payment_status=?

        WHERE id=?
        AND user_id=?";

    $stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param(

    $stmt,

    "iisdsiiddsii",

        $customer_id,
        $receive_wallet_id,
        $invoice_date,
        $grand_total,
        $notes,
        $staff_id,
        $restaurant_table_id,
        $paid_amount,
        $due_amount,
        $payment_status,
        $invoice_id,
        $user_id

);

    mysqli_stmt_execute($stmt);

    /*
    ==========================================
    SAVE NEW ITEMS
    ==========================================
    */

    $product_ids = $_POST['product_id'];
    $qtys        = $_POST['qty'];
    $prices      = $_POST['price'];
    $totals      = $_POST['line_total'];
    $variant_names = $_POST['variant_name'] ?? [];
    $positive_qty_totals = [];

    // Sale with Any Branch: bring more from a branch, or send back what is no longer sold
    // (each a new Product Send record). With the option off nothing is moved (what was brought
    // stays at this branch).
    $any_branch_on = sale_any_branch_enabled($conn, (int)$user_id);
    $any_branch_sources = $any_branch_on ? (array)($_POST['source_branch_id'] ?? []) : [];
    $any_branch_new_map = $any_branch_sources ? sale_any_branch_line_map((array)$product_ids, (array)$qtys, (array)$variant_names, $any_branch_sources, (int)$invoice_row['branch_id']) : [];
    // Sell at Zero Stock: lines their branch cannot fill are sold straight from it (not moved).
    $any_branch_direct = $any_branch_new_map ? sale_any_branch_split_direct($conn, (int)$user_id, $any_branch_new_map, $any_branch_old_map) : [];
    if($any_branch_on && ($any_branch_old_map || $any_branch_new_map)){
        sale_any_branch_apply($conn, (int)$user_id, (int)$invoice_row['branch_id'], $any_branch_old_map, $any_branch_new_map, $invoice_no);
    }

    foreach($product_ids as $key=>$product_id){

        if(empty($product_id)){
            continue;
        }

        $product_id = (int)$product_id;
        $variant_name = trim((string)($variant_names[$key] ?? ''));
        $line_qty = (float)($qtys[$key] ?? 0);

        if($line_qty > 0){
            if(!isset($positive_qty_totals[$product_id][$variant_name])){
                $positive_qty_totals[$product_id][$variant_name] = 0.0;
            }

            $positive_qty_totals[$product_id][$variant_name] += $line_qty;
        }
    }

    foreach($positive_qty_totals as $product_id => $variant_totals){
        foreach($variant_totals as $variant_name => $requested_qty){
        $product_snapshot = product_stock_snapshot_for_invoice(
            $conn,
            $user_id,
            (int)$product_id,
            $invoice_id,
            $variant_name
        );

        if(!$product_snapshot){
            throw new Exception("Product not found.");
        }

        if(!$product_snapshot['is_stock_product']){
            continue;
        }

        // Sell at Zero Stock (Super Admin setting): the line may take the stock below zero.
        if($requested_qty > ((float)$product_snapshot['available_stock'] + 0.0001) && !negative_stock_product_allowed($conn, $user_id, (int)$product_id)){
            throw new Exception("Not enough available stock for selected product. Pending voucher reserved this product.");
        }
        }
    }

    foreach($product_ids as $key=>$product_id){

        if(empty($product_id)){
            continue;
        }

        $product_id = (int)$product_id;
        $variant_name = trim((string)($variant_names[$key] ?? ''));
        $qty   = (int)$qtys[$key];
        $price = (float)$prices[$key];
        $total = (float)$totals[$key];

        if($qty === 0){

            throw new Exception(
                "Quantity cannot be zero."
            );

        }

        /*
==========================================
CHECK AVAILABLE STOCK
==========================================
*/

$sql = "SELECT current_stock
        FROM products
        WHERE id=?
        AND user_id=?";

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param(
    $stmt,
    "ii",
    $product_id,
    $user_id
);

mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);

$product = mysqli_fetch_assoc($result);

if(!$product){

    throw new Exception(
        "Product not found."
    );

}

$is_stock_product = product_uses_stock($conn, $product_id, $user_id);

if(!product_variant_is_valid($conn, $product_id, $user_id, $variant_name)){
    throw new Exception('Select a valid variant for the selected product.');
}

        $sql = "INSERT INTO invoice_items(

                    invoice_id,
                    product_id,
                    variant_name,
                    quantity,
                    unit_price,
                    total_price

                )

                VALUES(

                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?

                )";

        $stmt = mysqli_prepare($conn,$sql);

        mysqli_stmt_bind_param(

            $stmt,

            "iisddd",

            $invoice_id,
            $product_id,
            $variant_name,
            $qty,
            $price,
            $total

        );

        mysqli_stmt_execute($stmt);

        $invoice_item_id = mysqli_insert_id($conn);
        if($any_branch_sources && $qty > 0) sale_any_branch_mark_item($conn, $invoice_item_id, $any_branch_sources[$key] ?? 0, (int)$invoice_row['branch_id'], $any_branch_direct, $product_id, $variant_name);

        // Warranty and serial of this sold line (Inventory & Sales).
        if($invoice_warranty_enabled){
            // Serials in stock leave stock with this line; other serials are kept for warranty.
        $line_serial_text = product_serial_invoice_line($conn, $user_id, $invoice_id, $invoice_item_id, $product_id, $variant_name, $qty, $_POST['item_serial'][$key] ?? '');
        invoice_item_warranty_save($conn, $user_id, $invoice_item_id, $product_id, $_POST['item_warranty'][$key] ?? null, $line_serial_text);
        }

        if(isset($item_charge_breakdown[$key])){
            invoice_save_item_charges($conn, $user_id, $invoice_item_id, $item_charge_breakdown[$key]);
        }

        if($is_posted && $is_stock_product){

        /*
        STOCK DEDUCT AGAIN
        */

        $sql = "UPDATE products

                SET current_stock =
                    current_stock - ?

                WHERE id=?
                AND user_id=?";

        $stmt = mysqli_prepare($conn,$sql);

        mysqli_stmt_bind_param(

            $stmt,

            "dii",

            $qty,
            $product_id,
            $user_id

        );

        mysqli_stmt_execute($stmt);

        /* -----------------------------
   STOCK TRANSACTION
------------------------------ */

$stock_transaction_type = $qty < 0 ? 'stock_in' : 'stock_out';
$stock_quantity = abs($qty);

$sql = "INSERT INTO stock_transactions(

            user_id,
            product_id,
            transaction_type,
            quantity,
            note,
            txn_date,
            reference_no

        )

        VALUES(

            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?

        )";

$stmt = mysqli_prepare($conn,$sql);

$note = $qty < 0 ? "Sales Invoice Return" : "Sales Invoice";

mysqli_stmt_bind_param(

    $stmt,

    "iisdsss",

    $user_id,
    $product_id,
    $stock_transaction_type,
    $stock_quantity,
    $note,
    $invoice_date,
    $invoice_no

);

mysqli_stmt_execute($stmt);

        if($qty > 0){
            $allocation = fifo_inventory_allocate_sale(
                $conn,
                $user_id,
                $invoice_item_id,
                $product_id,
                $qty,
                $variant_name,
                true // Sell at Zero Stock, when on
            );

            if(!$allocation['success']){
                throw new Exception($allocation['error'] ?? 'FIFO allocation failed.');
            }
        }elseif($qty < 0){
            $product_cost_stmt = mysqli_prepare(
                $conn,
                "SELECT purchase_price
                 FROM products
                 WHERE id=?
                 AND user_id=?"
            );

            mysqli_stmt_bind_param($product_cost_stmt, "ii", $product_id, $user_id);
            mysqli_stmt_execute($product_cost_stmt);
            $product_cost_row = mysqli_fetch_assoc(mysqli_stmt_get_result($product_cost_stmt));
            $return_unit_cost = (float)($product_cost_row['purchase_price'] ?? 0);

            if(!fifo_inventory_add_return_batch(
                $conn,
                $user_id,
                $invoice_item_id,
                $product_id,
                $qty,
                $return_unit_cost,
                $invoice_no,
                $invoice_date
            )){
                throw new Exception("FIFO return batch failed.");
            }
        }

        }

    }

    /*
    ==========================================
    SAVE CHARGES
    ==========================================
    */

    if(isset($_POST['charge_id'])){

        foreach($_POST['charge_id'] as $key=>$charge_id){

            $charge_id = (int)$charge_id;

            $amount =
                (float)
                ($_POST['charge_amount'][$key] ?? 0);

            if($charge_id <= 0 || $amount <= 0){
                continue;
            }

            // A charge must belong to this company.  The type may later be
            // hidden/inactivated, but charges already saved on this invoice
            // remain editable when the invoice itself can be edited.
            $charge_check_stmt = mysqli_prepare(
                $conn,
                "SELECT id
                 FROM invoice_charge_types
                 WHERE id=?
                 AND user_id=?" . invoice_level_charge_sql() . "
                 LIMIT 1"
            );

            if(!$charge_check_stmt){
                throw new Exception("Invoice charge could not be validated.");
            }

            mysqli_stmt_bind_param($charge_check_stmt, "ii", $charge_id, $user_id);
            mysqli_stmt_execute($charge_check_stmt);
            $charge_check = mysqli_fetch_assoc(mysqli_stmt_get_result($charge_check_stmt));

            if(!$charge_check){
                continue;
            }

            $sql = "INSERT INTO invoice_charges(

                        invoice_id,
                        charge_type_id,
                        amount

                    )

                    VALUES(

                        ?,
                        ?,
                        ?

                    )";

            $stmt = mysqli_prepare(
                $conn,
                $sql
            );

            mysqli_stmt_bind_param(

                $stmt,

                "iid",

                $invoice_id,
                $charge_id,
                $amount

            );

            mysqli_stmt_execute($stmt);

        }

    }

    /*
    ==========================================
    CUSTOMER PAYMENT
    ==========================================
    */

    if(
        $is_posted &&
        $customer_id > 0 &&
        $paid_amount > 0
    ){

        $payment_note =
        'Invoice Payment - '.$invoice_no;

        if($current_invoice_cash_payment > 0){

        $sql = "INSERT INTO customer_payments (branch_id,

                    user_id,
                    customer_id,
                    invoice_id,
                    amount,
                    payment_date,
                    note

                ) VALUES (" . (int)(function_exists('stock_customer_branch') ? stock_customer_branch($conn) : selected_branch_id($conn, true)) . ",

                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?

                )";

        $stmt = mysqli_prepare(
            $conn,
            $sql
        );

        mysqli_stmt_bind_param(

            $stmt,

            "iiidss",

            $user_id,
            $customer_id,
            $invoice_id,
            $current_invoice_cash_payment,
            $invoice_date,
            $payment_note

        );

        mysqli_stmt_execute($stmt);

        }

    }

    if(
        $is_posted &&
        $customer_id > 0 &&
        $previous_due_payment > 0.01
    ){

        allocate_customer_previous_due_payment(
            $conn,
            $user_id,
            $customer_id,
            $invoice_id,
            $invoice_no,
            $previous_due_payment
        );

    }

    if(
        $is_posted &&
        $customer_id > 0 &&
        $outstanding_payable > 0.01
    ){

        $payment_note =
        'Outstanding Amount - '.$invoice_no;

        $sql = "INSERT INTO customer_payments (branch_id,

                    user_id,
                    customer_id,
                    invoice_id,
                    amount,
                    payment_date,
                    note

                ) VALUES (" . (int)(function_exists('stock_customer_branch') ? stock_customer_branch($conn) : selected_branch_id($conn, true)) . ",

                    ?,
                    ?,
                    ?,
                    ?,
                    CURDATE(),
                    ?

                )";

        $stmt = mysqli_prepare(
            $conn,
            $sql
        );

        mysqli_stmt_bind_param(

            $stmt,

            "iiids",

            $user_id,
            $customer_id,
            $invoice_id,
            $outstanding_payable,
            $payment_note

        );

        mysqli_stmt_execute($stmt);

    }

/*
==========================================
UPDATE WALLET
==========================================
*/

if($is_posted && ($old_receive_splits || $receive_splits)){

    // Multi-wallet before or after the edit: each wallet moves only by its own difference.
    $old_wallet_map = wallet_splits_or_single($old_receive_splits, $old_wallet_id, $old_paid_amount);
    $new_wallet_map = wallet_splits_or_single($receive_splits, $receive_wallet_id, $paid_amount);
    wallet_splits_apply_change($conn, $user_id, $old_wallet_map, $new_wallet_map, true);

    mysqli_query(
        $conn,
        "DELETE FROM transactions
         WHERE user_id={$user_id}
         AND transaction_type='sales_invoice'
         AND reference_id={$invoice_id}"
    );

    wallet_splits_record_transactions($conn, $invoice_no, $user_id, 'sales_invoice', $invoice_id, $new_wallet_map, 'Sales Invoice - ' . $invoice_no, $invoice_date, (int)$invoice_row['branch_id']);

}elseif($is_posted){

if($old_wallet_id == $receive_wallet_id){

    /*
    Same Wallet
    */

    $difference = $paid_amount - $old_paid_amount;

    if($difference != 0){

        if($difference > 0){

            credit_wallet(
                $conn,
                $receive_wallet_id,
                $user_id,
                $difference
            );

        }else{

            debit_wallet(
                $conn,
                $receive_wallet_id,
                $user_id,
                abs($difference)
            );

        }

    }

}else{

    /*
    Return Old Amount
    */

    if($old_paid_amount > 0){

        debit_wallet(
            $conn,
            $old_wallet_id,
            $user_id,
            $old_paid_amount
        );

    }

    /*
    Add New Amount
    */

    if($paid_amount > 0){

        credit_wallet(
            $conn,
            $receive_wallet_id,
            $user_id,
            $paid_amount
        );

    }

}

mysqli_query(
    $conn,
    "DELETE FROM transactions
     WHERE user_id={$user_id}
     AND transaction_type='sales_invoice'
     AND reference_id={$invoice_id}"
);

if($paid_amount > 0){

    record_wallet_transaction(
        $conn,
        $invoice_no,
        $user_id,
        $receive_wallet_id,
        'sales_invoice',
        $invoice_id,
        $paid_amount,
        'Sales Invoice - ' . $invoice_no,
        $invoice_date,
        (int)$invoice_row['branch_id']
    );

}

}

    if($cash_box_received !== null){
        require_once __DIR__ . '/../includes/invoice_cash_box_helper.php';
        invoice_cash_box_save($conn, (int)$invoice_id, (int)$user_id, $cash_box_received, $paid_amount);
    }

    mysqli_commit($conn);
    $_SESSION['success'] =
    "Invoice Updated Successfully.";

    // Update & Print: the printed invoice. Update: back to the page the invoice was opened from.
    require_once __DIR__ . '/../includes/invoice_edit_return_helper.php';
    $return_to = invoice_edit_return_path($_POST['return_to'] ?? '');
    if(($_POST['after'] ?? '') === 'print'){
        header("Location:print_invoice.php?id=" . $invoice_id);
    }elseif($return_to !== ''){
        header("Location:" . $return_to);
    }else{
        header("Location:view_invoice.php?id=" . $invoice_id);
    }

    exit;

}catch(Exception $e){

    mysqli_rollback($conn);

    $_SESSION['error'] = $e->getMessage();

    // Back to the form, still knowing where Update goes afterwards.
    require_once __DIR__ . '/../includes/invoice_edit_return_helper.php';
    $return_to = invoice_edit_return_path($_POST['return_to'] ?? '');
    header("Location:edit_invoice.php?id=" . $invoice_id . ($return_to !== '' ? '&return=' . rawurlencode($return_to) : ''));
    exit;

}
