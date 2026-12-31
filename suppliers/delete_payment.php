<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/recycle_bin_helper.php';
// Opened from a Partner Ledger delete button: go back to that ledger afterwards.
require_once '../includes/partner_return_helper.php';
partner_ledger_return_capture();
require_once '../includes/wallet_helper.php';
require_once '../includes/expense_helper.php';

if(!manager_can_modify()){
    header('Location:supplier_payment.php');
    exit;
}

$user_id = (int)$_SESSION['user_id'];
$payment_id = (int)($_GET['id'] ?? 0);
$purchase_id = (int)($_GET['purchase_id'] ?? 0);

if($payment_id <= 0){
    header('Location:supplier_payment.php');
    exit;
}

// One payment made of several lines (Partner Ledger: a Pay Partner amount spread over several
// purchases): ?lines=1,2,3 deletes every line of it together, each kept in the Recycle Bin.
$payment_ids = [$payment_id];
foreach(explode(',', (string)($_GET['lines'] ?? '')) as $line_id){
    if((int)$line_id > 0 && !in_array((int)$line_id, $payment_ids, true)) $payment_ids[] = (int)$line_id;
}

// A Partner Shop settlement is undone on its Partner Ledger, both sides together.
require_once '../includes/partner_shop_flag_helper.php';
foreach($payment_ids as $check_id){
    if(($settle_lock = partner_settlement_lock_message($conn, $user_id, 'supplier_payment', $check_id)) !== ''){
        header('Location:supplier_payment.php?error=' . urlencode($settle_lock));
        exit;
    }
}

ensure_expense_support_tables($conn, $user_id);
ensure_recycle_bin_table($conn); // before the transaction (CREATE TABLE would commit it)
mysqli_begin_transaction($conn);

