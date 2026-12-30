<?php
// Sales → Credit Note (admin; Inventory & Sales and Fashion Retail): a customer brings back some of
// the products they bought. Pick the customer, then products from everything they bought (all
// their invoices); enter how many and the price (the sale price shows, it can be changed). The
// stock goes into the branch chosen here and the money is paid from a wallet of that branch.
// Saved through the Sales Return engine (includes/sales_return_helper.php): one return with its
// credit note, so the stock, the customer ledger, sales and reports stay right, and it is listed
// under Sales Return (its print is the Sales Return print).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/sales_return_helper.php';
require_once '../includes/product_category_helper.php';

$cid = (int)$_SESSION['user_id'];
if (!is_admin_user() || is_super_admin_user() || !sales_return_enabled($conn, $cid)) {
    header('Location: ' . app_path('dashboard.php?error=Permission denied'));
    exit;
}
// Schema work before any transaction: CREATE/ALTER TABLE would commit it.
sales_return_schema($conn);
if (empty($_SESSION['credit_note_csrf'])) $_SESSION['credit_note_csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['credit_note_csrf'];
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

// Everything the customer bought that can still be returned: one row per invoice line, with the
// price per unit they paid (an invoice discount lowers it in the same ratio, as Sales Return does).
function credit_note_lines($conn, $company_id, $customer_id, $for_update = false)
{
    $rows = sales_refund_query(
        $conn,
        "SELECT ii.id, ii.invoice_id, ii.product_id, ii.variant_name, ii.quantity, ii.total_price,
                i.invoice_no, i.invoice_date, i.total_amount,
                p.product_name, p.sku,
                (SELECT COALESCE(SUM(x.total_price),0) FROM invoice_items x WHERE x.invoice_id=i.id) AS subtotal,
                COALESCE((SELECT SUM(ri.quantity) FROM sales_refund_items ri JOIN sales_refunds r ON r.id=ri.refund_id
                          WHERE ri.invoice_item_id=ii.id AND r.user_id=i.user_id), 0) AS returned_qty
         FROM invoices i
         JOIN invoice_items ii ON ii.invoice_id=i.id
         LEFT JOIN products p ON p.id=ii.product_id
         WHERE i.user_id=? AND i.customer_id=? AND i.accounting_status='posted' AND i.total_amount>0
           AND COALESCE(i.created_by_type,'')<>'sales_refund' AND ii.quantity>0 AND ii.unit_price>0 AND ii.product_id>0
         ORDER BY i.invoice_date DESC, i.id DESC, ii.id ASC" . ($for_update ? ' FOR UPDATE' : ''),
        'ii',
        [(int)$company_id, (int)$customer_id]
    )->get_result()->fetch_all(MYSQLI_ASSOC);
    $lines = [];
    foreach ($rows as $row) {
        $sold = (int)$row['quantity'];
        $left = max(0, $sold - (int)$row['returned_qty']);
        if ($left <= 0) continue;
        $ratio = (float)$row['subtotal'] > 0 ? min(1.0, max(0.0, (float)$row['total_amount'] / (float)$row['subtotal'])) : 1.0;
        $row['returnable_qty'] = $left;
        $row['paid_unit_price'] = round(((float)$row['total_price'] / max(1, $sold)) * $ratio, 2);
        $lines[] = $row;
    }
    return $lines;
}

// The lines grouped by product + variant (newest invoice first in each group).
function credit_note_products(array $lines)
{
    $products = [];
    foreach ($lines as $line) {
        $key = (int)$line['product_id'] . '|' . (string)$line['variant_name'];
        if (!isset($products[$key])) {
            $products[$key] = [
                'key' => $key,
                'name' => sales_return_line_label($line),
                'sku' => (string)($line['sku'] ?? ''),
                'returnable' => 0,
                // The sale price: what they paid per unit on their latest invoice of it.
                'price' => (float)$line['paid_unit_price'],
                'invoices' => [],
            ];
        }
        $products[$key]['returnable'] += (int)$line['returnable_qty'];
        $products[$key]['invoices'][$line['invoice_no']] = true;
    }
    foreach ($products as &$product) $product['invoices'] = array_keys($product['invoices']);
    unset($product);
    return $products;
}

// Free Mode (products sold without an invoice): turned on with the company admin's password each
// time; the unlock is kept for this page until the credit note is saved (or 2 hours).
require_once '../includes/product_hide_helper.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'free_unlock') {
    header('Content-Type: application/json');
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) { echo json_encode(['ok' => false, 'message' => 'The page expired. Reload it.']); exit; }
    if (!product_hide_password_ok($conn, $cid, (string)($_POST['password'] ?? ''))) { echo json_encode(['ok' => false, 'message' => 'Wrong admin password.']); exit; }
    $_SESSION['credit_note_free_at'] = time();
    echo json_encode(['ok' => true]);
    exit;
}
$free_unlocked = static fn() => !empty($_SESSION['credit_note_free_at']) && time() - (int)$_SESSION['credit_note_free_at'] < 7200;

