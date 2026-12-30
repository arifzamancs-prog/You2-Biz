<?php
// Admin → Debit/Credit Voucher: on the left a Debit or Credit voucher with a customer or vendor,
// on the right its return (Receive / Pay); one history below. A record only until it is posted:
// Post puts it into the party's main ledger (includes/dc_voucher_helper.php).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/dc_voucher_helper.php';

dc_voucher_require_access($conn);
dc_voucher_tables($conn);
// The wallet boxes list the Cheque Payment wallet too (customer and vendor: in = received cheque, out = issued cheque).
$GLOBALS['wallet_list_include_cheque'] = true;

$user_id = (int)$_SESSION['user_id'];
if (empty($_SESSION['dc_voucher_csrf'])) $_SESSION['dc_voucher_csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['dc_voucher_csrf'];
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$valid_date = static fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) && strtotime((string)$v) !== false;
$kinds = DC_VOUCHER_TYPES;
$vendor_word = dc_voucher_vendor_word();
$back = static function (array $extra = []) {
    // Back to the page, keeping the list filters.
    $keep = array_intersect_key($_POST, array_flip(['f_type', 'f_party', 'f_posted', 'f_from', 'f_to', 'f_q']));
    $query = [];
    foreach ($keep as $k => $v) if ((string)$v !== '') $query[substr($k, 2)] = $v;
    return 'index.php' . (($query + $extra) ? '?' . http_build_query($query + $extra) : '');
};

// A customer / vendor picked on a form: their balance in the main ledger (the same figure as their
// Ledger page): {balance: +due / -advance / 0}. A customer's Due is what they owe; a vendor's Due is
// what is owed to them.
if (isset($_GET['main_balance'])) {
    header('Content-Type: application/json');
    $mb_balance = null;
    if (preg_match('/^(customer|vendor)-(\d+)$/', (string)$_GET['main_balance'], $mb)) {
        try {
            if ($mb[1] === 'customer') {
                require_once '../includes/customer_due_allocation_helper.php';
                $mb_ok = mysqli_fetch_row(mysqli_query($conn, 'SELECT id FROM customers WHERE id=' . (int)$mb[2] . ' AND user_id=' . $user_id . ' LIMIT 1'));
                if ($mb_ok) $mb_balance = (float)customer_signed_balance_total($conn, $user_id, (int)$mb[2]);
            } else {
                require_once '../includes/supplier_ledger_helper.php';
                $mb_data = supplier_ledger_data($conn, $user_id, (int)$mb[2]);
                if ($mb_data) $mb_balance = (float)$mb_data['current_due'];
            }
        } catch (Throwable $e) {
            error_log('dc_voucher main_balance: ' . $e->getMessage());
        }
    }
    echo json_encode($mb_balance === null ? ['ok' => false] : ['ok' => true, 'balance' => round($mb_balance, 2)]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) { header('Location: index.php?error=' . urlencode('The page expired. Please try again.')); exit; }
    $login_id = (int)($_SESSION['login_user_id'] ?? $user_id);

    // Debit / Credit, or its return (Receive / Pay); "Post to ledger" ticked posts it at once.
    if ($action === 'save_voucher') {
        [$party_type, $party_id] = dc_voucher_parse_party($_POST['party'] ?? '');
        $type = (string)($_POST['entry_type'] ?? '');
        $amount = round((float)($_POST['amount'] ?? 0), 2);
        $entry_date = (string)($_POST['entry_date'] ?? '');
        $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 500);
        $parties = dc_voucher_parties($conn, $user_id);
        $error = '';
        if ($party_type === '' || !isset($parties[$party_type][$party_id])) $error = 'Select a customer or ' . strtolower($vendor_word) . '.';
        elseif (!in_array($type, $kinds, true)) $error = 'Select the type.';
        elseif ($amount <= 0) $error = 'Enter the amount.';
        elseif (!$valid_date($entry_date)) $error = 'Select the date.';
        if ($error !== '') { header('Location: index.php?error=' . urlencode($error)); exit; }
        $voucher_no = dc_voucher_next_no($conn, $user_id, $type);
        $branch_id = (int)stock_customer_branch($conn);
        $stmt = mysqli_prepare($conn, 'INSERT INTO dc_vouchers (user_id,branch_id,party_type,party_id,entry_type,voucher_no,amount,entry_date,note,created_by) VALUES (?,?,?,?,?,?,?,?,?,?)');
        mysqli_stmt_bind_param($stmt, 'iisissdssi', $user_id, $branch_id, $party_type, $party_id, $type, $voucher_no, $amount, $entry_date, $note, $login_id);
        mysqli_stmt_execute($stmt);
        $new_id = (int)mysqli_insert_id($conn);
        $extra = ['saved' => $new_id];
        if (!empty($_POST['post_now'])) {
            $post_error = dc_voucher_post($conn, $user_id, $new_id, $login_id, (int)($_POST['wallet_id'] ?? 0));
            if ($post_error !== '') $extra['error'] = 'Saved, but not posted: ' . $post_error;
        }
        header('Location: index.php?' . http_build_query($extra));
        exit;
    }

    $id = (int)($_POST['id'] ?? 0);
    if ($action === 'post_voucher') {
        $error = dc_voucher_post($conn, $user_id, $id, $login_id, (int)($_POST['wallet_id'] ?? 0));
        header('Location: ' . $back($error === '' ? ['posted' => $id] : ['error' => $error]));
        exit;
    }
    if ($action === 'unpost_voucher') {
        $error = dc_voucher_unpost($conn, $user_id, $id);
        header('Location: ' . $back($error === '' ? ['unposted' => $id] : ['error' => $error]));
        exit;
    }
    if ($action === 'delete_voucher') {
        $error = dc_voucher_delete($conn, $user_id, $id);
        header('Location: ' . $back($error === '' ? ['deleted' => 1] : ['error' => $error]));
        exit;
    }
    header('Location: index.php');
    exit;
}

