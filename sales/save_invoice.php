<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/transaction_helper.php';
require_once '../includes/invoice_charge_helper.php';
require_once '../includes/invoice_posting_helper.php';
require_once '../includes/contact_unique_helper.php';
require_once '../includes/customer_due_allocation_helper.php';
require_once '../includes/fifo_inventory_helper.php';
require_once '../includes/product_category_helper.php';
require_once '../includes/pending_invoice_stock_helper.php';
require_once '../includes/negative_stock_helper.php';
require_once '../includes/input_validation_helper.php';
require_once '../includes/staff_helper.php';
require_once '../includes/restaurant_table_helper.php';
require_once '../includes/invoice_reference_helper.php';
require_once '../includes/branch_context_helper.php';
require_once '../includes/sales_return_helper.php';
require_once '../includes/activity_notification_helper.php';
require_once '../includes/service_warranty_helper.php';
require_once '../includes/wallet_split_helper.php';
// Sold to a Partner Shop: the reply names it and links its Partner Ledger.
require_once '../includes/partner_shop_flag_helper.php';
// Money comes in: the Cheque Payment wallet is allowed (also as a Multi-wallet part).
$GLOBALS['wallet_list_include_cheque'] = true;

$user_id = $_SESSION['user_id'];
ensure_branch_accounting_columns($conn, $user_id);
// PO No. (optional): its column is made before the transaction (ALTER TABLE would end it).
require_once '../includes/invoice_po_helper.php';
invoice_po_schema($conn);
// Its column is added here, before the transaction (an ALTER TABLE would commit it).
require_once '../includes/custom_doc_no_helper.php';
custom_doc_no_schema($conn);
// Sale with Any Branch: its columns before the transaction too.
require_once '../includes/sale_any_branch_helper.php';
sale_any_branch_schema($conn);
$branch_id = selected_branch_id($conn, true);
// Route Sales: an invoice made from a route sheet (Add Invoice) belongs to that open sheet of
// this branch; its goods come out of what the SR took (not reserved against itself).
require_once '../includes/route_sales_helper.php';
$route_sheet_id = (int)($_POST['route_sheet_id'] ?? 0);
if($route_sheet_id > 0){
    $route_sheet_row = route_sales_enabled($conn, (int)$_SESSION['user_id']) ? route_sheet_get($conn, (int)$_SESSION['user_id'], $route_sheet_id) : null;
    if(!$route_sheet_row || $route_sheet_row['status'] !== 'open' || (int)$route_sheet_row['branch_id'] !== (int)$branch_id){
        $route_sheet_id = 0;
    }
    $GLOBALS['route_sheet_current'] = $route_sheet_id;
}
// Create Invoice(DO): the DOs sold on this invoice (their products come fixed); columns before the transaction.
require_once '../includes/do_sales_helper.php';
$do_purchase_ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST['do_purchase_ids'] ?? ''))))));
if($do_purchase_ids){
    if(do_sales_enabled($conn, (int)$_SESSION['user_id'])) do_sales_schema($conn);
    else $do_purchase_ids = [];
}
$do_rows = [];
// Exchange: this invoice is paid partly with products returned from an earlier invoice.
$exchange_source_id = (int)($_POST['exchange_invoice_id'] ?? 0);

if($exchange_source_id > 0){
    sales_return_schema($conn);
}
ensure_invoice_charge_columns($conn);
ensure_invoice_posting_columns($conn);
ensure_fifo_inventory_tables($conn);
ensure_staff_table($conn);
ensure_restaurant_tables_table($conn);
ensure_invoice_reference_columns($conn);
$table_system_is_enabled = table_system_enabled($conn, $user_id);
$restaurant_invoice_reference_enabled = $table_system_is_enabled && restaurant_invoice_reference_enabled($conn, $user_id);
$restaurant_invoice_reference_type = $table_system_is_enabled ? restaurant_invoice_reference_type($conn, $user_id) : 'staff';
$is_ajax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
    || (string)($_POST['ajax'] ?? '') === '1';

function sales_generate_unique_invoice_no($conn)
{
    for($attempt = 0; $attempt < 10; $attempt++){
        $invoice_no = 'INV-' . date('ymdHis') . random_int(10, 99);

        $stmt = mysqli_prepare(
            $conn,
            "SELECT
                (SELECT COUNT(*) FROM invoices WHERE invoice_no=?) AS invoice_count,
                (SELECT COUNT(*) FROM transactions WHERE txn_no=?) AS transaction_count"
        );

        if(!$stmt){
            return $invoice_no;
        }

        mysqli_stmt_bind_param($stmt, "ss", $invoice_no, $invoice_no);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $row = $result ? mysqli_fetch_assoc($result) : null;

        if(
            (int)($row['invoice_count'] ?? 0) === 0 &&
            (int)($row['transaction_count'] ?? 0) === 0
        ){
            return $invoice_no;
        }
    }

    return 'INV-' . date('ymdHis') . random_int(100, 999);
}

if($_SERVER['REQUEST_METHOD']!='POST'){

    header("Location:create_invoice.php");
    exit;

}

$invoice_warranty_enabled = invoice_warranty_prepare($conn);

ensure_wallet_splits_table($conn);
ensure_cheque_tables($conn);

mysqli_begin_transaction($conn);

