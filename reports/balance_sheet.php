<?php
// Balance Sheet: the business today, for the whole company (all branches).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/branch_context_helper.php';
require_once '../includes/balance_sheet_helper.php';

balance_sheet_require_access($conn);
balance_sheet_schema($conn);

$user_id = (int)$_SESSION['user_id'];
$can_modify = is_admin_user();
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_modify) {
    if (empty($_SESSION['accounts_token']) || !hash_equals((string)$_SESSION['accounts_token'], (string)($_POST['token'] ?? ''))) {
        $message = 'Please reload the page and try again.';
    } else {
        $date = (string)($_POST['start_date'] ?? '');
        $parsed = DateTime::createFromFormat('!Y-m-d', $date);
        if ($date !== '' && (!$parsed || $parsed->format('Y-m-d') !== $date)) {
            $message = 'Enter a valid start date.';
        } else {
            balance_sheet_save_start_date($conn, $user_id, $date);
            header('Location: balance_sheet.php?saved=1');
            exit;
        }
    }
}
if (empty($_SESSION['accounts_token'])) $_SESSION['accounts_token'] = bin2hex(random_bytes(32));
$token = $_SESSION['accounts_token'];

$d = balance_sheet_data($conn, $user_id);
$a = $d['assets']; $l = $d['liabilities']; $e = $d['equity']; $p = $d['profit'];
$company = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT name, address, phone FROM users WHERE id=' . $user_id)) ?: [];
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$money = static fn($v) => number_format((float)$v, 2);
$signed = static fn($v) => ((float)$v < 0 ? '(' . number_format(abs((float)$v), 2) . ')' : number_format((float)$v, 2));
$total_right = $l['total'] + $e['total'];
$balanced = abs($d['difference']) < 0.01;

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<section class="content"><div class="container-fluid">

<div class="card report-filter"><div class="card-header"><h3 class="card-title"><i class="fas fa-balance-scale mr-2"></i>Balance Sheet</h3>
    <div class="card-tools"><button type="button" onclick="window.print()" class="btn btn-sm btn-info"><i class="fas fa-print mr-1"></i>Print</button></div></div>
<div class="card-body">
    <?php if (isset($_GET['saved'])) { ?><div class="alert alert-success py-2">Business start date saved.</div><?php } ?>
    <?php if ($message !== '') { ?><div class="alert alert-danger py-2"><?= $h($message) ?></div><?php } ?>
    <div class="row align-items-end">
        <div class="col-md-7">
            <p class="mb-1">Position of the whole business <strong>today, <?= $h(app_date($d['date'])) ?></strong> (all branches together).</p>
            <p class="small text-muted mb-md-0">Business started: <strong><?= $d['start_date'] !== '' ? $h(app_date($d['start_date'])) : 'not set' ?></strong>. Capital Money In up to this date is the starting capital; later capital is shown as capital added.</p>
        </div>
        <?php if ($can_modify) { ?>
        <div class="col-md-5"><form method="post" class="form-inline justify-content-md-end">
            <input type="hidden" name="token" value="<?= $h($token) ?>">
            <label class="mr-2 small" for="start_date">Business start date</label>
            <input id="start_date" type="date" name="start_date" class="form-control form-control-sm mr-2" value="<?= $h($d['start_date']) ?>" max="<?= date('Y-m-d') ?>">
            <button class="btn btn-sm btn-primary">Save</button>
        </form></div>
        <?php } ?>
    </div>
    <div class="mt-2 small"><a href="../accounts/loans.php"><i class="fas fa-hand-holding-usd mr-1"></i>Loans</a> · <a href="../accounts/fixed_assets.php"><i class="fas fa-building mr-1"></i>Fixed Assets</a> · <a href="../moneyin/index.php"><i class="fas fa-donate mr-1"></i>Money In (Capital / Other Income)</a> · <a href="profit_report.php"><i class="fas fa-coins mr-1"></i>Profit Report</a></div>
</div></div>

<div class="report-print-heading d-none">
    <div class="print-company"><?= $h($company['name'] ?? '') ?></div>
    <?php if (!empty($company['address']) || !empty($company['phone'])) { ?><div class="print-company-meta"><?= $h(trim(($company['address'] ?? '') . (!empty($company['phone']) ? ' · ' . $company['phone'] : ''), ' ·')) ?></div><?php } ?>
    <div class="print-title">Balance Sheet as of <?= $h(app_date($d['date'])) ?></div>
    <div class="print-meta">All branches<?= $d['start_date'] !== '' ? ' · Business started ' . $h(app_date($d['start_date'])) : '' ?> · Printed: <?= date('d M Y, h:i A') ?></div>