$filters = dc_voucher_filters($_GET);
$parties = dc_voucher_parties($conn, $user_id);
$party_totals = dc_voucher_party_totals($conn, $user_id);
$rows = dc_voucher_rows($conn, $user_id, $filters);
$sums = array_fill_keys($kinds, 0.0);
foreach ($rows as $row) $sums[$row['entry_type']] = ($sums[$row['entry_type']] ?? 0) + (float)$row['amount'];
$filter_query = http_build_query(array_filter($filters, static fn($v) => $v !== ''));
$saved = !empty($_GET['saved']) ? dc_voucher_get($conn, $user_id, (int)$_GET['saved']) : null;
$posted_flash = !empty($_GET['posted']) ? dc_voucher_get($conn, $user_id, (int)$_GET['posted']) : null;
$unposted_flash = !empty($_GET['unposted']) ? dc_voucher_get($conn, $user_id, (int)$_GET['unposted']) : null;

// The party options (both forms and the filter use the same list): Customers, then Vendors.
$party_options = static function ($with_totals = true, $selected = '') use ($parties, $party_totals, $h, $vendor_word) {
    $html = '';
    foreach (['customer' => 'Customers', 'vendor' => $vendor_word . 's'] as $side => $group) {
        if (empty($parties[$side])) continue;
        $html .= '<optgroup label="' . $h($group) . '">';
        foreach ($parties[$side] as $party) {
            $key = $side . '-' . (int)$party['id'];
            $html .= '<option value="' . $key . '"' . ($selected === $key ? ' selected' : '') . ' data-name="' . $h($party['name']) . '" data-code="' . $h($party['code']) . '" data-phone="' . $h($party['phone']) . '" data-side="' . ($side === 'customer' ? 'Customer' : $h($vendor_word)) . '"';
            if ($with_totals) {
                $t = $party_totals[$key] ?? dc_voucher_empty_totals();
                $html .= ' data-debit="' . ($t['debit'] + 0) . '" data-credit="' . ($t['credit'] + 0) . '" data-received="' . ($t['received'] + 0) . '" data-paid="' . ($t['paid'] + 0) . '" data-balance="' . ($t['balance'] + 0) . '" data-ledger="' . $h(dc_voucher_ledger_url($side, (int)$party['id'])) . '"';
            }
            $html .= '>' . $h(dc_voucher_party_text($party)) . '</option>';
        }
        $html .= '</optgroup>';
    }
    return $html;
};
$type_badge = ['debit' => 'dc-b-debit', 'credit' => 'dc-b-credit', 'receive' => 'dc-b-rin', 'pay' => 'dc-b-rout'];
$keep_fields = static function () use ($filters, $h) {
    $html = '';
    foreach ($filters as $k => $v) if ((string)$v !== '') $html .= '<input type="hidden" name="f_' . $k . '" value="' . $h($v) . '">';
    return $html;
};

