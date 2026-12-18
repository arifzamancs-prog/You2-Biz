<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/product_expiry_helper.php';
require_once '../includes/fifo_inventory_helper.php';
require_once '../includes/product_category_helper.php';
require_once '../includes/product_image_helper.php';
require_once '../includes/project_package_helper.php';
require_once '../includes/barcode_helper.php';
require_once '../includes/product_share_helper.php';
require_once '../includes/product_purchase_details_helper.php';
require_once '../includes/product_hide_helper.php';
product_hide_schema($conn);
// Hidden products (Edit → Hide from list) only on ?hidden=1, to bring one back.
$show_hidden_products = !empty($_GET['hidden']);

// Use the company's saved type so the Restaurant & Cafe catalogue is shown
// even if an older staff session has not yet refreshed its session value.
if(restaurant_catalog_enabled($conn, (int)$_SESSION['user_id'])){
    require_once '../restaurant/products_index.php';
    exit;
}

$user_id = $_SESSION['user_id'];
// Inventory & Sales and Fashion retail: Edit stays open; the edit page itself locks
// only the fields that cannot change after transactions.
require_once '../includes/company_settings_helper.php';
$product_edit_always = in_array(normalize_company_type($_SESSION['company_type'] ?? ''), ['Stock Product', 'Fashion house'], true);
$variants_enabled = product_variants_enabled($conn, $user_id);
$product_photos_enabled = product_photos_enabled($conn, $user_id);
ensure_product_management_columns($conn);
ensure_product_image_column($conn);
ensure_fifo_inventory_tables($conn);
ensure_fifo_only_product_categories($conn, $user_id);
ensure_product_subcategory_schema($conn);
$show_expired_on = is_product_expiry_enabled($conn);
$multi_branch = company_multi_branch_enabled($conn, $user_id);
$is_fashion_house = project_package_company_type($conn, $user_id) === 'Fashion house';
// Every product shows its photo at the left of the list; one without a photo shows the
// default (company logo) picture.
$product_photos_enabled = true;
// Product setup is central. With Multi Branch enabled, its stock value means
// Main Warehouse stock; branches sell only after receiving a distribution.
$stock_branch_id = $multi_branch
    ? stock_warehouse_id($conn, $user_id)
    : stock_head_office_id($conn, $user_id);
$stock_filter = $stock_branch_id > 0 ? ' AND sb.branch_id=' . $stock_branch_id : '';
if (empty($_SESSION['product_delete_csrf'])) $_SESSION['product_delete_csrf'] = bin2hex(random_bytes(32));
// The pencil beside Sale Price (AJAX, products/update_sale_price.php) for those who see Edit.
$can_edit_sale_price = manager_can_modify() && stock_can_manage_warehouse($conn);
// Share List: a public link to the product list (photo, name, code, stock status) for customers.
$can_share_list = manager_can_modify() && stock_can_manage_warehouse($conn);
if ($can_share_list && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'share_list_renew') {
    // New Link: one more link (with or without the Price column); the earlier links keep working.
    $share_show_price = !empty($_POST['show_price']);
    $_SESSION['product_share_flash'] = product_share_link_create($conn, $user_id, $share_show_price) !== ''
        ? 'New product list link made (' . ($share_show_price ? 'with' : 'without') . ' Price). The earlier links still work.'
        : 'A new link could not be made. Please try again.';
    $_SESSION['product_share_reopen'] = 1;
    header('Location: index.php');
    exit;
}
if ($can_share_list && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'share_list_stop') {
    // Stop: this link no longer opens; the others keep working.
    $_SESSION['product_share_flash'] = product_share_link_delete($conn, $user_id, (int)($_POST['link_id'] ?? 0))
        ? 'Link stopped: it no longer opens.'
        : 'The link could not be stopped.';
    $_SESSION['product_share_reopen'] = 1;
    header('Location: index.php');
    exit;
}
// Partner Shop companies: the Active badge in Status hides / shows the product on the shared list.
$can_share_hide = $can_share_list && product_share_hide_enabled($conn, $user_id);
if ($can_share_hide) product_share_ensure_hidden_column($conn);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'share_toggle') {
    header('Content-Type: application/json');
    // Active, Hide, Hot Sale or New Arrival (older pages send hide=1/0).
    $share_status = (string)($_POST['status'] ?? ((($_POST['hide'] ?? '') === '1') ? 'hide' : 'active'));
    $hide = $share_status === 'hide';
    if (!$can_share_hide) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Not allowed.']);
    } elseif (!hash_equals((string)($_SESSION['product_delete_csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Request could not be verified. Reload this page and try again.']);
    } elseif (!product_share_set_status($conn, $user_id, (int)($_POST['id'] ?? 0), $share_status)) {
        echo json_encode(['success' => false, 'message' => 'Only an Active product can be hidden or shown.']);
    } else {
        echo json_encode(['success' => true, 'hidden' => $hide, 'status' => $share_status]);
    }
    exit;
}
$product_share_links = $can_share_list ? product_share_links($conn, $user_id) : [];
$product_share_link = $product_share_links ? 'yes' : '';
$product_share_reopen = !empty($_SESSION['product_share_reopen']);
unset($_SESSION['product_share_reopen']);
$product_share_flash = (string)($_SESSION['product_share_flash'] ?? '');
unset($_SESSION['product_share_flash']);
if (empty($_SESSION['product_price_token'])) $_SESSION['product_price_token'] = bin2hex(random_bytes(32));

