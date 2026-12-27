<?php

// Public product list of a company (Products → Share List): photo, name, code and stock status,
// for customers, without a login. The secret key in the link (?t=) is the only access; a New
// Link from the Products page stops the old one. No session is started and nothing is written.
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/app_config.php';
require_once __DIR__ . '/../includes/date_helper.php';
require_once __DIR__ . '/../includes/product_share_helper.php';
require_once __DIR__ . '/../includes/print_promo_helper.php';

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

// Each link has its own choice of the Price column.
$share_link = product_share_resolve($conn, (string)($_GET['t'] ?? ''));

// /l/CODE is also the short link of an invoice sent on WhatsApp (Invoice List): a code that is
// not a product list opens that invoice.
if (!$share_link && preg_match('/\A[A-Za-z0-9]{8}\z/', (string)($_GET['t'] ?? ''))) {
    require_once __DIR__ . '/../includes/invoice_share_helper.php';
    if (invoice_share_find_code($conn, (string)$_GET['t'])) {
        $_GET = ['c' => (string)$_GET['t']];
        require __DIR__ . '/../share_invoice.php';
        exit;
    }
}
$user_id = (int)($share_link['user_id'] ?? 0);
$show_price = !empty($share_link['show_price']);
$company = $user_id > 0
    ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT name, phone, address, avatar, status FROM users WHERE id={$user_id} AND role='admin' LIMIT 1"))
    : null;
if (!$company || ($company['status'] ?? 'active') !== 'active') {
    http_response_code(404);
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>Link not found</title></head>'
        . '<body style="font-family:Arial,sans-serif;background:#eef1f5;color:#1f2933;text-align:center;padding:60px 16px">'
        . '<h2>This product list link is not valid any more.</h2><p>Please ask the shop for a new link.</p>'
        . '<p style="margin-top:40px;font-size:12px;color:#6b7280">Powered by You2 Technologies &middot; www.you2technologies.com</p></body></html>';
    exit;
}

$root = dirname(__DIR__);
$file_url = function ($folder, $file) use ($root) {
    $file = basename(trim((string)$file));
    return $file !== '' && is_file($root . '/uploads/' . $folder . '/' . $file) ? app_path('uploads/' . $folder . '/' . rawurlencode($file)) : '';
};
// The company's own picture (profile photo), else the You2 Biz logo; also used for products
// without a photo, as in the app.
$company_logo = (string)$company['avatar'] !== 'default-avatar.png' ? $file_url('avatars', $company['avatar']) : '';
$fallback_photo = $company_logo !== '' ? $company_logo : app_path('assets/you2biz-logo.png');
$products = product_share_rows($conn, $user_id);
// Category tabs: the categories of the listed products, A to Z.
$categories = array_values(array_unique(array_filter(array_map(fn($p) => trim((string)($p['category_name'] ?? '')), $products), 'strlen')));
natcasesort($categories);
// Products in each category (shown on its tab).
$category_counts = array_count_values(array_filter(array_map(fn($p) => trim((string)($p['category_name'] ?? '')), $products), 'strlen'));
// Same header as the company's invoices (Printing Option): its own banner instead of the name
// while "Company Profile on Invoice Header" is Inactive. The print helpers read the company from
// $_SESSION; no session is started here, so this array lives only for this request.
$_SESSION = ['user_id' => $user_id, 'login_user_id' => $user_id, 'user_role' => 'admin'];
if (!function_exists('is_super_admin_user')) {
    function is_super_admin_user() { return false; }
}
if (!function_exists('is_admin_user')) {
    function is_admin_user() { return true; }
}
if (!function_exists('is_manager_user')) {
    function is_manager_user() { return false; }
}
require_once __DIR__ . '/../includes/printing_helper.php';
$header_image = should_print_company_profile($conn) ? '' : print_invoice_header_url($conn);
$y2_site = 'https://www.you2technologies.com';
$y2_ad = '<div class="y2-ad">'
    . '<div class="y2-head"><div class="y2-name"><span class="logo"><img src="' . htmlspecialchars(app_path('assets/you2biz-logo.png')) . '" alt="You2 Biz"></span><span class="brand">You2 Biz</span></div><small class="tag">Business software for every shop</small></div>'
    // Phone and globe icons drawn inline (this public page loads no icon font).
    . '<a class="contact call" href="tel:+8801977592783"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.4 1.8.7 2.7a2 2 0 0 1-.5 2.1L8 9.8a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.7.7a2 2 0 0 1 1.7 2z"/></svg><span>+8801977592783</span></a>'
    . '<a class="contact site" href="' . $y2_site . '" target="_blank" rel="noopener"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M2 12h20"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg><span>www.you2technologies.com</span></a>'
    . '</div>';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Product List - <?= htmlspecialchars($company['name']); ?></title>
