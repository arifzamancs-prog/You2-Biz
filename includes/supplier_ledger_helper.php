<?php

/*
|----------------------------------
| Supplier Ledger
|----------------------------------
| Works like the customer ledger: each purchase adds to what we owe the
| supplier, and payments reduce it. purchases.paid_amount already includes
| later supplier payments, so the amount paid on the purchase itself is
| paid_amount minus that purchase's supplier_payments.
*/

// Supplier Due Payments made after the purchase, as rows (id, wallet_id, amount).
function purchase_later_payments($conn, $user_id, $purchase_id)
{
    $stmt = mysqli_prepare(
        $conn,
        "SELECT id, wallet_id, amount FROM supplier_payments WHERE purchase_id=? AND user_id=? ORDER BY id"
    );
    mysqli_stmt_bind_param($stmt, "ii", $purchase_id, $user_id);
    mysqli_stmt_execute($stmt);

    return mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
}

// Paid on the purchase itself vs. paid later: purchases.paid_amount holds both together.
function purchase_payment_split($conn, $user_id, $purchase_id, $paid_amount)
{
    $later = 0;

    foreach(purchase_later_payments($conn, $user_id, $purchase_id) as $payment){
        $later += (float)$payment['amount'];
    }

    return [
        'at_purchase' => max(0, round((float)$paid_amount - $later, 2)),
        'later' => round($later, 2),
    ];
}

