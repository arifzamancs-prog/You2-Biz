<?php
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/fifo_inventory_helper.php';
require_once '../includes/product_image_helper.php';
require_once '../includes/project_package_helper.php';

$user_id = (int)($_SESSION['user_id'] ?? 0);
if (!fifo_inventory_damage_return_enabled($conn, $user_id)) { header('Location: invoice_list.php'); exit; }
ensure_fifo_inventory_tables($conn);
if (is_manager_user() && !manager_has_permission('stock_sales')) { http_response_code(403); exit('Sales access is required.'); }
$branch_id = selected_branch_id($conn, true);
if ($branch_id <= 0) { http_response_code(403); exit('Current branch is not configured.'); }
$message = $_SESSION['damage_return_message'] ?? ''; unset($_SESSION['damage_return_message']); $error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $id = fifo_inventory_request_damage_return($conn, $user_id, $branch_id, (int)($_POST['product_id'] ?? 0), (string)($_POST['variant_name'] ?? ''), (float)($_POST['quantity'] ?? 0), (string)($_POST['request_key'] ?? ''), (string)($_POST['note'] ?? ''));
        $_SESSION['damage_return_message'] = "Damaged-return request #{$id} sent to warehouse."; header('Location: damaged_return.php'); exit;
    } catch (Throwable $e) { $error = $e->getMessage(); }
}
$damage_qty = fifo_inventory_damage_available($conn, $user_id, $branch_id);
$damage_options = [];
if ($damage_qty) {
    $product_rows = mysqli_query($conn, "SELECT id, product_name, sku FROM products WHERE user_id={$user_id} AND id IN (" . implode(',', array_map('intval', array_keys($damage_qty))) . ") ORDER BY product_name");
    while($product_row = mysqli_fetch_assoc($product_rows)) {
        $product_id = (int)$product_row['id'];
        ksort($damage_qty[$product_id]);
        foreach($damage_qty[$product_id] as $variant => $available) {
            if ($available <= 0.0001) continue;
            if (!isset($damage_options[$product_id])) $damage_options[$product_id] = ['name'=>$product_row['product_name'], 'sku'=>$product_row['sku'], 'variants'=>[]];
            $damage_options[$product_id]['variants'][] = ['name'=>(string)$variant, 'quantity'=>(float)$available];
        }
    }
}
$returns = mysqli_query($conn, "SELECT dr.*,p.product_name,p.sku,b.branch_name FROM stock_damage_returns dr INNER JOIN products p ON p.id=dr.product_id INNER JOIN branches b ON b.id=dr.branch_id WHERE dr.user_id={$user_id} AND dr.branch_id={$branch_id} ORDER BY dr.id DESC LIMIT 200");
require_once '../includes/header.php'; require_once '../includes/navbar.php'; require_once '../includes/sidebar.php';
?>
<section class="content"><div class="container-fluid">
<div class="card card-outline card-danger"><div class="card-header"><h3 class="card-title"><i class="fas fa-exchange-alt mr-2"></i>Return Damaged Product to Main Warehouse</h3></div><div class="card-body">
<?php if($message){ ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php } ?><?php if($error){ ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php } ?>
<p class="text-muted">A submitted damaged item is locked from sales. Branch stock is deducted only when warehouse accepts it.</p>
<form method="post"><input type="hidden" name="stock_csrf" value="<?= htmlspecialchars(stock_csrf_token()) ?>"><input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(24)) ?>"><div class="form-row">
<div class="form-group col-md-4"><label>Product</label><select name="product_id" id="damage-product" class="form-control" required><option value="">Select damaged product</option><?php foreach($damage_options as $id=>$p){ ?><option value="<?= $id ?>"><?= htmlspecialchars($p['name']) ?><?= $p['sku'] ? ' — '.htmlspecialchars($p['sku']) : '' ?></option><?php } ?></select></div>
<div class="form-group col-md-3 d-none" id="damage-variant-group"><label for="damage-variant">Variant</label><select name="variant_name" id="damage-variant" class="form-control"><option value="">Select product first</option></select></div>
<div class="form-group col-md-2"><label>Quantity</label><input type="number" name="quantity" id="damage-quantity" class="form-control" min="1" step="1" required></div><div class="form-group col-md-3"><label>Note</label><input name="note" class="form-control" maxlength="500"></div></div><button class="btn btn-danger"><i class="fas fa-truck mr-1"></i>Send Return Request</button></form>
</div></div>
<div class="card"><div class="card-header"><h3 class="card-title">My Damaged Returns</h3></div><div class="card-body table-responsive"><table data-datatable class="table table-bordered table-striped" style="table-layout:fixed;min-width:1150px"><colgroup><col style="width:13%"><col style="width:23%"><col style="width:10%"><col style="width:6%"><col style="width:13%"><col style="width:9%"><col style="width:9%"><col style="width:17%"></colgroup><thead><tr><th>Date</th><th>Product</th><th>Variant</th><th>Qty</th><th>Return To</th><th>Status</th><th>Action</th><th>Note</th></tr></thead><tbody><?php while($r=mysqli_fetch_assoc($returns)){ ?><tr><td><?= htmlspecialchars(app_datetime($r['created_at'])) ?></td><td><?= htmlspecialchars($r['product_name']) ?><?= !empty($r['sku']) ? ' [' . htmlspecialchars($r['sku']) . ']' : '' ?></td><td><?= htmlspecialchars($r['variant_name'] ?: '-') ?></td><td><?= number_format((float)$r['quantity'],0) ?></td><td>Main Warehouse</td><td><span class="badge badge-<?= $r['status']==='pending'?'warning':($r['status']==='accepted'?'info':'secondary') ?>"><?= htmlspecialchars(ucfirst($r['status'])) ?></span></td><td><a href="print_damage_return.php?id=<?= (int)$r['id'] ?>" target="_blank" class="btn btn-sm btn-outline-primary"><i class="fas fa-print mr-1"></i>Print</a></td><td class="text-break"><?= htmlspecialchars($r['note']) ?></td></tr><?php } ?></tbody></table></div></div>
</div></section>
<script>
const product=document.getElementById('damage-product'), variant=document.getElementById('damage-variant'), quantity=document.getElementById('damage-quantity'), damagedOptions=<?= json_encode($damage_options, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
product.addEventListener('change', function(){ const item=damagedOptions[this.value]; variant.innerHTML=''; quantity.value=''; quantity.removeAttribute('max'); if(!item){ variant.innerHTML='<option value="">Select damaged product first</option>'; document.getElementById('damage-variant-group').classList.add('d-none'); return; } item.variants.forEach(v=>{ const option=document.createElement('option'); option.value=v.name; option.textContent=(v.name || 'Qty')+' (Damaged available: '+v.quantity+')'; option.dataset.available=v.quantity; variant.appendChild(option); }); document.getElementById('damage-variant-group').classList.toggle('d-none', !item.variants.some(v=>v.name!=='')); variant.dispatchEvent(new Event('change')); });
variant.addEventListener('change', function(){ const available=this.selectedOptions[0]?.dataset.available || ''; quantity.max=available; });
</script>
<?php require_once '../includes/footer.php'; ?>
