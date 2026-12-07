<?php
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/invoice_posting_helper.php';
require_once '../includes/booking_invoice_helper.php';
require_once '../includes/staff_ledger_helper.php';
require_once '../includes/branch_context_helper.php';
require_once '../includes/report_owner_scope_helper.php';
require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

$user_id=(int)$_SESSION['user_id']; ensure_invoice_posting_columns($conn); ensure_booking_invoice_table($conn); if($user_id>0){ ensure_booking_invoice_type_table($conn,$user_id); ensure_branch_accounting_columns($conn,$user_id); } ensure_staff_ledger_table($conn);
$invoice_scope=branch_scope_sql($conn,'i'); $sales_scope=branch_scope_sql($conn,'bi'); $expense_scope=branch_scope_sql($conn,'e'); $ledger_scope=branch_scope_sql($conn,'l');
$invoice_owner_scope=report_owner_scope_sql('i',$user_id); $sales_owner_scope=report_owner_scope_sql('bi',$user_id); $expense_owner_scope=report_owner_scope_sql('e',$user_id); $ledger_owner_scope=report_owner_scope_sql('l',$user_id);
// Date range, as in the Sales and Expense reports: today by default.
$valid_date=static function($value){ $d=DateTime::createFromFormat('!Y-m-d',(string)$value); return $d&&$d->format('Y-m-d')===$value?$value:''; };
$from=$valid_date($_GET['from']??'')?:date('Y-m-d'); $to=$valid_date($_GET['to']??'')?:date('Y-m-d');
if($from>$to){ [$from,$to]=[$to,$from]; }
$year=(int)substr($to,0,4);
// Profit per Invoice: each posted invoice's sale less the stock cost (FIFO) of its items.
require_once '../includes/project_package_helper.php';
$profit_company_type=$user_id>0?project_package_company_type($conn,$user_id):'';
$profit_with_cost=in_array($profit_company_type,['Stock Product','Fashion house'],true);
$h=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
$link=static fn($f,$t)=>'?'.http_build_query(['from'=>$f,'to'=>$t]);
$cost_line="CASE WHEN ii.cost_amount<>0 THEN ii.cost_amount ELSE ii.quantity*COALESCE(p.purchase_price,0) END";
?>
<section class="content"><div class="container-fluid">
<div class="card report-filter"><div class="card-header"><h3 class="card-title"><i class="fas fa-file-invoice-dollar mr-2"></i>Profit per Invoice</h3></div><div class="card-body">
<form method="get"><div class="row align-items-end">
    <div class="col-md-4 form-group"><label for="pr-from">From</label><input id="pr-from" type="date" name="from" class="form-control" value="<?=$h($from)?>" max="<?=date('Y-m-d')?>"></div>
    <div class="col-md-4 form-group"><label for="pr-to">To</label><input id="pr-to" type="date" name="to" class="form-control" value="<?=$h($to)?>" max="<?=date('Y-m-d')?>"></div>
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
    // Two buttons can give the same dates (e.g. Last 7 days and This Month on the 7th): only the
    // one that was clicked (range=) is highlighted, or the first match when the dates were typed.
    $quick_active = $quick_from === $from && $quick_to === $to && (isset($_GET['range']) ? $_GET['range'] === $quick_label : empty($quick_found));
    if ($quick_active) $quick_found = true; ?>
    <a class="btn btn-sm <?= $quick_active ? 'btn-secondary active' : 'btn-outline-secondary' ?>" href="<?= $h($link($quick_from, $quick_to) . '&range=' . rawurlencode($quick_label)) ?>"><?= $h($quick_label) ?></a>
<?php } ?>
    <button type="button" onclick="window.print()" class="btn btn-sm btn-info ml-auto"><i class="fas fa-print mr-1"></i>Print</button>
</div>
</div></div>
<div class="report-print-heading d-none">
    <div class="print-brand">YOU2 <span>TECHNOLOGIES</span></div>
    <div class="print-document-title">Profit per Invoice</div>
    <div class="print-report-meta"><span>Report period: <?=$h(app_date($from).' – '.app_date($to))?></span><span>Generated: <?=date('d M Y, h:i A')?></span></div>
