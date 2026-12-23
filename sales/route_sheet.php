<?php
// Route Sales → one route sheet: what the SR took (Phase 1 / Phase 2, in Ctn + Pcs), the invoices
// made from it (during the day, or entered in the evening from the SR's orders), the return and
// damage counted in the evening, and the settlement (commission %, expenses, cash handed over).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/route_sales_helper.php';
require_once '../includes/fifo_inventory_helper.php';
require_once '../includes/wallet_helper.php';
require_once '../includes/transaction_helper.php';
require_once '../includes/product_category_helper.php';
require_once '../includes/pending_invoice_stock_helper.php';
require_once '../includes/service_warranty_helper.php';
require_once '../includes/negative_stock_helper.php';

$user_id = (int)$_SESSION['user_id'];
if (!route_sales_enabled($conn, $user_id) || is_agent_user()) {
    header('Location: invoice_list.php');
    exit;
}
route_sales_schema($conn);
ensure_fifo_inventory_tables($conn);
$sheet_id = (int)($_GET['id'] ?? $_POST['sheet_id'] ?? 0);
$sheet = route_sheet_get($conn, $user_id, $sheet_id);
if (!$sheet) {
    header('Location: route_sheets.php');
    exit;
}
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$money = static fn($v) => number_format((float)$v, 2);
$open = $sheet['status'] === 'open';
$error = '';
$action = (string)($_POST['action'] ?? '');
$qty_of = static function ($ctn, $pcs, $pack) {
    $ctn = max(0, (int)$ctn); $pcs = max(0, (int)$pcs);
    return ($pack > 1 ? $ctn * $pack : 0) + $pcs;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $action !== '') {
    try {
        if ($action === 'save_lines' || $action === 'settle') {
            if (!$open) throw new RuntimeException('This sheet is already settled.');
            // Save what was taken, returned and damaged (in pieces).
            $packs = [];
            $result = mysqli_query($conn, 'SELECT id, sale_price, COALESCE(package_size,0) package_size FROM products WHERE user_id=' . $user_id);
            while ($result && ($p = mysqli_fetch_assoc($result))) $packs[(int)$p['id']] = $p;
            // What is out with the SR (taken − invoiced) must be in the branch's stock, unless the
            // product may be sold at zero stock (Super Admin setting; not for serial products).
            $GLOBALS['route_sheet_current'] = $sheet_id;
            $GLOBALS['stock_wallet_branch_id'] = (int)$sheet['branch_id'];
            $invoiced_now = route_sheet_invoiced($conn, $sheet_id);
            mysqli_begin_transaction($conn);
            foreach ((array)($_POST['line'] ?? []) as $pid => $in) {
                $pid = (int)$pid;
                if (!isset($packs[$pid]) || !is_array($in)) continue;
                $pack = (int)$packs[$pid]['package_size'];
                if (isset($in['pack']) && is_numeric($in['pack']) && (int)$in['pack'] >= 0 && (int)$in['pack'] !== $pack) {
                    // Package size (pieces in one carton) typed on the sheet is saved on the product.
                    $pack = min(100000, (int)$in['pack']);
                    mysqli_query($conn, 'UPDATE products SET package_size=' . ($pack > 0 ? $pack : 'NULL') . ' WHERE id=' . $pid . ' AND user_id=' . $user_id);
                }
                $p1 = $qty_of($in['p1c'] ?? 0, $in['p1p'] ?? 0, $pack);
                $p2 = $qty_of($in['p2c'] ?? 0, $in['p2p'] ?? 0, $pack);
                $ret = $qty_of($in['rc'] ?? 0, $in['rp'] ?? 0, $pack);
                $dmg = $qty_of($in['dc'] ?? 0, $in['dp'] ?? 0, $pack);
                $exists = mysqli_fetch_row(mysqli_query($conn, 'SELECT id FROM route_sheet_lines WHERE sheet_id=' . $sheet_id . ' AND product_id=' . $pid));
                if ($p1 + $p2 + $ret + $dmg === 0) {
                    if ($exists) mysqli_query($conn, 'DELETE FROM route_sheet_lines WHERE id=' . (int)$exists[0]);
                    continue;
                }
                if ($ret + $dmg > $p1 + $p2) throw new RuntimeException('Return and damage cannot be more than what was taken (product #' . $pid . ').');
                $out_now = $p1 + $p2 - (int)($invoiced_now[$pid]['qty'] ?? 0);
                if ($out_now > 0 && !negative_stock_product_allowed($conn, $user_id, $pid)) {
                    $snap = product_stock_snapshot_for_invoice($conn, $user_id, $pid, 0, '');
                    if ($snap && $snap['is_stock_product'] && $out_now > (float)$snap['available_stock'] + 0.0001) {
                        throw new RuntimeException('Not enough stock for ' . $snap['product_name'] . '. Available: ' . (float)$snap['available_stock'] . ', taken on this sheet: ' . $out_now . '.');
                    }
                }
                $rate = isset($in['rate']) && is_numeric($in['rate']) && (float)$in['rate'] >= 0 ? round((float)$in['rate'], 2) : null;
                if ($exists) {
                    mysqli_query($conn, "UPDATE route_sheet_lines SET phase1_qty={$p1}, phase2_qty={$p2}, return_qty={$ret}, damage_qty={$dmg}" . ($rate !== null ? ", rate={$rate}" : '') . ' WHERE id=' . (int)$exists[0]);
                } else {
                    if ($rate === null) $rate = (float)$packs[$pid]['sale_price'];
                    mysqli_query($conn, "INSERT INTO route_sheet_lines (sheet_id, product_id, phase1_qty, phase2_qty, return_qty, damage_qty, rate) VALUES ({$sheet_id}, {$pid}, {$p1}, {$p2}, {$ret}, {$dmg}, {$rate})");
                }
            }
            // The lines are kept even if the settlement below cannot be done.
            mysqli_commit($conn);
            if ($action === 'save_lines') {
                header('Location: route_sheet.php?id=' . $sheet_id . '&saved=1');
                exit;
            }
            mysqli_begin_transaction($conn);

            // Settle: every product's invoices must fit in what was sold (taken − return − damage).
            $rows = route_sheet_rows($conn, $user_id, $sheet);
            $wallet_id = (int)($_POST['wallet_id'] ?? 0);
            if ($wallet_id <= 0 || !mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM wallets WHERE id={$wallet_id} AND user_id={$user_id} AND status='active'"))) throw new RuntimeException('Choose the wallet for the commission, expenses and cash.');
            // Pieces sold but on no shop invoice are sold for cash at the sheet's rate: one invoice
            // (walk-in, paid in full into the wallet) is made for them at settlement.
            $invoice_total = 0.0; $auto_items = []; $auto_total = 0.0;
            foreach ($rows as $row) {
                if ($row['invoiced'] > $row['sold']) throw new RuntimeException($row['product_name'] . ': the invoices (' . $row['invoiced'] . ' pcs) are more than taken − return − damage (' . $row['sold'] . ' pcs). Check the return, damage or the invoices.');
                $invoice_total += $row['invoiced_value'];
                if ($row['shortage'] > 0) {
                    $auto_items[] = ['product_id' => (int)$row['product_id'], 'variant_name' => '', 'qty' => (int)$row['shortage'], 'unit_price' => round((float)$row['rate'], 2)];
                    $auto_total += round($row['shortage'] * $row['rate'], 2);
                }
            }
            $auto_total = round($auto_total, 2);
            $collected = (float)(mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(paid_amount),0) FROM invoices WHERE route_sheet_id={$sheet_id} AND COALESCE(accounting_status,'posted')='posted'"))[0] ?? 0);
            $pct = max(0, min(100, round((float)($_POST['commission_pct'] ?? 0), 2)));
            // Commission on the whole day's sale (shop invoices + the pieces sold without one).
            $commission = round(($invoice_total + $auto_total) * $pct / 100, 2);
            $expenses = [];
            foreach ((array)($_POST['expense_title'] ?? []) as $i => $title) {
                $title = trim(mb_substr((string)$title, 0, 150));
                $amount = round((float)($_POST['expense_amount'][$i] ?? 0), 2);
                if ($title !== '' && $amount > 0) $expenses[] = [$title, $amount];
            }
            $expense_total = array_sum(array_column($expenses, 1));
            $expected = round($collected + $auto_total - $commission - $expense_total, 2);
            $handed = max(0, round((float)($_POST['cash_handed'] ?? max(0, $expected)), 2));
            $cash_short = max(0, round($expected - $handed, 2));
            $branch = (int)$sheet['branch_id'];
            $sr = (int)$sheet['sr_staff_id'];
            $label = 'Distribution Sheet ' . $sheet['sheet_no'] . ' — ' . ($sheet['sr_name'] ?? 'SR');

            if ($auto_items) {
                // The sheet's own reserve does not count against its invoice.
                $GLOBALS['route_sheet_current'] = $sheet_id;
                $auto = sw_post_invoice($conn, $user_id, $branch, [
                    'customer_id' => 0,
                    'customer_name' => 'Instant Customer',
                    'items' => $auto_items,
                    'paid_cash' => $auto_total,
                    'wallet_id' => $wallet_id,
                    'note' => $label . ' — sold without shop invoice',
                    'allow_negative' => true,
                ]);
                $stmt = mysqli_prepare($conn, 'UPDATE invoices SET route_sheet_id=?, invoice_date=? WHERE id=? AND user_id=?');
                $sheet_date = (string)$sheet['sheet_date'];
                mysqli_stmt_bind_param($stmt, 'isii', $sheet_id, $sheet_date, $auto['invoice_id'], $user_id);
                mysqli_stmt_execute($stmt);
            }
            // Damage leaves the stock (its cost is kept on the line).
            foreach ($rows as $row) {
                if (!$row['has_line']) continue;
                $cost = route_sales_write_off($conn, $user_id, $branch, $row['product_id'], $row['damage']);
                mysqli_query($conn, 'UPDATE route_sheet_lines SET shortage_qty=0, writeoff_cost=' . round($cost, 2) . ' WHERE sheet_id=' . $sheet_id . ' AND product_id=' . (int)$row['product_id']);
            }
            if ($commission > 0) route_sales_expense($conn, $user_id, $branch, $wallet_id, 'Wholesale Commission', $commission, $label . ' — commission ' . $pct . '%', $sr, $sheet_id);
            mysqli_query($conn, 'DELETE FROM route_sheet_expenses WHERE sheet_id=' . $sheet_id);
            foreach ($expenses as [$title, $amount]) {
                $expense_id = route_sales_expense($conn, $user_id, $branch, $wallet_id, 'Wholesale Expense', $amount, $label . ' — ' . $title, $sr, $sheet_id);
                $stmt = mysqli_prepare($conn, 'INSERT INTO route_sheet_expenses (sheet_id, title, amount, expense_id) VALUES (?, ?, ?, ?)');
                mysqli_stmt_bind_param($stmt, 'isdi', $sheet_id, $title, $amount, $expense_id);
                mysqli_stmt_execute($stmt);
            }
            // Money the SR did not hand over: out of the wallet now (it was counted in), owed by the SR.
            if ($cash_short > 0) route_sales_expense($conn, $user_id, $branch, $wallet_id, 'Wholesale Shortage', $cash_short, $label . ' — cash not handed over', $sr, $sheet_id);
            $shortage_value = 0.0;
            $sr_due = $cash_short;
            $invoice_total = round($invoice_total + $auto_total, 2);
            $collected = round($collected + $auto_total, 2);
            $sale_value = $invoice_total;
            $notes = trim(mb_substr((string)($_POST['notes'] ?? ''), 0, 1000));
            $stmt = mysqli_prepare($conn, "UPDATE route_sheets SET status='settled', commission_pct=?, commission_amount=?, expense_total=?, sale_value=?, invoice_total=?, collected_amount=?, cash_short=?, shortage_value=?, sr_due=?, wallet_id=?, notes=?, settled_at=NOW() WHERE id=? AND user_id=? AND status='open'");
            mysqli_stmt_bind_param($stmt, 'dddddddddisii', $pct, $commission, $expense_total, $sale_value, $invoice_total, $collected, $cash_short, $shortage_value, $sr_due, $wallet_id, $notes, $sheet_id, $user_id);
            mysqli_stmt_execute($stmt);
            if (mysqli_stmt_affected_rows($stmt) !== 1) throw new RuntimeException('The sheet could not be settled.');
            mysqli_commit($conn);
            header('Location: route_sheet.php?id=' . $sheet_id . '&settled=1');
            exit;
        }

        if ($action === 'receive_due') {
            if ($open) throw new RuntimeException('Settle the sheet first.');
            $amount = round((float)($_POST['amount'] ?? 0), 2);
            $left = round((float)$sheet['sr_due'] - (float)$sheet['sr_due_paid'], 2);
            $wallet_id = (int)($_POST['wallet_id'] ?? 0);
            if ($amount <= 0 || $amount > $left + 0.009) throw new RuntimeException('Enter an amount up to the SR due (' . $money($left) . ').');
            if (!mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM wallets WHERE id={$wallet_id} AND user_id={$user_id} AND status='active'"))) throw new RuntimeException('Choose a wallet.');
            mysqli_begin_transaction($conn);
            $txn_no = generate_short_unique_txn_no($conn, 'IN', 'money_ins');
            $note = 'Distribution Sheet ' . $sheet['sheet_no'] . ' — SR due received from ' . ($sheet['sr_name'] ?? 'SR');
            $date = date('Y-m-d'); $now = date('Y-m-d H:i:s'); $branch = (int)$sheet['branch_id'];
            $stmt = mysqli_prepare($conn, "INSERT INTO money_ins (txn_no, user_id, branch_id, wallet_id, txn_date, amount, reference, note, approval_status, created_by, approved_by, approved_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'approved', ?, ?, ?)");
            $ref = $sheet['sheet_no'];
            mysqli_stmt_bind_param($stmt, 'siiisdssiis', $txn_no, $user_id, $branch, $wallet_id, $date, $amount, $ref, $note, $user_id, $user_id, $now);
            mysqli_stmt_execute($stmt);
            $money_in_id = (int)mysqli_insert_id($conn);
            $type_column = mysqli_query($conn, "SHOW COLUMNS FROM money_ins LIKE 'money_type'");
            if ($type_column && mysqli_num_rows($type_column) > 0) mysqli_query($conn, "UPDATE money_ins SET money_type='other_income' WHERE id={$money_in_id}");
            credit_wallet($conn, $wallet_id, $user_id, $amount);
            record_wallet_transaction($conn, $txn_no, $user_id, $wallet_id, 'money_in', $money_in_id, $amount, $note, $date);
            mysqli_query($conn, "UPDATE route_sheets SET sr_due_paid=sr_due_paid+{$amount} WHERE id={$sheet_id} AND user_id={$user_id}");
            mysqli_commit($conn);
            header('Location: route_sheet.php?id=' . $sheet_id . '&received=1');
            exit;
        }

        if ($action === 'delete') {
            if (!$open) throw new RuntimeException('A settled sheet cannot be deleted.');
            $has_invoice = mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM invoices WHERE route_sheet_id={$sheet_id}"));
            if ((int)($has_invoice[0] ?? 0) > 0) throw new RuntimeException('This sheet has invoices; delete them first.');
            mysqli_query($conn, 'DELETE FROM route_sheet_lines WHERE sheet_id=' . $sheet_id);
            mysqli_query($conn, 'DELETE FROM route_sheets WHERE id=' . $sheet_id . ' AND user_id=' . $user_id);
            header('Location: route_sheets.php');
            exit;
        }
    } catch (Throwable $e) {
        try { mysqli_rollback($conn); } catch (Throwable $ignored) {}
        $error = $e->getMessage();
        $sheet = route_sheet_get($conn, $user_id, $sheet_id);
        $open = $sheet['status'] === 'open';
    }
}

$rows = route_sheet_rows($conn, $user_id, $sheet);
$invoices = mysqli_fetch_all(mysqli_query($conn, "SELECT id, invoice_no, invoice_date, customer_name, total_amount, paid_amount, due_amount, COALESCE(accounting_status,'posted') accounting_status FROM invoices WHERE route_sheet_id={$sheet_id} AND user_id={$user_id} ORDER BY id"), MYSQLI_ASSOC);
$collected = 0.0; $invoice_total = 0.0;
foreach ($invoices as $inv) if ($inv['accounting_status'] === 'posted') { $collected += (float)$inv['paid_amount']; $invoice_total += (float)$inv['total_amount']; }
$sheet_expenses = mysqli_fetch_all(mysqli_query($conn, 'SELECT title, amount FROM route_sheet_expenses WHERE sheet_id=' . $sheet_id . ' ORDER BY id'), MYSQLI_ASSOC);
$GLOBALS['stock_wallet_branch_id'] = (int)$sheet['branch_id'];
$wallets = mysqli_fetch_all(active_wallets_result($conn, $user_id), MYSQLI_ASSOC);
$day = date('l', strtotime((string)$sheet['sheet_date']));

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
$cp = static function ($name, $qty, $pack, $disabled) use ($h) {
    [$c, $p] = route_split($qty, $pack);
    // Ctn + Pcs are always shown; Ctn works once the product has a package size (> 1 pcs per carton).
    $c_dis = $disabled !== '' || $pack <= 1 ? ' disabled' : '';
    return '<div class="rs-cp"><input type="number" min="0" step="1" class="form-control form-control-sm rs-in rs-ctn" name="' . $name . 'c]" value="' . ($c ?: '') . '" placeholder="Ctn"' . $c_dis . '>'
        . '<input type="number" min="0" step="1" class="form-control form-control-sm rs-in" name="' . $name . 'p]" value="' . ($p ?: '') . '" placeholder="Pcs"' . $disabled . '></div>';
};
?>
<style>
.rs-table td,.rs-table th{vertical-align:middle;padding:.12rem .3rem;font-size:.85rem;line-height:1.2}
.rs-table .form-control-sm{height:24px;padding:.05rem .3rem;font-size:.85rem}
.rs-table td,.rs-table th{width:1%}
.rs-table .rs-prod{width:auto;min-width:110px}
.rs-table th{white-space:nowrap;text-align:center}
.rs-cp{display:flex;gap:2px}
.rs-cp .form-control{width:44px;text-align:right}
.rs-table input[type=number]{-moz-appearance:textfield}.rs-table input[type=number]::-webkit-inner-spin-button,.rs-table input[type=number]::-webkit-outer-spin-button{-webkit-appearance:none;margin:0}
.rs-cp .rs-ctn:disabled{background:#f1f3f5}
.rs-table .rs-pack{width:50px;text-align:right;margin:auto}
.rs-table .rs-rate{width:70px;text-align:right;margin-left:auto}
.rs-table thead tr.rs-sub th{font-size:.72rem;font-weight:500;color:#6c757d;padding:.1rem .35rem}
.rs-table .rs-num{text-align:right;white-space:nowrap}
.rs-table tr.rs-empty{color:#8a8f98}
.rs-short{color:#dc3545;font-weight:700}
@media (max-width:991px){.rs-wrap{overflow-x:auto}}
.rs-head dt{font-weight:600;color:#6c757d;font-size:.8rem}
.rs-head dd{margin-bottom:.3rem}
</style>
<section class="content pt-3"><div class="container-fluid">
<?php if ($error !== '') { ?><div class="alert alert-danger"><?= $h($error) ?></div><?php } ?>
<?php if (isset($_GET['saved'])) { ?><div class="alert alert-success py-2">Sheet saved.</div><?php } ?>
<?php if (isset($_GET['settled'])) { ?><div class="alert alert-success py-2">Sheet settled.</div><?php } ?>
<?php if (isset($_GET['received'])) { ?><div class="alert alert-success py-2">SR due received.</div><?php } ?>

<div class="card"><div class="card-header d-flex flex-wrap align-items-center" style="gap:.5rem">
    <h3 class="card-title mb-0"><i class="fas fa-truck mr-1"></i>Distribution Sheet <?= $h($sheet['sheet_no']) ?> <?= $open ? '<span class="badge badge-warning">Open</span>' : '<span class="badge badge-success">Settled</span>' ?></h3>
    <div class="ml-auto d-flex flex-wrap" style="gap:.4rem">
        <?php if ($open) { ?><a class="btn btn-sm btn-success" href="create_invoice.php?route_sheet=<?= $sheet_id ?>"><i class="fas fa-plus mr-1"></i>Add Invoice</a><?php } ?>
        <a class="btn btn-sm btn-outline-secondary" target="_blank" href="route_sheet_print.php?id=<?= $sheet_id ?>"><i class="fas fa-print mr-1"></i>Print</a>
        <a class="btn btn-sm btn-light" href="route_sheets.php"><i class="fas fa-list mr-1"></i>All Sheets</a>
    </div>
</div><div class="card-body pb-1">
    <dl class="row rs-head mb-0">
        <div class="col-6 col-md-2"><dt>Date</dt><dd><?= $h(date('d-m-Y', strtotime((string)$sheet['sheet_date']))) ?> (<?= $h($day) ?>)</dd></div>
        <div class="col-6 col-md-3"><dt>SR</dt><dd><?= $h($sheet['sr_name'] ?? '-') ?></dd></div>
        <div class="col-6 col-md-2"><dt>Driver</dt><dd><?= $h($sheet['driver_name'] ?? '-') ?></dd></div>
        <div class="col-6 col-md-3"><dt>Area / Route</dt><dd><?= $h($sheet['route_name'] ?: '-') ?></dd></div>
        <div class="col-6 col-md-2"><dt>Branch</dt><dd><?= $h($sheet['branch_name']) ?></dd></div>
    </dl>
</div></div>

<form method="post" id="rs-form">
<input type="hidden" name="stock_csrf" value="<?= $h(stock_csrf_token()) ?>">
<input type="hidden" name="sheet_id" value="<?= $sheet_id ?>">
<div class="card"><div class="card-header d-flex flex-wrap align-items-center" style="gap:.5rem">
    <div class="ml-auto d-flex flex-wrap align-items-center" style="gap:.4rem">
        <div class="custom-control custom-switch"><input type="checkbox" class="custom-control-input" id="rs-only"<?= $open ? '' : ' checked' ?>><label class="custom-control-label" for="rs-only">Only on this sheet</label></div>
    </div>
</div><div class="card-body p-0"><div class="rs-wrap">
<table class="table table-bordered table-sm mb-0 rs-table">
    <thead class="thead-light"><tr>
        <th rowspan="2">No.</th><th rowspan="2" class="text-left rs-prod">Product</th><th>Package<br>Size</th><th>Phase 1</th><th>Phase 2</th><th>Return</th><th>Damage</th><th>Sold</th><th>Rate</th><th>Total</th>
    </tr><tr class="rs-sub">
        <th>Pcs / Ctn</th><th>Ctn · Pcs</th><th>Ctn · Pcs</th><th>Ctn · Pcs</th><th>Ctn · Pcs</th><th>Pcs</th><th>Per Pcs</th><th>Taka</th>
    </tr></thead>
    <tbody>
    <?php $dis = $open ? '' : ' disabled'; $n = 0; foreach ($rows as $row) { $n++; $on_sheet = $row['issued'] > 0 || $row['invoiced'] > 0; ?>
    <tr class="rs-row<?= $on_sheet ? '' : ' rs-empty' ?>" data-invoiced="<?= (int)$row['invoiced'] ?>" data-free="<?= (int)$row['free'] ?>" data-name="<?= $h(mb_strtolower($row['product_name'] . ' ' . $row['sku'])) ?>" data-on="<?= $on_sheet ? 1 : 0 ?>">
        <td class="text-center"><?= $n ?></td>
        <td class="rs-prod"><?= $h($row['product_name']) ?><?php if ($row['free'] > 0) { ?><br><small class="text-info">Free: <?= $h(route_ctn_pcs($row['free'], $row['pack'])) ?></small><?php } ?></td>
        <td class="text-center"><input type="number" min="0" step="1" class="form-control form-control-sm rs-in rs-pack" name="line[<?= (int)$row['product_id'] ?>][pack]" value="<?= $row['pack'] > 0 ? (int)$row['pack'] : '' ?>" placeholder="Pcs"<?= $dis ?>></td>
        <td><?= $cp('line[' . $row['product_id'] . '][p1', $row['phase1'], $row['pack'], $dis) ?></td>
        <td><?= $cp('line[' . $row['product_id'] . '][p2', $row['phase2'], $row['pack'], $dis) ?></td>
        <td><?= $cp('line[' . $row['product_id'] . '][r', $row['return'], $row['pack'], $dis) ?></td>
        <td><?= $cp('line[' . $row['product_id'] . '][d', $row['damage'], $row['pack'], $dis) ?></td>
        <td class="rs-num rs-sold"></td>
        <td class="text-right"><input type="number" min="0" step="0.01" class="form-control form-control-sm rs-in rs-rate" name="line[<?= (int)$row['product_id'] ?>][rate]" value="<?= $h(rtrim(rtrim(number_format((float)$row['rate'], 2, '.', ''), '0'), '.')) ?>"<?= $dis ?>></td>
        <td class="rs-num rs-value"></td>
    </tr>
    <?php } ?>
    </tbody>
    <tfoot><tr class="font-weight-bold"><td colspan="9" class="text-right">Total Taka ((sold − free) × rate)</td><td class="rs-num" id="rs-total-value"></td></tr></tfoot>
</table>
</div></div>
<?php // Save first (Enter saves), Delete beside it, both on the left. ?>
<?php if ($open) { ?><div class="card-footer d-flex flex-wrap" style="gap:.5rem"><button class="btn btn-primary" name="action" value="save_lines"><i class="fas fa-save mr-1"></i>Save Sheet</button>
<?php if (!$invoices) { ?><button class="btn btn-outline-danger px-2" name="action" value="delete" title="Delete Sheet" onclick="return confirm('Delete this distribution sheet?');"><i class="fas fa-trash mr-1"></i>Delete</button><?php } ?></div><?php } ?>
</div>

<div class="row">
<div class="col-lg-7">
    <div class="card"><div class="card-header"><h3 class="card-title">Invoices on this sheet (<?= count($invoices) ?>)</h3></div><div class="card-body p-0"><div class="table-responsive">
        <table class="table table-sm table-striped mb-0"><thead><tr><th>Invoice</th><th>Shop / Customer</th><th class="text-right">Total</th><th class="text-right">Paid</th><th class="text-right">Due</th></tr></thead><tbody>
        <?php foreach ($invoices as $inv) { ?><tr><td><a target="_blank" href="print_invoice.php?id=<?= (int)$inv['id'] ?>"><?= $h($inv['invoice_no']) ?></a><?= $inv['accounting_status'] !== 'posted' ? ' <span class="badge badge-secondary">Pending</span>' : '' ?></td><td><?= $h($inv['customer_name'] ?: 'Instant Customer') ?></td><td class="text-right"><?= $money($inv['total_amount']) ?></td><td class="text-right"><?= $money($inv['paid_amount']) ?></td><td class="text-right"><?= $money($inv['due_amount']) ?></td></tr><?php } ?>
        <?php if (!$invoices) { ?><tr><td colspan="5" class="text-center text-muted">No invoices yet<?= $open ? ' — use Add Invoice.' : '.' ?></td></tr><?php } ?>
        </tbody><tfoot><tr class="font-weight-bold"><td colspan="2" class="text-right">Total</td><td class="text-right"><?= $money($invoice_total) ?></td><td class="text-right"><?= $money($collected) ?></td><td class="text-right"><?= $money($invoice_total - $collected) ?></td></tr></tfoot></table>
    </div></div></div>
</div>
<div class="col-lg-5">
    <div class="card"><div class="card-header"><h3 class="card-title">Settlement</h3></div><div class="card-body">
    <?php if ($open) { ?>
        <div class="form-row">
            <div class="form-group col-md-4"><label for="rs-pct">Commission %</label><input id="rs-pct" type="number" step="0.01" min="0" max="100" name="commission_pct" class="form-control" value="0"></div>
            <div class="form-group col-md-8"><label for="rs-wallet">Wallet <small class="text-muted">(commission, expenses, cash)</small></label><select id="rs-wallet" name="wallet_id" class="form-control"><?php foreach ($wallets as $w) { ?><option value="<?= (int)$w['id'] ?>" <?= (int)$w['is_system'] === 1 ? 'selected' : '' ?>><?= $h($w['wallet_name']) ?></option><?php } ?></select></div>
        </div>
        <label class="mb-1">Expenses <small class="text-muted">(fuel, food …)</small></label>
        <div id="rs-expenses"><?php for ($i = 0; $i < 3; $i++) { ?><div class="form-row mb-1"><div class="col-8"><input name="expense_title[]" class="form-control form-control-sm" placeholder="Expense"></div><div class="col-4"><input name="expense_amount[]" type="number" step="0.01" min="0" class="form-control form-control-sm rs-exp" placeholder="Amount"></div></div><?php } ?></div>
        <table class="table table-sm mt-2 mb-2">
            <tr><td>Invoices total</td><td class="text-right"><?= $money($invoice_total) ?></td></tr>
            <tr><td>Collected from shops (paid on invoices)</td><td class="text-right" id="rs-collected" data-v="<?= $h($collected) ?>"><?= $money($collected) ?></td></tr>
            <tr><td>Sold without invoice <small class="text-muted">(an invoice is made on settle)</small></td><td class="text-right" id="rs-short-value">0.00</td></tr>
            <tr><td>Commission</td><td class="text-right" id="rs-commission" data-total="<?= $h($invoice_total) ?>">0.00</td></tr>
            <tr><td>Expenses</td><td class="text-right" id="rs-expense-total">0.00</td></tr>
            <tr class="font-weight-bold"><td id="rs-net-label">Net cash the SR should hand over</td><td class="text-right" id="rs-net">0.00</td></tr>

        </table>
        <div class="form-row">
            <div class="form-group col-md-6"><label for="rs-handed">Cash handed over</label><input id="rs-handed" type="number" step="0.01" min="0" name="cash_handed" class="form-control"></div>
            <div class="form-group col-md-6"><label for="rs-notes">Note</label><input id="rs-notes" name="notes" class="form-control" maxlength="1000"></div>
        </div>
        <button class="btn btn-success btn-block" name="action" value="settle" onclick="return confirm('Settle this sheet? Pieces sold without a shop invoice get one invoice at the sheet rate, damage leaves the stock, and commission / expenses are paid from the wallet. A settled sheet cannot be changed.');"><i class="fas fa-check-circle mr-1"></i>Save &amp; Settle</button>
    <?php } else { $due_left = (float)$sheet['sr_due'] - (float)$sheet['sr_due_paid']; ?>
        <table class="table table-sm mb-2">
            <tr><td>Invoices total</td><td class="text-right"><?= $money($sheet['invoice_total']) ?></td></tr>
            <tr><td>Collected from shops</td><td class="text-right"><?= $money($sheet['collected_amount']) ?></td></tr>
            <tr><td>Commission (<?= $h((float)$sheet['commission_pct']) ?>%)</td><td class="text-right"><?= $money($sheet['commission_amount']) ?></td></tr>
            <?php foreach ($sheet_expenses as $exp) { ?><tr><td>Expense: <?= $h($exp['title']) ?></td><td class="text-right"><?= $money($exp['amount']) ?></td></tr><?php } ?>
            <tr><td>Cash not handed over</td><td class="text-right"><?= $money($sheet['cash_short']) ?></td></tr>
            <?php if ((float)$sheet['shortage_value'] > 0) { ?><tr><td>Short pieces value</td><td class="text-right"><?= $money($sheet['shortage_value']) ?></td></tr><?php } ?>
            <tr class="font-weight-bold"><td>SR due (received <?= $money($sheet['sr_due_paid']) ?>)</td><td class="text-right <?= $due_left > 0.009 ? 'text-danger' : '' ?>"><?= $money(max(0, $due_left)) ?></td></tr>
        </table>
        <?php if (trim((string)$sheet['notes']) !== '') { ?><p class="small text-muted mb-2">Note: <?= $h($sheet['notes']) ?></p><?php } ?>
    <?php } ?>
    </div></div>
</div>
</div>
</form>

<?php if (!$open && (float)$sheet['sr_due'] - (float)$sheet['sr_due_paid'] > 0.009) { ?>
<div class="card"><div class="card-header"><h3 class="card-title">Receive SR Due</h3></div><div class="card-body">
    <form method="post" class="form-row align-items-end">
        <input type="hidden" name="stock_csrf" value="<?= $h(stock_csrf_token()) ?>">
        <input type="hidden" name="sheet_id" value="<?= $sheet_id ?>">
        <input type="hidden" name="action" value="receive_due">
        <div class="form-group col-md-3"><label for="rs-due-amount">Amount</label><input id="rs-due-amount" type="number" step="0.01" min="0.01" name="amount" class="form-control" value="<?= $h(round((float)$sheet['sr_due'] - (float)$sheet['sr_due_paid'], 2)) ?>"></div>
        <div class="form-group col-md-4"><label for="rs-due-wallet">Into wallet</label><select id="rs-due-wallet" name="wallet_id" class="form-control"><?php foreach ($wallets as $w) { ?><option value="<?= (int)$w['id'] ?>"><?= $h($w['wallet_name']) ?></option><?php } ?></select></div>
        <div class="form-group col-md-3"><button class="btn btn-primary btn-block"><i class="fas fa-hand-holding-usd mr-1"></i>Receive</button></div>
    </form>
</div></div>
<?php } ?>
</div></section>
<script>
document.addEventListener('DOMContentLoaded', function () {
    // The saved / settled / received message shows once: a reload of the page does not bring it back.
    if (/[?&](saved|settled|received)=/.test(location.search) && window.history.replaceState) history.replaceState(null, '', 'route_sheet.php?id=<?= $sheet_id ?>' + location.hash);
    var rows = document.querySelectorAll('.rs-row');
    var num = function (el) { return el ? (parseInt(el.value, 10) || 0) : 0; };
    var fmt = function (v) { return Number(v).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}); };
    var cp = function (q, pack) { if (!q) return '0 Pcs'; var s = q < 0 ? '-' : ''; q = Math.abs(q); if (pack <= 1) return s + q + ' Pcs'; var c = Math.floor(q / pack), p = q % pack; return s + (c ? c + ' Ctn' + (p ? ' ' + p + ' Pcs' : '') : p + ' Pcs'); };
    var packOf = function (row) { return num(row.querySelector('.rs-pack')); };
    var qty = function (row, key) { var pack = packOf(row); var c = row.querySelector('[name$="[' + key + 'c]"]'), p = row.querySelector('[name$="[' + key + 'p]"]'); return (pack > 1 ? num(c) * pack : 0) + num(p); };
    var keys = ['p1', 'p2', 'r', 'd'];
    function calc() {
        var total = 0, shortValue = 0;
        rows.forEach(function (row) {
            var pack = packOf(row), inv = parseInt(row.dataset.invoiced, 10) || 0, rate = parseFloat((row.querySelector('.rs-rate') || {}).value) || 0;
            keys.forEach(function (k) {
                var c = row.querySelector('[name$="[' + k + 'c]"]');
                if (c && !row.querySelector('.rs-pack').disabled) c.disabled = pack <= 1;
            });
            var issued = qty(row, 'p1') + qty(row, 'p2'), ret = qty(row, 'r'), dmg = qty(row, 'd');
            var sold = issued - ret - dmg, left = issued - inv, short = Math.max(0, sold - inv);
            var sc2 = row.querySelector('.rs-sold'); sc2.textContent = issued ? cp(sold, pack) : '-'; sc2.title = issued && pack > 1 ? sold + ' Pcs' : '';
            row.querySelector('.rs-sold').classList.toggle('rs-short', inv > sold);
            // Value: what is sold for money (free pieces are worth nothing).
            var paid = Math.max(0, sold - (parseInt(row.dataset.free, 10) || 0));
            row.querySelector('.rs-value').textContent = issued ? fmt(paid * rate) : '-';
            total += paid * rate; shortValue += short * rate;
            row.dataset.on = (issued || inv) ? 1 : 0;
        });
        document.getElementById('rs-total-value').textContent = fmt(total);
        var sv = document.getElementById('rs-short-value'); if (sv) sv.textContent = fmt(shortValue);
        var comm = document.getElementById('rs-commission');
        if (comm) {
            var pct = parseFloat(document.getElementById('rs-pct').value) || 0, commission = Math.round((parseFloat(comm.dataset.total) + shortValue) * pct) / 100;
            var exp = 0; document.querySelectorAll('.rs-exp').forEach(function (e) { exp += parseFloat(e.value) || 0; });
            var net = (parseFloat(document.getElementById('rs-collected').dataset.v) || 0) + shortValue - commission - exp;
            comm.textContent = fmt(commission); document.getElementById('rs-expense-total').textContent = fmt(exp); document.getElementById('rs-net').textContent = fmt(net);
            // Expenses more than collected: the SR paid from own pocket, so hands over nothing and is paid back.
            document.getElementById('rs-net-label').textContent = net < 0 ? 'SR spent more than collected — pay back to SR' : 'Net cash the SR should hand over';
            if (net < 0) document.getElementById('rs-net').textContent = fmt(-net);
            var handed = document.getElementById('rs-handed'); if (handed && !handed.dataset.touched) handed.value = Math.max(0, net).toFixed(2);
        }
    }
    function filter() {
        var only = document.getElementById('rs-only').checked;
        rows.forEach(function (row) { row.style.display = (only && row.dataset.on !== '1') ? 'none' : ''; });
    }
    document.getElementById('rs-form').addEventListener('input', function (e) { if (e.target.id === 'rs-handed') e.target.dataset.touched = 1; calc(); });
    document.getElementById('rs-only').addEventListener('change', filter);
    calc(); filter();
});
</script>
<?php require_once '../includes/footer.php'; ?>