// Returns null when the supplier does not belong to the company.
function supplier_ledger_data($conn, $user_id, $supplier_id)
{
    $user_id = (int)$user_id;
    $supplier_id = (int)$supplier_id;

    $stmt = mysqli_prepare($conn, "SELECT * FROM suppliers WHERE id=? AND user_id=?");
    mysqli_stmt_bind_param($stmt, "ii", $supplier_id, $user_id);
    mysqli_stmt_execute($stmt);
    $supplier = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    if(!$supplier){
        return null;
    }

    /* Payments made after the purchase, per purchase (a Previous Due payment has purchase_id 0) */

    $payments = [];
    $later_paid = [];
    require_once __DIR__ . '/supplier_opening_due_helper.php';
    $opening_dues_on = supplier_opening_due_table_exists($conn);

    $stmt = mysqli_prepare(
        $conn,
        "SELECT sp.id, sp.purchase_id, sp.payment_date, sp.amount, sp.note, p.purchase_no" . ($opening_dues_on ? ", od.due_no AS opening_due_no" : ", NULL AS opening_due_no") . "
         FROM supplier_payments sp
         LEFT JOIN purchases p ON p.id = sp.purchase_id" . ($opening_dues_on ? "
         LEFT JOIN supplier_opening_dues od ON od.id = sp.opening_due_id" : '') . "
         WHERE sp.supplier_id=? AND sp.user_id=?"
    );
    mysqli_stmt_bind_param($stmt, "ii", $supplier_id, $user_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);

    while($row = mysqli_fetch_assoc($result)){
        $payments[] = $row;
        $later_paid[(int)$row['purchase_id']] = ($later_paid[(int)$row['purchase_id']] ?? 0) + (float)$row['amount'];
    }

    /* Purchases */

    $ledger = [];
    $purchase_rows = [];

    $stmt = mysqli_prepare(
        $conn,
        "SELECT id, purchase_date, purchase_no, total_amount, paid_amount
         FROM purchases
         WHERE supplier_id=? AND user_id=?"
    );
    mysqli_stmt_bind_param($stmt, "ii", $supplier_id, $user_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);

    while($row = mysqli_fetch_assoc($result)){
        $paid_on_purchase = max(0, (float)$row['paid_amount'] - ($later_paid[(int)$row['id']] ?? 0));

        $purchase_rows[$row['purchase_date'] . '|' . $row['id']] = count($ledger);
        $ledger[] = [
            'trx_date' => $row['purchase_date'],
            'type' => 'Purchase',
            'reference' => $row['purchase_no'],
            'sort_order' => 1,
            'reference_id' => (int)$row['id'],
            'debit' => (float)$row['total_amount'],
            'credit' => $paid_on_purchase,
        ];
    }

    /* Payments: a payment on the purchase date joins the purchase row, like the customer ledger */

    foreach($payments as $row){
        $merge_key = $row['payment_date'] . '|' . (int)$row['purchase_id'];

        if(isset($purchase_rows[$merge_key])){
            $ledger[$purchase_rows[$merge_key]]['credit'] += (float)$row['amount'];
            continue;
        }

        $reference = trim((string)($row['purchase_no'] ?? ''));
        if($reference === '' && trim((string)($row['opening_due_no'] ?? '')) !== ''){
            $reference = 'Previous Due ' . $row['opening_due_no'];
        }

        if($reference === ''){
            $reference = trim((string)$row['note']) !== '' ? trim((string)$row['note']) : 'Payment';
        }

        // The vendor's advance given back in cash (Previous Due/Advance -> Receive): its own row on the
        // debit side, not a negative payment.
        $advance_received = (float)$row['amount'] < 0 && strpos((string)$row['note'], 'Advance Received - ') === 0;
        $ledger[] = [
            'trx_date' => $row['payment_date'],
            'type' => $advance_received ? 'Advance Received' : 'Payment',
            'reference' => $advance_received ? (string)preg_replace('/^Advance Received - /', '', (string)$row['note']) : $reference,
            'sort_order' => 2,
            'reference_id' => (int)$row['id'],
            'debit' => $advance_received ? -(float)$row['amount'] : 0,
            'credit' => $advance_received ? 0 : (float)$row['amount'],
        ];
    }

    /* Previous Due (Vendors → Previous Due): what was owed before; a negative one is an advance paid */

    if($opening_dues_on){
        $stmt = mysqli_prepare($conn, "SELECT id, entry_date, due_no, amount, notes FROM supplier_opening_dues WHERE supplier_id=? AND user_id=?");
        mysqli_stmt_bind_param($stmt, "ii", $supplier_id, $user_id);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        while($row = mysqli_fetch_assoc($result)){
            $ledger[] = [
                'trx_date' => $row['entry_date'],
                'type' => (float)$row['amount'] < 0 ? 'Previous Advance' : 'Previous Due',
                'reference' => $row['due_no'] . (trim((string)$row['notes']) !== '' ? ' - ' . trim((string)$row['notes']) : ''),
                'sort_order' => 0,
                'reference_id' => (int)$row['id'],
                'debit' => max(0, (float)$row['amount']),
                'credit' => max(0, -(float)$row['amount']),
            ];
        }
    }

    /* Purchase returns: the returned goods lower what we owe; cash the vendor refunded raises it back */

    $returns_table = mysqli_query($conn, "SHOW TABLES LIKE 'purchase_returns'");
    if($returns_table && mysqli_num_rows($returns_table) > 0){
        $stmt = mysqli_prepare(
            $conn,
            "SELECT r.id, r.return_date, r.return_no, r.total_amount, r.cash_refund, p.purchase_no
             FROM purchase_returns r
             LEFT JOIN purchases p ON p.id = r.purchase_id
             WHERE r.supplier_id=? AND r.user_id=?"
        );
        mysqli_stmt_bind_param($stmt, "ii", $supplier_id, $user_id);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);

        while($row = mysqli_fetch_assoc($result)){
            $ledger[] = [
                'trx_date' => $row['return_date'],
                'type' => 'Return',
                'reference' => $row['return_no'] . (trim((string)$row['purchase_no']) !== '' ? ' (' . $row['purchase_no'] . ')' : ''),
                'sort_order' => 3,
                'reference_id' => (int)$row['id'],
                'debit' => (float)$row['cash_refund'],
                'credit' => (float)$row['total_amount'],
            ];
        }
    }

    usort($ledger, function($a, $b){
        $date_compare = strtotime($a['trx_date']) - strtotime($b['trx_date']);

        if($date_compare != 0){
            return $date_compare;
        }

        if($a['sort_order'] != $b['sort_order']){
            return $a['sort_order'] - $b['sort_order'];
        }

        return $a['reference_id'] - $b['reference_id'];
    });

    /* Running balance and summary */

    $total_purchase = 0;
    $total_paid = 0;

    foreach($ledger as $index => $row){
        if($row['type'] === 'Return'){
            // A return is not a purchase: only its net effect lowers what is owed.
            $total_paid += $row['credit'] - $row['debit'];
        }else{
            $total_purchase += $row['debit'];
            $total_paid += $row['credit'];
        }
        $ledger[$index]['running_balance'] = $total_purchase - $total_paid;
    }

    $current_due = $total_purchase - $total_paid;

    return [
        'supplier' => $supplier,
        'ledger' => $ledger,
        'total_purchase' => $total_purchase,
        'total_paid' => $total_paid,
        'current_due' => $current_due,
        'current_due_label' => $current_due < 0 ? 'Advance' : 'Current Due', // paid over: adjusted on the next purchase
        'current_due_display' => abs($current_due),
    ];
}

// Ledger running balance without a minus sign: a negative balance means the company paid in advance.
if(!function_exists('ledger_balance_display')){
    function ledger_balance_display($balance)
    {
        $balance = round((float)$balance, 2);

        return $balance < 0
            ? number_format(abs($balance), 2) . ' (Advance)'
            : number_format($balance, 2);
    }
}
