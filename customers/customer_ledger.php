<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/customer_helper.php';
require_once __DIR__ . '/../includes/ledger_document_helper.php';
// Inventory & Sales, Fashion retail and Restaurant & Cafe use the You2 Wallet customer module.
if(($wallet_customer_page = customer_wallet_module_page('customer_ledger.php')) !== ''){ require $wallet_customer_page; exit; }
require_once '../includes/invoice_posting_helper.php';
require_once '../includes/customer_opening_due_helper.php';
require_once '../includes/booking_invoice_helper.php';
require_once '../includes/project_package_helper.php';
// A travel agency keeps client accounts in its booking ledger.
if(project_package_company_type($conn, (int)($_SESSION['user_id'] ?? 0)) === 'Travel Agency'){ header('Location: ' . app_path('travel/client_ledger.php?client_id=' . (int)($_GET['id'] ?? 0))); exit; }
require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
// Opened without a customer (Quick Panel): pick one first.
if ((int)($_GET['id'] ?? 0) <= 0) { require_once __DIR__ . '/../includes/customer_ledger_picker.php'; customer_ledger_picker_page($conn); }

$user_id = $_SESSION['user_id'];
ensure_invoice_posting_columns($conn);
ensure_customer_opening_due_tables($conn);
ensure_booking_invoice_table($conn);
ensure_booking_invoice_type_table($conn, (int)$_SESSION['user_id']);
$invoice_types = booking_invoice_types($conn, (int)$_SESSION['user_id'], false);
$project_package_labels = project_package_labels($conn, (int)$user_id);
$is_housing_company = project_package_company_type($conn, (int)$user_id) === 'Housing';

$customer_id = isset($_GET['id'])
    ? (int)$_GET['id']
    : 0;

/* Customer */

$sql = "SELECT *
        FROM customers
        WHERE id=?
        AND user_id=?";

