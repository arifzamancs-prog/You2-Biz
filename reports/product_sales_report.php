<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/invoice_posting_helper.php';
require_once '../includes/printing_helper.php';
require_once '../includes/product_category_helper.php';
require_once '../includes/fifo_inventory_helper.php';
require_once '../includes/branch_context_helper.php';
require_once '../includes/stock_history_helper.php';
require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

// Product name with its variant: "Shirt (M)".
if(!function_exists('product_display_name')){
    function product_display_name($product_name, $variant_name = '')
    {
        $variant_name = trim((string)$variant_name);
        return $variant_name === '' ? (string)$product_name : $product_name . ' (' . $variant_name . ')';
    }
}

$user_id = (int)($_SESSION['user_id'] ?? 0);
ensure_invoice_posting_columns($conn);
ensure_fifo_inventory_tables($conn);
$company_profile = printing_company_profile_data($conn);

// Date range: today by default, with the quick ranges of the other reports.
$valid_date = static function($value){ $d = DateTime::createFromFormat('!Y-m-d', (string)$value); return $d && $d->format('Y-m-d') === $value ? $value : ''; };
$from_date = $valid_date(trim($_GET['from_date'] ?? '')) ?: date('Y-m-d');
$to_date = $valid_date(trim($_GET['to_date'] ?? '')) ?: date('Y-m-d');
if($from_date > $to_date){ [$from_date, $to_date] = [$to_date, $from_date]; }
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
// One product's own sale report (Action → Details): its invoices in the same date range.
$detail_product_id = (int)($_GET['product_id'] ?? 0);
$detail_variant = isset($_GET['variant']) ? trim((string)$_GET['variant']) : null;
// Branch: the one picked on the Products list (?branch_id, Admin; anyone for the branch they work in),
// else the branch the user works in. Its stock, sales and stock movements are shown.
$report_branch = (int)selected_branch_id($conn, false);
$branch_params = [];
$asked_branch = (int)($_GET['branch_id'] ?? 0);
if($asked_branch > 0 && (is_admin_user() || $asked_branch === $report_branch)){
    $asked_row = mysqli_fetch_row(mysqli_query($conn, 'SELECT id FROM branches WHERE id=' . $asked_branch . ' AND user_id=' . (int)($_SESSION['user_id'] ?? 0) . ' LIMIT 1'));
    if($asked_row){ $report_branch = $asked_branch; $branch_params = ['branch_id' => $asked_branch]; }
}
$report_branch_name = '';
if($report_branch > 0){
    $branch_name_row = mysqli_fetch_row(mysqli_query($conn, 'SELECT branch_name FROM branches WHERE id=' . $report_branch . ' LIMIT 1'));
    $report_branch_name = (string)($branch_name_row[0] ?? '');
}
$report_branch_sql = static fn($alias) => $report_branch > 0 ? ' AND ' . $alias . '.branch_id=' . $report_branch : '';
$detail_params = $branch_params + ($detail_product_id > 0 ? ['product_id' => $detail_product_id] + ($detail_variant !== null ? ['variant' => $detail_variant] : []) : []);
$link = static fn($f, $t) => '?' . http_build_query(['from_date' => $f, 'to_date' => $t] + $detail_params);

$sql = "SELECT
            p.id AS product_id,
            p.product_name,
            ii.variant_name,
            COUNT(DISTINCT i.id) AS total_invoice,
            COALESCE(SUM(ii.quantity),0) AS total_qty,
            COALESCE(SUM(ii.total_price),0) AS total_amount
        FROM invoice_items ii
        INNER JOIN invoices i
            ON i.id = ii.invoice_id
        INNER JOIN products p
            ON p.id = ii.product_id
            AND p.user_id = i.user_id
        WHERE i.user_id=?
        AND COALESCE(i.accounting_status,'posted')='posted'" . $report_branch_sql('i');

if($from_date !== '' && $to_date !== ''){
    $sql .= " AND i.invoice_date BETWEEN ? AND ?";
}elseif($from_date !== ''){
    $sql .= " AND i.invoice_date >= ?";
}elseif($to_date !== ''){
    $sql .= " AND i.invoice_date <= ?";
}

// Each variant of a product gets its own line.
$sql .= " GROUP BY p.id, p.product_name, ii.variant_name
          ORDER BY total_qty DESC, total_amount DESC, p.product_name ASC";

$stmt = mysqli_prepare($conn, $sql);

if($from_date !== '' && $to_date !== ''){
    mysqli_stmt_bind_param($stmt, "iss", $user_id, $from_date, $to_date);
}elseif($from_date !== ''){
    mysqli_stmt_bind_param($stmt, "is", $user_id, $from_date);
}elseif($to_date !== ''){
    mysqli_stmt_bind_param($stmt, "is", $user_id, $to_date);
}else{
    mysqli_stmt_bind_param($stmt, "i", $user_id);
}

mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$items = [];
$total_products = 0;
$grand_qty = 0;
$grand_amount = 0;

