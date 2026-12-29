<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/printing_helper.php';
require_once '../includes/invoice_posting_helper.php';
require_once '../includes/customer_opening_due_helper.php';
require_once '../includes/project_package_helper.php';

$user_id = $_SESSION['user_id'];

require_once '../includes/contact_code_helper.php';
contact_code_prepare($conn, 'customer', $user_id);
ensure_invoice_posting_columns($conn);
ensure_customer_opening_due_tables($conn);

$customer_id = isset($_GET['id'])
    ? (int)$_GET['id']
    : 0;

/* Account/Profile */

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

$result = mysqli_stmt_get_result($stmt);

$account = mysqli_fetch_assoc($result);

$account_name =
    $account['name'] ?? 'Account';

/* Customer */

$sql = "SELECT *
        FROM customers
        WHERE id=?
        AND user_id=?";

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param(
    $stmt,
    "ii",
    $customer_id,
    $user_id
);

mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);

$customer = mysqli_fetch_assoc($result);

if(!$customer){
    die("Customer Not Found");
}

/* Ledger */

$ledger = [];

// Same helper as the full Biz ledger page, which PHP may have declared already.
if(!function_exists('ledger_invoice_no_from_payment_reference')){
    function ledger_invoice_no_from_payment_reference($reference)
    {
        $reference = trim((string)$reference);
    
        if(preg_match('/^Invoice Payment - (INV-[0-9]+)/', $reference, $matches)){
            return $matches[1];
        }
    
        if(preg_match('/^Outstanding Amount - (INV-[0-9]+)/', $reference, $matches)){
            return $matches[1];
        }
    
        return '';
    }
}

/* Invoices */

$sql = "SELECT
            invoice_date,
            invoice_no,
            total_amount,
            id,
            created_at
        FROM invoices
        WHERE customer_id=?
        AND user_id=?
        AND accounting_status='posted'";

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param(
    $stmt,
    "ii",
    $customer_id,
    $user_id
);

mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);

while($row=mysqli_fetch_assoc($result)){

    $ledger[] = [

        'trx_date'  => $row['invoice_date'],
        'trx_time'  => (string)($row['created_at'] ?? ''),
        'type'      => 'Invoice',
        'reference' => $row['invoice_no'],
        'invoice_no' => $row['invoice_no'],
        'sort_order' => 1,
        'reference_id' => $row['id'],
        'debit'     => $row['total_amount'],
        'credit'    => 0

    ];

}

/* Payments */

$sql = "SELECT
            payment_date,
            amount,
            note,
            id,
            created_at
        FROM customer_payments
        WHERE customer_id=?
        AND user_id=?";

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param(
    $stmt,
    "ii",
    $customer_id,
    $user_id
);

mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);

while($row=mysqli_fetch_assoc($result)){

    $payment_invoice_no =
        ledger_invoice_no_from_payment_reference($row['note']);

    $ledger[] = [

        'trx_date'  => $row['payment_date'],
        'trx_time'  => (string)($row['created_at'] ?? ''),
        'type'      => ((float)$row['amount'] < 0 && strpos((string)$row['note'], 'Advance Refund - ') === 0 ? 'Advance Refund' : 'Payment'),
        'reference' => $row['note'],
        'invoice_no' => $payment_invoice_no,
        'sort_order' => 2,
        'reference_id' => $row['id'],
        'debit'     => ((float)$row['amount'] < 0 && strpos((string)$row['note'], 'Advance Refund - ') === 0 ? -(float)$row['amount'] : 0),
        'credit'    => ((float)$row['amount'] < 0 && strpos((string)$row['note'], 'Advance Refund - ') === 0 ? 0 : $row['amount'])

    ];

}