try{
    // Partner Ledger: a discount the partner gave with this payment (same payment no) goes with it.
    $discount_table = mysqli_query($conn, "SHOW TABLES LIKE 'partner_discounts'");
    if($discount_table && mysqli_num_rows($discount_table) > 0){
        $first_txn = mysqli_fetch_row(mysqli_query($conn, "SELECT txn_no FROM transactions WHERE user_id=" . (int)$user_id . " AND transaction_type='supplier_payment' AND reference_id=" . (int)$payment_ids[0] . " ORDER BY id LIMIT 1"));
        $first_txn = trim((string)($first_txn[0] ?? ''));
        if($first_txn !== ''){
            require_once '../includes/partner_shop_helper.php';
            $discount_stmt = mysqli_prepare($conn, "SELECT DISTINCT partner_id FROM partner_discounts WHERE user_id=? AND ref_no=? AND direction='received'");
            mysqli_stmt_bind_param($discount_stmt, 'is', $user_id, $first_txn);
            mysqli_stmt_execute($discount_stmt);
            foreach(mysqli_fetch_all(mysqli_stmt_get_result($discount_stmt), MYSQLI_NUM) as $discount_row){
                $discount_partner = partner_shop_get($conn, $user_id, (int)$discount_row[0]);
                if($discount_partner){
                    partner_shop_discount_undo_by_ref($conn, $user_id, $discount_partner, $first_txn, 'received');
                }
            }
        }
    }
    foreach($payment_ids as $payment_id){
        // Recycle Bin: everything this delete changes is kept so the admin can restore it.
        $recycle = recycle_bin_begin($conn, (int)$user_id, 'supplier_payment', (int)$payment_id);
        $payment_stmt = mysqli_prepare(
            $conn,
            "SELECT *
             FROM supplier_payments
             WHERE id=?
             AND user_id=?
             LIMIT 1
             FOR UPDATE"
        );
        mysqli_stmt_bind_param($payment_stmt, 'ii', $payment_id, $user_id);
        mysqli_stmt_execute($payment_stmt);
        $payment = mysqli_fetch_assoc(mysqli_stmt_get_result($payment_stmt));
    
        if(!$payment){
            throw new Exception(supplier_display_text('Supplier payment not found.'));
        }
        if(isset($first_supplier_id) && (int)$payment['supplier_id'] !== $first_supplier_id){
            throw new Exception('These payment lines are not of one vendor.');
        }
        $first_supplier_id = (int)$payment['supplier_id'];
    
        $purchase_stmt = mysqli_prepare(
            $conn,
            "SELECT *
             FROM purchases
             WHERE id=?
             AND user_id=?
             LIMIT 1
             FOR UPDATE"
        );
        $linked_purchase_id = (int)$payment['purchase_id'];
        mysqli_stmt_bind_param($purchase_stmt, 'ii', $linked_purchase_id, $user_id);
        mysqli_stmt_execute($purchase_stmt);
        $purchase = mysqli_fetch_assoc(mysqli_stmt_get_result($purchase_stmt));
    
        $wallet_exists = false;
    
        if((int)$payment['wallet_id'] > 0){
            $wallet_stmt = mysqli_prepare(
                $conn,
                "SELECT id
                 FROM wallets
                 WHERE id=?
                 AND user_id=?
                 LIMIT 1"
            );
            $wallet_id = (int)$payment['wallet_id'];
            mysqli_stmt_bind_param($wallet_stmt, 'ii', $wallet_id, $user_id);
            mysqli_stmt_execute($wallet_stmt);
            $wallet_exists = mysqli_num_rows(mysqli_stmt_get_result($wallet_stmt)) > 0;
        }
    
        if($wallet_exists){
            credit_wallet($conn, (int)$payment['wallet_id'], $user_id, (float)$payment['amount']);
        }

        // A Previous Due payment gives its amount back to the due entry it paid.
        if((int)($payment['opening_due_id'] ?? 0) > 0){
            require_once '../includes/supplier_opening_due_helper.php';
            supplier_opening_due_unpay($conn, $user_id, $payment);
        }
    
        if($purchase){
            $updated_paid = max(0, (float)$purchase['paid_amount'] - (float)$payment['amount']);
            $updated_due = max(0, (float)$purchase['total_amount'] - $updated_paid);
            $updated_status = 'due';
    
            if($updated_due <= 0){
                $updated_status = 'paid';
            }elseif($updated_paid > 0){
                $updated_status = 'partial';
            }
    
            $update_purchase_stmt = mysqli_prepare(
                $conn,
                "UPDATE purchases
                 SET paid_amount=?,
                     due_amount=?,
                     payment_status=?
                 WHERE id=?
                 AND user_id=?"
            );
            mysqli_stmt_bind_param($update_purchase_stmt, 'ddsii', $updated_paid, $updated_due, $updated_status, $linked_purchase_id, $user_id);
    
            if(!mysqli_stmt_execute($update_purchase_stmt)){
                throw new Exception(mysqli_stmt_error($update_purchase_stmt));
            }
        }
    
        $delete_txn_stmt = mysqli_prepare(
            $conn,
            "DELETE FROM transactions
             WHERE user_id=?
             AND transaction_type='supplier_payment'
             AND reference_id=?"
        );
        mysqli_stmt_bind_param($delete_txn_stmt, 'ii', $user_id, $payment_id);
        mysqli_stmt_execute($delete_txn_stmt);
    
        $delete_expense_stmt = mysqli_prepare(
            $conn,
            "DELETE FROM expenses
             WHERE user_id=?
             AND source_type='supplier_payment'
             AND source_id=?"
        );
        mysqli_stmt_bind_param($delete_expense_stmt, 'ii', $user_id, $payment_id);
        mysqli_stmt_execute($delete_expense_stmt);
    
        $delete_payment_stmt = mysqli_prepare(
            $conn,
            "DELETE FROM supplier_payments
             WHERE id=?
             AND user_id=?"
        );
        mysqli_stmt_bind_param($delete_payment_stmt, 'ii', $payment_id, $user_id);
    
        if(!mysqli_stmt_execute($delete_payment_stmt)){
            throw new Exception(mysqli_stmt_error($delete_payment_stmt));
        }
    
        recycle_bin_finish($conn, $recycle);
    }
    mysqli_commit($conn);
    header('Location:supplier_payment.php?success=deleted');
    exit;
}catch(Exception $exception){
    mysqli_rollback($conn);
    $redirect_purchase_id = $purchase_id > 0 ? $purchase_id : 0;

    if($redirect_purchase_id > 0){
        $_SESSION['supplier_payment_error'] = $exception->getMessage();
        header('Location:supplier_payment_entry.php?id=' . $redirect_purchase_id);
        exit;
    }

    header('Location:supplier_payment.php?error=' . urlencode($exception->getMessage()));
    exit;
}