while($row = mysqli_fetch_assoc($result)){
    $items[] = $row;
    $total_products++;
    $grand_qty += (float)$row['total_qty'];
    $grand_amount += (float)$row['total_amount'];
}

// Stock of each product line: Opening (start of the range), Stock In (net: purchases, returns,
// transfers), Sold and Closing (end of the range), in the branch the report shows (stock_history_helper.php).
$history_branch = $report_branch;
$history_ids = array_map(fn($r) => (int)$r['product_id'], $items);
if((int)($_GET['product_id'] ?? 0) > 0) $history_ids[] = (int)$_GET['product_id'];
$history_now = stock_history_now($conn, $user_id, $history_branch, $history_ids);
$history_moves = stock_history_moves($conn, $user_id, $history_branch, $from_date, $history_ids);
$history_totals = ['opening' => 0.0, 'in' => 0.0, 'closing' => 0.0];
foreach($items as &$history_item){
    // A line sold without a variant of a product that keeps its stock by variant: the whole product's stock.
    $history_variant = (string)($history_item['variant_name'] ?? '');
    $history_has_variants = array_filter(array_keys($history_now[(int)$history_item['product_id']] ?? []), fn($v) => (string)$v !== '');
    $history_item['stock'] = stock_history_line($history_now, $history_moves, (int)$history_item['product_id'], $history_variant === '' && $history_has_variants ? null : $history_variant, $from_date, $to_date);
    foreach($history_totals as $history_key => $history_value) $history_totals[$history_key] += $history_item['stock'][$history_key];
}
unset($history_item);
$qty_text = static fn($v) => abs($v - round($v)) < 0.0001 ? number_format(round($v)) : number_format($v, 2);