try{
    $action = $_POST['action'] ?? 'save';

    if(is_agent_user() && $action === 'print'){
        throw new Exception("Agent can only save pending sales voucher.");
    }

    $should_post = $action === 'print';
    $accounting_status = $should_post ? 'posted' : 'pending';

    $exchange_return = null;
    $exchange_credit = 0.0;
    $exchange_leftover_mode = 'cash';

    if($exchange_source_id > 0){
        if(is_agent_user() || !$should_post || !sales_return_enabled($conn, (int)$user_id)){
            throw new Exception("An exchange must be saved with Pay & Print.");
        }

        sales_refund_query($conn, 'SELECT id FROM invoices WHERE id=? AND user_id=? FOR UPDATE', 'ii', [$exchange_source_id, (int)$user_id])->get_result();
        $exchange_source = sales_return_fetch_invoice($conn, (int)$user_id, $exchange_source_id);

        if(($exchange_reason = sales_return_block_reason($exchange_source)) !== ''){
            throw new Exception($exchange_reason);
        }

        // An invoice of another branch can be exchanged here: the returned products come into this branch.

        // The new invoice is for the same customer as the returned one.
        $_POST['customer_id'] = (int)$exchange_source['customer_id'] > 0 ? (int)$exchange_source['customer_id'] : '';

        if((int)$exchange_source['customer_id'] <= 0){
            $_POST['customer_name'] = '';
            $_POST['customer_phone'] = '';
            $_POST['customer_address'] = '';
        }

        $exchange_pick = sales_return_pick($conn, $exchange_source, $_POST['ex_return_qty'] ?? [], $_POST['ex_item_condition'] ?? []);

        // The returned products go back into stock first, so they can be sold again in this same exchange.
        $exchange_return = sales_return_create(
            $conn,
            (int)$user_id,
            (int)$branch_id,
            $exchange_source,
            $exchange_pick,
            (int)($_SESSION['login_user_id'] ?? $user_id),
            trim((string)($_SESSION['login_name'] ?? '')),
            (string)($_POST['ex_note'] ?? '')
        );
        $exchange_credit = (float)$exchange_pick['total'];
        $exchange_leftover_mode = (int)$exchange_source['customer_id'] > 0 && ($_POST['exchange_leftover'] ?? '') === 'account'
            ? 'account'
            : 'cash';
    }


    $limit_sql = "SELECT
                    max_invoices_monthly,
                    (
                        SELECT COUNT(*)
                        FROM invoices
                        WHERE user_id=users.id
                        AND MONTH(invoice_date)=MONTH(CURDATE())
                        AND YEAR(invoice_date)=YEAR(CURDATE())
                    ) AS invoice_count
                  FROM users
                  WHERE id=?";

    $limit_stmt = mysqli_prepare($conn, $limit_sql);
    mysqli_stmt_bind_param($limit_stmt, "i", $user_id);
    mysqli_stmt_execute($limit_stmt);
    $limit = mysqli_fetch_assoc(mysqli_stmt_get_result($limit_stmt));

    if($limit && (int)$limit['invoice_count'] >= (int)$limit['max_invoices_monthly']){
        throw new Exception("Monthly invoice limit reached for your subscription. " . subscription_support_message());
    }

    /*
    ==========================================
    CUSTOMER
    ==========================================
    */

    $customer_id = !empty($_POST['customer_id'])
        ? (int)$_POST['customer_id']
        : 0;

    $customer_name = trim(
        $_POST['customer_name'] ?? ''
    );

    $is_instant_customer_without_profile = false;

    if($customer_id==0){

        $phone = trim(
            $_POST['customer_phone'] ?? ''
        );

        $address = trim(
            $_POST['customer_address'] ?? ''
        );

        if(
            $customer_name === '' &&
            $phone === '' &&
            $address === ''
        ){

            $customer_name =
                "Instant Customer";

            $is_instant_customer_without_profile =
                true;

        }else{

        // Member entry needs only the phone number: a phone that is already a customer
        // uses that customer; a new phone becomes a new customer. The name is optional.
        $customer_name = normalize_person_name($customer_name);
        $phone = normalize_phone_input($phone);

        if(empty($phone)){

            throw new Exception(
                "Phone Number Required."
            );

        }

        $phone_error = validate_phone_input($phone, 'Phone', true);
        if($phone_error !== ''){
            throw new Exception($phone_error);
        }

        if($customer_name !== ''){
            $name_error = validate_person_name($customer_name, 'Customer name');
            if($name_error !== ''){
                throw new Exception($name_error);
            }
        }

        $phone_key = contact_normalize_phone_for_compare($phone);
        $member_stmt = mysqli_prepare($conn, "SELECT id, phone FROM customers WHERE user_id=? AND phone<>''");
        mysqli_stmt_bind_param($member_stmt, "i", $user_id);
        mysqli_stmt_execute($member_stmt);
        $member_result = mysqli_stmt_get_result($member_stmt);
        while($member_row = mysqli_fetch_assoc($member_result)){
            if(contact_normalize_phone_for_compare($member_row['phone']) === $phone_key){
                $customer_id = (int)$member_row['id'];
                break;
            }
        }
        mysqli_stmt_close($member_stmt);

        // Without a name the member is listed by the phone number.
        if($customer_name === ''){
            $customer_name = $phone;
        }
        }

        if($customer_id === 0 && !$is_instant_customer_without_profile){

        /*
        Auto Customer Create
        */

        $sql="INSERT INTO customers(

                user_id,
                customer_name,
                phone,
                address,
                status

              )

              VALUES(

                ?,
                ?,
                ?,
                ?,
                'active'

              )";

        $stmt=mysqli_prepare(
            $conn,
            $sql
        );

        mysqli_stmt_bind_param(

            $stmt,

            "isss",

            $user_id,
            $customer_name,
            $phone,
            $address

        );

        mysqli_stmt_execute($stmt);

        $customer_id=
            mysqli_insert_id($conn);

        }

    }

    /*
    Existing Customer Name
    */

    if(!$is_instant_customer_without_profile){

    $sql="SELECT customer_name
          FROM customers
          WHERE id=?
          AND user_id=?";

    $stmt=mysqli_prepare(
        $conn,
        $sql
    );

    mysqli_stmt_bind_param(
        $stmt,
        "ii",
        $customer_id,
        $user_id
    );

    mysqli_stmt_execute($stmt);

    $result=
        mysqli_stmt_get_result($stmt);

    $customer=
        mysqli_fetch_assoc($result);

    if(!$customer){

        throw new Exception(
            "Customer Not Found."
        );

    }

    $customer_name =
        $customer['customer_name'];

    }

    /*
    ==========================================
    SUMMARY
    ==========================================
    */

    $grand_total =
        (float)$_POST['grand_total'];

    $paid_amount =
        (float)$_POST['paid_amount'];

    if($paid_amount < 0){
        throw new Exception("Paid Amount cannot be negative.");
    }

    // Create Invoice (Cash Box): the cash received must cover the whole Grand Total.
    if(isset($_POST['cash_received']) && trim((string)$_POST['cash_received']) !== ''
        && round((float)$_POST['cash_received'], 2) < round($grand_total, 2)){
        throw new Exception("Receive Amount is less than the Grand Total.");
    }
    
    $receive_wallet_id =
    (int)($_POST['receive_wallet_id'] ?? 0);
    if ($receive_wallet_id > 0) stock_require_wallet($conn, $receive_wallet_id, (int)$user_id, $branch_id);
    // Multi-wallet: the paid amount is split over this branch's wallets (receive_wallet_id stays 0).
    $receive_multi_wallet = is_multi_wallet_value($_POST['receive_wallet_id'] ?? '');
    $receive_splits = [];

    $due_amount =
        (float)$_POST['due_amount'];

    $payment_status =
        $_POST['payment_status'];

    $notes =
        trim($_POST['notes']);

    $staff_id = (int)($_POST['staff_id'] ?? 0);
    $restaurant_table_id = (int)($_POST['restaurant_table_id'] ?? 0);
    if(!$table_system_is_enabled){ $staff_id = 0; $restaurant_table_id = 0; }
    if($restaurant_invoice_reference_enabled && (($restaurant_invoice_reference_type === 'table' && $restaurant_table_id <= 0) || ($restaurant_invoice_reference_type === 'staff' && $staff_id <= 0))){
        throw new Exception('Please select a reference before saving the invoice.');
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
        $stmt = mysqli_prepare($conn, "SELECT id FROM staff WHERE id=? AND user_id=? AND status='active'");
        mysqli_stmt_bind_param($stmt, 'ii', $staff_id, $user_id); mysqli_stmt_execute($stmt);
        if(mysqli_num_rows(mysqli_stmt_get_result($stmt)) === 0){ throw new Exception('Selected staff is not valid.'); }
    }
    if($restaurant_table_id > 0){
        $stmt = mysqli_prepare($conn, "SELECT id FROM restaurant_tables WHERE id=? AND user_id=? AND staff_id=? AND status='active'");
        mysqli_stmt_bind_param($stmt, 'iii', $restaurant_table_id, $user_id, $staff_id); mysqli_stmt_execute($stmt);
        if(mysqli_num_rows(mysqli_stmt_get_result($stmt)) === 0){ throw new Exception('Selected table is not assigned to the selected staff.'); }
    }

    $product_ids = $_POST['product_id'] ?? [];
    $qtys        = $_POST['qty'] ?? [];
    $variant_names = $_POST['variant_name'] ?? [];
    $prices      = $_POST['price'] ?? [];
    // Product charges turn each posted base price into the final unit price.
    $item_charge_breakdown = invoice_apply_product_charges(
        invoice_product_charge_types($conn, $user_id),
        $product_ids,
        $prices,
        $_POST['item_charge'] ?? []
    );
    $totals      = stock_line_totals($product_ids, $qtys, $prices);
    $positive_qty_totals = [];

    $subtotal = 0;

    foreach($product_ids as $key => $product_id){
        if(empty($product_id)){
            continue;
        }

        $subtotal += (float)($totals[$key] ?? 0);

        $product_id = (int)$product_id;
        $line_qty = (float)($qtys[$key] ?? 0);
        $variant_name = trim((string)($variant_names[$key] ?? ''));

        if($line_qty > 0){
            if(!isset($positive_qty_totals[$product_id])){
                $positive_qty_totals[$product_id] = [];
            }

            if(!isset($positive_qty_totals[$product_id][$variant_name])){
                $positive_qty_totals[$product_id][$variant_name] = 0.0;
            }

            $positive_qty_totals[$product_id][$variant_name] += $line_qty;
        }
    }

    $calculated_charges = [];

    if(isset($_POST['charge_id'])){
        foreach($_POST['charge_id'] as $key => $charge_id){
            $charge_id = (int)$charge_id;
            $input_amount = (float)($_POST['charge_amount'][$key] ?? 0);

            if($input_amount <= 0){
                continue;
            }

            $charge_sql = "SELECT id, charge_type, charge_value_type
                           FROM invoice_charge_types
                           WHERE id=?
                           AND user_id=?
                           AND status='active'
                           AND show_on_invoice=1" . invoice_level_charge_sql();

            $charge_stmt = mysqli_prepare($conn, $charge_sql);
            mysqli_stmt_bind_param($charge_stmt, "ii", $charge_id, $user_id);
            mysqli_stmt_execute($charge_stmt);
            $charge = mysqli_fetch_assoc(mysqli_stmt_get_result($charge_stmt));

            if(!$charge){
                continue;
            }

            $charge_amount = calculate_invoice_charge_amount(
                $input_amount,
                $charge['charge_value_type'] ?? 'fixed',
                $subtotal
            );

            if($charge_amount <= 0){
                continue;
            }

            $calculated_charges[] = [
                'charge_id' => $charge_id,
                'amount' => $charge_amount,
                'charge_type' => normalize_charge_type($charge['charge_type'] ?? 'add'),
            ];
        }
    }

    $grand_total = $subtotal;

    foreach($calculated_charges as $charge){
        if($charge['charge_type'] === 'less'){
            $grand_total -= $charge['amount'];
        }else{
            $grand_total += $charge['amount'];
        }
    }

    // Exchange credit pays the invoice first; it is not money, so the wallet only gets the cash part.
    // What is left of the credit is refunded in cash, or kept on account (dues first, then advance).
    $cash_paid_amount = $paid_amount;
    $exchange_used = 0.0;
    $exchange_refund = 0.0;
    $exchange_leftover = 0.0;

    if($exchange_return){
        if($grand_total <= 0){
            throw new Exception("Add the new products for the exchange.");
        }

        $exchange_used = round(min($exchange_credit, $grand_total), 2);
        $exchange_leftover = round($exchange_credit - $exchange_used, 2);
        $exchange_refund = $exchange_leftover_mode === 'cash' ? $exchange_leftover : 0.0;

        if($exchange_leftover > 0 && $cash_paid_amount > 0.009){
            throw new Exception("The exchange credit covers this invoice; no payment is needed.");
        }

        $paid_amount = round($cash_paid_amount + $exchange_used, 2);
    }

    if($receive_multi_wallet && $cash_paid_amount > 0){
        if($exchange_return){
            throw new Exception("Multi-wallet cannot be used for an exchange.");
        }

        $receive_splits = multi_wallet_post_splits($conn, $user_id, $cash_paid_amount, false, $branch_id);
    }

    // Cheque Payment wallet: the cheque number, date and bank are needed.
    $uses_cheque = $cash_paid_amount > 0 && (is_cheque_wallet($conn, $receive_wallet_id)
        || array_filter(array_keys($receive_splits), fn($wallet_id) => is_cheque_wallet($conn, $wallet_id)));
    if($uses_cheque){
        if($exchange_return){
            throw new Exception("Cheque Payment cannot be used for an exchange.");
        }
        // A cheque is followed up with its customer: not for Instant Customer.
        if($customer_id <= 0){
            throw new Exception("Instant Customer cannot pay by Cheque. Enter the customer (name and phone) or choose another wallet.");
        }
        $cheque_error = cheque_details_error(cheque_request_details());
        if($cheque_error !== ''){
            throw new Exception($cheque_error);
        }
    }

    $customer_balance_before_invoice = $customer_id > 0
        ? customer_signed_balance_total($conn, $user_id, $customer_id, (int)($exchange_return["credit_id"] ?? 0))
        : 0;
    $previous_due_total = $customer_id > 0
        ? customer_previous_due_total($conn, $user_id, $customer_id, (int)($exchange_return["credit_id"] ?? 0))
        : 0;
    $outstanding_amount_total = abs(min($customer_balance_before_invoice, 0));

    // Instant customer: paid in full when the sale is posted (Pay & Print). Save Invoice (pending)
    // may keep any amount up to the total, even 0; Pay & Print on it later takes the full amount.
    if($customer_id === 0 && $should_post && abs($paid_amount - $grand_total) > 0.01){
        throw new Exception("For instant customers, the Paid Amount must be equal to the Grand Total.");
    }
    if($customer_id === 0 && !$should_post && $paid_amount > $grand_total + 0.01){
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
    }elseif($paid_amount > 0 || $applied_outstanding_amount > 0){
        $payment_status = 'partial';
    }else{
        $payment_status = 'due';
    }

    /*
    Invoice Number
    */

    $invoice_no = sales_generate_unique_invoice_no($conn);
    // "Use customized Bill No." Active: a Bill No. written on Create Invoice is the invoice number.
    require_once '../includes/custom_doc_no_helper.php';
    $custom_bill_no = custom_doc_no_clean($_POST['bill_no'] ?? '');
    $custom_bill_on = custom_doc_no_enabled($conn, (int)$user_id);
    // The box left empty: the next Bill No. is used anyway (every invoice gets one while Active).
    if($custom_bill_on && $custom_bill_no === '') $custom_bill_no = custom_doc_no_auto_bill($conn, (int)$user_id);
    if($custom_bill_no !== '' && $custom_bill_on){
        $bill_problem = custom_doc_no_problem($custom_bill_no, 45, 'Bill No.');
        if($bill_problem !== '') throw new Exception($bill_problem);
        // Saved and shown as "Bill-101" (a "Bill-" already written is not doubled).
        $custom_bill_no = 'Bill-' . preg_replace('/^BILL-/', '', $custom_bill_no);
        if(strlen($custom_bill_no) > 50) throw new Exception('Bill No. is too long.');
        // A Bill No. is used once in the company; the invoice keeps its INV- number beside it.
        $bill_check = custom_doc_no_bill_check($conn, (int)$user_id);
        $bill_user = (int)$user_id;
        mysqli_stmt_bind_param($bill_check, 'iss', $bill_user, $custom_bill_no, $custom_bill_no);
        mysqli_stmt_execute($bill_check);
        if((int)(mysqli_fetch_row(mysqli_stmt_get_result($bill_check))[0] ?? 0) > 0) throw new Exception('Bill No. ' . $custom_bill_no . ' is already used. Please write another Bill No.');
        $invoice_bill_no = $custom_bill_no;
    }

    // Sale with Any Branch (admin): lines from another branch bring their stock here first, as a
    // received Product Send; then they are checked and sold from this branch as usual.
    $any_branch_sources = [];
    if(!$exchange_return && sale_any_branch_enabled($conn, (int)$user_id)){
        $any_branch_sources = (array)($_POST['source_branch_id'] ?? []);
        $any_branch_map = sale_any_branch_line_map($product_ids, $qtys, $variant_names, $any_branch_sources, (int)$branch_id);
        // Sell at Zero Stock: lines their branch cannot fill are sold straight from it (not moved).
        $any_branch_direct = sale_any_branch_split_direct($conn, (int)$user_id, $any_branch_map);
        sale_any_branch_apply($conn, (int)$user_id, (int)$branch_id, [], $any_branch_map, $invoice_no);
    }
    // Create Invoice(DO): the lines must be the DOs' products and quantities; their stock comes here first.
    if($do_purchase_ids && !$exchange_return){
        $do_rows = do_sales_check_sale($conn, (int)$user_id, (int)$branch_id, $do_purchase_ids, $product_ids, $qtys, $variant_names, $invoice_no);
    }

    foreach($positive_qty_totals as $product_id => $variant_qty_totals){
        foreach($variant_qty_totals as $variant_name => $requested_qty){
            $product_snapshot = product_stock_snapshot_for_invoice(
                $conn,
                $user_id,
                (int)$product_id,
                0,
                $variant_name
            );

            if(!$product_snapshot){
                throw new Exception("Product Not Found.");
            }

            if(!$product_snapshot['is_stock_product']){
                continue;
            }

            // Sell at Zero Stock (Super Admin setting): the line may take the stock below zero.
            if($requested_qty > ((float)$product_snapshot['available_stock'] + 0.0001) && !negative_stock_product_allowed($conn, $user_id, (int)$product_id)){
                $variant_label = ($variant_name !== '') ? " ({$variant_name})" : '';
                $message = "Not enough available stock for selected product{$variant_label}. "
                    . "Available: " . (float)$product_snapshot['available_stock']
                    . ", requested: " . (float)$requested_qty . ".";

                if((float)$product_snapshot['reserved_stock'] > 0){
                    $message .= " Pending vouchers reserve "
                        . (float)$product_snapshot['reserved_stock'] . ".";
                }

                throw new Exception($message);
            }
        }
    }

    $created_by_user_id = null;
    $created_by_name = null;
    $created_by_type = null;

    if(($_SESSION['user_role'] ?? '') === 'manager'){
        $created_by_user_id = (int)($_SESSION['login_user_id'] ?? 0);
        $created_by_name = trim((string)($_SESSION['login_name'] ?? ''));
        $created_by_type = (($_SESSION['manager_type'] ?? '') === 'agent')
            ? 'Agent'
            : 'Manager';
    }

    /*
    ==========================================
    SAVE INVOICE
    ==========================================
    */

    $sql="INSERT INTO invoices(

            user_id,
            branch_id,
            invoice_no,
            customer_id,
            receive_wallet_id,
            customer_name,
            invoice_date,
            total_amount,
            notes,
            staff_id,
            restaurant_table_id,
            paid_amount,
            due_amount,
            payment_status,
            created_by_user_id,
            created_by_name,
            created_by_type,
            accounting_status

        )

        VALUES(

            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            CURDATE(),
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?

        )";

    $stmt=mysqli_prepare(
        $conn,
        $sql
    );

    mysqli_stmt_bind_param(

        $stmt,

        "iisiisdsiiddsisss",

        $user_id,
        $branch_id,
        $invoice_no,
        $customer_id,
        $receive_wallet_id,
        $customer_name,
        $grand_total,
        $notes,
        $staff_id,
        $restaurant_table_id,
        $paid_amount,
        $due_amount,
        $payment_status,
        $created_by_user_id,
        $created_by_name,
        $created_by_type,
        $accounting_status

    );

    if(!mysqli_stmt_execute($stmt)){

        throw new Exception(
            mysqli_stmt_error($stmt)
        );

    }

    $invoice_id =
        mysqli_insert_id($conn);

    if($route_sheet_id > 0){
        mysqli_query($conn, 'UPDATE invoices SET route_sheet_id=' . (int)$route_sheet_id . ' WHERE id=' . (int)$invoice_id . ' AND user_id=' . (int)$user_id);
    }
    // Create Invoice(DO): the DOs are sold on this invoice; it shows their DO No.s.
    if($do_rows){
        do_sales_mark_sold($conn, (int)$user_id, (int)$invoice_id, $do_rows);
    }

    // PO No. (optional) from the box right of Scan barcode.
    if(!empty($invoice_bill_no)){
        $bill_save = mysqli_prepare($conn, 'UPDATE invoices SET bill_no=? WHERE id=? AND user_id=?');
        $bill_invoice_id = (int)$invoice_id;
        $bill_user_id = (int)$user_id;
        mysqli_stmt_bind_param($bill_save, 'sii', $invoice_bill_no, $bill_invoice_id, $bill_user_id);
        mysqli_stmt_execute($bill_save);
    }
    if(invoice_po_clean($_POST['po_no'] ?? '') !== '') invoice_po_save($conn, (int)$user_id, (int)$invoice_id, $_POST['po_no']);
    if(invoice_po_clean($_POST['po_name'] ?? '') !== '') invoice_po_name_save($conn, (int)$user_id, (int)$invoice_id, $_POST['po_name']);

    // Made from a Delivery Challan or a Quotation: it is linked to this invoice (its no is the Ref).
    if((int)($_POST['from_challan_id'] ?? 0) > 0){
        require_once __DIR__ . '/../includes/sales_document_helper.php';
        sales_document_link_challan_invoice($conn, (int)$user_id, (int)$_POST['from_challan_id'], (int)$invoice_id);
    }

    // Create Invoice (Cash Box): the cash handed over and the change, shown on the print.
    if(isset($_POST['cash_received']) && trim((string)$_POST['cash_received']) !== '' && !$exchange_return){
        require_once __DIR__ . '/../includes/invoice_cash_box_helper.php';
        invoice_cash_box_save($conn, (int)$invoice_id, (int)$user_id, (float)$_POST['cash_received'], (float)$_POST['paid_amount']);
    }

    // Kept for posting a pending invoice later and for edits / deletes.
    if($receive_splits){
        wallet_splits_save($conn, $user_id, 'invoice', $invoice_id, $receive_splits);
    }

    // A pending invoice keeps its cheque details until it is posted.
    if($uses_cheque && !$should_post){
        cheque_save_draft($conn, $user_id, 'invoice', $invoice_id, cheque_request_details());
    }

    if($exchange_return){
        sales_refund_query($conn, 'UPDATE sales_refunds SET exchange_invoice_id=? WHERE id=? AND user_id=?', 'iii', [(int)$invoice_id, (int)$exchange_return['id'], (int)$user_id]);
    }