</div>

<div class="row bs-cards">
    <div class="col-6 col-lg"><div class="small-box bg-secondary"><div class="inner"><h4>BDT <?= $money($e['starting_capital']) ?></h4><p>Started With</p></div></div></div>
    <div class="col-6 col-lg"><div class="small-box bg-primary"><div class="inner"><h4>BDT <?= $money($a['total']) ?></h4><p>Total Assets</p></div></div></div>
    <div class="col-6 col-lg"><div class="small-box bg-danger"><div class="inner"><h4>BDT <?= $money($l['total']) ?></h4><p>Total Liabilities</p></div></div></div>
    <div class="col-6 col-lg"><div class="small-box bg-<?= $p['net_profit'] >= 0 ? 'success' : 'warning' ?>"><div class="inner"><h4>BDT <?= $signed($p['net_profit']) ?></h4><p>Net Profit So Far</p></div></div></div>
    <div class="col-12 col-lg"><div class="small-box bg-info"><div class="inner"><h4>BDT <?= $money($e['total']) ?></h4><p>Owner's Equity Now</p></div></div></div>
</div>

<?php // An unmatched difference shows only as the "Difference (not matched)" line below the table. ?>

<div class="row">
    <div class="col-lg-6">
        <div class="card"><div class="card-header bg-light"><h3 class="card-title font-weight-bold">Assets (what the business has)</h3></div><div class="card-body p-0">
        <table class="table table-sm mb-0 bs-table"><tbody>
            <tr class="bs-group"><td colspan="2">Cash &amp; Bank</td></tr>
            <?php foreach ($a['wallets'] as $wallet) { ?><tr><td class="pl-4"><?= $h($wallet['wallet_name']) ?></td><td class="text-right"><?= $signed($wallet['balance']) ?></td></tr><?php } ?>
            <tr class="bs-sub"><td class="pl-4">Total Cash &amp; Bank</td><td class="text-right"><?= $signed($a['cash']) ?></td></tr>
            <?php if ($d['mode'] === 'stock') { ?><tr><td>Stock (at purchase cost)</td><td class="text-right"><?= $money($a['stock']) ?></td></tr><?php } ?>
            <tr><td>Customer Dues (receivable)</td><td class="text-right"><?= $money($a['receivable']) ?></td></tr>
            <tr class="bs-group"><td colspan="2">Fixed Assets</td></tr>
            <tr><td class="pl-4">Cost</td><td class="text-right"><?= $money($a['fixed_cost']) ?></td></tr>
            <tr><td class="pl-4">Less: Depreciation</td><td class="text-right">(<?= $money($a['fixed_depreciation']) ?>)</td></tr>
            <tr class="bs-sub"><td class="pl-4">Fixed Assets, present value</td><td class="text-right"><?= $money($a['fixed_book']) ?></td></tr>
        </tbody><tfoot><tr class="bs-total"><th>Total Assets</th><th class="text-right">BDT <?= $money($a['total']) ?></th></tr></tfoot></table>
        </div></div>
    </div>
    <div class="col-lg-6">
        <div class="card"><div class="card-header bg-light"><h3 class="card-title font-weight-bold">Liabilities &amp; Owner's Equity</h3></div><div class="card-body p-0">
        <table class="table table-sm mb-0 bs-table"><tbody>
            <tr class="bs-group"><td colspan="2">Liabilities (what the business owes)</td></tr>
            <tr><td class="pl-4">Supplier Dues (payable)</td><td class="text-right"><?= $money($l['supplier_payable']) ?></td></tr>
            <tr><td class="pl-4">Customer Advances</td><td class="text-right"><?= $money($l['customer_advance']) ?></td></tr>
            <?php if ($d['mode'] === 'travel') { ?><tr><td class="pl-4">Agent Commission Payable</td><td class="text-right"><?= $money($l['commission_payable']) ?></td></tr><?php } ?>
            <tr><td class="pl-4">Loans Owed <small class="text-muted">(taken <?= $money($l['loans_taken']) ?> − repaid <?= $money($l['loans_repaid']) ?>)</small></td><td class="text-right"><?= $money($l['loans_owed']) ?></td></tr>
            <tr class="bs-sub"><td class="pl-4">Total Liabilities</td><td class="text-right"><?= $money($l['total']) ?></td></tr>
            <tr class="bs-group"><td colspan="2">Owner's Equity</td></tr>
            <tr><td class="pl-4">Starting Capital</td><td class="text-right"><?= $money($e['starting_capital']) ?></td></tr>
            <tr><td class="pl-4">Add: Capital Added Later</td><td class="text-right"><?= $money($e['capital_added']) ?></td></tr>
            <tr><td class="pl-4">Add: Net Profit So Far</td><td class="text-right"><?= $signed($e['net_profit']) ?></td></tr>
            <tr><td class="pl-4">Less: Owner Withdrawals <small class="text-muted">(Wallet Cash Out)</small></td><td class="text-right">(<?= $money($e['withdrawals']) ?>)</td></tr>
            <tr class="bs-sub"><td class="pl-4">Total Owner's Equity</td><td class="text-right"><?= $signed($e['total']) ?></td></tr>
        </tbody><tfoot>
            <tr class="bs-total"><th>Total Liabilities &amp; Equity</th><th class="text-right">BDT <?= $signed($total_right) ?></th></tr>
            <?php if (!$balanced) { ?><tr class="table-warning"><td>Difference (not matched)</td><td class="text-right font-weight-bold"><?= $signed($d['difference']) ?></td></tr><?php } ?>
        </tfoot></table>
        </div></div>
    </div>
