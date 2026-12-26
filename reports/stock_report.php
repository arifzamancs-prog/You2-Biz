<?php
/*
 * Reports → Stock Report (Inventory & Sales / Fashion Retail with Multi Branch): how much of each
 * product (and variant) is in each branch now. All Branches = one column per branch and a Total;
 * one branch = that branch's list. Filters: category, product name / code, hide zero stock, cost value.
 * The same figures can be printed (?export=print), downloaded as PDF (?export=pdf) or as an Excel
 * sheet (?export=excel).
 * Stock = what is left in the stock batches of the branch (as Stock Live Report's "on hand");
 * below zero when sold at zero stock and not yet refilled.
 * Staff who work in one branch only see that branch.
 */
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/project_package_helper.php';
require_once '../includes/branch_context_helper.php';

$company_id = (int)$_SESSION['user_id'];
if (!in_array(project_package_company_type($conn, $company_id), ['Stock Product', 'Fashion house'], true) || !company_multi_branch_enabled($conn, $company_id)) {
    header('Location: ' . app_path('dashboard.php?error=Stock Report is for Multi Branch stock companies'));
    exit;
}

$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
// 12 → "12", 2.5 → "2.50"
$num = static fn($v) => abs($v - round($v)) < 0.0001 ? number_format(round($v)) : number_format($v, 2);

