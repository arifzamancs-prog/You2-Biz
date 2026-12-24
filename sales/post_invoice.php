<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/transaction_helper.php';
require_once '../includes/invoice_posting_helper.php';
require_once '../includes/customer_due_allocation_helper.php';
require_once '../includes/fifo_inventory_helper.php';
require_once '../includes/product_category_helper.php';
require_once '../includes/pending_invoice_stock_helper.php';
require_once '../includes/negative_stock_helper.php';
require_once '../includes/branch_context_helper.php';
require_once '../includes/wallet_split_helper.php';

$user_id = (int)$_SESSION['user_id'];
$invoice_id = (int)($_GET['id'] ?? 0);
require_branch_record_access($conn, 'invoices', $invoice_id, 'invoice_list.php');
$reload_parent = isset($_GET['reload_parent'])
    ? trim((string)$_GET['reload_parent'])
    : '';

ensure_invoice_posting_columns($conn);
ensure_fifo_inventory_tables($conn);

if($invoice_id <= 0){
    die("Invalid Invoice");
}

ensure_wallet_splits_table($conn);
// A pending invoice paid by cheque: the cheque details saved with it are used now.
ensure_cheque_tables($conn);

mysqli_begin_transaction($conn);

try{
    $sql = "SELECT *
            FROM invoices
            WHERE id=?
            AND user_id=?
            LIMIT 1 FOR UPDATE";

    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($stmt, "ii", $invoice_id, $user_id);
    mysqli_stmt_execute($stmt);
    $invoice = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    if(!$invoice){
        throw new Exception("Invoice Not Found");
    }

    if(!invoice_is_pending($invoice)){
        mysqli_commit($conn);
        $print_redirect = "print_invoice.php?id=" . $invoice_id;

        if($reload_parent !== ''){
            $print_redirect .= "&reload_parent=" . urlencode($reload_parent);
        }

        header("Location: " . $print_redirect);
        exit;
    }

    $sql = "SELECT *
            FROM invoice_items
            WHERE invoice_id=?";

    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($stmt, "i", $invoice_id);
    mysqli_stmt_execute($stmt);
    $items = mysqli_stmt_get_result($stmt);

    while($item = mysqli_fetch_assoc($items)){
        $invoice_item_id = (int)$item['id'];
        $product_id = (int)$item['product_id'];
        $qty = (int)$item['quantity'];
        $variant_name = trim((string)($item['variant_name'] ?? ''));

        if($qty === 0){
            throw new Exception("Quantity cannot be zero.");
        }

        $sql = "SELECT current_stock
                FROM products
                WHERE id=?
                AND user_id=?";

        $product_stmt = mysqli_prepare($conn, $sql);
        mysqli_stmt_bind_param($product_stmt, "ii", $product_id, $user_id);
        mysqli_stmt_execute($product_stmt);
        $product = mysqli_fetch_assoc(mysqli_stmt_get_result($product_stmt));

        if(!$product){
            throw new Exception("Product Not Found.");
        }

        if(!product_uses_stock($conn, $product_id, $user_id)){
            continue;
        }

        $snapshot = product_stock_snapshot_for_invoice($conn, $user_id, $product_id, $invoice_id, $variant_name);
        // Sell at Zero Stock (Super Admin setting): the line may take the stock below zero.
        if($qty > (float)$snapshot['available_stock'] && !negative_stock_product_allowed($conn, $user_id, $product_id)){
            throw new Exception("Insufficient Stock.");
        }

        $sql = "UPDATE products
                SET current_stock = current_stock - ?
                WHERE id=?
                AND user_id=?";

        $stock_stmt = mysqli_prepare($conn, $sql);
        mysqli_stmt_bind_param($stock_stmt, "dii", $qty, $product_id, $user_id);
        mysqli_stmt_execute($stock_stmt);

        $stock_transaction_type = $qty < 0 ? 'stock_in' : 'stock_out';
        $stock_quantity = abs($qty);
        $note = $qty < 0 ? "Sales Invoice Return" : "Sales Invoice";

        $sql = "INSERT INTO stock_transactions
                (
                    user_id,
                    product_id,
                    transaction_type,
                    quantity,
                    note,
                    txn_date,
                    reference_no
                )
                VALUES
                (
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    CURDATE(),
                    ?
                )";

        $stock_txn_stmt = mysqli_prepare($conn, $sql);
        mysqli_stmt_bind_param(
            $stock_txn_stmt,
            "iisdss",
            $user_id,
            $product_id,
            $stock_transaction_type,
            $stock_quantity,
            $note,
            $invoice['invoice_no']
        );
        mysqli_stmt_execute($stock_txn_stmt);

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
                $invoice['invoice_no'],
                $invoice['invoice_date']
            )){
                throw new Exception("FIFO return batch failed.");
            }
        }
    }

    $paid_amount = (float)$invoice['paid_amount'];
    $invoice_total = (float)$invoice['total_amount'];
    $current_invoice_cash_payment = 0.0;
    $previous_due_payment = 0.0;
    $outstanding_payable = 0.0;
    $new_due_amount = (float)$invoice['due_amount'];
    $new_payment_status = $invoice['payment_status'];

    if($paid_amount < 0){
        throw new Exception("Paid Amount cannot be negative.");
    }

    if($paid_amount > 0 && (int)$invoice['customer_id'] <= 0){
        if($paid_amount > $invoice_total + 0.01){
            throw new Exception("Paid Amount cannot exceed current sale.");
        }
    }
    // Instant customer saved with less than the total (even 0): Pay & Print takes the full amount
    // into the invoice's receive wallet, so an instant sale never stays due.
    if((int)$invoice['customer_id'] <= 0 && $invoice_total > 0 && $paid_amount < $invoice_total - 0.01){
        if(wallet_splits_get($conn, $user_id, 'invoice', $invoice_id)){
            throw new Exception("An instant customer must pay the full amount. Edit the invoice and set the Paid Amount.");
        }
        $paid_amount = $invoice_total;
        $new_due_amount = 0.0;
        $new_payment_status = 'paid';
        $paid_stmt = mysqli_prepare($conn, 'UPDATE invoices SET paid_amount=? WHERE id=? AND user_id=?');
        mysqli_stmt_bind_param($paid_stmt, 'dii', $paid_amount, $invoice_id, $user_id);
        mysqli_stmt_execute($paid_stmt);
    }

    if((int)$invoice['customer_id'] > 0){
        $customer_balance_before_invoice = customer_signed_balance_total(
            $conn,
            $user_id,
            (int)$invoice['customer_id'],
            $invoice_id
        );
        $payment_breakdown = invoice_posting_payment_breakdown($invoice_total, $paid_amount, $customer_balance_before_invoice);
        $current_invoice_cash_payment = $payment_breakdown['current_invoice_cash_payment'];
        $previous_due_payment = $payment_breakdown['previous_due_payment'];
        $outstanding_payable = $payment_breakdown['outstanding_payable'];
        $new_due_amount = $payment_breakdown['new_due_amount'];
        $new_payment_status = $payment_breakdown['new_payment_status'];
    }

    if($paid_amount > 0 && (int)$invoice['customer_id'] > 0){
        $payment_note = "Invoice Payment - " . $invoice['invoice_no'];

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

            $payment_stmt = mysqli_prepare($conn, $sql);
            mysqli_stmt_bind_param(
                $payment_stmt,
                "iiids",
                $user_id,
                $invoice['customer_id'],
                $invoice_id,
                $current_invoice_cash_payment,
                $payment_note
            );
            mysqli_stmt_execute($payment_stmt);
        }

        if($previous_due_payment > 0.01){
            allocate_customer_previous_due_payment(
                $conn,
                $user_id,
                (int)$invoice['customer_id'],
                $invoice_id,
                $invoice['invoice_no'],
                $previous_due_payment
            );
        }

        if($outstanding_payable > 0.01){
            $advance_note = "Outstanding Amount - " . $invoice['invoice_no'];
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

            $payment_stmt = mysqli_prepare($conn, $sql);
            mysqli_stmt_bind_param(
                $payment_stmt,
                "iiids",
                $user_id,
                $invoice['customer_id'],
                $invoice_id,
                $outstanding_payable,
                $advance_note
            );
            mysqli_stmt_execute($payment_stmt);
        }
    }

    // Multi-wallet: each wallet gets its part of the payment saved with the invoice.
    $receive_splits = $paid_amount > 0 ? wallet_splits_get($conn, $user_id, 'invoice', $invoice_id) : [];

    if($paid_amount > 0 && $receive_splits){
        if(abs(array_sum($receive_splits) - $paid_amount) > 0.009){
            throw new Exception("Multi-wallet amounts do not match the paid amount. Edit the invoice and try again.");
        }

        // The wallets must still be active wallets of the invoice's branch.
        foreach(array_keys($receive_splits) as $split_wallet_id){
            stock_require_wallet($conn, (int)$split_wallet_id, (int)$user_id, (int)($invoice['branch_id'] ?? 0));
        }

        wallet_splits_apply_change($conn, $user_id, [], $receive_splits, true);
        wallet_splits_record_transactions($conn, $invoice['invoice_no'], $user_id, 'sales_invoice', $invoice_id, $receive_splits, 'Sales Invoice - ' . $invoice['invoice_no'], date('Y-m-d'), (int)($invoice['branch_id'] ?? 0));
    }elseif($paid_amount > 0){
        if((int)$invoice['receive_wallet_id'] <= 0){
            throw new Exception("Receive wallet is required.");
        }

        $sql = "UPDATE wallets
                SET balance = balance + ?
                WHERE id=?
                AND user_id=?";

        $wallet_stmt = mysqli_prepare($conn, $sql);
        mysqli_stmt_bind_param(
            $wallet_stmt,
            "dii",
            $paid_amount,
            $invoice['receive_wallet_id'],
            $user_id
        );
        mysqli_stmt_execute($wallet_stmt);

        record_wallet_transaction(
            $conn,
            $invoice['invoice_no'],
            $user_id,
            (int)$invoice['receive_wallet_id'],
            'sales_invoice',
            $invoice_id,
            $paid_amount,
            'Sales Invoice - ' . $invoice['invoice_no'],
            date('Y-m-d'),
            (int)($invoice['branch_id'] ?? 0)
        );
    }

    $sql = "UPDATE invoices
            SET due_amount=?,
                payment_status=?,
                accounting_status='posted'
            WHERE id=?
            AND user_id=?";

    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param(
        $stmt,
        "dsii",
        $new_due_amount,
        $new_payment_status,
        $invoice_id,
        $user_id
    );
    mysqli_stmt_execute($stmt);

    mysqli_commit($conn);

    $print_redirect = "print_invoice.php?id=" . $invoice_id;

    if($reload_parent !== ''){
        $print_redirect .= "&reload_parent=" . urlencode($reload_parent);
    }

    header("Location: " . $print_redirect);
    exit;

}catch(Exception $e){
    mysqli_rollback($conn);
    header(
        "Location: invoice_list.php?error=" .
        urlencode($e->getMessage())
    );
    exit;
}