// A Previous Due made by a bounced cheque: "Bounced Cheque <no>, <dd-mm-yyyy>".
if(!function_exists('ledger_bounced_cheque_note')){
function ledger_bounced_cheque_note($value)
{
    $value = trim((string)$value);
    if($value === ''){
        return '';
    }
    [$no, $date] = array_pad(explode('|', $value, 2), 2, '');
    $date = trim($date) !== '' && strtotime($date) ? date('d-m-Y', strtotime($date)) : '';
    return 'Bounced Cheque ' . trim($no) . ($date !== '' ? ', ' . $date : '');
}
}

/* Previous Due Entries (a bounced cheque's due shows that cheque's number and date) */

$ledger_has_cheques = (bool)mysqli_fetch_row(mysqli_query($conn, "SHOW TABLES LIKE 'cheque_receipts'"));
$sql = "SELECT
            entry_date,
            due_no,
            amount,
            id,
            created_at"
        . ($ledger_has_cheques ? ",
            (SELECT CONCAT(cr.cheque_no, '|', COALESCE(cr.cheque_date, '')) FROM cheque_receipts cr WHERE cr.bounce_due_id=customer_opening_dues.id AND cr.user_id=customer_opening_dues.user_id ORDER BY cr.id DESC LIMIT 1) AS bounced_cheque" : '') . "
        FROM customer_opening_dues
        WHERE customer_id=?
        AND user_id=?";

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param(
    $stmt,
    "ii",
    $customer_id,
    $user_id
);

mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);

while($row=mysqli_fetch_assoc($result)){

    $ledger[] = [

        'trx_date'  => $row['entry_date'],
        'trx_time'  => (string)($row['created_at'] ?? ''),
        'type'      => ((float)$row['amount'] < 0 ? 'Previous Advance' : 'Previous Due'),
        'reference' => $row['due_no'],
        'bounce_note' => ledger_bounced_cheque_note($row['bounced_cheque'] ?? ''),
        'invoice_no' => '',
        'sort_order' => 0,
        'reference_id' => $row['id'],
        'debit'     => max((float)$row['amount'], 0),
        'credit'    => max(-(float)$row['amount'], 0)

    ];

}

/* Merge Invoice + Same Invoice Payment */

$merged_ledger = [];

foreach($ledger as $entry){

    $merge_key = '';

    if(
        $entry['invoice_no'] !== '' &&
        in_array($entry['type'], ['Invoice', 'Payment'], true)
    ){
        $merge_key =
            $entry['trx_date'] . '|' .
            $entry['invoice_no'];
    }

    if($merge_key === ''){
        $merged_ledger[] = $entry;
        continue;
    }

    $existing_index = null;

    foreach($merged_ledger as $index => $merged_entry){
        if(($merged_entry['merge_key'] ?? '') === $merge_key){
            $existing_index = $index;
            break;
        }
    }

    if($existing_index === null){
        $entry['merge_key'] = $merge_key;

        if($entry['type'] === 'Payment'){
            $entry['type'] = 'Invoice';
            $entry['reference'] = $entry['invoice_no'] !== ''
                ? $entry['invoice_no']
                : $entry['reference'];
            $entry['sort_order'] = 1;
        }

        $merged_ledger[] = $entry;
        continue;
    }

    $merged_ledger[$existing_index]['debit'] +=
        (float)$entry['debit'];

    $merged_ledger[$existing_index]['credit'] +=
        (float)$entry['credit'];

    if(
        $merged_ledger[$existing_index]['invoice_no'] === '' &&
        $entry['invoice_no'] !== ''
    ){
        $merged_ledger[$existing_index]['invoice_no'] =
            $entry['invoice_no'];
    }

    if(
        $merged_ledger[$existing_index]['reference'] === '' ||
        str_starts_with(
            (string)$merged_ledger[$existing_index]['reference'],
            'Invoice Payment - '
        )
    ){
        $merged_ledger[$existing_index]['reference'] =
            $entry['invoice_no'] !== ''
                ? $entry['invoice_no']
                : $entry['reference'];
    }

    $merged_ledger[$existing_index]['type'] = 'Invoice';
    $merged_ledger[$existing_index]['sort_order'] = 1;
}

