<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/product_category_helper.php';
require_once '../includes/variant_split_helper.php';

$user_id = $_SESSION['user_id'];
$variants_enabled = product_variants_enabled($conn, $user_id);
ensure_fifo_only_product_categories($conn, $user_id);
ensure_product_variant_schema($conn);
ensure_product_subcategory_schema($conn);
variant_split_schema($conn);

$id = isset($_GET['id'])
    ? (int)$_GET['id']
    : 0;

$sql = "SELECT *
        FROM product_categories
        WHERE id=?
        AND user_id=?";

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param(
    $stmt,
    "ii",
    $id,
    $user_id
);

mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);

$category = mysqli_fetch_assoc($result);

if(!$category){

    die('Category Not Found');

}

$message = '';
$message_type = '';
$category_in_use = product_category_has_usage($conn, $id, $user_id);

// Variants with stock or history on this category's products stay (they can be renamed, not removed).
$locked_variants = product_category_locked_variants($conn, $user_id, $id);

if($_SERVER['REQUEST_METHOD']=='POST'){

    $category_name =
    trim($_POST['category_name']);
    $sub_category = implode(', ', product_variant_options_from_text($_POST['sub_category_options'] ?? ''));

    $category_type = restaurant_catalog_enabled($conn, $user_id) && ($_POST['category_type'] ?? '') === 'non_stock'
        ? 'non_stock' : 'stock_product';

    $status =
    $_POST['status'];
    $variant_options = $variants_enabled
        ? implode(', ', product_variant_options_from_text($_POST['variant_options'] ?? ''))
        : (string)($category['variant_options'] ?? '');

    $new_variant_list = product_variant_options_from_text($variant_options);
    $new_variants_lower = array_map('mb_strtolower', $new_variant_list);

    // Renamed locked variants: [[old, new], ...]. A locked variant can't be removed, but it can be renamed.
    $variant_renames = [];
    $rename_error = '';
    $locked_lower = array_map('mb_strtolower', $locked_variants);
    if($variants_enabled){
        $posted_renames = json_decode((string)($_POST['variant_renames'] ?? ''), true);
        foreach(is_array($posted_renames) ? $posted_renames : [] as $from => $to){
            $from = trim((string)$from);
            $to = trim(preg_replace('/\s+/', ' ', str_replace([',', ';', "\r", "\n"], ' ', (string)$to)));
            $from_index = array_search(mb_strtolower($from), $locked_lower, true);
            if($from_index === false || $to === '' || $to === $locked_variants[$from_index]) continue;
            $from = $locked_variants[$from_index];
            $to_lower = mb_strtolower($to);
            if(mb_strlen($to) > 100){
                $rename_error = 'Variant name is too long: ' . $to . '.';
            }elseif(count(array_keys($new_variants_lower, $to_lower, true)) !== 1
                || ($to_lower !== mb_strtolower($from) && in_array($to_lower, $locked_lower, true))){
                $rename_error = 'Cannot rename ' . $from . ' to ' . $to . ': that variant name already exists.';
            }else{
                $variant_renames[] = [$from, $to];
            }
        }
    }
    $renamed_from_lower = array_map(function($pair){ return mb_strtolower($pair[0]); }, $variant_renames);

    $removed_locked_variants = $variants_enabled
        ? array_values(array_filter($locked_variants, function($variant) use ($new_variants_lower, $renamed_from_lower){ $key = mb_strtolower($variant); return !in_array($key, $new_variants_lower, true) && !in_array($key, $renamed_from_lower, true); }))
        : [];

    if($rename_error !== ''){
        $message = $rename_error;
        $message_type = 'danger';
    }elseif ($category_type !== $category['category_type'] && $category_in_use) {
        $message = 'This category is in use. Create a new category to use a different product type.';
        $message_type = 'danger';
    }elseif($removed_locked_variants){
        $message = 'These variants have stock or history and cannot be removed (rename them instead): ' . implode(', ', $removed_locked_variants) . '.';
        $message_type = 'danger';
    }elseif($category_name === ''){
        $message = 'Category name is required.';
        $message_type = 'danger';
    }elseif(product_category_name_exists($conn, $user_id, $category_name, $id)){
        $message = 'This category name already exists.';
        $message_type = 'danger';
    }else{
    $sql = "UPDATE product_categories
            SET
                category_name=?,
                sub_category=?,
                variant_options=?,
                category_type=?,
                status=?
            WHERE id=?
            AND user_id=?";

    $stmt = mysqli_prepare(
        $conn,
        $sql
    );

    mysqli_stmt_bind_param(
        $stmt,
        "sssssii",
        $category_name,
        $sub_category,
        $variant_options,
        $category_type,
        $status,
        $id,
        $user_id
    );

    // Variants added to a category that had none: its products move onto the first variant,
    // and each branch/warehouse can split that stock by variant once from My Stock.
    $first_variants_added = $variants_enabled
        && trim((string)($category['variant_options'] ?? '')) === ''
        && product_variant_options_from_text($variant_options);

    mysqli_begin_transaction($conn);
    try{
        $saved = mysqli_stmt_execute($stmt);
        if($saved && $first_variants_added){
            variant_split_autoassign_category($conn, $user_id, $id, product_variant_options_from_text($variant_options));
        }
        if($saved && $variants_enabled && !$first_variants_added){
            $saved = product_category_rename_variants($conn, $user_id, $id, $variant_renames)
                && product_category_sync_product_variants($conn, $user_id, $id, $new_variant_list);
        }
        if($saved){
            mysqli_commit($conn);
        }else{
            mysqli_rollback($conn);
        }
    }catch(Throwable $e){
        mysqli_rollback($conn);
        error_log($e->getMessage());
        $saved = false;
    }

    if($saved){

        header(
            "Location: index.php"
        );

        exit;

    }else{

        $message =
        "Update Failed";

        $message_type =
        "danger";
    }
    }
}

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