</div>

<div class="row">
    <div class="col-lg-6">
        <div class="card"><div class="card-header"><h3 class="card-title"><i class="fas fa-user-tie mr-1"></i>Capital Statement</h3></div><div class="card-body p-0">
        <table class="table table-sm mb-0 bs-table"><tbody>
            <tr class="bs-group"><td colspan="2">Started With</td></tr>
            <tr><td class="pl-4">Capital Money In <?= $d['start_date'] !== '' ? 'up to ' . $h(app_date($d['start_date'])) : '<small class="text-muted">(set the start date)</small>' ?></td><td class="text-right"><?= $money($e['capital_at_start']) ?></td></tr>
            <?php if ($d['mode'] === 'stock') { ?><tr><td class="pl-4">Opening Stock of products</td><td class="text-right"><?= $money($e['opening_stock']) ?></td></tr><?php } ?>
            <tr><td class="pl-4">Opening Customer Dues</td><td class="text-right"><?= $money($e['opening_customer_dues']) ?></td></tr>
            <?php if (abs((float)($e['opening_vendor_dues'] ?? 0)) > 0.009) { ?><tr><td class="pl-4">Less: Opening <?= $h(supplier_display_text('Supplier')) ?> Dues</td><td class="text-right">-<?= $money($e['opening_vendor_dues']) ?></td></tr><?php } ?>
            <tr><td class="pl-4">Fixed Assets already owned</td><td class="text-right"><?= $money($e['opening_assets']) ?></td></tr>
            <tr class="bs-sub"><td>Starting Capital</td><td class="text-right"><?= $money($e['starting_capital']) ?></td></tr>
            <tr><td>Add: Capital Added Later</td><td class="text-right"><?= $money($e['capital_added']) ?></td></tr>
            <tr><td>Add: Net Profit So Far</td><td class="text-right"><?= $signed($e['net_profit']) ?></td></tr>
            <tr><td>Less: Owner Withdrawals</td><td class="text-right">(<?= $money($e['withdrawals']) ?>)</td></tr>
        </tbody><tfoot><tr class="bs-total"><th>Owner's Equity Now</th><th class="text-right">BDT <?= $signed($e['total']) ?></th></tr></tfoot></table>
        </div></div>
    </div>
    <div class="col-lg-6">
        <div class="card"><div class="card-header"><h3 class="card-title"><i class="fas fa-coins mr-1"></i>Income, Expense &amp; Profit (from the start)</h3></div><div class="card-body p-0">
        <table class="table table-sm mb-0 bs-table"><tbody>
            <tr><td><?= $d['mode'] === 'travel' ? 'Sales (bookings, net of refunds)' : 'Sales (net of returns)' ?></td><td class="text-right"><?= $money($p['sales']) ?></td></tr>
            <?php if ($d['mode'] !== 'general') { ?>
            <tr><td>Less: <?= $d['mode'] === 'travel' ? 'Vendor Cost &amp; Agent Commission' : 'Purchase Price of Goods Sold' ?></td><td class="text-right">(<?= $money($p['cost_of_sales']) ?>)</td></tr>
            <tr class="bs-sub"><td>Gross Profit</td><td class="text-right"><?= $signed($p['gross_profit']) ?></td></tr>
            <?php } ?>
            <tr><td>Less: Expenses<?= $d['mode'] !== 'stock' && $p['unpaid_purchases'] > 0 ? ' <small class="text-muted">(incl. unpaid purchases ' . $money($p['unpaid_purchases']) . ')</small>' : '' ?></td><td class="text-right">(<?= $money($p['expenses']) ?>)</td></tr>
            <tr><td>Less: Staff Costs</td><td class="text-right">(<?= $money($p['staff_costs']) ?>)</td></tr>
            <tr><td>Less: Depreciation of Fixed Assets</td><td class="text-right">(<?= $money($p['depreciation']) ?>)</td></tr>
            <tr><td>Add: Other Income</td><td class="text-right"><?= $money($p['other_income']) ?></td></tr>
        </tbody><tfoot><tr class="bs-total"><th>Net Profit So Far</th><th class="text-right">BDT <?= $signed($p['net_profit']) ?></th></tr></tfoot></table>
        <div class="small text-muted p-2"><?= $d['mode'] === 'stock' ? 'Supplier / purchase payments are not expenses here: that stock is counted through its purchase price when sold.' : ($d['mode'] === 'travel' ? 'Vendor bills of bookings are not expenses here: the vendor cost of each booking is counted instead. Other purchases are expenses, including those not yet paid.' : 'Purchases are counted as expenses, including those not yet paid.') ?> For a date range, use the <a href="profit_report.php">Profit Report</a>.</div>
        </div></div>
    </div>
