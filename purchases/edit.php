<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/wallet_helper.php';
require_once '../includes/wallet_split_helper.php';
require_once '../includes/product_category_helper.php';
require_once '../includes/fifo_inventory_helper.php';
require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

$user_id = $_SESSION['user_id'];
ensure_fifo_inventory_tables($conn);
$housing_purchase = ($_SESSION['company_type'] ?? '') === 'Housing';
// Inventory & Sales: warranty and product serials of the received pieces.
require_once '../includes/service_warranty_helper.php';
$purchase_serial_enabled = product_serial_schema($conn);
if($purchase_serial_enabled) product_warranty_schema($conn);

$purchase_id = isset($_GET['id'])
    ? (int)$_GET['id']
    : 0;

if($purchase_id <= 0){

    die("Invalid Purchase");

}
$sql = "SELECT *
        FROM purchases
        WHERE id=?
        AND user_id=?";

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param(
    $stmt,
    "ii",
    $purchase_id,
    $user_id
);

mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);

$purchase = mysqli_fetch_assoc($result);

if(!$purchase){

    die("Purchase Not Found");

}
$suppliers = mysqli_query(

    $conn,

    "SELECT id,supplier_name

     FROM suppliers

     WHERE user_id='$user_id'" . restaurant_catalog_scope_sql($conn, '', true) . "

     ORDER BY supplier_name"

);
$products = mysqli_query(

    $conn,

    "SELECT p.id,
            p.product_name,
            p.sku,
            p.sub_category,
            c.category_name

     FROM products p
     LEFT JOIN product_categories c ON c.id=p.category_id AND c.user_id=p.user_id

     WHERE p.user_id='$user_id'" . restaurant_catalog_scope_sql($conn, 'p', true) . "
     AND (COALESCE(p.status,'active')<>'hidden' OR p.id IN (SELECT product_id FROM purchase_items WHERE purchase_id=" . (int)$purchase_id . "))

     ORDER BY product_name"

);

/* Wallets */

$wallets = active_wallets_result($conn, $user_id);
// Multi-wallet purchase: its saved split fills the wallet amount boxes.
$purchase_wallet_splits = wallet_splits_get($conn, $user_id, 'purchase', $purchase_id);

$sql = "SELECT *

        FROM purchase_items

        WHERE purchase_id=?";

$stmt = mysqli_prepare(
    $conn,
    $sql
);

mysqli_stmt_bind_param(
    $stmt,
    "i",
    $purchase_id
);

mysqli_stmt_execute($stmt);

$items =
    mysqli_stmt_get_result($stmt);
$grouped_items = [];
// Serials this purchase brought in, handed out to the lines of each product in order.
$purchase_line_serials = [];
$pw_map = [];
if($purchase_serial_enabled){
    $serial_rows = mysqli_query($conn, 'SELECT product_id, serial_no FROM product_serials WHERE user_id=' . (int)$user_id . " AND source_type='purchase' AND source_id=" . (int)$purchase_id . ' ORDER BY id');
    while($serial_rows && ($serial_row = mysqli_fetch_assoc($serial_rows))) $purchase_line_serials[(int)$serial_row['product_id']][] = $serial_row['serial_no'];
    $pw_rows = mysqli_query($conn, 'SELECT id, warranty_months, serial_enabled FROM products WHERE user_id=' . (int)$user_id . ' AND serial_enabled = 1');
    while($pw_rows && ($pw_row = mysqli_fetch_assoc($pw_rows))) $pw_map[(int)$pw_row['id']] = [(int)$pw_row['warranty_months'], 1];
}
while($line = mysqli_fetch_assoc($items)){
    $key = $line['product_id'] . ':' . $line['unit_cost'];
    if(!isset($grouped_items[$key])){
        $grouped_items[$key] = $line;
        $grouped_items[$key]['quantity'] = 0;
        $grouped_items[$key]['total_cost'] = 0;
        $grouped_items[$key]['variants'] = [];
    }
    $grouped_items[$key]['quantity'] += $line['quantity'];
    $grouped_items[$key]['total_cost'] += $line['total_cost'];
    $variant = (string)($line['variant_name'] ?? '');
    $grouped_items[$key]['variants'][$variant] = ($grouped_items[$key]['variants'][$variant] ?? 0) + $line['quantity'];
}
?>