$ledger = $merged_ledger;

// Date and time of a line: the time it was entered, when it was entered on its own date; otherwise the date only.
function ledger_print_when(array $row)
{
    $time = (string)($row['trx_time'] ?? '');
    if ($time !== '' && substr($time, 0, 10) === substr((string)$row['trx_date'], 0, 10)) return app_datetime($time);
    return app_date($row['trx_date']);
}

/* Sort */

usort($ledger,function($a,$b){

    $date_compare =
        strtotime($a['trx_date'])
        - strtotime($b['trx_date']);

    if($date_compare != 0){
        return $date_compare;
    }

    // The same day: in the order they happened (a payment before a later invoice).
    if(($a['trx_time'] ?? '') !== '' && ($b['trx_time'] ?? '') !== '' && $a['trx_time'] !== $b['trx_time']){
        return strcmp($a['trx_time'], $b['trx_time']);
    }

    if($a['sort_order'] != $b['sort_order']){
        return $a['sort_order'] - $b['sort_order'];
    }

    return $a['reference_id'] - $b['reference_id'];

});

$total_sales = 0;
$total_paid  = 0;

foreach($ledger as $entry){

    $total_sales += $entry['debit'];
    $total_paid  += $entry['credit'];

}

$current_due = $total_sales - $total_paid;
$current_due_label = $current_due < 0 ? 'Advance' : 'Current Due';
$current_due_display = $current_due < 0 ? abs($current_due) : $current_due;

$running_ledger = [];
$balance = 0;

foreach($ledger as $row){

    $balance += (float)$row['debit'];
    $balance -= (float)$row['credit'];

    $row['running_balance'] = $balance;
    $running_ledger[] = $row;
}

$ledger = $running_ledger;

/* Returnable Products */

$returnable_sql = "SELECT
                       i.invoice_date,
                       p.product_name,
                       SUM(CASE WHEN ii.quantity > 0 THEN ii.quantity ELSE 0 END) AS given_qty,
                       SUM(CASE WHEN ii.quantity < 0 THEN ABS(ii.quantity) ELSE 0 END) AS returned_qty
                   FROM invoice_items ii
                   INNER JOIN invoices i
                       ON i.id = ii.invoice_id
                   LEFT JOIN products p
                       ON p.id = ii.product_id
                   WHERE i.customer_id=?
                   AND i.user_id=?
                   AND i.accounting_status='posted'
                   AND ii.unit_price = 0
                   GROUP BY i.invoice_date, ii.product_id, p.product_name
                   HAVING given_qty > 0 OR returned_qty > 0
                   ORDER BY i.invoice_date ASC, p.product_name ASC";

$returnable_stmt = mysqli_prepare($conn, $returnable_sql);

mysqli_stmt_bind_param(
    $returnable_stmt,
    "ii",
    $customer_id,
    $user_id
);

mysqli_stmt_execute($returnable_stmt);

$returnable_products =
    mysqli_stmt_get_result($returnable_stmt);

// Inventory and Fashion Retail show this section only when the customer has returnable products.
$show_returnable_products = mysqli_num_rows($returnable_products) > 0
    || !in_array(project_package_company_type($conn, (int)$user_id), ['Stock Product', 'Fashion house'], true);

/* Purchased Products: every product line on the customer's posted invoices. The ledger print
   shows the statement only; the Purchased Products' own Print button (?products=1) prints only
   this list. */

$products_print = !empty($_GET['products']);
$show_purchase_history = $products_print && in_array(project_package_company_type($conn, (int)$user_id), ['Stock Product', 'Fashion house'], true);
if($products_print) $show_returnable_products = false;
$show_purchase_branch = $show_purchase_history && company_multi_branch_enabled($conn, (int)$user_id);
$purchase_history = [];
$purchase_total_qty = 0;
$purchase_total_amount = 0;

