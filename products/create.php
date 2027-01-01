<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/product_expiry_helper.php';
require_once '../includes/fifo_inventory_helper.php';
require_once '../includes/product_category_helper.php';
require_once '../includes/route_sales_helper.php';
require_once '../includes/product_image_helper.php';

$user_id = $_SESSION['user_id'];
// Product Name, while typing: the company's products with a matching name (up to 10), so the admin
// sees what exists before naming a new one. Answered before anything else on this page (fast).
if (isset($_GET['name_suggest'])) {
    header('Content-Type: application/json; charset=utf-8');
    $suggest_term = trim(mb_substr((string)$_GET['name_suggest'], 0, 100));
    $suggest_rows = [];
    if (mb_strlen($suggest_term) >= 2) {
        $suggest_like = '%' . addcslashes($suggest_term, '%_\\') . '%';
        $suggest_start = addcslashes($suggest_term, '%_\\') . '%';
        $suggest_owner = (int)$user_id;
        $suggest_stmt = mysqli_prepare($conn, "SELECT p.product_name, p.sku, p.status, c.category_name FROM products p LEFT JOIN product_categories c ON c.id=p.category_id AND c.user_id=p.user_id
            WHERE p.user_id=? AND p.product_name LIKE ? ORDER BY (p.product_name=?) DESC, (p.product_name LIKE ?) DESC, p.product_name LIMIT 10");
        mysqli_stmt_bind_param($suggest_stmt, 'isss', $suggest_owner, $suggest_like, $suggest_term, $suggest_start);
        mysqli_stmt_execute($suggest_stmt);
        foreach (mysqli_fetch_all(mysqli_stmt_get_result($suggest_stmt), MYSQLI_ASSOC) as $suggest_row) {
            $suggest_rows[] = ['name' => (string)$suggest_row['product_name'], 'code' => (string)($suggest_row['sku'] ?? ''), 'category' => (string)($suggest_row['category_name'] ?? ''), 'inactive' => ($suggest_row['status'] ?? 'active') !== 'active'];
        }
    }
    echo json_encode(['rows' => $suggest_rows], JSON_UNESCAPED_UNICODE);
    exit;
}
require_once '../includes/code_sequence_helper.php';
$catalog_branch_id = ($_SESSION['company_type'] ?? '') === 'Restaurant & Cafe' ? selected_branch_id($conn, true) : 0;
$catalog_branch_column = $catalog_branch_id > 0 ? 'branch_id,' : '';
$catalog_branch_value = $catalog_branch_id > 0 ? $catalog_branch_id . ',' : '';
$variants_enabled = product_variants_enabled($conn, $user_id);
$product_photos_enabled = product_photos_enabled($conn, $user_id);
ensure_product_management_columns($conn);
ensure_product_image_column($conn);
ensure_fifo_inventory_tables($conn);
ensure_fifo_only_product_categories($conn, $user_id);
ensure_product_variant_schema($conn);
ensure_product_subcategory_schema($conn);
$show_expired_on = is_product_expiry_enabled($conn);
require_once '../includes/service_warranty_helper.php';
require_once '../includes/eshop_variant_image_helper.php';
$variant_photos_enabled = eshop_variant_images_enabled($conn, (int)$user_id);
$show_warranty = product_warranty_enabled();
if ($show_warranty) product_warranty_schema($conn);
require_once '../includes/product_serial_helper.php';
require_once '../includes/product_purchase_details_helper.php';
require_once '../includes/qty_unit_helper.php';
require_once '../includes/product_location_helper.php';
if(product_location_enabled($conn, (int)($_SESSION['user_id'] ?? 0))) product_location_schema($conn); // before any transaction
if(qty_unit_enabled($conn, (int)($_SESSION['user_id'] ?? 0))) qty_unit_ensure_columns($conn); // before any transaction
// Product Settings: the Product Serial / Warranty and Purchase Details switches (hidden by default).
$show_serial = product_serial_schema($conn) && product_form_option_enabled($conn, (int)$user_id, 'serial');
$show_purchase_details = product_form_option_enabled($conn, (int)$user_id, 'purchase_details');

// The branch the opening stock goes to can always be chosen (optional; none = Main Warehouse).
$opening_branches = [];
if ($catalog_branch_id <= 0) {
    $opening_branch_res = mysqli_query($conn, 'SELECT id, branch_name FROM branches WHERE user_id=' . (int)$user_id . " AND status='active' ORDER BY branch_name='Main Warehouse' DESC, is_head_office DESC, branch_name");
    while ($opening_branch_res && ($opening_branch_row = mysqli_fetch_assoc($opening_branch_res))) $opening_branches[(int)$opening_branch_row['id']] = (string)$opening_branch_row['branch_name'];
    // Not chosen: where the stock usually goes (Main Warehouse with Multi Branch, else Head Office).
    require_once __DIR__ . '/../includes/stock_module_helper.php';
    $opening_default_branch = (int)stock_purchase_location_id($conn, (int)$user_id);
    $opening_default_name = $opening_branches[$opening_default_branch] ?? 'Main Warehouse';
}

$message = '';
$message_type = '';
$form_data = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [];
// The Add Product form saves through AJAX so several products can be added without leaving the page.
$is_ajax_save = $_SERVER['REQUEST_METHOD'] === 'POST' && strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';

/*
|----------------------------------
| Load Categories
|----------------------------------
*/

$sql = "SELECT *
        FROM product_categories
        WHERE user_id=?" . restaurant_catalog_scope_sql($conn, '', true) . "
        AND status='active'
        ORDER BY category_name ASC";

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param(
    $stmt,
    "i",
    $user_id
);

mysqli_stmt_execute($stmt);

$categories =
mysqli_stmt_get_result($stmt);

/*
|----------------------------------
| Save Product
|----------------------------------
*/

if($_SERVER['REQUEST_METHOD']=='POST'){

    $limit_sql = "SELECT
                    u.max_products,
                    COUNT(p.id) AS product_count
                  FROM users u
                  LEFT JOIN products p
                    ON p.user_id = u.id
                  WHERE u.id=?
                  GROUP BY u.id, u.max_products";

    $limit_stmt = mysqli_prepare($conn, $limit_sql);

    mysqli_stmt_bind_param(
        $limit_stmt,
        "i",
        $user_id
    );

    mysqli_stmt_execute($limit_stmt);
    $limit = mysqli_fetch_assoc(mysqli_stmt_get_result($limit_stmt));

    if (product_sku_exists($conn, $user_id, $_POST['sku'] ?? '')) {
        $message = 'This Code is already in use. Enter a unique Code for this company.';
        $message_type = 'danger';
    } elseif($limit && (int)$limit['product_count'] >= (int)$limit['max_products']){

        $message = "Product limit reached for your subscription. " . subscription_support_message();
        $message_type = "danger";

    }else{

    $category_id =
    (int)$_POST['category_id'];
    $sub_category = trim($_POST['sub_category'] ?? '');
    $sub_category_options = product_category_subcategory_options($conn, $category_id, $user_id);
    if($sub_category !== '' && !in_array($sub_category, $sub_category_options, true)){
        $sub_category = '';
    }

    $is_stock_product = product_category_is_stock($conn, $category_id, $user_id);

    if(!product_category_allows_creation($conn, $category_id, $user_id)){
        $message = 'Please select an active product category.';
        $message_type = 'danger';
    }else{

    $product_name =
    trim($_POST['product_name']);

    $sku =
    trim($_POST['sku']);

    $purchase_price = (float)($_POST['purchase_price'] ?? 0);

    $sale_price =
    (float)$_POST['sale_price'];

    $expired_on = $show_expired_on
        ? trim($_POST['expired_on'] ?? '')
        : '';

    if($expired_on === ''){
        $expired_on = null;
    }

    $category_variants = product_category_variant_options($conn, $category_id, $user_id);
    $variant_quantities = $_POST['variant_opening_qty'] ?? [];
    $variant_opening = [];
    foreach($category_variants as $variant){
        $qty = (int)($variant_quantities[$variant] ?? 0);
        if($qty < 0){ $qty = 0; }
        $variant_opening[$variant] = $qty;
    }
    $opening_stock = empty($category_variants)
        ? (int)($_POST['current_stock'] ?? 0)
        : array_sum($variant_opening);
    $minimum_stock = (int)($_POST['minimum_stock'] ?? 0);
    if (!$is_stock_product) {
        $opening_stock = $minimum_stock = 0;
        $variant_opening = array_fill_keys($category_variants, 0);
    }

    // The chosen branch for the opening stock (only one of the company's active branches);
    // none = the usual place (Main Warehouse).
    $opening_branch_id = (int)($_POST['opening_branch_id'] ?? 0);
    $opening_branch_id = isset($opening_branches[$opening_branch_id]) ? $opening_branch_id : 0;
    $opening_batch_branch = $catalog_branch_id > 0 ? $catalog_branch_id : ($opening_branch_id > 0 ? $opening_branch_id : null);

    // A new product starts active; it can be made inactive from Edit.
    $status = 'active';

    // Product Serial: one serial per opening-stock piece.
    $serial_on = $show_serial && $is_stock_product && !empty($_POST['serial_enabled']);
    $opening_serials = [];
    if($serial_on && $message === ''){
        try{
            $opening_serials = product_serial_parse_groups($_POST['opening_serials'] ?? []);
            $serial_quantities = empty($category_variants) ? ['' => $opening_stock] : $variant_opening;
            product_serial_check_counts($opening_serials, $serial_quantities, 'Opening stock');
        }catch(RuntimeException $e){
            $message = $e->getMessage();
            $message_type = 'danger';
        }
    }

    $photo_error = '';
    if($message !== ''){
        // Serial check failed: nothing is saved.
    }else{
    $photo_path = $product_photos_enabled
        ? product_save_compressed_photo($_FILES['product_photo'] ?? [], $photo_error)
        : '';
    if($photo_error !== ''){
        $message = $photo_error;
        $message_type = 'danger';
    }else{

    mysqli_begin_transaction($conn);

    $sql = "INSERT INTO products
            (
                {$catalog_branch_column}
                user_id,
                category_id,
                sub_category,
                product_name,
                sku,
                photo_path,
                purchase_price,
                sale_price,
                expired_on,
                current_stock,
                opening_stock_quantity,
                opening_stock_unit_cost,
                minimum_stock,
                status
            )
            VALUES
            (
                {$catalog_branch_value}?,?,?,?,?,?,?,?,?,?,?,?,?,?
            )";

    $stmt = mysqli_prepare(
        $conn,
        $sql
    );

    mysqli_stmt_bind_param(
        $stmt,
        "iissssddsdddis",
        $user_id,
        $category_id,
        $sub_category,
        $product_name,
        $sku,
        $photo_path,
        $purchase_price,
        $sale_price,
        $expired_on,
        $opening_stock,
        $opening_stock,
        $purchase_price,
        $minimum_stock,
        $status
        
    );

    if(mysqli_stmt_execute($stmt)){
        $product_id = (int)mysqli_insert_id($conn);
        $stock_saved = true;
        // Warranty belongs to the Product Serial option; off means no warranty.
        product_warranty_save($conn, $user_id, $product_id, $serial_on ? ($_POST['warranty_months'] ?? 0) : 0);
        // Purchase Details (RMB, USD, BDT, Weight, SH Cost) when its switch is on.
        product_purchase_details_save($conn, $user_id, $product_id, $_POST);
        // Sell by Pcs/Pair/Set (Super Admin setting): the product's unit.
        if(qty_unit_enabled($conn, $user_id)) qty_unit_save($conn, $user_id, $product_id, $_POST['qty_unit'] ?? 'pcs');
        // Product Location (Super Admin option): the Rack No.
        if(product_location_enabled($conn, (int)$user_id)) product_location_save($conn, $user_id, $product_id, $_POST);
        if(!empty($category_variants)){
            $variant_stmt = mysqli_prepare($conn, 'INSERT INTO product_variants(user_id,product_id,variant_name) VALUES (?,?,?)');
            foreach($variant_opening as $variant => $variant_qty){
                mysqli_stmt_bind_param($variant_stmt, 'iis', $user_id, $product_id, $variant);
                $stock_saved = mysqli_stmt_execute($variant_stmt) && $stock_saved;
                $stock_saved = fifo_inventory_create_batch($conn, $user_id, $product_id, $variant_qty, $purchase_price, 'product_opening', $product_id, 'OPEN-' . $product_id, date('Y-m-d'), $opening_batch_branch, $variant) && $stock_saved;
            }
        }else{
            $stock_saved = fifo_inventory_create_batch(
                $conn, $user_id, $product_id, $opening_stock, $purchase_price,
                'product_opening', $product_id, 'OPEN-' . $product_id, date('Y-m-d'), $opening_batch_branch
            );
        }

        $serial_error = '';
        if($stock_saved && $serial_on){
            try{
                product_serial_set_enabled($conn, $user_id, $product_id, true);
                $serial_branch_id = $opening_batch_branch !== null ? $opening_batch_branch : stock_purchase_location_id($conn, (int)$user_id);
                foreach($opening_serials as $serial_variant => $serial_list){
                    product_serial_add($conn, $user_id, $product_id, $serial_variant, $serial_list, $serial_branch_id, 'opening', $product_id);
                }
            }catch(RuntimeException $e){
                $serial_error = $e->getMessage();
                $stock_saved = false;
            }
        }

        if(!$stock_saved){
            mysqli_rollback($conn);
            product_delete_photo_file($photo_path);
            $message = $serial_error !== '' ? $serial_error : "Product opening stock batch could not be saved.";
            $message_type = "danger";
        }else{
            // Route Sales: the package size (pieces per carton).
            if(route_sales_enabled($conn, (int)$user_id)){
                $package_size = max(0, (int)($_POST['package_size'] ?? 0));
                mysqli_query($conn, 'UPDATE products SET package_size=' . ($package_size > 0 ? $package_size : 'NULL') . ' WHERE id=' . (int)$product_id . ' AND user_id=' . (int)$user_id);
            }
            mysqli_commit($conn);
            // E-shop variant photos (only when the e-shop is active).
            $variant_photo_error = $variant_photos_enabled ? eshop_variant_images_save($conn, (int)$user_id, $product_id, eshop_variant_files_slice('variant_photo')) : '';

            if($is_ajax_save){
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'ok' => true,
                    'message' => 'Product "' . $product_name . '" saved successfully.' . ($variant_photo_error !== '' ? ' Variant photo: ' . $variant_photo_error : ''),
                    'product' => ['id' => $product_id, 'name' => $product_name, 'sku' => $sku, 'stock' => $opening_stock],
                    // Pre-fill the next product's code from the one just saved.
                    'last_sku' => trim((string)$sku),
                    'next_sku' => trim((string)$sku) !== '' ? code_sequence_next($sku, function($code) use ($conn, $user_id){ return product_sku_exists($conn, $user_id, $code, 0); }) : '',
                ]);
                exit;
            }

            header(
                "Location: index.php"
            );

            exit;
        }

    }else{
        mysqli_rollback($conn);
        product_delete_photo_file($photo_path);

        $message =
        "Failed to save product";

        $message_type =
        "danger";
    }
    }
    }
    }

    }
}