/*
==========================================
INVOICE ITEMS
==========================================
*/

foreach($product_ids as $key => $product_id){

    if(empty($product_id)){
        continue;
    }

    $product_id = (int)$product_id;
    $qty        = (int)$qtys[$key];
    $variant_name = trim((string)($variant_names[$key] ?? ''));
    $price      = (float)$prices[$key];
    $total      = (float)$totals[$key];

    /*
    STOCK CHECK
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
            "Product Not Found."
        );

    }

    if(!product_variant_is_valid($conn, $product_id, $user_id, $variant_name)){
        throw new Exception('Select a valid variant for the selected product.');
    }

    if($qty === 0){

        throw new Exception(
            "Quantity cannot be zero."
        );

    }

    $is_stock_product = product_uses_stock($conn, $product_id, $user_id);

    /*
    SAVE ITEM
    */

    $sql = "INSERT INTO invoice_items(

                invoice_id,
                product_id,
                variant_name,
                quantity,
                unit_price,
                total_price

            )

            VALUES(

                ?, ?, ?, ?, ?, ?

            )";

    $stmt = mysqli_prepare(
        $conn,
        $sql
    );

    mysqli_stmt_bind_param(

        $stmt,

        "iisidd",

        $invoice_id,
        $product_id,
        $variant_name,
        $qty,
        $price,
        $total

    );

    if(!mysqli_stmt_execute($stmt)){

        throw new Exception(
            mysqli_stmt_error($stmt)
        );

    }

    $invoice_item_id = mysqli_insert_id($conn);
    if($any_branch_sources && $qty > 0) sale_any_branch_mark_item($conn, $invoice_item_id, $any_branch_sources[$key] ?? 0, (int)$branch_id, $any_branch_direct ?? [], $product_id, $variant_name);

    // Warranty and serial of this sold line (Inventory & Sales).
    if($invoice_warranty_enabled){
        // Serials in stock leave stock with this line; other serials are kept for warranty.
        $line_serial_text = product_serial_invoice_line($conn, $user_id, $invoice_id, $invoice_item_id, $product_id, $variant_name, $qty, $_POST['item_serial'][$key] ?? '');
        invoice_item_warranty_save($conn, $user_id, $invoice_item_id, $product_id, $_POST['item_warranty'][$key] ?? null, $line_serial_text);
    }

    if(isset($item_charge_breakdown[$key])){
        invoice_save_item_charges($conn, $user_id, $invoice_item_id, $item_charge_breakdown[$key]);
    }

    if($should_post && $is_stock_product){

    /*
    STOCK DEDUCT
    */

    $sql = "UPDATE products

            SET current_stock =
                current_stock - ?

            WHERE id=?
            AND user_id=?";

    $stmt = mysqli_prepare(
        $conn,
        $sql
    );

    mysqli_stmt_bind_param(

        $stmt,

        "dii",

        $qty,
        $product_id,
        $user_id

    );

    if(!mysqli_stmt_execute($stmt)){

        throw new Exception(
            mysqli_stmt_error($stmt)
        );

    }

    /*
    STOCK TRANSACTION
    */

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
                CURDATE(),
                ?

            )";

    $stmt = mysqli_prepare(
        $conn,
        $sql
    );

    $note = $qty < 0 ? "Sales Invoice Return" : "Sales Invoice";

    mysqli_stmt_bind_param(

        $stmt,

        "iisdss",

        $user_id,
        $product_id,
        $stock_transaction_type,
        $stock_quantity,
        $note,
        $invoice_no

    );

    if(!mysqli_stmt_execute($stmt)){

        throw new Exception(
            mysqli_stmt_error($stmt)
        );

    }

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
            date('Y-m-d')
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

