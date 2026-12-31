<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/partner_shop_helper.php';
require_once '../includes/customer_due_allocation_helper.php'; // invoice delete rules for the Del buttons
require_once '../includes/product_purchase_details_helper.php'; // Model (Purchase Details) on Bring Product

// One Partner Shop: what was brought from it and given to it, cash both ways, and the balance.
$user_id = (int)$_SESSION['user_id'];
if (!partner_shop_enabled($conn, $user_id)) {
    header('Location: invoice_list.php');
    exit;
}
ensure_partner_shop_schema($conn, $user_id);
$branch_id = selected_branch_id($conn, true);
$partner = partner_shop_get($conn, $user_id, (int)($_GET['id'] ?? 0));
if (!$partner) {
    header('Location: partner_shops.php');
    exit;
}
$partner_id = (int)$partner['id'];
$same_branch = (int)$partner['branch_id'] === 0 || (int)$partner['branch_id'] === $branch_id;
$can_pay = manager_can_modify() && $same_branch;
$message = '';
$message_type = 'danger';
// Share Link (beside Print) → New Link: a new secret key; the old public link stops opening.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'share_renew') {
    if (manager_can_modify() && partner_shop_share_token($conn, $user_id, $partner_id, true) !== '') {
        $_SESSION['partner_success'] = 'New ledger link made for ' . $partner['name'] . '. The old link no longer opens.';
        $_SESSION['partner_share_open'] = 1;
    }
    header('Location: partner_ledger.php?id=' . $partner_id);
    exit;
}
// Share Link window -> "Show totals on the link" switch (saved at once).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'share_totals') {
    header('Content-Type: application/json');
    $ok = manager_can_modify()
        && hash_equals(stock_csrf_token(), (string)($_POST['stock_csrf'] ?? ''))
        && partner_shop_share_set_hide_totals($conn, $user_id, $partner_id, ($_POST['show'] ?? '1') !== '1');
    echo json_encode(['success' => (bool)$ok, 'message' => $ok ? '' : 'Could not save. Reload the page and try again.']);
    exit;
}
$share_hide_totals = partner_shop_share_hides_totals($conn, $user_id, $partner_id);
$share_open = !empty($_SESSION['partner_share_open']);
unset($_SESSION['partner_share_open']);
$share_url = partner_shop_share_short_url($conn, $user_id, $partner_id);
// Back from a delete page opened on this ledger.
if (isset($_GET['deleted'])) {
    $message = 'Deleted.';
    $message_type = 'success';
} elseif (trim((string)($_GET['error'] ?? '')) !== '') {
    $message = trim((string)$_GET['error']);
}
// Back from Receive from Partner: the receipt, or why it was not saved.
$received_no = trim((string)($_GET['received'] ?? ''));
$receive_error = trim((string)($_GET['receive_error'] ?? ''));
// Back from Give Product: the invoice that was made, with its print link.
$given_invoice = null;
if ((int)($_GET['given'] ?? 0) > 0) {
    $given_stmt = mysqli_prepare($conn, 'SELECT id, invoice_no, total_amount FROM invoices WHERE id=? AND user_id=? AND customer_id=? LIMIT 1');
    $given_id = (int)$_GET['given'];
    $given_customer = (int)$partner['customer_id'];
    mysqli_stmt_bind_param($given_stmt, 'iii', $given_id, $user_id, $given_customer);
    mysqli_stmt_execute($given_stmt);
    $given_invoice = mysqli_fetch_assoc(mysqli_stmt_get_result($given_stmt)) ?: null;
}
if (!empty($_SESSION['partner_success'])) {
    $message = $_SESSION['partner_success'];
    $message_type = 'success';
    unset($_SESSION['partner_success']);
}

$bring_failed = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bring') {
    // Bring Product (Stock In): a due purchase from this partner and a stock batch in this
    // branch at the agreed cost (as the store button on Create Invoice does).
    if (!$can_pay) {
        $message = 'Bring products from this partner in its own branch.';
    } else {
        mysqli_begin_transaction($conn);
        try {
            // Several products at once (the list under the form), or the one product in the fields.
            $bring_items = is_array($_POST['items'] ?? null) ? array_values($_POST['items']) : [];
            if (!$bring_items) {
                $bring_items[] = ['product_id' => $_POST['product_id'] ?? 0, 'variant_name' => $_POST['variant_name'] ?? '', 'qty' => $_POST['qty'] ?? '', 'unit_cost' => $_POST['unit_cost'] ?? 0, 'serials' => $_POST['serials'] ?? ''];
            }
            // Multi Branch: the admin may send the stock to another branch (the purchase stays here).
            $stock_branch_id = 0;
            if (is_admin_user() && company_multi_branch_enabled($conn, $user_id) && (int)($_POST['stock_branch_id'] ?? 0) > 0) {
                $stock_branch_id = (int)$_POST['stock_branch_id'];
                $stock_branch_ok = mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM branches WHERE id={$stock_branch_id} AND user_id=" . (int)$user_id . " AND status='active' LIMIT 1"));
                if (!$stock_branch_ok) throw new RuntimeException('Select an active branch for the stock.');
            }
            [, $purchase_no] = partner_shop_bring_items($conn, $user_id, $branch_id, $partner, $bring_items, $_POST['note'] ?? '', $stock_branch_id);
            mysqli_commit($conn);
            $_SESSION['partner_success'] = 'Brought into stock (' . $purchase_no . '). You owe them for it until it is paid.';
            header('Location: partner_ledger.php?id=' . $partner_id);
            exit;
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            $message = $e->getMessage();
            $bring_failed = true;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'pay') {
    if (!$can_pay) {
        $message = 'Pay this partner from its own branch.';
    } else {
        mysqli_begin_transaction($conn);
        try {
            $payment_ids = [];
            $txn_no = partner_shop_pay($conn, $user_id, $branch_id, $partner, $_POST['amount'] ?? 0, (int)($_POST['wallet_id'] ?? 0), $_POST['note'] ?? '', $payment_ids);
            // A discount the partner gave on this payment: off what you owe, no cash (same payment no).
            $pay_discount = round(max(0, (float)($_POST['discount'] ?? 0)), 2);
            if ($pay_discount > 0) {
                partner_shop_discount_add($conn, $user_id, $branch_id, $partner, 'received', $pay_discount, $txn_no, $_POST['note'] ?? '');
            }
            mysqli_commit($conn);
            if (!empty($_POST['print_voucher']) && $payment_ids) {
                // Save & Print: one voucher for the whole payment (it may cover several purchases).
                header('Location: ' . app_path('suppliers/print_payment_voucher.php') . '?id=' . $payment_ids[0] . '&lines=' . implode(',', $payment_ids));
                exit;
            }
            $_SESSION['partner_success'] = 'Payment saved (' . $txn_no . ')' . ($pay_discount > 0 ? ' with a discount of BDT ' . number_format($pay_discount, 2) : '') . '.';
            header('Location: partner_ledger.php?id=' . $partner_id);
            exit;
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            $message = $e->getMessage();
        }
    }
}

// Settle: what you owe and what they owe, cleared against each other (no wallet money moves).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['settle', 'settle_undo', 'discount_undo', 'receipt_delete', 'opening_edit', 'opening_delete', 'payline_edit', 'payline_delete'], true)) {
    if (!$can_pay) {
        $message = 'Change this partner\'s records from its own branch.';
    } else {
        mysqli_begin_transaction($conn);
        try {
            if ($_POST['action'] === 'receipt_delete') {
                // The whole receipt goes: its dues come back and the wallet goes down.
                $receipt = trim((string)($_POST['receipt_no'] ?? ''));
                // Its discount goes with it.
                partner_shop_discount_undo_by_ref($conn, $user_id, $partner, $receipt, 'given');
                $deleted = partner_shop_receipt_delete($conn, $user_id, $partner, $receipt);
                $_SESSION['partner_success'] = 'Receipt ' . $receipt . ' (BDT ' . number_format($deleted['amount'], 2) . ') deleted: the due is back and the wallet went down.';
            } elseif ($_POST['action'] === 'payline_delete' || $_POST['action'] === 'payline_edit') {
                // A payment taken with an invoice: not received (Del) or a different amount (Edit).
                $changed = partner_shop_payline_change($conn, $user_id, $partner, (int)($_POST['payment_id'] ?? 0), $_POST['action'] === 'payline_edit' ? ($_POST['amount'] ?? 0) : 0);
                $_SESSION['partner_success'] = $_POST['action'] === 'payline_delete'
                    ? 'Payment deleted: the due is back and the wallet of ' . $changed['invoice_no'] . ' went down.'
                    : 'Payment changed to BDT ' . number_format($changed['amount'], 2) . ': the due and the wallet of ' . $changed['invoice_no'] . ' changed with it.';
            } elseif ($_POST['action'] === 'opening_edit') {
                partner_shop_opening_due_change($conn, $user_id, $partner, (int)($_POST['opening_id'] ?? 0), $_POST['amount'] ?? 0);
                $_SESSION['partner_success'] = 'Opening due changed to BDT ' . number_format(round((float)($_POST['amount'] ?? 0), 2), 2) . '.';
            } elseif ($_POST['action'] === 'opening_delete') {
                partner_shop_opening_due_change($conn, $user_id, $partner, (int)($_POST['opening_id'] ?? 0));
                $_SESSION['partner_success'] = 'Opening due deleted.';
            } elseif ($_POST['action'] === 'discount_undo') {
                $undone = partner_shop_discount_undo($conn, $user_id, $partner, (int)($_POST['discount_id'] ?? 0));
                $_SESSION['partner_success'] = 'Discount ' . $undone['discount_no'] . ' undone: BDT ' . number_format((float)$undone['amount'], 2) . ' is due again.';
            } elseif ($_POST['action'] === 'settle') {
                $settle_no = partner_shop_settle($conn, $user_id, $branch_id, $partner, $_POST['amount'] ?? 0, $_POST['note'] ?? '');
                $_SESSION['partner_success'] = 'Settled (' . $settle_no . '): both dues went down by BDT ' . number_format(round((float)($_POST['amount'] ?? 0), 2), 2) . '. No wallet money moved.';
            } else {
                $settle_no = partner_shop_settle_undo($conn, $user_id, $partner, (int)($_POST['settlement_id'] ?? 0));
                $_SESSION['partner_success'] = 'Settlement ' . $settle_no . ' undone: both dues are back as they were.';
            }
            mysqli_commit($conn);
            header('Location: partner_ledger.php?id=' . $partner_id);
            exit;
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            $message = $e->getMessage();
        }
    }
}