<style>
/* Dark header bars print exactly as on screen (browsers drop background colours otherwise). */
*{-webkit-print-color-adjust:exact;print-color-adjust:exact}
body{font-family:Arial,Helvetica,sans-serif;color:#1f2933;background:#eef1f5;margin:0;font-size:13px}
/* Toolbar: a white card above the paper that stays at the top while the list scrolls.
   Row 1: search (with its icon), how many products are shown, Print. Row 2: the categories. */
.toolbar{width:210mm;box-sizing:border-box;margin:12px auto 0;background:#fff;border:1px solid #e3e7ec;border-radius:12px;padding:12px 14px;box-shadow:0 4px 18px rgba(15,23,42,.06);position:sticky;top:8px;z-index:20}
.tb-row{display:flex;align-items:center;gap:12px}
.tb-search{position:relative;flex:1 1 auto;min-width:0}
.tb-search svg{position:absolute;left:12px;top:50%;width:17px;height:17px;transform:translateY(-50%);fill:none;stroke:#9aa3af;stroke-width:2;stroke-linecap:round;pointer-events:none}
.tb-search input{width:100%;box-sizing:border-box;height:42px;border:1px solid #d5dbe2;border-radius:10px;padding:0 14px 0 38px;font-size:14px;color:#111827;background:#f8fafc;outline:none;transition:border-color .15s,box-shadow .15s,background .15s}
.tb-search input:focus{border-color:#2563eb;background:#fff;box-shadow:0 0 0 3px rgba(37,99,235,.15)}
.tb-count{flex:0 0 auto;font-size:13px;color:#6b7280;white-space:nowrap}
.tb-count strong{color:#111827}
.toolbar .print-button{flex:0 0 auto;display:inline-flex;align-items:center;gap:7px;height:42px;padding:0 18px;border:0;border-radius:10px;background:#111827;color:#fff;font-size:14px;font-weight:600;cursor:pointer;transition:background .15s}
.toolbar .print-button:hover{background:#2563eb}
.toolbar .print-button svg{width:17px;height:17px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
.tb-cats{margin-top:12px;padding-top:12px;border-top:1px solid #eef1f4}
/* Category tabs: one at a time, or All; the number is how many products it has. Two rows at
   first, the rest with "More categories". */
.cat-tabs{display:flex;flex-wrap:wrap;gap:7px;max-height:66px;overflow:hidden;transition:max-height .25s ease}
/* Opened: at most half the screen, scrolling inside (the toolbar stays on top while scrolling, so it
   must never be taller than the screen). */
.cat-tabs.expanded{max-height:50vh;overflow-y:auto}
/* Each tab has its own colour (--c): a light tint, filled when chosen. */
.cat-tabs button{--c:#111827;display:inline-flex;align-items:center;gap:6px;height:29px;padding:0 11px;background:#f3f5f8;background:color-mix(in srgb,var(--c) 9%,#fff);color:var(--c);border:1px solid color-mix(in srgb,var(--c) 35%,#fff);border-radius:999px;font-size:12.5px;font-weight:600;line-height:1;cursor:pointer;white-space:nowrap;transition:background .15s,border-color .15s,color .15s}
.cat-tabs button span{min-width:18px;padding:2px 6px;border-radius:999px;background:#fff;color:var(--c);font-size:11px;font-weight:600;text-align:center;box-sizing:border-box}
.cat-tabs button:hover{background:color-mix(in srgb,var(--c) 18%,#fff);border-color:var(--c)}
.cat-tabs button.active{background:var(--c);border-color:var(--c);color:#fff}
.cat-tabs button.active span{background:rgba(255,255,255,.18);color:#fff}
.cat-more{margin-top:8px;padding:0;border:0;background:none;color:#2563eb;font-size:12.5px;font-weight:600;cursor:pointer}
.cat-more:hover{text-decoration:underline}
.no-match td{text-align:center;color:#6b7280;padding:22px 6px}
.page{width:210mm;min-height:297mm;margin:10px auto 20px;background:#fff;box-sizing:border-box;padding:16mm 14mm;box-shadow:0 2px 12px rgba(0,0,0,.08)}
.head{display:flex;justify-content:space-between;align-items:flex-start;border-bottom:2px solid #111827;padding-bottom:18px;gap:24px}
.header-image{flex:1 1 auto;min-width:0;display:flex;align-items:center;height:30mm}
.header-image img{max-width:100%;max-height:100%;object-fit:contain;object-position:left center;display:block}
.company{display:flex;gap:10px;align-items:center}
.company img{max-height:52px;max-width:90px;object-fit:contain}
.company h1{margin:0;font-size:22px}
.muted{color:#6b7280}
.title{text-align:right;margin-left:auto;flex:0 0 auto}
.title h2{margin:0 0 8px;font-size:24px;color:#111827;text-transform:uppercase}
table{width:100%;border-collapse:collapse;margin-top:14px}
th{background:#111827;color:#fff;font-size:11px;text-transform:uppercase;letter-spacing:.3px;padding:8px 6px;text-align:left}
td{border-bottom:1px solid #e5e7eb;padding:7px 6px;vertical-align:middle}
td.photo{width:58px}
td.photo img{width:50px;height:50px;object-fit:cover;border-radius:4px;border:1px solid #e5e7eb;display:block}
.num{text-align:right;white-space:nowrap}
td.cat{color:#4b5563;font-size:12px}
.variants{display:block;font-size:11px;color:#6b7280;margin-top:2px;white-space:normal}
.out{color:#b91c1c;font-weight:bold}
.avail{color:#15803d;font-weight:bold}
/* New Arrival / Hot Sale mark beside the name (these products lead the list). */
.tag{display:inline-block;margin-left:6px;padding:1px 6px;border-radius:3px;font-size:9.5px;font-weight:bold;letter-spacing:.4px;color:#fff;vertical-align:1px;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.tag-new{background:#2563eb}.tag-hot{background:#dc2626}.tag-offer{background:#d97706}.tag-soon{background:#0891b2}
.soon{color:#0891b2;font-weight:bold}
/* Rows take a light shade of their status colour (kept in print): Offered orange, New Arrival
   blue, Hot Sale red, Coming Soon cyan. */
tr.row-offer td,tr.row-new td,tr.row-hot td,tr.row-soon td{-webkit-print-color-adjust:exact;print-color-adjust:exact}
tr.row-offer td{background:#ffedd5}tr.row-new td{background:#dbeafe}tr.row-hot td{background:#fee2e2}tr.row-soon td{background:#cffafe}
.empty{text-align:center;color:#6b7280;padding:24px 6px}
.powered{margin-top:18px;text-align:center;font-size:10px;color:#6b7280}
/* You2 Biz card left of the paper (screen only), below it on narrower screens. */
.y2-ad{box-sizing:border-box;background:#fff;color:#111827;border:1px solid #d7dde5;border-radius:6px;padding:16px;text-align:center;-webkit-font-smoothing:antialiased}
.y2-ad .y2-head{padding-bottom:10px;border-bottom:1px solid #e5e7eb}
.y2-ad .y2-name{display:flex;align-items:center;justify-content:center;gap:8px}
.y2-ad .logo img{width:100%;height:100%;object-fit:contain;display:block}
.y2-ad .logo{flex:0 0 36px;width:36px;height:36px;display:flex;align-items:center;justify-content:center}
.y2-ad .brand{font-size:17px;font-weight:700;line-height:1.2;color:#111827}
.y2-ad .tag{display:block;font-size:12px;font-weight:400;color:#374151;margin-top:4px}
.y2-ad .contact{display:flex;align-items:center;justify-content:center;gap:8px;margin-top:10px;font-size:14px;line-height:1.3;color:#111827;text-decoration:none}
.y2-ad .contact + .contact{margin-top:6px}
.y2-ad .contact svg{flex:0 0 16px;width:16px;height:16px;fill:none;stroke:#374151;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
.y2-ad .call{font-weight:700;letter-spacing:.2px}
.y2-ad .site{font-size:13px;font-weight:600;color:#1d4ed8}
.y2-ad .site svg{stroke:#1d4ed8}
.y2-ad .contact:hover span{text-decoration:underline}
.y2-side{position:fixed;top:50%;transform:translateY(-50%);width:236px;left:calc((100vw - 210mm) / 4 - 118px)}
.y2-bottom{display:none;width:210mm;max-width:calc(100% - 20px);margin:0 auto 20px}
.y2-bottom .y2-ad{max-width:420px;margin:0 auto}
@media (max-width:1340px){.y2-side{display:none}.y2-bottom{display:block}}
/* Phone / small screen: the categories in one line, swiped sideways (no "More categories"). */
@media (max-width:820px){.cat-tabs,.cat-tabs.expanded{flex-wrap:nowrap;max-height:none;overflow-x:auto;overflow-y:hidden;-webkit-overflow-scrolling:touch;scrollbar-width:none;padding-bottom:2px}.cat-tabs::-webkit-scrollbar{display:none}.cat-tabs button{flex:0 0 auto}.cat-more{display:none!important}}
@media (max-width:820px){.tb-row{flex-wrap:wrap}.tb-search{flex-basis:100%}.tb-count{flex:1 1 auto}.toolbar,.page{width:auto;margin-left:10px;margin-right:10px}.page{padding:14px;min-height:0}}
@media (max-width:600px){.head{flex-direction:column;gap:10px}.header-image{height:auto !important;width:100%}.header-image img{width:100%;height:auto;max-height:90px}.title{text-align:left;margin-left:0}.title h2{font-size:18px}.company h1{font-size:18px}td,th{padding:6px 4px}td.photo img{width:42px;height:42px}}
@media print{body{background:#fff}.toolbar,.y2-side,.y2-bottom{display:none!important}.page{box-shadow:none;margin:0;width:auto;min-height:auto;padding:0}@page{size:A4;margin:12mm}}
</style>
</head>
<body>
<div class="toolbar">
    <div class="tb-row">
        <div class="tb-search">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
            <input type="search" id="product-search" placeholder="Search by product name, code or variant" aria-label="Search product" autocomplete="off">
        </div>
        <span class="tb-count" id="product-count"><strong><?= count($products); ?></strong> products</span>
        <button type="button" class="print-button" onclick="window.print()"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9V3h12v6"/><rect x="3" y="9" width="18" height="8" rx="2"/><path d="M6 14h12v7H6z"/></svg>Print</button>
    </div>
    <?php if ($categories) { ?>
    <div class="tb-cats">
        <div class="cat-tabs" id="category-tabs" role="tablist" aria-label="Category">
            <button type="button" class="active" data-category="">All <span><?= count($products); ?></span></button>
            <?php $tab_colors = ['#2563eb', '#16a34a', '#db2777', '#ea580c', '#7c3aed', '#0891b2', '#ca8a04', '#dc2626', '#0d9488', '#9333ea']; ?>
            <?php foreach (array_values($categories) as $tab_index => $category) { ?><button type="button" data-category="<?= htmlspecialchars($category); ?>" style="--c:<?= $tab_colors[$tab_index % count($tab_colors)]; ?>"><?= htmlspecialchars($category); ?> <span><?= (int)($category_counts[$category] ?? 0); ?></span></button><?php } ?>
        </div>
        <button type="button" class="cat-more" id="cat-more" hidden>More categories &#9662;</button>
    </div>
    <?php } ?>
</div>
<main class="page">
    <section class="head">
        <?php if ($header_image === '') { ?>
        <div class="company">
            <?php if ($company_logo !== '') { ?><img src="<?= htmlspecialchars($company_logo); ?>" alt=""><?php } ?>
            <div>
                <h1><?= htmlspecialchars($company['name']); ?></h1>
                <?php if (trim((string)$company['address']) !== '' && $company['address'] !== 'None') { ?><div class="muted"><?= htmlspecialchars($company['address']); ?></div><?php } ?>
                <?php if (trim((string)$company['phone']) !== '' && $company['phone'] !== 'None') { ?><div class="muted">Phone: <?= htmlspecialchars($company['phone']); ?></div><?php } ?>
            </div>
        </div>
        <?php } else { ?>
        <div class="header-image"><img src="<?= htmlspecialchars($header_image); ?>" alt=""></div>
        <?= print_invoice_header_fit_script('.header-image', '.head', '.title'); ?>
        <?php } ?>
        <div class="title">
            <h2>PRODUCT LIST</h2>
            <div class="muted">Updated: <?= htmlspecialchars(app_date(date('Y-m-d'))); ?> <?= date('h:i A'); ?></div>
            <div class="muted"><?= count($products); ?> products</div>
        </div>
    </section>

    <table>
        <?php // Price column only when the link was made with Show Price. ?>
        <colgroup><col style="width:62px"><col><col style="width:17%"><?php if ($show_price) { ?><col style="width:15%"><?php } ?><col style="width:16%"></colgroup>
        <thead>
            <tr>
                <th>Photo</th>
                <th>Product Name</th>
                <th>Category</th>
                <?php if ($show_price) { ?><th class="num">Price</th><?php } ?>
                <th class="num">Stock</th>
            </tr>
        </thead>
        <tbody id="product-rows">
            <?php if (!$products) { ?><tr><td colspan="<?= $show_price ? 5 : 4; ?>" class="empty">No products yet.</td></tr><?php } ?>
            <?php foreach ($products as $product) {
                $photo = $file_url('products', $product['photo_path']);
                $search = strtolower($product['product_name'] . ' ' . implode(' ', array_keys($product['variants'])));
            ?>
                <?php $row_tags = product_share_tags($product['share_tag'] ?? ''); // several tags at once ?>
                <tr<?= $row_tags ? ' class="row-' . $row_tags[0] . '"' : ''; ?> data-search="<?= htmlspecialchars($search); ?>" data-category="<?= htmlspecialchars(trim((string)($product['category_name'] ?? ''))); ?>">
                    <td class="photo"><img src="<?= htmlspecialchars($photo !== '' ? $photo : $fallback_photo); ?>" alt="" loading="lazy"></td>
                    <td>
                        <?= htmlspecialchars($product['product_name']); ?>
                        <?php foreach ($row_tags as $row_tag) { ?><span class="tag tag-<?= $row_tag; ?>"><?= ['offer' => 'OFFER', 'new' => 'NEW ARRIVAL', 'hot' => 'HOT SALE', 'soon' => 'COMING SOON'][$row_tag]; ?></span><?php } ?>
                        <?php if ($product['variants']) { ?><span class="variants"><?= htmlspecialchars(implode(' · ', array_map(fn($name, $count) => $name . ': ' . ((float)$count > 0 ? 'Available' : 'Stock out'), array_keys($product['variants']), $product['variants']))); ?></span><?php } ?>
                    </td>
                    <td class="cat"><?= htmlspecialchars(trim((string)($product['category_name'] ?? '')) !== '' ? (string)$product['category_name'] : '-'); ?></td>
                    <?php // Stock out or Coming Soon: the price shows N/A. ?>
                    <?php $coming_soon = in_array('soon', $row_tags, true); ?>
                    <?php if ($show_price) { ?><td class="num"><?= $coming_soon || ($product['tracks_stock'] && (float)$product['stock'] <= 0) ? 'N/A' : ((float)$product['sale_price'] > 0 ? 'BDT ' . number_format((float)$product['sale_price'], 2) : '-'); ?></td><?php } ?>
                    <td class="num">
                        <?php if ($coming_soon) { ?><span class="soon">Coming Soon</span>
                        <?php } elseif ($product['tracks_stock'] && (float)$product['stock'] <= 0) { ?><span class="out">Stock out</span>
                        <?php } else { ?><span class="avail">Available</span><?php } ?>
                    </td>
                </tr>
            <?php } ?>
        </tbody>
    </table>
    <div class="powered">Powered by You2 Technologies</div>
</main>
<aside class="y2-side"><?= $y2_ad; ?></aside>
<div class="y2-bottom"><?= $y2_ad; ?></div>
<script src="<?= htmlspecialchars(app_path('assets/js/a4_pages.js')); ?>"></script>
<script>
// Search (name, code or variant) and the category tab together pick the rows shown.
var productCategory = '';
var productTotal = document.querySelectorAll('#product-rows tr[data-search]').length;
function filterProducts() {
    var text = document.getElementById('product-search').value.trim().toLowerCase(), shown = 0;
    document.querySelectorAll('#product-rows tr[data-search]').forEach(function (row) {
        var show = (!text || row.getAttribute('data-search').indexOf(text) !== -1)
            && (!productCategory || row.getAttribute('data-category') === productCategory);
        row.style.display = show ? '' : 'none';
        if (show) shown++;
    });
    // How many are shown, and a line when nothing matches.
    var count = document.getElementById('product-count');
    if (count) count.innerHTML = shown === productTotal ? '<strong>' + productTotal + '</strong> products' : '<strong>' + shown + '</strong> of ' + productTotal + ' products';
    var none = document.getElementById('no-match');
    if (!shown && productTotal) {
        if (!none) {
            none = document.createElement('tr');
            none.id = 'no-match';
            none.className = 'no-match';
            none.innerHTML = '<td colspan="' + document.querySelectorAll('table thead th').length + '">No product matches your search.</td>';
            document.getElementById('product-rows').appendChild(none);
        }
    } else if (none) {
        none.remove();
    }
    A4Pages.refresh();
}
// Categories: two rows at first; "More categories" shows them all.
(function () {
    var tabs = document.getElementById('category-tabs'), more = document.getElementById('cat-more');
    if (!tabs || !more) return;
    if (tabs.scrollHeight > tabs.clientHeight + 4) more.hidden = false;
    more.addEventListener('click', function () {
        var open = tabs.classList.toggle('expanded');
        more.innerHTML = open ? 'Fewer categories &#9652;' : 'More categories &#9662;';
    });
})();
document.getElementById('product-search').addEventListener('input', filterProducts);
document.querySelectorAll('#category-tabs button').forEach(function (tab) {
    tab.addEventListener('click', function () {
        document.querySelectorAll('#category-tabs button').forEach(function (other) { other.classList.toggle('active', other === tab); });
        productCategory = tab.getAttribute('data-category');
        // Phone: the chosen category slides into view in its line.
        if (tab.scrollIntoView) tab.scrollIntoView({block: 'nearest', inline: 'nearest'});
        // A category is chosen: the search starts again (the box is cleared).
        document.getElementById('product-search').value = '';
        filterProducts();
    });
});
A4Pages.init({page: 'main.page', table: 'table'});
</script>
</body>
</html>