foreach($calculated_charges as $charge){

        $charge_id = (int)$charge['charge_id'];
        $amount = (float)$charge['amount'];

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

        $stmt = mysqli_prepare($conn,$sql);

        mysqli_stmt_bind_param(

            $stmt,

            "iid",

            $invoice_id,
            $charge_id,
            $amount

        );

        if(!mysqli_stmt_execute($stmt)){

            throw new Exception(
                mysqli_stmt_error($stmt)
            );

        }

}

/*
==========================================
CUSTOMER PAYMENT
==========================================
*/

if($should_post && $paid_amount > 0){

    if($receive_wallet_id <= 0 && !$receive_splits && ($cash_paid_amount > 0 || $exchange_refund > 0)){
        throw new Exception("Receive wallet is required.");
    }

    $payment_note = "Invoice Payment - ".$invoice_no;

    // Exchange: the part paid by the returned products gets its own note; the rest is the cash payment.
    if($customer_id > 0 && $exchange_return && $current_invoice_cash_payment > 0.01){
        $exchange_part = round(min($exchange_used, $current_invoice_cash_payment), 2);
        sales_return_customer_payment(
            $conn,
            (int)$user_id,
            (int)$branch_id,
            $customer_id,
            (int)$invoice_id,
            0,
            $exchange_part,
            'Return ' . $exchange_return['number'] . ' (Exchange - ' . $invoice_no . ')'
        );
        $current_invoice_cash_payment = round($current_invoice_cash_payment - $exchange_part, 2);
    }

    if($customer_id > 0){
        if($current_invoice_cash_payment > 0.01){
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

            $stmt = mysqli_prepare($conn, $sql);

            mysqli_stmt_bind_param(
                $stmt,
                "iiids",
                $user_id,
                $customer_id,
                $invoice_id,
                $current_invoice_cash_payment,
                $payment_note
            );

            if(!mysqli_stmt_execute($stmt)){
                throw new Exception(mysqli_stmt_error($stmt));
            }
        }

        if($previous_due_payment > 0.01){
            allocate_customer_previous_due_payment(
                $conn,
                $user_id,
                $customer_id,
                $invoice_id,
                $invoice_no,
                $previous_due_payment
            );
        }

        if($outstanding_payable > 0.01){
            $advance_note = "Outstanding Amount - " . $invoice_no;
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

            $stmt = mysqli_prepare($conn, $sql);

            mysqli_stmt_bind_param(
                $stmt,
                "iiids",
                $user_id,
                $customer_id,
                $invoice_id,
                $outstanding_payable,
                $advance_note
            );

            if(!mysqli_stmt_execute($stmt)){
                throw new Exception(mysqli_stmt_error($stmt));
            }
        }
    }

    if($cash_paid_amount > 0 && $receive_splits){
        wallet_splits_apply_change($conn, $user_id, [], $receive_splits, true);
        wallet_splits_record_transactions($conn, $invoice_no, $user_id, 'sales_invoice', $invoice_id, $receive_splits, 'Sales Invoice - '.$invoice_no, date('Y-m-d'), $branch_id);
    }elseif($cash_paid_amount > 0){

    record_wallet_transaction(
        $conn,
        $invoice_no,
        $user_id,
        $receive_wallet_id,
        'sales_invoice',
        $invoice_id,
        $cash_paid_amount,
        'Sales Invoice - '.$invoice_no,
        date('Y-m-d'),
        $branch_id
    );

    $sql = "UPDATE wallets
            SET balance = balance + ?
            WHERE id=?
            AND user_id=?";

    $stmt = mysqli_prepare($conn, $sql);

    mysqli_stmt_bind_param(
        $stmt,
        "dii",
        $cash_paid_amount,
        $receive_wallet_id,
        $user_id
    );

    if(!mysqli_stmt_execute($stmt)){
        throw new Exception(mysqli_stmt_error($stmt));
    }

    }
}