// Filter: Category and Sub Category (the sub-category list follows the chosen category).
$filter_category_id = max(0, (int)($_GET['category_id'] ?? 0));
$filter_sub_category = trim((string)($_GET['sub_category'] ?? ''));
$filter_categories = [];
$filter_sub_categories = [];
$filter_category_result = mysqli_query($conn, "SELECT id, category_name, sub_category FROM product_categories WHERE user_id=" . (int)$user_id . " ORDER BY category_name ASC");
while ($filter_category_result && ($filter_category = mysqli_fetch_assoc($filter_category_result))) {
    $filter_categories[(int)$filter_category['id']] = $filter_category['category_name'];
    $filter_sub_categories[(int)$filter_category['id']] = product_variant_options_from_text($filter_category['sub_category'] ?? '');
}
// Sub categories already used on products count too (a category's list may have changed since).
$filter_used_result = mysqli_query($conn, "SELECT DISTINCT category_id, sub_category FROM products WHERE user_id=" . (int)$user_id . " AND sub_category IS NOT NULL AND sub_category<>''");
while ($filter_used_result && ($filter_used = mysqli_fetch_assoc($filter_used_result))) {
    $used_category = (int)$filter_used['category_id'];
    if (!in_array($filter_used['sub_category'], $filter_sub_categories[$used_category] ?? [], true)) {
        $filter_sub_categories[$used_category][] = $filter_used['sub_category'];
    }
}
if (!isset($filter_categories[$filter_category_id])) $filter_category_id = 0;
if ($filter_category_id === 0 || !in_array($filter_sub_category, $filter_sub_categories[$filter_category_id] ?? [], true)) $filter_sub_category = '';
$filter_sql = ($filter_category_id > 0 ? ' AND p.category_id=' . $filter_category_id : '')
    . ($filter_sub_category !== '' ? " AND p.sub_category='" . mysqli_real_escape_string($conn, $filter_sub_category) . "'" : '');

$sql = "SELECT
            p.*,
            (SELECT COALESCE(SUM(sb.remaining_quantity),0) FROM stock_batches sb WHERE sb.product_id=p.id AND sb.user_id=p.user_id {$stock_filter}) AS current_stock,
            (SELECT COALESCE(SUM(sb.remaining_quantity),0) FROM stock_batches sb WHERE sb.product_id=p.id AND sb.user_id=p.user_id) AS total_stock,
            c.category_name,
            p.sub_category AS product_sub_category,
            c.category_type
        FROM products p
        LEFT JOIN product_categories c
            ON c.id = p.category_id
        WHERE p.user_id=?
        {$filter_sql}" . ($show_hidden_products ? " AND p.status='hidden'" : product_not_hidden_sql('p')) . "
        ORDER BY p.product_name ASC, p.id ASC";
$hidden_product_count = (int)(mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM products WHERE user_id=" . (int)$user_id . " AND status='hidden'"))[0] ?? 0);

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param($stmt, 'i', $user_id);

mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);
$product_rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
// Purchase Details (RMB, USD, Weight, SH Cost) shown small under the purchase price.
$product_purchase_details = product_purchase_details_map($conn, $user_id, array_column($product_rows, 'id'));
// Each product's own barcode (the one its labels carry); missing ones are created here.
$product_barcodes = product_barcodes_for_items(
    $conn,
    $user_id,
    array_map(fn($product) => ['product' => $product, 'variant' => '', 'position' => 0], $product_rows)
);

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

?>

<?php if(in_array(project_package_company_type($conn, (int)$user_id), ['Stock Product', 'Fashion house'], true)){ ?>
<?php // Scan a label (or a barcode on the screen) to check that it still finds its product. ?>
<?= barcode_test_panel_html($conn, $user_id); ?>
<?php } ?>