</div>
<?php if(!$profit_with_cost){ ?><div class="alert alert-info">Profit per Invoice is for Inventory &amp; Sales and Fashion companies (it needs the purchase price of the goods sold).</div><?php } ?>
<?php
// Profit per invoice (stock companies): sale total less the stock cost of its items.
$invoice_profits=[];
if($profit_with_cost){
    $stmt=mysqli_prepare($conn,"SELECT i.id,i.invoice_no,i.invoice_date,i.customer_name,i.total_amount,COALESCE(SUM({$cost_line}),0) cost FROM invoices i LEFT JOIN invoice_items ii ON ii.invoice_id=i.id LEFT JOIN products p ON p.id=ii.product_id WHERE 1=1 {$invoice_owner_scope} {$invoice_scope} AND COALESCE(i.accounting_status,'posted')='posted' AND i.invoice_date BETWEEN ? AND ? GROUP BY i.id,i.invoice_no,i.invoice_date,i.customer_name,i.total_amount ORDER BY i.invoice_date DESC,i.id DESC");
    if($stmt){ mysqli_stmt_bind_param($stmt,'ss',$from,$to); mysqli_stmt_execute($stmt); $result=mysqli_stmt_get_result($stmt); while($row=mysqli_fetch_assoc($result)) $invoice_profits[]=$row; }
}
if($profit_with_cost){ $ip_sales=array_sum(array_map(fn($r)=>(float)$r['total_amount'],$invoice_profits)); $ip_cost=array_sum(array_map(fn($r)=>(float)$r['cost'],$invoice_profits)); ?>
<style>#invoice-profit td,#invoice-profit th{word-break:break-word;vertical-align:middle}#invoice-profit td:nth-child(n+4),#invoice-profit th:nth-child(n+4){white-space:nowrap}</style>
<div class="card"><div class="card-header"><h3 class="card-title">Invoices</h3></div><div class="card-body">
<p class="text-muted small mb-2">Invoices from <strong><?=$h(app_date($from))?></strong> to <strong><?=$h(app_date($to))?></strong> .</p>
<table id="invoice-profit" class="table table-bordered table-striped table-sm mb-0" style="table-layout:fixed;width:100%">
<colgroup><col style="width:11%"><col style="width:18%"><col style="width:25%"><col style="width:12%"><col style="width:12%"><col style="width:12%"><col style="width:10%"></colgroup>
<thead><tr><th>Date</th><th>Invoice No</th><th>Customer</th><th class="text-right">Sale</th><th class="text-right">Purchase Price</th><th class="text-right">Profit</th><th class="text-right">Margin</th></tr></thead>
<tbody><?php foreach($invoice_profits as $ip){ $ip_profit=(float)$ip['total_amount']-(float)$ip['cost']; $ip_margin=(float)$ip['total_amount']!=0?$ip_profit/(float)$ip['total_amount']*100:0; ?>
<tr><td data-order="<?=$h($ip['invoice_date'])?>"><?=$h(app_date($ip['invoice_date']))?></td><td><a href="<?=$h(app_path('sales/print_invoice.php'))?>?id=<?=(int)$ip['id']?>" target="_blank" title="Print invoice"><?=$h($ip['invoice_no'])?></a></td><td><?=$h((string)$ip['customer_name'])?></td><td class="text-right"><?=number_format((float)$ip['total_amount'],2)?></td><td class="text-right"><?=number_format((float)$ip['cost'],2)?></td><td class="text-right font-weight-bold <?=$ip_profit<0?'text-danger':'text-success'?>"><?=number_format($ip_profit,2)?></td><td class="text-right"><?=number_format($ip_margin,1)?>%</td></tr>
<?php } ?></tbody>
<tfoot><tr><th colspan="3">Total (<?=count($invoice_profits)?> invoices)</th><th class="text-right"><?=number_format($ip_sales,2)?></th><th class="text-right"><?=number_format($ip_cost,2)?></th><th class="text-right <?=$ip_sales-$ip_cost<0?'text-danger':'text-success'?>"><?=number_format($ip_sales-$ip_cost,2)?></th><th class="text-right"><?=$ip_sales!=0?number_format(($ip_sales-$ip_cost)/$ip_sales*100,1):'0.0'?>%</th></tr></tfoot>
</table></div></div>
<?php } ?>
</div></section>
<?php $page_script='<script>$(function(){ if($.fn.DataTable && document.getElementById("invoice-profit")) $("#invoice-profit").DataTable({order:[[0,"desc"]],pageLength:25,autoWidth:false,columnDefs:[{targets:[3,4,5,6],className:"text-right"}],language:{emptyTable:"No invoices in this period."}}); });</script><style>@media print{.main-header,.main-sidebar,.main-footer,.report-filter,.btn,.dataTables_length,.dataTables_filter,.dataTables_paginate,.dataTables_info{display:none!important}.content-wrapper{margin:0!important}.report-print-heading{display:block!important;text-align:center;margin-bottom:10px}}</style>';require_once '../includes/footer.php';?>