$detail_product = null;
$detail_rows = [];
$detail_qty = 0;
$detail_amount = 0;
if($detail_product_id > 0){
    $detail_stmt = mysqli_prepare($conn, 'SELECT id, product_name, sku, sub_category FROM products WHERE id=? AND user_id=? LIMIT 1');
    mysqli_stmt_bind_param($detail_stmt, 'ii', $detail_product_id, $user_id);
    mysqli_stmt_execute($detail_stmt);
    $detail_product = mysqli_fetch_assoc(mysqli_stmt_get_result($detail_stmt)) ?: null;
    // Model (Purchase Details) for the title, next to the Brand (sub_category, as on the invoice).
    if($detail_product){
        $detail_product['model'] = '';
        try{
            require_once '../includes/product_purchase_details_helper.php';
            product_purchase_details_schema($conn);
            $model_row = mysqli_fetch_row(mysqli_query($conn, 'SELECT model FROM product_purchase_details WHERE user_id=' . (int)$user_id . ' AND product_id=' . (int)$detail_product_id . " AND model IS NOT NULL AND model<>'' LIMIT 1"));
            $detail_product['model'] = trim((string)($model_row[0] ?? ''));
        }catch(Throwable $e){
            error_log('Product sales report model: ' . $e->getMessage());
        }
    }
}
if($detail_product){
    $detail_sql = "SELECT i.id AS invoice_id, i.invoice_no, i.invoice_date, i.customer_id, i.customer_name, c.phone AS customer_phone, ii.variant_name, ii.quantity, ii.unit_price, ii.total_price
        FROM invoice_items ii
        INNER JOIN invoices i ON i.id = ii.invoice_id
        LEFT JOIN customers c ON c.id = i.customer_id AND c.user_id = i.user_id
        WHERE i.user_id=? AND ii.product_id=? AND COALESCE(i.accounting_status,'posted')='posted'" . $report_branch_sql('i') . "
        AND i.invoice_date BETWEEN ? AND ?" . ($detail_variant !== null ? " AND COALESCE(ii.variant_name,'')=?" : '') . "
        ORDER BY i.invoice_date DESC, i.id DESC";
    $detail_stmt = mysqli_prepare($conn, $detail_sql);
    if($detail_variant !== null){
        mysqli_stmt_bind_param($detail_stmt, 'iisss', $user_id, $detail_product_id, $from_date, $to_date, $detail_variant);
    }else{
        mysqli_stmt_bind_param($detail_stmt, 'iiss', $user_id, $detail_product_id, $from_date, $to_date);
    }
    mysqli_stmt_execute($detail_stmt);
    $detail_rows = mysqli_fetch_all(mysqli_stmt_get_result($detail_stmt), MYSQLI_ASSOC);
    foreach($detail_rows as $detail_row){
        $detail_qty += (float)$detail_row['quantity'];
        $detail_amount += (float)$detail_row['total_price'];
    }
}
// Who bought it: one line per customer (a walk-in customer without an account: by name), how many
// times (invoices), how many and for how much (returns taken off), first and last time.
$detail_buyers = [];
foreach($detail_rows as $detail_row){
    $buyer_id = (int)($detail_row['customer_id'] ?? 0);
    $buyer_name = trim((string)$detail_row['customer_name']);
    $buyer_key = $buyer_id > 0 ? 'c' . $buyer_id : 'n' . mb_strtolower($buyer_name !== '' ? $buyer_name : 'Walk-in Customer');
    if(!isset($detail_buyers[$buyer_key])){
        $detail_buyers[$buyer_key] = ['id' => $buyer_id, 'name' => $buyer_name !== '' ? $buyer_name : 'Walk-in Customer', 'phone' => (string)($detail_row['customer_phone'] ?? ''), 'invoices' => [], 'returned' => 0.0, 'qty' => 0.0, 'amount' => 0.0, 'first' => $detail_row['invoice_date'], 'last' => $detail_row['invoice_date']];
    }
    $buyer = &$detail_buyers[$buyer_key];
    $line_qty = (float)$detail_row['quantity'];
    if($line_qty > 0){
        $buyer['invoices'][(int)$detail_row['invoice_id']] = true;
        if($detail_row['invoice_date'] < $buyer['first']) $buyer['first'] = $detail_row['invoice_date'];
        if($detail_row['invoice_date'] > $buyer['last']) $buyer['last'] = $detail_row['invoice_date'];
    }else{
        $buyer['returned'] += -$line_qty;
    }
    $buyer['qty'] += $line_qty;
    $buyer['amount'] += (float)$detail_row['total_price'];
    unset($buyer);
}
// Most often first, then most bought.
uasort($detail_buyers, fn($a, $b) => [count($b['invoices']), $b['qty'], $a['name']] <=> [count($a['invoices']), $a['qty'], $b['name']]);
$detail_buyer_times = array_sum(array_map(fn($b) => count($b['invoices']), $detail_buyers));
// One product: its present stock now (all branches, from the FIFO batches; below zero = sold at zero
// stock and not filled yet), with the value at cost.
$detail_stock = [];
$detail_stock_total = 0.0;
$detail_stock_value = 0.0;
if($detail_product){
    // A product sold without a variant that keeps its stock by variant: its whole stock.
    $detail_stock_variant = ($detail_variant === '' && array_filter(array_keys($history_now[$detail_product_id] ?? []), fn($v) => (string)$v !== '')) ? null : $detail_variant;
    // Every branch (Head Office first), those without this product at 0; a closed branch only
    // while it still holds some.
    $stock_sql = "SELECT b.id AS branch_id, b.branch_name, b.is_head_office, COALESCE(b.status,'active') AS status, COALESCE(SUM(sb.remaining_quantity),0) AS qty, COALESCE(SUM(CASE WHEN sb.remaining_quantity > 0 THEN sb.remaining_quantity * sb.unit_cost ELSE 0 END),0) AS value
        FROM branches b
        LEFT JOIN stock_batches sb ON sb.branch_id = b.id AND sb.user_id = b.user_id AND sb.product_id=?" . ($detail_stock_variant !== null ? " AND COALESCE(sb.variant_name,'')=?" : '') . "
        WHERE b.user_id=?
        GROUP BY b.id, b.branch_name, b.is_head_office, b.status
        HAVING COALESCE(b.status,'active')='active' OR ABS(COALESCE(SUM(sb.remaining_quantity),0)) > 0.0001
        ORDER BY b.is_head_office DESC, b.branch_name";
    $stock_stmt = mysqli_prepare($conn, $stock_sql);
    if($detail_stock_variant !== null){
        mysqli_stmt_bind_param($stock_stmt, 'isi', $detail_product_id, $detail_stock_variant, $user_id);
    }else{
        mysqli_stmt_bind_param($stock_stmt, 'ii', $detail_product_id, $user_id);
    }
    mysqli_stmt_execute($stock_stmt);
    $detail_stock = mysqli_fetch_all(mysqli_stmt_get_result($stock_stmt), MYSQLI_ASSOC);
    foreach($detail_stock as $stock_row){
        $detail_stock_total += (float)$stock_row['qty'];
        $detail_stock_value += (float)$stock_row['value'];
    }
}
$stock_qty_text = fn($qty) => rtrim(rtrim(number_format((float)$qty, 2, '.', ','), '0'), '.');
$detail_title = $detail_product ? product_display_name($detail_product['product_name'], (string)$detail_variant) : '';
// After the name: Model and Brand (user, 2027-01-02), the ones the product has.
if($detail_product){
    $detail_extra = [];
    if(trim((string)($detail_product['model'] ?? '')) !== '') $detail_extra[] = 'Model: ' . trim((string)$detail_product['model']);
    if(trim((string)($detail_product['sub_category'] ?? '')) !== '') $detail_extra[] = 'Brand: ' . trim((string)$detail_product['sub_category']);
    if($detail_extra) $detail_title .= ' (' . implode(', ', $detail_extra) . ')';
}
$report_title = ($detail_product ? 'Product Sales Report: ' . $detail_title : 'Product Sales Report') . ($report_branch_name !== '' ? ' — ' . $report_branch_name : '');