<div class="card">

    <div class="card-header">

        <h3 class="card-title">

            <i class="fas fa-box mr-2"></i>

            Products

        </h3>

        <?php if(manager_can_modify() && stock_can_manage_warehouse($conn)){ ?>

        <div class="card-tools">

            <a
                href="create.php" id="product-add-open"
                class="btn btn-primary btn-sm">

                <i class="fas fa-plus"></i>

                Add Product

            </a>

            <?php if ($show_hidden_products) { ?>
            <a href="index.php" class="btn btn-outline-secondary btn-sm ml-1"><i class="fas fa-arrow-left mr-1"></i>Back to products</a>
            <?php } elseif ($hidden_product_count > 0) { ?>
            <a href="index.php?hidden=1" class="btn btn-outline-secondary btn-sm ml-1" title="Products hidden from every list (Edit → Status Active brings one back)"><i class="fas fa-eye-slash mr-1"></i>Hidden products (<?= $hidden_product_count; ?>)</a>
            <?php } ?>
            <?php if ($can_share_list && $product_share_link !== '') { ?>
            <button type="button" class="btn btn-success btn-sm ml-1" id="product-share-open" title="Product list link for customers: opens without login"><i class="fas fa-share-alt mr-1"></i>Share List</button>
            <?php } ?>

        </div>

        <?php } ?>

    </div>

    <div class="card-body">
        <?php if ($product_share_flash !== '') { ?><div class="alert alert-success py-2"><?= htmlspecialchars($product_share_flash); ?></div><?php } ?>
        <div id="product-message" role="status"></div>

        <?php if(isset($_SESSION['error'])){ ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <?= htmlspecialchars($_SESSION['error']); ?>
                <button type="button" class="close" data-dismiss="alert" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <?php unset($_SESSION['error']); ?>
        <?php } ?>

        <?php // Placed by the script below on the table's top line, between "Show entries" and "Search". ?>
        <form method="get" class="form-inline flex-nowrap" id="product-filter">
            <label for="filter_category" class="mr-1 mb-0 font-weight-normal">Category</label>
            <select id="filter_category" name="category_id" class="custom-select custom-select-sm mr-2" style="max-width:170px">
                <option value="">All</option>
                <?php foreach ($filter_categories as $filter_id => $filter_name) { ?>
                    <option value="<?= (int)$filter_id; ?>" <?= $filter_id === $filter_category_id ? 'selected' : ''; ?>><?= htmlspecialchars($filter_name); ?></option>
                <?php } ?>
            </select>
            <label for="filter_sub_category" class="mr-1 mb-0 font-weight-normal">Sub Cat.</label>
            <select id="filter_sub_category" name="sub_category" class="custom-select custom-select-sm mr-2" style="max-width:170px" <?= $filter_category_id === 0 ? 'disabled title="Select a category first"' : ''; ?>>
                <option value="">All</option>
                <?php foreach ($filter_sub_categories[$filter_category_id] ?? [] as $filter_sub) { ?>
                    <option value="<?= htmlspecialchars($filter_sub); ?>" <?= $filter_sub === $filter_sub_category ? 'selected' : ''; ?>><?= htmlspecialchars($filter_sub); ?></option>
                <?php } ?>
            </select>
            <?php if ($filter_category_id > 0) { ?>
                <a href="index.php" class="btn btn-sm btn-outline-secondary text-nowrap" title="Clear filter"><i class="fas fa-times mr-1"></i><?= count($product_rows); ?> found</a>
            <?php } ?>
        </form>
        <script>
        // Choosing a category or sub category shows its products at once; a new category
        // starts with all of its sub categories.
        (function () {
            var form = document.getElementById('product-filter');
            var category = document.getElementById('filter_category');
            var sub = document.getElementById('filter_sub_category');
            // With product_filter_ajax.js loaded the list changes without a reload instead.
            category.addEventListener('change', function () { if (form.dataset.ajaxReady === '1') return; sub.value = ''; form.submit(); });
            sub.addEventListener('change', function () { if (form.dataset.ajaxReady === '1') return; form.submit(); });
        })();
        </script>

        <style>
            #product-list .product-name-column{min-width:240px}
            #product-list .product-barcode-column{min-width:150px;white-space:nowrap}
            #product-list .purchase-price-column{width:1%;white-space:nowrap}
            #product-list .sale-price-column{min-width:100px!important;width:100px!important;white-space:nowrap}
            /* Branch Stock and Total Stock: only as wide as their numbers need. */
            #product-list .all-branch-stock-column,#product-list .branch-stock-column{width:1%!important;min-width:85px!important;white-space:normal}
            #product-list .product-action-column{width:76px!important;min-width:76px!important;white-space:nowrap}
            #product-list.inventory-sales-product-list{table-layout:auto}
            #product-list .product-code-column{min-width:90px;white-space:nowrap}
            #product-list.inventory-sales-product-list .inventory-product-column{min-width:200px}
            #product-list.inventory-sales-product-list .purchase-price-column{width:125px;min-width:125px;word-break:normal;overflow-wrap:normal}
            .product-photo-preview{padding:0;border:0;background:transparent;cursor:zoom-in;line-height:0}
            .product-photo-preview img{transition:transform .15s ease}
            .product-photo-preview:hover img{transform:scale(1.08)}
        </style>
        <table
            id="product-list" data-csrf="<?= htmlspecialchars($_SESSION['product_delete_csrf']) ?>" data-stock-csrf="<?= htmlspecialchars(stock_csrf_token()) ?>"
            class="table table-bordered table-striped<?= !$product_photos_enabled ? ' inventory-sales-product-list' : '' ?>">

            <thead>

            <tr>

                <?php if($product_photos_enabled){ ?><th class="photo-column">Photo</th><?php } ?>
                <th class="product-name-column<?= !$product_photos_enabled ? ' inventory-product-column' : '' ?>">Product</th>
                <th class="product-code-column">Code</th>
                <th class="product-barcode-column">Barcode</th>
                <th class="purchase-price-column">Purchase Price</th>
                <th class="sale-price-column">Sale Price</th>
                <?php if($multi_branch){ ?>
                    <th class="branch-stock-column">Branch Stock</th>
                <?php } ?>
                <?php if($show_expired_on){ ?>
                    <th>Expiry on</th>
                <?php } ?>
                <th><?= $multi_branch ? 'Warehouse Stock' : 'Stock'; ?></th>
                <?php if($multi_branch){ ?>
                    <th class="all-branch-stock-column"><?= $is_fashion_house ? 'All Branch Stock' : 'Total Stock'; ?></th>
                <?php } ?>
                <th>Status</th>
                <?php if(manager_can_modify() && stock_can_manage_warehouse($conn)){ ?>
                    <th class="product-action-column">Action</th>
                <?php } ?>

            </tr>

            </thead>

            <tbody>

            <?php foreach($product_rows as $row){ ?>

            <?php
            $product_has_transactions = product_has_transactions($conn, (int)$row['id'], $user_id);
            $variant_stock_stmt = mysqli_prepare(
                $conn,
                'SELECT variant_name, COALESCE(SUM(remaining_quantity),0) AS quantity
                 FROM stock_batches
                 WHERE product_id=? AND user_id=? AND branch_id=? AND variant_name<>\'\'
                 GROUP BY variant_name ORDER BY variant_name'
            );
            mysqli_stmt_bind_param($variant_stock_stmt, 'iii', $row['id'], $user_id, $stock_branch_id);
            mysqli_stmt_execute($variant_stock_stmt);
            $variant_stocks = mysqli_stmt_get_result($variant_stock_stmt);
            $variant_quantities = [];
            while($variant_stock = mysqli_fetch_assoc($variant_stocks)){
                $variant_quantities[$variant_stock['variant_name']] = $variant_stock['quantity'];
            }
            mysqli_stmt_close($variant_stock_stmt);
            $total_variant_quantities = [];

            if($multi_branch){
                $total_variant_stock_stmt = mysqli_prepare(
                    $conn,
                    'SELECT variant_name, COALESCE(SUM(remaining_quantity),0) AS quantity
                     FROM stock_batches
                     WHERE product_id=? AND user_id=? AND variant_name<>\'\'
                     GROUP BY variant_name'
                );
                mysqli_stmt_bind_param($total_variant_stock_stmt, 'ii', $row['id'], $user_id);
                mysqli_stmt_execute($total_variant_stock_stmt);
                $total_variant_stocks = mysqli_stmt_get_result($total_variant_stock_stmt);

                while($total_variant_stock = mysqli_fetch_assoc($total_variant_stocks)){
                    $total_variant_quantities[$total_variant_stock['variant_name']] = $total_variant_stock['quantity'];
                }

                mysqli_stmt_close($total_variant_stock_stmt);
            }
            ?>

            <tr>
                <?php if($product_photos_enabled){ ?><td><button type="button" class="product-photo-preview" data-photo-src="<?= htmlspecialchars(product_image_url($conn, $row['photo_path'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" data-photo-alt="<?= htmlspecialchars($row['product_name'], ENT_QUOTES, 'UTF-8'); ?>" title="Click to view larger photo"><img src="<?= htmlspecialchars(product_image_url($conn, $row['photo_path'] ?? '')); ?>" alt="<?= htmlspecialchars($row['product_name']); ?>" style="width:46px;height:46px;object-fit:cover;border-radius:4px"></button></td><?php } ?>

                <td class="product-name-column<?= !$product_photos_enabled ? ' inventory-product-column' : '' ?>">
                    <?= htmlspecialchars($row['product_name']); ?>
                </td>

                <td class="product-code-column"><?= trim((string)$row['sku']) !== '' ? htmlspecialchars($row['sku']) : '-'; ?></td>

                <?php $product_barcode = $product_barcodes[(int)$row['id']][''] ?? ''; ?>
                <td class="product-barcode-column">
                    <?php if($product_barcode !== ''){ ?>
                        <span class="product-barcode-img" role="button" tabindex="0" data-barcode="<?= htmlspecialchars($product_barcode, ENT_QUOTES, 'UTF-8'); ?>" data-product-id="<?= (int)$row['id']; ?>" data-product-name="<?= htmlspecialchars($row['product_name'], ENT_QUOTES, 'UTF-8'); ?>" title="<?= htmlspecialchars($product_barcode, ENT_QUOTES, 'UTF-8'); ?> (click to print)" aria-label="Print barcode of <?= htmlspecialchars($row['product_name'], ENT_QUOTES, 'UTF-8'); ?>"><span class="d-none"><?= htmlspecialchars($product_barcode); ?></span></span>
                    <?php }else{ ?>
                        -
                    <?php } ?>
                </td>

                <td class="purchase-price-column">
                    BDT <?= number_format($row['purchase_price'],2); ?>
                    <?= product_purchase_details_list_html($product_purchase_details[(int)$row['id']] ?? null); ?>
                </td>

                <td class="sale-price-column">
                    <span class="ppe-value">BDT <?= number_format($row['sale_price'],2); ?></span>
                    <?php if($can_edit_sale_price){ ?><button type="button" class="btn btn-link btn-sm p-0 ml-1 product-price-edit" data-id="<?= (int)$row['id']; ?>" data-price="<?= htmlspecialchars(number_format((float)$row['sale_price'], 2, '.', '')); ?>" title="Change sale price" aria-label="Change sale price of <?= htmlspecialchars($row['product_name'], ENT_QUOTES, 'UTF-8'); ?>"><i class="fas fa-pen"></i></button><?php } ?>
                </td>

                <?php if($multi_branch){ ?>
                    <?php // Branch Stock: every branch except the Main Warehouse (Total Stock − Warehouse Stock). ?>
                    <td class="branch-stock-column">
                        <?php if($row['category_type'] === 'non_stock'){ ?>
                            Not tracked
                        <?php }else{ ?>
                            <?= number_format(max(0, (float)$row['total_stock'] - (float)$row['current_stock']), 0); ?>
                            <?php
                            $branch_variant_parts = [];
                            $branch_variant_order = $variants_enabled
                                ? array_unique(array_merge(product_variant_names($conn, (int)$row['id'], $user_id), array_keys($total_variant_quantities)))
                                : [];
                            foreach($branch_variant_order as $variant_name){
                                $branch_quantity = (float)($total_variant_quantities[$variant_name] ?? 0) - (float)($variant_quantities[$variant_name] ?? 0);
                                if($branch_quantity > 0){
                                    $branch_variant_parts[] = htmlspecialchars($variant_name) . ': ' . number_format($branch_quantity, 0);
                                }
                            }
                            ?>
                            <?php if($branch_variant_parts){ ?><small class="d-block text-muted"><?= implode(' || ', $branch_variant_parts); ?></small><?php } ?>
                        <?php } ?>
                    </td>
                <?php } ?>

                <?php if($show_expired_on){ ?>
                    <td><?= htmlspecialchars(app_date($row['expired_on'] ?? '')); ?></td>
                <?php } ?>

                <td>
                    <?= $row['category_type'] === 'non_stock' ? 'Not tracked' : number_format($row['current_stock'], 0); ?>
                    <?php
                    $variant_order = $variants_enabled
                        ? array_unique(array_merge(product_variant_names($conn, (int)$row['id'], $user_id), array_keys($variant_quantities)))
                        : [];
                    $variant_parts = [];
                    foreach($variant_order as $variant_name){
                        if(array_key_exists($variant_name, $variant_quantities)){
                            $variant_parts[] = htmlspecialchars($variant_name) . ': ' . number_format($variant_quantities[$variant_name], 0);
                        }
                    }
                    ?>
                    <?php if($variant_parts){ ?><small class="d-block text-muted"><?= implode(' || ', $variant_parts); ?></small><?php } ?>
                </td>

                <?php if($multi_branch){ ?>
                    <td class="all-branch-stock-column">
                        <?= $row['category_type'] === 'non_stock' ? 'Not tracked' : number_format($row['total_stock'], 0); ?>
                        <?php
                        $total_variant_order = $variants_enabled
                            ? array_unique(array_merge(
                                product_variant_names($conn, (int)$row['id'], $user_id),
                                array_keys($total_variant_quantities)
                            ))
                            : [];
                        $total_variant_parts = [];
                        foreach($total_variant_order as $variant_name){
                            if(array_key_exists($variant_name, $total_variant_quantities)){
                                $total_variant_parts[] = htmlspecialchars($variant_name) . ': '
                                    . number_format($total_variant_quantities[$variant_name], 0);
                            }
                        }
                        ?>
                        <?php if($total_variant_parts){ ?><small class="d-block text-muted"><?= implode(' || ', $total_variant_parts); ?></small><?php } ?>
                    </td>
                <?php } ?>

                <td>

                    <?php if($row['status']=='active' && $can_share_hide){
                        // Status on the shared list: Active, Hide, Hot Sale or New Arrival (click to choose).
                        $share_status = (int)($row['share_hidden'] ?? 0) === 1 ? 'hide' : (in_array($row['share_tag'] ?? '', ['hot', 'new', 'offer', 'soon'], true) ? $row['share_tag'] : 'active');
                        $share_badges = ['active' => ['Active', 'badge-success'], 'hide' => ['Hide', 'badge-secondary'], 'hot' => ['Hot Sale', 'badge-danger'], 'new' => ['New Arrival', 'badge-primary'], 'offer' => ['Offered', 'badge-warning'], 'soon' => ['Coming Soon', 'badge-info']]; ?>

                        <button type="button" class="badge border-0 product-share-toggle <?= $share_badges[$share_status][1]; ?>" data-product-id="<?= (int)$row['id']; ?>" data-status="<?= $share_status; ?>" title="Status on the shared Product List. Click to change it." style="cursor:pointer"><?= $share_badges[$share_status][0]; ?> <i class="fas fa-caret-down ml-1"></i></button>

                    <?php } elseif($row['status']=='active'){ ?>

                        <span class="badge badge-success">
                            Active
                        </span>

                    <?php } else { ?>

                        <span class="badge <?= $row['status'] === 'hidden' ? 'badge-dark' : 'badge-danger'; ?>">
                            <?= $row['status'] === 'hidden' ? 'Hidden' : 'Inactive'; ?>
                        </span>

                    <?php } ?>

                </td>

                <?php if(manager_can_modify() && stock_can_manage_warehouse($conn)){ ?>
                <td class="product-action-column">

                    <?php if(!$product_has_transactions || $product_edit_always){ ?>
                        <a
                            href="edit.php?id=<?= $row['id']; ?>"
                            class="btn btn-warning btn-sm"
                            title="<?= $product_has_transactions ? 'Edit Product (category, purchase price and opening stock are locked)' : 'Edit Product' ?>">

                            <i class="fas fa-edit"></i>

                        </a>

                    <?php }else{ ?>
                        <button
                            type="button"
                            class="btn btn-warning btn-sm"
                            disabled
                            title="This product is locked because it already has transactions.">

                            <i class="fas fa-edit"></i>

                        </button>
                    <?php } ?>

                    <?php if(!$product_has_transactions){ ?>
                        <button type="button"
                            data-product-id="<?= (int)$row['id']; ?>"
                            class="btn btn-danger btn-sm product-delete"
                            title="Delete Product">

                            <i class="fas fa-trash"></i>

                        </button>
                    <?php }else{ ?>
                        <button
                            type="button"
                            class="btn btn-danger btn-sm"
                            disabled
                            title="This product is locked because it already has transactions.">

                            <i class="fas fa-trash"></i>

                        </button>
                    <?php } ?>

                </td>
                <?php } ?>

            </tr>

            <?php } ?>

            </tbody>

        </table>

    </div>

