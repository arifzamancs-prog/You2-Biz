<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/transaction_helper.php';
require_once '../includes/wallet_helper.php';
require_once '../includes/expense_helper.php';
require_once '../includes/wallet_split_helper.php';

$user_id = $_SESSION['user_id'];

if($_SERVER['REQUEST_METHOD']!='POST'){

    header("Location:supplier_payment.php");
    exit;

}

$purchase_id = (int)$_POST['purchase_id'];

// A Partner Shop's purchase is paid on its Partner Ledger (Pay Partner), never here.
require_once '../includes/partner_shop_flag_helper.php';
$partner_purchase = mysqli_fetch_row(mysqli_query($conn, 'SELECT supplier_id FROM purchases WHERE id=' . $purchase_id . ' AND user_id=' . (int)$user_id . ' LIMIT 1'));
partner_shop_redirect_to_ledger($conn, (int)$user_id, 'supplier', (int)($partner_purchase[0] ?? 0));

$amount = (float)$_POST['amount'];

$payment_wallet_id = (int)$_POST['payment_wallet_id'];

$notes = trim($_POST['notes']);

ensure_expense_support_tables($conn, $user_id);

// CREATE TABLE must not run inside the transaction.
ensure_wallet_splits_table($conn);

mysqli_begin_transaction($conn);

try{
    $supplier_payment_txn_no = generate_short_unique_txn_no($conn, 'SPAY');

    /*
    ------------------------------------------
    Get Purchase
    ------------------------------------------
    */

    $sql = "SELECT

                supplier_id,
                paid_amount,
                due_amount,
                purchase_no

            FROM purchases

            WHERE id=?
            AND user_id=? FOR UPDATE";

    $stmt = mysqli_prepare($conn,$sql);

    mysqli_stmt_bind_param(

        $stmt,

        "ii",

        $purchase_id,
        $user_id

    );

    mysqli_stmt_execute($stmt);

    $result = mysqli_stmt_get_result($stmt);

    $purchase = mysqli_fetch_assoc($result);

    if(!$purchase){

        throw new Exception("Purchase Not Found");

    }

    if(!is_finite($amount) || $amount<=0){

        throw new Exception("Invalid Amount");

    }

    if($amount>$purchase['due_amount']){

        throw new Exception("Amount exceeds Due");

    }

    // Multi-wallet: the payment comes from several wallets of this branch, each checked for its balance.
    $payment_splits = is_multi_wallet_value($_POST['payment_wallet_id'] ?? '')
        ? multi_wallet_post_splits($conn, $user_id, $amount, true, stock_customer_branch($conn))
        : [];

    if(!$payment_splits){
    $sql = "SELECT balance
            FROM wallets
            WHERE id=?
            AND user_id=?
            AND status='active'";

    $stmt = mysqli_prepare($conn,$sql);

    mysqli_stmt_bind_param(

        $stmt,

        "ii",

        $payment_wallet_id,
        $user_id

    );

    mysqli_stmt_execute($stmt);

    $result = mysqli_stmt_get_result($stmt);

    $wallet = mysqli_fetch_assoc($result);

    if(!$wallet){

        throw new Exception("Wallet Not Found");

    }

    if($amount > (float)$wallet['balance']){

        throw new Exception("Insufficient Wallet Balance");

    }
    }

    /*
    ------------------------------------------
    Purchase Update
    ------------------------------------------
    */

    $paid_amount =
        $purchase['paid_amount'] + $amount;

    $due_amount =
        $purchase['due_amount'] - $amount;

    $status = "due";

    if($due_amount<=0){

        $status = "paid";

    }elseif($paid_amount>0){

        $status = "partial";

    }

    $sql = "UPDATE purchases

            SET paid_amount=?,
                due_amount=?,
                payment_status=?

            WHERE id=?
            AND user_id=?";

    $stmt = mysqli_prepare($conn,$sql);

    mysqli_stmt_bind_param(

        $stmt,

        "ddsii",

        $paid_amount,
        $due_amount,
        $status,
        $purchase_id,
        $user_id

    );

    if(!mysqli_stmt_execute($stmt)){

        throw new Exception(
            mysqli_stmt_error($stmt)
        );

    }

    /*
------------------------------------------
SAVE SUPPLIER PAYMENT
------------------------------------------
*/

// One supplier payment row per wallet, so each keeps its own wallet (voucher, ledger, delete).
$payment_wallet_map = $payment_splits ?: [$payment_wallet_id => $amount];
$supplier_payment_ids = [];
$payment_line = 0;

foreach($payment_wallet_map as $payment_wallet_id => $wallet_amount){
    // Transaction numbers are unique per company: the second wallet onwards gets "-2", "-3", ...
    $payment_line++;
    $line_txn_no = $payment_line === 1 ? $supplier_payment_txn_no : $supplier_payment_txn_no . '-' . $payment_line;
$sql = "INSERT INTO supplier_payments
(
    branch_id,
    user_id,
    supplier_id,
    purchase_id,
    wallet_id,
    amount,
    payment_date,
    note
)
VALUES
(
    " . stock_customer_branch($conn) . ",
    ?,
    ?,
    ?,
    ?,
    ?,
    CURDATE(),
    ?
)";

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param(

    $stmt,

    "iiiids",

    $user_id,
    $purchase['supplier_id'],
    $purchase_id,
    $payment_wallet_id,
    $wallet_amount,
    $notes

);

if(!mysqli_stmt_execute($stmt)){

    throw new Exception(
        mysqli_stmt_error($stmt)
    );

}

$supplier_payment_id = mysqli_insert_id($conn);

    /*
    ------------------------------------------
    Wallet Minus
    ------------------------------------------
    */

    debit_wallet(
        $conn,
        $payment_wallet_id,
        $user_id,
        $wallet_amount
    );

    record_wallet_transaction(
        $conn,
        $line_txn_no,
        $user_id,
        $payment_wallet_id,
        'supplier_payment',
        $supplier_payment_id,
        $wallet_amount,
        supplier_display_text('Supplier Due Payment - ') . $purchase['purchase_no'],
        date('Y-m-d')
    );

    record_supplier_payment_expense(
        $conn,
        $user_id,
        $payment_wallet_id,
        $wallet_amount,
        date('Y-m-d'),
        supplier_display_text('Supplier Due Payment - ') . $purchase['purchase_no'],
        'supplier_payment',
        $supplier_payment_id
    );
    $supplier_payment_ids[] = $supplier_payment_id;
}

    mysqli_commit($conn);

    // A Multi-wallet payment shows all of its wallets on one voucher.
    $first_payment_id = array_shift($supplier_payment_ids);
    header("Location:print_payment_voucher.php?id=" . $first_payment_id . ($supplier_payment_ids ? "&with=" . implode(',', $supplier_payment_ids) : ''));

    exit;

}catch(Exception $e){

    mysqli_rollback($conn);

    $_SESSION['supplier_payment_error'] = $e->getMessage();

    header("Location:supplier_payment_entry.php?id=" . $purchase_id);
    exit;

}