$stmt = mysqli_prepare(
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

$result =
    mysqli_stmt_get_result($stmt);

$customer =
    mysqli_fetch_assoc($result);

if(!$customer){

    die("Customer Not Found");

}

/* Invoices */

$ledger = [];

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

$sql = "SELECT

            invoice_date,
            invoice_no,
            total_amount,
            id

        FROM invoices

        WHERE customer_id=?
        AND user_id=?
        AND accounting_status='posted'";

$stmt = mysqli_prepare(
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

$result =
    mysqli_stmt_get_result($stmt);

while(
    $row =
    mysqli_fetch_assoc($result)
){

    $ledger[] = [

        'trx_date' =>
            $row['invoice_date'],

        'type' =>
            'Invoice',

        'reference' =>
            $row['invoice_no'],

        'invoice_no' =>
            $row['invoice_no'],

        'wallet_name' => '',

        'payment_type' => '',

        'note' => '',

        'project_details' => '',

        'booking_date' => $row['invoice_date'],

        'total_amount' => (float)$row['total_amount'],

        'sort_order' =>
            1,

        'reference_id' =>
            $row['id'],

        'debit' =>
            $row['total_amount'],

        'credit' =>
            0

    ];

}

/* Payments */

$sql = "SELECT

            payment_date,
            amount,
            note,
            id

        FROM customer_payments

        WHERE customer_id=?
        AND user_id=?";

$stmt = mysqli_prepare(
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

$result =
    mysqli_stmt_get_result($stmt);

while(
    $row =
    mysqli_fetch_assoc($result)
){

    $payment_invoice_no =
        ledger_invoice_no_from_payment_reference($row['note']);

    $ledger[] = [

        'trx_date' =>
            $row['payment_date'],

        'type' =>
            ((float)$row['amount'] < 0 && strpos((string)$row['note'], 'Advance Refund - ') === 0 ? 'Advance Refund' : 'Payment'),

        'reference' =>
            $row['note'],

        'invoice_no' =>
            $payment_invoice_no,

        'wallet_name' => '',

        'payment_type' => '',

        'note' => $row['note'],

        'project_details' => '',

        'booking_date' => $row['payment_date'],

        'total_amount' => 0,

        'sort_order' =>
            2,

        'reference_id' =>
            $row['id'],

        'debit' =>
            ((float)$row['amount'] < 0 && strpos((string)$row['note'], 'Advance Refund - ') === 0 ? -(float)$row['amount'] : 0),

        'credit' =>
            ((float)$row['amount'] < 0 && strpos((string)$row['note'], 'Advance Refund - ') === 0 ? 0 : $row['amount'])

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
            id"
        . ($ledger_has_cheques ? ",
            (SELECT CONCAT(cr.cheque_no, '|', COALESCE(cr.cheque_date, '')) FROM cheque_receipts cr WHERE cr.bounce_due_id=customer_opening_dues.id AND cr.user_id=customer_opening_dues.user_id ORDER BY cr.id DESC LIMIT 1) AS bounced_cheque" : '') . "
        FROM customer_opening_dues
        WHERE customer_id=?
        AND user_id=?";

$stmt = mysqli_prepare(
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

$result =
    mysqli_stmt_get_result($stmt);

while(
    $row =
    mysqli_fetch_assoc($result)
){

    $ledger[] = [

        'trx_date' =>
            $row['entry_date'],

        'type' =>
            ((float)$row['amount'] < 0 ? 'Previous Advance' : 'Previous Due'),

        'reference' =>
            $row['due_no'],

        'invoice_no' =>
            '',

        'wallet_name' => '',

        'payment_type' => '',

        'note' => (($bounce = ledger_bounced_cheque_note($row['bounced_cheque'] ?? '')) !== '' ? '[' . $bounce . ']' : ''),

        'project_details' => '',

        'booking_date' => $row['entry_date'],

        'total_amount' => (float)$row['amount'],

        'sort_order' =>
            0,

        'reference_id' =>
            $row['id'],

        'debit' =>
            max((float)$row['amount'], 0),

        'credit' =>
            max(-(float)$row['amount'], 0)

    ];

}

/* Confirmed Invoice Wallet Transactions */

$wallet_transaction_sql = "SELECT
        COALESCE(t.id, bi.id) AS ledger_reference_id,
        t.id AS transaction_id,
        t.txn_no,
        COALESCE(t.txn_date, bi.invoice_date) AS ledger_date,
        t.transaction_type,
        COALESCE(t.amount, bi.amount) AS ledger_amount,
        t.note,
        bi.invoice_no,
        bi.invoice_type,
        bi.notes AS invoice_note,
        bi.invoice_date,
        bi.file_no,
        bi.block_name,
        bi.road_no,
        bi.plot_no,
        bi.amount AS invoice_amount,
        COALESCE(NULLIF(bi.total_price, 0), pk.price, bi.amount) AS package_price,
        p.project_name,
        pk.package_name,
        w.wallet_name
    FROM booking_invoices bi
    LEFT JOIN transactions t
        ON t.reference_id=bi.id
        AND t.user_id=bi.user_id
        AND t.transaction_type IN ('invoice_income', 'invoice_expense')
    LEFT JOIN projects p
        ON p.id=bi.project_id
        AND p.user_id=bi.user_id
    LEFT JOIN packages pk
        ON pk.id=bi.package_id
        AND pk.user_id=bi.user_id
    LEFT JOIN wallets w
        ON w.id=COALESCE(t.wallet_id, bi.wallet_id)
        AND w.user_id=bi.user_id
    WHERE bi.customer_id=?
    AND bi.user_id=?
    AND bi.status='confirmed'
    ORDER BY COALESCE(t.txn_date, bi.invoice_date), COALESCE(t.id, bi.id)";

$wallet_transaction_stmt = mysqli_prepare($conn, $wallet_transaction_sql);
mysqli_stmt_bind_param($wallet_transaction_stmt, 'ii', $customer_id, $user_id);
mysqli_stmt_execute($wallet_transaction_stmt);
$wallet_transactions = mysqli_stmt_get_result($wallet_transaction_stmt);
$service_charge_rows = [];

while($wallet_transactions && $row = mysqli_fetch_assoc($wallet_transactions)){
    $invoice_type_key = normalize_booking_invoice_type($row['invoice_type'] ?? '', $invoice_types);
    if(booking_invoice_is_service_charge_type($invoice_type_key)){
        $row['invoice_type_key'] = $invoice_type_key;
        $service_charge_rows[] = $row;
        continue;
    }
    $transaction_type = trim((string)($row['transaction_type'] ?? ''));
    $is_refund = $transaction_type !== ''
        ? $transaction_type === 'invoice_expense'
        : booking_invoice_behavior($conn, $user_id, $invoice_type_key) === 'expense';

    $ledger[] = [
        'trx_date' => $row['ledger_date'],
        'type' => $is_refund ? 'Wallet Refund' : 'Wallet Received',
        'reference' => trim((string)$row['invoice_no']),
        'invoice_no' => trim((string)$row['invoice_no']),
        'wallet_name' => (string)($row['wallet_name'] ?? ''),
        'payment_type' => booking_invoice_type_label($row['invoice_type'] ?? '', $invoice_types),
        'invoice_type_key' => $invoice_type_key,
        'note' => trim((string)($row['invoice_note'] ?? '')) !== '' ? (string)$row['invoice_note'] : 'confirmed',
        'project_details' => trim(
            (string)($row['project_name'] ?? '') .
            (($row['project_name'] ?? '') !== '' && ($row['package_name'] ?? '') !== '' ? ' - ' : '') .
            (string)($row['package_name'] ?? '')
        ),
        'booking_date' => $row['invoice_date'],
        'file_no' => trim((string)($row['file_no'] ?? '')),
        'plot_details' => trim(implode(', ', array_filter([
            trim((string)($row['block_name'] ?? '')) !== '' ? 'Block: ' . trim((string)$row['block_name']) : '',
            trim((string)($row['road_no'] ?? '')) !== '' ? 'Road No: ' . trim((string)$row['road_no']) : '',
            trim((string)($row['plot_no'] ?? '')) !== '' ? 'Plot No: ' . trim((string)$row['plot_no']) : '',
        ]))),
        // Booking, One time payment, and custom income types establish a new
        // package/service total. Installment/refund types adjust an existing segment.
        'total_amount' => (!$is_refund && booking_invoice_establishes_total($conn, $user_id, $invoice_type_key)) ? (float)$row['package_price'] : 0,
        'sort_order' => $is_refund ? 3 : 2,
        'reference_id' => (int)$row['ledger_reference_id'],
        'debit' => $is_refund ? (float)$row['ledger_amount'] : 0,
        'credit' => $is_refund ? 0 : (float)$row['ledger_amount'],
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

/* Sort By Date For Running Balance */

usort(

    $ledger,

    function($a,$b){

        $date_compare =
            strtotime($a['trx_date']) -
            strtotime($b['trx_date']);

        if($date_compare != 0){

            return $date_compare;

        }

        if($a['sort_order'] != $b['sort_order']){

            return $a['sort_order'] - $b['sort_order'];

        }

        return $a['reference_id'] - $b['reference_id'];

    }

);

/* Summary */

$total_paid = 0;
$total_amount = 0;
$booking_summary_rows = [];

foreach($ledger as $entry){

    $total_paid +=
        ((float)$entry['credit'] - (float)$entry['debit']);

    $entry_total_amount = (float)($entry['total_amount'] ?? 0);
    $entry_project_details = trim((string)($entry['project_details'] ?? ''));
    $entry_booking_date = trim((string)($entry['booking_date'] ?? ''));

    if($entry_total_amount > 0){
        $total_amount += $entry_total_amount;

        $summary_key = trim((string)($entry['invoice_no'] ?? ''));

        if($summary_key === ''){
            $summary_key = $entry_project_details . '|' . $entry_booking_date . '|' . number_format($entry_total_amount, 2, '.', '');
        }

        if(!isset($booking_summary_rows[$summary_key])){
            $booking_summary_rows[$summary_key] = [
                'project_details' => $entry_project_details !== '' ? $entry_project_details : '-',
                'booking_date' => $entry_booking_date !== '' ? app_date($entry_booking_date) : '-',
                'total_amount' => $entry_total_amount,
            ];
        }
    }

}

$total_due = $total_amount - $total_paid;

if($total_due < 0 && abs($total_due) < 0.01){
    $total_due = 0;
}

$ledger_groups = [];

$package_label = $project_package_labels['package'] ?? 'Package';
$package_count_label = $package_label === 'Service' ? 'Total Service' : 'Total Package';
$package_details_label = $package_label === 'Service' ? 'Service Details' : 'Package Details';

// Map each purchased package/service to its originating purchase segment
// so later Installment/Cancel transactions update that same segment.
$package_origin_groups = [];
foreach($ledger as $origin_row){
    $origin_details = trim((string)($origin_row['project_details'] ?? ''));
    $origin_no = trim((string)($origin_row['invoice_no'] ?? ''));
    $origin_type = normalize_booking_invoice_type($origin_row['invoice_type_key'] ?? '', $invoice_types);
    if($origin_details !== '' && $origin_no !== '' && booking_invoice_establishes_total($conn, $user_id, $origin_type)){
        $package_origin_groups[$origin_details] = 'invoice-' . md5($origin_no);
    }
}

// Service Charge is paid alongside a package, but it must not change that
// package's paid amount or due balance. Keep it in its own per-package table.
$service_charge_groups = [];
foreach($service_charge_rows as $service_row){
    $details = trim((string)($service_row['project_name'] ?? ''));
    $package_name = trim((string)($service_row['package_name'] ?? ''));
    if($details !== '' && $package_name !== '') $details .= ' - ';
    $details .= $package_name;
    $file_no = trim((string)($service_row['file_no'] ?? ''));
    $group_key = ($is_housing_company && $file_no !== '')
        ? 'file-' . md5($file_no)
        : ($details !== '' && isset($package_origin_groups[$details])
            ? $package_origin_groups[$details]
            : 'service-' . md5($details . '|' . $file_no));
    if(!isset($service_charge_groups[$group_key])){
        $service_charge_groups[$group_key] = ['rows' => [], 'total_paid' => 0];
    }
    $amount = (float)($service_row['ledger_amount'] ?? $service_row['invoice_amount'] ?? 0);
    $service_charge_groups[$group_key]['rows'][] = [
        'date' => $service_row['ledger_date'] ?? $service_row['invoice_date'],
        'payment_type' => booking_invoice_type_label($service_row['invoice_type'] ?? 'fixed', $invoice_types),
        'note' => trim((string)($service_row['invoice_note'] ?? '')) ?: 'confirmed',
        'wallet_name' => (string)($service_row['wallet_name'] ?? ''),
        'amount' => $amount,
    ];
    $service_charge_groups[$group_key]['total_paid'] += $amount;
}

foreach($ledger as $row){
    $row_project_details = trim((string)($row['project_details'] ?? ''));
    $row_booking_date = trim((string)($row['booking_date'] ?? ''));
    $row_invoice_no = trim((string)($row['invoice_no'] ?? ''));
    $row_file_no = trim((string)($row['file_no'] ?? ''));
    $row_type_key = normalize_booking_invoice_type($row['invoice_type_key'] ?? '', $invoice_types);
    $is_package_adjustment = booking_invoice_is_adjustment_type($conn, $user_id, $row_type_key);
    // Housing payments are one allocation per File No.; Booking, Installment
    // and Cancel/Return entries for that file must stay in one ledger group.
    $group_key = ($is_housing_company && $row_file_no !== '')
        ? 'file-' . md5($row_file_no)
        : (( !$is_package_adjustment && $row_invoice_no !== '')
            ? 'invoice-' . md5($row_invoice_no)
            : '');

    if($group_key === '' && $row_project_details !== ''){
        $group_key = $is_package_adjustment && isset($package_origin_groups[$row_project_details])
            ? $package_origin_groups[$row_project_details]
            : 'project-package-' . md5($row_project_details);
    }

    if($group_key === ''){
        $group_key = 'entry-' . ($row['type'] ?? 'ledger') . '-' . ($row['reference_id'] ?? count($ledger_groups));
    }

    if(!isset($ledger_groups[$group_key])){
        $ledger_groups[$group_key] = [
            'project_details' => trim((string)($row['project_details'] ?? '')) !== ''
                ? trim((string)$row['project_details'])
                : '-',
            'booking_date' => trim((string)($row['booking_date'] ?? '')) !== ''
                ? app_date($row['booking_date'])
                : '-',
            'file_no' => trim((string)($row['file_no'] ?? '')),
            'plot_details' => trim((string)($row['plot_details'] ?? '')),
            'booking_dates' => [],
            'total_amount' => 0,
            'total_paid' => 0,
            'total_due' => 0,
            'latest_time' => strtotime($row['trx_date']) ?: 0,
            'rows' => [],
        ];
    }

    $row_total_amount = (float)($row['total_amount'] ?? 0);

    if($row_total_amount > 0){
        $ledger_groups[$group_key]['total_amount'] += $row_total_amount;
    }

    if(
        $ledger_groups[$group_key]['project_details'] === '-' &&
        trim((string)($row['project_details'] ?? '')) !== ''
    ){
        $ledger_groups[$group_key]['project_details'] = trim((string)$row['project_details']);
    }

    if(
        $ledger_groups[$group_key]['booking_date'] === '-' &&
        $row_booking_date !== ''
    ){
        $ledger_groups[$group_key]['booking_date'] = app_date($row_booking_date);
    }

    if(
        trim((string)($ledger_groups[$group_key]['file_no'] ?? '')) === '' &&
        trim((string)($row['file_no'] ?? '')) !== ''
    ){
        $ledger_groups[$group_key]['file_no'] = trim((string)$row['file_no']);
    }

    if(
        trim((string)($ledger_groups[$group_key]['plot_details'] ?? '')) === '' &&
        trim((string)($row['plot_details'] ?? '')) !== ''
    ){
        $ledger_groups[$group_key]['plot_details'] = trim((string)$row['plot_details']);
    }

    if($row_booking_date !== ''){
        $ledger_groups[$group_key]['booking_dates'][$row_booking_date] = app_date($row_booking_date);
    }

    $ledger_groups[$group_key]['total_paid'] += ((float)$row['credit'] - (float)$row['debit']);
    $ledger_groups[$group_key]['latest_time'] = max(
        (int)$ledger_groups[$group_key]['latest_time'],
        strtotime($row['trx_date']) ?: 0
    );

    $ledger_groups[$group_key]['rows'][] = $row;
}

foreach($ledger_groups as &$group){
    $group_running_paid = 0;
    $group_rows = [];

    if(!empty($group['booking_dates'])){
        $group['booking_date'] = implode(', ', array_values($group['booking_dates']));
    }

    foreach($group['rows'] as $row){
        $group_running_paid += ((float)$row['credit'] - (float)$row['debit']);
        $row['due'] = max(0, (float)$group['total_amount'] - $group_running_paid);
        $group_rows[] = $row;
    }

    // Keep the first transaction (usually Booking) at the top, then show
    // each later payment/return below it in chronological order.
    $group['rows'] = $group_rows;
    $group['total_due'] = max(0, (float)$group['total_amount'] - (float)$group['total_paid']);
}

unset($group);

foreach($ledger_groups as $group_key => $group){
    if(
        trim((string)($group['project_details'] ?? '')) !== '-' &&
        (float)($group['total_amount'] ?? 0) <= 0
    ){
        unset($ledger_groups[$group_key]);
    }
}

uasort($ledger_groups, function($a, $b){
    return ((int)$b['latest_time']) <=> ((int)$a['latest_time']);
});

$total_amount = 0;
$total_paid = 0;

foreach($ledger_groups as $group){
    $total_amount += (float)($group['total_amount'] ?? 0);
    $total_paid += (float)($group['total_paid'] ?? 0);
}

$total_due = $total_amount - $total_paid;
if($total_due < 0 && abs($total_due) < 0.01){
    $total_due = 0;
}

$purchased_package_count = 0;
foreach($ledger_groups as $group){
    if((float)($group['total_amount'] ?? 0) > 0){
        $purchased_package_count++;
    }
}

$show_grand_summary = $purchased_package_count > 1;

?>

<section class="content-header">

<div class="container-fluid">

<div class="row">

    <div class="col-sm-6">

        <h1>
            Customer Ledger
        </h1>

    </div>

    <div class="col-sm-6 text-right">

        <a
            href="print_ledger.php?id=<?php echo $customer_id; ?>"
            target="_blank"
            class="btn btn-primary">

            <i class="fas fa-print"></i>

            Print Ledger

        </a>

    </div>

</div>

</div>

</section>

<section class="content">

<div class="container-fluid">

<div class="card">

<div class="card-body">

<div class="row">

<div class="<?php echo $show_grand_summary ? 'col-md-4' : 'col-md-12'; ?>">

<table class="table table-bordered">

<tr>
<th>Customer ID</th>
<td><?php echo htmlspecialchars((string)($customer['customer_code'] ?? '') !== '' ? (string)$customer['customer_code'] : (string)$customer['id']); ?></td>
</tr>

<tr>
<th>Customer Name</th>
<td><?php echo htmlspecialchars($customer['customer_name']); ?></td>
</tr>

<tr>
<th>Phone</th>
<td><?php echo htmlspecialchars($customer['phone']); ?></td>
</tr>

<?php if(!empty($customer['address'])){ ?>

<tr>
<th>Address</th>
<td><?php echo htmlspecialchars($customer['address']); ?></td>
</tr>

<?php } ?>

</table>

</div>

<?php if($show_grand_summary){ ?>

<div class="col-md-8">

<table class="table table-bordered">

<tr>
<th><?php echo htmlspecialchars($package_count_label); ?></th>
<td><?php echo (int)$purchased_package_count; ?></td>
</tr>

<tr>
<th>Grand Total Amount</th>
<td><?php echo number_format($total_amount, 2); ?></td>
</tr>

<tr>
<th>Grand Total Paid</th>
<td><?php echo number_format($total_paid, 2); ?></td>
</tr>

<tr>
<th>Grand Total Due</th>
<td><?php echo number_format($total_due, 2); ?></td>
</tr>

</table>

</div>

<?php } ?>

</div>

<?php if(empty($ledger_groups)){ ?>

<table
data-desktop-table="true"
class="table table-bordered table-striped">

<thead>

<tr>

<th>Date</th>
<th>Payment Type</th>
<th>Note</th>
<th>Payment By</th>
<th>Paid</th>
<th>Due</th>

</tr>

</thead>

<tbody>

<tr>

<td colspan="6" class="text-center text-muted">
No ledger entries found.
</td>

</tr>

</tbody>

</table>

<?php } ?>

<?php foreach($ledger_groups as $group_key => $group){ ?>

<hr>

<table class="table table-bordered">

<?php if($is_housing_company && trim((string)($group['file_no'] ?? '')) !== ''){ ?>
<tr>
<th>File No.</th>
<td><?php echo htmlspecialchars((string)$group['file_no']); ?></td>
</tr>
<?php } ?>

<tr>
<th><?php echo htmlspecialchars($package_details_label); ?></th>
<td><?php echo htmlspecialchars($group['project_details']); ?></td>
</tr>

<?php if($is_housing_company && trim((string)($group['plot_details'] ?? '')) !== ''){ ?>
<tr>
<th>Plot Details</th>
<td><?php echo htmlspecialchars((string)$group['plot_details']); ?></td>
</tr>
<?php } ?>

<tr>
<th>Booking Date</th>
<td><?php echo htmlspecialchars($group['booking_date']); ?></td>
</tr>

<tr>
<th>Total Amount</th>
<td><?php echo number_format((float)$group['total_amount'], 2); ?></td>
</tr>

<tr>
<th>Total Paid</th>
<td><?php echo number_format((float)$group['total_paid'], 2); ?></td>
</tr>

<tr>
<th>Total Due</th>
<td><?php echo number_format((float)$group['total_due'], 2); ?></td>
</tr>

</table>

<table
data-desktop-table="true"
class="table table-bordered table-striped">

<thead>

<tr>

<th>Date</th>
<th>Payment Type</th>
<th>Note</th>
<th>Payment By</th>
<th>Paid</th>
<th>Due</th>

</tr>

</thead>

<tbody>

<?php foreach($group['rows'] as $row){
    $row_amount = (float)$row['credit'] - (float)$row['debit'];
?>

<tr>

<td><?php echo htmlspecialchars(app_date($row['trx_date'])); ?></td>
<td><?php echo htmlspecialchars(($row['payment_type'] ?? '') !== '' ? $row['payment_type'] : '-'); ?></td>
<td><?php echo htmlspecialchars(trim((string)($row['note'] ?? '')) !== '' ? $row['note'] : '-'); ?></td>
<td><?php echo htmlspecialchars(($row['wallet_name'] ?? '') !== '' ? $row['wallet_name'] : '-'); ?></td>
<td>
<?php
echo $row_amount < 0
    ? '-' . number_format(abs($row_amount), 2)
    : number_format($row_amount, 2);
?>
</td>
<td><?php echo number_format((float)($row['due'] ?? 0), 2); ?></td>

</tr>

<?php } ?>

</tbody>

<tfoot>

<tr>
<th colspan="4" class="text-right">Total</th>
<th><?php echo number_format((float)$group['total_paid'], 2); ?></th>
<th><?php echo number_format((float)$group['total_due'], 2); ?></th>
</tr>

</tfoot>

</table>

<?php if(!empty($service_charge_groups[$group_key]['rows'])){ $service_group = $service_charge_groups[$group_key]; ?>
<h5 class="mt-3">Service Charge</h5>
<table data-desktop-table="true" class="table table-bordered table-striped">
<thead><tr><th>Date</th><th>Payment Type</th><th>Note</th><th>Payment By</th><th>Paid Amount</th></tr></thead>
<tbody><?php foreach($service_group['rows'] as $service_row){ ?><tr>
<td><?= htmlspecialchars(app_date($service_row['date'])); ?></td>
<td><?= htmlspecialchars($service_row['payment_type']); ?></td>
<td><?= htmlspecialchars($service_row['note']); ?></td>
<td><?= htmlspecialchars($service_row['wallet_name'] ?: '-'); ?></td>
<td><?= number_format((float)$service_row['amount'], 2); ?></td>
</tr><?php } ?></tbody>
<tfoot><tr><th colspan="4" class="text-right">Total</th><th><?= number_format((float)$service_group['total_paid'], 2); ?></th></tr></tfoot>
</table>
<?php } ?>

<?php } ?>

</div>

</div>

<?php // Documents (up to 3 files) when Super Admin has turned Ledger Documents on for the company. ?>
<?= ledger_documents_card_html($conn, 'customer', (int)$customer_id, app_path('customers/ledger_document.php')); ?>

</section>

<?php
require_once '../includes/footer.php';
?>