// The wallet box (shown when posting): the company's wallets with their balance; "Ledger only" moves no money.
// The wallets of the branch chosen at the top (as on the other money pages), then Multi-wallet and
// "Ledger only". The Cheque Payment wallet is marked (an issued cheque needs no balance now).
$wallet_list = [];
$wallet_result = active_wallets_result($conn, $user_id);
while ($wallet_result && ($wallet_row = mysqli_fetch_assoc($wallet_result))) $wallet_list[] = $wallet_row;
$cheque_wallet_ids = array_map('intval', cheque_wallet_ids($conn, $user_id));
$wallet_options = static function () use ($wallet_list, $cheque_wallet_ids, $h, $conn, $user_id) {
    $html = '';
    foreach ($wallet_list as $w) {
        $cheque = in_array((int)$w['id'], $cheque_wallet_ids, true);
        $html .= '<option value="' . (int)$w['id'] . '" data-balance="' . (float)$w['balance'] . '"' . ($cheque ? ' data-cheque="1"' : '') . '>' . $h($w['wallet_name'] . ' (' . number_format((float)$w['balance'], 2) . ')') . '</option>';
    }
    return $html . multi_wallet_option_html($conn, $user_id) . '<option value="0">Ledger only (no wallet)</option>';
};
// The Multi-wallet amount boxes and the cheque details for one wallet box.
$wallet_extras = static function ($select_id, $amount_selector) use ($conn, $user_id) {
    return multi_wallet_panel_html($conn, $user_id, $select_id, $amount_selector, false) . cheque_fields_html($conn, $user_id, 'wallet_id');
};

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<style>
.dc-form .form-group{margin-bottom:.6rem}.dc-form label{margin-bottom:.15rem;font-size:.88rem}
.dc-form-card{border-top:3px solid #dc3545}.dc-form-card.dc-ret{border-top-color:#28a745}
.dc-form-card .card-header{padding:.55rem 1rem}.dc-form-card .card-title{font-size:1.05rem;font-weight:600}
.dc-party-sum{font-size:.84rem}
.dc-opt-meta{color:#6c757d;font-size:.82em;margin-left:6px}
#dc-list td,#dc-list th{vertical-align:middle}
.dc-b{display:inline-block;font-size:11px;font-weight:700;padding:2px 7px;border-radius:4px;white-space:nowrap}
.dc-b-debit{background:#dc3545;color:#fff}.dc-b-credit{background:#28a745;color:#fff}
.dc-b-rin{background:#e7f6ec;color:#1e7e34;border:1px solid #28a745}.dc-b-rout{background:#fdecec;color:#c62828;border:1px solid #dc3545}
.dc-side{display:inline-block;font-size:10px;font-weight:700;padding:1px 6px;border-radius:8px;background:#e8eefc;color:#2b4c9b;margin-left:4px;vertical-align:1px}
.dc-side-vendor{background:#fff4e5;color:#b45309}
.dc-posted{display:inline-block;font-size:10.5px;font-weight:700;padding:2px 7px;border-radius:10px;background:#e7f6ec;color:#1e7e34;white-space:nowrap}
.dc-draft{display:inline-block;font-size:10.5px;font-weight:700;padding:2px 7px;border-radius:10px;background:#eef2f7;color:#667085;white-space:nowrap}
.dc-sep{color:#adb5bd;margin:0 .45rem}
.dc-post-check{font-size:.85rem}
.dc-filter .select2-container--bootstrap4 .select2-selection--single{height:calc(1.5em + .5rem + 2px)!important;min-height:0!important;padding:.25rem .5rem;font-size:.875rem}
.dc-filter .select2-container--bootstrap4 .select2-selection--single .select2-selection__rendered{line-height:1.5!important;padding-left:0}
.dc-filter .select2-container--bootstrap4 .select2-selection--single .select2-selection__arrow{height:100%!important;top:0}
.alert .dc-voucher-btn,.alert .dc-voucher-btn:hover{background:#fff!important;color:#1e7e34!important;border:1px solid #fff;font-weight:600;text-decoration:none!important}
</style>
<section class="content"><div class="container-fluid">

<?php if (!empty($_GET['error'])) { ?><div class="alert alert-danger dc-flash"><?= $h($_GET['error']); ?></div><?php } ?>
<?php if ($saved) { ?><div class="alert alert-success dc-flash d-flex align-items-center flex-wrap">
    <span><i class="fas fa-check-circle mr-1"></i><?= $h(dc_voucher_type_label($saved['entry_type'])); ?> voucher saved: <?= $h($saved['name']); ?>, BDT <?= $h(dc_voucher_money($saved['amount'])); ?> (<?= $h($saved['voucher_no']); ?>)<?= !empty($saved['posted_live']) ? ' and posted to the ledger' : ''; ?>.</span>
    <a href="voucher.php?id=<?= (int)$saved['id']; ?>" target="_blank" class="btn btn-sm ml-auto dc-voucher-btn"><i class="fas fa-print mr-1"></i>Print Voucher</a>
</div><?php } ?>
<?php if ($posted_flash) { ?><div class="alert alert-success dc-flash"><i class="fas fa-check-circle mr-1"></i><?= $h($posted_flash['voucher_no']); ?> posted to the ledger of <?= $h($posted_flash['name']); ?>. <a href="<?= $h(dc_voucher_ledger_url($posted_flash['party_type'], $posted_flash['party_id'])); ?>" class="alert-link">Open ledger</a></div><?php } ?>
<?php if ($unposted_flash) { ?><div class="alert alert-success dc-flash"><i class="fas fa-check-circle mr-1"></i><?= $h($unposted_flash['voucher_no']); ?> taken out of the ledger of <?= $h($unposted_flash['name']); ?>.</div><?php } ?>
<?php if (!empty($_GET['deleted'])) { ?><div class="alert alert-success dc-flash">Voucher deleted.</div><?php } ?>

<div class="d-flex align-items-center mb-2">
    <h4 class="mb-0"><i class="fas fa-file-invoice-dollar mr-2"></i>Debit/Credit Voucher</h4>
    <small class="text-muted ml-3">With a customer or <?= $h(strtolower($vendor_word)); ?>. A record only; <strong>Post</strong> puts a voucher into their main ledger.</small>
</div>

<div class="row">
    <?php // Left: a Debit or Credit voucher. ?>
    <div class="col-xl-6 d-flex">
        <div class="card dc-form-card flex-fill">
            <div class="card-header"><h3 class="card-title"><i class="fas fa-file-invoice-dollar text-danger mr-2"></i>Voucher <small class="text-muted">(Debit / Credit)</small></h3></div>
            <div class="card-body dc-form">
                <form method="post" id="dc-form" autocomplete="off">
                    <input type="hidden" name="csrf" value="<?= $h($csrf); ?>">
                    <input type="hidden" name="action" value="save_voucher">
                    <div class="row">
                        <div class="col-md-8 form-group">
                            <label>Customer / <?= $h($vendor_word); ?> <span class="text-danger">*</span></label>
                            <select name="party" id="dc-party" class="form-control dc-party-select" required><option value=""></option><?= $party_options(); ?></select>
                            <div class="dc-party-sum mt-1" id="dc-party-sum" style="display:none"></div>
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Voucher <span class="text-danger">*</span></label>
                            <select name="entry_type" class="form-control" required><option value="debit">Debit</option><option value="credit">Credit</option></select>
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Amount <span class="text-danger">*</span></label>
                            <input type="number" name="amount" id="dc-amount" class="form-control" min="0.01" step="0.01" placeholder="0.00" required>
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Date <span class="text-danger">*</span></label>
                            <input type="date" name="entry_date" class="form-control" value="<?= date('Y-m-d'); ?>" required>
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Note</label>
                            <input type="text" name="note" class="form-control" maxlength="500" placeholder="Optional">
                        </div>
                        <div class="col-md-8 form-group mb-md-0 d-flex align-items-end">
                            <div class="custom-control custom-checkbox dc-post-check">
                                <input type="checkbox" class="custom-control-input dc-post-now" id="dc-post-now" name="post_now" value="1">
                                <label class="custom-control-label" for="dc-post-now">Post to the customer / <?= $h(strtolower($vendor_word)); ?> ledger now</label>
                            </div>
                        </div>
                        <?php // Posting now: the wallet the money goes through (Credit / Receive in, Debit / Pay out). ?>
                        <div class="col-md-8 form-group dc-wallet-box" style="display:none">
                            <label>Wallet <small class="text-muted dc-wallet-hint"></small></label>
                            <select name="wallet_id" id="dc-wallet" class="form-control dc-wallet-select" disabled><?= $wallet_options(); ?></select>
                            <?= $wallet_extras('dc-wallet', '#dc-amount'); ?>
                        </div>
                        <div class="col-md-4 form-group mb-0 d-flex align-items-end">
                            <button type="submit" class="btn btn-danger btn-block"><i class="fas fa-save mr-1"></i>Save Voucher</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php // Right: its return (Receive for a Debit, Pay for a Credit). ?>
    <div class="col-xl-6 d-flex">
        <div class="card dc-form-card dc-ret flex-fill">
            <div class="card-header"><h3 class="card-title"><i class="fas fa-undo-alt text-success mr-2"></i>Return <small class="text-muted">(Receive / Pay)</small></h3></div>
            <div class="card-body dc-form">
                <form method="post" id="dr-form" autocomplete="off">
                    <input type="hidden" name="csrf" value="<?= $h($csrf); ?>">
                    <input type="hidden" name="action" value="save_voucher">
                    <div class="row">
                        <div class="col-md-8 form-group">
                            <label>Customer / <?= $h($vendor_word); ?> <span class="text-danger">*</span></label>
                            <select name="party" id="dr-party" class="form-control dc-party-select" required><option value=""></option><?= $party_options(); ?></select>
                            <div class="dc-party-sum mt-1" id="dr-party-sum" style="display:none"></div>
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Return <span class="text-danger">*</span></label>
                            <select name="entry_type" id="dr-type" class="form-control" required><option value="receive">Receive</option><option value="pay">Pay</option></select>
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Amount <span class="text-danger">*</span></label>
                            <input type="number" name="amount" id="dr-amount" class="form-control" min="0.01" step="0.01" placeholder="0.00" required>
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Date <span class="text-danger">*</span></label>
                            <input type="date" name="entry_date" class="form-control" value="<?= date('Y-m-d'); ?>" required>
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Note</label>
                            <input type="text" name="note" class="form-control" maxlength="500" placeholder="Optional">
                        </div>
                        <div class="col-md-8 form-group mb-md-0 d-flex align-items-end">
                            <div class="custom-control custom-checkbox dc-post-check">
                                <input type="checkbox" class="custom-control-input dc-post-now" id="dr-post-now" name="post_now" value="1">
                                <label class="custom-control-label" for="dr-post-now">Post to the customer / <?= $h(strtolower($vendor_word)); ?> ledger now</label>
                            </div>
                        </div>
                        <?php // Posting now: the wallet the money goes through (Credit / Receive in, Debit / Pay out). ?>
                        <div class="col-md-8 form-group dc-wallet-box" style="display:none">
                            <label>Wallet <small class="text-muted dc-wallet-hint"></small></label>
                            <select name="wallet_id" id="dr-wallet" class="form-control dc-wallet-select" disabled><?= $wallet_options(); ?></select>
                            <?= $wallet_extras('dr-wallet', '#dr-amount'); ?>
                        </div>
                        <div class="col-md-4 form-group mb-0 d-flex align-items-end">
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
        <span class="dc-sep">||</span>Debit: <strong class="text-danger" id="dc-sum-debit"><?= $h(dc_voucher_money($sums['debit'])); ?></strong>
        <span class="dc-sep">||</span>Credit: <strong class="text-success" id="dc-sum-credit"><?= $h(dc_voucher_money($sums['credit'])); ?></strong>
        <span class="dc-sep">||</span>Received: <strong class="text-success" id="dc-sum-receive"><?= $h(dc_voucher_money($sums['receive'])); ?></strong>
        <span class="dc-sep">||</span>Paid: <strong class="text-danger" id="dc-sum-pay"><?= $h(dc_voucher_money($sums['pay'])); ?></strong></h3>
        <div class="card-tools"><a href="ledger.php" class="btn btn-success btn-sm"><i class="fas fa-book mr-1"></i>Ledger</a> <a href="print_list.php<?= $filter_query !== '' ? '?' . $h($filter_query) : ''; ?>" target="_blank" class="btn btn-secondary btn-sm"><i class="fas fa-print mr-1"></i>Print List</a></div></div>
    <div class="card-body">
        <form method="get" class="form-row align-items-end mb-2 dc-filter">
            <div class="col-md-2 col-6 mb-2"><label class="small mb-0">Type</label>
                <select name="type" class="form-control form-control-sm">
                    <option value="">All</option>
                    <?php foreach ($kinds as $kind) { ?><option value="<?= $kind; ?>" <?= $filters['type'] === $kind ? 'selected' : ''; ?>><?= $h(dc_voucher_type_label($kind)); ?></option><?php } ?>
                </select></div>
            <div class="col-md-3 col-6 mb-2"><label class="small mb-0">Customer / <?= $h($vendor_word); ?></label>
                <select name="party" class="form-control form-control-sm" id="dc-filter-party"><option value="">All</option><?= $party_options(false, $filters['party']); ?></select></div>
            <div class="col-md-1 col-6 mb-2"><label class="small mb-0">Posted</label>
                <select name="posted" class="form-control form-control-sm"><option value="">All</option><option value="yes" <?= $filters['posted'] === 'yes' ? 'selected' : ''; ?>>Posted</option><option value="no" <?= $filters['posted'] === 'no' ? 'selected' : ''; ?>>Not posted</option></select></div>
            <div class="col-md-2 col-6 mb-2"><label class="small mb-0">From</label><input type="date" name="from" value="<?= $h($filters['from']); ?>" class="form-control form-control-sm"></div>
            <div class="col-md-2 col-6 mb-2"><label class="small mb-0">To</label><input type="date" name="to" value="<?= $h($filters['to']); ?>" class="form-control form-control-sm"></div>
            <div class="col mb-2"><label class="small mb-0">Search</label><input type="search" name="q" id="dc-search" value="<?= $h($filters['q']); ?>" class="form-control form-control-sm" placeholder="Name, phone, voucher, note"></div>
            <div class="col-auto mb-2"><a href="index.php" class="btn btn-light btn-sm" title="Reset filters"><i class="fas fa-undo"></i></a></div>
        </form>

        <div class="table-responsive">
            <table class="table table-bordered table-striped table-sm" id="dc-list" data-table-tools="#dc-search">
                <thead class="thead-light"><tr>
                    <th style="width:60px">SL No.</th><th>Date</th><th>Voucher No</th><th>Customer / <?= $h($vendor_word); ?></th><th>Type</th><th class="text-right">Amount</th><th>Ledger</th><th>Note</th><th style="width:150px">Action</th>
                </tr></thead>
                <tbody>
                <?php $sl = 0; foreach ($rows as $row) { $sl++; $type = (string)$row['entry_type']; $live = !empty($row['posted_live']); $is_vendor = $row['party_type'] === 'vendor'; ?>
                    <tr class="dc-row" data-type="<?= $h($type); ?>" data-amount="<?= (float)$row['amount']; ?>">
                        <td><?= $sl; ?></td>
                        <td class="text-nowrap"><?= $h(app_date($row['entry_date'])); ?></td>
                        <td class="text-nowrap"><?= $h($row['voucher_no']); ?></td>
                        <td><a href="ledger.php?party=<?= $h($row['party_type'] . '-' . (int)$row['party_id']); ?>" title="Voucher ledger"><strong><?= $h($row['name'] ?? '-'); ?></strong></a><span class="dc-side<?= $is_vendor ? ' dc-side-vendor' : ''; ?>"><?= $is_vendor ? $h($vendor_word) : 'Customer'; ?></span><?php if (trim((string)$row['phone']) !== '') { ?><br><small class="text-muted">Phone: <?= $h($row['phone']); ?></small><?php } ?></td>
                        <td><span class="dc-b <?= $type_badge[$type] ?? 'dc-b-debit'; ?>"><?= $h(dc_voucher_type_label($type)); ?></span></td>
                        <td class="text-right text-nowrap font-weight-bold <?= dc_voucher_sign($type) > 0 ? 'text-danger' : 'text-success'; ?>"><?= $h(dc_voucher_money($row['amount'])); ?></td>
                        <td class="text-nowrap"><?= $live ? '<a href="' . $h(dc_voucher_ledger_url($row['party_type'], (int)$row['party_id'])) . '" class="dc-posted" title="Open the main ledger"><i class="fas fa-check mr-1"></i>Posted</a>' . (trim((string)($row['wallet_name'] ?? '')) !== '' ? '<br><small class="text-muted"><i class="fas fa-wallet mr-1"></i>' . $h($row['wallet_name']) . '</small>' : '') : '<span class="dc-draft">Not posted</span>'; ?></td>
                        <td><?= $h($row['note']); ?></td>
                        <td class="text-nowrap">
                            <a href="voucher.php?id=<?= (int)$row['id']; ?>" target="_blank" class="btn btn-info btn-sm" title="Print voucher"><i class="fas fa-print"></i></a>
                            <?php if ($live) { ?>
                            <form method="post" class="d-inline" onsubmit="return confirm('Take <?= $h($row['voucher_no']); ?> out of the main ledger?');"><input type="hidden" name="csrf" value="<?= $h($csrf); ?>"><input type="hidden" name="action" value="unpost_voucher"><input type="hidden" name="id" value="<?= (int)$row['id']; ?>"><?= $keep_fields(); ?><button class="btn btn-outline-warning btn-sm" title="Unpost: take it out of the main ledger">Unpost</button></form>
                            <?php } else { ?>
                            <button type="button" class="btn btn-primary btn-sm dc-post-open" data-id="<?= (int)$row['id']; ?>" data-no="<?= $h($row['voucher_no']); ?>" data-name="<?= $h($row['name']); ?>" data-amount="<?= $h(dc_voucher_money($row['amount'])); ?>" data-in="<?= dc_voucher_money_in($type) ? 1 : 0; ?>" data-party="<?= $h($row['party_type']); ?>" data-value="<?= number_format((float)$row['amount'], 2, '.', ''); ?>" title="Post to the main ledger">Post</button>
                            <?php } ?>
                            <form method="post" class="d-inline" onsubmit="return confirm('Delete this voucher (<?= $h($row['voucher_no']); ?>)?<?= $live ? ' It is also taken out of the main ledger.' : ''; ?>');"><input type="hidden" name="csrf" value="<?= $h($csrf); ?>"><input type="hidden" name="action" value="delete_voucher"><input type="hidden" name="id" value="<?= (int)$row['id']; ?>"><?= $keep_fields(); ?><button class="btn btn-danger btn-sm" title="Delete"><i class="fas fa-trash"></i></button></form>
                        </td>
                    </tr>
                <?php } if (!$rows) { ?><tr><td colspan="9" class="text-center text-muted">Nothing recorded yet.</td></tr><?php } else { ?><tr id="dc-no-match" style="display:none"><td colspan="9" class="text-center text-muted">No match.</td></tr><?php } ?>
                </tbody>
                <?php if ($rows) { ?><tfoot><tr class="font-weight-bold"><td colspan="9" class="text-right">
                    Debit: <span class="text-danger" id="dc-foot-debit"><?= $h(dc_voucher_money($sums['debit'])); ?></span><span class="dc-sep">|</span>
                    Credit: <span class="text-success" id="dc-foot-credit"><?= $h(dc_voucher_money($sums['credit'])); ?></span><span class="dc-sep">|</span>
                    Received: <span class="text-success" id="dc-foot-receive"><?= $h(dc_voucher_money($sums['receive'])); ?></span><span class="dc-sep">|</span>
                    Paid: <span class="text-danger" id="dc-foot-pay"><?= $h(dc_voucher_money($sums['pay'])); ?></span>
                </td></tr></tfoot><?php } ?>
            </table>
        </div>
    </div>
</div>

</div></section>

<?php // Post (from the history): the voucher goes into the main ledger, and the money through the wallet picked here. ?>
<div class="modal fade" id="dc-post-modal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
    <form method="post" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= $h($csrf); ?>">
        <input type="hidden" name="action" value="post_voucher">
        <input type="hidden" name="id" id="dc-post-id">
        <?= $keep_fields(); ?>
        <div class="modal-header py-2"><h5 class="modal-title"><i class="fas fa-check-circle mr-1"></i>Post <span id="dc-post-no"></span></h5><button type="button" class="close" data-dismiss="modal">&times;</button></div>
        <div class="modal-body">
            <p class="mb-2">Post to the main ledger of <strong id="dc-post-name"></strong>: BDT <strong id="dc-post-amount"></strong>.</p>
            <div class="form-group mb-0"><label class="mb-1">Wallet <small class="text-muted" id="dc-post-hint"></small></label><select name="wallet_id" id="dc-post-wallet" class="form-control dc-wallet-select"><?= $wallet_options(); ?></select>
                <input type="hidden" id="dc-post-value"><?= $wallet_extras('dc-post-wallet', '#dc-post-value'); ?></div>
        </div>
        <div class="modal-footer py-2"><button type="button" class="btn btn-light" data-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="fas fa-check mr-1"></i>Post</button></div>
    </form>
</div></div></div>

<?php
$page_script = ($page_script ?? '') . '<script>
(function ($) {
    var kinds = ' . json_encode($kinds) . ';
    var money = function (v) { return (Math.round(v * 100) / 100).toLocaleString("en-US", {minimumFractionDigits: 2, maximumFractionDigits: 2}); };
    // The flash message is shown once (not again on reload).
    if (/[?&](saved|posted|unposted|deleted|error)=/.test(location.search) && history.replaceState) {
        var keep = new URLSearchParams(location.search);
        ["saved", "posted", "unposted", "deleted", "error"].forEach(function (k) { keep.delete(k); });
        history.replaceState(null, "", location.pathname + (keep.toString() ? "?" + keep.toString() : ""));
    }

    // Customer / vendor: search by name, code or phone; the side (Customer / Vendor) shown beside it.
    function partyItem(o) {
        if (!o.id || !o.element) return o.text;
        var d = o.element.dataset, meta = (d.code ? "[" + d.code + "] " : "") + (d.phone ? "[Phone: " + d.phone + "]" : "");
        return $("<span>").text(d.name || o.text).append(meta ? $("<span class=\"dc-opt-meta\">").text(meta) : "");
    }
    var vPart = $("#dc-party"), rPart = $("#dr-party");
    if ($.fn.select2) {
        $(".dc-party-select").select2({theme: "bootstrap4", width: "100%", placeholder: "Select customer or ' . $h(strtolower($vendor_word)) . '", allowClear: true, templateResult: partyItem, templateSelection: partyItem});
        $("#dc-filter-party").select2({theme: "bootstrap4", width: "100%"});
    }
    function balanceHtml(bal) {
        return Math.abs(bal) < 0.005 ? "<span class=\"text-muted\">Settled</span>"
            : (bal > 0 ? "<span class=\"text-danger font-weight-bold\">To receive: " + money(bal) + "</span>" : "<span class=\"text-success font-weight-bold\">To pay: " + money(-bal) + "</span>");
    }
    function num(opt, key) { return parseFloat(opt.data(key)) || 0; }
    // The party main ledger: Settled (0), Due or Advance with the amount, fetched once per party.
    var mainCache = {};
    function mainLedger(opt, box) {
        var key = opt.val(), slot = $("<span class=\"dc-main-bal\">").html("&nbsp;·&nbsp; Main ledger: <span class=\"text-muted\">…</span>");
        var first = box.find("a").first();
        if (first.length) first.before(slot, " "); else box.append(slot);
        var paint = function (r) {
            if (!r || !r.ok) { slot.html("&nbsp;·&nbsp; Main ledger: <span class=\"text-muted\">-</span>"); return; }
            var b = r.balance;
            slot.html("&nbsp;·&nbsp; Main ledger: " + (Math.abs(b) < 0.005 ? "<b class=\"text-muted\">Settled (0.00)</b>"
                : (b > 0 ? "<b class=\"text-danger\">Due: " + money(b) + "</b>" : "<b class=\"text-success\">Advance: " + money(-b) + "</b>")));
        };
        if (mainCache[key]) { mainCache[key].then(paint); return; }
        mainCache[key] = $.getJSON("index.php", {main_balance: key}).then(function (r) { return r; }, function () { delete mainCache[key]; return null; });
        mainCache[key].then(paint);
    }
    function links(opt) { return " &nbsp;<a href=\"ledger.php?party=" + encodeURIComponent(opt.val()) + "\">Voucher ledger</a> &nbsp;<a href=\"" + opt.data("ledger") + "\">Main ledger</a>"; }
    // Voucher side: debit, credit and the voucher balance.
    function voucherSummary() {
        var opt = vPart.find("option:selected"), box = $("#dc-party-sum");
        if (!opt.val()) { box.hide(); return; }
        box.html("Debit: <b>" + money(num(opt, "debit")) + "</b> &nbsp;·&nbsp; Credit: <b>" + money(num(opt, "credit")) + "</b> &nbsp;·&nbsp; " + balanceHtml(num(opt, "balance")) + links(opt)).show();
        mainLedger(opt, box);
    }
    // Return side: what is still open; Receive / Pay and the amount follow it.
    function returnSummary() {
        var opt = rPart.find("option:selected"), box = $("#dr-party-sum");
        if (!opt.val()) { box.hide(); return; }
        var bal = num(opt, "balance");
        box.html("Received: <b>" + money(num(opt, "received")) + "</b> &nbsp;·&nbsp; Paid: <b>" + money(num(opt, "paid")) + "</b> &nbsp;·&nbsp; " + balanceHtml(bal) + links(opt)).show();
        mainLedger(opt, box);
        if (Math.abs(bal) >= 0.005) {
            $("#dr-type").val(bal > 0 ? "receive" : "pay");
            $("#dr-amount").val((Math.round(Math.abs(bal) * 100) / 100).toFixed(2));
        }
    }
    // A party picked for a voucher is picked on the Return side too (its balance shows there at once).
    vPart.on("change", function () {
        voucherSummary();
        if (this.value && rPart.val() !== this.value) rPart.val(this.value).trigger("change");
    });
    rPart.on("change", returnSummary);

    // "Post … now" ticked: the wallet box shows (the money goes in for Credit / Receive, out for Debit / Pay).
    // The wallet box follows the voucher: money in or out (Multi-wallet checks each balance when
    // paying out). Cheque, customer and vendor alike: money in is a received cheque, money out an
    // issued cheque (paid from a wallet when it is passed, so its part needs no balance now).
    var chequeIds = ' . json_encode(array_values($cheque_wallet_ids)) . ';
    function walletRules(select, into, customer) {
        var panel = $(".multi-wallet-panel[data-for=" + select.id + "]");
        panel.attr("data-paying-out", into ? "0" : "1").data("paying-out", into ? 0 : 1);
        chequeIds.forEach(function (cid) { panel.find("input[name=\"wallet_split[" + cid + "]\"]").attr("data-limit", "999999999999").data("limit", 999999999999); });
    }
    function walletHint(form) {
        var type = $(form).find("[name=entry_type]").val(), into = type === "credit" || type === "receive";
        var customer = String($(form).find("[name=party]").val() || "").indexOf("customer-") === 0;
        $(form).find(".dc-wallet-hint").text(into ? "(money comes in)" : "(money goes out)");
        $(form).find(".dc-wallet-select").each(function () { walletRules(this, into, customer); });
    }
    $("#dc-form, #dr-form").on("change", "[name=party]", function () { walletHint(this.form); });
    $(".dc-post-now").on("change", function () {
        var form = this.form, box = $(form).find(".dc-wallet-box");
        box.toggle(this.checked).find("select").prop("disabled", !this.checked);
        walletHint(form);
    });
    $("#dc-form, #dr-form").on("change", "[name=entry_type]", function () { walletHint(this.form); });
    $(".dc-post-open").on("click", function () {
        var b = $(this);
        $("#dc-post-id").val(b.data("id")); $("#dc-post-no").text(b.data("no")); $("#dc-post-name").text(b.data("name")); $("#dc-post-amount").text(b.data("amount"));
        $("#dc-post-hint").text(String(b.data("in")) === "1" ? "(money comes in)" : "(money goes out)");
        $("#dc-post-value").val(b.data("value")).trigger("input");
        walletRules(document.getElementById("dc-post-wallet"), String(b.data("in")) === "1", b.data("party") === "customer");
        $("#dc-post-modal").modal("show");
    });

    // History filter: Type, Party, Posted and the dates filter at once.
    $(".dc-filter").on("change", "select, input[type=date]", function () { this.form.submit(); });

    // Search: instant, while typing (no reload); the totals follow the rows shown.
    var rows = $("#dc-list tbody tr.dc-row");
    rows.each(function () { this.dataset.text = $(this).text().replace(/\s+/g, " ").toLowerCase(); });
    function search() {
        var words = $.trim($("#dc-search").val()).toLowerCase().split(/\s+/).filter(Boolean), sums = {}, shown = 0, sl = 0;
        kinds.forEach(function (k) { sums[k] = 0; });
        rows.each(function () {
            var text = this.dataset.text, ok = words.every(function (w) { return text.indexOf(w) !== -1; });
            this.style.display = ok ? "" : "none";
            if (!ok) return;
            shown++;
            this.cells[0].textContent = ++sl;
            sums[this.dataset.type] = (sums[this.dataset.type] || 0) + (parseFloat(this.dataset.amount) || 0);
        });
        $("#dc-no-match").toggle(rows.length > 0 && shown === 0);
        kinds.forEach(function (k) { $("#dc-sum-" + k + ", #dc-foot-" + k).text(money(sums[k])); });
    }
    $("#dc-search").on("input", search).on("keydown", function (e) { if (e.key === "Enter") e.preventDefault(); });
})(jQuery);
</script>';
require_once '../includes/footer.php';
