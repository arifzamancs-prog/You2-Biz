<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/sales_return_helper.php';

$cid = (int)$_SESSION['user_id'];

if(is_agent_user() || !sales_return_enabled($conn, $cid)){
    header('Location: invoice_list.php');
    exit;
}

sales_return_schema($conn);

// Action → Del: the return is undone and removed (stock out again, cash back into the wallet,
// dues owed again), as Credit Note → History → Del does. Blocked when the stock was sold again,
// the advance was used or it paid for an exchange.
if($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_return'){
    $conn->begin_transaction();
    try{
        $deleted_no = sales_return_delete($conn, $cid, (int)($_POST['refund_id'] ?? 0));
        $conn->commit();
        $_SESSION['sales_return_flash'] = 'Return ' . $deleted_no . ' deleted: its stock, money and dues are back as before.';
    }catch(Throwable $e){
        $conn->rollback();
        if(!($e instanceof RuntimeException)) error_log($e->getMessage());
        $_SESSION['sales_return_error'] = $e instanceof RuntimeException ? $e->getMessage() : 'The return could not be deleted. Nothing was changed.';
    }
    header('Location: sales_return.php');
    exit;
}

$branch_scope = selected_branch_id($conn, false);
$find = trim((string)($_GET['invoice_no'] ?? ''));
$find_error = '';
$find_matches = [];

// Find an invoice by number and open its return or exchange form. Not a number: the invoices
// of that customer name, mobile number or amount; one opens at once,
// several are listed to pick from.
if($find !== ''){
    require_once '../includes/custom_doc_no_helper.php';
    custom_doc_no_schema($conn); // invoices.bill_no (looked up below)
    $found = sales_refund_query(
        $conn,
        // Any branch's invoice: a product sold at one branch can be returned at another.
        // By its number or its Bill No. (the barcode on a Bill No. invoice is its Bill No.).
        'SELECT id FROM invoices WHERE user_id=? AND (invoice_no=? OR bill_no=?) LIMIT 1',
        'iss',
        [$cid, $find, $find]
    )->get_result()->fetch_assoc();

    if($found){
        header('Location: ' . (($_GET['mode'] ?? '') === 'exchange' ? 'create_invoice.php?exchange=' : 'sales_return_create.php?invoice_id=') . (int)$found['id']);
        exit;
    }

    $where = [];
    $types = 'i';
    $values = [$cid];
    $like = '%' . $find . '%';
    $where[] = 'i.invoice_no LIKE ?'; $types .= 's'; $values[] = $like;
    $where[] = 'i.bill_no LIKE ?'; $types .= 's'; $values[] = $like;
    $where[] = 'i.customer_name LIKE ?'; $types .= 's'; $values[] = $like;
    $digits = preg_replace('/\D+/', '', $find);
    if(strlen($digits) >= 5 && preg_match('/^[\d\s+()-]+$/', $find)){
        // Mobile number in any form (01XXXXXXXXX, +880 1X XXXX XXXX …): compare the digits.
        $core = preg_replace('/^(?:880|0)/', '', $digits);
        $where[] = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(c.phone,''),' ',''),'-',''),'+',''),'(',''),')','') LIKE ?";
        $types .= 's'; $values[] = '%' . $core . '%';
    }
    $amount = str_replace(',', '', $find);
    if(is_numeric($amount)){
        $where[] = 'ABS(i.total_amount-?)<0.005'; $types .= 'd'; $values[] = (float)$amount;
    }
    $find_matches = sales_refund_query(
        $conn,
        "SELECT i.id, i.invoice_no, i.invoice_date, i.customer_name, i.total_amount, c.phone, c.customer_code
         FROM invoices i LEFT JOIN customers c ON c.id=i.customer_id AND c.user_id=i.user_id
         WHERE i.user_id=? AND i.accounting_status='posted' AND i.total_amount>0 AND (i.created_by_type IS NULL OR i.created_by_type<>'sales_refund')
" . '
         AND (' . implode(' OR ', $where) . ')
         ORDER BY i.id DESC LIMIT 50',
        $types,
        $values
    )->get_result()->fetch_all(MYSQLI_ASSOC);

    if(count($find_matches) === 1){
        header('Location: ' . (($_GET['mode'] ?? '') === 'exchange' ? 'create_invoice.php?exchange=' : 'sales_return_create.php?invoice_id=') . (int)$find_matches[0]['id']);
        exit;
    }

    if(!$find_matches) $find_error = 'No invoice found for "' . $find . '".';
}

