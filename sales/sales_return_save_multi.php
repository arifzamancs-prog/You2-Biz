<?php
// Sales Return from several invoices of one customer at once (Sales Return → "Return from another
// invoice of this customer"): ONE return (one Return No, one credit note, one print) holding the
// lines of every invoice; each line still points at its own invoice line, so what is left to return
// on each invoice stays right. Also saves an edit of such a return (edit_id). All or nothing.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/sales_return_helper.php';

$cid = (int)$_SESSION['user_id'];

if(is_agent_user() || !sales_return_enabled($conn, $cid) || $_SERVER['REQUEST_METHOD'] !== 'POST'){
    header('Location: invoice_list.php');
    exit;
}

// Schema work before the transaction: CREATE/ALTER TABLE would commit it.
sales_return_schema($conn);
$invoice_ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST['invoice_ids'] ?? ''))))));
$edit_id = (int)($_POST['edit_id'] ?? 0);
$back = $edit_id > 0 ? 'sales_return_create.php?edit=' . $edit_id : 'sales_return_create.php?invoice_ids=' . implode(',', $invoice_ids);
if(count($invoice_ids) < 2){
    header('Location: ' . ($invoice_ids ? 'sales_return_create.php?invoice_id=' . $invoice_ids[0] : 'sales_return.php'));
    exit;
}

try{
    $edit_branch = $edit_id > 0 ? sales_return_get($conn, $cid, $edit_id) : null;
    $branch = $edit_branch ? (int)$edit_branch['branch_id'] : sales_return_branch($conn, $cid, $invoice_ids[0]);
    foreach($invoice_ids as $id){
        if(!$edit_branch && sales_return_branch($conn, $cid, $id) !== $branch) throw new RuntimeException('All the invoices must be returned at the same branch.');
    }
}catch(RuntimeException $e){
    $_SESSION['sales_return_error'] = $e->getMessage();
    header('Location: sales_return.php');
    exit;
}
$GLOBALS['stock_wallet_branch_id'] = $branch;

$cash = round(max(0, (float)($_POST['cash_refund'] ?? 0)), 2);
$due = round(max(0, (float)($_POST['due_adjusted'] ?? 0)), 2);
$advance = round(max(0, (float)($_POST['advance_amount'] ?? 0)), 2);
$wallet_id = (int)($_POST['refund_wallet_id'] ?? 0);
$note = (string)($_POST['note'] ?? '');
$all_qty = (array)($_POST['return_qty'] ?? []);
$all_condition = (array)($_POST['item_condition'] ?? []);

$conn->begin_transaction();

try{
    $edit_return = null;
    if($edit_id > 0){
        $edit_return = sales_return_get($conn, $cid, $edit_id, true);
        if(!$edit_return) throw new RuntimeException('Return not found.');
        if(($reason = sales_return_edit_block_reason($conn, $cid, $edit_return)) !== '') throw new RuntimeException($reason);
        // The old return is undone first; the edited one takes its place (same Return No).
        sales_return_reverse($conn, $cid, $edit_return);
    }
    $picks = [];
    $customer_id = 0;
    $main_invoice = null;
    foreach($invoice_ids as $invoice_id){
        sales_refund_query($conn, 'SELECT id FROM invoices WHERE id=? AND user_id=? FOR UPDATE', 'ii', [$invoice_id, $cid])->get_result();
        $invoice = sales_return_fetch_invoice($conn, $cid, $invoice_id);
        if(($reason = sales_return_block_reason($invoice)) !== '') throw new RuntimeException(($invoice['invoice_no'] ?? 'Invoice') . ': ' . $reason);
        if((int)$invoice['customer_id'] <= 0) throw new RuntimeException('Several invoices can be returned together only for a registered customer.');
        if($customer_id === 0) $customer_id = (int)$invoice['customer_id'];
        if(!$main_invoice) $main_invoice = $invoice;
        if((int)$invoice['customer_id'] !== $customer_id) throw new RuntimeException('All the invoices must be of the same customer.');
        $qty = (array)($all_qty[$invoice_id] ?? []);
        // An invoice with nothing entered is simply left out.
        if(array_sum(array_map(fn($v) => max(0, (int)$v), $qty)) <= 0) continue;
        $picks[] = ['invoice' => $invoice, 'pick' => sales_return_pick($conn, $invoice, $qty, (array)($all_condition[$invoice_id] ?? []), $edit_id)];
    }
    if(!$picks) throw new RuntimeException('Enter a quantity for at least one product to return.');

    $total = round(array_sum(array_map(fn($p) => (float)$p['pick']['total'], $picks)), 2);
    $exchange_fixed = $edit_return ? round((float)$edit_return['exchange_amount'], 2) : 0.0;
    if(abs($cash + $due + $advance + $exchange_fixed - $total) > 0.009){
        throw new RuntimeException('Cash + Due + Advance must equal the return total (' . number_format($total, 2) . ').');
    }
    $customer_due = sales_return_customer_due($conn, $cid, $branch, $customer_id);
    if($due > $customer_due + 0.009) throw new RuntimeException('The due to deduct is more than the customer owes.');
    // An advance next to an unpaid due would leave the invoice dues and the ledger apart.
    if($advance > 0 && $due < $customer_due - 0.009) throw new RuntimeException('Deduct the customer\'s full due before keeping an advance.');

    $actor_id = (int)($_SESSION['login_user_id'] ?? $cid);
    $actor_name = trim((string)($_SESSION['login_name'] ?? ''));
    // One pick with the lines of every invoice.
    $pick = ['lines' => array_merge(...array_map(fn($p) => $p['pick']['lines'], $picks)), 'total' => $total];
    $exchange_part = $edit_return ? round((float)$edit_return['exchange_amount'], 2) : 0.0;
    if($exchange_part > 0.009 && $total + 0.009 < $exchange_part){
        throw new RuntimeException('The return total cannot be less than ' . number_format($exchange_part, 2) . ' used in the exchange.');
    }
    $return = sales_return_create($conn, $cid, $branch, $main_invoice, $pick, $actor_id, $actor_name, $note, $edit_return);
    sales_return_settle($conn, $cid, $branch, $main_invoice, $return, [
        'cash' => $cash,
        'wallet_id' => $wallet_id,
        'due' => $due,
        'advance' => $advance,
        'exchange' => $exchange_part,
    ]);

    $conn->commit();
    header('Location: sales_return_print.php?id=' . $return['id']);
    exit;

}catch(Throwable $e){
    $conn->rollback();
    $_SESSION['sales_return_error'] = $e instanceof RuntimeException ? $e->getMessage() : 'The return could not be saved. Nothing was changed. Please try again.';
    if(!($e instanceof RuntimeException)) error_log($e->getMessage());
    header('Location: ' . $back);
    exit;
}