// History → Del: the return is undone and removed (stock, wallet and dues back as they were).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_return') {
    $back = 'credit_note.php' . ((int)($_POST['customer_id'] ?? 0) > 0 ? '?customer_id=' . (int)$_POST['customer_id'] : '');
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $_SESSION['credit_note_error'] = 'The page expired. Please try again.';
        header('Location: ' . $back);
        exit;
    }
    $conn->begin_transaction();
    try {
        $deleted_no = sales_return_delete($conn, $cid, (int)($_POST['refund_id'] ?? 0));
        $conn->commit();
        $_SESSION['credit_note_flash'] = 'Credit note ' . $deleted_no . ' deleted: its stock, money and dues are back as before.';
    } catch (Throwable $e) {
        $conn->rollback();
        if (!($e instanceof RuntimeException)) error_log($e->getMessage());
        $_SESSION['credit_note_error'] = $e instanceof RuntimeException ? $e->getMessage() : 'The credit note could not be deleted. Nothing was changed.';
    }
    header('Location: ' . $back);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $customer_id = (int)($_POST['customer_id'] ?? 0);
    $back = 'credit_note.php?customer_id=' . $customer_id;
    $fail = static function ($message) use ($back) {
        $_SESSION['credit_note_error'] = $message;
        header('Location: ' . $back);
        exit;
    };
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) $fail('The page expired. Please try again.');
    $branch_id = (int)($_POST['branch_id'] ?? 0);
    // Pay from: Keep as Advance (the default: used against the customer's next purchase) or a wallet.
    $keep_advance = (string)($_POST['wallet_id'] ?? '') === 'advance';
    $wallet_id = $keep_advance ? 0 : (int)($_POST['wallet_id'] ?? 0);
    $note = (string)($_POST['note'] ?? '');
    $qtys = (array)($_POST['qty'] ?? []);
    $prices = (array)($_POST['price'] ?? []);

    $customer = sales_refund_query($conn, 'SELECT id, customer_name FROM customers WHERE id=? AND user_id=? LIMIT 1', 'ii', [$customer_id, $cid])->get_result()->fetch_assoc();
    if (!$customer) $fail('Select a customer.');
    $branch_ok = sales_refund_query($conn, 'SELECT id FROM branches WHERE id=? AND user_id=? LIMIT 1', 'ii', [$branch_id, $cid])->get_result()->fetch_assoc();
    if (!$branch_ok) $fail('Select the branch the stock goes into.');
    if (!$keep_advance && $wallet_id <= 0) $fail('Select the wallet the money is paid from.');
    $GLOBALS['stock_wallet_branch_id'] = $branch_id;

    $free_mode = (string)($_POST['free_mode'] ?? '') === '1';
    if ($free_mode && !$free_unlocked()) $fail('Free Mode needs the admin password again. Turn it on and try again.');
    $conn->begin_transaction();
    try {
        if ($free_mode) {
            // Any product of the company, the quantity and price typed (the price is also the stock's cost).
            $free_lines = [];
            foreach ($qtys as $key => $qty) {
                $qty = filter_var($qty, FILTER_VALIDATE_INT);
                if ($qty === 0 || $qty === null) continue;
                if ($qty === false || $qty < 0) throw new RuntimeException('Return quantity must be a whole positive number.');
                [$pid, $variant] = array_pad(explode('|', (string)$key, 2), 2, '');
                $pid = (int)$pid;
                $price = round((float)($prices[$key] ?? -1), 2);
                if ($price < 0) throw new RuntimeException('Enter the price of every product returned.');
                $product_ok = sales_refund_query($conn, "SELECT p.id FROM products p JOIN product_categories c ON c.id=p.category_id WHERE p.id=? AND p.user_id=? AND c.category_type='stock_product' LIMIT 1", 'ii', [$pid, $cid])->get_result()->fetch_assoc();
                if (!$product_ok || !product_variant_is_valid($conn, $pid, $cid, $variant)) throw new RuntimeException('One of the products was not found.');
                $free_lines[] = ['product_id' => $pid, 'variant_name' => $variant, 'qty' => $qty, 'price' => $price];
            }
            if (!$free_lines) throw new RuntimeException('Enter a quantity for at least one product to return.');
            $actor_id = (int)($_SESSION['login_user_id'] ?? $cid);
            $actor_name = trim((string)($_SESSION['login_name'] ?? ''));
            $return = sales_return_create_free($conn, $cid, $branch_id, $customer, $free_lines, $actor_id, $actor_name, $note);
            $free_invoice = ['id' => $return['credit_id'], 'customer_id' => $customer_id, 'invoice_no' => $return['number']];
            sales_return_settle($conn, $cid, $branch_id, $free_invoice, $return, $keep_advance
                ? ['cash' => 0, 'wallet_id' => 0, 'due' => 0, 'advance' => $return['value'], 'exchange' => 0]
                : ['cash' => $return['value'], 'wallet_id' => $wallet_id, 'due' => 0, 'advance' => 0, 'exchange' => 0]);
            $conn->commit();
            unset($_SESSION['credit_note_free_at']);
            header('Location: sales_return_print.php?id=' . (int)$return['id']);
            exit;
        }
        // Each product's quantity is taken from the customer's invoices, newest first.
        $lines = credit_note_lines($conn, $cid, $customer_id, true);
        $by_invoice = [];
        $price_of = [];
        $any = false;
        foreach ($qtys as $key => $qty) {
            $key = (string)$key;
            $qty = filter_var($qty, FILTER_VALIDATE_INT);
            if ($qty === 0 || $qty === null) continue;
            if ($qty === false || $qty < 0) throw new RuntimeException('Return quantity must be a whole positive number.');
            $price = round((float)($prices[$key] ?? -1), 2);
            if ($price < 0) throw new RuntimeException('Enter the price of every product returned.');
            $left = $qty;
            foreach ($lines as $line) {
                if ($left <= 0) break;
                if ((int)$line['product_id'] . '|' . (string)$line['variant_name'] !== $key) continue;
                $take = min($left, (int)$line['returnable_qty']);
                $by_invoice[(int)$line['invoice_id']][(int)$line['id']] = $take;
                $price_of[(int)$line['id']] = $price;
                $left -= $take;
            }
            if ($left > 0) throw new RuntimeException('Return quantity is more than the customer bought (or has left to return) of one of the products.');
            $any = true;
        }
        if (!$any) throw new RuntimeException('Enter a quantity for at least one product to return.');

        // One pick holding the lines of every invoice involved, at the prices entered here.
        $pick_lines = [];
        $main_invoice = null;
        foreach ($by_invoice as $invoice_id => $item_qty) {
            $invoice = sales_return_fetch_invoice($conn, $cid, $invoice_id);
            if (($reason = sales_return_block_reason($invoice)) !== '') throw new RuntimeException(($invoice['invoice_no'] ?? 'Invoice') . ': ' . $reason);
            if (!$main_invoice) $main_invoice = $invoice; // the newest invoice
            $pick = sales_return_pick($conn, $invoice, $item_qty, []);
            foreach ($pick['lines'] as $row) {
                $price = $price_of[(int)$row['line']['id']];
                $row['line']['refund_unit_price'] = $price;
                $row['total'] = round($row['qty'] * $price, 2);
                $pick_lines[] = $row;
            }
        }
        $total = round(array_sum(array_column($pick_lines, 'total')), 2);
        if ($total <= 0) throw new RuntimeException('The return total must be more than 0.');

        $actor_id = (int)($_SESSION['login_user_id'] ?? $cid);
        $actor_name = trim((string)($_SESSION['login_name'] ?? ''));
        $return = sales_return_create($conn, $cid, $branch_id, $main_invoice, ['lines' => $pick_lines, 'total' => $total], $actor_id, $actor_name, $note);
        // The whole value is kept as the customer's advance, or paid back in cash from the chosen wallet.
        sales_return_settle($conn, $cid, $branch_id, $main_invoice, $return, $keep_advance
            ? ['cash' => 0, 'wallet_id' => 0, 'due' => 0, 'advance' => $total, 'exchange' => 0]
            : ['cash' => $total, 'wallet_id' => $wallet_id, 'due' => 0, 'advance' => 0, 'exchange' => 0]);
        $conn->commit();
        header('Location: sales_return_print.php?id=' . (int)$return['id']);
        exit;
    } catch (Throwable $e) {
        $conn->rollback();
        if (!($e instanceof RuntimeException)) error_log($e->getMessage());
        $fail($e instanceof RuntimeException ? $e->getMessage() : 'The credit note could not be saved. Nothing was changed. Please try again.');
    }
}