?>

<section class="content">

    <div class="container-fluid">

        <div class="card report-filter"><div class="card-header"><h3 class="card-title"><i class="fas fa-box-open mr-2"></i>Product Sales Report</h3></div><div class="card-body">
        <form method="get"><?php foreach($detail_params as $param_key => $param_value){ ?><input type="hidden" name="<?= $h($param_key) ?>" value="<?= $h($param_value) ?>"><?php } ?><div class="row align-items-end">
            <div class="col-md-4 form-group"><label for="ps-from">From</label><input id="ps-from" type="date" name="from_date" class="form-control" value="<?= $h($from_date) ?>" max="<?= date('Y-m-d') ?>"></div>
            <div class="col-md-4 form-group"><label for="ps-to">To</label><input id="ps-to" type="date" name="to_date" class="form-control" value="<?= $h($to_date) ?>" max="<?= date('Y-m-d') ?>"></div>
            <div class="col-md-4 form-group"><button class="btn btn-primary btn-block"><i class="fas fa-search mr-1"></i>Search</button></div>
        </div></form>
        <div class="d-flex flex-wrap" style="gap:6px">
        <?php
        // Quick ranges; the one matching the dates on screen is highlighted.
        foreach ([
            'Today' => [date('Y-m-d'), date('Y-m-d')],
            'Yesterday' => [date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))],
            'Last 7 days' => [date('Y-m-d', strtotime('-6 days')), date('Y-m-d')],
            'This Month' => [date('Y-m-01'), date('Y-m-d')],
            'Last Month' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
            'This Year' => [date('Y-01-01'), date('Y-m-d')],
        ] as $quick_label => [$quick_from, $quick_to]) {
            // Only the clicked button (range=) is highlighted when two give the same dates.
            $quick_active = $quick_from === $from_date && $quick_to === $to_date && (isset($_GET['range']) ? $_GET['range'] === $quick_label : empty($quick_found));
            if ($quick_active) $quick_found = true; ?>
            <a class="btn btn-sm <?= $quick_active ? 'btn-secondary active' : 'btn-outline-secondary' ?>" href="<?= $h($link($quick_from, $quick_to) . (strpos($link($quick_from, $quick_to), '?') === false ? '?' : '&') . 'range=' . rawurlencode($quick_label)) ?>"><?= $h($quick_label) ?></a>
        <?php } ?>
            <button type="button" onclick="posReportPrint({tables: '.psr-days, .psr-moves, #example1'})" class="btn btn-sm btn-info ml-auto"><i class="fas fa-print mr-1"></i>Print</button>
        </div>
        </div></div>

        <div class="card">

            <div class="report-print-header d-none">
                <h2><?= htmlspecialchars($company_profile['name']); ?></h2>
                <div><?= htmlspecialchars($company_profile['address']); ?></div>
                <div>
                    Phone: <?= htmlspecialchars($company_profile['phone']); ?>
                    |
                    Email: <?= htmlspecialchars($company_profile['email']); ?>
                </div>
                <div class="report-print-title"><?= $h($report_title); ?></div>
                <?php if($from_date !== '' || $to_date !== ''){ ?>
                <div class="report-print-range">
                    Date:
                    <?= htmlspecialchars($from_date !== '' ? app_date($from_date) : 'Start'); ?>
                    to
                    <?= htmlspecialchars($to_date !== '' ? app_date($to_date) : 'Today'); ?>
                </div>
                <?php } ?>
            </div>

            <div class="card-header d-flex align-items-center">

                <h3 class="card-title mb-0">

                    <?= $h($report_title); ?>

                </h3>
                <?php if($detail_product){ ?>
                <a href="<?= $h('?' . http_build_query(['from_date' => $from_date, 'to_date' => $to_date] + $branch_params)); ?>" class="btn btn-secondary btn-sm ml-auto"><i class="fas fa-arrow-left mr-1"></i>All Products</a>
                <?php } ?>

            </div>

            <div class="card-body">
                <?php if($detail_product){ // One product: its present stock, then each invoice it was sold on. ?>
                <div class="d-flex flex-wrap align-items-center mb-3 p-2 border rounded bg-light" style="gap:.5rem">
                    <strong class="mr-1"><i class="fas fa-boxes mr-1 text-primary"></i>Present Stock:</strong>
                    <span class="badge badge-<?= $detail_stock_total > 0 ? 'success' : ($detail_stock_total < 0 ? 'danger' : 'secondary'); ?>" style="font-size:.9rem"><?= $h($stock_qty_text($detail_stock_total)); ?> pcs</span>
                    <?php $held = array_filter($detail_stock, fn($r) => abs((float)$r['qty']) > 0.0001); foreach($held as $stock_row){ ?>
                    <span class="badge badge-light border" style="font-size:.85rem"><?= $h($stock_row['branch_name']); ?>: <strong class="<?= (float)$stock_row['qty'] < 0 ? 'text-danger' : ''; ?>"><?= $h($stock_qty_text($stock_row['qty'])); ?></strong></span>
                    <?php } ?>
                    <?php if(!$held){ ?><span class="text-muted small">Out of stock</span><?php } ?>
                    <span class="ml-auto small text-muted">Stock value (cost): <strong class="text-dark"><?= $h(number_format($detail_stock_value, 2)); ?></strong></span>
                </div>
                <?php // Present stock by branch: how many each branch has now, and all together. ?>
                <h6 class="font-weight-bold mb-2"><i class="fas fa-warehouse mr-1 text-primary"></i>Present stock by branch <small class="text-muted font-weight-normal">(now, every branch)</small></h6>
                <table class="table table-bordered table-sm mb-4 psr-branch-stock">
                    <thead class="thead-light"><tr><th style="width:1%">SL</th><th>Branch</th><th class="text-right">Stock (pcs)</th><th class="text-right">Stock value (cost)</th></tr></thead>
                    <tbody>
                    <?php $branch_sl = 0; foreach($detail_stock as $stock_row){ $branch_sl++; $branch_qty = (float)$stock_row['qty']; ?>
                    <tr<?= abs($branch_qty) <= 0.0001 ? ' class="text-muted"' : ''; ?>>
                        <td><?= $branch_sl; ?></td>
                        <td><?= $h($stock_row['branch_name']); ?><?php if((int)$stock_row['is_head_office'] === 1){ ?> <span class="badge badge-info">HO</span><?php } ?><?php if($stock_row['status'] !== 'active'){ ?> <span class="badge badge-secondary">Inactive</span><?php } ?></td>
                        <td class="text-right font-weight-bold<?= $branch_qty < 0 ? ' text-danger' : ''; ?>"><?= $h($stock_qty_text($branch_qty)); ?></td>
                        <td class="text-right"><?= $h(number_format((float)$stock_row['value'], 2)); ?></td>
                    </tr>
                    <?php } ?>
                    <?php if(!$detail_stock){ ?><tr><td colspan="4" class="text-center text-muted">No branch found.</td></tr><?php } ?>
                    </tbody>
                    <tfoot><tr class="font-weight-bold" style="background:#f8f9fa"><td colspan="2">Total</td><td class="text-right<?= $detail_stock_total < 0 ? ' text-danger' : ''; ?>"><?= $h($stock_qty_text($detail_stock_total)); ?></td><td class="text-right"><?= $h(number_format($detail_stock_value, 2)); ?></td></tr></tfoot>
                </table>
                <?php // Day by day: what was sold each day and what was left after it. ?>
                <?php $detail_has_variants = array_filter(array_keys($history_now[$detail_product_id] ?? []), fn($v) => (string)$v !== ''); $detail_history = stock_history_line($history_now, $history_moves, $detail_product_id, $detail_variant === '' && $detail_has_variants ? null : $detail_variant, $from_date, $to_date); ?>
                <h6 class="font-weight-bold mb-2"><i class="fas fa-calendar-day mr-1 text-primary"></i>Day by day stock<?= $report_branch_name !== '' ? ' — ' . $h($report_branch_name) : ''; ?></h6>
                <table class="table table-bordered table-sm mb-4 psr-days">
                    <thead class="thead-light"><tr><th>Date</th><th class="text-right">Stock Before</th><th class="text-right" title="Purchases, sales returns and transfers in, less purchase returns and transfers out">Stock In</th><th class="text-right">Sold</th><th class="text-right">Stock After</th></tr></thead>
                    <tbody>
                    <?php if(!$detail_history['days']){ ?><tr><td colspan="5" class="text-center text-muted">No sale or stock movement in the selected date range. Stock: <?= $h($qty_text($detail_history['closing'])); ?></td></tr><?php } ?>
                    <?php foreach($detail_history['days'] as $day_date => $day){ ?>
                    <tr>
                        <td><?= $h(app_date($day_date)); ?></td>
                        <td class="text-right"><?= $h($qty_text($day['opening'])); ?></td>
                        <td class="text-right"><?= abs($day['in']) > 0.0001 ? ($day['in'] > 0 ? '+' : '') . $h($qty_text($day['in'])) : '<span class="text-muted">-</span>'; ?></td>
                        <td class="text-right font-weight-bold"><?= abs($day['sold']) > 0.0001 ? $h($qty_text($day['sold'])) . ($day['sold'] < 0 ? ' <small class="text-muted font-weight-normal">(returned)</small>' : '') : '<span class="text-muted">-</span>'; ?></td>
                        <td class="text-right font-weight-bold<?= $day['closing'] < 0 ? ' text-danger' : ''; ?>"><?= $h($qty_text($day['closing'])); ?></td>
                    </tr>
                    <?php } ?>
                    </tbody>
                    <?php if($detail_history['days']){ ?>
                    <tfoot><tr><th>Total</th><th class="text-right"><?= $h($qty_text($detail_history['opening'])); ?></th><th class="text-right"><?= $h($qty_text($detail_history['in'])); ?></th><th class="text-right"><?= $h($qty_text($detail_history['sold'])); ?></th><th class="text-right"><?= $h($qty_text($detail_history['closing'])); ?></th></tr></tfoot>
                    <?php } ?>
                </table>
                <?php // Stock movement: every line that took stock in or out (sale, return, purchase, transfer, adjustment …), oldest first, with the stock after it. ?>
                <?php $detail_moves = stock_history_entries($conn, $user_id, $history_branch, $detail_product_id, $detail_variant === '' && $detail_has_variants ? null : $detail_variant, $from_date, $to_date); $move_show_variant = $detail_variant === null || ($detail_variant === '' && $detail_has_variants); $move_balance = $detail_history['opening']; $move_in = $move_out = 0.0; ?>
                <h6 class="font-weight-bold mb-2"><i class="fas fa-exchange-alt mr-1 text-primary"></i>Stock movement<?= $report_branch_name !== '' ? ' — ' . $h($report_branch_name) : ''; ?> <small class="text-muted font-weight-normal">(how the stock came in and went out)</small></h6>
                <table class="table table-bordered table-sm mb-4 psr-moves" data-table-tools="">
                    <thead class="thead-light"><tr><th>Date</th><th>Type</th><th>Ref No</th><th>Details</th><?php if($move_show_variant){ ?><th>Variant</th><?php } ?><th class="text-right">In</th><th class="text-right">Out</th><th class="text-right">Stock</th></tr></thead>
                    <tbody>
                    <tr class="table-light"><td><?= $h(app_date($from_date)); ?></td><td colspan="<?= $move_show_variant ? 6 : 5; ?>"><strong>Opening stock</strong></td><td class="text-right font-weight-bold"><?= $h($qty_text($move_balance)); ?></td></tr>
                    <?php foreach($detail_moves as $move){ $move_balance += $move['in'] - $move['out']; $move_in += $move['in']; $move_out += $move['out']; ?>
                    <tr>
                        <td class="text-nowrap"><?= $h(app_date($move['date'])); ?></td>
                        <td class="text-nowrap"><span class="badge <?= $move['in'] > 0 ? 'badge-success' : 'badge-danger'; ?>"><?= $h($move['type']); ?></span></td>
                        <td class="text-nowrap"><?= $h($move['ref']); ?></td>
                        <td><?= $h($move['details']); ?></td>
                        <?php if($move_show_variant){ ?><td><?= $h($move['variant'] !== '' ? $move['variant'] : '-'); ?></td><?php } ?>
                        <td class="text-right text-success"><?= $move['in'] > 0 ? $h($qty_text($move['in'])) : '<span class="text-muted">-</span>'; ?></td>
                        <td class="text-right text-danger"><?= $move['out'] > 0 ? $h($qty_text($move['out'])) : '<span class="text-muted">-</span>'; ?></td>
                        <td class="text-right font-weight-bold<?= $move_balance < 0 ? ' text-danger' : ''; ?>"><?= $h($qty_text($move_balance)); ?></td>
                    </tr>
                    <?php } if(!$detail_moves){ ?><tr><td colspan="<?= $move_show_variant ? 8 : 7; ?>" class="text-center text-muted">No stock came in or went out in the selected date range.</td></tr><?php } ?>
                    </tbody>
                    <tfoot><tr><th colspan="<?= $move_show_variant ? 5 : 4; ?>" class="text-right">Total / Closing stock</th><th class="text-right text-success"><?= $h($qty_text($move_in)); ?></th><th class="text-right text-danger"><?= $h($qty_text($move_out)); ?></th><th class="text-right"><?= $h($qty_text($move_balance)); ?></th></tr></tfoot>
                </table>
                <?php // Who bought it: how many customers, each one how many times. ?>
                <h6 class="font-weight-bold mb-2"><i class="fas fa-users mr-1 text-primary"></i>Customers who bought it
                    <span class="font-weight-normal">: <strong><?= count($detail_buyers); ?></strong> customer<?= count($detail_buyers) === 1 ? '' : 's'; ?>, <strong><?= $detail_buyer_times; ?></strong> time<?= $detail_buyer_times === 1 ? '' : 's'; ?></span>
                    <small class="text-muted font-weight-normal">(in the selected date range)</small></h6>
                <table class="table table-bordered table-sm table-striped mb-4 psr-buyers">
                    <thead class="thead-light"><tr><th style="width:1%">SL</th><th>Customer</th><th class="text-right" title="How many invoices it was bought on">Times bought</th><th class="text-right">Qty</th><th class="text-right" title="Returned (credit notes / sales returns)">Returned</th><th class="text-right">Amount</th><th>First bought</th><th>Last bought</th></tr></thead>
                    <tbody>
                    <?php $buyer_sl = 0; foreach($detail_buyers as $buyer){ $buyer_sl++; ?>
                    <tr>
                        <td><?= $buyer_sl; ?></td>
                        <td><?php if($buyer['id'] > 0){ ?><a href="../customers/customer_ledger.php?id=<?= (int)$buyer['id']; ?>" title="Customer ledger"><?= $h($buyer['name']); ?></a><?php }else{ echo $h($buyer['name']); } ?><?php if(trim($buyer['phone']) !== ''){ ?> <span class="text-muted small">(<?= $h($buyer['phone']); ?>)</span><?php } ?></td>
                        <td class="text-right font-weight-bold"><?= count($buyer['invoices']); ?></td>
                        <td class="text-right"><?= $h($qty_text($buyer['qty'])); ?></td>
                        <td class="text-right"><?= $buyer['returned'] > 0.0001 ? '<span class="text-danger">' . $h($qty_text($buyer['returned'])) . '</span>' : '-'; ?></td>
                        <td class="text-right"><?= number_format($buyer['amount'], 2); ?></td>
                        <td><?= count($buyer['invoices']) ? $h(app_date($buyer['first'])) : '-'; ?></td>
                        <td><?= count($buyer['invoices']) ? $h(app_date($buyer['last'])) : '-'; ?></td>
                    </tr>
                    <?php } ?>
                    <?php if(!$detail_buyers){ ?><tr><td colspan="8" class="text-center text-muted">No customer bought this product in the selected date range.</td></tr><?php } ?>
                    </tbody>
                    <?php if($detail_buyers){ ?>
                    <tfoot><tr class="font-weight-bold" style="background:#f8f9fa"><td colspan="2">Total: <?= count($detail_buyers); ?> customer<?= count($detail_buyers) === 1 ? '' : 's'; ?></td><td class="text-right"><?= $detail_buyer_times; ?></td><td class="text-right"><?= $h($qty_text($detail_qty)); ?></td><td class="text-right"><?php $all_returned = array_sum(array_column($detail_buyers, 'returned')); echo $all_returned > 0.0001 ? $h($qty_text($all_returned)) : '-'; ?></td><td class="text-right"><?= number_format($detail_amount, 2); ?></td><td colspan="2"></td></tr></tfoot>
                    <?php } ?>
                </table>
                <h6 class="font-weight-bold mb-2"><i class="fas fa-file-invoice mr-1 text-primary"></i>Invoices</h6>
                <table id="example1" class="table table-bordered table-striped">
                    <thead>
                    <tr>
                        <th>Date</th>
                        <th>Invoice No</th>
                        <th>Customer</th>
                        <?php if($detail_variant === null){ ?><th>Variant</th><?php } ?>
                        <th>Qty</th>
                        <th>Unit Price</th>
                        <th>Total</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if(!$detail_rows){ ?>
                    <tr><td colspan="<?= $detail_variant === null ? 7 : 6; ?>" class="text-center text-muted">No sales of this product in the selected date range.</td></tr>
                    <?php } ?>
                    <?php foreach($detail_rows as $detail_row){ ?>
                    <tr>
                        <td data-order="<?= $h($detail_row['invoice_date']); ?>"><?= $h(app_date($detail_row['invoice_date'])); ?></td>
                        <td><a href="../sales/view_invoice.php?id=<?= (int)$detail_row['invoice_id']; ?>"><?= $h($detail_row['invoice_no']); ?></a></td>
                        <td><?= $h($detail_row['customer_name']); ?></td>
                        <?php if($detail_variant === null){ ?><td><?= $h(trim((string)$detail_row['variant_name']) !== '' ? $detail_row['variant_name'] : '-'); ?></td><?php } ?>
                        <td><?= number_format((float)$detail_row['quantity']); ?></td>
                        <td><?= number_format((float)$detail_row['unit_price'], 2); ?></td>
                        <td><?= number_format((float)$detail_row['total_price'], 2); ?></td>
                    </tr>
                    <?php } ?>
                    </tbody>
                    <tfoot>
                    <tr>
                        <th colspan="<?= $detail_variant === null ? 4 : 3; ?>" class="text-right">Total (<?= count($detail_rows); ?> invoice line<?= count($detail_rows) === 1 ? '' : 's'; ?>)</th>
                        <th><?= number_format($detail_qty); ?></th>
                        <th></th>
                        <th><?= number_format($detail_amount, 2); ?></th>
                    </tr>
                    </tfoot>
                </table>
                <?php }else{ ?>

                <table
                    id="example1"
                    class="table table-bordered table-striped">

                    <thead>

                    <tr>

                        <th>Product</th>
                        <th>Invoices</th>
                        <th class="text-right" title="Stock at the start of the first day">Stock Before</th>
                        <th class="text-right" title="Purchases, sales returns and transfers in, less purchase returns and transfers out">Stock In</th>
                        <th class="text-right">Sold Qty</th>
                        <th class="text-right" title="Stock left at the end of the last day">Stock After</th>
                        <th>Total Sale</th>
                        <th class="report-action-column">Action</th>

                    </tr>

                    </thead>

                    <tbody>

                    <?php if(empty($items)){ ?>

                    <tr>

                        <td colspan="8" class="text-center text-muted">
                            No product sales found for selected date range.
                        </td>

                    </tr>

                    <?php } ?>

                    <?php foreach($items as $row){ ?>

                    <tr>

                        <td>
                            <?= htmlspecialchars(product_display_name($row['product_name'], $row['variant_name'] ?? '')); ?>
                        </td>

                        <td>
                            <?= (int)$row['total_invoice']; ?>
                        </td>

                        <td class="text-right"><?= $h($qty_text($row['stock']['opening'])); ?></td>
                        <td class="text-right"><?= abs($row['stock']['in']) > 0.0001 ? ($row['stock']['in'] > 0 ? '+' : '') . $h($qty_text($row['stock']['in'])) : '<span class="text-muted">-</span>'; ?></td>
                        <td class="text-right font-weight-bold">
                            <?= number_format((float)$row['total_qty']); ?>
                        </td>
                        <td class="text-right font-weight-bold<?= $row['stock']['closing'] < 0 ? ' text-danger' : ''; ?>"><?= $h($qty_text($row['stock']['closing'])); ?></td>

                        <td>
                            <?= number_format((float)$row['total_amount'], 2); ?>
                        </td>

                        <td class="report-action-column">
                            <a class="btn btn-info btn-xs" href="<?= $h('?' . http_build_query($branch_params + ['from_date' => $from_date, 'to_date' => $to_date, 'product_id' => (int)$row['product_id'], 'variant' => (string)($row['variant_name'] ?? '')])); ?>"><i class="fas fa-chart-line mr-1"></i>Sales Report</a>
                        </td>

                    </tr>

                    <?php } ?>

                    </tbody>

                    <tfoot>

                    <tr>

                        <th class="text-right">
                            Total
                        </th>

                        <th>
                            <?= (int)$total_products; ?>
                        </th>

                        <th class="text-right"><?= $h($qty_text($history_totals['opening'])); ?></th>
                        <th class="text-right"><?= $h($qty_text($history_totals['in'])); ?></th>
                        <th class="text-right">
                            <?= number_format((float)$grand_qty); ?>
                        </th>
                        <th class="text-right"><?= $h($qty_text($history_totals['closing'])); ?></th>

                        <th>
                            <?= number_format($grand_amount, 2); ?>
                        </th>

                        <th class="report-action-column"></th>

                    </tr>

                    </tfoot>

                </table>
                <?php } ?>

            </div>

        </div>

    </div>