// Exchange: settle the return credit (spent on this invoice, the rest refunded or kept on account).
if($exchange_return){
    $exchange_due = 0.0;
    $exchange_advance = 0.0;

    if($exchange_leftover_mode === 'account' && $exchange_leftover > 0){
        $exchange_due = round(min($exchange_leftover, sales_return_customer_due($conn, (int)$user_id, (int)$branch_id, $customer_id)), 2);
        $exchange_advance = round($exchange_leftover - $exchange_due, 2);
    }

    sales_return_settle($conn, (int)$user_id, (int)$branch_id, $exchange_source, $exchange_return, [
        'cash' => $exchange_refund,
        'wallet_id' => $receive_wallet_id,
        'due' => $exchange_due,
        'advance' => $exchange_advance,
        'exchange' => $exchange_used,
    ]);
}

/*
==========================================
COMMIT
==========================================
*/

mysqli_commit($conn);

// Bell notification for the new sale (after commit, so it can never undo the invoice).
$notify_row = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT invoice_no,total_amount,customer_name,branch_id FROM invoices WHERE id=' . (int)$invoice_id . ' AND user_id=' . (int)$user_id));
if($notify_row){
    activity_notify($conn, $user_id, (int)$notify_row['branch_id'], 'sales_invoice', (int)$invoice_id,
        'New sales invoice ' . $notify_row['invoice_no'],
        trim((string)$notify_row['customer_name']) . ' · BDT ' . number_format((float)$notify_row['total_amount'], 2),
        'sales/view_invoice.php?id=' . (int)$invoice_id);
}