if($show_purchase_history){
    $purchase_stmt = mysqli_prepare(
        $conn,
        "SELECT i.id AS invoice_id, i.invoice_no, i.invoice_date,
                COALESCE(NULLIF(b.branch_name, ''), 'Head Office') AS branch_name,
                p.product_name, p.sku, ii.variant_name, ii.quantity, ii.unit_price, ii.total_price
         FROM invoice_items ii
         INNER JOIN invoices i ON i.id = ii.invoice_id
         LEFT JOIN products p ON p.id = ii.product_id
         LEFT JOIN branches b ON b.id = i.branch_id
         WHERE i.customer_id=?
         AND i.user_id=?
         AND i.accounting_status='posted'
         ORDER BY i.invoice_date DESC, i.id DESC, ii.id ASC"
    );
    mysqli_stmt_bind_param($purchase_stmt, "ii", $customer_id, $user_id);
    mysqli_stmt_execute($purchase_stmt);
    $purchase_history = mysqli_fetch_all(mysqli_stmt_get_result($purchase_stmt), MYSQLI_ASSOC);

    foreach($purchase_history as &$purchase_line){
        $purchase_line['product_label'] = (string)($purchase_line['product_name'] ?? 'Product')
            . (trim((string)$purchase_line['variant_name']) !== '' ? ' (' . trim((string)$purchase_line['variant_name']) . ')' : '')
            . ((float)$purchase_line['quantity'] < 0 ? ' [Return]' : '');
        $purchase_total_qty += (float)$purchase_line['quantity'];
        $purchase_total_amount += (float)$purchase_line['total_price'];
    }
    unset($purchase_line);
}

$custom_printing = is_custom_printing($conn);
$custom_size = current_printing_custom_size($conn);
$custom_top_margin = current_printing_custom_top_margin($conn);
$custom_page_size = $custom_size['width'] . 'in ' . $custom_size['height'] . 'in';
$custom_page_width = $custom_size['width'] . 'in';
$custom_page_margin = $custom_top_margin . 'in 12mm 12mm 12mm';