<style>
    /* Same compact layout as Create Purchase. */
    .purchase-compact > .card-header{padding:.45rem 1rem}
    .purchase-compact > .card-body{padding:.6rem 1rem}
    .purchase-compact label{margin-bottom:.15rem;font-size:.92rem}
    .purchase-compact hr{margin:.55rem 0}
    .purchase-compact .alert{padding:.4rem .75rem;margin-bottom:.5rem}
    .purchase-compact #purchaseTable{margin-bottom:.4rem}
    .purchase-compact #purchaseTable th,.purchase-compact #purchaseTable td{padding:.35rem .5rem;vertical-align:middle}
    .pc-summary{display:grid;grid-template-columns:160px minmax(0,1fr);column-gap:12px;row-gap:6px;align-items:center}
    .pc-summary label{margin:0 !important}
    .pc-summary > div{grid-column:1 / -1}
    .pc-summary .form-control{height:calc(1.95rem + 2px);padding:.25rem .65rem}
    .pc-due-hidden{display:none !important}
    .purchase-compact textarea[name="notes"]{height:calc(2.25rem + 2px);min-height:calc(2.25rem + 2px);resize:vertical}
    .purchase-compact .form-group{margin-bottom:.5rem}
    @media (max-width:575.98px){.pc-summary{grid-template-columns:120px minmax(0,1fr)}}
    @media (min-width:992px){
        .purchase-compact .pc-bottom{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,2fr) minmax(0,1fr);column-gap:24px;align-items:start}
        .purchase-compact .pc-bottom > .row{grid-column:2;grid-row:1 / span 2;margin:0}
        .purchase-compact .pc-bottom > .row > .pc-summary{flex:0 0 100%;max-width:100%;padding:0}
        .purchase-compact .pc-bottom > .form-group{grid-column:3;grid-row:1}
        .purchase-compact .pc-bottom > .pc-actions{grid-column:3;grid-row:2}
        .purchase-compact .pc-bottom > .pc-actions .btn{flex:1 1 auto;padding:.45rem .5rem;font-size:1.05rem;white-space:nowrap}
        .purchase-compact .pc-bottom textarea[name="notes"]{height:calc(3.4rem + 2px)}
    }
</style>

<div class="card purchase-compact">

<div class="card-header">

<h3 class="card-title">

Edit Purchase

</h3>

</div>

<div class="card-body">

<?php if(isset($_SESSION['error'])){ ?>
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <?= htmlspecialchars($_SESSION['error']); ?>
        <button type="button" class="close" data-dismiss="alert" aria-label="Close">
            <span aria-hidden="true">&times;</span>
        </button>
    </div>
    <?php unset($_SESSION['error']); ?>
<?php } ?>

<form
method="post"
action="update.php">

<input
type="hidden"
name="purchase_id"
value="<?= $purchase_id; ?>">
<div class="row">

<div class="col-md-4">

<label><?= supplier_display_text('Supplier'); ?></label>

<select
name="supplier_id"
class="form-control supplier-select"
required>

<?php
while($supplier = mysqli_fetch_assoc($suppliers)){
?>

<option
value="<?= $supplier['id']; ?>"

<?= ($purchase['supplier_id']==$supplier['id'])
? 'selected'
: ''; ?>>

<?= htmlspecialchars($supplier['supplier_name']); ?>

</option>

<?php } ?>

</select>

</div>
<div class="col-md-4">

<label>Purchase Date</label>

<input
type="date"
name="purchase_date"
class="form-control"
value="<?= $purchase['purchase_date']; ?>">