$balance = partner_shop_balances($conn, $user_id, $partner);
$settle_limit = partner_shop_settle_limit($conn, $user_id, $partner);
$rows = partner_shop_ledger_rows($conn, $user_id, $partner);
$profit_rows = partner_shop_profit_rows($conn, $user_id, $partner);
$profit_total = array_sum(array_column($profit_rows, 'profit'));
// Products that can be brought: active stock products, with variants and the serial switch.
$bring_products = [];
$bring_categories = [];
if ($can_pay) {
    // "+ New product": the stock categories, with their variants.
    $category_result = mysqli_query($conn, "SELECT id, category_name FROM product_categories WHERE user_id={$user_id} AND status='active' AND category_type='stock_product' ORDER BY category_name");
    while ($category_result && ($category_row = mysqli_fetch_assoc($category_result))) {
        $bring_categories[] = ['id' => (int)$category_row['id'], 'name' => $category_row['category_name'], 'variants' => array_values(product_category_variant_options($conn, (int)$category_row['id'], $user_id))];
    }
    $bring_variants = product_variant_names_by_product($conn, $user_id);
    // Present stock per product, branch (Main Warehouse included) and variant.
    $bring_branch_names = [];
    $branch_result = mysqli_query($conn, "SELECT id, branch_name, branch_code FROM branches WHERE user_id={$user_id} ORDER BY is_head_office DESC, branch_name");
    while ($branch_result && ($branch_row = mysqli_fetch_assoc($branch_result))) {
        $bring_branch_names[(int)$branch_row['id']] = $branch_row['branch_name'] . (trim((string)$branch_row['branch_code']) !== '' ? ' [' . $branch_row['branch_code'] . ']' : '');
    }
    $bring_stock = [];
    $stock_result = mysqli_query($conn, "SELECT product_id, branch_id, variant_name, SUM(remaining_quantity) AS qty FROM stock_batches WHERE user_id={$user_id} AND remaining_quantity>0 GROUP BY product_id, branch_id, variant_name");
    while ($stock_result && ($stock_row = mysqli_fetch_assoc($stock_result))) {
        $bring_stock[(int)$stock_row['product_id']][(int)$stock_row['branch_id']][(string)$stock_row['variant_name']] = (float)$stock_row['qty'];
    }
    $bring_result = mysqli_query($conn, "SELECT p.id, p.product_name, p.sku, p.purchase_price, p.sale_price FROM products p INNER JOIN product_categories c ON c.id=p.category_id AND c.user_id=p.user_id WHERE p.user_id={$user_id} AND p.status='active' AND c.category_type='stock_product' ORDER BY p.product_name");
    while ($bring_result && ($bring_row = mysqli_fetch_assoc($bring_result))) {
        $bring_products[] = [
            'id' => (int)$bring_row['id'],
            'name' => $bring_row['product_name'] . (trim((string)$bring_row['sku']) !== '' ? ' [' . $bring_row['sku'] . ']' : ''),
            'cost' => round((float)$bring_row['purchase_price'], 2),
            'price' => round((float)$bring_row['sale_price'], 2),
            'variants' => array_values($bring_variants[(int)$bring_row['id']] ?? []),
            'stock' => (object)array_map(static fn($variants) => (object)$variants, $bring_stock[(int)$bring_row['id']] ?? []),
            'serial' => product_serial_feature_enabled() && product_serial_is_enabled($conn, $user_id, (int)$bring_row['id']),
        ];
    }
}

// Model (Product Settings → Purchase Details: Show): a Model box lists only that model's products,
// the model shows with each product (so it can be typed in the search), and a new product takes one.
$bring_model_on = $can_pay && product_purchase_details_enabled() && product_form_option_enabled($conn, $user_id, 'purchase_details');
$bring_models = [];
if ($bring_model_on) {
    require_once '../includes/sale_by_model_helper.php';
    $bring_model_map = sale_by_model_map($conn, $user_id);
    foreach ($bring_products as &$bring_product_row) {
        $bring_product_row['model'] = $bring_model_map[$bring_product_row['id']] ?? '';
        if ($bring_product_row['model'] !== '') $bring_product_row['name'] .= ' · Model: ' . $bring_product_row['model'];
    }
    unset($bring_product_row);
    $bring_models = array_values(array_unique(array_values($bring_model_map)));
    natcasesort($bring_models);
}
// Multi Branch: the admin chooses the branch the brought stock goes into.
$bring_branch_choice = $can_pay && is_admin_user() && company_multi_branch_enabled($conn, $user_id) && count($bring_branch_names ?? []) > 1;

$wallets = [];
$result = mysqli_query($conn, "SELECT id, wallet_name, balance FROM wallets WHERE user_id={$user_id} AND branch_id={$branch_id} AND status='active' ORDER BY wallet_name");
while ($result && ($wallet = mysqli_fetch_assoc($result))) $wallets[] = $wallet;