$returns = sales_refund_query(
    $conn,
    'SELECT r.*, i.invoice_no, i.customer_name, c.customer_code, w.wallet_name, cn.invoice_no AS credit_no, xi.invoice_no AS exchange_invoice_no
     FROM sales_refunds r
     LEFT JOIN invoices i ON i.id=r.invoice_id
     LEFT JOIN customers c ON c.id=i.customer_id AND c.user_id=r.user_id
     LEFT JOIN wallets w ON w.id=r.wallet_id
     LEFT JOIN invoices cn ON cn.id=r.credit_invoice_id
     LEFT JOIN invoices xi ON xi.id=r.exchange_invoice_id
     WHERE r.user_id=?' . ($branch_scope > 0 ? ' AND r.branch_id=' . (int)$branch_scope : '') . '
     ORDER BY r.id DESC LIMIT 500',
    'i',
    [$cid]
)->get_result()->fetch_all(MYSQLI_ASSOC);
$show_due_column = (bool)array_filter($returns, fn($row) => (float)$row['due_adjusted'] > 0.009);
// A return of several invoices: every invoice it took lines from (id => invoice no).
$return_invoices = [];
if($returns){
    $return_ids = implode(',', array_map(fn($row) => (int)$row['id'], $returns));
    foreach(sales_refund_query($conn, 'SELECT DISTINCT ri.refund_id, i.id, i.invoice_no FROM sales_refund_items ri JOIN invoice_items ii ON ii.id=ri.invoice_item_id JOIN invoices i ON i.id=ii.invoice_id WHERE ri.refund_id IN (' . $return_ids . ') ORDER BY i.id')->get_result()->fetch_all(MYSQLI_ASSOC) as $ri_row){
        $return_invoices[(int)$ri_row['refund_id']][(int)$ri_row['id']] = $ri_row['invoice_no'];
    }
}
$show_advance_column = (bool)array_filter($returns, fn($row) => (float)$row['advance_amount'] > 0.009);
$recent = sales_refund_query(
    $conn,
    "SELECT i.invoice_no, i.customer_name, i.total_amount, c.phone FROM invoices i
     LEFT JOIN customers c ON c.id=i.customer_id AND c.user_id=i.user_id
     WHERE i.user_id=? AND i.accounting_status='posted' AND i.total_amount>0 AND (i.created_by_type IS NULL OR i.created_by_type<>'sales_refund')
" . '
     ORDER BY i.id DESC LIMIT 300',
    'i',
    [$cid]
)->get_result()->fetch_all(MYSQLI_ASSOC);
$message = $_SESSION['sales_return_error'] ?? '';
unset($_SESSION['sales_return_error']);
$flash = $_SESSION['sales_return_flash'] ?? '';
unset($_SESSION['sales_return_flash']);