/* ---------- filters ---------- */
$all_branches = [];
$res = mysqli_query($conn, "SELECT id, branch_name, branch_code, is_head_office FROM branches WHERE user_id={$company_id}
    ORDER BY is_head_office DESC, branch_name='Main Warehouse' DESC, branch_name");
while ($res && ($b = mysqli_fetch_assoc($res))) $all_branches[(int)$b['id']] = $b;

// Staff of one branch see only it.
$fixed_branch = 0;
if (is_manager_user() && !manager_can_view_all_branches($conn, $company_id)) {
    $fixed_branch = (int)manager_branch_id($conn, $company_id);
}
$branch = $fixed_branch ?: max(0, (int)($_GET['branch'] ?? 0));
if ($branch && !isset($all_branches[$branch])) $branch = 0;
$category = max(0, (int)($_GET['category'] ?? 0));
$q = trim((string)($_GET['q'] ?? ''));
$show_zero = !empty($_GET['zero']);
$show_value = !empty($_GET['value']);
$export = (string)($_GET['export'] ?? '');

$categories = [];
$res = mysqli_query($conn, "SELECT id, category_name FROM product_categories WHERE user_id={$company_id} AND category_type='stock_product' ORDER BY category_name");
while ($res && ($c = mysqli_fetch_assoc($res))) $categories[(int)$c['id']] = $c['category_name'];

/* ---------- figures ---------- */
$branches = $branch ? [$branch => $all_branches[$branch]] : $all_branches;
$where = "p.user_id={$company_id} AND c.category_type='stock_product' AND COALESCE(p.status,'active')<>'hidden'";
if ($category) $where .= " AND p.category_id={$category}";
if ($q !== '') {
    $like = mysqli_real_escape_string($conn, '%' . addcslashes($q, '%_\\') . '%');
    $where .= " AND (p.product_name LIKE '{$like}' OR p.sku LIKE '{$like}')";
}
$join = 'JOIN product_categories c ON c.id=p.category_id AND c.user_id=p.user_id';

$products = [];
$res = mysqli_query($conn, "SELECT p.id, p.product_name, p.sku, c.category_name FROM products p {$join} WHERE {$where} ORDER BY c.category_name, p.product_name, p.id");
while ($res && ($p = mysqli_fetch_assoc($res))) {
    $products[(int)$p['id']] = $p + ['variants' => []];
}
if ($products) {
    $res = mysqli_query($conn, "SELECT v.product_id, v.variant_name FROM product_variants v JOIN products p ON p.id=v.product_id AND p.user_id=v.user_id {$join} WHERE v.user_id={$company_id} AND {$where} ORDER BY v.id");
    while ($res && ($v = mysqli_fetch_assoc($res))) {
        $pid = (int)$v['product_id'];
        if (isset($products[$pid])) $products[$pid]['variants'][(string)$v['variant_name']] = ['qty' => [], 'value' => 0.0];
    }
    $branch_sql = $branch ? " AND sb.branch_id={$branch}" : '';
    $res = mysqli_query($conn, "SELECT sb.product_id, sb.variant_name, sb.branch_id, SUM(sb.remaining_quantity) qty, SUM(sb.remaining_quantity * sb.unit_cost) value
        FROM stock_batches sb JOIN products p ON p.id=sb.product_id AND p.user_id=sb.user_id {$join}
        WHERE sb.user_id={$company_id}{$branch_sql} AND {$where} GROUP BY sb.product_id, sb.variant_name, sb.branch_id");
    while ($res && ($s = mysqli_fetch_assoc($res))) {
        $pid = (int)$s['product_id'];
        $bid = (int)$s['branch_id'];
        if (!isset($products[$pid]) || !isset($branches[$bid])) continue;
        $variant = (string)$s['variant_name'];
        if (!isset($products[$pid]['variants'][$variant])) $products[$pid]['variants'][$variant] = ['qty' => [], 'value' => 0.0];
        $products[$pid]['variants'][$variant]['qty'][$bid] = ($products[$pid]['variants'][$variant]['qty'][$bid] ?? 0) + (float)$s['qty'];
        $products[$pid]['variants'][$variant]['value'] += (float)$s['value'];
    }
}

// One line per product, or per variant when the product has variants.
$rows = [];
$totals = ['qty' => array_fill_keys(array_keys($branches), 0.0), 'total' => 0.0, 'value' => 0.0];
foreach ($products as $p) {
    $variants = $p['variants'] ?: ['' => ['qty' => [], 'value' => 0.0]];
    foreach ($variants as $variant => $stock) {
        $total = array_sum($stock['qty']);
        $has_stock = false;
        foreach ($stock['qty'] as $value) if (abs($value) > 0.0001) $has_stock = true;
        if (!$show_zero && !$has_stock) continue;
        $rows[] = ['name' => $p['product_name'], 'code' => (string)$p['sku'], 'category' => (string)$p['category_name'], 'variant' => (string)$variant,
            'qty' => $stock['qty'], 'total' => $total, 'value' => $stock['value']];
        foreach ($stock['qty'] as $bid => $value) $totals['qty'][$bid] += $value;
        $totals['total'] += $total;
        $totals['value'] += $stock['value'];
    }
}
$has_variants = (bool)array_filter($rows, fn($r) => $r['variant'] !== '');

$company = mysqli_fetch_assoc(mysqli_query($conn, "SELECT name, phone, address FROM users WHERE id={$company_id} LIMIT 1")) ?: [];
$branch_label = $branch ? $all_branches[$branch]['branch_name'] : 'All Branches';
$filter_label = trim(($category ? 'Category: ' . ($categories[$category] ?? '') . '   ' : '') . ($q !== '' ? 'Search: ' . $q : ''));
$printed_at = date('d-m-Y h:i A');
$branch_title = static fn($b) => (string)$b['branch_name'];

// The columns of the table, the same for the page, print, PDF and Excel.
$columns = [['SL', 'c'], ['Product', 'l'], ['Code', 'l']];
if ($has_variants) $columns[] = ['Variant', 'l'];
if ($branch) {
    $columns[] = ['Category', 'l'];
    $columns[] = ['Stock', 'r'];
} else {
    foreach ($branches as $b) $columns[] = [$branch_title($b), 'r'];
    $columns[] = ['Total', 'r'];
}
if ($show_value) $columns[] = ['Value', 'r'];

$line_cells = static function (array $r, int $sl) use ($branch, $branches, $has_variants, $show_value, $num) {
    $cells = [(string)$sl, $r['name'], $r['code']];
    if ($has_variants) $cells[] = $r['variant'];
    if ($branch) {
        $cells[] = $r['category'];
        $cells[] = $num($r['total']);
    } else {
        foreach ($branches as $bid => $b) $cells[] = $num($r['qty'][$bid] ?? 0);
        $cells[] = $num($r['total']);
    }
    if ($show_value) $cells[] = number_format($r['value'], 2);
    return $cells;
};
$total_cells = static function () use ($branch, $branches, $has_variants, $show_value, $num, $totals, $rows) {
    $cells = ['', 'Total (' . count($rows) . ' line' . (count($rows) === 1 ? '' : 's') . ')', ''];
    if ($has_variants) $cells[] = '';
    if ($branch) {
        $cells[] = '';
        $cells[] = $num($totals['total']);
    } else {
        foreach ($branches as $bid => $b) $cells[] = $num($totals['qty'][$bid]);
        $cells[] = $num($totals['total']);
    }
    if ($show_value) $cells[] = number_format($totals['value'], 2);
    return $cells;
};
$file_name = 'stock-report-' . preg_replace('/[^a-z0-9]+/i', '-', strtolower($branch_label)) . '-' . date('Ymd-His');

/* ---------- Excel ---------- */
if ($export === 'excel') {
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $file_name . '.xls"');
    header('Cache-Control: max-age=0');
    echo "\xEF\xBB\xBF<html><head><meta charset=\"utf-8\"></head><body><table border=\"1\">";
    $span = count($columns);
    echo '<tr><th colspan="' . $span . '" style="font-size:16px">' . $h($company['name'] ?? '') . ' — Stock Report</th></tr>';
    echo '<tr><td colspan="' . $span . '">Branch: ' . $h($branch_label) . ($filter_label !== '' ? ' &nbsp; ' . $h($filter_label) : '') . ' &nbsp; Date: ' . $h($printed_at) . '</td></tr>';
    echo '<tr>';
    foreach ($columns as [$title]) echo '<th style="background:#d9e2f3">' . $h($title) . '</th>';
    echo '</tr>';
    foreach ($rows as $i => $r) {
        echo '<tr>';
        foreach ($line_cells($r, $i + 1) as $k => $cell) {
            // numbers stay numbers in Excel; codes stay text (leading zeros)
            $numeric = $columns[$k][1] === 'r';
            echo '<td' . ($numeric ? '' : ' style="mso-number-format:\'\@\'"') . '>' . $h($numeric ? str_replace(',', '', $cell) : $cell) . '</td>';
        }
        echo '</tr>';
    }
    echo '<tr>';
    foreach ($total_cells() as $k => $cell) echo '<th>' . $h($columns[$k][1] === 'r' ? str_replace(',', '', $cell) : $cell) . '</th>';
    echo '</tr></table></body></html>';
    exit;
}

/* ---------- PDF ---------- */
if ($export === 'pdf') {
    require_once '../libraries/fpdf/fpdf.php';
    // FPDF's fonts are Latin only: other letters are written as close as possible.
    $latin = static function ($text) {
        $out = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', (string)$text);
        return $out === false ? preg_replace('/[^\x20-\x7E]/', '?', (string)$text) : $out;
    };
    $count_numbers = count(array_filter($columns, fn($c) => $c[1] === 'r'));
    $landscape = $count_numbers + ($has_variants ? 1 : 0) > 4;
    $pdf = new class($landscape ? 'L' : 'P', 'mm', 'A4') extends FPDF {
        public $head = [];
        public $foot = '';
        public $table = null;
        function Header()
        {
            $this->SetFont('Arial', 'B', 14);
            $this->Cell(0, 7, $this->head[0], 0, 1, 'C');
            $this->SetFont('Arial', '', 9);
            $this->Cell(0, 5, $this->head[1], 0, 1, 'C');
            $this->SetFont('Arial', 'B', 12);
            $this->Cell(0, 7, 'Stock Report', 0, 1, 'C');
            $this->SetFont('Arial', '', 9);
            $this->Cell(0, 5, $this->head[2], 0, 1, 'C');
            $this->Ln(2);
            if ($this->table) ($this->table)();
        }
        function Footer()
        {
            $this->SetY(-12);
            $this->SetFont('Arial', 'I', 8);
            $this->Cell(0, 6, $this->foot . '   Page ' . $this->PageNo() . '/{nb}', 0, 0, 'C');
        }
    };
    $pdf->AliasNbPages();
    $pdf->SetMargins(10, 10, 10);
    $pdf->SetAutoPageBreak(true, 15);
    $pdf->head = [
        $latin($company['name'] ?? ''),
        $latin(trim(($company['address'] ?? '') . (($company['phone'] ?? '') !== '' ? '   Phone: ' . $company['phone'] : ''))),
        $latin('Branch: ' . $branch_label . ($filter_label !== '' ? '   ' . $filter_label : '') . '   Date: ' . $printed_at),
    ];
    $pdf->foot = $latin('Powered by You2 Technologies');

    // Column widths: numbers fixed, Product takes what is left.
    $page_width = ($landscape ? 297 : 210) - 20;
    $widths = [];
    foreach ($columns as [$title, $align]) {
        if ($title === 'SL') $widths[] = 9;
        elseif ($title === 'Code') $widths[] = 22;
        elseif ($title === 'Variant') $widths[] = 22;
        elseif ($title === 'Category') $widths[] = 30;
        elseif ($title === 'Value') $widths[] = 26;
        elseif ($align === 'r') $widths[] = 21;
        else $widths[] = 0;
    }
    // A number column is as wide as its heading (a long branch name), while Product keeps 45 mm.
    $pdf->SetFont('Arial', 'B', 8);
    foreach ($columns as $k => [$title, $align]) {
        if ($align !== 'r') continue;
        $need = $pdf->GetStringWidth($latin($title)) + 4;
        if ($need > $widths[$k] && $page_width - array_sum($widths) - ($need - $widths[$k]) >= 45) $widths[$k] = $need;
    }
    $product_index = 1;
    $widths[$product_index] = max(35, $page_width - array_sum($widths));
    $fit = static function ($pdf, $text, $width) {
        while ($text !== '' && $pdf->GetStringWidth($text) > $width - 2) $text = substr($text, 0, -1);
        return $text;
    };
    $pdf->table = static function () use ($pdf, $columns, $widths, $latin, $fit) {
        $pdf->SetFont('Arial', 'B', 8);
        $pdf->SetFillColor(17, 24, 39);
        $pdf->SetTextColor(255, 255, 255);
        foreach ($columns as $k => [$title, $align]) $pdf->Cell($widths[$k], 7, $fit($pdf, $latin($title), $widths[$k]), 1, 0, $align === 'r' ? 'R' : ($align === 'c' ? 'C' : 'L'), true);
        $pdf->Ln();
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('Arial', '', 8);
    };
    $pdf->SetFont('Arial', '', 8);
    $pdf->AddPage();
    foreach ($rows as $i => $r) {
        foreach ($line_cells($r, $i + 1) as $k => $cell) {
            $negative = $columns[$k][1] === 'r' && strpos($cell, '-') === 0;
            if ($negative) $pdf->SetTextColor(200, 0, 0);
            $pdf->Cell($widths[$k], 6, $fit($pdf, $latin($cell), $widths[$k]), 1, 0, $columns[$k][1] === 'r' ? 'R' : ($columns[$k][1] === 'c' ? 'C' : 'L'));
            if ($negative) $pdf->SetTextColor(0, 0, 0);
        }
        $pdf->Ln();
    }
    $pdf->SetFont('Arial', 'B', 8);
    $pdf->SetFillColor(233, 236, 239);
    foreach ($total_cells() as $k => $cell) $pdf->Cell($widths[$k], 7, $fit($pdf, $latin($cell), $widths[$k]), 1, 0, $columns[$k][1] === 'r' ? 'R' : 'L', true);
    $pdf->Ln();
    if (!$rows) {
        $pdf->SetFont('Arial', '', 10);
        $pdf->Cell(0, 10, 'No stock found for this filter.', 0, 1, 'C');
    }
    $pdf->Output('D', $file_name . '.pdf');
    exit;
}

/* ---------- the table (page and print) ---------- */
$table_html = static function () use ($columns, $rows, $line_cells, $total_cells, $h) {
    ob_start();
    $align = static fn($a) => $a === 'r' ? ' class="text-right"' : ($a === 'c' ? ' class="text-center"' : '');
    echo '<table class="sr-table"><thead><tr>';
    foreach ($columns as [$title, $a]) echo '<th' . $align($a) . '>' . $h($title) . '</th>';
    echo '</tr></thead><tbody>';
    foreach ($rows as $i => $r) {
        echo '<tr>';
        foreach ($line_cells($r, $i + 1) as $k => $cell) {
            $negative = $columns[$k][1] === 'r' && strpos($cell, '-') === 0;
            $zero = $columns[$k][1] === 'r' && $cell === '0';
            $cls = trim(($columns[$k][1] === 'r' ? 'text-right' : ($columns[$k][1] === 'c' ? 'text-center' : '')) . ($negative ? ' sr-neg' : '') . ($zero ? ' sr-zero' : '') . ($columns[$k][0] === 'Total' ? ' sr-total' : ''));
            echo '<td' . ($cls !== '' ? ' class="' . $cls . '"' : '') . '>' . $h($cell) . '</td>';
        }
        echo '</tr>';
    }
    if (!$rows) echo '<tr><td colspan="' . count($columns) . '" class="text-center text-muted py-3">No stock found for this filter.</td></tr>';
    echo '</tbody><tfoot><tr>';
    foreach ($total_cells() as $k => $cell) echo '<th' . $align($columns[$k][1]) . '>' . $h($cell) . '</th>';
    echo '</tr></tfoot></table>';
    return ob_get_clean();
};
$table_css = '.sr-table{width:100%;border-collapse:collapse;font-size:13px}
.sr-table th,.sr-table td{border:1px solid #dee2e6;padding:4px 7px;vertical-align:middle}
.sr-table td{color:#212529}
.sr-table thead th{background:#111827;color:#fff;white-space:nowrap;font-weight:600}
.sr-table tfoot th{background:#e9ecef;font-weight:700;white-space:nowrap}
.sr-table .text-right{text-align:right}.sr-table .text-center{text-align:center}
.sr-table .sr-neg{color:#dc3545;font-weight:700}.sr-table .sr-zero{color:#adb5bd}.sr-table td.sr-total{font-weight:700;background:#f8f9fa}';

/* ---------- Print ---------- */
if ($export === 'print') {
    $wide = count($columns) > 7;
    ?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>Stock Report - <?= $h($branch_label) ?></title>
<style>
@page{size:A4 <?= $wide ? 'landscape' : 'portrait' ?>;margin:10mm}
body{font-family:Arial,Helvetica,sans-serif;color:#111;margin:0;padding:16px}
.sr-head{text-align:center;margin-bottom:10px}.sr-head h1{margin:0;font-size:20px}.sr-head .sr-sub{font-size:12px;color:#444;margin-top:2px}
.sr-head h2{margin:8px 0 2px;font-size:16px}
<?= $table_css ?>
.sr-table{font-size:11.5px}.sr-table thead{display:table-header-group}.sr-table tr{page-break-inside:avoid}
.sr-foot{text-align:center;font-size:10px;color:#666;margin-top:10px}
@media print{body{padding:0}.sr-table thead th{-webkit-print-color-adjust:exact;print-color-adjust:exact}}
</style></head>
<body onload="window.print()">
<div class="sr-head">
    <h1><?= $h($company['name'] ?? '') ?></h1>
    <div class="sr-sub"><?= $h(trim(($company['address'] ?? '') . (($company['phone'] ?? '') !== '' ? ' · Phone: ' . $company['phone'] : ''))) ?></div>
    <h2>Stock Report</h2>
    <div class="sr-sub">Branch: <strong><?= $h($branch_label) ?></strong><?= $filter_label !== '' ? ' · ' . $h($filter_label) : '' ?> · Date: <?= $h($printed_at) ?></div>
</div>
<?= $table_html() ?>
<div class="sr-foot">Powered by You2 Technologies</div>
</body></html><?php
    exit;
}

/* ---------- the page ---------- */
$query_for = static function (array $extra) {
    $params = array_filter(array_merge($_GET, $extra), fn($v) => $v !== '' && $v !== null && $v !== 0 && $v !== '0');
    return '?' . http_build_query($params);
};
require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<style>
<?= $table_css ?>
.sr-wrap{overflow:auto;max-height:calc(100vh - 250px)}
.sr-wrap .sr-table thead th{position:sticky;top:0;z-index:1}
.sr-wrap .sr-table tfoot th{position:sticky;bottom:0}
.sr-filters .form-control{height:32px;font-size:14px}
</style>
<section class="content pt-2"><div class="container-fluid">
<div class="card">
    <div class="card-header py-2 d-flex flex-wrap align-items-center" style="gap:.5rem">
        <h3 class="card-title mb-0"><i class="fas fa-warehouse mr-2 text-primary"></i>Stock Report</h3>
        <div class="ml-auto d-flex flex-wrap" style="gap:.4rem">
            <a href="<?= $h($query_for(['export' => 'print'])) ?>" target="_blank" class="btn btn-sm btn-outline-secondary"><i class="fas fa-print mr-1"></i>Print</a>
            <a href="<?= $h($query_for(['export' => 'pdf'])) ?>" class="btn btn-sm btn-outline-danger"><i class="fas fa-file-pdf mr-1"></i>PDF</a>
            <a href="<?= $h($query_for(['export' => 'excel'])) ?>" class="btn btn-sm btn-outline-success"><i class="fas fa-file-excel mr-1"></i>Excel</a>
        </div>
    </div>
    <div class="card-body p-2">
        <form method="get" class="sr-filters d-flex flex-wrap align-items-center mb-2" style="gap:.5rem">
            <select name="branch" class="form-control" style="width:200px" onchange="this.form.submit()"<?= $fixed_branch ? ' disabled' : '' ?>>
                <?php if (!$fixed_branch) { ?><option value="0">All Branches</option><?php } ?>
                <?php foreach ($all_branches as $bid => $b) { if ($fixed_branch && $bid !== $fixed_branch) continue; ?>
                    <option value="<?= $bid ?>"<?= $bid === $branch ? ' selected' : '' ?>><?= $h($b['branch_name']) ?></option>
                <?php } ?>
            </select>
            <select name="category" class="form-control" style="width:190px" onchange="this.form.submit()">
                <option value="0">All Categories</option>
                <?php foreach ($categories as $cid => $name) { ?><option value="<?= $cid ?>"<?= $cid === $category ? ' selected' : '' ?>><?= $h($name) ?></option><?php } ?>
            </select>
            <input type="text" name="q" value="<?= $h($q) ?>" class="form-control" style="width:220px" placeholder="Product name or code">
            <button class="btn btn-sm btn-primary"><i class="fas fa-search"></i></button>
            <div class="custom-control custom-checkbox ml-2">
                <input type="checkbox" class="custom-control-input" id="sr-zero" name="zero" value="1"<?= $show_zero ? ' checked' : '' ?> onchange="this.form.submit()">
                <label class="custom-control-label" for="sr-zero">Show zero stock</label>
            </div>
            <div class="custom-control custom-checkbox ml-2">
                <input type="checkbox" class="custom-control-input" id="sr-value" name="value" value="1"<?= $show_value ? ' checked' : '' ?> onchange="this.form.submit()">
                <label class="custom-control-label" for="sr-value">Show value (purchase cost)</label>
            </div>
        </form>
        <div class="sr-wrap"><?= $table_html() ?></div>
    </div>
</div>
</div></section>
<?php require_once '../includes/footer.php'; ?>