// Edit on a receipt: its whole amount (all the dues it cleared) and the wallet it went into.
$receipt_info = [];
$result = mysqli_query($conn, "SELECT cp.receipt_no, SUM(cp.amount) AS amount,
        (SELECT t.wallet_id FROM transactions t WHERE t.user_id=cp.user_id AND t.transaction_type='receive_payment' AND (t.txn_no=cp.receipt_no OR t.txn_no LIKE CONCAT(cp.receipt_no, '-%')) ORDER BY t.id LIMIT 1) AS wallet_id
    FROM customer_payments cp WHERE cp.user_id={$user_id} AND cp.customer_id=" . (int)$partner['customer_id'] . " AND COALESCE(cp.receipt_no, '')<>'' GROUP BY cp.receipt_no");
while ($result && ($info = mysqli_fetch_assoc($result))) $receipt_info[$info['receipt_no']] = ['amount' => round((float)$info['amount'], 2), 'wallet_id' => (int)$info['wallet_id'], 'discount' => 0.0];
// The discount that came with each receipt (Edit shows it and may change it).
if (partner_shop_discount_table_exists($conn)) {
    $result = mysqli_query($conn, "SELECT ref_no, SUM(amount) AS amount FROM partner_discounts WHERE user_id={$user_id} AND partner_id={$partner_id} AND direction='given' AND ref_no<>'' GROUP BY ref_no");
    while ($result && ($info = mysqli_fetch_assoc($result))) if (isset($receipt_info[$info['ref_no']])) $receipt_info[$info['ref_no']]['discount'] = round((float)$info['amount'], 2);
}

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

$type_badges = ['Brought' => 'warning', 'Paid' => 'info', 'Given' => 'primary', 'Received' => 'success', 'Opening Due' => 'secondary', 'Opening Advance' => 'success', 'Advance Refund' => 'info', 'Settled' => 'dark', 'Discount Given' => 'danger', 'Discount Received' => 'success'];
?>

<style>
    .partner-stat{border:1px solid #e3e6ea;border-radius:6px;padding:10px 12px;height:100%;background:#fff}
    .partner-stat small{display:block;color:#6c757d}
    .partner-stat strong{font-size:1.15rem}
    #partner-ledger .amount,#partner-profit .amount{width:1%;white-space:nowrap;text-align:right}
    #partner-ledger .ledger-date,#partner-profit .ledger-date{width:1%;white-space:nowrap}
    /* Variant tick boxes with stock, as on Create Invoice (Bring / Give Product). */
    .variant-choice-list{min-width:150px}
    .variant-choice{display:flex;align-items:center;gap:7px;margin:0;padding:6px 8px;border:1px solid #ced4da;border-radius:4px;background:#fff;cursor:pointer;font-weight:400}
    .variant-choice:hover{border-color:#78a8f8;background:#f4f8ff}
    .variant-choice-input{width:15px;height:15px;margin:0;accent-color:#0d6efd}
    .variant-choice-input:checked+span{font-weight:700;color:#0d6efd}
</style>
<script>
// Bring / Give Product: the variant drop-down shown as tick boxes with each variant's stock (this
// branch), as on Create Invoice. The hidden select keeps the value; ticking one hides the others.
// hideZero: a variant with no stock is not offered (Give Product).
window.partnerVariantTiles = function (select, stockOf, hideZero) {
    var list = document.createElement('div');
    list.className = 'variant-choice-list';
    select.classList.add('d-none');
    select.parentNode.insertBefore(list, select.nextSibling);
    var seq = 0;
    function sync() {
        list.querySelectorAll('.variant-choice-input').forEach(function (input) {
            input.checked = input.value === select.value;
            input.closest('.variant-choice').classList.toggle('d-none', !!select.value && !input.checked);
        });
    }
    function render() {
        list.innerHTML = '';
        seq++;
        Array.prototype.forEach.call(select.options, function (option, i) {
            if (option.value === '') return;
            var id = select.id + '_tile_' + seq + '_' + i;
            var label = document.createElement('label');
            label.className = 'variant-choice mb-1';
            label.setAttribute('for', id);
            var input = document.createElement('input');
            input.type = 'checkbox'; input.id = id; input.value = option.value; input.className = 'variant-choice-input';
            input.addEventListener('change', function () {
                select.value = this.checked ? this.value : '';
                select.dispatchEvent(new Event('change', {bubbles: true}));
                sync();
            });
            var name = document.createElement('span'); name.textContent = option.textContent;
            label.appendChild(input); label.appendChild(name);
            var stock = stockOf ? stockOf(option.value) : null;
            if (hideZero && stock !== null && stock !== undefined && stock <= 0) return;
            if (stock !== null && stock !== undefined) {
                var small = document.createElement('small');
                small.className = 'ml-auto ' + (stock > 0 ? 'text-muted' : 'text-danger');
                small.textContent = (Math.round(stock * 100) / 100).toString();
                label.appendChild(small);
            }
            list.appendChild(label);
        });
        // Only one variant to choose from: it is ticked at once.
        var tiles = list.querySelectorAll('.variant-choice-input');
        if (tiles.length === 1 && select.value === '') {
            select.value = tiles[0].value;
            select.dispatchEvent(new Event('change', {bubbles: true}));
        }
        sync();
    }
    new MutationObserver(render).observe(select, {childList: true});
    select.addEventListener('change', sync);
    render();
};
</script>

<div class="card">
    <div class="card-header py-2">
        <h3 class="card-title"><i class="fas fa-handshake mr-2"></i><?= htmlspecialchars($partner['name']); ?>
            <small class="text-muted ml-2"><?= htmlspecialchars(trim(($partner['phone'] ?? '') . ($partner['branch_name'] ? ' · ' . $partner['branch_name'] : ''), ' ·')); ?></small>
        </h3>
        <div class="card-tools"><a href="partner_shops.php" class="btn btn-secondary btn-sm"><i class="fas fa-arrow-left mr-1"></i>Partner Shops</a></div>
    </div>
    <div class="card-body">
        <?php if ($message !== '') { ?><div class="alert alert-<?= $message_type; ?> py-2"><?= htmlspecialchars($message); ?></div><?php } ?>
        <?php // AdminLTE turns links inside an alert white and underlined; these are buttons. ?>
        <style>.alert a.partner-alert-btn{text-decoration:none}.alert a.btn-light.partner-alert-btn{color:#212529}.alert a.btn-success.partner-alert-btn{color:#fff;border-color:#fff}</style>
        <?php if ($received_no !== '') { ?><div class="alert alert-success py-2 d-flex justify-content-between align-items-center">
            <span>Received from <?= htmlspecialchars($partner['name']); ?>: receipt <strong><?= htmlspecialchars($received_no); ?></strong>.</span>
            <a href="print_money_receipt.php?no=<?= rawurlencode($received_no); ?>&amp;style=voucher" target="_blank" class="btn btn-success btn-sm text-nowrap ml-2 partner-alert-btn"><i class="fas fa-print mr-1"></i>Print</a>
        </div><?php } ?>
        <?php if ($given_invoice) { ?><div class="alert alert-success py-2 d-flex justify-content-between align-items-center">
            <span>Given to <?= htmlspecialchars($partner['name']); ?>: invoice <strong><?= htmlspecialchars($given_invoice['invoice_no']); ?></strong> (<?= number_format((float)$given_invoice['total_amount'], 2); ?>). They owe you for it until it is received.</span>
            <span class="text-nowrap ml-2"><a href="view_invoice.php?id=<?= (int)$given_invoice['id']; ?>" class="btn btn-light btn-sm partner-alert-btn">View</a> <a href="print_invoice.php?id=<?= (int)$given_invoice['id']; ?>" target="_blank" class="btn btn-success btn-sm partner-alert-btn"><i class="fas fa-print mr-1"></i>Print</a></span>
        </div><?php } ?>
        <?php if ($given_invoice || $received_no !== '' || $receive_error !== '' || isset($_GET['deleted']) || trim((string)($_GET['error'] ?? '')) !== '') { ?>
        <script>
        // These messages are shown once: a refresh (or coming back to the page) must not show them again.
        if (window.history && window.history.replaceState) {
            window.history.replaceState(null, document.title, 'partner_ledger.php?id=<?= (int)$partner_id; ?>');
        }
        </script>
        <?php } ?>

        <div class="row">
            <div class="col-md-4 mb-2"><div class="partner-stat">
                <small>Brought from them</small><strong><?= number_format($balance['brought'], 2); ?></strong>
                <small>Paid to them: <?= number_format($balance['paid'], 2); ?><?= $balance['settled'] > 0 ? ' · Settled: ' . number_format($balance['settled'], 2) : ''; ?><?= $balance['discount_received'] > 0 ? ' · Discount: ' . number_format($balance['discount_received'], 2) : ''; ?></small>
                <small class="text-danger font-weight-bold">You owe: <?= number_format($balance['we_owe'], 2); ?></small>
            </div></div>
            <div class="col-md-4 mb-2"><div class="partner-stat">
                <small>Given to them</small><strong><?= number_format($balance['given'], 2); ?></strong>
                <small>Received from them: <?= number_format($balance['received'], 2); ?><?= $balance['settled'] > 0 ? ' · Settled: ' . number_format($balance['settled'], 2) : ''; ?><?= $balance['discount_given'] > 0 ? ' · Discount: ' . number_format($balance['discount_given'], 2) : ''; ?></small>
                <small class="text-success font-weight-bold">They owe: <?= number_format($balance['they_owe'], 2); ?></small>
            </div></div>
            <div class="col-md-4 mb-2"><div class="partner-stat">
                <small>Balance</small>
                <?php if (abs($balance['net']) < 0.005) { ?><strong>Settled</strong>
                <?php } elseif ($balance['net'] > 0) { ?><strong class="text-success">They owe you <?= number_format($balance['net'], 2); ?></strong>
                <?php } else { ?><strong class="text-danger">You owe them <?= number_format(-$balance['net'], 2); ?></strong><?php } ?>
                <small>Profit on their products sold: <?= number_format($profit_total, 2); ?></small>
            </div></div>
        </div>

        <div class="mt-2">
            <?php if ($can_pay && $balance['we_owe'] > 0) { ?>
                <button type="button" class="btn btn-danger btn-sm" data-toggle="collapse" data-target="#partner-pay-box"><i class="fas fa-money-bill-wave mr-1"></i>Pay Partner</button>
            <?php } ?>
            <?php if ($balance['they_owe'] > 0) { ?>
                <button type="button" class="btn btn-success btn-sm" data-toggle="collapse" data-target="#partner-receive-box"><i class="fas fa-hand-holding-usd mr-1"></i>Receive from Partner</button>
            <?php } ?>
            <?php if ($can_pay && $settle_limit > 0) { ?>
                <button type="button" class="btn btn-dark btn-sm" data-toggle="collapse" data-target="#partner-settle-box" title="Clear what you owe against what they owe, without money"><i class="fas fa-balance-scale mr-1"></i>Settle</button>
            <?php } ?>
            <?php if ($can_pay) { ?>
                <button type="button" class="btn btn-warning btn-sm" data-toggle="collapse" data-target="#partner-bring-box"><i class="fas fa-dolly mr-1"></i>Bring Product (Stock In)</button>
                <button type="button" class="btn btn-info btn-sm" data-toggle="collapse" data-target="#partner-give-box"><i class="fas fa-people-carry mr-1"></i>Give Product</button>
            <?php } ?>
        </div>

        <?php if ($can_pay) { $bring_post = $bring_failed ? $_POST : []; ?>
        <div id="partner-bring-box" class="collapse<?= $bring_failed ? ' show' : ''; ?> mt-3">
            <form method="post" class="border rounded p-3 bg-light" autocomplete="off" id="partner-bring-form">
                <input type="hidden" name="action" value="bring">
                <h6 class="font-weight-bold mb-2"><i class="fas fa-dolly mr-1"></i>Bring Product from <?= htmlspecialchars($partner['name']); ?> (Stock In)</h6>
                <div class="row">
                    <?php if ($bring_model_on) { ?>
                    <div class="col-md-2"><div class="form-group mb-2"><label class="mb-1" for="bring_model">Model</label>
                        <select id="bring_model" class="form-control"><option value="">All models</option><?php foreach ($bring_models as $bring_model) { ?><option value="<?= htmlspecialchars($bring_model); ?>"><?= htmlspecialchars($bring_model); ?></option><?php } ?></select>
                    </div></div>
                    <?php } ?>
                    <div class="col-md-3"><div class="form-group mb-2"><label class="mb-1 d-flex justify-content-between" for="bring_product"><span>Product</span><?php if ($bring_categories) { ?><a href="#" id="bring_new_toggle" class="font-weight-normal small"><i class="fas fa-plus mr-1"></i>New product</a><?php } ?></label>
                        <select name="product_id" id="bring_product" class="form-control" required>
                            <option value="">Select product</option>
                            <?php foreach ($bring_products as $bring_product) { ?><option value="<?= $bring_product['id']; ?>" <?= (int)($bring_post['product_id'] ?? 0) === $bring_product['id'] ? 'selected' : ''; ?>><?= htmlspecialchars($bring_product['name']); ?></option><?php } ?>
                        </select>
                        <small id="bring_stock" class="form-text font-weight-bold d-none"></small>
                    </div></div>
                    <div class="col-12 d-none" id="bring_new_panel">
                        <div class="border rounded bg-white p-2 mb-2">
                            <div class="small font-weight-bold mb-1">New product <span class="text-muted font-weight-normal">(not in the list yet: it is added to Products and chosen here)</span></div>
                            <div class="form-row">
                                <div class="col-md-3 mb-1"><input type="text" id="bring_new_name" class="form-control form-control-sm" placeholder="Product name" maxlength="255"></div>
                                <?php if ($bring_model_on) { ?><div class="col-md-2 mb-1"><input type="text" id="bring_new_model" class="form-control form-control-sm" placeholder="Model" maxlength="120" list="bring_model_list"><datalist id="bring_model_list"><?php foreach ($bring_models as $bring_model) { ?><option value="<?= htmlspecialchars($bring_model); ?>"><?php } ?></datalist></div><?php } ?>
                                <div class="col-md-<?= $bring_model_on ? 1 : 2; ?> mb-1"><input type="text" id="bring_new_sku" class="form-control form-control-sm" placeholder="Code"></div>
                                <div class="col-md-2 mb-1"><select id="bring_new_category" class="form-control form-control-sm"><option value="">Select Category</option><?php foreach ($bring_categories as $category) { ?><option value="<?= $category['id']; ?>"><?= htmlspecialchars($category['name']); ?></option><?php } ?></select></div>
                                <div class="col-md-<?= $bring_model_on ? 1 : 2; ?> mb-1"><input type="number" step="0.01" min="0" id="bring_new_cost" class="form-control form-control-sm" placeholder="<?= $bring_model_on ? 'Cost' : 'Purchase price'; ?>" title="Purchase price"></div>
                                <div class="col-md-2 mb-1"><input type="number" step="0.01" min="0" id="bring_new_sale" class="form-control form-control-sm" placeholder="Sale price"></div>
                                <div class="col-md-1 mb-1"><button type="button" id="bring_new_save" class="btn btn-success btn-sm btn-block">Add</button></div>
                            </div>
                            <small id="bring_new_error" class="text-danger d-none"></small>
                        </div>
                    </div>
                    <div class="col-md-2 d-none" id="bring_variant_wrap"><div class="form-group mb-2"><label class="mb-1" for="bring_variant">Variant</label>
                        <select name="variant_name" id="bring_variant" class="form-control" data-selected="<?= htmlspecialchars((string)($bring_post['variant_name'] ?? '')); ?>"></select>
                    </div></div>
                    <div class="col-md-1"><div class="form-group mb-2"><label class="mb-1" for="bring_qty">Qty</label><input type="number" step="1" min="1" name="qty" id="bring_qty" class="form-control" value="<?= htmlspecialchars((string)($bring_post['qty'] ?? '1')); ?>" required></div></div>
                    <div class="col-md-2"><div class="form-group mb-2"><label class="mb-1" for="bring_cost">Cost (each)</label><input type="number" step="0.01" min="0.01" name="unit_cost" id="bring_cost" class="form-control" value="<?= htmlspecialchars((string)($bring_post['unit_cost'] ?? '')); ?>" required></div></div>
                    <div class="col-md-2"><div class="form-group mb-2"><label class="mb-1">Total</label><input type="text" id="bring_total" class="form-control" readonly></div></div>
                    <div class="col-md"><div class="form-group mb-2"><label class="mb-1" for="bring_note">Note</label><input type="text" name="note" id="bring_note" class="form-control" maxlength="255" value="<?= htmlspecialchars((string)($bring_post['note'] ?? '')); ?>"></div></div>
                    <div class="col-md-6 d-none" id="bring_serial_wrap"><div class="form-group mb-2"><label class="mb-1" for="bring_serials">Serials <small class="text-muted">(one per piece, a line each)</small></label><textarea name="serials" id="bring_serials" class="form-control" rows="2"><?= htmlspecialchars((string)($bring_post['serials'] ?? '')); ?></textarea></div></div>
                </div>
                <?php // More than one product: "Add to list" keeps this one and clears the fields for the next. ?>
                <div class="mb-2"><button type="button" class="btn btn-outline-secondary btn-sm" id="bring_add"><i class="fas fa-plus mr-1"></i>Add to list</button> <small class="text-muted ml-1">Bring several products at once: add each to the list, then Save.</small></div>
                <div class="table-responsive d-none" id="bring_list_wrap"><table class="table table-sm table-bordered bg-white mb-2"><thead class="thead-light"><tr><th>Product</th><th style="width:80px">Qty</th><th style="width:110px" class="text-right">Cost (each)</th><th style="width:110px" class="text-right">Total</th><th style="width:40px"></th></tr></thead><tbody id="bring_list"></tbody><tfoot><tr><th colspan="3" class="text-right">Total</th><th class="text-right" id="bring_list_total"></th><th></th></tr></tfoot></table></div>
                <button type="submit" class="btn btn-warning btn-sm"><i class="fas fa-check mr-1"></i>Save Stock In</button>
                <?php // The branch the stock goes into: the selected branch (the partner's own; see partner_shop_bring). ?>
                <?php if ($bring_branch_choice) { // Multi Branch: the admin picks the branch (the partner's own by default). ?>
                <span class="d-inline-flex align-items-center border rounded bg-white ml-2 px-2 py-1" style="gap:6px;font-size:.85rem"><i class="fas fa-warehouse text-warning"></i><label for="bring_stock_branch" class="mb-0">Stock goes into:</label>
                    <select name="stock_branch_id" id="bring_stock_branch" class="form-control form-control-sm font-weight-bold" style="width:auto;height:26px;padding:0 6px">
                        <?php $bring_stock_selected = (int)($bring_post['stock_branch_id'] ?? $branch_id); foreach ($bring_branch_names as $bring_branch_id => $bring_branch_name) { ?><option value="<?= (int)$bring_branch_id; ?>"<?= (int)$bring_branch_id === $bring_stock_selected ? ' selected' : ''; ?>><?= htmlspecialchars($bring_branch_name); ?></option><?php } ?>
                    </select></span>
                <?php } else { ?>
                <span class="badge badge-light border ml-2 px-2 py-1" style="font-size:.85rem"><i class="fas fa-warehouse mr-1 text-warning"></i>Stock goes into: <strong><?= htmlspecialchars($bring_branch_names[(int)$branch_id] ?? ('Branch #' . (int)$branch_id)); ?></strong></span>
                <?php } ?>
                <small class="text-muted ml-2">You owe the partner its cost until it is paid.</small>
            </form>
        </div>
        <script>
        // Bring Product: variants and serials follow the chosen product; the cost starts at its purchase price.
        (function () {
            var products = <?= json_encode(array_column($bring_products, null, 'id'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            var product = document.getElementById('bring_product'), variant = document.getElementById('bring_variant');
            var variantWrap = document.getElementById('bring_variant_wrap'), serialWrap = document.getElementById('bring_serial_wrap');
            var qty = document.getElementById('bring_qty'), cost = document.getElementById('bring_cost'), total = document.getElementById('bring_total');
            var stockText = document.getElementById('bring_stock');
            function fmt(n) { return (Math.round(n * 100) / 100).toString(); }
            var branchNames = <?= json_encode((object)$bring_branch_names, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>, thisBranch = '<?= (int)$branch_id; ?>';
            function esc(text) { var d = document.createElement('div'); d.textContent = text; return d.innerHTML; }
            // This branch's stock, the total of all branches (Main Warehouse included) and each branch that has some.
            function showStock() {
                var item = products[product.value] || null;
                if (!item) { stockText.classList.add('d-none'); return; }
                var only = item.variants.length && variant.value ? variant.value : null;
                var here = 0, all = 0, parts = [];
                Object.keys(branchNames).concat(Object.keys(item.stock).filter(function (id) { return !(id in branchNames); })).forEach(function (id) {
                    var variants = item.stock[id] || {}, qtyAt = 0;
                    Object.keys(variants).forEach(function (name) { if (only === null || name === only) qtyAt += variants[name]; });
                    if (id === thisBranch) here = qtyAt;
                    all += qtyAt;
                    if (qtyAt > 0) parts.push(esc(branchNames[id] || 'Branch #' + id) + ': ' + fmt(qtyAt));
                });
                stockText.innerHTML = '<span class="' + (here > 0 ? 'text-success' : 'text-danger') + '">Present stock' + (only !== null ? ' of ' + esc(only) : '') + ' (this branch): ' + fmt(here) + '</span>'
                    + ' <span class="text-primary ml-2">All branches: ' + fmt(all) + '</span>';
                stockText.classList.remove('d-none');
            }
            function showTotal() { var t = (parseFloat(qty.value) || 0) * (parseFloat(cost.value) || 0); total.value = t ? t.toFixed(2) : ''; }
            function choose(keepCost) {
                var item = products[product.value] || null;
                var keep = variant.dataset.selected || '';
                variant.innerHTML = '<option value=""></option>'; // nothing ticked until a variant is chosen
                (item ? item.variants : []).forEach(function (name) { var o = document.createElement('option'); o.value = name; o.textContent = name; if (name === keep) o.selected = true; variant.appendChild(o); });
                variant.dataset.selected = '';
                variantWrap.classList.toggle('d-none', !(item && item.variants.length));
                variant.required = !!(item && item.variants.length);
                serialWrap.classList.toggle('d-none', !(item && item.serial));
                if (item && !keepCost) cost.value = item.cost > 0 ? item.cost.toFixed(2) : '';
                showStock();
                showTotal();
            }
            partnerVariantTiles(variant, function (name) { var item = products[product.value]; return item ? ((item.stock[thisBranch] || {})[name] || 0) : null; });
            product.addEventListener('change', function () { choose(false); });
            variant.addEventListener('change', showStock);
            // Stock goes into another branch (admin, Multi Branch): the stock shown is that branch's.
            var stockBranchBox = document.getElementById('bring_stock_branch');
            if (stockBranchBox) { thisBranch = stockBranchBox.value; stockBranchBox.addEventListener('change', function () { thisBranch = this.value; showStock(); }); }
            // Model (Purchase Details): only the chosen model's products in the Product box.
            var modelBox = document.getElementById('bring_model');
            var allProductOptions = [].map.call(product.options, function (o) { return [o.value, o.text]; });
            function filterByModel() {
                if (!modelBox) return;
                var model = modelBox.value, current = product.value;
                product.innerHTML = '';
                allProductOptions.forEach(function (p) {
                    if (p[0] !== '' && model !== '' && ((products[p[0]] || {}).model || '') !== model) return;
                    product.appendChild(new Option(p[1], p[0]));
                });
                var keep = [].some.call(product.options, function (o) { return o.value === current; });
                product.value = keep ? current : '';
                if (window.jQuery) jQuery(product).trigger('change.select2');
                if (!keep && current) choose(false);
            }
            if (modelBox) modelBox.addEventListener('change', filterByModel);
            qty.addEventListener('input', showTotal);
            cost.addEventListener('input', showTotal);
            choose(cost.value !== '');

            // The list: products added one by one, saved together as one purchase.
            var list = <?= json_encode(array_values(array_filter(is_array($bring_post['items'] ?? null) ? $bring_post['items'] : [], 'is_array')), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            var listBody = document.getElementById('bring_list'), listWrap = document.getElementById('bring_list_wrap'), bringForm = document.getElementById('partner-bring-form');
            var serials = document.getElementById('bring_serials');
            function drawList() {
                listBody.innerHTML = '';
                var sum = 0;
                list.forEach(function (line, index) {
                    var item = products[line.product_id] || {name: 'Product #' + line.product_id};
                    var lineTotal = (parseFloat(line.qty) || 0) * (parseFloat(line.unit_cost) || 0);
                    sum += lineTotal;
                    var tr = document.createElement('tr');
                    tr.innerHTML = '<td>' + esc(item.name) + (line.variant_name ? ' <small class="text-muted">(' + esc(line.variant_name) + ')</small>' : '') + (line.serials ? '<div class="small text-muted">' + esc(line.serials.split(/\s*\n\s*/).filter(Boolean).join(', ')) + '</div>' : '') + '</td>'
                        + '<td>' + esc(String(line.qty)) + '</td><td class="text-right">' + (parseFloat(line.unit_cost) || 0).toFixed(2) + '</td><td class="text-right">' + lineTotal.toFixed(2) + '</td>'
                        + '<td class="text-center"><button type="button" class="btn btn-link btn-sm text-danger p-0" title="Remove" data-i="' + index + '"><i class="fas fa-times"></i></button></td>';
                    listBody.appendChild(tr);
                });
                document.getElementById('bring_list_total').textContent = sum.toFixed(2);
                listWrap.classList.toggle('d-none', !list.length);
                // With a list, the fields may stay empty when saving.
                [product, qty, cost].forEach(function (f) { f.required = !list.length; });
                if (list.length) variant.required = false;
            }
            listBody.addEventListener('click', function (event) {
                var b = event.target.closest('button[data-i]');
                if (!b) return;
                list.splice(+b.getAttribute('data-i'), 1);
                drawList();
            });
            function currentLine(report) {
                var item = products[product.value] || null;
                if (!item) { if (report) alert('Select the product.'); return null; }
                if (item.variants.length && !variant.value) { if (report) alert('Select the variant.'); return null; }
                var n = qty.value.trim();
                if (!/^[1-9][0-9]*$/.test(n)) { if (report) alert('Quantity must be a whole number of at least 1.'); return null; }
                if (!(parseFloat(cost.value) > 0)) { if (report) alert('Enter the cost.'); return null; }
                return {product_id: item.id, variant_name: item.variants.length ? variant.value : '', qty: n, unit_cost: cost.value, serials: item.serial ? serials.value : ''};
            }
            function clearFields() {
                product.value = '';
                if (window.jQuery) jQuery(product).trigger('change.select2');
                qty.value = '1'; cost.value = ''; serials.value = '';
                choose(false);
            }
            document.getElementById('bring_add').addEventListener('click', function () {
                var line = currentLine(true);
                if (!line) return;
                // The same product (variant and cost) again: its line's quantity goes up.
                var same = list.filter(function (l) { return +l.product_id === +line.product_id && (l.variant_name || '') === line.variant_name && parseFloat(l.unit_cost) === parseFloat(line.unit_cost); })[0];
                if (same) {
                    same.qty = String((parseInt(same.qty, 10) || 0) + parseInt(line.qty, 10));
                    same.serials = [same.serials, line.serials].filter(function (t) { return t && String(t).trim() !== ''; }).join('\n');
                } else {
                    list.push(line);
                }
                clearFields();
                drawList();
            });
            // Save: the list (and the product still in the fields, if one is chosen) as items[...].
            bringForm.addEventListener('submit', function (event) {
                bringForm.querySelectorAll('input[data-bring-item]').forEach(function (i) { i.remove(); });
                if (!list.length) return;
                var lines = list.slice();
                if (product.value) {
                    var line = currentLine(true);
                    if (!line) { event.preventDefault(); return; }
                    lines.push(line);
                }
                lines.forEach(function (line, index) {
                    Object.keys(line).forEach(function (key) {
                        var input = document.createElement('input');
                        input.type = 'hidden'; input.name = 'items[' + index + '][' + key + ']'; input.value = line[key]; input.setAttribute('data-bring-item', '1');
                        bringForm.appendChild(input);
                    });
                });
            });
            drawList();

            // New product: saved with the normal Add Product page, then added to the list and chosen.
            var categories = <?= json_encode(array_column($bring_categories, null, 'id'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            var newToggle = document.getElementById('bring_new_toggle'), newPanel = document.getElementById('bring_new_panel');
            if (newToggle) {
                var newError = document.getElementById('bring_new_error'), newSave = document.getElementById('bring_new_save');
                var field = function (id) { return document.getElementById('bring_new_' + id); };
                newToggle.addEventListener('click', function (event) {
                    event.preventDefault();
                    newPanel.classList.toggle('d-none');
                    if (!newPanel.classList.contains('d-none')) field('name').focus();
                });
                var fail = function (text) { newError.textContent = text; newError.classList.remove('d-none'); };
                newSave.addEventListener('click', function () {
                    newError.classList.add('d-none');
                    var name = field('name').value.trim(), buy = parseFloat(field('cost').value), sale = parseFloat(field('sale').value);
                    if (!name) return fail('Enter the product name.');
                    if (!field('category').value) return fail('Select the category.');
                    if (!(buy > 0)) return fail('Enter the purchase price.');
                    if (!(sale >= 0)) return fail('Enter the sale price.');
                    var data = new FormData();
                    data.append('stock_csrf', <?= json_encode(stock_csrf_token()); ?>);
                    data.append('product_name', name);
                    data.append('sku', field('sku').value.trim());
                    data.append('category_id', field('category').value);
                    data.append('purchase_price', buy);
                    data.append('sale_price', sale);
                    data.append('current_stock', 0);
                    data.append('minimum_stock', 0);
                    var newModel = field('model') ? field('model').value.trim() : '';
                    if (newModel !== '') { data.append('purchase_details_form', 1); data.append('purchase_details_on', 1); data.append('purchase_details[model]', newModel); }
                    newSave.disabled = true;
                    fetch(<?= json_encode(app_path('products/create.php')); ?>, {method: 'POST', body: data, credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
                        .then(function (response) { return response.json(); })
                        .then(function (result) {
                            if (!result || !result.ok) return fail(result && result.message ? result.message : 'The product could not be saved.');
                            var made = result.product, category = categories[field('category').value] || {variants: []};
                            var label = made.name + (made.sku ? ' [' + made.sku + ']' : '') + (newModel !== '' ? ' · Model: ' + newModel : '');
                            products[made.id] = {id: made.id, name: label, cost: buy, variants: category.variants, stock: {}, serial: false, model: newModel};
                            allProductOptions.push([String(made.id), label]);
                            if (modelBox) {
                                if (newModel !== '' && ![].some.call(modelBox.options, function (o) { return o.value === newModel; })) modelBox.appendChild(new Option(newModel, newModel));
                                modelBox.value = newModel;
                                if (window.jQuery) jQuery(modelBox).trigger('change.select2');
                                filterByModel();
                            } else {
                                product.appendChild(new Option(label, made.id, true, true));
                            }
                            product.value = String(made.id);
                            if (window.jQuery) jQuery(product).trigger('change.select2');
                            choose(false);
                            field('name').value = ''; field('cost').value = ''; field('sale').value = '';
                            field('sku').value = ''; field('category').value = '';
                            if (field('model')) field('model').value = '';
                            newPanel.classList.add('d-none');
                            qty.focus();
                        })
                        .catch(function () { fail('The product could not be saved. Please try again.'); })
                        .then(function () { newSave.disabled = false; });
                });
            }
            // Searchable product box (Select2 loads with the footer): type to find, Enter or click to choose.
            document.addEventListener('DOMContentLoaded', function () {
                if (!window.jQuery || !jQuery.fn.select2) return;
                var $product = jQuery(product);
                $product.select2({theme: 'bootstrap4', width: '100%', placeholder: 'Type to search product'});
                $product.on('select2:select select2:clear', function () { choose(false); });
            });
        })();
        </script>
        <?php } ?>

        <?php if ($can_pay) { ?>
        <div id="partner-give-box" class="collapse mt-3">
            <form class="border rounded p-3 bg-light" autocomplete="off" id="partner-give-form" data-no-ajax="true">
                <h6 class="font-weight-bold mb-2"><i class="fas fa-people-carry mr-1"></i>Give Product to <?= htmlspecialchars($partner['name']); ?></h6>
                <div class="row">
                    <?php if ($bring_model_on) { // Model (Purchase Details): only that model's products below. ?>
                    <div class="col-md-2"><div class="form-group mb-2"><label class="mb-1" for="give_model">Model</label>
                        <select id="give_model" class="form-control"><option value="">All models</option><?php foreach ($bring_models as $bring_model) { ?><option value="<?= htmlspecialchars($bring_model); ?>"><?= htmlspecialchars($bring_model); ?></option><?php } ?></select>
                    </div></div>
                    <?php } ?>
                    <div class="col-md-3"><div class="form-group mb-2"><label class="mb-1" for="give_product">Product</label>
                        <select id="give_product" class="form-control">
                            <option value="">Select product</option>
                            <?php foreach ($bring_products as $bring_product) { ?><option value="<?= $bring_product['id']; ?>"><?= htmlspecialchars($bring_product['name']); ?></option><?php } ?>
                        </select>
                        <small id="give_stock" class="form-text font-weight-bold d-none"></small>
                    </div></div>
                    <div class="col-md-2 d-none" id="give_variant_wrap"><div class="form-group mb-2"><label class="mb-1" for="give_variant">Variant</label><select id="give_variant" class="form-control"></select></div></div>
                    <div class="col-md-1"><div class="form-group mb-2"><label class="mb-1" for="give_qty">Qty</label><input type="number" step="1" min="1" id="give_qty" class="form-control" value="1"></div></div>
                    <div class="col-md-2"><div class="form-group mb-2"><label class="mb-1" for="give_price">Price (each)</label><input type="number" step="0.01" min="0" id="give_price" class="form-control"></div></div>
                    <div class="col-md-2"><div class="form-group mb-2"><label class="mb-1">Total</label><input type="text" id="give_total" class="form-control" readonly></div></div>
                    <div class="col-md"><div class="form-group mb-2"><label class="mb-1" for="give_note">Note</label><input type="text" id="give_note" class="form-control" maxlength="255"></div></div>
                    <div class="col-md-6 d-none" id="give_serial_wrap"><div class="form-group mb-2"><label class="mb-1" for="give_serials">Serials <small class="text-muted">(one per piece, a line each)</small></label><textarea id="give_serials" class="form-control" rows="2"></textarea></div></div>
                </div>
                <div class="mb-2"><button type="button" class="btn btn-outline-secondary btn-sm" id="give_add"><i class="fas fa-plus mr-1"></i>Add to list</button> <small class="text-muted ml-1">Give several products at once: add each to the list, then Save.</small></div>
                <div class="table-responsive d-none" id="give_list_wrap"><table class="table table-sm table-bordered bg-white mb-2"><thead class="thead-light"><tr><th>Product</th><th style="width:80px">Qty</th><th style="width:110px" class="text-right">Price (each)</th><th style="width:110px" class="text-right">Total</th><th style="width:40px"></th></tr></thead><tbody id="give_list"></tbody><tfoot><tr><th colspan="3" class="text-right">Total</th><th class="text-right" id="give_list_total"></th><th></th></tr></tfoot></table></div>
                <button type="submit" class="btn btn-info btn-sm" id="give_save"><i class="fas fa-check mr-1"></i>Save Give</button>
                <small class="text-muted ml-2">Made as a due invoice to <?= htmlspecialchars($partner['name']); ?> from this branch's stock; they owe you for it until it is received.</small>
                <div id="give_error" class="alert alert-danger py-2 mt-2 mb-0 d-none"></div>
            </form>
        </div>
        <script>
        // Give Product: a due invoice to the partner's customer, saved like Create Invoice does.
        (function () {
            var products = <?= json_encode(array_column($bring_products, null, 'id'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            var thisBranch = '<?= (int)$branch_id; ?>';
            var el = function (id) { return document.getElementById('give_' + id); };
            var form = document.getElementById('partner-give-form'), product = el('product'), variant = el('variant');
            var qty = el('qty'), price = el('price'), total = el('total'), stockText = el('stock'), error = el('error'), save = el('save');
            function fmt(n) { return (Math.round(n * 100) / 100).toString(); }
            // This branch's stock of a product (one variant, or all of them).
            function hereFor(item, name) {
                var variants = item.stock[thisBranch] || {}, sum = 0, only = item.variants.length && name ? name : null;
                Object.keys(variants).forEach(function (v) { if (only === null || v === only) sum += variants[v]; });
                return sum;
            }
            function here(item) {
                var variants = item.stock[thisBranch] || {}, sum = 0, only = item.variants.length && variant.value ? variant.value : null;
                Object.keys(variants).forEach(function (name) { if (only === null || name === only) sum += variants[name]; });
                return sum;
            }
            function showStock() {
                var item = products[product.value] || null;
                if (!item) { stockText.classList.add('d-none'); return; }
                var n = here(item);
                stockText.textContent = 'Present stock' + (item.variants.length && variant.value ? ' of ' + variant.value : '') + ' (this branch): ' + fmt(n);
                stockText.classList.toggle('text-danger', n <= 0);
                stockText.classList.toggle('text-success', n > 0);
                stockText.classList.remove('d-none');
            }
            function showTotal() { var t = (parseFloat(qty.value) || 0) * (parseFloat(price.value) || 0); total.value = t ? t.toFixed(2) : ''; }
            // Model (Purchase Details): only the chosen model's products in the Product box.
            var giveModel = el('model'), giveAllOptions = [].map.call(product.options, function (o) { return [o.value, o.text]; });
            if (giveModel) giveModel.addEventListener('change', function () {
                var model = giveModel.value, current = product.value;
                product.innerHTML = '';
                giveAllOptions.forEach(function (p) {
                    if (p[0] !== '' && model !== '' && ((products[p[0]] || {}).model || '') !== model) return;
                    product.appendChild(new Option(p[1], p[0]));
                });
                var keep = [].some.call(product.options, function (o) { return o.value === current; });
                product.value = keep ? current : '';
                if (window.jQuery) jQuery(product).trigger('change.select2');
                if (!keep && current) choose();
            });
            function choose() {
                var item = products[product.value] || null;
                variant.innerHTML = '<option value=""></option>'; // nothing ticked until a variant is chosen
                (item ? item.variants : []).forEach(function (name) { variant.appendChild(new Option(name, name)); });
                el('variant_wrap').classList.toggle('d-none', !(item && item.variants.length));
                el('serial_wrap').classList.toggle('d-none', !(item && item.serial));
                price.value = item && item.price > 0 ? item.price.toFixed(2) : '';
                showStock();
                showTotal();
            }
            // A variant with no stock here is not offered (unless Sell at Zero Stock is on).
            partnerVariantTiles(variant, function (name) { var item = products[product.value]; return item ? hereFor(item, name) : null; }, <?php require_once __DIR__ . '/../includes/negative_stock_helper.php'; echo negative_stock_enabled($conn, (int)$user_id) ? 'false' : 'true'; ?>);
            product.addEventListener('change', choose);
            variant.addEventListener('change', showStock);
            qty.addEventListener('input', showTotal);
            price.addEventListener('input', showTotal);
            document.addEventListener('DOMContentLoaded', function () {
                if (!window.jQuery || !jQuery.fn.select2) return;
                jQuery(product).select2({theme: 'bootstrap4', width: '100%', placeholder: 'Type to search product'})
                    .on('select2:select select2:clear', choose);
            });
            function fail(text) { error.textContent = text; error.classList.remove('d-none'); }
            // The list: products added one by one, saved together as one invoice.
            var list = [], listBody = el('list'), listWrap = el('list_wrap');
            function esc(text) { var d = document.createElement('div'); d.textContent = text; return d.innerHTML; }
            // The product in the fields as a line, or the reason it cannot be one.
            function currentLine() {
                var item = products[product.value] || null, n = parseFloat(qty.value), each = parseFloat(price.value);
                if (!item) return 'Select the product.';
                if (item.variants.length && !variant.value) return 'Select the variant.';
                if (!(n >= 1) || Math.floor(n) !== n) return 'Quantity must be a whole number of at least 1.';
                if (!(each >= 0) || price.value === '') return 'Enter the price.';
                return {id: item.id, variant: item.variants.length ? variant.value : '', qty: n, price: each, serials: item.serial ? el('serials').value : ''};
            }
            function drawList() {
                listBody.innerHTML = '';
                var sum = 0;
                list.forEach(function (line, index) {
                    var lineTotal = line.qty * line.price;
                    sum += lineTotal;
                    var tr = document.createElement('tr');
                    tr.innerHTML = '<td>' + esc(products[line.id].name) + (line.variant ? ' <small class="text-muted">(' + esc(line.variant) + ')</small>' : '') + (line.serials ? '<div class="small text-muted">' + esc(line.serials.split(/\s*\n\s*/).filter(Boolean).join(', ')) + '</div>' : '') + '</td>'
                        + '<td>' + line.qty + '</td><td class="text-right">' + line.price.toFixed(2) + '</td><td class="text-right">' + lineTotal.toFixed(2) + '</td>'
                        + '<td class="text-center"><button type="button" class="btn btn-link btn-sm text-danger p-0" title="Remove" data-i="' + index + '"><i class="fas fa-times"></i></button></td>';
                    listBody.appendChild(tr);
                });
                el('list_total').textContent = sum.toFixed(2);
                listWrap.classList.toggle('d-none', !list.length);
            }
            listBody.addEventListener('click', function (event) {
                var b = event.target.closest('button[data-i]');
                if (!b) return;
                list.splice(+b.getAttribute('data-i'), 1);
                drawList();
            });
            el('add').addEventListener('click', function () {
                error.classList.add('d-none');
                var line = currentLine();
                if (typeof line === 'string') return fail(line);
                var already = list.reduce(function (t, l) { return t + (l.id === line.id && l.variant === line.variant ? l.qty : 0); }, 0);
                var have = hereFor(products[line.id], line.variant);
                if (already + line.qty > have) return fail('Only ' + fmt(have) + ' in this branch\'s stock.');
                // The same product (variant and price) again: its line's quantity goes up.
                var same = list.filter(function (l) { return l.id === line.id && l.variant === line.variant && l.price === line.price; })[0];
                if (same) {
                    same.qty += line.qty;
                    same.serials = [same.serials, line.serials].filter(function (t) { return t && t.trim() !== ''; }).join('\n');
                } else {
                    list.push(line);
                }
                product.value = '';
                if (window.jQuery) jQuery(product).trigger('change.select2');
                qty.value = '1'; el('serials').value = '';
                choose();
                drawList();
            });
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                error.classList.add('d-none');
                // The list, and the product still in the fields (if one is chosen).
                var lines = list.slice();
                if (product.value || !lines.length) {
                    var current = currentLine();
                    if (typeof current === 'string') return fail(current);
                    lines.push(current);
                }
                // Each product (and variant) within this branch's stock, counting every line of it.
                var need = {};
                for (var i = 0; i < lines.length; i++) {
                    var key = lines[i].id + '|' + lines[i].variant;
                    need[key] = (need[key] || 0) + lines[i].qty;
                    var have = hereFor(products[lines[i].id], lines[i].variant);
                    if (need[key] > have) return fail(products[lines[i].id].name + (lines[i].variant ? ' (' + lines[i].variant + ')' : '') + ': only ' + fmt(have) + ' in this branch\'s stock.');
                }
                var grand = Math.round(lines.reduce(function (t, l) { return t + l.qty * l.price; }, 0) * 100) / 100;
                var data = new FormData();
                data.append('stock_csrf', <?= json_encode(stock_csrf_token()); ?>);
                data.append('ajax', '1');
                data.append('action', 'print');
                data.append('customer_id', <?= (int)$partner['customer_id']; ?>);
                lines.forEach(function (line, index) {
                    data.append('product_id[' + index + ']', line.id);
                    data.append('variant_name[' + index + ']', line.variant);
                    data.append('qty[' + index + ']', line.qty);
                    data.append('price[' + index + ']', line.price);
                    data.append('item_serial[' + index + ']', line.serials);
                });
                data.append('grand_total', grand);
                data.append('paid_amount', 0);
                data.append('due_amount', grand);
                data.append('payment_status', 'due');
                data.append('receive_wallet_id', 0);
                data.append('notes', el('note').value.trim() || <?= json_encode('Given to partner ' . $partner['name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);
                save.disabled = true;
                fetch('save_invoice.php', {method: 'POST', body: data, credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
                    .then(function (response) { return response.json(); })
                    .then(function (result) {
                        if (!result || !result.ok) { save.disabled = false; return fail(result && result.message ? result.message : 'Could not be saved.'); }
                        window.location.href = 'partner_ledger.php?id=<?= (int)$partner_id; ?>&given=' + result.invoice_id;
                    })
                    .catch(function () { save.disabled = false; fail('Could not be saved. Please try again.'); });
            });
        })();
        </script>
        <?php } ?>

        <?php if ($balance['they_owe'] > 0) { ?>
        <div id="partner-receive-box" class="collapse<?= $receive_error !== '' ? ' show' : ''; ?> mt-3">
            <form method="post" action="payment_save.php" class="border rounded p-3 bg-light" autocomplete="off">
                <input type="hidden" name="payment_mode" value="customer">
                <input type="hidden" name="customer_id" value="<?= (int)$partner['customer_id']; ?>">
                <input type="hidden" name="return_to" value="partner">
                <input type="hidden" name="partner_id" value="<?= (int)$partner_id; ?>">
                <?php if ($receive_error !== '') { ?><div class="alert alert-danger py-2"><?= htmlspecialchars($receive_error); ?></div><?php } ?>
                <div class="row">
                    <div class="col-md-2"><div class="form-group mb-2"><label class="mb-1">Amount</label><input type="number" step="0.01" min="0.01" max="<?= htmlspecialchars(number_format($balance['they_owe'], 2, '.', '')); ?>" name="amount" class="form-control partner-disc-amount" value="<?= htmlspecialchars(number_format($balance['they_owe'], 2, '.', '')); ?>" required></div></div>
                    <?php // Discount: taken off what they owe without cash (Amount + Discount clears the due). ?>
                    <div class="col-md-2"><div class="form-group mb-2"><label class="mb-1">Discount</label><input type="number" step="0.01" min="0" name="discount" class="form-control partner-disc" data-owe="<?= htmlspecialchars(number_format($balance['they_owe'], 2, '.', '')); ?>" value="0" placeholder="0.00"></div></div>
                    <div class="col-md-3"><div class="form-group mb-2"><label class="mb-1">Receive To Wallet</label>
                        <select name="receive_wallet_id" class="form-control" required>
                            <option value="">Select wallet</option>
                            <?php foreach ($wallets as $wallet) { ?><option value="<?= (int)$wallet['id']; ?>"><?= htmlspecialchars($wallet['wallet_name']); ?> (<?= number_format((float)$wallet['balance'], 2); ?>)</option><?php } ?>
                        </select>
                    </div></div>
                    <div class="col-md-5"><div class="form-group mb-2"><label class="mb-1">Note</label><input type="text" name="note" class="form-control" maxlength="255"></div></div>
                </div>
                <button type="submit" class="btn btn-success btn-sm"><i class="fas fa-check mr-1"></i>Save Payment</button>
                <button type="submit" name="print_receipt" value="1" class="btn btn-primary btn-sm"><i class="fas fa-print mr-1"></i>Save &amp; Print</button>
                <small class="text-muted ml-2">Clears what this partner owes you, oldest first. A discount is taken off too, without cash (Discount Given).</small>
            </form>
        </div>
        <?php } ?>

        <?php if ($can_pay && $settle_limit > 0) { ?>
        <div id="partner-settle-box" class="collapse<?= ($_POST['action'] ?? '') === 'settle' && $message !== '' ? ' show' : ''; ?> mt-3">
            <form method="post" class="border rounded p-3 bg-light" autocomplete="off">
                <input type="hidden" name="action" value="settle">
                <h6 class="font-weight-bold mb-2"><i class="fas fa-balance-scale mr-1"></i>Settle with <?= htmlspecialchars($partner['name']); ?></h6>
                <p class="small text-muted mb-2">You owe them <strong><?= number_format($balance['we_owe'], 2); ?></strong> and they owe you <strong><?= number_format($balance['they_owe'], 2); ?></strong>. Settling clears the same amount from both dues; no wallet money moves. Pay or receive only what is left.</p>
                <div class="row">
                    <div class="col-md-3"><div class="form-group mb-2"><label class="mb-1">Amount</label><input type="number" step="0.01" min="0.01" max="<?= htmlspecialchars(number_format($settle_limit, 2, '.', '')); ?>" name="amount" class="form-control" value="<?= htmlspecialchars(number_format($settle_limit, 2, '.', '')); ?>" required><small class="form-text text-muted">Up to <?= number_format($settle_limit, 2); ?></small></div></div>
                    <div class="col-md-9"><div class="form-group mb-2"><label class="mb-1">Note</label><input type="text" name="note" class="form-control" maxlength="200" placeholder="Optional"></div></div>
                </div>
                <button type="submit" class="btn btn-dark btn-sm" onclick="return confirm('Settle this amount? Both dues go down by it; no money moves.');"><i class="fas fa-check mr-1"></i>Save Settlement</button>
            </form>
        </div>
        <?php } ?>

        <?php if ($can_pay && $balance['we_owe'] > 0) { ?>
        <div id="partner-pay-box" class="collapse<?= $message_type === 'danger' && $message !== '' && !$bring_failed ? ' show' : ''; ?> mt-3">
            <form method="post" class="border rounded p-3 bg-light" autocomplete="off">
                <input type="hidden" name="action" value="pay">
                <div class="row">
                    <div class="col-md-2"><div class="form-group mb-2"><label class="mb-1">Amount</label><input type="number" step="0.01" min="0.01" max="<?= htmlspecialchars(number_format($balance['we_owe'], 2, '.', '')); ?>" name="amount" class="form-control partner-disc-amount" value="<?= htmlspecialchars(number_format($balance['we_owe'], 2, '.', '')); ?>" required></div></div>
                    <?php // Discount the partner gives you: taken off what you owe without cash (Discount Received). ?>
                    <div class="col-md-2"><div class="form-group mb-2"><label class="mb-1">Discount</label><input type="number" step="0.01" min="0" name="discount" class="form-control partner-disc" data-owe="<?= htmlspecialchars(number_format($balance['we_owe'], 2, '.', '')); ?>" value="0" placeholder="0.00"></div></div>
                    <div class="col-md-3"><div class="form-group mb-2"><label class="mb-1">Pay From Wallet</label>
                        <select name="wallet_id" class="form-control" required>
                            <option value="">Select wallet</option>
                            <?php foreach ($wallets as $wallet) { ?><option value="<?= (int)$wallet['id']; ?>"><?= htmlspecialchars($wallet['wallet_name']); ?> (<?= number_format((float)$wallet['balance'], 2); ?>)</option><?php } ?>
                        </select>
                    </div></div>
                    <div class="col-md-5"><div class="form-group mb-2"><label class="mb-1">Note</label><input type="text" name="note" class="form-control" maxlength="255"></div></div>
                </div>
                <button type="submit" class="btn btn-danger btn-sm"><i class="fas fa-check mr-1"></i>Save Payment</button>
                <button type="submit" name="print_voucher" value="1" class="btn btn-primary btn-sm"><i class="fas fa-print mr-1"></i>Save &amp; Print</button>
                <small class="text-muted ml-2">Clears what you owe this partner, oldest first. A discount they give is taken off too, without cash (Discount Received).</small>
            </form>
        </div>
        <?php } ?>
    </div>
</div>

<div class="card">
    <div class="card-header py-2"><h3 class="card-title"><i class="fas fa-book mr-2"></i>Ledger</h3><div class="card-tools"><?php if ($share_url !== '') { ?><button type="button" class="btn btn-outline-success btn-sm mr-1" data-toggle="modal" data-target="#partner-share-modal" title="Ledger link for the partner: opens without login"><i class="fas fa-share-alt mr-1"></i>Share Link</button><?php } ?><a href="partner_ledger_print.php?id=<?= (int)$partner_id; ?>" id="ledger-print" target="_blank" class="btn btn-outline-primary btn-sm" title="Print the transaction history (follows the Type filter)"><i class="fas fa-print mr-1"></i>Print</a></div></div>
    <div class="card-body">
        <?php // Fixed share of each column (adds up to 100%), so the table keeps its shape. ?>
        <table id="partner-ledger" class="table table-bordered table-striped" style="table-layout:fixed;width:100%">
            <colgroup><col style="width:10%"><col style="width:8%"><col style="width:18%"><col style="width:18%"><col style="width:10%"><col style="width:10%"><col style="width:13%"><col style="width:13%"></colgroup>
            <thead>
                <tr>
                    <th class="ledger-date">Date</th>
                    <th style="width:1%">Type</th>
                    <th class="ledger-ref">Ref No</th>
                    <th class="ledger-details">Details</th>
                    <th class="amount">You Owe</th>
                    <th class="amount">They Owe</th>
                    <th class="amount">Balance</th>
                    <th style="width:1%">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row_index => $row) { ?>
                    <tr>
                        <td class="ledger-date" data-order="<?= htmlspecialchars($row['date'] . ' ' . $row['sort'] . ' #' . sprintf('%06d', $row_index)); ?>"><?= htmlspecialchars(app_date($row['date'])); ?><?php $row_time = strtotime((string)$row['sort']); if ($row_time !== false && strlen((string)$row['sort']) > 10) { ?><small class="d-block text-muted"><?= date('h:i A', $row_time); ?></small><?php } ?></td>
                        <td><span class="badge badge-<?= $type_badges[$row['type']] ?? 'secondary'; ?>"><?= htmlspecialchars($row['type']); ?></span></td>
                        <td class="ledger-ref"><?php if ($row['ref_url'] !== '') { ?><a href="<?= htmlspecialchars($row['ref_url']); ?>" target="_blank" title="Print"><i class="fas fa-print mr-1 small"></i><?= htmlspecialchars($row['ref']); ?></a><?php } else { ?><?= htmlspecialchars($row['ref'] !== '' ? $row['ref'] : '-'); ?><?php } ?><?= partner_ledger_note_html($row); ?></td>
                        <td class="ledger-details"><?= partner_ledger_details_html($row); ?></td>
                        <?php // ▲ red: the due grew; ▼ green: it went down. data-order keeps sorting by the amount. ?>
                        <td class="amount" data-order="<?= number_format((float)$row['we_owe'], 2, '.', ''); ?>"><?= partner_owe_amount_html($row['we_owe'], $row); ?></td>
                        <td class="amount" data-order="<?= number_format((float)$row['they_owe'], 2, '.', ''); ?>"><?= partner_owe_amount_html($row['they_owe'], $row); ?></td>
                        <td class="amount <?= $row['net'] > 0.004 ? 'text-success' : ($row['net'] < -0.004 ? 'text-danger' : ''); ?>"><?php // Balance on two lines (who owes, then the amount) so it stays inside its column. ?><?php if(abs($row['net']) < 0.005){ ?>0.00<?php }else{ ?><small class="d-block"><?= $row['net'] > 0 ? 'They owe' : 'You owe'; ?></small><?= number_format(abs($row['net']), 2); ?><?php } ?></td>
                        <td class="text-center">
                            <?php
                            // Del works only from this partner's branch, for those who may change records,
                            // and when the record itself may be deleted; otherwise the button is greyed out.
                            $delete_reason = !$can_pay ? 'Delete from this partner\'s own branch.' : (string)($row['delete_reason'] ?? '');
                            if (!empty($row['settlement_id']) && $can_pay) { ?>
                                <form method="post" class="d-inline" onsubmit="return confirm('Undo settlement <?= htmlspecialchars($row['ref']); ?>? Both dues come back as they were.');">
                                    <input type="hidden" name="action" value="settle_undo">
                                    <input type="hidden" name="settlement_id" value="<?= (int)$row['settlement_id']; ?>">
                                    <button type="submit" class="btn btn-outline-dark btn-sm" title="Undo this settlement">Undo</button>
                                </form>
                            <?php } elseif (!empty($row['discount_id']) && $can_pay) { ?>
                                <form method="post" class="d-inline" onsubmit="return confirm('Undo discount <?= htmlspecialchars($row['ref']); ?>? The amount is due again.');">
                                    <input type="hidden" name="action" value="discount_undo">
                                    <input type="hidden" name="discount_id" value="<?= (int)$row['discount_id']; ?>">
                                    <button type="submit" class="btn btn-outline-danger btn-sm" title="Undo this discount">Undo</button>
                                </form>
                            <?php } else {
                                // Edit: invoices and purchases on their own edit pages; receipts and the opening due here.
                                $receipt_no = (string)($row['receipt_no'] ?? '');
                                // Return: the products of this invoice back (Sales Return), as on Sales → Sales Return.
                                if ($can_pay && ($row['return_url'] ?? '') !== '') { ?>
                                <a href="<?= htmlspecialchars($row['return_url']); ?>" class="btn btn-warning btn-sm mb-1" title="Return products of this invoice (Sales Return)">Return</a>
                                <?php }
                                if ($can_pay && ($row['edit_url'] ?? '') !== '') { ?>
                                <a href="<?= htmlspecialchars($row['edit_url']); ?>" class="btn btn-info btn-sm mb-1" title="Edit">Edit</a>
                                <?php } elseif ($can_pay && $receipt_no !== '' && isset($receipt_info[$receipt_no])) { ?>
                                <button type="button" class="btn btn-info btn-sm mb-1 partner-receipt-edit" title="Edit this receipt" data-receipt="<?= htmlspecialchars($receipt_no); ?>" data-amount="<?= number_format($receipt_info[$receipt_no]['amount'], 2, '.', ''); ?>" data-discount="<?= number_format($receipt_info[$receipt_no]['discount'], 2, '.', ''); ?>" data-wallet="<?= (int)$receipt_info[$receipt_no]['wallet_id']; ?>">Edit</button>
                                <?php } elseif ($can_pay && !empty($row['payline_id'])) { ?>
                                <button type="button" class="btn btn-info btn-sm mb-1 partner-payline-edit" title="Edit this payment" data-id="<?= (int)$row['payline_id']; ?>" data-amount="<?= number_format(-(float)$row['they_owe'], 2, '.', ''); ?>">Edit</button>
                                <?php } elseif ($can_pay && !empty($row['opening_id'])) { ?>
                                <button type="button" class="btn btn-info btn-sm mb-1 partner-opening-edit" title="Edit the opening due" data-id="<?= (int)$row['opening_id']; ?>" data-amount="<?= number_format((float)$row['they_owe'], 2, '.', ''); ?>" data-paid="<?= number_format((float)($row['opening_paid'] ?? 0), 2, '.', ''); ?>">Edit</button>
                                <?php }
                                if ($delete_reason === '' && $receipt_no !== '') { ?>
                                <form method="post" class="d-inline" onsubmit="return confirm('Delete receipt <?= htmlspecialchars($receipt_no); ?><?= isset($receipt_info[$receipt_no]) ? ' (BDT ' . number_format($receipt_info[$receipt_no]['amount'], 2) . ')' : ''; ?>? Every line of this receipt is removed, the due comes back and the wallet goes down.');">
                                    <input type="hidden" name="action" value="receipt_delete">
                                    <input type="hidden" name="receipt_no" value="<?= htmlspecialchars($receipt_no); ?>">
                                    <button type="submit" class="btn btn-danger btn-sm mb-1" title="Delete this receipt">Del</button>
                                </form>
                                <?php } elseif ($delete_reason === '' && !empty($row['payline_id'])) { ?>
                                <form method="post" class="d-inline" onsubmit="return confirm('Delete this payment (BDT <?= number_format(-(float)$row['they_owe'], 2); ?>)? It counts as not received: the due comes back and the wallet goes down.');">
                                    <input type="hidden" name="action" value="payline_delete">
                                    <input type="hidden" name="payment_id" value="<?= (int)$row['payline_id']; ?>">
                                    <button type="submit" class="btn btn-danger btn-sm mb-1" title="Delete this payment">Del</button>
                                </form>
                                <?php } elseif ($delete_reason === '' && !empty($row['opening_id'])) { ?>
                                <form method="post" class="d-inline" onsubmit="return confirm('Delete this opening due (BDT <?= number_format((float)$row['they_owe'], 2); ?>)?');">
                                    <input type="hidden" name="action" value="opening_delete">
                                    <input type="hidden" name="opening_id" value="<?= (int)$row['opening_id']; ?>">
                                    <button type="submit" class="btn btn-danger btn-sm mb-1" title="Delete the opening due">Del</button>
                                </form>
                                <?php } elseif ($delete_reason === '' && ($row['delete_url'] ?? '') !== '') { ?>
                                <a href="<?= htmlspecialchars($row['delete_url']); ?>" class="btn btn-danger btn-sm mb-1" title="Delete" onclick="return confirm('Delete this <?= htmlspecialchars(strtolower($row['type'])); ?> entry (<?= htmlspecialchars($row['ref']); ?>)? Stock and wallet balances are reversed.');">Del</a>
                            <?php } else { ?>
                                <?php // Kept active: a click tells why this one cannot be changed (stock already sold, a settlement, another branch). ?>
                                <?php if (empty($row['edit_url']) && $receipt_no === '' && empty($row['opening_id'])) { ?><button type="button" class="btn btn-info btn-sm mb-1 partner-locked" data-reason="<?= htmlspecialchars($delete_reason !== '' ? $delete_reason : 'This entry cannot be changed.'); ?>">Edit</button><?php } ?>
                                <button type="button" class="btn btn-danger btn-sm mb-1 partner-locked" data-reason="<?= htmlspecialchars($delete_reason !== '' ? $delete_reason : 'This entry cannot be deleted.'); ?>">Del</button>
                            <?php } } ?>
                        </td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-header py-2"><h3 class="card-title"><i class="fas fa-chart-line mr-2"></i>Profit on Products Brought from Them</h3></div>
    <div class="card-body">
        <table id="partner-profit" class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th class="ledger-date">Date</th>
                    <th style="width:1%">Invoice No</th>
                    <th>Product</th>
                    <th class="amount">Qty</th>
                    <th class="amount">Sold For</th>
                    <th class="amount">Cost</th>
                    <th class="amount">Profit</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($profit_rows as $row) { ?>
                    <tr>
                        <td class="ledger-date" data-order="<?= htmlspecialchars($row['invoice_date']); ?>"><?= htmlspecialchars(app_date($row['invoice_date'])); ?></td>
                        <td class="text-nowrap"><a href="view_invoice.php?id=<?= (int)$row['invoice_id']; ?>"><?= htmlspecialchars($row['invoice_no']); ?></a></td>
                        <td><?= htmlspecialchars($row['product_name'] . ($row['variant_name'] !== '' && $row['variant_name'] !== null ? ' (' . $row['variant_name'] . ')' : '')); ?></td>
                        <td class="amount"><?= number_format((float)$row['quantity'], 0); ?></td>
                        <td class="amount"><?= number_format($row['sale'], 2); ?></td>
                        <td class="amount"><?= number_format($row['cost'], 2); ?></td>
                        <td class="amount <?= $row['profit'] < 0 ? 'text-danger' : 'text-success'; ?>"><?= number_format($row['profit'], 2); ?></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($share_url !== '') { ?>
<div class="modal fade" id="partner-share-modal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header py-2"><h5 class="modal-title"><i class="fas fa-share-alt mr-1"></i>Ledger Link: <?= htmlspecialchars($partner['name']); ?></h5><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>
            <div class="modal-body">
                <p class="small text-muted mb-2">Send this link to the partner. It opens their ledger with the latest entries, and they can print it. No login or password is needed, so share it only with this partner.</p>
                <div class="input-group">
                    <input type="text" id="partner_share_url" class="form-control" readonly value="<?= htmlspecialchars($share_url); ?>">
                    <div class="input-group-append"><button type="button" class="btn btn-primary" id="partner_share_copy"><i class="fas fa-copy mr-1"></i>Copy</button></div>
                </div>
                <div class="mt-3">
                    <a href="<?= htmlspecialchars($share_url); ?>" class="btn btn-outline-secondary btn-sm" target="_blank" rel="noopener"><i class="fas fa-external-link-alt mr-1"></i>Open</a>
                    <a href="https://wa.me/?text=<?= rawurlencode('Your ledger with us: ' . $share_url); ?>" class="btn btn-outline-success btn-sm" target="_blank" rel="noopener"><i class="fab fa-whatsapp mr-1"></i>WhatsApp</a>
                </div>
                <?php if (manager_can_modify()) { ?>
                <div class="custom-control custom-switch mt-3">
                    <input type="checkbox" class="custom-control-input" id="partner_share_totals" <?= $share_hide_totals ? '' : 'checked'; ?>>
                    <label class="custom-control-label" for="partner_share_totals">Show "Brought / Given / Paid / Received" on the link</label>
                    <small class="d-block text-muted" id="partner_share_totals_note">Off: the partner sees only the Balance above the entries.</small>
                </div>
                <?php } ?>
            </div>
            <?php if (manager_can_modify()) { ?>
            <form method="post" class="modal-footer py-2 justify-content-between" onsubmit="return confirm('Make a new link? The old link will stop opening.');">
                <input type="hidden" name="action" value="share_renew">
                <small class="text-muted">Link sent to the wrong person?</small>
                <button type="submit" class="btn btn-outline-danger btn-sm"><i class="fas fa-sync-alt mr-1"></i>New Link</button>
            </form>
            <?php } ?>
        </div>
    </div>
</div>
<?php } ?>
<?php if ($can_pay) { ?>
<div class="modal fade" id="partner-receipt-modal" tabindex="-1" role="dialog" aria-labelledby="partner-receipt-title">
    <div class="modal-dialog" role="document">
        <form method="post" action="payment_save.php" class="modal-content" autocomplete="off">
            <div class="modal-header py-2"><h5 class="modal-title" id="partner-receipt-title">Edit receipt <span></span></h5><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>
            <div class="modal-body">
                <input type="hidden" name="payment_mode" value="customer">
                <input type="hidden" name="customer_id" value="<?= (int)$partner['customer_id']; ?>">
                <input type="hidden" name="return_to" value="partner">
                <input type="hidden" name="partner_id" value="<?= (int)$partner_id; ?>">
                <input type="hidden" name="replace_receipt">
                <div class="form-row">
                    <div class="form-group col-7 mb-2"><label class="mb-1" for="partner-receipt-amount">Amount</label><input type="number" step="0.01" min="0.01" name="amount" id="partner-receipt-amount" class="form-control" required></div>
                    <div class="form-group col-5 mb-2"><label class="mb-1" for="partner-receipt-discount">Discount</label><input type="number" step="0.01" min="0" name="discount" id="partner-receipt-discount" class="form-control" placeholder="0.00"></div>
                </div>
                <div class="form-group mb-2"><label class="mb-1" for="partner-receipt-wallet">Receive To Wallet</label>
                    <select name="receive_wallet_id" id="partner-receipt-wallet" class="form-control" required>
                        <option value="">Select wallet</option>
                        <?php foreach ($wallets as $wallet) { ?><option value="<?= (int)$wallet['id']; ?>"><?= htmlspecialchars($wallet['wallet_name']); ?></option><?php } ?>
                    </select>
                </div>
                <div class="form-group mb-2"><label class="mb-1" for="partner-receipt-note">Note</label><input type="text" name="note" id="partner-receipt-note" class="form-control" maxlength="255"></div>
                <small class="text-muted">The receipt keeps its number and date. The new amount clears what this partner owes you, oldest first.</small>
            </div>
            <div class="modal-footer py-2"><button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success btn-sm"><i class="fas fa-check mr-1"></i>Update Receipt</button></div>
        </form>
    </div>
</div>
<div class="modal fade" id="partner-opening-modal" tabindex="-1" role="dialog" aria-labelledby="partner-opening-title">
    <div class="modal-dialog modal-sm" role="document">
        <form method="post" class="modal-content" autocomplete="off">
            <div class="modal-header py-2"><h5 class="modal-title" id="partner-opening-title">Edit opening due</h5><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>
            <div class="modal-body">
                <input type="hidden" name="action" value="opening_edit">
                <input type="hidden" name="opening_id">
                <div class="form-group mb-2"><label class="mb-1" for="partner-opening-amount">Amount</label><input type="number" step="0.01" min="0.01" name="amount" id="partner-opening-amount" class="form-control" required></div>
                <small class="text-muted partner-opening-paid"></small>
            </div>
            <div class="modal-footer py-2"><button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success btn-sm"><i class="fas fa-check mr-1"></i>Update</button></div>
        </form>
    </div>
</div>
<div class="modal fade" id="partner-payline-modal" tabindex="-1" role="dialog" aria-labelledby="partner-payline-title">
    <div class="modal-dialog modal-sm" role="document">
        <form method="post" class="modal-content" autocomplete="off">
            <div class="modal-header py-2"><h5 class="modal-title" id="partner-payline-title">Edit payment</h5><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>
            <div class="modal-body">
                <input type="hidden" name="action" value="payline_edit">
                <input type="hidden" name="payment_id">
                <div class="form-group mb-2"><label class="mb-1" for="partner-payline-amount">Amount received</label><input type="number" step="0.01" min="0.01" name="amount" id="partner-payline-amount" class="form-control" required></div>
                <small class="text-muted">Less than before: the rest is due again and leaves the wallet. More: it comes into the wallet and pays more of the due.</small>
            </div>
            <div class="modal-footer py-2"><button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success btn-sm"><i class="fas fa-check mr-1"></i>Update</button></div>
        </form>
    </div>
</div>
<?php } ?>

<?php
$page_script = '<style>#partner-ledger th,#partner-ledger td{width:auto}#partner-ledger td{white-space:normal;word-break:break-word}#partner-ledger .amount{text-align:right}#partner-ledger th.ledger-ref,#partner-ledger td.ledger-ref{white-space:nowrap;word-break:normal}</style><script>$(function(){
    // Pay, Receive, Bring and Give: opening one form closes the others.
    var partnerBoxes = $("#partner-pay-box, #partner-receive-box, #partner-bring-box, #partner-give-box, #partner-settle-box");
    partnerBoxes.on("show.bs.collapse", function (event) { if (event.target !== this) return; partnerBoxes.not(this).filter(".show").collapse("hide"); });
    $("#partner_share_totals").on("change", function () { var box = this, note = $("#partner_share_totals_note"), keep = note.text(); var data = new FormData(); data.append("action", "share_totals"); data.append("show", box.checked ? "1" : "0"); data.append("stock_csrf", ' . json_encode(stock_csrf_token()) . '); box.disabled = true; fetch(location.href, {method: "POST", body: data, credentials: "same-origin"}).then(function (r) { return r.json(); }).then(function (d) { if (!d.success) throw new Error(d.message); note.attr("class", "d-block text-success").text("Saved. The link now " + (box.checked ? "shows" : "hides") + " this line."); }).catch(function (e) { box.checked = !box.checked; note.attr("class", "d-block text-danger").text(e.message || "Could not save."); }).finally(function () { box.disabled = false; setTimeout(function () { note.attr("class", "d-block text-muted").text(keep); }, 4000); }); });
    $("#partner_share_copy").on("click", function () { var input = document.getElementById("partner_share_url"), btn = $(this); input.select(); var done = function () { btn.html("<i class=\\"fas fa-check mr-1\\"></i>Copied"); }; if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(input.value).then(done, function () { document.execCommand("copy"); done(); }); } else { document.execCommand("copy"); done(); } });
    ' . ($share_open ? '$("#partner-share-modal").modal("show");' : '') . '
    // Edit a receipt: up to what they owe now plus this receipt itself.
    var theyOwe = ' . json_encode(round((float)$balance['they_owe'], 2)) . ';
    $(document).on("click", ".partner-receipt-edit", function () {
        var modal = $("#partner-receipt-modal"), amount = parseFloat($(this).data("amount")) || 0, discount = parseFloat($(this).data("discount")) || 0;
        modal.find(".modal-title span").text($(this).data("receipt"));
        modal.find("[name=replace_receipt]").val($(this).data("receipt"));
        modal.find("[name=amount]").val(amount.toFixed(2)).attr("max", (Math.max(theyOwe, 0) + amount + discount).toFixed(2));
        modal.find("[name=discount]").val(discount > 0 ? discount.toFixed(2) : "");
        modal.find("[name=receive_wallet_id]").val(String($(this).data("wallet") || ""));
        modal.modal("show");
    });
    // Discount on Receive / Pay: the amount follows it (what is owed − discount), as the two
    // together clear the due.
    $(document).on("input", ".partner-disc", function () {
        var owe = parseFloat($(this).data("owe")) || 0, disc = Math.max(0, parseFloat(this.value) || 0);
        if (disc > owe) { disc = owe; this.value = owe.toFixed(2); }
        $(this).closest("form").find(".partner-disc-amount").val(Math.max(owe - disc, 0).toFixed(2)).attr("max", Math.max(owe - disc, 0).toFixed(2));
    });
    // Edit the opening due: not below what is already received against it.
    $(document).on("click", ".partner-opening-edit", function () {
        var modal = $("#partner-opening-modal"), paid = parseFloat($(this).data("paid")) || 0;
        modal.find("[name=opening_id]").val($(this).data("id"));
        modal.find("[name=amount]").val((parseFloat($(this).data("amount")) || 0).toFixed(2)).attr("min", Math.max(paid, 0.01).toFixed(2));
        modal.find(".partner-opening-paid").text(paid > 0 ? "Already received against it: " + paid.toFixed(2) + ". It cannot be less than that." : "");
        modal.modal("show");
    });
    $(document).on("click", ".partner-payline-edit", function () {
        var modal = $("#partner-payline-modal");
        modal.find("[name=payment_id]").val($(this).data("id"));
        modal.find("[name=amount]").val((parseFloat($(this).data("amount")) || 0).toFixed(2));
        modal.modal("show");
    });
    // Entries that cannot be changed: the button says why.
    $(document).on("click", ".partner-locked", function () { alert($(this).data("reason")); });
});
$(function(){ if (!$.fn.DataTable) return;
    var ledger = $("#partner-ledger").DataTable({order: [[0, "desc"]], autoWidth: false, pageLength: 25, columnDefs: [{targets: -1, orderable: false, searchable: false}], language: {emptyTable: "Nothing with this partner yet."},
        dom: "<\"row align-items-center\"<\"col-sm-4\"l><\"col-sm-4 text-center ledger-type-slot\"><\"col-sm-4\"f>>rt<\"row\"<\"col-sm-5\"i><\"col-sm-7\"p>>"});
    // Type filter between Show and Search: only Brought, Paid, Given, Received or Opening Due rows.
    var typeFilter = $("<select class=\"form-control form-control-sm d-inline-block w-auto\"><option value=\"\">All types</option></select>");
    ["Brought", "Paid", "Given", "Received", "Opening Due", "Opening Advance", "Advance Refund", "Settled"].forEach(function (type) { typeFilter.append($("<option>").val(type).text(type)); });
    $(".ledger-type-slot").append($("<label class=\"mb-0\">Type: </label>").append(typeFilter));
    typeFilter.on("change", function () { var type = this.value; ledger.column(1).search(type ? "^" + $.fn.dataTable.util.escapeRegex(type) + "$" : "", true, false).draw();
        // Print follows the chosen type.
        $("#ledger-print").attr("href", "partner_ledger_print.php?id=' . (int)$partner_id . '" + (type ? "&type=" + encodeURIComponent(type) : "")); });
    $("#partner-profit").DataTable({order: [[0, "desc"]], autoWidth: false, language: {emptyTable: "None of their products has been sold yet."}});
});</script>';
// Model (Bring / Give Product): type to search. Select2 changes only tell jQuery, so a real change
// event is sent on for the page's own listeners (they fill the Product box with that model's products).
$page_script = ($page_script ?? '') . '<script>$(function(){ if (!$.fn.select2) return; $("#bring_model, #give_model").each(function(){ var box = this; $(box).select2({theme: "bootstrap4", width: "100%"}).on("select2:select select2:clear", function(){ box.dispatchEvent(new Event("change")); }); }); });</script>';
require_once '../includes/footer.php';
?>