</div>

<?php if ($can_share_list && $product_share_link !== '') { ?>
<div class="modal fade" id="product-share-modal" tabindex="-1" role="dialog" aria-hidden="true">
    <?php // The short link fits a normal-width window (as the partner Ledger Link). ?>
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header py-2"><h5 class="modal-title"><i class="fas fa-share-alt mr-1"></i>Product List Link</h5><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>
            <div class="modal-body">
                <p class="small text-muted mb-2">Send a link to customers. It opens your product list (photo, name, stock status, and the price if that link shows it) with the latest stock, and they can print it. No login is needed.</p>
                <?php foreach ($product_share_links as $share_link) { ?>
                <div class="border rounded p-2 mb-2">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="badge <?= $share_link['show_price'] ? 'badge-info' : 'badge-secondary'; ?>"><?= $share_link['show_price'] ? 'With Price' : 'Without Price'; ?></span>
                        <?php if (count($product_share_links) > 1) { ?>
                        <form method="post" class="m-0" onsubmit="return confirm('Stop this link? It will no longer open.');">
                            <input type="hidden" name="action" value="share_list_stop">
                            <input type="hidden" name="link_id" value="<?= (int)$share_link['id']; ?>">
                            <button type="submit" class="btn btn-link btn-sm text-danger p-0" title="This link will no longer open"><i class="fas fa-ban mr-1"></i>Stop</button>
                        </form>
                        <?php } ?>
                    </div>
                    <div class="input-group input-group-sm mb-1">
                        <input type="text" class="form-control product-share-url" readonly value="<?= htmlspecialchars($share_link['url']); ?>">
                        <div class="input-group-append"><button type="button" class="btn btn-primary product-share-copy"><i class="fas fa-copy mr-1"></i>Copy</button></div>
                    </div>
                    <a href="<?= htmlspecialchars($share_link['url']); ?>" class="btn btn-outline-secondary btn-sm" target="_blank" rel="noopener"><i class="fas fa-external-link-alt mr-1"></i>Open</a>
                    <a href="https://wa.me/?text=<?= rawurlencode('Our product list: ' . $share_link['url']); ?>" class="btn btn-outline-success btn-sm" target="_blank" rel="noopener"><i class="fab fa-whatsapp mr-1"></i>WhatsApp</a>
                </div>
                <?php } ?>
            </div>
            <form method="post" class="modal-footer py-2 d-flex justify-content-between">
                <input type="hidden" name="action" value="share_list_renew">
                <span class="small text-muted">One more link; the ones above keep working.</span>
                <span class="d-flex align-items-center">
                    <span class="custom-control custom-checkbox mr-3">
                        <input type="checkbox" class="custom-control-input" id="share_show_price" name="show_price" value="1">
                        <label class="custom-control-label small" for="share_show_price">Show Price</label>
                    </span>
                    <button type="submit" class="btn btn-outline-primary btn-sm"><i class="fas fa-plus mr-1"></i>New Link</button>
                </span>
            </form>
        </div>
    </div>
</div>
<?php } ?>

