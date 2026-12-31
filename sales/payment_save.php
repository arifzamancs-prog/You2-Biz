<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/transaction_helper.php';
require_once '../includes/invoice_posting_helper.php';
require_once '../includes/customer_due_allocation_helper.php';
require_once '../includes/wallet_split_helper.php';
require_once '../includes/partner_shop_flag_helper.php';
// Money comes in: the Cheque Payment wallet is allowed (also as a Multi-wallet part).
$GLOBALS['wallet_list_include_cheque'] = true;

$user_id = (int)$_SESSION['user_id'];
$stock_due_scope = stock_customer_scope($conn);
ensure_invoice_posting_columns($conn);
ensure_customer_opening_due_tables($conn);
$payment_mode = $_POST['payment_mode'] ?? 'invoice';
$amount = (float)($_POST['amount'] ?? 0);
$receive_wallet_id = (int)($_POST['receive_wallet_id'] ?? 0);
$payment_date = date('Y-m-d');
$extra_note = trim(mb_substr((string)($_POST['note'] ?? ''), 0, 255));
$print_receipt = !empty($_POST['print_receipt']);
// E-shop "Received" opens this from the invoice list and returns there.
$return_to_list = ($_POST['return_to'] ?? '') === 'invoice_list';
// Popup (Previous Due Entry → Pay): saved by AJAX, answered with JSON.
$return_modal = ($_POST['return_to'] ?? '') === 'modal';
// Partner Ledger "Receive from Partner" returns to that ledger.
$return_partner_id = ($_POST['return_to'] ?? '') === 'partner' ? (int)($_POST['partner_id'] ?? 0) : 0;
$received_invoice_no = '';
// A registered customer's due is company-wide: it can be cleared from any branch.
$customer_due_scope = '';
$collect_branch_id = (int)stock_customer_branch($conn);
// Multi-wallet: the payment is split over this branch's wallets, one transaction each.
$receive_multi_wallet = is_multi_wallet_value($_POST['receive_wallet_id'] ?? '');

// CREATE TABLE must not run inside the transaction.
ensure_wallet_splits_table($conn);
ensure_cheque_tables($conn);
// Partner Ledger: a discount may come with the receipt (taken off what the partner owes, no cash).
$partner_discount = 0.0;
if($return_partner_id > 0){
    require_once __DIR__ . '/../includes/partner_shop_helper.php';
    ensure_partner_shop_schema($conn, $user_id);
    $partner_discount = round(max(0, (float)($_POST['discount'] ?? 0)), 2);
    if(!is_finite($partner_discount)){
        $partner_discount = 0.0;
    }
}

mysqli_begin_transaction($conn);

