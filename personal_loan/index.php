<?php
// Admin → Personal Loan: on the left a loan given to or taken from a person, on the right a loan
// paid back (Received Back / Paid Back); one history below. A record book only: nothing goes to
// wallets, transactions or the accounts. includes/personal_loan_helper.php
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/personal_loan_helper.php';

personal_loan_require_access($conn);
personal_loan_tables($conn);

$user_id = (int)$_SESSION['user_id'];
if (empty($_SESSION['personal_loan_csrf'])) $_SESSION['personal_loan_csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['personal_loan_csrf'];
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$valid_date = static fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) && strtotime((string)$v) !== false;
$kinds = PERSONAL_LOAN_TYPES;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $csrf_ok = hash_equals($csrf, (string)($_POST['csrf'] ?? ''));

    // New person (from the popup, without reloading the page).
    if ($action === 'add_person') {
        header('Content-Type: application/json');
        $name = trim((string)($_POST['name'] ?? ''));
        $relation = trim((string)($_POST['relation'] ?? ''));
        $phone = trim((string)($_POST['phone'] ?? ''));
        $address = trim((string)($_POST['address'] ?? ''));
        if (!$csrf_ok) { echo json_encode(['ok' => false, 'error' => 'The page expired. Please reload it.']); exit; }
        if ($name === '') { echo json_encode(['ok' => false, 'error' => 'Name is required.']); exit; }
        $name = mb_substr($name, 0, 150);
        $relation = mb_substr($relation, 0, 100);
        $phone = mb_substr($phone, 0, 40);
        $address = mb_substr($address, 0, 255);
        $stmt = mysqli_prepare($conn, 'INSERT INTO personal_loan_persons (user_id,name,relation,phone,address) VALUES (?,?,?,?,?)');
        mysqli_stmt_bind_param($stmt, 'issss', $user_id, $name, $relation, $phone, $address);
        if (!mysqli_stmt_execute($stmt)) { echo json_encode(['ok' => false, 'error' => 'Could not save. Try again.']); exit; }
        $person = ['name' => $name, 'relation' => $relation, 'phone' => $phone];
        echo json_encode(['ok' => true, 'id' => (int)mysqli_insert_id($conn), 'text' => personal_loan_person_text($person), 'name' => $name, 'relation' => $relation, 'phone' => $phone]);
        exit;
    }

    if (!$csrf_ok) { header('Location: index.php?error=' . urlencode('The page expired. Please try again.')); exit; }

    // Loan (Give / Take, with its return date) or Return (Received Back / Paid Back).
    if ($action === 'save_loan') {
        $person_id = (int)($_POST['person_id'] ?? 0);
        $type = (string)($_POST['loan_type'] ?? '');
        $amount = round((float)($_POST['amount'] ?? 0), 2);
        $loan_date = (string)($_POST['loan_date'] ?? '');
        $is_return = personal_loan_is_return($type);
        $return_date = $is_return ? '' : (string)($_POST['return_date'] ?? '');
        $note = trim((string)($_POST['note'] ?? ''));
        $persons = personal_loan_persons($conn, $user_id);
        $error = '';
        if (!isset($persons[$person_id])) $error = 'Select a person.';
        elseif (!in_array($type, $kinds, true)) $error = 'Select the type.';
        elseif ($amount <= 0) $error = 'Enter the amount.';
        elseif (!$valid_date($loan_date)) $error = 'Select the date.';
        elseif (!$is_return && !$valid_date($return_date)) $error = 'Select the return date.';
        elseif (!$is_return && $return_date < $loan_date) $error = 'The return date cannot be before the date.';
        if ($error !== '') { header('Location: index.php?error=' . urlencode($error)); exit; }
        $return_date = $return_date !== '' ? $return_date : null;
        $voucher_no = personal_loan_next_voucher($conn, $user_id, $type);
        $created_by = (int)($_SESSION['login_user_id'] ?? $user_id);
        $stmt = mysqli_prepare($conn, 'INSERT INTO personal_loans (user_id,person_id,loan_type,voucher_no,amount,loan_date,return_date,note,created_by) VALUES (?,?,?,?,?,?,?,?,?)');
        mysqli_stmt_bind_param($stmt, 'iissdsssi', $user_id, $person_id, $type, $voucher_no, $amount, $loan_date, $return_date, $note, $created_by);
        mysqli_stmt_execute($stmt);
        header('Location: index.php?saved=' . (int)mysqli_insert_id($conn));
        exit;
    }

    if ($action === 'delete_loan') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = mysqli_prepare($conn, 'DELETE FROM personal_loans WHERE id=? AND user_id=?');
        mysqli_stmt_bind_param($stmt, 'ii', $id, $user_id);
        mysqli_stmt_execute($stmt);
        header('Location: index.php?deleted=1');
        exit;
    }
    header('Location: index.php');
    exit;
}