unset($_SESSION['error']);
$_SESSION['success'] =
    "Invoice Created Successfully.";

if($is_ajax){
    unset($_SESSION['success']);
    $recent_invoice = null;
    $recent_stmt = mysqli_prepare($conn, "SELECT id, invoice_no, invoice_date, customer_id, customer_name, (SELECT cu.phone FROM customers cu WHERE cu.id=invoices.customer_id AND cu.user_id=invoices.user_id LIMIT 1) AS customer_phone, total_amount, paid_amount, due_amount, payment_status, accounting_status FROM invoices WHERE id=? AND user_id=? LIMIT 1");
    if ($recent_stmt) {
        mysqli_stmt_bind_param($recent_stmt, 'ii', $invoice_id, $user_id);
        mysqli_stmt_execute($recent_stmt);
        $recent_row = mysqli_fetch_assoc(mysqli_stmt_get_result($recent_stmt));
        if ($recent_row) {
            $pending = ($recent_row['accounting_status'] ?? 'posted') === 'pending';
            $status = $pending ? 'Pending' : (($recent_row['payment_status'] ?? '') === 'paid' ? 'Paid' : (($recent_row['payment_status'] ?? '') === 'partial' ? 'Partial' : 'Due'));
            $badge = $pending ? 'secondary' : (($recent_row['payment_status'] ?? '') === 'paid' ? 'success' : (($recent_row['payment_status'] ?? '') === 'partial' ? 'warning' : 'danger'));
            $recent_invoice = [
                'id' => (int)$recent_row['id'],
                'invoice_no' => (string)$recent_row['invoice_no'],
                'bill_no' => !empty($invoice_bill_no) ? (string)$invoice_bill_no : '',
                'invoice_date' => app_date($recent_row['invoice_date']),
                'customer_name' => (string)$recent_row['customer_name'],
                // Saved customers show their mobile number under the name (not Instant Customer).
                'customer_phone' => (int)($recent_row['customer_id'] ?? 0) > 0 ? trim((string)($recent_row['customer_phone'] ?? '')) : '',
                'total_amount' => number_format((float)$recent_row['total_amount'], 2),
                'paid_amount' => number_format((float)$recent_row['paid_amount'], 2),
                'due_amount' => number_format((float)$recent_row['due_amount'], 2),
                'status' => $status,
                'badge' => $badge,
                'print_url' => $pending && !is_agent_user()
                    ? 'post_invoice.php?id=' . (int)$recent_row['id'] . '&reload_parent=create'
                    : (!$pending ? 'print_invoice.php?id=' . (int)$recent_row['id'] : null),
            ];
        }
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => true,
        'message' => $should_post ? 'Invoice paid successfully.' : 'Invoice saved successfully.',
        'invoice_id' => (int)$invoice_id,
        'invoice_no' => (string)$invoice_no,
        // The Bill No. box for the next invoice.
        'next_bill_no' => $custom_bill_on ? custom_doc_no_auto_bill($conn, (int)$user_id) : '',
        'action' => $action,
        // An exchange prints the exchange slip (returned and new products together).
        'print_url' => $exchange_return ? 'sales_return_print.php?id=' . (int)$exchange_return['id'] : ($should_post ? 'print_invoice.php?id=' . (int)$invoice_id : null),
        'invoice' => $recent_invoice,
        // Sold to a Partner Shop: the page links its Partner Ledger.
        'partner' => function_exists('partner_shop_for_contact') && ($sold_partner = partner_shop_for_contact($conn, (int)$user_id, 'customer', (int)$customer_id))
            ? ['name' => $sold_partner['name'], 'url' => app_path('sales/partner_ledger.php') . '?id=' . $sold_partner['id']]
            : null,
    ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if(
    isset($_POST['action']) &&
    $_POST['action'] == 'print'
){

    $print_url = $exchange_return
        ? "sales_return_print.php?id=" . (int)$exchange_return['id']
        : "print_invoice.php?id=" . $invoice_id . "&reload_parent=create";
    header("Location:" . $print_url);

}else{

    if(is_agent_user()){
        header(
            "Location:create_invoice.php?success=1"
        );
        exit;
    }

    header(
        "Location:invoice_list.php?success=1"
    );

}

exit;


}catch(Throwable $e){


mysqli_rollback($conn);

if($is_ajax){
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(422);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$_SESSION['error'] = $e->getMessage();

header("Location:create_invoice.php" . ($exchange_source_id > 0 ? "?exchange=" . $exchange_source_id : ""));
exit;


}
?>