</div>

</div></section>
<?php
$page_script = '<style>
.bs-cards .small-box h4{font-size:1.3rem;font-weight:700;margin:0}.bs-cards .small-box p{margin:4px 0 0}
.bs-table td,.bs-table th{padding:.4rem .75rem}
.bs-table .bs-group td{background:#f4f6f9;font-weight:700}
.bs-table .bs-sub td{font-weight:600;border-top:1px solid #adb5bd}
.bs-table .bs-total th{border-top:3px double #343a40;font-size:1.05rem}
@page{size:A4 portrait;margin:10mm}
@media print{
 html,body{background:#fff!important;color:#111!important;font-size:10.5px!important}
 .main-header,.main-sidebar,.main-footer,.report-filter,.btn{display:none!important}
 .content-wrapper,.content,.container-fluid{margin:0!important;padding:0!important;width:100%!important;min-height:0!important}
 .report-print-heading{display:block!important;text-align:center;border-bottom:2px solid #111;padding-bottom:8px;margin-bottom:10px}
 .print-company{font-size:18px;font-weight:700}.print-company-meta{font-size:10px;color:#444}
 .print-title{font-size:14px;font-weight:700;margin-top:6px}.print-meta{font-size:10px;color:#444;margin-top:2px}
 .bs-cards{display:flex!important;flex-wrap:nowrap!important;margin:0 -3px 8px!important}.bs-cards>div{flex:1 1 0!important;max-width:none!important;padding:0 3px!important}
 .small-box{background:#fff!important;color:#111!important;border:1px solid #999!important;box-shadow:none!important;margin:0!important}.small-box h4,.small-box p{color:#111!important}.small-box h4{font-size:12px!important}.small-box p{font-size:9px!important}
 .row{display:flex!important;flex-wrap:wrap!important}.col-lg-6{flex:0 0 50%!important;max-width:50%!important}
 .card{box-shadow:none!important;border:1px solid #999!important;border-radius:0!important;margin-bottom:8px!important;break-inside:avoid}
 .card-header{background:#eee!important;padding:5px 8px!important}.card-title{font-size:12px!important;font-weight:700}
 .bs-difference{border:1px solid #999!important;background:#fff8e1!important;color:#111!important}
 table{font-size:9.5px!important;width:100%!important}
 a{color:#111!important;text-decoration:none!important}
}</style>';
require_once '../includes/footer.php';
?>