$customers = sales_refund_query($conn, 'SELECT id, customer_name, customer_code, phone FROM customers WHERE user_id=? ORDER BY customer_name ASC', 'i', [$cid])->get_result()->fetch_all(MYSQLI_ASSOC);
$customer_id = (int)($_GET['customer_id'] ?? 0);
$customer = null;
foreach ($customers as $c) if ((int)$c['id'] === $customer_id) { $customer = $c; break; }
$products = $customer ? credit_note_products(credit_note_lines($conn, $cid, $customer_id)) : [];
// Free Mode: every stock product (each variant on its own), its purchase price as the price to start with.
$free_products = [];
if ($customer) {
    $free_variants = product_variant_names_by_product($conn, $cid);
    $free_rows = sales_refund_query($conn, "SELECT p.id, p.product_name, p.sku, p.purchase_price FROM products p JOIN product_categories c ON c.id=p.category_id WHERE p.user_id=? AND p.status='active' AND c.category_type='stock_product' ORDER BY p.product_name", 'i', [$cid])->get_result()->fetch_all(MYSQLI_ASSOC);
    foreach ($free_rows as $fp) {
        foreach (($free_variants[(int)$fp['id']] ?? []) ?: [''] as $fv) {
            $free_products[(int)$fp['id'] . '|' . $fv] = ['key' => (int)$fp['id'] . '|' . $fv, 'name' => $fp['product_name'] . ($fv !== '' ? ' (' . $fv . ')' : ''), 'sku' => (string)$fp['sku'], 'price' => round((float)$fp['purchase_price'], 2)];
        }
    }
}
$branches = sales_refund_query($conn, 'SELECT id, branch_name, is_head_office FROM branches WHERE user_id=? ORDER BY is_head_office DESC, branch_name ASC', 'i', [$cid])->get_result()->fetch_all(MYSQLI_ASSOC);
$wallets = sales_refund_query($conn, "SELECT id, wallet_name, balance, branch_id FROM wallets WHERE user_id=? AND status='active' AND is_system<>2 ORDER BY is_system DESC, wallet_name", 'i', [$cid])->get_result()->fetch_all(MYSQLI_ASSOC);
$default_branch = (int)selected_branch_id($conn, false);
if ($default_branch <= 0 && $branches) $default_branch = (int)$branches[0]['id'];
// History: the last 10 credit notes (every Sales Return carries one), of the chosen customer when
// one is chosen, in the branch picked at the top (all branches when none).
$cn_branch_scope = (int)selected_branch_id($conn, false);
$history = sales_refund_query(
    $conn,
    'SELECT r.id, r.created_at, r.amount, r.return_value, r.advance_amount, r.due_adjusted, r.invoice_id, r.reason, r.free_mode,
            i.invoice_no, i.customer_name, c.customer_code, w.wallet_name, cn.invoice_no AS credit_no, b.branch_name
     FROM sales_refunds r
     LEFT JOIN invoices i ON i.id=r.invoice_id
     LEFT JOIN customers c ON c.id=i.customer_id AND c.user_id=r.user_id
     LEFT JOIN wallets w ON w.id=r.wallet_id
     LEFT JOIN invoices cn ON cn.id=r.credit_invoice_id
     LEFT JOIN branches b ON b.id=r.branch_id
     WHERE r.user_id=?' . ($cn_branch_scope > 0 ? ' AND r.branch_id=' . $cn_branch_scope : '') . ($customer ? ' AND i.customer_id=' . (int)$customer_id : '') . '
     ORDER BY r.id DESC LIMIT 10',
    'i',
    [$cid]
)->get_result()->fetch_all(MYSQLI_ASSOC);
$error = (string)($_SESSION['credit_note_error'] ?? '');
$flash = (string)($_SESSION['credit_note_flash'] ?? '');
unset($_SESSION['credit_note_error'], $_SESSION['credit_note_flash']);
// Edit / Del of each history row: allowed, or the reason why not (shown on the greyed button).
foreach ($history as &$history_row) {
    $full = sales_return_get($conn, $cid, (int)$history_row['id']);
    $history_row['edit_block'] = sales_return_edit_block_reason($conn, $cid, $full);
    $history_row['delete_block'] = sales_return_delete_block_reason($conn, $cid, $full);
}
unset($history_row);

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<style>
#cn-lines td,#cn-lines th{vertical-align:middle}
#cn-lines input.cn-qty{max-width:110px}#cn-lines input.cn-price{max-width:140px}
.cn-meta{color:#6c757d;font-size:.82em}
.cn-total{font-size:1.25rem;font-weight:700;color:#c62828}
#cn-history-card > .card-header{display:flex;align-items:center}
#cn-history-card > .card-header > .tt-filter{margin-left:auto}
#cn-history td,#cn-history th{vertical-align:middle}
#cn-history .cn-actions .btn{min-width:26px}
</style>
<section class="content"><div class="container-fluid">

<?php if ($error !== '') { ?><div class="alert alert-danger"><?= $h($error); ?></div><?php } ?>
<?php if ($flash !== '') { ?><div class="alert alert-success"><i class="fas fa-check-circle mr-1"></i><?= $h($flash); ?></div><?php } ?>

<div class="card card-outline card-danger">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-file-invoice mr-2"></i>Credit Note <small class="text-muted">(customer returns products they bought)</small></h3>
        <div class="card-tools"><a href="sales_return.php" class="btn btn-light btn-sm"><i class="fas fa-list mr-1"></i>All returns</a></div></div>
    <div class="card-body">
        <form method="get" class="form-row align-items-end mb-3">
            <div class="col-md-6"><label class="mb-1">Customer</label>
                <select name="customer_id" id="cn-customer" class="form-control" onchange="this.form.submit()">
                    <option value="">Select customer</option>
                    <?php foreach ($customers as $c) { ?><option value="<?= (int)$c['id']; ?>" <?= (int)$c['id'] === $customer_id ? 'selected' : ''; ?>><?= $h($c['customer_name'] . (trim((string)$c['customer_code']) !== '' ? ' [' . $c['customer_code'] . ']' : '') . (trim((string)$c['phone']) !== '' ? ' [Phone: ' . $c['phone'] . ']' : '')); ?></option><?php } ?>
                </select></div>
            <?php if ($customer) { // Free Mode: products sold without an invoice (admin password each time). ?>
            <div class="col-md-4 mb-1">
                <div class="custom-control custom-switch" title="Return any product (sold without an invoice). Needs the admin password each time.">
                    <input type="checkbox" class="custom-control-input" id="cn-free">
                    <label class="custom-control-label font-weight-bold" for="cn-free">Free Mode <i class="fas fa-lock text-muted ml-1" id="cn-free-lock"></i></label>
                </div>
            </div>
            <?php } ?>
        </form>

        <?php if ($customer) { ?>
            <?php if (!$products) { ?><div class="alert alert-light border" id="cn-nothing">Nothing to return: <?= $h($customer['customer_name']); ?> has no product bought (on a paid invoice) that is not returned yet. Sold without an invoice? Turn on <strong>Free Mode</strong>.</div><?php } ?>
        <form method="post" id="cn-form" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= $h($csrf); ?>">
            <input type="hidden" name="customer_id" value="<?= (int)$customer_id; ?>">
            <input type="hidden" name="free_mode" id="cn-free-mode" value="0">
            <div class="form-row align-items-end mb-2">
                <div class="col-md-6 mb-2"><label class="mb-1" id="cn-product-label" data-normal="Add a product <?= $h($customer['customer_name']); ?> bought">Add a product <?= $h($customer['customer_name']); ?> bought</label>
                    <select id="cn-product" class="form-control"><option value=""></option>
                        <?php foreach ($products as $p) { ?><option value="<?= $h($p['key']); ?>"><?= $h($p['name'] . ($p['sku'] !== '' ? ' [' . $p['sku'] . ']' : '') . ' — can return ' . $p['returnable']); ?></option><?php } ?>
                    </select></div>
            </div>
            <div class="table-responsive">
                <table class="table table-bordered table-sm" id="cn-lines">
                    <thead class="thead-light"><tr><th>Product</th><th class="text-right cn-can" style="width:120px">Can return</th><th style="width:130px">Return Qty</th><th style="width:160px">Price (each)</th><th class="text-right" style="width:140px">Total</th><th style="width:50px"></th></tr></thead>
                    <tbody><tr class="cn-empty"><td colspan="6" class="text-center text-muted">Add the products being returned.</td></tr></tbody>
                    <tfoot><tr><td colspan="4" class="text-right font-weight-bold" id="cn-total-label">Total to pay back</td><td class="text-right cn-total" id="cn-total">0.00</td><td></td></tr></tfoot>
                </table>
            </div>
            <div class="form-row">
                <div class="col-md-3 mb-2"><label class="mb-1">Stock goes into <span class="text-danger">*</span></label>
                    <select name="branch_id" id="cn-branch" class="form-control" required>
                        <?php foreach ($branches as $b) { ?><option value="<?= (int)$b['id']; ?>" <?= (int)$b['id'] === $default_branch ? 'selected' : ''; ?>><?= $h($b['branch_name'] . (!empty($b['is_head_office']) ? ' (Head Office)' : '')); ?></option><?php } ?>
                    </select></div>
                <div class="col-md-3 mb-2"><label class="mb-1">Pay from <span class="text-danger">*</span></label>
                    <select name="wallet_id" id="cn-wallet" class="form-control" required></select>
                    <small class="cn-meta" id="cn-wallet-note"></small></div>
                <div class="col-md-4 mb-2"><label class="mb-1">Note</label><input type="text" name="note" class="form-control" maxlength="500" placeholder="Optional"></div>
                <div class="col-md-2 mb-2 d-flex align-items-end"><button type="submit" class="btn btn-danger btn-block" id="cn-save"><i class="fas fa-save mr-1"></i>Save Credit Note</button></div>
            </div>
            <small class="text-muted">The stock goes back into the branch chosen here and the total is kept as the customer's advance or paid from a wallet of that branch. Saved as a Sales Return with its credit note.</small>
        </form>
        <?php } ?>
    </div>
</div>

<?php // History: the last 10 credit notes; columns can be widened / narrowed and hidden (table tools). ?>
<div class="card card-outline card-secondary" id="cn-history-card">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-history mr-2"></i>History <small class="text-muted">(last 10<?= $customer ? ' of ' . $h($customer['customer_name']) : ''; ?>)</small></h3><span id="cn-history-tools"></span></div>
    <div class="card-body p-0">
        <div class="table-responsive">
        <table class="table table-bordered table-striped table-sm mb-0" id="cn-history" data-table-tools="#cn-history-tools">
            <thead class="thead-light"><tr>
                <th>Credit Note No</th><th>Date</th><th>Invoice No</th><th>Customer</th><th>Branch</th>
                <th class="text-right">Total</th><th class="text-right">Cash Refund</th><th class="text-right">Advance</th><th>Note</th><th>Action</th>
            </tr></thead>
            <tbody>
            <?php if (!$history) { ?><tr><td colspan="10" class="text-center text-muted">No credit note yet.</td></tr><?php } ?>
            <?php foreach ($history as $row) { $value = (float)$row['return_value'] > 0 ? (float)$row['return_value'] : (float)$row['amount']; ?>
                <tr>
                    <td><?= $h($row['credit_no'] ?: ('#' . $row['id'])); ?></td>
                    <td class="text-nowrap"><?= $h(app_date($row['created_at'])); ?></td>
                    <td><?php if (!empty($row['free_mode'])) { ?><span class="badge badge-info">Free Mode</span><?php } else { ?><a href="view_invoice.php?id=<?= (int)$row['invoice_id']; ?>"><?= $h($row['invoice_no']); ?></a><?php } ?></td>
                    <td><?= $h($row['customer_name']); ?><?= !empty($row['customer_code']) ? ' <span class="cn-meta">(ID: ' . $h($row['customer_code']) . ')</span>' : ''; ?></td>
                    <td><?= $h($row['branch_name'] ?? ''); ?></td>
                    <td class="text-right"><?= number_format($value, 2); ?></td>
                    <td class="text-right"><?= number_format((float)$row['amount'], 2); ?><?= (float)$row['amount'] > 0 && !empty($row['wallet_name']) ? '<br><span class="cn-meta">' . $h($row['wallet_name']) . '</span>' : ''; ?></td>
                    <td class="text-right"><?= number_format((float)$row['advance_amount'], 2); ?></td>
                    <td><?= $h($row['reason'] ?? ''); ?></td>
                    <td class="text-nowrap cn-actions">
                        <a href="sales_return_print.php?id=<?= (int)$row['id']; ?>" target="_blank" class="btn btn-success btn-xs" title="Print"><i class="fas fa-print"></i></a>
                        <?php // PDF: the credit note exactly as it prints, saved as a file (assets/js/invoice_pdf.js). ?>
                        <a href="sales_return_print.php?id=<?= (int)$row['id']; ?>" class="btn btn-primary btn-xs invoice-pdf" data-name="<?= $h($row['credit_no'] ?: ('Credit-Note-' . $row['id'])); ?>" title="Download PDF"><i class="fas fa-download"></i></a>
                        <?php if ($row['edit_block'] === '') { ?><a href="sales_return_create.php?edit=<?= (int)$row['id']; ?>" class="btn btn-warning btn-xs" title="Edit"><i class="fas fa-edit"></i></a>
                        <?php } else { ?><span class="d-inline-block" tabindex="0" title="<?= $h($row['edit_block']); ?>"><button type="button" class="btn btn-warning btn-xs" disabled style="pointer-events:none"><i class="fas fa-edit"></i></button></span><?php } ?>
                        <?php if ($row['delete_block'] === '') { ?><form method="post" class="d-inline" onsubmit="return confirm('Delete credit note <?= $h(addslashes((string)($row['credit_no'] ?: ('#' . $row['id'])))); ?>? Its stock goes out again and the money / advance is taken back.');"><input type="hidden" name="csrf" value="<?= $h($csrf); ?>"><input type="hidden" name="action" value="delete_return"><input type="hidden" name="refund_id" value="<?= (int)$row['id']; ?>"><input type="hidden" name="customer_id" value="<?= (int)$customer_id; ?>"><button class="btn btn-danger btn-xs" title="Delete"><i class="fas fa-trash"></i></button></form>
                        <?php } else { ?><span class="d-inline-block" tabindex="0" title="<?= $h($row['delete_block']); ?>"><button type="button" class="btn btn-danger btn-xs" disabled style="pointer-events:none"><i class="fas fa-trash"></i></button></span><?php } ?>
                    </td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

</div></section>
<?php
$page_script = ($page_script ?? '') . '<script>
(function ($) {
    var products = ' . json_encode((object)$products, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';
    var freeProducts = ' . json_encode((object)$free_products, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';
    var freeMode = false, csrf = ' . json_encode($csrf) . ';
    var wallets = ' . json_encode(array_map(fn($w) => ['id' => (int)$w['id'], 'name' => $w['wallet_name'], 'balance' => (float)$w['balance'], 'branch' => (int)$w['branch_id']], $wallets), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';
    var money = function (v) { return (Math.round(v * 100) / 100).toLocaleString("en-US", {minimumFractionDigits: 2, maximumFractionDigits: 2}); };
    var esc = function (v) { return $("<div>").text(v).html(); };
    if ($.fn.select2) {
        $("#cn-customer").select2({theme: "bootstrap4", width: "100%"});
        $("#cn-product").select2({theme: "bootstrap4", width: "100%", placeholder: "Type to search a product"});
    }
    var body = $("#cn-lines tbody");
    function total() {
        var sum = 0;
        body.find("tr.cn-line").each(function () {
            var row = $(this), qty = parseInt(row.find(".cn-qty").val(), 10) || 0, price = parseFloat(row.find(".cn-price").val()) || 0;
            row.find(".cn-line-total").text(money(qty * price));
            sum += qty * price;
        });
        $("#cn-total").text(money(sum));
        body.find(".cn-empty").toggle(!body.find("tr.cn-line").length);
        walletNote(sum);
    }
    // A product picked: its row (once); the sale price fills in and can be changed.
    $("#cn-product").on("change", function () {
        var key = this.value, p = (freeMode ? freeProducts : products)[key];
        if (!p) return;
        var existing = body.find("tr.cn-line").filter(function () { return this.dataset.key === key; });
        if (existing.length) { existing.find(".cn-qty").trigger("focus").select(); }
        else {
            var row = $("<tr class=\"cn-line\">").attr("data-key", key);
            row.append($("<td>").html("<strong>" + esc(p.name) + "</strong>" + (p.sku ? " <span class=\"cn-meta\">[" + esc(p.sku) + "]</span>" : "") + (freeMode ? "<br><span class=\"badge badge-info\">Free Mode</span>" : "<br><span class=\"cn-meta\">Bought on: " + esc(p.invoices.slice(0, 4).join(", ")) + (p.invoices.length > 4 ? " …" : "") + "</span>")));
            if (!freeMode) row.append($("<td class=\"text-right cn-can\">").text(p.returnable));
            var qtyBox = $("<input type=\"number\" step=\"1\" min=\"1\" class=\"form-control form-control-sm cn-qty\" required>").attr("name", "qty[" + key + "]").val(1);
            if (!freeMode) qtyBox.attr("max", p.returnable);
            row.append($("<td>").append(qtyBox));
            row.append($("<td>").append($("<input type=\"number\" step=\"0.01\" min=\"0\" class=\"form-control form-control-sm cn-price\" required>").attr("name", "price[" + key + "]").val(p.price.toFixed(2))));
            row.append($("<td class=\"text-right cn-line-total\">"));
            row.append($("<td class=\"text-center\">").append("<button type=\"button\" class=\"btn btn-sm btn-outline-danger cn-remove\" title=\"Remove\">&times;</button>"));
            body.append(row);
            row.find(".cn-qty").trigger("focus").select();
        }
        $(this).val("").trigger("change.select2");
        total();
    });
    body.on("input", ".cn-qty, .cn-price", total);
    body.on("click", ".cn-remove", function () { $(this).closest("tr").remove(); total(); });
    // Wallets of the branch the stock goes into (a return is paid in that branch).
    function fillWallets() {
        var branch = parseInt($("#cn-branch").val(), 10), box = $("#cn-wallet").empty();
        // First and chosen by default: Keep as Advance (used against the customer\'s next purchase).
        box.append($("<option>").val("advance").text("Keep as Advance"));
        wallets.filter(function (w) { return w.branch === branch; }).forEach(function (w) {
            box.append($("<option>").val(w.id).text(w.name + " (" + money(w.balance) + ")").attr("data-balance", w.balance));
        });
        total();
    }
    function walletNote(sum) {
        var opt = $("#cn-wallet option:selected"), bal = parseFloat(opt.attr("data-balance"));
        var note = $("#cn-wallet-note");
        if (opt.val() === "advance") { note.text("Used against the customer\'s next purchase.").removeClass("text-danger"); return; }
        if (isNaN(bal)) { note.text(""); return; }
        note.text(sum > bal + 0.004 ? "Not enough balance in this wallet." : "").toggleClass("text-danger", sum > bal + 0.004);
    }
    $("#cn-branch").on("change", fillWallets);
    $("#cn-wallet").on("change", total);
    fillWallets();
    /* Free Mode: any product, any quantity and price (sold without an invoice). Each time it is
       turned on the admin password is asked; turning it on or off empties the list. */
    function fillProducts() {
        var box = $("#cn-product").empty().append($("<option>").val(""));
        var list = freeMode ? freeProducts : products;
        Object.keys(list).forEach(function (k) {
            var p = list[k];
            box.append($("<option>").val(k).text(p.name + (p.sku ? " [" + p.sku + "]" : "") + (freeMode ? "" : " — can return " + p.returnable)));
        });
        box.trigger("change.select2");
    }
    function setFree(on) {
        if (body.find("tr.cn-line").length && !confirm("The products added will be taken off the list. Go on?")) { $("#cn-free").prop("checked", freeMode); return; }
        freeMode = on;
        body.find("tr.cn-line").remove();
        $("#cn-free-mode").val(on ? "1" : "0");
        $("#cn-free-lock").toggleClass("fa-lock text-muted", !on).toggleClass("fa-lock-open text-success", on);
        $("#cn-product-label").text(on ? "Add a product (any product: Free Mode)" : $("#cn-product-label").data("normal"));
        $("#cn-lines .cn-can").toggle(!on);
        $("#cn-total-label").attr("colspan", on ? 3 : 4);
        $("#cn-lines .cn-empty td").attr("colspan", on ? 5 : 6);
        $("#cn-nothing").toggle(!on);
        $("#cn-form").toggle(on || Object.keys(products).length > 0);
        fillProducts();
        total();
    }
    var pwModal = $("<div class=\"modal fade\" tabindex=\"-1\"><div class=\"modal-dialog modal-sm modal-dialog-centered\"><form class=\"modal-content\"><div class=\"modal-header py-2\"><h5 class=\"modal-title\"><i class=\"fas fa-lock mr-1\"></i>Free Mode</h5><button type=\"button\" class=\"close\" data-dismiss=\"modal\">&times;</button></div><div class=\"modal-body\"><label class=\"mb-1\">Admin password</label><input type=\"password\" class=\"form-control cn-pw\" autocomplete=\"current-password\" required><div class=\"small text-danger mt-1 cn-pw-error\"></div></div><div class=\"modal-footer py-2\"><button type=\"submit\" class=\"btn btn-primary btn-sm\">Turn On</button></div></form></div></div>").appendTo("body");
    var pwOk = false;
    pwModal.on("shown.bs.modal", function () { pwModal.find(".cn-pw").val("").trigger("focus"); pwModal.find(".cn-pw-error").text(""); });
    pwModal.on("hidden.bs.modal", function () { if (!pwOk) $("#cn-free").prop("checked", false); pwOk = false; });
    pwModal.find("form").on("submit", function (e) {
        e.preventDefault();
        var btn = $(this).find("button[type=submit]").prop("disabled", true);
        $.post("credit_note.php", {action: "free_unlock", csrf: csrf, password: pwModal.find(".cn-pw").val()}, null, "json")
            .done(function (r) {
                if (r && r.ok) { pwOk = true; pwModal.modal("hide"); setFree(true); return; }
                pwModal.find(".cn-pw-error").text((r && r.message) || "Wrong admin password.");
            })
            .fail(function () { pwModal.find(".cn-pw-error").text("Could not check the password. Try again."); })
            .always(function () { btn.prop("disabled", false); });
    });
    $("#cn-free").on("change", function () {
        // On: stays on only once the password is right (closing the box turns it back off).
        if (this.checked) pwModal.modal("show");
        else setFree(false);
    });
    if (!Object.keys(products).length) $("#cn-form").hide();
    $("#cn-form").on("submit", function (e) {
        if (!body.find("tr.cn-line").length) { e.preventDefault(); alert("Add the products being returned."); return; }
        $("#cn-save").prop("disabled", true);
    });
})(jQuery);
</script>';
$invoice_pdf_v = static fn($file) => app_path($file) . '?v=' . (int)@filemtime(dirname(__DIR__) . '/' . $file);
$page_script .= '<script>window.INVOICE_PDF=' . json_encode(['libs' => [$invoice_pdf_v('assets/vendor/html2canvas.min.js'), $invoice_pdf_v('assets/vendor/jspdf.umd.min.js')]], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ';</script>'
    . '<script src="' . htmlspecialchars($invoice_pdf_v('assets/js/invoice_pdf.js')) . '"></script>';
require_once '../includes/footer.php';