function sales_return_list_h($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

?>

<div class="card">

<div class="card-header">
    <h3 class="card-title">Sales Return</h3>
</div>

<div class="card-body">

<?php if($flash !== ''){ ?>
    <div class="alert alert-success"><?= sales_return_list_h($flash); ?></div>
<?php } ?>
<?php if($message !== ''){ ?>
    <div class="alert alert-danger"><?= sales_return_list_h($message); ?></div>
<?php } ?>
<?php // Several invoices returned together: one return each, with its Print button (shows once).
$multi_saved = array_map('intval', (array)($_SESSION['sales_return_saved'] ?? []));
unset($_SESSION['sales_return_saved']);
if($multi_saved){
    $multi_rows = sales_refund_query($conn, 'SELECT r.id, cn.invoice_no AS credit_no, i.invoice_no FROM sales_refunds r LEFT JOIN invoices cn ON cn.id=r.credit_invoice_id LEFT JOIN invoices i ON i.id=r.invoice_id WHERE r.user_id=? AND r.id IN (' . implode(',', $multi_saved) . ') ORDER BY r.id', 'i', [(int)$_SESSION['user_id']])->get_result()->fetch_all(MYSQLI_ASSOC);
?>
    <div class="alert alert-success">
        <strong><?= count($multi_rows); ?> returns saved.</strong>
        <?php foreach($multi_rows as $multi_row){ ?><a href="sales_return_print.php?id=<?= (int)$multi_row['id']; ?>" target="_blank" class="btn btn-sm btn-light ml-2" style="color:#155724;text-decoration:none"><i class="fas fa-print"></i> <?= sales_return_list_h(($multi_row['credit_no'] ?: 'Return') . ' (' . $multi_row['invoice_no'] . ')'); ?></a><?php } ?>
    </div>
    <script>if (window.history.replaceState) history.replaceState(null, '', 'sales_return.php');</script>
<?php } ?>
<?php if($find_error !== ''){ ?>
    <div class="alert alert-danger"><?= sales_return_list_h($find_error); ?></div>
<?php } ?>

<form method="get" class="mb-3">
    <div class="input-group" style="max-width:720px;">
        <input type="text" id="return_invoice_find" name="invoice_no" aria-label="Invoice no, customer name, mobile no or amount" class="form-control" list="returnInvoices" required
               placeholder="Type invoice no, customer name, mobile no or amount" value="<?= sales_return_list_h($find); ?>">
        <datalist id="returnInvoices">
            <?php foreach($recent as $row){ ?>
                <option value="<?= sales_return_list_h($row['invoice_no']); ?>"><?= sales_return_list_h($row['customer_name'] . (trim((string)($row['phone'] ?? '')) !== '' ? ' - ' . $row['phone'] : '') . ' - ' . number_format((float)$row['total_amount'], 2)); ?></option>
            <?php } ?>
        </datalist>
        <div class="input-group-append">
            <button type="submit" name="mode" value="return" class="btn btn-primary"><i class="fas fa-undo"></i> Return</button>
            <button type="submit" name="mode" value="exchange" class="btn btn-outline-primary"><i class="fas fa-exchange-alt"></i> Exchange</button>
        </div>
    </div>
</form>

<?php if(count($find_matches) > 1){ ?>
<div class="card card-outline card-primary mb-3" style="max-width:720px;">
    <div class="card-header py-2"><strong><?= count($find_matches); ?> invoices found for "<?= sales_return_list_h($find); ?>"</strong> <small class="text-muted">- pick one</small></div>
    <div class="card-body p-0"><div class="table-responsive"><table class="table table-sm table-hover mb-0">
        <thead><tr><th>Invoice No</th><th>Date</th><th>Customer</th><th class="text-right">Total</th><th></th></tr></thead>
        <tbody>
        <?php foreach($find_matches as $match){ ?>
            <tr>
                <td><?= sales_return_list_h($match['invoice_no']); ?></td>
                <td><?= sales_return_list_h(date('d-m-Y', strtotime((string)$match['invoice_date']))); ?></td>
                <td><?= sales_return_list_h($match['customer_name']); ?><?php if(trim((string)$match['phone']) !== ''){ ?><br><small class="text-muted"><?= sales_return_list_h($match['phone']); ?></small><?php } ?></td>
                <td class="text-right"><?= number_format((float)$match['total_amount'], 2); ?></td>
                <td class="text-right text-nowrap">
                    <a class="btn btn-primary btn-xs" href="sales_return_create.php?invoice_id=<?= (int)$match['id']; ?>"><i class="fas fa-undo"></i> Return</a>
                    <a class="btn btn-outline-primary btn-xs" href="create_invoice.php?exchange=<?= (int)$match['id']; ?>"><i class="fas fa-exchange-alt"></i> Exchange</a>
                </td>
            </tr>
        <?php } ?>
        </tbody>
    </table></div></div>
</div>
<?php } ?>

<div class="table-responsive">
<table id="example1" data-desktop-table="true" class="table table-bordered table-striped">
    <thead>
    <tr>
        <th>Return No</th>
        <th>Date</th>
        <th>Invoice No</th>
        <th>Customer</th>
        <th>Total</th>
        <th>Cash Refund</th>
        <?php if($show_due_column){ ?><th>Due Deducted</th><?php } ?>
        <?php if($show_advance_column){ ?><th>Advance</th><?php } ?>
        <th>Action</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach($returns as $row){ ?>
        <?php $value = (float)$row['return_value'] > 0 ? (float)$row['return_value'] : (float)$row['amount']; ?>
        <tr>
            <td>
                <?= sales_return_list_h($row['credit_no'] ?: ('#' . $row['id'])); ?>
                <?php if(!empty($row['free_mode'])){ // Credit Note -> Free Mode: sold without an invoice. ?><br><span class="badge badge-info">Free Mode</span><?php } ?>
                <?php if(!empty($row['exchange_invoice_id'])){ ?>
                    <br><span class="badge badge-primary">Exchange</span>
                    <a href="view_invoice.php?id=<?= (int)$row['exchange_invoice_id']; ?>"><?= sales_return_list_h($row['exchange_invoice_no']); ?></a>
                <?php } ?>
            </td>
            <td><?= sales_return_list_h(app_date($row['created_at'])); ?></td>
            <td><?php if(!empty($row['free_mode'])){ ?><span class="text-muted">No invoice (Free Mode)</span><?php }else{ $row_invoices = $return_invoices[(int)$row['id']] ?? [(int)$row['invoice_id'] => $row['invoice_no']]; foreach($row_invoices as $row_invoice_id => $row_invoice_no){ ?><a href="view_invoice.php?id=<?= (int)$row_invoice_id; ?>" class="d-block"><?= sales_return_list_h($row_invoice_no); ?></a><?php } } ?></td>
            <td><?= sales_return_list_h($row['customer_name']); ?><?= !empty($row['customer_code']) ? ' (ID: ' . sales_return_list_h($row['customer_code']) . ')' : ''; ?></td>
            <td><?= number_format($value, 2); ?></td>
            <td><?= number_format((float)$row['amount'], 2); ?><?= (float)$row['amount'] > 0 && !empty($row['wallet_name']) ? '<br><small class="text-muted">' . sales_return_list_h($row['wallet_name']) . '</small>' : ''; ?></td>
            <?php if($show_due_column){ ?><td><?= number_format((float)$row['due_adjusted'], 2); ?></td><?php } ?>
            <?php if($show_advance_column){ ?><td><?= number_format((float)$row['advance_amount'], 2); ?></td><?php } ?>
            <td class="text-nowrap">
                <a href="sales_return_print.php?id=<?= (int)$row['id']; ?>" target="_blank" class="btn btn-success btn-sm">Print</a>
                <?php // Edit: a return of products, exchanges too (not the old cash-only refund). ?>
                <?php if((float)$row['return_value'] > 0 && !is_agent_user() && empty($row['free_mode'])){ ?>
                <a href="sales_return_create.php?edit=<?= (int)$row['id']; ?>" class="btn btn-warning btn-sm">Edit</a>
                <?php } ?>
                <?php // Del: grey with the reason when the return can no longer be undone. ?>
                <?php $del_block = sales_return_delete_block_reason($conn, $cid, $row); $del_no = (string)($row['credit_no'] ?: ('#' . $row['id'])); ?>
                <?php if($del_block === ''){ ?>
                <form method="post" class="d-inline" onsubmit="return confirm(<?= sales_return_list_h(json_encode('Delete return ' . $del_no . '? Its stock goes out again, the cash refund goes back into the wallet and the dues it paid are owed again.')); ?>);">
                    <input type="hidden" name="action" value="delete_return">
                    <input type="hidden" name="refund_id" value="<?= (int)$row['id']; ?>">
                    <button type="submit" class="btn btn-danger btn-sm">Del</button>
                </form>
                <?php }else{ ?>
                <span class="d-inline-block" tabindex="0" title="<?= sales_return_list_h($del_block); ?>"><button type="button" class="btn btn-danger btn-sm" disabled style="pointer-events:none">Del</button></span>
                <?php } ?>
            </td>
        </tr>
    <?php } ?>
    </tbody>
</table>
</div>

</div>

</div>

<?php require_once '../includes/footer.php'; ?>