</section>

<?php
$page_script = printing_pos_report_script($conn) . '
<style>
@page{ size:A4 portrait; margin:12mm; }
@media print{
    html, body{ background:#fff !important; color:#172033 !important; font-family:Arial,sans-serif; font-size:10px; line-height:1.35; }
    .main-header,
    .main-sidebar,
    .main-footer,
    .content-header,
    .report-filter,
    .card:first-child,
    .dataTables_length,
    .dataTables_filter,
    .dataTables_info,
    .dataTables_paginate,
    .report-action-column{
        display:none !important;
    }

    .content-wrapper,
    .content,
    .container-fluid{
        margin:0 !important;
        max-width:none !important;
        padding:0 !important;
        width:100% !important;
    }

    .card{
        border:none !important;
        box-shadow:none !important;
    }

    .card-header{
        display:none !important;
    }

    .table-responsive{
        overflow:visible !important;
    }

    .report-print-header{
        border-bottom:2px solid #1d4ed8;
        display:block !important;
        margin-bottom:12px;
        padding-bottom:9px;
        text-align:center;
    }

    .report-print-header h2{
        color:#102a43;
        font-size:22px;
        font-weight:700;
        margin:0 0 4px;
    }

    .report-print-title{
        color:#1e3a5f;
        font-size:15px;
        font-weight:800;
        letter-spacing:.08em;
        margin-top:10px;
        text-transform:uppercase;
    }

    .report-print-range{
        color:#64748b;
        font-size:10px;
        margin-top:3px;
    }

    #example1{ border-collapse:collapse !important; font-size:10px; margin:0 !important; width:100% !important; }
    #example1 thead{ display:table-header-group; }
    #example1 tr{ break-inside:avoid; page-break-inside:avoid; }
    #example1 th, #example1 td{ border:1px solid #cbd5e1 !important; padding:7px 8px !important; vertical-align:middle !important; }
    #example1 th{ background:#eaf1fb !important; color:#1e3a5f !important; font-size:9px; font-weight:700; text-transform:uppercase; }
    #example1 tbody tr:nth-child(even){ background:#f8fafc !important; }
    #example1 tfoot th{ background:#dbeafe !important; color:#102a43 !important; font-weight:800; }
}
</style>
';

require_once '../includes/footer.php';
?>