if($is_ajax_save){
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'message' => $message !== '' ? $message : 'Product could not be saved. Please try again.']);
    exit;
}

// Restaurant & Cafe has a concise product form: menu items do not need
// inventory fields, while stock items reveal them only when selected.
if (restaurant_catalog_enabled($conn, $user_id)) {
    require_once '../restaurant/products_create.php';
    exit;
}

// The next code continues from the last product created; the admin can change it.
require_once '../includes/code_sequence_helper.php';
$last_code_stmt = mysqli_prepare($conn, "SELECT sku FROM products WHERE user_id=? AND sku IS NOT NULL AND TRIM(sku)<>'' ORDER BY id DESC LIMIT 1");
mysqli_stmt_bind_param($last_code_stmt, 'i', $user_id);
mysqli_stmt_execute($last_code_stmt);
$last_product_code = trim((string)(mysqli_fetch_row(mysqli_stmt_get_result($last_code_stmt))[0] ?? ''));
if($_SERVER['REQUEST_METHOD'] !== 'POST' && $last_product_code !== ''){
    $form_data['sku'] = code_sequence_next($last_product_code, function($code) use ($conn, $user_id){ return product_sku_exists($conn, $user_id, $code, 0); });
}

// ?modal=1: only the form, opened in the Add popup on the list page (assets/js/modal_create.js).
$modal_form = isset($_GET['modal']);
if (!$modal_form) {
    require_once '../includes/header.php';
    require_once '../includes/navbar.php';
    require_once '../includes/sidebar.php';
}