</div>

</div>

<hr>
<table
class="table table-bordered"
id="purchaseTable">

<thead>

<tr>

<?php // Sale by Model (Invoice Settings): a Model box left of Product, as on Create Purchase. ?>
<?php require_once __DIR__ . '/../includes/sale_by_model_helper.php'; $sale_by_model_on = sale_by_model_enabled($conn, (int)$user_id); $sale_by_model_map = $sale_by_model_on ? sale_by_model_map($conn, (int)$user_id) : []; ?>
<?= $sale_by_model_on ? sale_by_model_th() : ''; ?>
<th>Product</th>
<th>Cost Price</th>
<th>Qty</th>
<th>Total</th>
<th>Action</th>

</tr>

</thead>

<tbody>
<?php
foreach($grouped_items as $item){
?>

<tr>

<?= $sale_by_model_on ? sale_by_model_td($sale_by_model_map) : ''; ?>

<td>

<select
name="product_id[]"
class="form-control product"
required>

<option value="">
Select Product
</option>

<?php

mysqli_data_seek($products,0);

while($product = mysqli_fetch_assoc($products)){

?>

<option
value="<?= $product['id']; ?>"

<?= ($product['id']==$item['product_id'])
? 'selected'
: ''; ?>>

<?php $product_label = product_option_label($product['product_name'], $product['sku'] ?? '', !$housing_purchase); if(!empty($product['category_name'])){ $product_label .= ' — ' . $product['category_name'] . (!empty($product['sub_category']) ? ' / ' . $product['sub_category'] : ''); } echo htmlspecialchars($product_label); ?>

</option>

<?php } ?>

</select>
<?php if($purchase_serial_enabled){
    $line_pid = (int)$item['product_id'];
    $line_serial_on = !empty($pw_map[$line_pid]);
    // A product with serials on but none saved for this purchase yet: an empty list, not null
    // (array_splice() needs an array; live Error Log 2027-01-01).
    if(!isset($purchase_line_serials[$line_pid]) || !is_array($purchase_line_serials[$line_pid])) $purchase_line_serials[$line_pid] = [];
    $line_serials = $line_serial_on ? array_splice($purchase_line_serials[$line_pid], 0, max(0, (int)$item['quantity'])) : [];
    $line_warranty = $item['warranty_months'] ?? null;
    if($line_warranty === null && $line_serial_on) $line_warranty = $pw_map[$line_pid][0];
?>
<div class="pw-box mt-1" style="<?= $line_serial_on ? '' : 'display:none' ?>" data-pid="<?= $line_pid ?>" data-serials="<?= htmlspecialchars(implode("
", $line_serials), ENT_QUOTES) ?>">
    <div class="input-group input-group-sm" style="max-width:230px">
        <div class="input-group-prepend"><span class="input-group-text" title="Warranty"><i class="fas fa-shield-alt text-success mr-1"></i>Warranty</span></div>
        <input type="number" min="0" max="600" step="1" name="line_warranty[]" class="form-control pw-months" value="<?= $line_serial_on && (int)$line_warranty > 0 ? (int)$line_warranty : '' ?>" title="Warranty (months)">
        <div class="input-group-append"><span class="input-group-text">mo</span></div>
    </div>
    <input type="hidden" name="line_serials[]" class="pw-serial-json">
    <div class="pw-serials mt-1"></div>
</div>
<?php } ?>

</td>

<td>

<input
type="number"
step="0.01"
min="0.01"
name="cost_price[]"
value="<?= $item['unit_cost']; ?>"
class="form-control cost_price"
required>

</td>

<td>

<input
type="number"
step="1"
min="1"
name="qty[]"
value="<?= $item['quantity']; ?>"
class="form-control qty"
required>

<div class="variant-fields mt-2">
<?php
$item_variants = product_variant_names($conn, (int)$item['product_id'], $user_id);
if($item_variants){
    $item_variants = array_unique(array_merge($item_variants, array_keys($item['variants'])));
    foreach($item_variants as $variant){
        if($variant === '' && empty($item['variants'][''])) continue;
?>
<label class="d-flex align-items-center small mb-1"><span class="mr-2" style="min-width:75px"><?= htmlspecialchars($variant ?: 'Unassigned'); ?></span><input type="number" min="0" step="1" class="form-control form-control-sm variant-qty" data-variant="<?= htmlspecialchars($variant, ENT_QUOTES); ?>" value="<?= (int)($item['variants'][$variant] ?? 0); ?>"></label>
<?php } } ?>
</div>

</td>

<td>

<input
type="number"
step="0.01"
name="line_total[]"
value="<?= $item['total_cost']; ?>"
class="form-control line_total"
readonly>

</td>

<td>

<button
type="button"
class="btn btn-danger removeRow">

Remove

</button>

</td>

</tr>

<?php } ?>

