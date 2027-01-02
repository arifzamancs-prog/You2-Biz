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
require_once '../includes/product_location_helper.php'; // Product Location: [Rack no. …] beside the name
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
// An account with no Head Office set up (Super Admin's own): all stock, no crash.
try {
    $stock_branch_id = $multi_branch
        ? stock_warehouse_id($conn, $user_id)
        : stock_head_office_id($conn, $user_id);
} catch (RuntimeException $e) {
    $stock_branch_id = 0;
}
$stock_filter = $stock_branch_id > 0 ? ' AND sb.branch_id=' . $stock_branch_id : '';
// Multi Branch: a Branch filter beside Category / Sub Cat., All Branch by default. All Branch
// shows one "All Branch Stock" column (every branch and the Main Warehouse); a branch shows
// "{Branch} Stock". Single branch: the Stock column as before.
// Purchase Details shown (Product Settings): Model and Brand (the sub category) columns right
// of Product.
$product_model_brand_columns = product_purchase_details_enabled() && product_form_option_enabled($conn, $user_id, 'purchase_details');
$filter_branches = [];
$filter_branch_id = 0;
$stock_column_label = 'Stock';
if ($multi_branch) {
    $filter_branch_result = mysqli_query($conn, "SELECT id, branch_name FROM branches WHERE user_id=" . (int)$user_id . " AND status='active' ORDER BY is_head_office DESC, branch_name='Main Warehouse' DESC, branch_name ASC");
    while ($filter_branch_result && ($filter_branch = mysqli_fetch_assoc($filter_branch_result))) {
        $filter_branches[(int)$filter_branch['id']] = $filter_branch['branch_name'];
    }
    $filter_branch_id = max(0, (int)($_GET['branch_id'] ?? 0));
    if (!isset($filter_branches[$filter_branch_id])) $filter_branch_id = 0;
    $stock_branch_id = $filter_branch_id;
    $stock_filter = $filter_branch_id > 0 ? ' AND sb.branch_id=' . $filter_branch_id : '';
    $stock_column_label = $filter_branch_id > 0 ? $filter_branches[$filter_branch_id] . ' Stock' : 'All Branch Stock';
}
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
        // The saved status: active, hide or the tags in list order ("offer,hot").
        $saved_tags = product_share_tags($share_status);
        echo json_encode(['success' => true, 'hidden' => $hide, 'status' => in_array($share_status, ['active', 'hide'], true) ? $share_status : implode(',', $saved_tags)]);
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
// Model filter (Sale by Model on): the models written in the products' details, between Sub Cat. and Branch.
// Only the models of the chosen Category / Sub Cat. are listed (a model not in it is cleared).
$filter_models = [];
$filter_model = '';
if ($product_model_brand_columns) {
    product_purchase_details_schema($conn);
    $filter_model_scope = ($filter_category_id > 0 ? ' AND p.category_id=' . $filter_category_id : '')
        . ($filter_sub_category !== '' ? " AND p.sub_category='" . mysqli_real_escape_string($conn, $filter_sub_category) . "'" : '');
    $filter_model_result = mysqli_query($conn, $filter_model_scope === ''
        ? "SELECT DISTINCT model FROM product_purchase_details WHERE user_id=" . (int)$user_id . " AND model IS NOT NULL AND model<>''"
        : "SELECT DISTINCT ppd.model FROM product_purchase_details ppd INNER JOIN products p ON p.id=ppd.product_id AND p.user_id=ppd.user_id
            WHERE ppd.user_id=" . (int)$user_id . " AND ppd.model IS NOT NULL AND ppd.model<>''" . $filter_model_scope);
    while ($filter_model_result && ($filter_model_row = mysqli_fetch_row($filter_model_result))) $filter_models[] = trim((string)$filter_model_row[0]);
    $filter_models = array_values(array_unique(array_filter($filter_models, 'strlen')));
    natcasesort($filter_models);
    $filter_model = trim((string)($_GET['model'] ?? ''));
    if (!in_array($filter_model, $filter_models, true)) $filter_model = '';
}
$filter_sql = ($filter_category_id > 0 ? ' AND p.category_id=' . $filter_category_id : '')
    . ($filter_sub_category !== '' ? " AND p.sub_category='" . mysqli_real_escape_string($conn, $filter_sub_category) . "'" : '')
    . ($filter_model !== '' ? " AND p.id IN (SELECT ppd.product_id FROM product_purchase_details ppd WHERE ppd.user_id=" . (int)$user_id . " AND ppd.model='" . mysqli_real_escape_string($conn, $filter_model) . "')" : '');

// Category / Sub Cat. / Model are filtered in the browser, on the rows already there (no reload,
// user 2027-01-01): every product is sent, each row carrying its category, sub cat. and model.
// Branch still reloads the list (the stock shown is that branch's).
// The models of each category / sub cat., for the Model list in the browser.
$filter_model_pairs = [];
if ($product_model_brand_columns) {
    $pair_result = mysqli_query($conn, "SELECT DISTINCT p.category_id, COALESCE(p.sub_category,'') AS sub_category, ppd.model FROM product_purchase_details ppd INNER JOIN products p ON p.id=ppd.product_id AND p.user_id=ppd.user_id WHERE ppd.user_id=" . (int)$user_id . " AND ppd.model IS NOT NULL AND ppd.model<>''");
    while ($pair_result && ($pair = mysqli_fetch_row($pair_result))) $filter_model_pairs[] = [(int)$pair[0], (string)$pair[1], trim((string)$pair[2])];
}
$sql = "SELECT
            p.*,
            -- Stock is filled in below for the rows sent now only (a big list was slow: every part
            -- summed the stock of every product again).
            0 AS current_stock,
            0 AS total_stock,
            c.category_name,
            p.sub_category AS product_sub_category,
            c.category_type
        FROM products p
        LEFT JOIN product_categories c
            ON c.id = p.category_id
        WHERE p.user_id=?
        " . ($show_hidden_products ? " AND p.status='hidden'" : product_not_hidden_sql('p')) . "
        ORDER BY p.product_name ASC, p.id ASC";
$hidden_product_count = (int)(mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM products WHERE user_id=" . (int)$user_id . " AND status='hidden'"))[0] ?? 0);

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param($stmt, 'i', $user_id);

mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);
$product_rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
// Fast first view: the page is sent with the first 50 products; the rest come in the background,
// 200 at a time (index.php?rows_offset=…, assets/js/table_progressive_load.js). Each row's own
// lookups (stock by variant, barcode…) then run only for the rows of that part.
$product_rows_total = count($product_rows);
$product_rows_chunk = isset($_GET['rows_offset']);
$product_rows_offset = $product_rows_chunk ? max(0, (int)$_GET['rows_offset']) : 0;
$product_rows = array_slice($product_rows, $product_rows_offset, $product_rows_chunk ? 500 : 50);
$product_rows_next = $product_rows_offset + count($product_rows);
// The rows sent now: their stock, variant stock and "has transactions" in a few grouped queries
// instead of several per row (user, 2027-01-02: 3,936 products loaded and searched slowly).
$product_variant_stock = [];
$product_tx_map = [];
if ($product_rows) {
    $fast_ids = implode(',', array_map(fn($r) => (int)$r['id'], $product_rows));
    $fast_uid = (int)$user_id;
    $fast_stock = [];
    $fast_result = mysqli_query($conn, "SELECT sb.product_id, COALESCE(SUM(sb.remaining_quantity),0) AS total_qty, COALESCE(SUM(CASE WHEN 1=1 {$stock_filter} THEN sb.remaining_quantity ELSE 0 END),0) AS shown_qty FROM stock_batches sb WHERE sb.user_id={$fast_uid} AND sb.product_id IN ({$fast_ids}) GROUP BY sb.product_id");
    while ($fast_result && ($fast = mysqli_fetch_assoc($fast_result))) $fast_stock[(int)$fast['product_id']] = $fast;
    foreach ($product_rows as &$fast_row) {
        $fast_row['current_stock'] = (float)($fast_stock[(int)$fast_row['id']]['shown_qty'] ?? 0);
        $fast_row['total_stock'] = (float)($fast_stock[(int)$fast_row['id']]['total_qty'] ?? 0);
    }
    unset($fast_row);
    $fast_result = mysqli_query($conn, "SELECT sb.product_id, sb.variant_name, COALESCE(SUM(sb.remaining_quantity),0) AS quantity FROM stock_batches sb WHERE sb.user_id={$fast_uid} AND sb.product_id IN ({$fast_ids}) AND sb.variant_name<>''" . ((int)$stock_branch_id > 0 ? ' AND sb.branch_id=' . (int)$stock_branch_id : '') . " GROUP BY sb.product_id, sb.variant_name ORDER BY sb.variant_name");
    while ($fast_result && ($fast = mysqli_fetch_assoc($fast_result))) $product_variant_stock[(int)$fast['product_id']][$fast['variant_name']] = $fast['quantity'];
    foreach ([
        "SELECT DISTINCT ii.product_id FROM invoice_items ii INNER JOIN invoices i ON i.id=ii.invoice_id WHERE i.user_id={$fast_uid} AND ii.product_id IN ({$fast_ids})",
        "SELECT DISTINCT pi.product_id FROM purchase_items pi INNER JOIN purchases p ON p.id=pi.purchase_id WHERE p.user_id={$fast_uid} AND pi.product_id IN ({$fast_ids})",
        "SELECT DISTINCT product_id FROM stock_transactions WHERE user_id={$fast_uid} AND product_id IN ({$fast_ids})",
    ] as $fast_sql) {
        $fast_result = mysqli_query($conn, $fast_sql);
        while ($fast_result && ($fast = mysqli_fetch_row($fast_result))) $product_tx_map[(int)$fast[0]] = true;
    }
}
// Multi Branch: the stock of each branch, shown when the pointer rests on a row's stock
// (user, 2027-01-02). [product_id => [branch_id => qty]], for the rows sent now.
$product_branch_stock = [];
$product_branch_names = [];
if ($multi_branch && $product_rows) {
    $pbs_ids = implode(',', array_map(fn($r) => (int)$r['id'], $product_rows));
    $pbs_result = mysqli_query($conn, "SELECT product_id, branch_id, SUM(remaining_quantity) AS qty FROM stock_batches WHERE user_id=" . (int)$user_id . " AND product_id IN ({$pbs_ids}) GROUP BY product_id, branch_id HAVING ABS(SUM(remaining_quantity)) > 0.0001");
    while ($pbs_result && ($pbs = mysqli_fetch_assoc($pbs_result))) {
        $product_branch_stock[(int)$pbs['product_id']][(int)$pbs['branch_id']] = (float)$pbs['qty'];
    }
    // Head Office first, Main Warehouse next, then by name (inactive ones too: they may hold stock).
    $pbs_names = mysqli_query($conn, "SELECT id, branch_name FROM branches WHERE user_id=" . (int)$user_id . " ORDER BY is_head_office DESC, branch_name='Main Warehouse' DESC, branch_name ASC");
    while ($pbs_names && ($pbs_name = mysqli_fetch_assoc($pbs_names))) $product_branch_names[(int)$pbs_name['id']] = (string)$pbs_name['branch_name'];
}
// Purchase Details (RMB, USD, Weight, SH Cost) shown small under the purchase price.
$product_purchase_details = product_purchase_details_map($conn, $user_id, array_column($product_rows, 'id'));
// Each product's own barcode (the one its labels carry); missing ones are created here.
$product_barcodes = product_barcodes_for_items(
    $conn,
    $user_id,
    array_map(fn($product) => ['product' => $product, 'variant' => '', 'position' => 0], $product_rows)
);

// A background part: only its rows (no page around them).
if ($product_rows_chunk) {
    echo '<table id="product-list" data-rows-total="' . $product_rows_total . '" data-rows-next="' . $product_rows_next . '"><tbody>';
    foreach ($product_rows as $row) { include __DIR__ . '/index_rows.php'; }
    echo '</tbody></table>';
    exit;
}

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

        <style>
            /* While the page loads (before the list's script has set it up: paging, filter line,
               barcodes), the raw list is kept out of sight in the room of 10 rows, so nothing jumps
               when it is set up. If the script never runs, the list shows after a few seconds. */
            body:not(.pl-fallback) #product-list:not(.dataTable){visibility:hidden}
            body:not(.pl-fallback) #product-list:not(.dataTable) tbody tr:nth-child(n+11){display:none}
            body:not(.pl-fallback) #product-filter{display:none!important}
            body:not(.pl-fallback) .product-filter-slot #product-filter{display:flex!important}
        </style>
        <script>setTimeout(function () { if (!document.querySelector('#product-list.dataTable')) document.body.classList.add('pl-fallback'); }, 15000);</script>
        <?php // Placed by the script below on the table's top line, between "Show entries" and "Search". ?>
        <form method="get" class="form-inline" id="product-filter">
            <span class="pf-pair"><label for="filter_category" class="mr-1 mb-0 font-weight-normal">Category</label>
            <select id="filter_category" name="category_id" class="custom-select custom-select-sm mr-2" style="max-width:170px" data-client-filter>
                <option value="">All</option>
                <?php foreach ($filter_categories as $filter_id => $filter_name) { ?>
                    <option value="<?= (int)$filter_id; ?>" <?= $filter_id === $filter_category_id ? 'selected' : ''; ?>><?= htmlspecialchars($filter_name); ?></option>
                <?php } ?>
            </select></span>
            <span class="pf-pair"><label for="filter_sub_category" class="mr-1 mb-0 font-weight-normal">Sub Cat.</label>
            <select id="filter_sub_category" name="sub_category" class="custom-select custom-select-sm mr-2" style="max-width:170px" data-client-filter <?= $filter_category_id === 0 ? 'disabled title="Select a category first"' : ''; ?>>
                <option value="">All</option>
                <?php foreach ($filter_sub_categories[$filter_category_id] ?? [] as $filter_sub) { ?>
                    <option value="<?= htmlspecialchars($filter_sub); ?>" <?= $filter_sub === $filter_sub_category ? 'selected' : ''; ?>><?= htmlspecialchars($filter_sub); ?></option>
                <?php } ?>
            </select></span>
            <?php if ($product_model_brand_columns) { ?>
                <span class="pf-pair"><label for="filter_model" class="mr-1 mb-0 font-weight-normal">Model</label>
                <select id="filter_model" name="model" class="custom-select custom-select-sm mr-2" style="width:auto;max-width:120px" data-client-filter>
                    <option value="">All</option>
                    <?php foreach ($filter_models as $filter_model_name) { ?>
                        <option value="<?= htmlspecialchars($filter_model_name); ?>" <?= $filter_model_name === $filter_model ? 'selected' : ''; ?>><?= htmlspecialchars($filter_model_name); ?></option>
                    <?php } ?>
                </select></span>
            <?php } ?>
            <?php if ($multi_branch) { ?>
                <span class="pf-pair"><label for="filter_branch" class="mr-1 mb-0 font-weight-normal">Branch</label>
                <select id="filter_branch" name="branch_id" class="custom-select custom-select-sm mr-2" style="max-width:170px">
                    <option value="">All Branch</option>
                    <?php foreach ($filter_branches as $filter_id => $filter_name) { ?>
                        <option value="<?= (int)$filter_id; ?>" <?= $filter_id === $filter_branch_id ? 'selected' : ''; ?>><?= htmlspecialchars($filter_name); ?></option>
                    <?php } ?>
                </select></span>
            <?php } ?>
            <?php // "N found" (clear Category / Sub Cat. / Model): counted and shown in the browser. ?>
            <button type="button" class="btn btn-sm btn-outline-secondary text-nowrap pf-clear" title="Clear filter" style="display:none"><i class="fas fa-times mr-1"></i><span class="pf-found"></span> found</button>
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
            var model = document.getElementById('filter_model');
            if (model) model.addEventListener('change', function () { if (form.dataset.ajaxReady === '1') return; form.submit(); });
        })();
        </script>

        <style>
            /* Filter labels on one line ("Sub Cat." never breaks); boxes keep a readable width. */
            #product-filter{flex-wrap:wrap;justify-content:center;row-gap:6px}
            #product-filter .pf-pair{display:inline-flex;align-items:center;flex-wrap:nowrap}
            #product-filter label{white-space:nowrap}
            #product-filter select{min-width:60px;max-width:140px!important}
            #product-list .product-name-column{min-width:240px}
            #product-list .product-barcode-column{min-width:150px;white-space:nowrap}
            #product-list .purchase-price-column{width:1%;white-space:nowrap}
            #product-list .sale-price-column{min-width:100px!important;width:100px!important;white-space:nowrap}
            /* Branch Stock and Total Stock: only as wide as their numbers need. */
            #product-list .all-branch-stock-column,#product-list .branch-stock-column{width:1%!important;min-width:85px!important;white-space:normal}
            #product-list .product-action-column{width:130px!important;min-width:130px!important;white-space:nowrap}
            #product-list.inventory-sales-product-list{table-layout:auto}
            #product-list .product-code-column{min-width:90px;white-space:nowrap}
            /* Model / Brand columns (Purchase Details shown): wider; Code then narrower, its text wrapping. */
            #product-list .product-model-column,#product-list .product-brand-column{min-width:130px}
            #product-list.has-model-brand .product-code-column{min-width:110px;max-width:130px;width:120px;white-space:normal;word-break:break-all}
            #product-list.inventory-sales-product-list .inventory-product-column{min-width:200px}
            #product-list.inventory-sales-product-list .purchase-price-column{width:125px;min-width:125px;word-break:normal;overflow-wrap:normal}
            /* With Model / Brand the list still fits the screen (no side scroll): Product about half as wide as
               before, the other columns take what they need; text wraps on small screens. */
            #product-list.has-model-brand th,#product-list.has-model-brand td{padding:.5rem .45rem}
            #product-list.has-model-brand .product-name-column{min-width:105px;width:18%}
            #product-list.has-model-brand .product-model-column,#product-list.has-model-brand .product-brand-column{min-width:60px}
            #product-list.has-model-brand .product-code-column{min-width:65px;max-width:110px;width:auto}
            #product-list.has-model-brand .product-barcode-column{min-width:0}
            /* Barcode column narrow (grows with the screen), the barcode filling it. */
            #product-list.has-model-brand .product-barcode-img{display:block}
            /* Laptop screens: Action and Barcode a little narrower so the list still fits. */
            @media (max-width:1500px){#product-list .product-action-column{width:112px!important;min-width:112px!important}#product-list.has-model-brand .product-barcode-img svg{min-width:78px!important}}
            /* Photo: only as wide as the picture. */
            #product-list.has-model-brand .photo-column{width:1%!important;white-space:nowrap}
            #product-list.has-model-brand .product-barcode-column{width:7vw}
            #product-list.has-model-brand .product-barcode-img svg{width:100%!important;min-width:85px;max-width:none;height:34px!important}
            #product-list.has-model-brand .purchase-price-column{white-space:normal;min-width:85px;width:auto}
            #product-list.has-model-brand .sale-price-column{min-width:85px!important;width:auto!important;white-space:normal}
            #product-list.has-model-brand .all-branch-stock-column{min-width:70px!important}
            .product-photo-preview{padding:0;border:0;background:transparent;cursor:zoom-in;line-height:0}
            .product-photo-preview img{transition:transform .15s ease}
            .product-photo-preview:hover img{transform:scale(1.08)}
        </style>
        <table
            id="product-list" data-rows-total="<?= (int)$product_rows_total; ?>" data-rows-next="<?= (int)$product_rows_next; ?>" data-csrf="<?= htmlspecialchars($_SESSION['product_delete_csrf']) ?>" data-stock-csrf="<?= htmlspecialchars(stock_csrf_token()) ?>"
            class="table table-bordered table-striped<?= !$product_photos_enabled ? ' inventory-sales-product-list' : '' ?><?= $product_model_brand_columns ? ' has-model-brand' : '' ?>">

            <thead>

            <tr>

                <?php if($product_photos_enabled){ ?><th class="photo-column">Photo</th><?php } ?>
                <th class="product-name-column<?= !$product_photos_enabled ? ' inventory-product-column' : '' ?>">Product</th>
                <?php if($product_model_brand_columns){ ?>
                    <th class="product-model-column">Model</th>
                    <th class="product-brand-column">Brand</th>
                <?php } ?>
                <th class="product-code-column">Code</th>
                <th class="product-barcode-column">Barcode</th>
                <th class="purchase-price-column">Purchase Price</th>
                <th class="sale-price-column">Sale Price</th>
                <?php if($show_expired_on){ ?>
                    <th>Expiry on</th>
                <?php } ?>
                <th class="all-branch-stock-column" data-filter-head="stock"><?= htmlspecialchars($stock_column_label); ?></th>
                <th>Status</th>
                <?php if(manager_can_modify() && stock_can_manage_warehouse($conn)){ ?>
                    <th class="product-action-column">Action</th>
                <?php } ?>

            </tr>

            </thead>

            <tbody>

            <?php foreach($product_rows as $row){ include __DIR__ . '/index_rows.php'; } ?>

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
            <div class="modal-body text-center p-3"><img id="product-photo-preview-image" alt="" style="max-width:100%;max-height:70vh;object-fit:contain"></div>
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
<script src="' . htmlspecialchars(app_path('assets/js/table_progressive_load.js') . '?v=' . @filemtime(dirname(__DIR__) . '/assets/js/table_progressive_load.js')) . '"></script>
' . str_replace(['__NON_SORTABLE_COLUMNS__', '__PF_SUBS__', '__PF_MODELS__'], [$product_list_non_sortable_columns, json_encode((object)$filter_sub_categories, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS), json_encode($filter_model_pairs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS)], <<<'SCRIPT'
<script>
$(function () {
    const table = $('#product-list').DataTable({
        responsive: false, autoWidth: false, order: [], pageLength: 10,
        lengthMenu: [10, 25, 50, 100],
        dom: '<"row align-items-center mb-3"<"col-lg-2 col-md-6"l><"col-lg-7 col-md-12 order-3 order-lg-2 product-filter-slot d-flex justify-content-lg-center mt-2 mt-lg-0"><"col-lg-3 col-md-6 order-2 order-lg-3"f>>rtip',
        columnDefs: [{targets: __NON_SORTABLE_COLUMNS__, orderable: false, searchable: false}]
    });
    // Category / Sub Category filter on the same line as "Show entries" and "Search".
    $('#product-filter').appendTo('#product-list_wrapper .product-filter-slot');
    if (window.productFilterAjax) window.productFilterAjax('product-filter', 'product-list');
    // Category / Sub Cat. / Model: filtered here, on the products already loaded (no reload).
    (function () {
        const subMap = __PF_SUBS__, modelPairs = __PF_MODELS__;
        const val = (id) => String($('#' + id).val() || '');
        $.fn.dataTable.ext.search.push(function (settings, data, index) {
            if (settings.nTable.id !== 'product-list') return true;
            const row = settings.aoData[index] && settings.aoData[index].nTr;
            if (!row) return true;
            const c = val('filter_category'), s = val('filter_sub_category'), m = val('filter_model');
            return (!c || row.getAttribute('data-cat') === c) && (!s || row.getAttribute('data-sub') === s) && (!m || row.getAttribute('data-model') === m);
        });
        function fillSub() {
            const c = val('filter_category'), box = $('#filter_sub_category'), keep = box.val(), list = subMap[c] || [];
            box.empty().append('<option value="">All</option>');
            list.forEach((name) => box.append($('<option>').val(name).text(name)));
            box.prop('disabled', !c).attr('title', c ? '' : 'Select a category first').val(list.includes(keep) ? keep : '');
        }
        function fillModel() {
            const box = $('#filter_model');
            if (!box.length) return;
            const c = val('filter_category'), s = val('filter_sub_category'), keep = box.val(), seen = new Set();
            modelPairs.forEach((p) => { if ((!c || String(p[0]) === c) && (!s || p[1] === s)) seen.add(p[2]); });
            const list = Array.from(seen).sort((a, b) => a.localeCompare(b, undefined, {numeric: true, sensitivity: 'base'}));
            box.empty().append('<option value="">All</option>');
            list.forEach((name) => box.append($('<option>').val(name).text(name)));
            box.val(list.includes(keep) ? keep : '');
        }
        // The address keeps the filter (a refresh shows the same list).
        function remember() {
            const url = new URL(window.location.href);
            [['category_id', 'filter_category'], ['sub_category', 'filter_sub_category'], ['model', 'filter_model']].forEach(([name, id]) => {
                const v = $('#' + id).length && !$('#' + id).prop('disabled') ? val(id) : '';
                if (v) url.searchParams.set(name, v); else url.searchParams.delete(name);
            });
            if (window.history && history.replaceState) history.replaceState(null, '', url.pathname + url.search);
        }
        function found() {
            const on = !!(val('filter_category') || val('filter_model'));
            $('.pf-clear').toggle(on).find('.pf-found').text(table.rows({search: 'applied'}).count());
        }
        function apply() { table.draw(); remember(); }
        table.on('draw', found);
        $(document).on('change', '#filter_category', function () { $('#filter_sub_category').val(''); fillSub(); fillModel(); apply(); });
        $(document).on('change', '#filter_sub_category', function () { fillModel(); apply(); });
        $(document).on('change', '#filter_model', apply);
        $(document).on('click', '.pf-clear', function () { $('#filter_category, #filter_sub_category, #filter_model').val(''); fillSub(); fillModel(); apply(); });
        if (val('filter_category') || val('filter_model')) table.draw(); else found();
    })();
    // The first 50 products came with the page; the rest are added in the background.
    if (window.TableProgressiveLoad) window.TableProgressiveLoad('product-list', 'Loading products');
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
    // Status on the shared Product List (Partner Shop companies): a small menu under the badge.
    // Active or Hide is one choice; Hot Sale, New Arrival, Offered, Best Selling and Coming Soon can be ticked
    // together (each click adds or removes that tag; the menu stays open).
    const shareStatuses = {active: ['Active', 'badge-success'], hide: ['Hide', 'badge-secondary'], hot: ['Hot Sale', 'badge-danger'], offer: ['Offered', 'badge-warning'], best: ['Best Selling', 'bg-purple text-white'], new: ['New Arrival', 'badge-primary'], soon: ['Coming Soon', 'badge-info']};
    const shareTagOrder = ['hot', 'offer', 'best', 'new', 'soon'];
    const shareTags = status => String(status || '').split(',').filter(tag => shareTagOrder.indexOf(tag) >= 0);
    function renderShareButton(button, status) {
        const tags = shareTags(status);
        const keys = tags.length ? tags : [status === 'hide' ? 'hide' : 'active'];
        button.dataset.status = tags.length ? tags.join(',') : keys[0];
        button.className = 'border-0 bg-transparent p-0 product-share-toggle';
        button.innerHTML = '';
        keys.forEach(function (key) { $('<span class="badge mr-1 mb-1"></span>').addClass(shareStatuses[key][1]).text(shareStatuses[key][0]).appendTo(button); });
        $(button).append('<i class="fas fa-caret-down text-muted"></i>');
    }
    $('.product-share-toggle').each(function () { renderShareButton(this, this.dataset.status); });
    const shareMenu = $('<div class="dropdown-menu shadow" style="position:absolute;display:none;z-index:2000;min-width:0"></div>').appendTo('body');
    Object.keys(shareStatuses).forEach(function (key) {
        const item = $('<button type="button" class="dropdown-item py-1 d-flex align-items-center"></button>').attr('data-status', key);
        if (shareTagOrder.indexOf(key) >= 0) item.append('<i class="far fa-square mr-2 share-tick"></i>');
        item.append($('<span class="badge"></span>').addClass(shareStatuses[key][1]).text(shareStatuses[key][0])).appendTo(shareMenu);
        if (key === 'hide') shareMenu.append('<div class="dropdown-divider my-1"></div>');
    });
    let shareTarget = null;
    function markShareMenu() {
        const status = shareTarget ? shareTarget.dataset.status : '';
        const tags = shareTags(status);
        shareMenu.find('.dropdown-item').each(function () {
            const key = this.dataset.status, isTag = shareTagOrder.indexOf(key) >= 0, on = isTag ? tags.indexOf(key) >= 0 : (!tags.length && key === status);
            $(this).toggleClass('active', on && !isTag).find('.share-tick').attr('class', (on ? 'fas fa-check-square text-primary' : 'far fa-square') + ' mr-2 share-tick');
        });
    }
    $(document).on('click', '.product-share-toggle', function (event) {
        event.stopPropagation();
        if (shareTarget === this && shareMenu.is(':visible')) { shareMenu.hide(); shareTarget = null; return; }
        shareTarget = this;
        const offset = $(this).offset();
        markShareMenu();
        shareMenu.css({top: offset.top + $(this).outerHeight() + 4, left: Math.max(8, Math.min(offset.left, $(window).width() - 300))}).show();
    });
    $(document).on('click', function () { shareMenu.hide(); shareTarget = null; });
    shareMenu.on('click', '.dropdown-item', async function (event) {
        event.stopPropagation();
        const button = shareTarget, key = this.dataset.status;
        if (!button) return;
        let status = key;
        if (shareTagOrder.indexOf(key) >= 0) {
            // A tag: ticked on or off, keeping the other tags; the last one off makes it Active again.
            const tags = shareTags(button.dataset.status);
            const next = tags.indexOf(key) >= 0 ? tags.filter(tag => tag !== key) : tags.concat([key]);
            status = next.length ? shareTagOrder.filter(tag => next.indexOf(tag) >= 0).join(',') : 'active';
        } else {
            shareMenu.hide(); shareTarget = null;
        }
        if (status === button.dataset.status) return;
        button.disabled = true;
        try {
            const response = await fetch('index.php', {method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json'}, body: new URLSearchParams({action: 'share_toggle', id: button.dataset.productId, status: status, csrf: $('#product-list').attr('data-csrf'), stock_csrf: $('#product-list').attr('data-stock-csrf')})});
            let data;
            try { data = await response.json(); } catch (_) { throw new Error('Unexpected server response. Reload this page and try again.'); }
            if (!response.ok || !data.success) throw new Error(data.message || 'Status could not be changed.');
            renderShareButton(button, data.status);
            if (shareTarget === button) markShareMenu();
            const names = shareTags(data.status).map(tag => shareStatuses[tag][0]);
            $('#product-message').attr('class', 'alert alert-success').text(data.status === 'hide' ? 'Product hidden from the shared Product List.' : (names.length ? 'Product marked ' + names.join(' + ') + ' on the shared Product List.' : 'Product shown on the shared Product List.'));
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