if(is_pos_printing($conn)){
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>Customer Ledger</title>

<style>
/* Dark header bars and the Total Due row print exactly as on screen; without this, browsers drop
   background colours when printing and their white text comes out faded on white paper. */
*{-webkit-print-color-adjust:exact;print-color-adjust:exact}
@page{
    size:<?= printing_pos_width_css($conn); ?> auto;
    margin:<?= printing_pos_margin_css($conn); ?>;
}

body{
    background:#f5f5f5;
    color:#111;
    font-family:Arial, sans-serif;
    font-size:11px;
    line-height:1.35;
    margin:0;
}

.receipt{
    background:#fff;
    margin:12px auto;
    padding:8px;
    width:<?= printing_pos_width_css($conn); ?>;
}

.no-print{
    margin:12px auto 0;
    text-align:right;
    width:<?= printing_pos_width_css($conn); ?>;
}

button{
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

h2{
    font-size:15px;
    margin:0 0 3px;
}

h3{
    border-bottom:1px dashed #111;
    border-top:1px dashed #111;
    font-size:12px;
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
    font-size:10px;
    text-align:left;
}

.summary td{
    border:0;
    padding:2px 0;
}

.grand td{
    border-top:1px dashed #111;
    font-weight:bold;
    padding-top:5px;
}

@media print{
    body{
        background:#fff;
    }

    .no-print{
        display:none;
    }

    .receipt{
        margin:0;
        padding:0;
        width:auto;
    }
}
</style>
</head>

<body>

<div class="no-print">
    <button onclick="window.print()">Print</button>
</div>

<main class="receipt">
    <div class="text-center">
        <h2><?= htmlspecialchars($account_name); ?></h2>
        <?php if(!empty($account['address']) && $account['address'] != 'None'){ ?>
            <div class="muted"><?= htmlspecialchars($account['address']); ?></div>
        <?php } ?>
        <?php if(!empty($account['phone'])){ ?>
            <div class="muted">Phone: <?= htmlspecialchars($account['phone']); ?></div>
        <?php } ?>
    </div>

    <h3><?= $products_print ? 'Purchased Products' : 'Customer Ledger'; ?></h3>

    <div class="line">
        <span>Customer</span>
        <strong><?= htmlspecialchars(contact_name_with_code($customer['customer_name'], $customer['customer_code'] ?? '')); ?></strong>
    </div>
    <div class="line">
        <span>Phone</span>
        <span><?= htmlspecialchars($customer['phone']); ?></span>
    </div>

<?php if(!$products_print){ ?>
    <table class="summary">
        <tr>
            <td>Total Sales</td>
            <td class="text-right"><?= number_format($total_sales,2); ?></td>
        </tr>
        <tr>
            <td>Total Paid</td>
            <td class="text-right"><?= number_format($total_paid,2); ?></td>
        </tr>
        <tr class="grand">
            <td><?= htmlspecialchars($current_due_label); ?></td>
            <td class="text-right"><?= number_format($current_due_display,2); ?></td>
        </tr>
    </table>

    <table>
        <thead>
        <tr>
            <th>Date</th>
            <th>Type</th>
            <th class="text-right">Debit</th>
            <th class="text-right">Credit</th>
        </tr>
        </thead>
        <tbody>
        <?php if(empty($ledger)){ ?>
            <tr>
                <td colspan="4" class="text-center muted">No ledger entries found.</td>
            </tr>
        <?php } ?>
        <?php foreach($ledger as $row){ ?>
            <tr>
                <td><?= htmlspecialchars(ledger_print_when($row)); ?></td>
                <td><?= htmlspecialchars($row['type']); ?><br><span class="muted"><?= htmlspecialchars($row['reference']); ?></span><?php if(!empty($row['bounce_note'])){ ?><br><span style="color:#b91c1c;font-weight:bold">[<?= htmlspecialchars($row['bounce_note']); ?>]</span><?php } ?></td>
                <td class="text-right"><?= number_format($row['debit'],2); ?></td>
                <td class="text-right"><?= number_format($row['credit'],2); ?></td>
            </tr>
        <?php } ?>
        </tbody>
    </table>
<?php } ?>

<?php if($show_purchase_history){ ?>

    <table>
        <thead>
        <tr>
            <th>Product</th>
            <th class="text-right">Qty</th>
            <th class="text-right">Total</th>
        </tr>
        </thead>
        <tbody>
        <?php if(empty($purchase_history)){ ?>
            <tr>
                <td colspan="3" class="text-center muted">No products purchased yet.</td>
            </tr>
        <?php } ?>
        <?php
        // One row per invoice: its date, no and branch, then each product with Qty × Price = Total.
        $print_invoices = [];
        foreach($purchase_history as $line){
            $print_key = (int)$line['invoice_id'];
            if(!isset($print_invoices[$print_key])) $print_invoices[$print_key] = ['head' => $line, 'lines' => [], 'qty' => 0.0, 'total' => 0.0];
            $print_invoices[$print_key]['lines'][] = $line;
            $print_invoices[$print_key]['qty'] += (float)$line['quantity'];
            $print_invoices[$print_key]['total'] += (float)$line['total_price'];
        }
        foreach($print_invoices as $print_invoice){ $head = $print_invoice['head']; ?>
            <tr>
                <td><strong><?= htmlspecialchars($head['invoice_no']); ?></strong><span class="muted"> · <?= htmlspecialchars(app_date($head['invoice_date'])); ?><?= $show_purchase_branch ? ' · ' . htmlspecialchars($head['branch_name']) : ''; ?></span>
                    <?php foreach($print_invoice['lines'] as $line){ ?><br>&nbsp;&nbsp;<?= htmlspecialchars($line['product_label']); ?> <span class="muted"><?= number_format((float)$line['quantity'],0); ?> × <?= number_format((float)$line['unit_price'],2); ?> = <?= number_format((float)$line['total_price'],2); ?></span><?php } ?></td>
                <td class="text-right"><?= number_format($print_invoice['qty'],0); ?></td>
                <td class="text-right"><?= number_format($print_invoice['total'],2); ?></td>
            </tr>
        <?php } ?>
        <?php if(!empty($purchase_history)){ ?>
            <tr>
                <th class="text-right">Total</th>
                <th class="text-right"><?= number_format($purchase_total_qty,0); ?></th>
                <th class="text-right"><?= number_format($purchase_total_amount,2); ?></th>
            </tr>
        <?php } ?>
        </tbody>
    </table>
<?php } ?>

<?php if($show_returnable_products){ ?>
    <h3>Returnable Products</h3>

    <table>
        <thead>
        <tr>
            <th>Date</th>
            <th>Product</th>
            <th class="text-right">Given</th>
            <th class="text-right">Return</th>
            <th class="text-right">Left</th>
        </tr>
        </thead>
        <tbody>
        <?php if(mysqli_num_rows($returnable_products) === 0){ ?>
            <tr>
                <td colspan="5" class="text-center muted">No returnable products found.</td>
            </tr>
        <?php } ?>
        <?php while($product = mysqli_fetch_assoc($returnable_products)){ ?>
            <?php
            $given_qty = (float)$product['given_qty'];
            $returned_qty = (float)$product['returned_qty'];
            $remaining_qty = $given_qty - $returned_qty;
            ?>
            <tr>
                <td><?= htmlspecialchars(app_datetime($product['invoice_date'])); ?></td>
                <td><?= htmlspecialchars($product['product_name'] ?? 'Product'); ?></td>
                <td class="text-right"><?= number_format($given_qty,0); ?></td>
                <td class="text-right"><?= number_format($returned_qty,0); ?></td>
                <td class="text-right"><?= number_format($remaining_qty,0); ?></td>
            </tr>
        <?php } ?>
        </tbody>
    </table>
<?php } ?>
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

<title>
Customer Ledger
</title>

<style>
/* Dark header bars and the Total Due row print exactly as on screen; without this, browsers drop
   background colours when printing and their white text comes out faded on white paper. */
*{-webkit-print-color-adjust:exact;print-color-adjust:exact}

@page{
    size:A4 portrait;
    margin:12mm;
}

*{ box-sizing:border-box; }

body{
    background:#f1f5f9;
    color:#172033;
    font-family:Arial, sans-serif;
    font-size:12px;
    line-height:1.4;
    margin:0;
}

.ledger-page{
    background:#fff;
    box-shadow:0 3px 14px rgba(15,23,42,.12);
    margin:18px auto;
    max-width:210mm;
    padding:12mm;
}

.text-center > h2{
    color:#102a43;
    font-size:23px;
    letter-spacing:.2px;
}

.text-center > h3{
    border-bottom:2px solid #1d4ed8;
    color:#1e3a5f;
    font-size:14px;
    letter-spacing:.08em;
    margin:14px auto 0;
    padding-bottom:7px;
    text-transform:uppercase;
    width:min(100% - 24mm, 186mm);
}

table{
    border-collapse:collapse;
    margin:0;
    width:100%;
}

table th,
table td{
    border:1px solid #cbd5e1;
    padding:7px 8px;
}

table th{
    background:#eaf1fb;
    color:#1e3a5f;
    font-weight:700;
}

h3{
    color:#1e3a5f;
    font-size:14px;
    margin:20px 0 8px;
}

.text-right{
    text-align:right;
}

.text-center{
    text-align:center;
}

.muted{
    color:#64748b;
}

.no-print{
    margin:14px auto 0;
    max-width:210mm;
    text-align:right;
}

.no-print button{
    background:#1d4ed8;
    border:0;
    border-radius:5px;
    color:#fff;
    cursor:pointer;
    font-size:13px;
    padding:8px 16px;
}

@media print{

    body{ background:#fff; }

    .no-print{
        display:none;
    }

    .ledger-page{
        box-shadow:none;
        margin:0;
        max-width:none;
        padding:0;
    }

    thead{ display:table-header-group; }
    tr{ break-inside:avoid; page-break-inside:avoid; }

}

</style>

</head>

<body>

<div class="no-print">

    <button onclick="window.print()">

        Print

    </button>

</div>

<div class="text-center">

    <h2>
        <?php echo htmlspecialchars($account_name); ?>
    </h2>

    <?php if(!empty($account['address']) && $account['address'] != 'None'){ ?>

    <div class="muted">
        <?php echo htmlspecialchars($account['address']); ?>
    </div>

    <?php } ?>

    <div class="muted">

        <?php if(!empty($account['phone'])){ ?>
            Phone: <?php echo htmlspecialchars($account['phone']); ?>
        <?php } ?>

        <?php if(!empty($account['email'])){ ?>
            <?= !empty($account['phone']) ? ' | ' : ''; ?>
            Email: <?php echo htmlspecialchars($account['email']); ?>
        <?php } ?>

    </div>

    <h3>
        <?= $products_print ? 'Purchased Products' : 'Customer Ledger Statement'; ?>
    </h3>

</div>

<main class="ledger-page">

<hr>

<table>

<tr>

<th width="20%">
Customer
</th>

<td>

<?php
echo htmlspecialchars(
    contact_name_with_code($customer['customer_name'], $customer['customer_code'] ?? '')
);
?>

</td>

<th width="15%">
Phone
</th>

<td>

<?php
echo htmlspecialchars(
    $customer['phone']
);
?>

</td>

</tr>

</table>

<?php if(!$products_print){ ?>
<br>

<table>

<tr>

<th>Total Sales</th>
<th>Total Paid</th>
<th>Current Due</th>

</tr>

<tr>

<td class="text-right">
<?php echo number_format($total_sales,2); ?>
</td>

<td class="text-right">
<?php echo number_format($total_paid,2); ?>
</td>

<td class="text-right">
<?php echo number_format($current_due_display,2); ?>
</td>

</tr>

</table>

<br>

<table>

<thead>

<tr>

<th>Date</th>
<th>Type</th>
<th>Reference</th>
<th>Debit</th>
<th>Credit</th>
<th>Balance</th>

</tr>

</thead>

<tbody>

<?php

$balance = 0;

if(empty($ledger)){
?>

<tr>

<td colspan="6" class="text-right">
No ledger entries found.
</td>

</tr>

<?php
}

foreach($ledger as $row){

    $balance += $row['debit'];
    $balance -= $row['credit'];

?>

<tr>

<td>
<?php echo ledger_print_when($row); ?>
</td>

<td>
<?php echo htmlspecialchars($row['type']); ?>
</td>

<td>
<?php echo htmlspecialchars($row['reference']); ?><?php if(!empty($row['bounce_note'])){ ?> <span style="color:#b91c1c;font-weight:bold">[<?= htmlspecialchars($row['bounce_note']); ?>]</span><?php } ?>
</td>

<td class="text-right">
<?php echo number_format($row['debit'],2); ?>
</td>

<td class="text-right">
<?php echo number_format($row['credit'],2); ?>
</td>

<td class="text-right">
<?php echo ledger_balance_display($balance); ?>
</td>

</tr>

<?php } ?>

</tbody>

</table>
<?php } ?>

<?php if($show_purchase_history){ ?>
<br>

<table>

<thead>

<tr>

<th>Date</th>
<th>Invoice</th>
<?php if($show_purchase_branch){ ?><th>Branch</th><?php } ?>
<th>Products <span class="muted" style="font-weight:normal">(Qty × Price = Total)</span></th>
<th class="text-right">Qty</th>
<th class="text-right">Total</th>

</tr>

</thead>

<tbody>

<?php if(empty($purchase_history)){ ?>

<tr>

<td colspan="<?= $show_purchase_branch ? 6 : 5; ?>" class="text-center muted">
No products purchased yet.
</td>

</tr>

<?php } ?>

<?php
// One row per invoice: each of its products on its own line inside the row.
$a4_invoices = [];
foreach($purchase_history as $line){
    $a4_key = (int)$line['invoice_id'];
    if(!isset($a4_invoices[$a4_key])) $a4_invoices[$a4_key] = ['head' => $line, 'lines' => [], 'qty' => 0.0, 'total' => 0.0];
    $a4_invoices[$a4_key]['lines'][] = $line;
    $a4_invoices[$a4_key]['qty'] += (float)$line['quantity'];
    $a4_invoices[$a4_key]['total'] += (float)$line['total_price'];
}
foreach($a4_invoices as $a4_invoice){ $head = $a4_invoice['head']; ?>

<tr>

<td><?= htmlspecialchars(app_date($head['invoice_date'])); ?></td>
<td><?= htmlspecialchars($head['invoice_no']); ?></td>
<?php if($show_purchase_branch){ ?><td><?= htmlspecialchars($head['branch_name']); ?></td><?php } ?>
<td>
<?php foreach($a4_invoice['lines'] as $line_index => $line){ ?>
<div style="display:flex;justify-content:space-between;gap:10px;<?= $line_index > 0 ? 'border-top:1px dashed #cbd5e1;margin-top:3px;padding-top:3px;' : ''; ?>">
<span><?= htmlspecialchars($line['product_label']); ?><?php if(trim((string)$line['sku']) !== ''){ ?> <span class="muted">[<?= htmlspecialchars($line['sku']); ?>]</span><?php } ?></span>
<span style="white-space:nowrap"><span class="muted"><?= number_format((float)$line['quantity'],0); ?> × <?= number_format((float)$line['unit_price'],2); ?> =</span> <?= number_format((float)$line['total_price'],2); ?></span>
</div>
<?php } ?>
</td>
<td class="text-right"><?= number_format($a4_invoice['qty'],0); ?></td>
<td class="text-right"><strong><?= number_format($a4_invoice['total'],2); ?></strong></td>

</tr>

<?php } ?>

<?php if(!empty($purchase_history)){ ?>

<tr>

<th colspan="<?= $show_purchase_branch ? 4 : 3; ?>" class="text-right">Total</th>
<th class="text-right"><?= number_format($purchase_total_qty,0); ?></th>
<th class="text-right"><?= number_format($purchase_total_amount,2); ?></th>

</tr>

<?php } ?>

</tbody>

</table>
<?php } ?>

<?php if($show_returnable_products){ ?>
<h3>
Returnable Products
</h3>

<table>

<thead>

<tr>

<th>Date</th>
<th>Product</th>
<th>Given</th>
<th>Returned</th>
<th>Remaining</th>

</tr>

</thead>

<tbody>

<?php if(mysqli_num_rows($returnable_products) === 0){ ?>

<tr>

<td colspan="5" class="text-center muted">
No returnable products found.
</td>

</tr>

<?php } ?>

<?php while($product = mysqli_fetch_assoc($returnable_products)){ ?>

<?php
$given_qty = (float)$product['given_qty'];
$returned_qty = (float)$product['returned_qty'];
$remaining_qty = $given_qty - $returned_qty;
?>

<tr>

<td><?= htmlspecialchars(app_datetime($product['invoice_date'])); ?></td>
<td><?= htmlspecialchars($product['product_name'] ?? 'Product'); ?></td>
<td class="text-right"><?= number_format($given_qty,0); ?></td>
<td class="text-right"><?= number_format($returned_qty,0); ?></td>
<td class="text-right"><?= number_format($remaining_qty,0); ?></td>

</tr>

<?php } ?>

</tbody>

</table>
<?php } ?>

</main>

</body>
</html>