</tbody>

</table>
<button
type="button"
id="addRow"
class="btn btn-success">

Add Product

</button>

<hr>

<?php // Same layout as Create Purchase: summary in a centred column (each label left of its box);
      // Notes and Update Purchase to its right. ?>
<div class="pc-bottom">
<div class="row justify-content-center">
    <div class="col-md-8 col-lg-6 pc-summary">
        <label for="grand_total">Grand Total</label>
        <input type="number" step="0.01" id="grand_total" name="grand_total" value="<?= $purchase['total_amount']; ?>" class="form-control" readonly>

        <label for="paid_amount">Paid Amount</label>
        <input type="number" step="0.01" id="paid_amount" name="paid_amount" value="<?= $purchase['paid_amount']; ?>" class="form-control">
        <input type="hidden" id="payment_status" name="payment_status" value="<?= $purchase['payment_status']; ?>">

        <label for="due_amount">Due Amount</label>
        <input type="number" step="0.01" id="due_amount" name="due_amount" value="<?= $purchase['due_amount']; ?>" class="form-control" readonly>

        <label for="payment_wallet_id">Pay From Wallet</label>
        <select name="payment_wallet_id" id="payment_wallet_id" class="form-control">
            <?php
            mysqli_data_seek($wallets,0);
            while($wallet=mysqli_fetch_assoc($wallets)){
            ?>
            <option value="<?= $wallet['id']; ?>" <?= !$purchase_wallet_splits && $wallet['id']==$purchase['payment_wallet_id'] ? 'selected' : ''; ?>><?= htmlspecialchars($wallet['wallet_name']); ?></option>
            <?php } ?>
            <?= multi_wallet_option_html($conn, $user_id, (bool)$purchase_wallet_splits); ?>
        </select>
        <?= multi_wallet_panel_html($conn, $user_id, 'payment_wallet_id', '#paid_amount', true, $purchase_wallet_splits); ?>
    </div>
</div>

<div class="form-group">
    <label>Notes</label>
    <textarea name="notes" class="form-control" rows="3"><?= htmlspecialchars($purchase['notes']); ?></textarea>
</div>

<div class="d-flex pc-actions">
<button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Update Purchase</button>
</div>
</div>

<script>
// Due Amount shows only when there is a due (as on Create Purchase).
(function () {
    var box = document.querySelector('.pc-summary #due_amount');
    if (!box) return;
    var label = document.querySelector('.pc-summary label[for="due_amount"]');
    var shown = null;
    function sync() {
        var show = Math.abs(parseFloat(box.value) || 0) > 0.004;
        if (show === shown) return;
        shown = show;
        box.classList.toggle('pc-due-hidden', !show);
        if (label) label.classList.toggle('pc-due-hidden', !show);
    }
    sync();
    window.setInterval(sync, 250);
})();
</script>

</form>

</div>

</div>

<?php

$supplier_display_label = supplier_display_text('Supplier'); $page_script = <<<SCRIPT
<script>