?>

<div class="card">

    <div class="card-header">

        <h3 class="card-title">

            <i class="fas fa-plus-circle mr-2"></i>

            Add Product

        </h3>

    </div>

    <div class="card-body">

        <div id="product-save-message" aria-live="polite"></div>

        <?php if($message){ ?>

            <div class="alert alert-<?= $message_type; ?>">

                <?= htmlspecialchars($message); ?>

            </div>

        <?php } ?>

        <?php // Full path in the popup: it is also opened from Create Invoice and Purchase (other folders). ?>
        <form method="post" action="<?= $modal_form ? htmlspecialchars(app_path('products/create.php')) : 'create.php'; ?>" enctype="multipart/form-data" id="product-form">
            <?php if ($modal_form && function_exists('stock_csrf_token')) { ?><input type="hidden" name="stock_csrf" value="<?= htmlspecialchars(stock_csrf_token()); ?>"><?php } ?>

            <div class="row">

                <div class="col-md-3">

                    <div class="form-group">

                        <label class="d-flex align-items-center">
                            Category
                            <?php // + New: a category made here (saved by AJAX) is added to the list and picked. ?>
                            <button type="button" class="btn btn-link btn-sm p-0 ml-auto" id="product-cat-new-open" style="font-size:.8rem"><i class="fas fa-plus mr-1"></i>New Cat.</button>
                        </label>

                        <div id="product-cat-new" class="border rounded p-2 mb-2 bg-light" style="display:none">
                            <input type="text" id="product-cat-new-name" class="form-control form-control-sm mb-1" maxlength="100" placeholder="New category name">
                            <?php if($catalog_branch_id <= 0){ ?><input type="text" id="product-cat-new-subs" class="form-control form-control-sm mb-1" maxlength="500" placeholder="Sub Cat. (optional, comma separated)"><?php } ?>
                            <div class="small text-danger mb-1" id="product-cat-new-error" style="display:none"></div>
                            <button type="button" class="btn btn-success btn-sm" id="product-cat-new-save"><i class="fas fa-save mr-1"></i>Save</button>
                            <button type="button" class="btn btn-light btn-sm border" id="product-cat-new-cancel">Cancel</button>
                        </div>

                        <select
                            name="category_id"
                            id="category_id"
                            class="form-control"
                            required>

                            <?php while($cat = mysqli_fetch_assoc($categories)){ ?>

                                <option value="<?= $cat['id']; ?>" data-product-type="<?= htmlspecialchars($cat['category_type'], ENT_QUOTES) ?>" <?= (string)$cat['id'] === (string)($form_data['category_id'] ?? '') ? 'selected' : '' ?> data-sub-categories='<?= htmlspecialchars(json_encode(product_variant_options_from_text($cat['sub_category'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>' data-variants='<?= htmlspecialchars(json_encode($variants_enabled ? product_variant_options_from_text($cat['variant_options'] ?? '') : []), ENT_QUOTES, 'UTF-8'); ?>'>

                                    <?= htmlspecialchars($cat['category_name']); ?>

                                </option>

                            <?php } ?>

                        </select>

                    </div>

                </div>

                <div class="col-md-3">
                    <div class="form-group">
                        <label>Sub Cat.</label>
                        <select name="sub_category" id="sub_category" class="form-control" data-selected="<?= htmlspecialchars((string)($form_data['sub_category'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"><option value="">Select Sub Cat.</option></select>
                    </div>
                </div>

                <div class="col-md-4">

                    <div class="form-group">

                        <label>
                            Product Name
                        </label>

                        <?php // While typing: the existing products with a matching name show under the box. ?>
                        <div class="product-name-suggest-wrap" style="position:relative">
                        <input
                            type="text"
                            name="product_name"
                            class="form-control"
                            value="<?= htmlspecialchars((string)($form_data['product_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                            autocomplete="off"
                            data-suggest-url="<?= htmlspecialchars(app_path('products/create.php'), ENT_QUOTES, 'UTF-8') ?>"
                            required>
                        <div class="product-name-suggest" style="display:none;position:absolute;left:0;right:0;top:100%;z-index:1060;background:#fff;border:1px solid #ced4da;border-top:0;border-radius:0 0 6px 6px;box-shadow:0 8px 20px rgba(0,0,0,.15);max-height:260px;overflow:auto;font-size:13.5px"></div>
                        </div>
                        <small class="product-name-same text-danger" style="display:none"><i class="fas fa-exclamation-circle mr-1"></i>A product with this name already exists.</small>

                    </div>

                </div>

                <?php // Code right of the product name. ?>
                <div class="col-md-2">

                    <div class="form-group">

                        <label>
                            Code
                        </label>

                        <input
                            type="text"
                            name="sku"
                            class="form-control"
                            value="<?= htmlspecialchars((string)($form_data['sku'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        <?= $modal_form ? '' : code_sequence_last_hint($last_product_code, 'product code'); ?>

                    </div>

                </div>

            </div>


            <div class="row">

                <?php // Photo first on the second line (the Add popup stays short). ?>
                <?php if($product_photos_enabled){ ?><div class="col-md-4"><div class="form-group"><label>Product Photo <small class="text-muted">(Optional)</small></label><input type="file" name="product_photo" id="product_photo" accept="image/jpeg,image/png,image/webp" class="form-control"><small id="product-photo-status" class="form-text text-muted"></small><img id="product-photo-preview" class="d-none mt-2" alt="Selected product photo" style="width:70px;height:70px;object-fit:cover;border:1px solid #ddd;border-radius:4px"></div></div><?php } ?>

                <div class="col-md-8 d-none" id="variant-opening-wrap">
                    <label>Variant Opening Stock</label>
                    <div class="row" id="variant-opening-fields"></div>
                </div>

                <div class="col-md-4">

                    <div class="form-group">

                        <label>
                            Purchase Price
                        </label>

                        <input
                            type="number"
                            step="0.01"
                            min="0"
                            name="purchase_price"
                            class="form-control"
                            value="<?= htmlspecialchars((string)($form_data['purchase_price'] ?? '0'), ENT_QUOTES, 'UTF-8') ?>">
                        <?= $show_purchase_details ? product_purchase_details_switch_html(!empty($form_data['purchase_details_on'])) : ''; ?>

                    </div>

                </div>

                <div class="col-md-4">

                    <div class="form-group">

                        <label>
                            Sale Price
                        </label>

                        <input
                            type="number"
                            step="0.01"
                            name="sale_price"
                            class="form-control"
                            value="<?= htmlspecialchars((string)($form_data['sale_price'] ?? '0'), ENT_QUOTES, 'UTF-8') ?>">
                        <?php // Product Location (Super Admin option): the switch and Rack No. ?>
                        <?= product_location_enabled($conn, (int)$user_id) ? product_location_field_html(!empty($form_data['product_location_on']) ? ($form_data['rack_no'] ?? '') : '') : ''; ?>

                    </div>

                </div>

                <?php // Route Sales: pieces in one carton (quantities then show as Ctn + Pcs). ?>
                <?php if(route_sales_enabled($conn, (int)$user_id)){ ?>
                <div class="col-md-4"><div class="form-group"><label>Package Size <small class="text-muted">(pcs per carton)</small></label><input type="number" min="0" step="1" name="package_size" class="form-control" value="<?= htmlspecialchars((string)($form_data['package_size'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="e.g. 24"></div></div>
                <?php } ?>

                <?php if($show_expired_on){ ?>
                <div class="col-md-4">

                    <div class="form-group">

                        <label>
                            Expiry on
                        </label>

                        <input
                            type="date"
                            name="expired_on"
                            class="form-control"
                            value="<?= htmlspecialchars((string)($form_data['expired_on'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">

                    </div>

                </div>
                <?php } ?>

            </div>

            <?php // Purchase Details: shown while its switch (under Purchase Price) is on. ?>
            <?= $show_purchase_details ? product_purchase_details_fields_html(!empty($form_data['purchase_details_on']), $form_data['purchase_details'] ?? []) : ''; ?>

            <div class="row">

                <div class="col-md-4">

                    <div class="form-group">

                        <label>
                            Opening Stock<?php if($opening_branches){ ?> <small class="text-muted font-weight-normal">· Branch (optional)</small><?php } ?>
                        </label>

                        <?php if($opening_branches){ ?><div class="d-flex" style="gap:6px"><?php } ?>
                        <input
                            type="number"
                            step="1"
                            min="0"
                            name="current_stock"
                            class="form-control"
                            <?= $opening_branches ? 'style="flex:0 0 38%;max-width:38%"' : '' ?>
                            value="<?= htmlspecialchars((string)($form_data['current_stock'] ?? '0'), ENT_QUOTES, 'UTF-8') ?>">
                        <?php if($opening_branches){ // Multi Branch: where the opening stock goes (none = Main Warehouse). ?>
                        <select name="opening_branch_id" class="form-control" title="Branch for the opening stock. Not chosen: <?= htmlspecialchars($opening_default_name, ENT_QUOTES, 'UTF-8') ?>.">
                            <option value=""><?= htmlspecialchars($opening_default_name, ENT_QUOTES, 'UTF-8') ?> (default)</option>
                            <?php foreach($opening_branches as $opening_branch_option_id => $opening_branch_option_name){ if($opening_branch_option_id === $opening_default_branch) continue; ?>
                            <option value="<?= $opening_branch_option_id ?>"<?= (int)($form_data['opening_branch_id'] ?? 0) === $opening_branch_option_id ? ' selected' : '' ?>><?= htmlspecialchars($opening_branch_option_name, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php } ?>
                        </select>
                        </div>
                        <?php } ?>

                    </div>

                </div>

                <div class="col-md-4">

                <div class="form-group">

                    <label>
                        Minimum Stock
                    </label>

                    <input
                        type="number"
                        step="1"
                        min="0"
                        name="minimum_stock"
                        class="form-control"
                        value="<?= htmlspecialchars((string)($form_data['minimum_stock'] ?? '5'), ENT_QUOTES, 'UTF-8') ?>">

                </div>

                <?php // Sell by Pcs/Pair/Set (Super Admin setting): Pcs, Pair or Set. ?>
                <?= qty_unit_select_html($conn, $user_id, $form_data['qty_unit'] ?? 'pcs'); ?>


            </div>

                <?php if($show_serial){ ?>
                <div class="col-md-4" id="serial-switch-col">
                    <div class="form-group">
                        <label class="d-block">Product Serial / Warranty</label>
                        <div class="custom-control custom-switch mt-2">
                            <input type="checkbox" class="custom-control-input" id="serial_enabled" name="serial_enabled" value="1" <?= !empty($form_data['serial_enabled']) ? 'checked' : '' ?>>
                            <label class="custom-control-label" for="serial_enabled"><span class="sr-only">Product Serial / Warranty</span></label>
                        </div>
                    </div>
                </div>
                <?php } ?>

            </div>

            <?php if($show_serial){ ?>
            <!-- Shown only while Product Serial is on: warranty on the left, the serials on its right. -->
            <div class="row d-none" id="opening-serial-wrap">
                <div class="col-md-4">
                    <div class="form-group">
                        <label>Warranty (months)</label>
                        <input type="number" step="1" min="0" max="600" name="warranty_months" class="form-control" value="<?= (int)($form_data['warranty_months'] ?? 0) ?>">
                        <small class="text-muted">0 = no warranty. Used by Warranty Receive.</small>
                    </div>
                </div>
                <div class="col-md-8">
                    <div class="form-group">
                        <label>Opening Stock Serials <small class="text-muted">(type or scan, then Enter — one per piece)</small></label>
                        <div id="opening-serial-boxes"></div>
                    </div>
                </div>
            </div>
            <?php } ?>

            <button
                type="submit"
                id="save-product-btn"
                class="btn btn-primary">

                <i class="fas fa-save"></i>

                Save Product

            </button>

            <a
                href="index.php"
                class="btn btn-secondary">

                Back

            </a>

        </form>

        <?php if (!$modal_form) { // "Added on this page" list (not in the Add popup). ?>
        <div id="recent-products-wrap" class="mt-4 d-none">
            <h6 class="font-weight-bold mb-2"><i class="fas fa-check-circle text-success mr-1"></i>Added on this page</h6>
            <ul class="list-group" id="recent-products-list"></ul>
        </div>
        <?php } ?>

    </div>

</div>

<script>
// Category -> + New Cat.: saved by AJAX (product_categories/create.php), then added to the list and
// picked, so its Sub Cat. / variants come up at once.
(function(){
  const box=document.getElementById('product-cat-new'), open=document.getElementById('product-cat-new-open');
  if(!box||!open) return;
  const name=document.getElementById('product-cat-new-name'), subs=document.getElementById('product-cat-new-subs'), err=document.getElementById('product-cat-new-error'), save=document.getElementById('product-cat-new-save');
  const show=on=>{box.style.display=on?'':'none'; err.style.display='none'; if(on){name.value=''; if(subs) subs.value=''; name.focus();}};
  open.addEventListener('click',()=>show(box.style.display==='none'));
  document.getElementById('product-cat-new-cancel').addEventListener('click',()=>show(false));
  name.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();save.click();}});
  if(subs) subs.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();save.click();}});
  save.addEventListener('click',()=>{
    const value=name.value.trim();
    if(!value){err.textContent='Enter the category name.';err.style.display='';name.focus();return;}
    const data=new FormData();
    data.append('category_name',value); data.append('status','active'); data.append('variant_options','');
    data.append('sub_category_options',subs?subs.value:'');
    // Every POST carries the form token (stock_verify_csrf); without it the save is refused.
    data.append('stock_csrf',<?= json_encode(function_exists('stock_csrf_token') ? stock_csrf_token() : ''); ?>);
    save.disabled=true;
    fetch(<?= json_encode(app_path('product_categories/create.php')); ?>,{method:'POST',body:data,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}})
      // Not JSON (refused, logged out…): the server's own words are shown.
      .then(r=>r.text().then(t=>{try{return JSON.parse(t);}catch(e){return {success:false,message:(t.replace(/<[^>]*>/g,' ').trim().slice(0,160))||'The category could not be saved.'};}}))
      .then(res=>{
        if(!res||!res.success||!res.category){err.textContent=(res&&res.message)||'The category could not be saved.';err.style.display='';return;}
        const c=res.category, select=document.getElementById('category_id'), option=document.createElement('option');
        option.value=c.id; option.textContent=c.name;
        option.dataset.productType=c.type; option.dataset.subCategories=JSON.stringify(c.subs||[]); option.dataset.variants=JSON.stringify(c.variants||[]);
        select.appendChild(option); select.value=String(c.id);
        select.dispatchEvent(new Event('change',{bubbles:true}));
        if(window.jQuery) window.jQuery(select).trigger('change.select2');
        show(false);
      })
      .catch(()=>{err.textContent='The category could not be saved. Try again.';err.style.display='';})
      .finally(()=>{save.disabled=false;});
  });
})();
</script>
<script>
(function(){
const category=document.getElementById('category_id'), subCategory=document.getElementById('sub_category'), opening=document.querySelector('[name="current_stock"]'), wrap=document.getElementById('variant-opening-wrap'), fields=document.getElementById('variant-opening-fields');
const savedVariantQuantities=<?= json_encode($form_data['variant_opening_qty'] ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
function syncVariants(){
  const option=category.options[category.selectedIndex]; let variants=[];
  let subCategories=[]; try{subCategories=JSON.parse(option.dataset.subCategories||'[]')}catch(e){}
  subCategory.innerHTML='<option value="">'+(subCategories.length?'Select Sub Cat.':'No Sub Cat.')+'</option>';
  subCategories.forEach(name=>{const item=document.createElement('option');item.value=name;item.textContent=name;if(name===subCategory.dataset.selected)item.selected=true;subCategory.appendChild(item);});
  subCategory.disabled=subCategories.length===0;
  subCategory.closest('[class*="col-md-"]').classList.toggle('d-none',subCategories.length===0);
  try{variants=JSON.parse(option.dataset.variants||'[]')}catch(e){}
  fields.innerHTML=''; wrap.classList.toggle('d-none',variants.length===0); opening.disabled=variants.length>0;
  const nonStock=option?.dataset.productType==='non_stock';
  [opening, document.querySelector('[name="minimum_stock"]')].forEach(input=>{if(input){input.closest('.form-group').classList.toggle('d-none',nonStock);if(nonStock)input.value=0;}});
  if(nonStock){wrap.classList.add('d-none');opening.disabled=true;return;}
  if(!variants.length){ return; }
  const updateTotal=()=>{let total=0; fields.querySelectorAll('input').forEach(input=>{total+=Math.max(0,parseInt(input.value,10)||0);}); opening.value=total;};
  variants.forEach(variant=>{const div=document.createElement('div'); div.className='col-md-4'; const label=document.createElement('label'); label.textContent=variant; const input=document.createElement('input'); input.type='number'; input.min='0'; input.step='1'; input.value=savedVariantQuantities[variant] ?? '0'; input.className='form-control'; input.name='variant_opening_qty['+variant+']'; input.addEventListener('input',updateTotal); div.append(label,input); fields.append(div);});
  updateTotal();
}
category.addEventListener('change',syncVariants); syncVariants();
})();
(function(){const input=document.getElementById('product_photo'),status=document.getElementById('product-photo-status'),preview=document.getElementById('product-photo-preview');if(!input)return;const original=preview?(preview.getAttribute('src')||''):'';let objectUrl='';input.addEventListener('change',function(){if(status)status.textContent='';if(objectUrl){URL.revokeObjectURL(objectUrl);objectUrl='';}if(!preview)return;const file=input.files&&input.files[0];if(file&&/^image\//.test(file.type)){objectUrl=URL.createObjectURL(file);preview.src=objectUrl;preview.classList.remove('d-none');}else if(original){preview.src=original;preview.classList.remove('d-none');}else{preview.removeAttribute('src');preview.classList.add('d-none');}});})();
// Save products with AJAX and keep the form open for the next product.
(function(){
  const form=document.getElementById('product-form'), button=document.getElementById('save-product-btn'), box=document.getElementById('product-save-message');
  const recentWrap=document.getElementById('recent-products-wrap'), recentList=document.getElementById('recent-products-list');
  if(!form||!button||!window.fetch||!window.FormData)return;
  const buttonHtml=button.innerHTML;
  const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const show=(ok,text)=>{box.innerHTML='<div class="alert alert-'+(ok?'success':'danger')+' alert-dismissible fade show">'+esc(text)+'<button type="button" class="close" data-dismiss="alert" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>';};
  const resetForNext=()=>{
    ['product_name','sku'].forEach(n=>{const f=form.querySelector('[name="'+n+'"]');if(f)f.value='';});
    ['purchase_price','sale_price','current_stock'].forEach(n=>{const f=form.querySelector('[name="'+n+'"]');if(f)f.value='0';});
    const min=form.querySelector('[name="minimum_stock"]'); if(min)min.value='5';
    const unit=form.querySelector('[name="qty_unit"]'); if(unit)unit.value='pcs';
    const rackOn=form.querySelector('[name="product_location_on"]'); if(rackOn){rackOn.checked=false;rackOn.dispatchEvent(new Event('change'));const rack=form.querySelector('[name="rack_no"]');if(rack)rack.value='';}
    const exp=form.querySelector('[name="expired_on"]'); if(exp)exp.value='';
    const war=form.querySelector('[name="warranty_months"]'); if(war)war.value='0';
    const status=form.querySelector('[name="status"]'); if(status)status.value='active';
    const photo=document.getElementById('product_photo'); if(photo){photo.value='';photo.dispatchEvent(new Event('change'));}
    // Only the quantity boxes take 0; the e-shop photo file boxes in the same area are only
    // cleared (a file input cannot be given a value, and trying throws an error).
    form.querySelectorAll('#variant-opening-fields input[type=number]').forEach(f=>{f.value='0';f.dispatchEvent(new Event('input'));});
    form.querySelectorAll('#variant-opening-fields input[type=file]').forEach(f=>{f.value='';});
    if(window.productSerialReset)window.productSerialReset();
    if(window.productPurchaseDetailsReset)window.productPurchaseDetailsReset();
    const name=form.querySelector('[name="product_name"]'); if(name)name.focus();
  };
  form.addEventListener('submit',async function(e){
    e.preventDefault();
    if(button.disabled)return;
    document.querySelectorAll('.card-body > .alert').forEach(a=>a.remove());
    button.disabled=true; button.innerHTML='<span class="spinner-border spinner-border-sm mr-1" role="status"></span>Saving…';
    try{
      const response=await fetch(form.getAttribute('action')||window.location.href,{method:'POST',body:new FormData(form),headers:{'X-Requested-With':'XMLHttpRequest'},credentials:'same-origin'});
      const raw=await response.text();
      let result;
      try{ result=JSON.parse(raw); }
      catch(parseError){
        // The server answered with something other than JSON (a PHP error, a size limit…).
        show(false,'Product could not be saved (server error '+response.status+'). Please try again or contact support.');
        if(window.console) console.error('Product save response:', raw.slice(0,2000));
        return;
      }
      show(!!result.ok,result.message||'Product could not be saved. Please try again.');
      if(result.ok){
        // In the Add popup on the list: the list reloads with the new product. Opened from Create
        // Invoice / Purchase (Add New Product): the product is added to its lines, nothing reloads.
        if(form.closest('.modal')){
          if(typeof window.onModalProductCreated==='function'){ const created=result.product||{}; window.setTimeout(function(){ if(window.jQuery) jQuery(form.closest('.modal')).modal('hide'); window.onModalProductCreated(created); },600); return; }
          window.setTimeout(function(){ window.location.reload(); },700); return;
        }
        const p=result.product||{};
        recentWrap.classList.remove('d-none');
        recentList.insertAdjacentHTML('afterbegin','<li class="list-group-item d-flex justify-content-between align-items-center py-2"><span>'+esc(p.name)+(p.sku?' <small class="text-muted">('+esc(p.sku)+')</small>':'')+'</span><span class="badge badge-light">Stock: '+esc(p.stock)+'</span></li>');
        // The product is saved; a problem while clearing the form must not report a failed save.
        try{ resetForNext(); }catch(resetError){ if(window.console) console.error(resetError); }
        if(result.last_sku){
          const skuInput=form.querySelector('[name="sku"]');
          if(skuInput){ skuInput.value=result.next_sku||''; const hint=skuInput.nextElementSibling; if(hint&&hint.tagName==='SMALL') hint.innerHTML='Last created product code: <strong>'+esc(result.last_sku)+'</strong>'; }
        }
      }
    }catch(err){
      show(false,'Product could not be saved. Please check your connection and try again.');
    }finally{
      button.disabled=false; button.innerHTML=buttonHtml;
      box.scrollIntoView({behavior:'smooth',block:'nearest'});
    }
  });
})();
</script>

<?php if($show_serial){ echo product_serial_taken_script($conn, (int)$user_id) . product_serial_box_script(); ?>
<script>
// Product Serial: one serial box for the opening stock (or one per variant).
(function(){
  const sw=document.getElementById('serial_enabled'); if(!sw) return;
  const wrap=document.getElementById('opening-serial-wrap'), boxes=document.getElementById('opening-serial-boxes');
  const category=document.getElementById('category_id'), opening=document.querySelector('[name="current_stock"]'), fields=document.getElementById('variant-opening-fields');
  function targets(){
    const inputs=[...fields.querySelectorAll('input[type=number]')];
    if(inputs.length) return inputs.map(i=>{const key=i.name.replace(/^variant_opening_qty\[(.*)\]$/,'$1');return {key:key,label:key,qty:Math.max(0,parseInt(i.value,10)||0),variant:true};});
    return [{key:'__none__',label:'',qty:Math.max(0,parseInt(opening.value,10)||0),variant:false}];
  }
  function sync(){
    const option=category.options[category.selectedIndex];
    const nonStock=option&&option.dataset.productType==='non_stock';
    document.getElementById('serial-switch-col').classList.toggle('d-none',!!nonStock);
    const on=sw.checked&&!nonStock;
    wrap.classList.toggle('d-none',!on);
    if(!on){ boxes.innerHTML=''; return; }
    const list=targets(), keep={}; list.forEach(x=>keep[x.key]=1);
    [...boxes.children].forEach(c=>{ if(!keep[c.dataset.key]) c.remove(); });
    list.forEach(x=>{
      let col=[...boxes.children].find(c=>c.dataset.key===x.key);
      if(!col){
        col=document.createElement('div'); col.className='mb-2'; col.dataset.key=x.key;
        if(x.label){ const l=document.createElement('label'); l.className='small mb-1'; l.textContent=x.label; col.append(l); }
        const b=document.createElement('div'); b.className='ps-box'; b.dataset.name='opening_serials['+x.key+']'; col.append(b);
        boxes.append(col); window.psBoxInit(col);
      }
      col.classList.toggle('d-none', x.variant && x.qty===0 && !col.querySelector('.ps-tag'));
      window.psBoxSetNeed(col.querySelector('.ps-box'), x.qty);
    });
  }
  sw.addEventListener('change',sync);
  category.addEventListener('change',sync);
  document.getElementById('product-form').addEventListener('input',function(e){ if(e.target.type==='number') sync(); });
  window.productSerialReset=function(){ if(window.psTakenSerials) boxes.querySelectorAll('.ps-tag').forEach(t=>{ window.psTakenSerials[t.dataset.serial.toLowerCase()]=1; }); boxes.innerHTML=''; sync(); };
  sync();
})();
</script>
<?php } ?>
<?php
if($variant_photos_enabled) echo eshop_variant_photo_script('#variant-opening-fields input[type=number]', ['^variant_opening_qty', 'variant_photo']);
?>
<?php // Product Photo: drag & drop a photo onto the box, or choose it as before. ?>
<script>
// Product Name: the existing products with a matching name, listed while typing (after 2 letters).
// A click on one puts its name in the box; the same name already used is pointed out in red.
(function(){
  const input=document.querySelector('input[name="product_name"][data-suggest-url]'); if(!input) return;
  const list=input.parentNode.querySelector('.product-name-suggest'), same=input.closest('.form-group').querySelector('.product-name-same');
  const esc=v=>String(v==null?'':v).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  let timer=null, seq=0, items=[], pick=-1;
  const hide=()=>{ list.style.display='none'; pick=-1; };
  const mark=()=>{ [...list.children].forEach((row,i)=>{ row.style.background=i===pick?'#e8f1ff':''; }); };
  function render(rows, term){
    items=rows;
    const t=term.toLowerCase();
    same.style.display=rows.some(r=>r.name.trim().toLowerCase()===t)?'':'none';
    if(!rows.length){ list.innerHTML='<div style="padding:6px 10px;color:#6c757d">No product with this name yet.</div>'; list.style.display=''; return; }
    list.innerHTML=rows.map((r,i)=>{
      const at=r.name.toLowerCase().indexOf(t);
      const name=at<0?esc(r.name):esc(r.name.slice(0,at))+'<b>'+esc(r.name.slice(at,at+term.length))+'</b>'+esc(r.name.slice(at+term.length));
      return '<div data-i="'+i+'" style="padding:6px 10px;cursor:pointer;border-top:1px solid #f1f3f5">'+name
        +(r.code?' <small class="text-muted">['+esc(r.code)+']</small>':'')
        +(r.category?' <small class="text-muted">· '+esc(r.category)+'</small>':'')
        +(r.inactive?' <small class="text-danger">(inactive)</small>':'')+'</div>';
    }).join('');
    list.style.display='';
    pick=-1;
  }
  function lookup(){
    const term=input.value.trim();
    if(term.length<2){ hide(); same.style.display='none'; return; }
    const my=++seq;
    fetch(input.dataset.suggestUrl+'?name_suggest='+encodeURIComponent(term),{credentials:'same-origin'})
      .then(r=>r.json()).then(d=>{ if(my===seq && document.activeElement===input) render((d&&d.rows)||[], term); else if(my===seq) same.style.display=((d&&d.rows)||[]).some(r=>r.name.trim().toLowerCase()===term.toLowerCase())?'':'none'; })
      .catch(()=>{});
  }
  input.addEventListener('input',()=>{ clearTimeout(timer); timer=setTimeout(lookup,250); });
  input.addEventListener('focus',()=>{ if(input.value.trim().length>=2) lookup(); });
  input.addEventListener('blur',()=>setTimeout(hide,180));
  input.addEventListener('keydown',e=>{
    if(list.style.display==='none'||!items.length) return;
    if(e.key==='ArrowDown'){ e.preventDefault(); pick=Math.min(items.length-1,pick+1); mark(); }
    else if(e.key==='ArrowUp'){ e.preventDefault(); pick=Math.max(0,pick-1); mark(); }
    else if(e.key==='Enter'&&pick>=0){ e.preventDefault(); input.value=items[pick].name; hide(); lookup(); }
    else if(e.key==='Escape'){ hide(); }
  });
  list.addEventListener('mousedown',e=>{
    const row=e.target.closest('[data-i]'); if(!row) return;
    e.preventDefault();
    input.value=items[+row.dataset.i].name; hide(); same.style.display='';
  });
})();
</script>
<script src="<?= htmlspecialchars(app_path('assets/js/file_drop.js') . '?v=' . @filemtime(__DIR__ . '/../assets/js/file_drop.js')); ?>"></script>
<script>if (window.FileDrop) FileDrop.attach(document.getElementById('product_photo'), { text: 'Drag & drop the product photo here, or choose a file', wrongType: 'Use a JPG, PNG or WEBP photo.' });</script>
<?php // Purchase Details / Product Serial switches open as they were last left (not after a failed save). ?>
<?= product_form_switch_memory_script($user_id, $_SERVER['REQUEST_METHOD'] !== 'POST' ? 'add' : false); ?>
<?php
if (!$modal_form) require_once '../includes/footer.php';
?>