<div class="modal fade" id="product-photo-preview-modal" tabindex="-1" role="dialog" aria-labelledby="product-photo-preview-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header"><h5 class="modal-title" id="product-photo-preview-title">Product Photo</h5><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>
            <div class="modal-body text-center p-3"><img id="product-photo-preview-image" src="" alt="" style="max-width:100%;max-height:70vh;object-fit:contain"></div>
        </div>
    </div>
</div>

<?php
$product_list_non_sortable_columns = $product_photos_enabled ? '[0]' : '[]';
// Clicking a barcode picture opens the barcode print popup.
$barcode_popup_config = [
    'url' => app_path('products/barcode_print.php'),
    'labelsUrl' => is_admin_user() && in_array(project_package_company_type($conn, (int)$user_id), ['Stock Product', 'Fashion house'], true)
        ? app_path('user_management/barcode_labels.php')
        : '',
];
$page_script = '<script>window.PRODUCT_SHARE_REOPEN = ' . ($product_share_reopen ? 'true' : 'false') . '; window.PRODUCT_PRICE_EDIT = ' . json_encode(['url' => app_path('products/update_sale_price.php'), 'token' => $_SESSION['product_price_token']], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>
<script src="' . htmlspecialchars(app_path('assets/js/product_price_edit.js') . '?v=' . @filemtime(dirname(__DIR__) . '/assets/js/product_price_edit.js')) . '"></script>
<script src="' . htmlspecialchars(app_path('adminlte/plugins/jsbarcode/JsBarcode.code128.min.js')) . '"></script>
<script>window.BARCODE_PRINT = ' . json_encode($barcode_popup_config, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>
<script src="' . htmlspecialchars(app_path('assets/js/product_filter_ajax.js') . '?v=' . @filemtime(dirname(__DIR__) . '/assets/js/product_filter_ajax.js')) . '"></script>
<script src="' . htmlspecialchars(app_path('assets/js/barcode_print_popup.js') . '?v=' . @filemtime(dirname(__DIR__) . '/assets/js/barcode_print_popup.js')) . '"></script>
' . str_replace('__NON_SORTABLE_COLUMNS__', $product_list_non_sortable_columns, <<<'SCRIPT'
<script>
$(function () {
    const table = $('#product-list').DataTable({
        responsive: false, autoWidth: false, order: [], pageLength: 10,
        lengthMenu: [10, 25, 50, 100],
        dom: '<"row align-items-center mb-3"<"col-lg-3 col-md-6"l><"col-lg-6 col-md-12 order-3 order-lg-2 product-filter-slot d-flex justify-content-lg-center mt-2 mt-lg-0"><"col-lg-3 col-md-6 order-2 order-lg-3"f>>rtip',
        columnDefs: [{targets: __NON_SORTABLE_COLUMNS__, orderable: false, searchable: false}]
    });
    // Category / Sub Category filter on the same line as "Show entries" and "Search".
    $('#product-filter').appendTo('#product-list_wrapper .product-filter-slot');
    if (window.productFilterAjax) window.productFilterAjax('product-filter', 'product-list');
    $(document).on('click', '.product-delete', async function(){
        if (!confirm('Delete this product?')) return;
        const button=this; button.disabled=true;
        try {
            const response=await fetch('delete.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded','Accept':'application/json'}, body:new URLSearchParams({id:button.dataset.productId,csrf:$('#product-list').attr('data-csrf'),stock_csrf:$('#product-list').attr('data-stock-csrf')})});
            const responseText=await response.text();
            let data;
            try { data=JSON.parse(responseText); }
            catch (_) { throw new Error(response.status===403 ? 'Request could not be verified. Reload this page and try again.' : 'Unexpected server response. Reload this page and try again.'); }
            if (!response.ok || !data.success) throw new Error(data.message || 'Delete failed.');
            table.row($(button).closest('tr')).remove().draw(false);
            $('#product-message').attr('class','alert alert-success').text('Product deleted.');
        } catch(error) { $('#product-message').attr('class','alert alert-danger').text(error.message); }
        finally {button.disabled=false;}
    });
    // Status on the shared Product List (Partner Shop companies): a small menu under the badge with
    // Active, Hide, Hot Sale and New Arrival. New Arrival products come first on the list, then Hot Sale.
    const shareStatuses = {active: ['Active', 'badge-success', 'Shown on the shared list.'], hide: ['Hide', 'badge-secondary', 'Hidden from the shared list.'], hot: ['Hot Sale', 'badge-danger', 'Shown near the top as Hot Sale.'], new: ['New Arrival', 'badge-primary', 'Shown at the top as New Arrival.'], offer: ['Offered', 'badge-warning', 'Shown at the very top as Offered.'], soon: ['Coming Soon', 'badge-info', 'Shown as Coming Soon.']};
    const shareMenu = $('<div class="dropdown-menu shadow" style="position:absolute;display:none;z-index:2000;min-width:0"></div>').appendTo('body');
    Object.keys(shareStatuses).forEach(function (key) {
        $('<button type="button" class="dropdown-item py-1"></button>').attr('data-status', key)
            .append($('<span class="badge"></span>').addClass(shareStatuses[key][1]).text(shareStatuses[key][0])).appendTo(shareMenu);
    });
    let shareTarget = null;
    $(document).on('click', '.product-share-toggle', function (event) {
        event.stopPropagation();
        if (shareTarget === this && shareMenu.is(':visible')) { shareMenu.hide(); shareTarget = null; return; }
        shareTarget = this;
        const offset = $(this).offset();
        shareMenu.find('.dropdown-item').removeClass('active').filter('[data-status="' + this.dataset.status + '"]').addClass('active');
        shareMenu.css({top: offset.top + $(this).outerHeight() + 4, left: Math.max(8, Math.min(offset.left, $(window).width() - 300))}).show();
    });
    $(document).on('click', function () { shareMenu.hide(); shareTarget = null; });
    shareMenu.on('click', '.dropdown-item', async function (event) {
        event.stopPropagation();
        const button = shareTarget, status = this.dataset.status;
        shareMenu.hide(); shareTarget = null;
        if (!button || status === button.dataset.status) return;
        button.disabled = true;
        try {
            const response = await fetch('index.php', {method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json'}, body: new URLSearchParams({action: 'share_toggle', id: button.dataset.productId, status: status, csrf: $('#product-list').attr('data-csrf'), stock_csrf: $('#product-list').attr('data-stock-csrf')})});
            let data;
            try { data = await response.json(); } catch (_) { throw new Error('Unexpected server response. Reload this page and try again.'); }
            if (!response.ok || !data.success) throw new Error(data.message || 'Status could not be changed.');
            button.dataset.status = data.status;
            button.className = 'badge border-0 product-share-toggle ' + shareStatuses[data.status][1];
            button.innerHTML = '';
            button.append(shareStatuses[data.status][0] + ' ');
            $(button).append('<i class="fas fa-caret-down ml-1"></i>');
            $('#product-message').attr('class', 'alert alert-success').text({active: 'Product shown on the shared Product List.', hide: 'Product hidden from the shared Product List.', hot: 'Product marked Hot Sale: it is shown near the top of the shared Product List.', new: 'Product marked New Arrival: it is shown at the top of the shared Product List.', offer: 'Product marked Offered: it is shown at the very top of the shared Product List.', soon: 'Product marked Coming Soon on the shared Product List.'}[data.status]);
        } catch (error) { $('#product-message').attr('class', 'alert alert-danger').text(error.message); }
        finally { button.disabled = false; }
    });
    $('#product-share-open').on('click', function () { $('.product-share-copy').html('<i class="fas fa-copy mr-1"></i>Copy'); $('#product-share-modal').modal('show'); });
    // Back from New Link / Stop: the links window opens again.
    if (window.PRODUCT_SHARE_REOPEN) $('#product-share-modal').modal('show');
    $(document).on('click', '.product-share-copy', function () {
        var input = $(this).closest('.input-group').find('.product-share-url')[0], button = $(this);
        var done = function () { button.html('<i class="fas fa-check mr-1"></i>Copied'); };
        input.select();
        if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(input.value).then(done, function () { document.execCommand('copy'); done(); });
        else { document.execCommand('copy'); done(); }
    });
    $(document).on('click', '.product-photo-preview', function () {
        $('#product-photo-preview-image').attr({src: this.dataset.photoSrc, alt: this.dataset.photoAlt || 'Product photo'});
        $('#product-photo-preview-title').text(this.dataset.photoAlt || 'Product Photo');
        $('#product-photo-preview-modal').modal('show');
    });
});
</script>
SCRIPT
);
require_once '../includes/footer.php';
?>
<?php // Add opens the create form in a popup here, as on the Vendor list. ?>
<script src="<?= htmlspecialchars(app_path('assets/js/modal_create.js') . '?v=' . @filemtime(dirname(__DIR__) . '/assets/js/modal_create.js')); ?>"></script>
<script>if (window.ModalCreate) ModalCreate.bind('#product-add-open', {url: 'create.php', title: 'Add Product', focus: '[name=product_name]', size: 'xl', width: 980});</script>