?>

<div class="card">

    <div class="card-header">

        <h3 class="card-title">

            <i class="fas fa-edit mr-2"></i>

            Edit Category

        </h3>

    </div>

    <div class="card-body">

        <?php if($message){ ?>

            <div class="alert alert-<?= $message_type; ?>">

                <?= htmlspecialchars($message); ?>

            </div>

        <?php } ?>

        <form method="post">
            <?php if (restaurant_catalog_enabled($conn, $user_id)) { ?>
            <div class="form-group">
                <label for="category_type">Product Type</label>
                <?php if($category_in_use){ ?><input type="hidden" name="category_type" value="<?= htmlspecialchars($category['category_type']) ?>"><small class="d-block text-muted mb-1">Locked: this category already has products.</small><?php } ?>
                <select id="category_type" <?= $category_in_use ? 'disabled' : 'name="category_type"' ?> class="form-control">
                    <option value="non_stock" <?= $category['category_type'] === 'non_stock' ? 'selected' : '' ?>>Non Stock</option>
                    <option value="stock_product" <?= $category['category_type'] === 'stock_product' ? 'selected' : '' ?>>Stock Product</option>
                </select>
            </div>
            <?php } ?>

            <div class="form-group">

                <label>
                    Category Name
                </label>

                <input
                    type="text"
                    name="category_name"
                    class="form-control"
                    value="<?= htmlspecialchars($category['category_name']); ?>"
                    required>

            </div>

            <?php if (!restaurant_catalog_enabled($conn, $user_id)) { ?>
            <div class="form-group">
                <label>Sub Cat. <small class="text-muted">(Optional)</small></label>
                <input type="hidden" name="sub_category_options" id="sub_category_options" value="<?= htmlspecialchars($category['sub_category'] ?? ''); ?>">
                <div class="input-group">
                    <input type="text" id="sub_category_value" class="form-control" placeholder="Type a sub category">
                    <div class="input-group-append"><button class="btn btn-primary" id="add_sub_category" type="button" title="Add sub category"><i class="fas fa-plus"></i></button></div>
                </div>
                <div id="sub_category_list" class="mt-2 d-flex flex-wrap"></div>
            </div>

            <?php if ($variants_enabled) { ?><div class="form-group">
                <label>Variants <small class="text-muted">(Optional<?= $locked_variants ? '; 🔒 variants with stock or history cannot be removed, only renamed' : '' ?>)</small></label>
                <input type="hidden" name="variant_options" id="variant_options" value="<?= htmlspecialchars($category['variant_options'] ?? ''); ?>">
                <input type="hidden" name="variant_renames" id="variant_renames" value="">
                <?php if($locked_variants){ ?><small class="d-block text-muted mb-1"><i class="fas fa-pencil-alt"></i> Click the pencil on a 🔒 variant to rename it.</small><?php } ?>
                <div class="input-group">
                    <input type="text" id="variant_value" class="form-control" list="common_variants" placeholder="Select or type a variant">
                    <datalist id="common_variants"><option value="Small"><option value="Medium"><option value="Large"><option value="XL"><option value="XXL"></datalist>
                    <div class="input-group-append"><button class="btn btn-primary" id="add_variant" type="button" title="Add variant"><i class="fas fa-plus"></i></button></div>
                </div>
                <div id="variant_list" class="mt-2 d-flex flex-wrap"></div>
            </div><?php } ?>
            <?php } ?>

            <div class="form-group">

                <label>
                    Status
                </label>

                <select
                    name="status"
                    class="form-control">

                    <option
                        value="active"
                        <?= $category['status']=='active'?'selected':''; ?>>

                        Active

                    </option>

                    <option
                        value="inactive"
                        <?= $category['status']=='inactive'?'selected':''; ?>>

                        Inactive

                    </option>

                </select>

            </div>

            <button
                type="submit"
                class="btn btn-primary">

                <i class="fas fa-save"></i>

                Update Category

            </button>

            <a
                href="index.php"
                class="btn btn-secondary">

                Back

            </a>

        </form>

    </div>