$filters = personal_loan_filters($_GET);
$persons = personal_loan_persons($conn, $user_id);
$person_totals = personal_loan_person_totals($conn, $user_id);
$rows = personal_loan_rows($conn, $user_id, $filters, $kinds);
$sums = array_fill_keys($kinds, 0.0);
foreach ($rows as $row) $sums[$row['loan_type']] = ($sums[$row['loan_type']] ?? 0) + (float)$row['amount'];
$filter_query = http_build_query(array_filter($filters, static fn($v) => $v !== '' && $v !== 0));

$saved = null;
if (!empty($_GET['saved'])) {
    foreach (personal_loan_rows($conn, $user_id, personal_loan_filters([]), $kinds) as $row) if ((int)$row['id'] === (int)$_GET['saved']) { $saved = $row; break; }
}

// The person options (both forms use the same list).
$person_options = static function () use ($persons, $person_totals, $h) {
    $html = '<option value="">Select person</option>';
    foreach ($persons as $person) {
        $t = $person_totals[(int)$person['id']] ?? personal_loan_empty_totals();
        $html .= '<option value="' . (int)$person['id'] . '" data-name="' . $h($person['name']) . '" data-relation="' . $h($person['relation']) . '" data-phone="' . $h($person['phone'])
            . '" data-given="' . ($t['given'] + 0) . '" data-taken="' . ($t['taken'] + 0) . '" data-received="' . ($t['received'] + 0) . '" data-paid="' . ($t['paid'] + 0) . '" data-balance="' . ($t['balance'] + 0) . '">'
            . $h(personal_loan_person_text($person)) . '</option>';
    }
    return $html;
};
// New Person → "Add from customer/vendor": the company's customers and vendors in one list (a
// Partner Shop marked); picking one fills the name, relation (Customer / Vendor / Partner), phone
// and address.
$vendor_word = function_exists('supplier_display_text') ? supplier_display_text('Supplier') : 'Supplier';
$contacts = [];
$partner_customers = $partner_vendors = [];
$partner_table = mysqli_query($conn, "SHOW TABLES LIKE 'partner_shops'");
if ($partner_table && mysqli_num_rows($partner_table) > 0) {
    $partner_rows = mysqli_query($conn, "SELECT customer_id, supplier_id FROM partner_shops WHERE user_id={$user_id} AND status='active'");
    while ($partner_rows && ($partner_row = mysqli_fetch_assoc($partner_rows))) {
        if ((int)$partner_row['customer_id'] > 0) $partner_customers[(int)$partner_row['customer_id']] = true;
        if ((int)$partner_row['supplier_id'] > 0) $partner_vendors[(int)$partner_row['supplier_id']] = true;
    }
}
$contact_rows = mysqli_query($conn, "SELECT id, customer_name AS name, phone, address FROM customers WHERE user_id={$user_id} AND COALESCE(status,'active')='active' ORDER BY customer_name ASC LIMIT 3000");
while ($contact_rows && ($c = mysqli_fetch_assoc($contact_rows))) $contacts['customer'][] = $c + ['partner' => isset($partner_customers[(int)$c['id']])];
$contact_rows = mysqli_query($conn, "SELECT id, supplier_name AS name, phone, address FROM suppliers WHERE user_id={$user_id} AND COALESCE(status,'active')='active' ORDER BY supplier_name ASC LIMIT 3000");
while ($contact_rows && ($c = mysqli_fetch_assoc($contact_rows))) $contacts['vendor'][] = $c + ['partner' => isset($partner_vendors[(int)$c['id']])];
$type_badge = ['give' => 'pl-b-give', 'take' => 'pl-b-take', 'return_in' => 'pl-b-rin', 'return_out' => 'pl-b-rout'];

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<style>
.pl-form .form-group{margin-bottom:.6rem}.pl-form label{margin-bottom:.15rem;font-size:.88rem}
.pl-form-card{border-top:3px solid #dc3545}.pl-form-card.pl-ret{border-top-color:#28a745}
.pl-form-card .card-header{padding:.55rem 1rem}.pl-form-card .card-title{font-size:1.05rem;font-weight:600}
.pl-person-sum{font-size:.84rem}
.pl-opt-meta{color:#6c757d;font-size:.82em;margin-left:6px}
#pl-list td,#pl-list th{vertical-align:middle}
.pl-b{display:inline-block;font-size:11px;font-weight:700;padding:2px 7px;border-radius:4px;white-space:nowrap}
.pl-b-give{background:#dc3545;color:#fff}.pl-b-take{background:#28a745;color:#fff}
.pl-b-rin{background:#e7f6ec;color:#1e7e34;border:1px solid #28a745}.pl-b-rout{background:#fdecec;color:#c62828;border:1px solid #dc3545}
.pl-sep{color:#adb5bd;margin:0 .45rem}
/* Person filter (select2): the same small size as the other filter boxes. */
.pl-filter .select2-container--bootstrap4 .select2-selection--single{height:calc(1.5em + .5rem + 2px)!important;min-height:0!important;padding:.25rem .5rem;font-size:.875rem}
.pl-filter .select2-container--bootstrap4 .select2-selection--single .select2-selection__rendered{line-height:1.5!important;padding-left:0}
.pl-filter .select2-container--bootstrap4 .select2-selection--single .select2-selection__arrow{height:100%!important;top:0}
/* Print Voucher on the green message: always readable (the alert would make it white on white). */
.alert .pl-voucher-btn,.alert .pl-voucher-btn:hover{background:#fff!important;color:#1e7e34!important;border:1px solid #fff;font-weight:600;text-decoration:none!important}.alert .pl-voucher-btn:hover{background:#f1f8f3!important}
</style>
<section class="content"><div class="container-fluid">

<?php if (!empty($_GET['error'])) { ?><div class="alert alert-danger pl-flash"><?= $h($_GET['error']); ?></div><?php } ?>
<?php if ($saved) { ?><div class="alert alert-success pl-flash d-flex align-items-center flex-wrap">
    <span><i class="fas fa-check-circle mr-1"></i><?= $h(personal_loan_type_label($saved['loan_type'])); ?> saved: <?= $h($saved['name']); ?>, BDT <?= $h(personal_loan_money($saved['amount'])); ?> (<?= $h($saved['voucher_no']); ?>).</span>
    <a href="voucher.php?id=<?= (int)$saved['id']; ?>" target="_blank" class="btn btn-sm ml-auto pl-voucher-btn"><i class="fas fa-print mr-1"></i>Print Voucher</a>
</div><?php } ?>
<?php if (!empty($_GET['deleted'])) { ?><div class="alert alert-success pl-flash">Entry deleted.</div><?php } ?>

<div class="d-flex align-items-center mb-2">
    <h4 class="mb-0"><i class="fas fa-hand-holding-usd mr-2"></i>Personal Loan</h4>
</div>

<div class="row">
    <?php // Left: a loan given or taken. ?>
    <div class="col-xl-6 d-flex">
        <div class="card pl-form-card flex-fill">
            <div class="card-header"><h3 class="card-title"><i class="fas fa-hand-holding-usd text-danger mr-2"></i>Loan <small class="text-muted">(Give / Take)</small></h3></div>
            <div class="card-body pl-form">
                <form method="post" id="pl-form" autocomplete="off">
                    <input type="hidden" name="csrf" value="<?= $h($csrf); ?>">
                    <input type="hidden" name="action" value="save_loan">
                    <div class="row">
                        <div class="col-md-8 form-group">
                            <label>Person <span class="text-danger">*</span></label>
                            <div class="d-flex">
                                <div class="flex-grow-1" style="min-width:0"><select name="person_id" id="pl-person" class="form-control pl-person-select" required><?= $person_options(); ?></select></div>
                                <button type="button" class="btn btn-outline-primary ml-1 text-nowrap" data-toggle="modal" data-target="#pl-person-modal" title="Add a new person"><i class="fas fa-user-plus"></i> New</button>
                            </div>
                            <div class="pl-person-sum mt-1" id="pl-person-sum" style="display:none"></div>
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Loan <span class="text-danger">*</span></label>
                            <select name="loan_type" class="form-control" required><option value="give">Give</option><option value="take">Take</option></select>
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Amount <span class="text-danger">*</span></label>
                            <input type="number" name="amount" class="form-control" min="0.01" step="0.01" placeholder="0.00" required>
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Date <span class="text-danger">*</span></label>
                            <input type="date" name="loan_date" id="pl-date" class="form-control" value="<?= date('Y-m-d'); ?>" required>
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Return Date <span class="text-danger">*</span></label>
                            <input type="date" name="return_date" id="pl-return" class="form-control" min="<?= date('Y-m-d'); ?>" required>
                        </div>
                        <div class="col-md-8 form-group mb-md-0">
                            <label>Note</label>
                            <input type="text" name="note" class="form-control" maxlength="500" placeholder="Optional">
                        </div>
                        <div class="col-md-4 form-group mb-0 d-flex align-items-end">
                            <button type="submit" class="btn btn-danger btn-block"><i class="fas fa-save mr-1"></i>Save Loan</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php // Right: a loan paid back. ?>
    <div class="col-xl-6 d-flex">
        <div class="card pl-form-card pl-ret flex-fill">
            <div class="card-header"><h3 class="card-title"><i class="fas fa-undo-alt text-success mr-2"></i>Return <small class="text-muted">(Received Back / Paid Back)</small></h3></div>
            <div class="card-body pl-form">
                <form method="post" id="pr-form" autocomplete="off">
                    <input type="hidden" name="csrf" value="<?= $h($csrf); ?>">
                    <input type="hidden" name="action" value="save_loan">
                    <div class="row">
                        <div class="col-md-8 form-group">
                            <label>Person <span class="text-danger">*</span></label>
                            <select name="person_id" id="pr-person" class="form-control pl-person-select" required><?= $person_options(); ?></select>
                            <div class="pl-person-sum mt-1" id="pr-person-sum" style="display:none"></div>
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Return <span class="text-danger">*</span></label>
                            <select name="loan_type" id="pr-type" class="form-control" required><option value="return_in">Received Back</option><option value="return_out">Paid Back</option></select>
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Amount <span class="text-danger">*</span></label>
                            <input type="number" name="amount" id="pr-amount" class="form-control" min="0.01" step="0.01" placeholder="0.00" required>
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Date <span class="text-danger">*</span></label>
                            <input type="date" name="loan_date" class="form-control" value="<?= date('Y-m-d'); ?>" required>
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Note</label>
                            <input type="text" name="note" class="form-control" maxlength="500" placeholder="Optional">
                        </div>
                        <div class="col-md-4 offset-md-8 form-group mb-0">
                            <button type="submit" class="btn btn-success btn-block"><i class="fas fa-save mr-1"></i>Save Return</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-history mr-2"></i>History
        <span class="pl-sep">||</span>Given: <strong class="text-danger" id="pl-sum-give"><?= $h(personal_loan_money($sums['give'])); ?></strong>
        <span class="pl-sep">||</span>Taken: <strong class="text-success" id="pl-sum-take"><?= $h(personal_loan_money($sums['take'])); ?></strong>
        <span class="pl-sep">||</span>Received Back: <strong class="text-success" id="pl-sum-return_in"><?= $h(personal_loan_money($sums['return_in'])); ?></strong>
        <span class="pl-sep">||</span>Paid Back: <strong class="text-danger" id="pl-sum-return_out"><?= $h(personal_loan_money($sums['return_out'])); ?></strong></h3>
        <div class="card-tools"><a href="ledger.php" class="btn btn-success btn-sm"><i class="fas fa-book mr-1"></i>Ledger</a> <a href="print_list.php<?= $filter_query !== '' ? '?' . $h($filter_query) : ''; ?>" target="_blank" class="btn btn-secondary btn-sm"><i class="fas fa-print mr-1"></i>Print List</a></div></div>
    <div class="card-body">
        <form method="get" class="form-row align-items-end mb-2 pl-filter">
            <div class="col-md-2 col-6 mb-2"><label class="small mb-0">Type</label>
                <select name="type" class="form-control form-control-sm">
                    <option value="">All</option>
                    <?php foreach ($kinds as $kind) { ?><option value="<?= $kind; ?>" <?= $filters['type'] === $kind ? 'selected' : ''; ?>><?= $h(personal_loan_type_label($kind)); ?></option><?php } ?>
                </select></div>
            <div class="col-md-3 col-6 mb-2"><label class="small mb-0">Person</label>
                <select name="person" class="form-control form-control-sm" id="pl-filter-person">
                    <option value="">All persons</option>
                    <?php foreach ($persons as $person) { ?><option value="<?= (int)$person['id']; ?>" <?= $filters['person'] === (int)$person['id'] ? 'selected' : ''; ?>><?= $h(personal_loan_person_text($person)); ?></option><?php } ?>
                </select></div>
            <div class="col-md-2 col-6 mb-2"><label class="small mb-0">From</label><input type="date" name="from" value="<?= $h($filters['from']); ?>" class="form-control form-control-sm"></div>
            <div class="col-md-2 col-6 mb-2"><label class="small mb-0">To</label><input type="date" name="to" value="<?= $h($filters['to']); ?>" class="form-control form-control-sm"></div>
            <div class="col mb-2"><label class="small mb-0">Search</label><input type="search" name="q" id="pl-search" value="<?= $h($filters['q']); ?>" class="form-control form-control-sm" placeholder="Name, phone, voucher, note"></div>
            <div class="col-auto mb-2"><a href="index.php" class="btn btn-light btn-sm" title="Reset filters"><i class="fas fa-undo"></i></a></div>
        </form>

        <div class="table-responsive">
            <table class="table table-bordered table-striped table-sm" id="pl-list" data-table-tools="#pl-search">
                <thead class="thead-light"><tr>
                    <th style="width:60px">SL No.</th><th>Date</th><th>Voucher No</th><th>Person</th><th>Type</th><th class="text-right">Amount</th><th>Return Date</th><th>Note</th><th style="width:95px">Action</th>
                </tr></thead>
                <tbody>
                <?php $sl = 0; $today = date('Y-m-d'); foreach ($rows as $row) { $sl++; $type = (string)$row['loan_type']; $ret = personal_loan_is_return($type); $overdue = !$ret && !empty($row['return_date']) && $row['return_date'] < $today; ?>
                    <tr class="pl-row" data-type="<?= $h($type); ?>" data-amount="<?= (float)$row['amount']; ?>">
                        <td><?= $sl; ?></td>
                        <td class="text-nowrap"><?= $h(app_date($row['loan_date'])); ?></td>
                        <td class="text-nowrap"><?= $h($row['voucher_no']); ?></td>
                        <td><a href="ledger.php?person=<?= (int)$row['person_id']; ?>" title="Ledger"><strong><?= $h($row['name'] ?? '-'); ?></strong></a><?php if (trim((string)$row['relation']) !== '') { ?> <span class="text-muted">(<?= $h($row['relation']); ?>)</span><?php } ?><?php if (trim((string)$row['phone']) !== '') { ?><br><small class="text-muted">Phone: <?= $h($row['phone']); ?></small><?php } ?></td>
                        <td><span class="pl-b <?= $type_badge[$type] ?? 'pl-b-give'; ?>"><?= $h(personal_loan_type_label($type)); ?></span></td>
                        <td class="text-right text-nowrap font-weight-bold <?= personal_loan_sign($type) > 0 ? 'text-danger' : 'text-success'; ?>"><?= $h(personal_loan_money($row['amount'])); ?></td>
                        <td class="text-nowrap <?= $overdue ? 'text-danger' : ''; ?>"><?= $ret ? '<span class="text-muted">—</span>' : $h(app_date($row['return_date'])); ?></td>
                        <td><?= $h($row['note']); ?></td>
                        <td class="text-nowrap">
                            <a href="voucher.php?id=<?= (int)$row['id']; ?>" target="_blank" class="btn btn-info btn-sm" title="Print voucher"><i class="fas fa-print"></i></a>
                            <form method="post" class="d-inline" onsubmit="return confirm('Delete this entry (<?= $h($row['voucher_no']); ?>)?');"><input type="hidden" name="csrf" value="<?= $h($csrf); ?>"><input type="hidden" name="action" value="delete_loan"><input type="hidden" name="id" value="<?= (int)$row['id']; ?>"><button class="btn btn-danger btn-sm" title="Delete"><i class="fas fa-trash"></i></button></form>
                        </td>
                    </tr>
                <?php } if (!$rows) { ?><tr><td colspan="9" class="text-center text-muted">Nothing recorded yet.</td></tr><?php } else { ?><tr id="pl-no-match" style="display:none"><td colspan="9" class="text-center text-muted">No match.</td></tr><?php } ?>
                </tbody>
                <?php if ($rows) { ?><tfoot><tr class="font-weight-bold"><td colspan="9" class="text-right">
                    Given: <span class="text-danger" id="pl-foot-give"><?= $h(personal_loan_money($sums['give'])); ?></span><span class="pl-sep">|</span>
                    Taken: <span class="text-success" id="pl-foot-take"><?= $h(personal_loan_money($sums['take'])); ?></span><span class="pl-sep">|</span>
                    Received Back: <span class="text-success" id="pl-foot-return_in"><?= $h(personal_loan_money($sums['return_in'])); ?></span><span class="pl-sep">|</span>
                    Paid Back: <span class="text-danger" id="pl-foot-return_out"><?= $h(personal_loan_money($sums['return_out'])); ?></span>
                </td></tr></tfoot><?php } ?>
            </table>
        </div>
    </div>
</div>

</div></section>

<div class="modal fade" id="pl-person-modal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
    <form id="pl-person-form" autocomplete="off">
        <div class="modal-header"><h5 class="modal-title"><i class="fas fa-user-plus mr-2"></i>New Person</h5><button type="button" class="close" data-dismiss="modal">&times;</button></div>
        <div class="modal-body">
            <div class="alert alert-danger py-2" id="pl-person-error" style="display:none"></div>
            <?php if ($contacts) { ?>
                <div class="text-right" style="margin-top:-.4rem"><a href="#" id="pl-from-contact" class="small"><i class="fas fa-address-book mr-1"></i>Add from customer/<?= $h(strtolower($vendor_word)); ?></a></div>
                <div class="form-group" id="pl-contact-box" style="display:none">
                    <label class="small mb-0">Customer / <?= $h($vendor_word); ?></label>
                    <select id="pl-contact" class="form-control">
                        <option value="">Search customer or <?= $h(strtolower($vendor_word)); ?></option>
                        <?php foreach (['customer' => 'Customers', 'vendor' => $vendor_word . 's'] as $side => $group) { if (empty($contacts[$side])) continue; ?>
                            <optgroup label="<?= $h($group); ?>">
                            <?php foreach ($contacts[$side] as $c) { $relation = $c['partner'] ? 'Partner' : ($side === 'customer' ? 'Customer' : $vendor_word); ?>
                                <option value="<?= $side . '-' . (int)$c['id']; ?>" data-name="<?= $h($c['name']); ?>" data-relation="<?= $h($relation); ?>" data-phone="<?= $h($c['phone']); ?>" data-address="<?= $h($c['address']); ?>"><?= $h($c['name'] . ($c['partner'] ? ' [Partner]' : '') . (trim((string)$c['phone']) !== '' ? ' [Phone: ' . trim((string)$c['phone']) . ']' : '')); ?></option>
                            <?php } ?>
                            </optgroup>
                        <?php } ?>
                    </select>
                </div>
            <?php } ?>
            <div class="form-group"><label>Name <span class="text-danger">*</span></label><input type="text" name="name" class="form-control" maxlength="150" required></div>
            <div class="form-group"><label>Relation</label><input type="text" name="relation" class="form-control" maxlength="100" placeholder="e.g. Friend, Brother, Neighbour"></div>
            <div class="form-group"><label>Phone</label><input type="text" name="phone" class="form-control" maxlength="40"></div>
            <div class="form-group mb-0"><label>Address</label><textarea name="address" class="form-control" rows="2" maxlength="255"></textarea></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-light" data-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Add Person</button></div>
    </form>
</div></div></div>

<?php
$page_script = ($page_script ?? '') . '<script>
(function ($) {
    var csrf = ' . json_encode($csrf) . ';
    var kinds = ' . json_encode($kinds) . ';
    var money = function (v) { return (Math.round(v * 100) / 100).toLocaleString("en-US", {minimumFractionDigits: 2, maximumFractionDigits: 2}); };
    // The flash message is shown once (not again on reload).
    if (/[?&](saved|deleted|error)=/.test(location.search) && history.replaceState) history.replaceState(null, "", location.pathname);

    // Person: search by name, relation or phone; Relation and Phone shown beside the name.
    function personItem(o) {
        if (!o.id || !o.element) return o.text;
        // Name (Relation) [Phone: …]
        var d = o.element.dataset, meta = (d.relation ? "(" + d.relation + ")" : "") + (d.phone ? (d.relation ? " " : "") + "[Phone: " + d.phone + "]" : "");
        return $("<span>").text(d.name || o.text).append(meta ? $("<span class=\"pl-opt-meta\">").text(meta) : "");
    }
    var loanPerson = $("#pl-person"), retPerson = $("#pr-person");
    if ($.fn.select2) {
        $(".pl-person-select").select2({theme: "bootstrap4", width: "100%", placeholder: "Select person", allowClear: true, templateResult: personItem, templateSelection: personItem});
        $("#pl-filter-person").select2({theme: "bootstrap4", width: "100%"});
    }
    function balanceHtml(bal) {
        return Math.abs(bal) < 0.005 ? "<span class=\"text-muted\">Settled</span>"
            : (bal > 0 ? "<span class=\"text-danger font-weight-bold\">To get back: " + money(bal) + "</span>" : "<span class=\"text-success font-weight-bold\">To give back: " + money(-bal) + "</span>");
    }
    function num(opt, key) { return parseFloat(opt.data(key)) || 0; }
    function ledgerLink(id) { return " &nbsp;<a href=\"ledger.php?person=" + encodeURIComponent(id) + "\">Ledger</a>"; }
    // Loan side: given, taken and the balance.
    function loanSummary() {
        var opt = loanPerson.find("option:selected"), box = $("#pl-person-sum");
        if (!opt.val()) { box.hide(); return; }
        box.html("Given: <b>" + money(num(opt, "given")) + "</b> &nbsp;·&nbsp; Taken: <b>" + money(num(opt, "taken")) + "</b> &nbsp;·&nbsp; " + balanceHtml(num(opt, "balance")) + ledgerLink(opt.val())).show();
    }
    // Return side: what is still to be returned; Received Back / Paid Back and the amount follow it.
    function returnSummary() {
        var opt = retPerson.find("option:selected"), box = $("#pr-person-sum");
        if (!opt.val()) { box.hide(); return; }
        var bal = num(opt, "balance");
        box.html("Received: <b>" + money(num(opt, "received")) + "</b> &nbsp;·&nbsp; Paid: <b>" + money(num(opt, "paid")) + "</b> &nbsp;·&nbsp; " + balanceHtml(bal) + ledgerLink(opt.val())).show();
        if (Math.abs(bal) >= 0.005) {
            $("#pr-type").val(bal > 0 ? "return_in" : "return_out");
            $("#pr-amount").val((Math.round(Math.abs(bal) * 100) / 100).toFixed(2));
        }
    }
    // A person picked for a loan is picked on the Return side too (its balance shows there at once).
    loanPerson.on("change", function () {
        loanSummary();
        if (this.value && retPerson.val() !== this.value) retPerson.val(this.value).trigger("change");
    });
    retPerson.on("change", returnSummary);

    // History filter: Type, Person and the dates filter at once.
    $(".pl-filter").on("change", "select, input[type=date]", function () { this.form.submit(); });

    // Search: instant, while typing (no reload); the totals follow the rows shown.
    var rows = $("#pl-list tbody tr.pl-row");
    rows.each(function () { this.dataset.text = $(this).text().replace(/\s+/g, " ").toLowerCase(); });
    function search() {
        var words = $.trim($("#pl-search").val()).toLowerCase().split(/\s+/).filter(Boolean), sums = {}, shown = 0, sl = 0;
        kinds.forEach(function (k) { sums[k] = 0; });
        rows.each(function () {
            var text = this.dataset.text, ok = words.every(function (w) { return text.indexOf(w) !== -1; });
            this.style.display = ok ? "" : "none";
            if (!ok) return;
            shown++;
            this.cells[0].textContent = ++sl;
            sums[this.dataset.type] = (sums[this.dataset.type] || 0) + (parseFloat(this.dataset.amount) || 0);
        });
        $("#pl-no-match").toggle(rows.length > 0 && shown === 0);
        kinds.forEach(function (k) { $("#pl-sum-" + k + ", #pl-foot-" + k).text(money(sums[k])); });
    }
    $("#pl-search").on("input", search).on("keydown", function (e) { if (e.key === "Enter") e.preventDefault(); });

    // Return date: not before the date.
    $("#pl-date").on("change", function () { $("#pl-return").attr("min", this.value); });

    // New Person → Add from customer/vendor: one list of both; picking one fills the form.
    $("#pl-from-contact").on("click", function (e) {
        e.preventDefault();
        $("#pl-contact-box").slideDown(120);
        var sel = $("#pl-contact");
        if ($.fn.select2 && !sel.data("select2")) sel.select2({theme: "bootstrap4", width: "100%", dropdownParent: $("#pl-person-modal"), placeholder: sel.find("option:first").text()});
        setTimeout(function () { if (sel.data("select2")) sel.select2("open"); }, 150);
    });
    $("#pl-contact").on("change", function () {
        var o = this.options[this.selectedIndex];
        if (!o || !o.value) return;
        var form = $("#pl-person-form");
        ["name", "relation", "phone", "address"].forEach(function (k) { form.find("[name=" + k + "]").val(o.dataset[k] || ""); });
    });
    $("#pl-person-modal").on("hidden.bs.modal", function () { $("#pl-contact").val("").trigger("change.select2"); $("#pl-contact-box").hide(); });

    // New person: saved at once, then selected (on both sides).
    $("#pl-person-modal").on("shown.bs.modal", function () { $(this).find("[name=name]").trigger("focus"); });
    $("#pl-person-form").on("submit", function (e) {
        e.preventDefault();
        var form = $(this), btn = form.find("[type=submit]").prop("disabled", true), err = $("#pl-person-error").hide();
        $.post("index.php", form.serialize() + "&action=add_person&csrf=" + encodeURIComponent(csrf), null, "json").done(function (res) {
            if (!res || !res.ok) { err.text((res && res.error) || "Could not save.").show(); return; }
            $(".pl-person-select").each(function () {
                var opt = new Option(res.text, res.id, false, false);
                opt.dataset.name = res.name; opt.dataset.relation = res.relation; opt.dataset.phone = res.phone;
                opt.dataset.given = 0; opt.dataset.taken = 0; opt.dataset.received = 0; opt.dataset.paid = 0; opt.dataset.balance = 0;
                $(this).append(opt);
            });
            loanPerson.val(String(res.id)).trigger("change");
            $("#pl-filter-person").append(new Option(res.text, res.id));
            form[0].reset();
            $("#pl-person-modal").modal("hide");
        }).fail(function () { err.text("Could not save. Try again.").show(); }).always(function () { btn.prop("disabled", false); });
    });
})(jQuery);
</script>';
require_once '../includes/footer.php';