try{

    if(!$receive_multi_wallet){
        stock_require_wallet($conn, $receive_wallet_id, $user_id, stock_customer_branch($conn));
    }
    if(!is_finite($amount) || $amount < 0){
        throw new Exception("Amount cannot be negative.");
    }

    if($amount <= 0){
        throw new Exception("Invalid Amount");
    }

    $receive_splits = $receive_multi_wallet
        ? multi_wallet_post_splits($conn, $user_id, $amount, false, $collect_branch_id)
        : [];

    // One receipt number ties the wallet entry to every due entry this payment clears.
    $receipt_no = generate_short_unique_txn_no($conn, 'RCV');

    // Partner Ledger Edit: the old receipt is taken back first, then this amount is received
    // again under the same receipt number and date.
    $replace_receipt = $return_partner_id > 0 ? trim((string)($_POST['replace_receipt'] ?? '')) : '';
    if($replace_receipt !== ''){
        require_once __DIR__ . '/../includes/partner_shop_helper.php';
        if(function_exists('manager_can_modify') && !manager_can_modify()){
            throw new Exception('You cannot change this receipt.');
        }
        $replace_partner = partner_shop_get($conn, $user_id, $return_partner_id);
        if(!$replace_partner || (int)$replace_partner['customer_id'] !== (int)($_POST['customer_id'] ?? 0)){
            throw new Exception('Partner not found.');
        }
        // Its discount goes too (the edit may give a new one).
        partner_shop_discount_undo_by_ref($conn, $user_id, $replace_partner, $replace_receipt, 'given');
        $replaced = partner_shop_receipt_delete($conn, $user_id, $replace_partner, $replace_receipt, false);
        $receipt_no = $replace_receipt;
        $payment_date = $replaced['date'] !== '' ? $replaced['date'] : $payment_date;
    }
    // An edited receipt keeps its own date; a new one is dated today.
    $payment_date_sql = $replace_receipt !== '' ? "'" . mysqli_real_escape_string($conn, $payment_date) . "'" : 'CURDATE()';
    $remaining_amount = $amount;
    $first_payment_id = 0;
    $wallet_note = '';
    $wallet_reference_id = 0;

    if($payment_mode === 'customer'){
        $customer_id = (int)($_POST['customer_id'] ?? 0);

        // A Partner Shop may be received from here too: the receipt counts on its Partner Ledger.
        $receiving_partner = partner_shop_for_contact($conn, $user_id, 'customer', $customer_id);

        $sql = "SELECT id, customer_name
                FROM customers
                WHERE id=?
                AND user_id=? FOR UPDATE";

        $stmt = mysqli_prepare($conn, $sql);
        mysqli_stmt_bind_param($stmt, "ii", $customer_id, $user_id);
        mysqli_stmt_execute($stmt);
        $customer = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

        if(!$customer){
            throw new Exception("Customer Not Found");
        }

        $total_due_sql = "SELECT GREATEST(
                              COALESCE(inv.total_sales,0) + COALESCE(open_due.total_sales,0) - COALESCE(pay.total_paid,0),
                              0
                          ) AS total_due
                          FROM customers c
                          LEFT JOIN (
                              SELECT customer_id, SUM(total_amount) AS total_sales
                              FROM invoices
                              WHERE user_id=? {$customer_due_scope}
                              AND accounting_status='posted'
                              GROUP BY customer_id
                          ) inv
                              ON inv.customer_id = c.id
                          LEFT JOIN (
                              SELECT customer_id, SUM(amount) AS total_sales
                              FROM customer_opening_dues
                              WHERE user_id=? {$customer_due_scope}
                              GROUP BY customer_id
                          ) open_due
                              ON open_due.customer_id = c.id
                          LEFT JOIN (
                              SELECT customer_id, SUM(amount) AS total_paid
                              FROM customer_payments
                              WHERE user_id=? {$customer_due_scope}
                              GROUP BY customer_id
                          ) pay
                              ON pay.customer_id = c.id
                          WHERE c.id=?
                          AND c.user_id=?";

        $stmt = mysqli_prepare($conn, $total_due_sql);
        mysqli_stmt_bind_param(
            $stmt,
            "iiiii",
            $user_id,
            $user_id,
            $user_id,
            $customer_id,
            $user_id
        );
        mysqli_stmt_execute($stmt);
        $due_row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        $total_due = (float)($due_row['total_due'] ?? 0);

        if($total_due <= 0){
            throw new Exception("No due entry found.");
        }

        if($amount > $total_due){
            throw new Exception("Payment cannot exceed Due Amount");
        }
        if($partner_discount > 0 && $amount + $partner_discount > $total_due + 0.004){
            throw new Exception('Amount + Discount (' . number_format($amount + $partner_discount, 2) . ') is more than the partner owes (' . number_format($total_due, 2) . ').');
        }

        $sql = "SELECT id, branch_id, invoice_no, invoice_date, paid_amount, due_amount
                FROM invoices
                WHERE customer_id=?
                AND user_id=? {$customer_due_scope}
                AND accounting_status='posted'
                AND due_amount > 0
                ORDER BY invoice_date ASC, id ASC FOR UPDATE";

        $stmt = mysqli_prepare($conn, $sql);
        mysqli_stmt_bind_param($stmt, "ii", $customer_id, $user_id);
        mysqli_stmt_execute($stmt);
        $invoices = mysqli_stmt_get_result($stmt);

        $due_entries = [];

        while($invoice = mysqli_fetch_assoc($invoices)){
            $due_entries[] = [
                'entry_type' => 'invoice',
                'id' => (int)$invoice['id'],
                'branch_id' => (int)$invoice['branch_id'],
                'reference_no' => $invoice['invoice_no'],
                'entry_date' => $invoice['invoice_date'],
                'paid_amount' => (float)$invoice['paid_amount'],
                'due_amount' => (float)$invoice['due_amount'],
            ];
        }

        $opening_stmt = mysqli_prepare(
            $conn,
            "SELECT id, branch_id, due_no, entry_date, paid_amount, due_amount
             FROM customer_opening_dues
             WHERE customer_id=?
             AND user_id=? {$customer_due_scope}
             AND due_amount > 0
             ORDER BY entry_date ASC, id ASC FOR UPDATE"
        );
        mysqli_stmt_bind_param($opening_stmt, "ii", $customer_id, $user_id);
        mysqli_stmt_execute($opening_stmt);
        $opening_rows = mysqli_stmt_get_result($opening_stmt);

        while($opening_due = mysqli_fetch_assoc($opening_rows)){
            $due_entries[] = [
                'entry_type' => 'opening_due',
                'id' => (int)$opening_due['id'],
                'branch_id' => (int)$opening_due['branch_id'],
                'reference_no' => $opening_due['due_no'],
                'entry_date' => $opening_due['entry_date'],
                'paid_amount' => (float)$opening_due['paid_amount'],
                'due_amount' => (float)$opening_due['due_amount'],
            ];
        }

        usort($due_entries, function($a, $b){
            $date_compare = strcmp((string)$a['entry_date'], (string)$b['entry_date']);

            if($date_compare !== 0){
                return $date_compare;
            }

            return (int)$a['id'] <=> (int)$b['id'];
        });

        foreach($due_entries as $entry){
            if($remaining_amount <= 0){
                break;
            }

            $entry_due = (float)$entry['due_amount'];
            $pay_amount = min($remaining_amount, $entry_due);
            $new_paid = (float)$entry['paid_amount'] + $pay_amount;
            $new_due = $entry_due - $pay_amount;
            $status = $new_due <= 0 ? 'paid' : 'partial';

            if($new_due <= 0){
                $new_due = 0;
            }

            if($entry['entry_type'] === 'invoice'){
                $note = 'Due Collection - ' . $entry['reference_no'] . ($extra_note !== '' ? ' - ' . $extra_note : '');

                $sql = "INSERT INTO customer_payments (branch_id,
                            user_id,
                            customer_id,
                            invoice_id,
                            amount,
                            payment_date,
                            note,
                            receipt_no
                        ) VALUES (" . (int)($entry['branch_id'] > 0 ? $entry['branch_id'] : $collect_branch_id) . ",
                            ?,
                            ?,
                            ?,
                            ?,
                            {$payment_date_sql},
                            ?,
                            ?
                        )";

                $payment_stmt = mysqli_prepare($conn, $sql);
                mysqli_stmt_bind_param(
                    $payment_stmt,
                    "iiidss",
                    $user_id,
                    $customer_id,
                    $entry['id'],
                    $pay_amount,
                    $note,
                    $receipt_no
                );
                mysqli_stmt_execute($payment_stmt);
            }else{
                $note = 'Previous Due Collection - ' . $entry['reference_no'] . ($extra_note !== '' ? ' - ' . $extra_note : '');

                $sql = "INSERT INTO customer_payments (branch_id,
                            user_id,
                            customer_id,
                            invoice_id,
                            opening_due_id,
                            amount,
                            payment_date,
                            note,
                            receipt_no
                        ) VALUES (" . (int)($entry['branch_id'] > 0 ? $entry['branch_id'] : $collect_branch_id) . ",
                            ?,
                            ?,
                            NULL,
                            ?,
                            ?,
                            {$payment_date_sql},
                            ?,
                            ?
                        )";

                $payment_stmt = mysqli_prepare($conn, $sql);
                mysqli_stmt_bind_param(
                    $payment_stmt,
                    "iiidss",
                    $user_id,
                    $customer_id,
                    $entry['id'],
                    $pay_amount,
                    $note,
                    $receipt_no
                );
                mysqli_stmt_execute($payment_stmt);
            }

            if($first_payment_id === 0){
                $first_payment_id = mysqli_insert_id($conn);
            }

            if($entry['entry_type'] === 'invoice'){
                $sql = "UPDATE invoices
                        SET paid_amount=?,
                            due_amount=?,
                            payment_status=?
                        WHERE id=?
                        AND user_id=? {$customer_due_scope}";

                $update_stmt = mysqli_prepare($conn, $sql);
                mysqli_stmt_bind_param(
                    $update_stmt,
                    "ddsii",
                    $new_paid,
                    $new_due,
                    $status,
                    $entry['id'],
                    $user_id
                );
                mysqli_stmt_execute($update_stmt);
            }else{
                $sql = "UPDATE customer_opening_dues
                        SET paid_amount=?,
                            due_amount=?,
                            status=?
                        WHERE id=?
                        AND user_id=? {$customer_due_scope}";

                $update_stmt = mysqli_prepare($conn, $sql);
                mysqli_stmt_bind_param(
                    $update_stmt,
                    "ddsii",
                    $new_paid,
                    $new_due,
                    $status,
                    $entry['id'],
                    $user_id
                );
                mysqli_stmt_execute($update_stmt);
            }

            $remaining_amount -= $pay_amount;
        }

        // A Partner Shop's money shows as the partner's in the wallet's transactions.
        $wallet_note = $receiving_partner
            ? 'Partner: ' . $receiving_partner['name'] . ' - Received'
            : 'Customer Due Collection - ' . $customer['customer_name'];
        $wallet_reference_id = $first_payment_id > 0 ? $first_payment_id : $customer_id;

    }else{
        $invoice_id = (int)($_POST['invoice_id'] ?? 0);

        $sql = "SELECT *
                FROM invoices
                WHERE id=?
                AND user_id=? {$stock_due_scope}
                AND accounting_status='posted'
                AND due_amount > 0 FOR UPDATE";

        $stmt = mysqli_prepare($conn, $sql);
        mysqli_stmt_bind_param($stmt, "ii", $invoice_id, $user_id);
        mysqli_stmt_execute($stmt);
        $invoice = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

        if(!$invoice){
            throw new Exception("Invoice Not Found");
        }

        if($amount > (float)$invoice['due_amount']){
            throw new Exception("Payment cannot exceed Due Amount");
        }

        $new_paid = (float)$invoice['paid_amount'] + $amount;
        $new_due = (float)$invoice['due_amount'] - $amount;
        $status = $new_due <= 0 ? 'paid' : 'partial';

        if($new_due <= 0){
            $new_due = 0;
        }

        $payment_id = 0;
        $note = 'Due Collection - ' . $invoice['invoice_no'] . ($extra_note !== '' ? ' - ' . $extra_note : '');

        if((int)$invoice['customer_id'] > 0){
            $sql = "INSERT INTO customer_payments (branch_id,
                        user_id,
                        customer_id,
                        invoice_id,
                        amount,
                        payment_date,
                        note,
                        receipt_no
                    ) VALUES (" . (int)(function_exists('stock_customer_branch') ? stock_customer_branch($conn) : selected_branch_id($conn, true)) . ",
                        ?,
                        ?,
                        ?,
                        ?,
                        {$payment_date_sql},
                        ?,
                        ?
                    )";

            $stmt = mysqli_prepare($conn, $sql);
            mysqli_stmt_bind_param(
                $stmt,
                "iiidss",
                $user_id,
                $invoice['customer_id'],
                $invoice_id,
                $amount,
                $note,
                $receipt_no
            );
            mysqli_stmt_execute($stmt);
            $payment_id = mysqli_insert_id($conn);
        }

        $sql = "UPDATE invoices
                SET paid_amount=?,
                    due_amount=?,
                    payment_status=?
                WHERE id=?
                AND user_id=? {$stock_due_scope}";

        $stmt = mysqli_prepare($conn, $sql);
        mysqli_stmt_bind_param(
            $stmt,
            "ddsii",
            $new_paid,
            $new_due,
            $status,
            $invoice_id,
            $user_id
        );
        mysqli_stmt_execute($stmt);

        $wallet_note = $note;
        $wallet_reference_id = $payment_id > 0 ? $payment_id : $invoice_id;
        $received_invoice_no = (string)$invoice['invoice_no'];
    }

    if(abs($remaining_amount) > 0.01 && $payment_mode === 'customer'){
        throw new Exception("Payment allocation failed.");
    }

    if($receive_splits){
        wallet_splits_apply_change($conn, $user_id, [], $receive_splits, true);
        wallet_splits_record_transactions($conn, $receipt_no, $user_id, 'receive_payment', $wallet_reference_id, $receive_splits, $wallet_note, $payment_date, $collect_branch_id);
    }else{
    $sql = "UPDATE wallets
            SET balance = balance + ?
            WHERE id=?
            AND user_id=? {$stock_due_scope}";

    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param(
        $stmt,
        "dii",
        $amount,
        $receive_wallet_id,
        $user_id
    );

    if(!mysqli_stmt_execute($stmt)){
        throw new Exception(mysqli_stmt_error($stmt));
    }

    record_wallet_transaction(
        $conn,
        $receipt_no,
        $user_id,
        $receive_wallet_id,
        'receive_payment',
        $wallet_reference_id,
        $amount,
        $wallet_note,
        $payment_date,
        $collect_branch_id
    );
    }

    // Partner Ledger: the discount, after the money (same receipt: its Edit / Del takes it too).
    if($partner_discount > 0){
        $discount_partner = partner_shop_get($conn, $user_id, $return_partner_id);
        if(!$discount_partner || (int)$discount_partner['customer_id'] !== (int)($_POST['customer_id'] ?? 0)){
            throw new Exception('Partner not found.');
        }
        partner_shop_discount_add($conn, $user_id, $collect_branch_id, $discount_partner, 'given', $partner_discount, $receipt_no, $extra_note);
    }

    mysqli_commit($conn);

    if($return_modal){
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'receipt_no' => $receipt_no, 'print_url' => $print_receipt ? 'print_money_receipt.php?no=' . urlencode($receipt_no) : '']);
        exit;
    }

    if($return_partner_id > 0){
        header('Location: ' . ($print_receipt
            ? 'print_money_receipt.php?no=' . urlencode($receipt_no) . '&style=voucher'
            : 'partner_ledger.php?id=' . $return_partner_id . '&received=' . urlencode($receipt_no)));
        exit;
    }

    if($return_to_list && !$print_receipt){
        header('Location: invoice_list.php?success=1&received=' . urlencode($received_invoice_no));
        exit;
    }

    header("Location:" . ($print_receipt
        ? "print_money_receipt.php?no=" . urlencode($receipt_no) . "&back=1"
        : "receive_payment.php?success=1&receipt=" . urlencode($receipt_no)));
    exit;

}catch(Throwable $e){

    mysqli_rollback($conn);

    if($return_modal){
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
        exit;
    }

    if($return_partner_id > 0){
        header('Location: partner_ledger.php?id=' . $return_partner_id . '&receive_error=' . urlencode($e->getMessage()));
        exit;
    }

    $_SESSION['error'] = $e->getMessage();

    header($return_to_list ? 'Location: invoice_list.php?error=' . urlencode($e->getMessage()) : "Location:receive_payment.php");
    exit;
}