</div>

<?php if (!restaurant_catalog_enabled($conn, $user_id)) { ?>
<script>
(function(){
    const source=document.getElementById('sub_category_value'), hidden=document.getElementById('sub_category_options'), list=document.getElementById('sub_category_list'), add=document.getElementById('add_sub_category');
    let subCategories=hidden.value.split(/[,\r\n]+/).map(value=>value.trim()).filter(Boolean);
    function render(){ hidden.value=subCategories.join(', '); list.innerHTML=''; subCategories.forEach((name,index)=>{const tag=document.createElement('span'); tag.className='badge badge-info mr-2 mb-2 p-2'; tag.textContent=name+' '; const remove=document.createElement('button'); remove.type='button'; remove.className='btn btn-link btn-sm p-0 ml-1 text-white'; remove.setAttribute('aria-label','Remove '+name); remove.innerHTML='<i class="fas fa-times"></i>'; remove.onclick=()=>{subCategories.splice(index,1);render();}; tag.appendChild(remove);list.appendChild(tag);}); }
    function addSubCategory(){let added=false; source.value.split(/[,;]/).map(item=>item.trim()).filter(Boolean).forEach(name=>{if(!subCategories.some(item=>item.toLowerCase()===name.toLowerCase())){subCategories.push(name);added=true;}}); if(added)render(); source.value='';source.focus();}
    add.addEventListener('click',addSubCategory);source.addEventListener('keydown',event=>{if(event.key==='Enter'){event.preventDefault();addSubCategory();}});render();
})();
<?php if ($variants_enabled) { ?>
(function(){
    const source=document.getElementById('variant_value'), hidden=document.getElementById('variant_options'), list=document.getElementById('variant_list'), add=document.getElementById('add_variant');
    let variants=hidden.value.split(/[,\r\n]+/).map(value=>value.trim()).filter(Boolean);
    const lockedNames=<?= json_encode($locked_variants, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const renamesInput=document.getElementById('variant_renames');
    // Locked variants: current lowercase name -> original name (a rename keeps the original as the key).
    const locked=new Map(lockedNames.map(name=>[name.toLowerCase(),name]));
    const renames={};
    locked.forEach((original,name)=>{ if(!variants.some(item=>item.toLowerCase()===name)){ variants.push(original); } });
    function renameVariant(index){
        const current=variants[index], original=locked.get(current.toLowerCase());
        let next=window.prompt('Rename variant "'+current+'" to:\n(The new name is used on all products, stock and history of this category.)',current);
        if(next===null) return;
        next=next.replace(/[,;\r\n]+/g,' ').replace(/\s+/g,' ').trim();
        if(next===''||next===current) return;
        if(variants.some((item,i)=>i!==index&&item.toLowerCase()===next.toLowerCase())){ window.alert('A variant named "'+next+'" already exists.'); return; }
        locked.delete(current.toLowerCase()); locked.set(next.toLowerCase(),original);
        variants[index]=next;
        if(next===original) delete renames[original]; else renames[original]=next;
        renamesInput.value=JSON.stringify(renames);
        render();
    }
    function render(){ hidden.value=variants.join(', '); list.innerHTML=''; variants.forEach((name,index)=>{const tag=document.createElement('span'); tag.className='badge badge-info mr-2 mb-2 p-2'; if(locked.has(name.toLowerCase())){const original=locked.get(name.toLowerCase());tag.className='badge badge-secondary mr-2 mb-2 p-2';tag.title='Has stock or history, cannot be removed. Click the pencil to rename.';tag.textContent='🔒 '+name+(original!==name?' (was '+original+')':'')+' ';const edit=document.createElement('button');edit.type='button';edit.className='btn btn-link btn-sm p-0 ml-1 text-white';edit.setAttribute('aria-label','Rename '+name);edit.innerHTML='<i class="fas fa-pencil-alt"></i>';edit.onclick=()=>renameVariant(index);tag.appendChild(edit);list.appendChild(tag);return;} tag.textContent=name+' '; const remove=document.createElement('button'); remove.type='button'; remove.className='btn btn-link btn-sm p-0 ml-1 text-white'; remove.setAttribute('aria-label','Remove '+name); remove.innerHTML='<i class="fas fa-times"></i>'; remove.onclick=()=>{variants.splice(index,1);render();}; tag.appendChild(remove);list.appendChild(tag);}); }
    function addVariant(){let added=false; source.value.split(/[,;]/).map(item=>item.trim()).filter(Boolean).forEach(name=>{if(!variants.some(item=>item.toLowerCase()===name.toLowerCase())){variants.push(name);added=true;}}); if(added)render(); source.value='';source.focus();}
    add.addEventListener('click',addVariant);source.addEventListener('keydown',event=>{if(event.key==='Enter'){event.preventDefault();addVariant();}});render();
})();
<?php } ?>
</script>
<?php } ?>

<?php
require_once '../includes/footer.php';
?>