$(function(){

    initProductSelect($("#purchaseTable"));
    initCustomerSupplierSelect($(document));

    $('#purchaseTable tbody tr').each(function(){ $(this).find('.qty').prop('readonly', $(this).find('.variant-qty').length > 0); });
    $('form[action="update.php"]').on('submit', function(){
        $('#purchaseTable tbody tr').each(function(index){
            $(this).find('.variant-qty').each(function(){ this.name='variant_quantity['+index+']['+this.dataset.variant+']'; });
        });
    });
    $(document).on('input change', '.variant-qty', function(){
        const row=$(this).closest('tr'); let total=0;
        row.find('.variant-qty').each(function(){ total+=Number(this.value)||0; });
        row.find('.qty').val(total); calculateRow(row);
    });

    calculateGrandTotal();

    $(document).on("change", ".product", function(){
        let row = $(this).closest("tr");
        let id = $(this).val();

        if(id === ""){
            row.find(".cost_price").val("");
            row.find(".line_total").val("");
            calculateGrandTotal();
            return;
        }

        $.ajax({
            url: "get_product.php",
            type: "POST",
            data: {product_id: id},
            dataType: "json",
            success: function(res){
                row.find(".cost_price").val(parseFloat(res.cost_price || 0) > 0 ? parseFloat(res.cost_price).toFixed(2) : "");
                let variantSelect=row.find(".variant-fields");
                variantSelect.empty();
                row.find('.qty').prop('readonly', (res.variants || []).length > 0).val((res.variants || []).length ? 0 : 1);
                if((res.variants || []).length){
                    res.variants.forEach(function(name){
                        const label=$('<label>').addClass('d-flex align-items-center small mb-1');
                        label.append($('<span>').addClass('mr-2').css('min-width','75px').text(name));
                        label.append($('<input>',{type:'number',min:0,step:1,value:0}).addClass('form-control form-control-sm variant-qty').attr('data-variant',name));
                        variantSelect.append(label);
                    });
                }
                calculateRow(row);
            }
        });
    });

    $(document).on("keyup change", ".cost_price,.qty", function(){
        calculateRow($(this).closest("tr"));
    });

    $("#paid_amount").on("keyup change", function(){
        calculateDue();
    });

    $("#addRow").click(function(){
        let row = $("#purchaseTable tbody tr:first").clone();

        row.find(".select2-container").remove();

        row.find("select")
            .val("")
            .removeClass("select2-hidden-accessible")
            .removeAttr("data-select2-id tabindex aria-hidden");

        row.find("option").removeAttr("data-select2-id");

        row.find(".cost_price").val("");
        row.find(".variant-fields").empty();
        row.find('.qty').prop('readonly', false);
        row.find(".qty").val(1);
        row.find(".line_total").val("");

        $("#purchaseTable tbody").append(row);
        initProductSelect(row);
        calculateGrandTotal();
    });

    $(document).on("click", ".removeRow", function(){
        if($("#purchaseTable tbody tr").length > 1){
            $(this).closest("tr").remove();
            calculateGrandTotal();
        }
    });

});

function initProductSelect(context){
    context.find(".product").each(function(){
        if($(this).hasClass("select2-hidden-accessible")){
            return;
        }

        $(this).select2({
            theme: "bootstrap4",
            width: "100%",
            placeholder: "Select Product",
            allowClear: true
        });
    });
}

function initCustomerSupplierSelect(context){
    context.find(".supplier-select").each(function(){
        if($(this).hasClass("select2-hidden-accessible")){
            return;
        }

        $(this).select2({
            theme: "bootstrap4",
            width: "100%",
            placeholder: "Select {$supplier_display_label}",
            allowClear: true
        });
    });
}

function calculateRow(row){
    let price = parseFloat(row.find(".cost_price").val()) || 0;
    let qty = parseFloat(row.find(".qty").val()) || 0;
    let total = price * qty;

    row.find(".line_total").val(total.toFixed(2));
    calculateGrandTotal();
}

function calculateGrandTotal(){
    let grand = 0;

    $(".line_total").each(function(){
        grand += parseFloat($(this).val()) || 0;
    });

    $("#grand_total").val(grand.toFixed(2));
    calculateDue();
}

function calculateDue(){
    let grand = parseFloat($("#grand_total").val()) || 0;
    let paid = parseFloat($("#paid_amount").val()) || 0;
    let due = grand - paid;

    if(due < 0){
        due = 0;
    }

    $("#due_amount").val(due.toFixed(2));

    let status = "due";

    if(grand > 0 && due <= 0){
        status = "paid";
    }else if(paid > 0){
        status = "partial";
    }

    $("#payment_status").val(status);

    $("#payment_wallet_id").prop("required", paid > 0);
}

</script>
SCRIPT;
if($purchase_serial_enabled){
    $page_script .= product_serial_taken_script($conn, (int)$user_id, ['purchase', (int)$purchase_id]) . product_serial_box_script() . '<script>
// Edit purchase: warranty and one serial for each piece of a Product Serial product.
$(function(){
    var info = ' . json_encode((object)$pw_map) . ';
    function refresh(row){
        var box = row.find(".pw-box"); if(!box.length) return;
        var pid = String(row.find(".product").val() || "");
        var meta = info[pid] || [0, 0];
        box.toggle(!!meta[1]);
        if(String(box.attr("data-pid")) !== pid){
            box.attr("data-pid", pid).attr("data-serials", "");
            box.find(".pw-months").val(meta[1] && meta[0] > 0 ? meta[0] : "");
            box.find(".pw-serials").empty();
        }
        var holder = box.find(".pw-serials");
        if(!meta[1]){ holder.empty(); collect(row); return; }
        var qty = Math.max(0, parseInt(row.find(".qty").val(), 10) || 0);
        var item = holder.children().first();
        if(!item.length){
            item = $("<div>").append($("<div>").addClass("ps-box").attr("data-value", box.attr("data-serials") || ""));
            holder.append(item); window.psBoxInit(item[0]);
        }
        window.psBoxSetNeed(item.find(".ps-box")[0], qty);
        collect(row);
    }
    function collect(row){
        var values = row.find(".pw-serials .ps-tag").map(function(){ return this.dataset.serial; }).get();
        row.find(".pw-serial-json").val(values.length ? JSON.stringify({"__none__": values.join("\n")}) : "");
    }
    function refreshAll(){ $("#purchaseTable tbody tr").each(function(){ refresh($(this)); }); }
    $(document).on("change input", "#purchaseTable .product, #purchaseTable .qty", function(){ refresh($(this).closest("tr")); });
    document.addEventListener("ps:change", function(e){ var row = $(e.target).closest("tr"); if(row.length) collect(row); });
    $("#addRow").on("click", function(){ var row = $("#purchaseTable tbody tr:last"); var box = row.find(".pw-box"); box.attr("data-pid", "").attr("data-serials", ""); box.find(".pw-serials").empty(); box.find(".pw-months").val(""); row.find(".pw-serial-json").val(""); refresh(row); });
    $("form").on("submit", function(){ $("#purchaseTable tbody tr").each(function(){ collect($(this)); }); });
    refreshAll();
});
</script>';
}

if(!empty($sale_by_model_on)) $page_script .= sale_by_model_script('#purchaseTable', $sale_by_model_map);
// Keyboard: the page opens on the Vendor box; Tab goes on, Esc goes back (assets/js/form_key_nav.js).
$page_script = ($page_script ?? '') . '<script src="' . htmlspecialchars(app_path('assets/js/form_key_nav.js') . '?v=' . (int)@filemtime(dirname(__DIR__) . '/assets/js/form_key_nav.js')) . '"></script><script>FormKeyNav(' . json_encode('.supplier-select') . ');</script>';
require_once '../includes/footer.php';
?>
