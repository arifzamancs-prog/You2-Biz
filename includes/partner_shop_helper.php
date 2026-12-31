<?php

/*
 * Partner Shop (Inventory & Sales): a neighbouring shop the company trades stock with.
 *
 * A partner is one Vendor + one Customer record joined in partner_shops:
 * - Bringing a product from the partner is a due purchase from its vendor record; the stock
 *   lands in the selling branch, so an invoice sells it at once and FIFO gives the profit.
 * - Giving a product to the partner is a normal sales invoice to its customer record.
 * - Cash settles both sides: paying the partner clears its purchases oldest first, and
 *   receiving from it is the normal customer Due Payment.
 */

require_once __DIR__ . '/partner_shop_flag_helper.php';
require_once __DIR__ . '/stock_module_helper.php';
require_once __DIR__ . '/supplier_helper.php';
require_once __DIR__ . '/contact_code_helper.php';
require_once __DIR__ . '/contact_unique_helper.php';
require_once __DIR__ . '/input_validation_helper.php';
require_once __DIR__ . '/fifo_inventory_helper.php';
require_once __DIR__ . '/product_category_helper.php';
require_once __DIR__ . '/transaction_helper.php';
require_once __DIR__ . '/wallet_helper.php';
require_once __DIR__ . '/expense_helper.php';
require_once __DIR__ . '/product_serial_helper.php';
require_once __DIR__ . '/customer_opening_due_helper.php';


// Runs before any transaction (CREATE / ALTER TABLE would commit it).
function ensure_partner_shop_schema($conn, $user_id)
{
    static $done = false;
    if ($done) return;
    $done = true;
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS partner_shops (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        branch_id INT NOT NULL DEFAULT 0,
        supplier_id INT NOT NULL,
        customer_id INT NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'active',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_partner_supplier (user_id, supplier_id),
        UNIQUE KEY uq_partner_customer (user_id, customer_id),
        KEY idx_partner_branch (user_id, branch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Settle: what you owe a partner and what it owes you, cleared against each other (no cash).
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS partner_settlements (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        branch_id INT NOT NULL DEFAULT 0,
        partner_id INT NOT NULL,
        settle_no VARCHAR(50) NOT NULL,
        amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        settle_date DATE NOT NULL,
        note VARCHAR(255) NULL,
        supplier_payment_ids TEXT NULL,
        customer_payment_ids TEXT NULL,
        created_by INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_partner_settlement (user_id, partner_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Discount (Partner Ledger, 2026-12-31): taken off a due without money. given = on Receive (they
    // owed us; a loss, "Discount Given"), received = on Pay (we owed them; a gain, "Discount Received").
    // ref_no: the receipt / payment it came with (its Edit / Del takes the discount too).
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS partner_discounts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        branch_id INT NOT NULL DEFAULT 0,
        partner_id INT NOT NULL,
        direction VARCHAR(10) NOT NULL,
        discount_no VARCHAR(50) NOT NULL,
        ref_no VARCHAR(60) NOT NULL DEFAULT '',
        amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        discount_date DATE NOT NULL,
        note VARCHAR(255) NULL,
        supplier_payment_ids TEXT NULL,
        customer_payment_ids TEXT NULL,
        created_by INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_partner_discount (user_id, partner_id),
        KEY idx_partner_discount_date (user_id, discount_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // The public ledger link's columns, looked up in one query.
    $share_columns = [];
    $share_result = mysqli_query($conn, "SHOW COLUMNS FROM partner_shops WHERE Field IN ('share_token','share_code','share_hide_totals')");
    while ($share_result && ($share_row = mysqli_fetch_assoc($share_result))) $share_columns[$share_row['Field']] = true;
    // Secret key of the partner's public ledger link (no login needed to open it).
    if (empty($share_columns['share_token'])) {
        mysqli_query($conn, "ALTER TABLE partner_shops ADD COLUMN share_token CHAR(32) NULL DEFAULT NULL, ADD UNIQUE KEY uq_partner_share_token (share_token)");
    }
    // Short link: an 8-letter code (you2biz.com/p/Ab3dE9xQ); the long key keeps working.
    if (empty($share_columns['share_code'])) {
        mysqli_query($conn, "ALTER TABLE partner_shops ADD COLUMN share_code VARCHAR(12) NULL DEFAULT NULL, ADD UNIQUE KEY uq_partner_share_code (share_code)");
    }
    // Share Link window -> switch: 1 = the link does not show the Brought / Given / Paid / Received line.
    if (empty($share_columns['share_hide_totals'])) {
        mysqli_query($conn, "ALTER TABLE partner_shops ADD COLUMN share_hide_totals TINYINT(1) NOT NULL DEFAULT 0");
    }
    ensure_supplier_code_column($conn);
    ensure_contact_code_columns($conn);
    ensure_fifo_inventory_tables($conn);
    ensure_expense_support_tables($conn, (int)$user_id);
    ensure_customer_opening_due_tables($conn);
    product_serial_schema($conn);
}

function partner_shop_select_sql()
{
    return "SELECT ps.id, ps.branch_id, ps.supplier_id, ps.customer_id, ps.status, ps.created_at,
                   s.supplier_name AS name, s.supplier_code, s.phone, s.address,
                   c.customer_name, c.customer_code, b.branch_name
            FROM partner_shops ps
            INNER JOIN suppliers s ON s.id=ps.supplier_id AND s.user_id=ps.user_id
            INNER JOIN customers c ON c.id=ps.customer_id AND c.user_id=ps.user_id
            LEFT JOIN branches b ON b.id=ps.branch_id AND b.user_id=ps.user_id";
}

// Does the partner's public link hide the Brought / Given totals line? (Share Link window switch.)
// Read on its own, so a link opened before the column exists still works (shows the line).
function partner_shop_share_hides_totals($conn, $user_id, $partner_id)
{
    try {
        $result = mysqli_query($conn, 'SELECT share_hide_totals FROM partner_shops WHERE id=' . (int)$partner_id . ' AND user_id=' . (int)$user_id . ' LIMIT 1');
        $row = $result ? mysqli_fetch_row($result) : null;
        return $row && (int)$row[0] === 1;
    } catch (Throwable $e) {
        return false;
    }
}

function partner_shop_share_set_hide_totals($conn, $user_id, $partner_id, $hide)
{
    $hide = $hide ? 1 : 0;
    $stmt = mysqli_prepare($conn, "UPDATE partner_shops SET share_hide_totals=? WHERE id=? AND user_id=? AND status='active'");
    $user_id = (int)$user_id;
    $partner_id = (int)$partner_id;
    mysqli_stmt_bind_param($stmt, 'iii', $hide, $partner_id, $user_id);
    return mysqli_stmt_execute($stmt);
}

// Partners of one branch (0 = every branch).
function partner_shop_list($conn, $user_id, $branch_id = 0)
{
    $user_id = (int)$user_id;
    $branch_id = (int)$branch_id;
    $sql = partner_shop_select_sql() . " WHERE ps.user_id={$user_id} AND ps.status='active'"
        . ($branch_id > 0 ? " AND ps.branch_id={$branch_id}" : '')
        . " ORDER BY s.supplier_name ASC";
    $result = mysqli_query($conn, $sql);
    return $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
}

function partner_shop_get($conn, $user_id, $partner_id)
{
    $user_id = (int)$user_id;
    $partner_id = (int)$partner_id;
    $result = mysqli_query($conn, partner_shop_select_sql() . " WHERE ps.user_id={$user_id} AND ps.id={$partner_id} AND ps.status='active' LIMIT 1");
    return $result ? (mysqli_fetch_assoc($result) ?: null) : null;
}

/*
 * Public ledger link: the partner opens its own ledger (and prints it) without a login.
 * The link carries a random 32-character key; a new key ($renew) stops the old link.
 */
function partner_shop_share_token($conn, $user_id, $partner_id, $renew = false)
{
    ensure_partner_shop_schema($conn, $user_id);
    $user_id = (int)$user_id;
    $partner_id = (int)$partner_id;
    $result = mysqli_query($conn, "SELECT share_token FROM partner_shops WHERE id={$partner_id} AND user_id={$user_id} AND status='active' LIMIT 1");
    $row = $result ? mysqli_fetch_assoc($result) : null;
    if (!$row) return '';
    $token = (string)($row['share_token'] ?? '');
    if (!$renew && preg_match('/\A[a-f0-9]{32}\z/', $token)) return $token;
    $token = bin2hex(random_bytes(16));
    // A new key also drops the short code, so the old short link stops opening as well.
    $stmt = mysqli_prepare($conn, 'UPDATE partner_shops SET share_token=?, share_code=NULL WHERE id=? AND user_id=?');
    mysqli_stmt_bind_param($stmt, 'sii', $token, $partner_id, $user_id);
    return mysqli_stmt_execute($stmt) ? $token : '';
}

function partner_shop_share_url($token)
{
    return app_url('sales/partner_ledger_share.php?t=' . rawurlencode((string)$token));
}

// The short public ledger link of a partner (its code is made the first time it is asked for).
function partner_shop_share_short_url($conn, $user_id, $partner_id)
{
    $user_id = (int)$user_id;
    $partner_id = (int)$partner_id;
    $token = partner_shop_share_token($conn, $user_id, $partner_id);
    if ($token === '') return '';
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT share_code FROM partner_shops WHERE id={$partner_id} AND user_id={$user_id} LIMIT 1"));
    $code = (string)($row['share_code'] ?? '');
    $alphabet = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($attempt = 0; $code === '' && $attempt < 10; $attempt++) {
        $try = '';
        for ($i = 0; $i < 8; $i++) $try .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        $stmt = mysqli_prepare($conn, 'UPDATE partner_shops SET share_code=? WHERE id=? AND user_id=? AND share_code IS NULL');
        mysqli_stmt_bind_param($stmt, 'sii', $try, $partner_id, $user_id);
        try {
            if (mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) === 1) $code = $try;
        } catch (mysqli_sql_exception $e) {
            // Taken by another partner: try another code.
        }
    }
    return $code !== '' ? app_url('p/' . $code) : partner_shop_share_url($token);
}

// The partner (and its company) a public link points at; null for an unknown or stopped link.
function partner_shop_by_share_token($conn, $token)
{
    $token = (string)$token;
    // The long key (32 hex) or the short code (8 letters / digits).
    $short = (bool)preg_match('/\A[A-Za-z0-9]{8}\z/', $token);
    if (!$short && !preg_match('/\A[a-f0-9]{32}\z/', $token)) return null;
    $column = mysqli_query($conn, "SHOW COLUMNS FROM partner_shops LIKE '" . ($short ? 'share_code' : 'share_token') . "'");
    if (!$column || mysqli_num_rows($column) === 0) return null;
    $stmt = mysqli_prepare($conn, "SELECT id, user_id FROM partner_shops WHERE " . ($short ? 'share_code' : 'share_token') . "=? AND status='active' LIMIT 1");
    mysqli_stmt_bind_param($stmt, 's', $token);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    return $row ? ['id' => (int)$row['id'], 'user_id' => (int)$row['user_id']] : null;
}

/*
 * New partner. $supplier_id / $customer_id link an existing vendor / customer; 0 creates one
 * from the name, phone and address. Returns the partner id.
 */
function partner_shop_create($conn, $user_id, $branch_id, $name, $phone, $address, $supplier_id = 0, $customer_id = 0)
{
    $user_id = (int)$user_id;
    $branch_id = (int)$branch_id;
    $supplier_id = (int)$supplier_id;
    $customer_id = (int)$customer_id;
    $name = normalize_person_name((string)$name);
    $phone = normalize_phone_input((string)$phone);
    $address = trim((string)$address);

    if ($supplier_id > 0) {
        $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, supplier_name, phone, address FROM suppliers WHERE id={$supplier_id} AND user_id={$user_id} LIMIT 1"));
        if (!$row) throw new RuntimeException(supplier_display_text('Selected supplier was not found.'));
        if ($name === '') $name = (string)$row['supplier_name'];
        if ($phone === '') $phone = (string)($row['phone'] ?? '');
        if ($address === '') $address = (string)($row['address'] ?? '');
    }
    if ($customer_id > 0) {
        $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, customer_name, phone, address FROM customers WHERE id={$customer_id} AND user_id={$user_id} LIMIT 1"));
        if (!$row) throw new RuntimeException('Selected customer was not found.');
        if ($name === '') $name = (string)$row['customer_name'];
        if ($phone === '') $phone = (string)($row['phone'] ?? '');
        if ($address === '') $address = (string)($row['address'] ?? '');
    }
    if (($error = validate_person_name($name, 'Shop name')) !== '') throw new RuntimeException($error);
    if ($phone !== '' && ($error = validate_phone_input($phone, 'Phone')) !== '') throw new RuntimeException($error);

    foreach (['supplier_id' => $supplier_id, 'customer_id' => $customer_id] as $column => $id) {
        if ($id > 0 && mysqli_fetch_assoc(mysqli_query($conn, "SELECT id FROM partner_shops WHERE user_id={$user_id} AND {$column}={$id} LIMIT 1"))) {
            throw new RuntimeException($column === 'supplier_id'
                ? supplier_display_text('This supplier is already a Partner Shop.')
                : 'This customer is already a Partner Shop.');
        }
    }

    $duplicate_message = '';
    if ($supplier_id <= 0 && $phone !== '' && contact_has_duplicate_in_table($conn, 'suppliers', supplier_display_text('Supplier'), 'phone', $phone, 0, $duplicate_message, $user_id)) {
        throw new RuntimeException($duplicate_message . ' ' . supplier_display_text('Choose that supplier under "Use existing" instead.'));
    }
    if ($customer_id <= 0 && $phone !== '' && contact_has_duplicate_in_table($conn, 'customers', 'Customer', 'phone', $phone, 0, $duplicate_message, $user_id)) {
        throw new RuntimeException($duplicate_message . ' Choose that customer under "Use existing" instead.');
    }

    $phone_value = $phone !== '' ? $phone : null;
    if ($supplier_id <= 0) {
        $email = '';
        $stmt = mysqli_prepare($conn, "INSERT INTO suppliers (user_id, supplier_name, phone, email, address, status) VALUES (?,?,?,?,?,'active')");
        mysqli_stmt_bind_param($stmt, 'issss', $user_id, $name, $phone_value, $email, $address);
        if (!mysqli_stmt_execute($stmt)) throw new RuntimeException(supplier_display_text('Supplier could not be created.'));
        $supplier_id = (int)mysqli_insert_id($conn);
        supplier_assign_auto_code($conn, $supplier_id, $user_id);
    }
    if ($customer_id <= 0) {
        $code = contact_code_suggest($conn, 'customer', $user_id);
        $email = '';
        $stmt = mysqli_prepare($conn, "INSERT INTO customers (user_id, customer_code, customer_name, phone, email, address, status) VALUES (?,?,?,?,?,?,'active')");
        mysqli_stmt_bind_param($stmt, 'isssss', $user_id, $code, $name, $phone_value, $email, $address);
        if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Customer could not be created.');
        $customer_id = (int)mysqli_insert_id($conn);
    }

    $stmt = mysqli_prepare($conn, 'INSERT INTO partner_shops (user_id, branch_id, supplier_id, customer_id) VALUES (?,?,?,?)');
    mysqli_stmt_bind_param($stmt, 'iiii', $user_id, $branch_id, $supplier_id, $customer_id);
    if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Partner Shop could not be saved.');
    return (int)mysqli_insert_id($conn);
}

/*
 * Edit a partner: its name, phone and address are saved on both its Vendor and its Customer
 * record (old invoices and purchases keep the name they were made with).
 */
function partner_shop_update($conn, $user_id, array $partner, $name, $phone, $address)
{
    $user_id = (int)$user_id;
    $supplier_id = (int)$partner['supplier_id'];
    $customer_id = (int)$partner['customer_id'];
    $name = normalize_person_name((string)$name);
    $phone = normalize_phone_input((string)$phone);
    $address = trim((string)$address);
    if (($error = validate_person_name($name, 'Shop name')) !== '') throw new RuntimeException($error);
    if ($phone !== '' && ($error = validate_phone_input($phone, 'Phone')) !== '') throw new RuntimeException($error);

    $duplicate_message = '';
    if ($phone !== '' && contact_has_duplicate_in_table($conn, 'suppliers', supplier_display_text('Supplier'), 'phone', $phone, $supplier_id, $duplicate_message, $user_id)) {
        throw new RuntimeException($duplicate_message);
    }
    if ($phone !== '' && contact_has_duplicate_in_table($conn, 'customers', 'Customer', 'phone', $phone, $customer_id, $duplicate_message, $user_id)) {
        throw new RuntimeException($duplicate_message);
    }

    $phone_value = $phone !== '' ? $phone : null;
    $stmt = mysqli_prepare($conn, 'UPDATE suppliers SET supplier_name=?, phone=?, address=? WHERE id=? AND user_id=?');
    mysqli_stmt_bind_param($stmt, 'sssii', $name, $phone_value, $address, $supplier_id, $user_id);
    if (!mysqli_stmt_execute($stmt)) throw new RuntimeException(supplier_display_text('Supplier could not be updated.'));
    $stmt = mysqli_prepare($conn, 'UPDATE customers SET customer_name=?, phone=?, address=? WHERE id=? AND user_id=?');
    mysqli_stmt_bind_param($stmt, 'sssii', $name, $phone_value, $address, $customer_id, $user_id);
    if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Customer could not be updated.');
}

/*
 * Both sides of a partner:
 * brought / paid / we_owe   — products brought from it (purchases) and cash paid to it;
 * given / received / they_owe — products given to it (posted invoices + opening due) and cash received;
 * net = they_owe - we_owe (positive: the partner owes the company).
 */
function partner_shop_balances($conn, $user_id, array $partner)
{
    $user_id = (int)$user_id;
    $supplier_id = (int)$partner['supplier_id'];
    $customer_id = (int)$partner['customer_id'];
    $purchase = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COALESCE(SUM(total_amount),0) total, COALESCE(SUM(due_amount),0) due FROM purchases WHERE user_id={$user_id} AND supplier_id={$supplier_id}"));
    // Products sent back (Purchase Return) come off what was brought; a refund in cash then shows
    // as less paid, so Paid stays the cash actually paid.
    $returned = 0.0;
    $returns_table = mysqli_query($conn, "SHOW TABLES LIKE 'purchase_returns'");
    if ($returns_table && mysqli_num_rows($returns_table) > 0) {
        $returned = (float)mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(total_amount),0) FROM purchase_returns WHERE user_id={$user_id} AND supplier_id={$supplier_id}"))[0];
    }
    $brought = round((float)$purchase['total'] - $returned, 2);
    $we_owe = round(max(0, (float)$purchase['due']), 2);

    $sales = (float)mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(total_amount),0) FROM invoices WHERE user_id={$user_id} AND customer_id={$customer_id} AND accounting_status='posted'"))[0];
    $sales += (float)mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(amount),0) FROM customer_opening_dues WHERE user_id={$user_id} AND customer_id={$customer_id}"))[0];
    $received = (float)mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(amount),0) FROM customer_payments WHERE user_id={$user_id} AND customer_id={$customer_id}"))[0];
    $they_owe = round($sales - $received, 2);
    // Settled amounts lower both dues without cash: shown apart from Paid / Received.
    $settled = partner_shop_settled_total($conn, $user_id, (int)$partner['id']);
    // Discounts lower one due without cash: shown apart from Paid / Received too.
    $discounts = partner_shop_discount_totals($conn, $user_id, (int)$partner['id']);

    return [
        'brought' => $brought,
        'paid' => round($brought - $we_owe - $settled - $discounts['received'], 2),
        'we_owe' => $we_owe,
        'given' => round($sales, 2),
        'received' => round($received - $settled - $discounts['given'], 2),
        'they_owe' => $they_owe,
        'settled' => $settled,
        'discount_given' => $discounts['given'],
        'discount_received' => $discounts['received'],
        'net' => round($they_owe - $we_owe, 2),
    ];
}

/*
 * Every entry with the partner, oldest first. Each row: date, type, ref, ref_url, details,
 * we_owe (+ brought / − paid) and they_owe (+ given / − received).
 */
function partner_shop_ledger_rows($conn, $user_id, array $partner)
{
    $user_id = (int)$user_id;
    $supplier_id = (int)$partner['supplier_id'];
    $customer_id = (int)$partner['customer_id'];
    $partner_id = (int)$partner['id'];
    $rows = [];
    // Delete buttons use the normal delete pages (with their own checks) and come back here.
    $delete = static fn($url) => ['delete_url' => $url, 'delete_reason' => ''];
    $no_delete = static fn($reason) => ['delete_url' => '', 'delete_reason' => $reason];

    // Details: the product names only; the price x quantity of each goes under the amount
    // (item_lines), so the Details column stays short.
    $items_text = function ($sql) use ($conn) {
        $list = [];
        $lines = [];
        $items = [];
        $result = mysqli_query($conn, $sql);
        while ($result && ($item = mysqli_fetch_assoc($result))) {
            $name = $item['product_name'] . ($item['variant_name'] !== '' && $item['variant_name'] !== null ? ' (' . $item['variant_name'] . ')' : '');
            $line = number_format((float)$item['price'], 2) . ' x ' . rtrim(rtrim(number_format((float)$item['quantity'], 2, '.', ''), '0'), '.');
            $list[] = $name;
            $lines[] = $line;
            $items[] = ['name' => $name, 'line' => $line];
        }
        // items: one entry per product, shown one under another in Details (partner_ledger_details_html).
        return ['details' => implode(', ', $list), 'item_lines' => $lines, 'items' => $items];
    };

    $result = mysqli_query($conn, "SELECT id, purchase_no, purchase_date, total_amount, paid_amount, created_at, notes FROM purchases WHERE user_id={$user_id} AND supplier_id={$supplier_id}");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        // A purchase whose stock has started to be sold cannot be deleted.
        $purchase_editable = !function_exists('fifo_inventory_purchase_is_editable') || fifo_inventory_purchase_is_editable($conn, (int)$row['id']);
        $rows[] = [
            'date' => $row['purchase_date'], 'sort' => $row['created_at'], 'type' => 'Brought',
            'ref' => $row['purchase_no'], 'ref_url' => app_path('purchases/print_purchase.php') . '?id=' . (int)$row['id'],
            // Return: send products of this purchase back to the partner (Purchase Return).
            'return_url' => app_path('purchases/purchase_return_create.php') . '?purchase_id=' . (int)$row['id'],
            'we_owe' => (float)$row['total_amount'], 'they_owe' => 0.0,
            'note' => partner_shop_user_note('purchase', (string)$row['notes'], $partner),
        ] + $items_text("SELECT p.product_name, pi.variant_name, pi.quantity, pi.unit_cost AS price FROM purchase_items pi INNER JOIN products p ON p.id=pi.product_id WHERE pi.purchase_id=" . (int)$row['id'] . " ORDER BY pi.id") + (($settle_lock = partner_settlement_lock_message($conn, $user_id, 'purchase', (int)$row['id'])) !== ''
            ? $no_delete($settle_lock)
            : ($purchase_editable
                ? $delete(app_path('purchases/delete.php') . '?id=' . (int)$row['id'] . '&partner=' . $partner_id) + ['edit_url' => app_path('purchases/edit.php') . '?id=' . (int)$row['id']]
                : $no_delete('Some of these products are already sold, so this purchase cannot be deleted.')));
        // Paid on the purchase itself (not through a due payment).
        $paid_at_purchase = (float)$row['paid_amount'] - (float)mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(amount),0) FROM supplier_payments WHERE user_id={$user_id} AND purchase_id=" . (int)$row['id']))[0];
        if ($paid_at_purchase > 0.004) {
            $rows[] = ['date' => $row['purchase_date'], 'sort' => $row['created_at'], 'type' => 'Paid', 'ref' => $row['purchase_no'], 'ref_url' => app_path('purchases/print_purchase.php') . '?id=' . (int)$row['id'], 'details' => 'Paid with the purchase', 'we_owe' => -$paid_at_purchase, 'they_owe' => 0.0]
                + $no_delete('Paid with the purchase: delete the purchase instead.');
        }
    }

    // Products sent back to the partner (Purchase Return): "Given" back, You Owe goes down by the
    // return; a cash refund from the partner is its own "Received" line (You Owe back up by it, as
    // the money came in).
    $returns_table = mysqli_query($conn, "SHOW TABLES LIKE 'purchase_returns'");
    if ($returns_table && mysqli_num_rows($returns_table) > 0) {
        $result = mysqli_query($conn, "SELECT r.id, r.return_no, r.return_date, r.total_amount, r.cash_refund, r.note, r.created_at, p.purchase_no, w.wallet_name
            FROM purchase_returns r LEFT JOIN purchases p ON p.id=r.purchase_id AND p.user_id=r.user_id LEFT JOIN wallets w ON w.id=r.wallet_id AND w.user_id=r.user_id
            WHERE r.user_id={$user_id} AND r.supplier_id={$supplier_id}");
        while ($result && ($row = mysqli_fetch_assoc($result))) {
            $return_url = app_path('purchases/purchase_return_print.php') . '?id=' . (int)$row['id'];
            $rows[] = ['date' => $row['return_date'], 'sort' => $row['created_at'], 'type' => 'Given', 'ref' => $row['return_no'], 'ref_url' => $return_url,
                'note' => trim('Purchase Return ' . $row['return_no'] . ' for ' . $row['purchase_no'] . (trim((string)$row['note']) !== '' ? ': ' . trim((string)$row['note']) : '')),
                'we_owe' => -(float)$row['total_amount'], 'they_owe' => 0.0]
                + $items_text("SELECT p.product_name, ri.variant_name, -ri.quantity AS quantity, ri.unit_cost AS price FROM purchase_return_items ri INNER JOIN products p ON p.id=ri.product_id WHERE ri.return_id=" . (int)$row['id'] . " ORDER BY ri.id")
                + $no_delete('A purchase return cannot be deleted here.');
            if ((float)$row['cash_refund'] > 0.004) {
                $rows[] = ['date' => $row['return_date'], 'sort' => $row['created_at'], 'type' => 'Received', 'ref' => $row['return_no'], 'ref_url' => $return_url,
                    'details' => 'Cash refund for the return' . ($row['wallet_name'] ? ' (' . $row['wallet_name'] . ')' : ''),
                    'we_owe' => (float)$row['cash_refund'], 'they_owe' => 0.0]
                    + $no_delete('A purchase return cannot be deleted here.');
            }
        }
    }

    // One row per payment: a Pay Partner amount is spread over the due purchases (oldest first),
    // one line each, but it was paid as one sum, so the ledger shows that sum once (the lines are
    // saved with one payment no: SPAY-…, SPAY-…-2…). Its voucher and Del take every line.
    $result = mysqli_query($conn, "SELECT sp.id, sp.purchase_id, sp.amount, sp.payment_date, sp.created_at, sp.note, sp.wallet_id, p.purchase_no, w.wallet_name,
            (SELECT t.txn_no FROM transactions t WHERE t.user_id=sp.user_id AND t.transaction_type='supplier_payment' AND t.reference_id=sp.id ORDER BY t.id LIMIT 1) AS txn_no
        FROM supplier_payments sp LEFT JOIN purchases p ON p.id=sp.purchase_id AND p.user_id=sp.user_id LEFT JOIN wallets w ON w.id=sp.wallet_id AND w.user_id=sp.user_id
        WHERE sp.user_id={$user_id} AND sp.supplier_id={$supplier_id} AND COALESCE(sp.note, '') NOT LIKE 'Partner settlement PSET-%' AND COALESCE(sp.note, '') NOT LIKE 'Partner discount PDIS-%' ORDER BY sp.id");
    $pay_lines = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
    $pay_numbers = array_flip(array_filter(array_map(fn($line) => (string)$line['txn_no'], $pay_lines)));
    $pay_groups = [];
    foreach ($pay_lines as $line) {
        $txn = (string)$line['txn_no'];
        // SPAY-ABC-2 belongs to SPAY-ABC when that payment no is there too.
        $key = ($txn !== '' && preg_match('/^(.+)-\d{1,3}$/', $txn, $match) && isset($pay_numbers[$match[1]])) ? $match[1] : ($txn !== '' ? $txn : '#' . $line['id']);
        $pay_groups[$key][] = $line;
    }
    foreach ($pay_groups as $key => $lines) {
        $first = $lines[0];
        $ids = array_map(fn($line) => (int)$line['id'], $lines);
        $purchase_nos = array_values(array_unique(array_filter(array_map(fn($line) => (string)$line['purchase_no'], $lines))));
        $details = ($first['wallet_name'] ? 'From ' . $first['wallet_name'] : 'Paid')
            . (count($lines) > 1 && $purchase_nos ? ' · for ' . implode(', ', $purchase_nos) : '');
        $lines_query = count($ids) > 1 ? '&lines=' . implode(',', $ids) : '';
        $rows[] = ['date' => $first['payment_date'], 'sort' => $first['created_at'], 'type' => 'Paid',
            'ref' => $key[0] !== '#' && count($lines) > 1 ? $key : (string)$first['purchase_no'],
            'ref_url' => app_path('suppliers/print_payment_voucher.php') . '?id=' . $ids[0] . $lines_query,
            'details' => $details, 'note' => trim((string)$first['note']),
            'we_owe' => -round(array_sum(array_map(fn($line) => (float)$line['amount'], $lines)), 2), 'they_owe' => 0.0]
            + $delete(app_path('suppliers/delete_payment.php') . '?id=' . $ids[0] . '&purchase_id=' . (int)$first['purchase_id'] . $lines_query . '&partner=' . $partner_id);
    }

    $result = mysqli_query($conn, "SELECT id, invoice_no, invoice_date, total_amount, created_at, notes FROM invoices WHERE user_id={$user_id} AND customer_id={$customer_id} AND accounting_status='posted'");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        // The invoice delete rules apply (for example, not once a later payment covers it).
        $invoice_editable = !function_exists('can_modify_customer_invoice') || can_modify_customer_invoice($conn, $user_id, (int)$row['id'], $customer_id);
        // A Sales Return's credit note (REF-…, a negative invoice): the goods came back, so it is
        // "Received" (its own line with the returned products and the note "Return REF… for INV…").
        // It is not edited as an invoice. A normal invoice gets Return (Sales Return of it).
        $is_credit_note = strpos((string)$row['invoice_no'], 'REF-') === 0 || (float)$row['total_amount'] < 0;
        $rows[] = [
            'date' => $row['invoice_date'], 'sort' => $row['created_at'], 'type' => $is_credit_note ? 'Received' : 'Given',
            'return_url' => $is_credit_note ? '' : app_path('sales/sales_return.php') . '?invoice_no=' . rawurlencode((string)$row['invoice_no']),
            'ref' => $row['invoice_no'], 'ref_url' => app_path('sales/print_invoice.php') . '?id=' . (int)$row['id'],
            'we_owe' => 0.0, 'they_owe' => (float)$row['total_amount'],
            'note' => partner_shop_user_note('invoice', (string)$row['notes'], $partner),
        ] + $items_text("SELECT p.product_name, ii.variant_name, ii.quantity, ii.unit_price AS price FROM invoice_items ii INNER JOIN products p ON p.id=ii.product_id WHERE ii.invoice_id=" . (int)$row['id'] . " ORDER BY ii.id") + (($settle_lock = partner_settlement_lock_message($conn, $user_id, 'invoice', (int)$row['id'])) !== ''
            ? $no_delete($settle_lock)
            : ($invoice_editable
            ? $delete(app_path('sales/delete_invoice.php') . '?id=' . (int)$row['id'] . '&partner=' . $partner_id) + ($is_credit_note ? [] : ['edit_url' => app_path('sales/edit_invoice.php') . '?id=' . (int)$row['id']])
            : $no_delete(function_exists('customer_invoice_modify_lock_message') ? customer_invoice_modify_lock_message() : 'This invoice cannot be deleted.')));
    }

    $result = mysqli_query($conn, "SELECT id, amount, paid_amount, created_at FROM customer_opening_dues WHERE user_id={$user_id} AND customer_id={$customer_id}");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        // Edit / Del on the ledger page itself; Del only while nothing is received against it.
        // A negative entry is the partner's previous advance (Previous Due/Advance page): it lowers what they owe.
        $is_opening_advance = (float)$row['amount'] < 0;
        $rows[] = ['date' => substr((string)$row['created_at'], 0, 10), 'sort' => $row['created_at'], 'type' => $is_opening_advance ? 'Opening Advance' : 'Opening Due', 'ref' => '', 'ref_url' => '', 'details' => $is_opening_advance ? 'Opening advance' : 'Opening due', 'we_owe' => 0.0, 'they_owe' => (float)$row['amount'],
            'opening_id' => (int)$row['id'], 'opening_paid' => round((float)$row['paid_amount'], 2)]
            + ((float)$row['paid_amount'] > 0.004
                ? $no_delete('BDT ' . number_format((float)$row['paid_amount'], 2) . ' is received against this opening due: delete those receipts first.')
                : $delete(''));
    }

    // One row per receipt with its whole amount: a receipt may clear several dues (opening due,
    // invoices), but the partner paid one sum. Payments without a receipt (made with an invoice)
    // stay one row each.
    $result = mysqli_query($conn, "SELECT COALESCE(NULLIF(cp.receipt_no, ''), CONCAT('#', cp.id)) AS group_key, MAX(cp.receipt_no) AS receipt_no,
            SUM(cp.amount) AS amount, MIN(cp.payment_date) AS payment_date, MIN(cp.created_at) AS created_at, MIN(cp.id) AS payment_id,
            MAX(i.id) AS invoice_id, MAX(i.invoice_no) AS invoice_no, COUNT(*) AS line_count, MAX(cp.note) AS note,
            (SELECT w.wallet_name FROM transactions t INNER JOIN wallets w ON w.id=t.wallet_id AND w.user_id=t.user_id
              WHERE t.user_id=cp.user_id AND t.transaction_type='receive_payment' AND COALESCE(cp.receipt_no, '')<>''
              AND (t.txn_no=MAX(cp.receipt_no) OR t.txn_no LIKE CONCAT(MAX(cp.receipt_no), '-%')) ORDER BY t.id LIMIT 1) AS wallet_name
        FROM customer_payments cp LEFT JOIN invoices i ON i.id=cp.invoice_id AND i.user_id=cp.user_id
        WHERE cp.user_id={$user_id} AND cp.customer_id={$customer_id} AND COALESCE(cp.receipt_no, '') NOT LIKE 'PSET-%' AND COALESCE(cp.receipt_no, '') NOT LIKE 'PDIS-%'
          -- A return deducted from dues writes two lines that cancel out (plus on the returned
          -- invoice, minus on the credit note): the credit note line already shows the return,
          -- so these two are left out (the balance is the same).
          AND NOT (COALESCE(cp.receipt_no, '') = '' AND (cp.note LIKE 'Return REF-% (Due - %' OR cp.note LIKE 'Return REF-% (deducted from due)'))
        GROUP BY group_key, cp.user_id");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $receipt_no = trim((string)($row['receipt_no'] ?? ''));
        $ref = $receipt_no !== '' ? $receipt_no : (string)($row['invoice_no'] ?? '');
        // Their advance paid back in cash (Previous Due/Advance -> Pay): a Payment Voucher, not a receipt.
        if ((float)$row['amount'] < 0 && strpos((string)$row['note'], 'Advance Refund - ') === 0) {
            $rows[] = ['date' => $row['payment_date'], 'sort' => $row['created_at'], 'type' => 'Advance Refund', 'note' => '', 'ref' => $ref,
                'ref_url' => app_path('sales/print_advance_refund.php') . '?no=' . rawurlencode($receipt_no),
                'details' => 'Advance paid back' . ($row['wallet_name'] ? ' (' . $row['wallet_name'] . ')' : ''), 'we_owe' => 0.0, 'they_owe' => -(float)$row['amount']]
                + $no_delete('An advance payback cannot be changed here.');
            continue;
        }
        if ($receipt_no !== '') {
            $details = 'Payment received' . ($row['wallet_name'] ? ' (' . $row['wallet_name'] . ')' : '');
        } else {
            $details = trim((string)$row['note']);
        }
        $rows[] = ['date' => $row['payment_date'], 'sort' => $row['created_at'], 'type' => 'Received', 'note' => partner_shop_user_note('receive', (string)$row['note'], $partner), 'ref' => $ref, 'ref_url' => $receipt_no !== ''
            ? app_path('sales/print_money_receipt.php') . '?no=' . rawurlencode($receipt_no) . '&style=voucher'
            : ((int)($row['invoice_id'] ?? 0) > 0 ? app_path('sales/print_invoice.php') . '?id=' . (int)$row['invoice_id'] : ''), 'details' => $details, 'we_owe' => 0.0, 'they_owe' => -(float)$row['amount']]
            + ($receipt_no !== ''
                // A receipt: Edit / Del on the ledger page.
                ? $delete('') + ['receipt_no' => $receipt_no]
                // Taken with an invoice: Edit / Del here too (the money was not received, or less).
                : $delete('') + ['payline_id' => (int)$row['payment_id']]);
    }

    // Settle: one row, both dues down by the amount (no money moved). Undo reverses it.
    if (partner_shop_settlement_table_exists($conn)) {
        $result = mysqli_query($conn, "SELECT id, settle_no, amount, settle_date, note, created_at FROM partner_settlements WHERE user_id={$user_id} AND partner_id={$partner_id}");
        while ($result && ($row = mysqli_fetch_assoc($result))) {
            $details = 'Both dues cleared against each other (no cash)' . (trim((string)$row['note']) !== '' ? ' — ' . trim((string)$row['note']) : '');
            $rows[] = ['date' => $row['settle_date'], 'sort' => $row['created_at'], 'type' => 'Settled', 'ref' => $row['settle_no'], 'ref_url' => '', 'details' => $details,
                'we_owe' => -(float)$row['amount'], 'they_owe' => -(float)$row['amount'], 'settlement_id' => (int)$row['id']]
                + $no_delete('Use Undo to reverse this settlement.');
        }
    }

    // Discount: one row, one due down by the amount (no money moved). Undo (or the Edit / Del of the
    // receipt / payment it came with) reverses it.
    if (partner_shop_discount_table_exists($conn)) {
        $result = mysqli_query($conn, "SELECT id, discount_no, direction, ref_no, amount, discount_date, note, created_at FROM partner_discounts WHERE user_id={$user_id} AND partner_id={$partner_id}");
        while ($result && ($row = mysqli_fetch_assoc($result))) {
            $given = $row['direction'] === 'given';
            $details = ($given ? 'Discount given to them' : 'Discount they gave you') . ' (no cash)'
                . (trim((string)$row['ref_no']) !== '' ? ' with ' . $row['ref_no'] : '')
                . (trim((string)$row['note']) !== '' ? ' — ' . trim((string)$row['note']) : '');
            $rows[] = ['date' => $row['discount_date'], 'sort' => $row['created_at'], 'type' => $given ? 'Discount Given' : 'Discount Received', 'ref' => $row['discount_no'], 'ref_url' => '', 'details' => $details,
                'we_owe' => $given ? 0.0 : -(float)$row['amount'], 'they_owe' => $given ? -(float)$row['amount'] : 0.0, 'discount_id' => (int)$row['id']]
                + $no_delete('Use Undo to reverse this discount.');
        }
    }

    usort($rows, function ($a, $b) {
        return [$a['date'], $a['sort']] <=> [$b['date'], $b['sort']];
    });
    $we = 0.0;
    $they = 0.0;
    foreach ($rows as &$row) {
        $we += $row['we_owe'];
        $they += $row['they_owe'];
        $row['net'] = round($they - $we, 2);
    }
    unset($row);
    return $rows;
}

// Products brought from the partner that are already sold: sale value, cost and profit.
function partner_shop_profit_rows($conn, $user_id, array $partner)
{
    $user_id = (int)$user_id;
    $supplier_id = (int)$partner['supplier_id'];
    $sql = "SELECT i.invoice_no, i.invoice_date, i.id AS invoice_id, p.product_name, ii.variant_name,
                   SUM(a.quantity) AS quantity,
                   SUM(a.total_cost) AS cost,
                   SUM(CASE WHEN ii.quantity<>0 THEN ii.total_price * a.quantity / ii.quantity ELSE 0 END) AS sale
            FROM invoice_item_allocations a
            INNER JOIN stock_batches sb ON sb.id=a.stock_batch_id AND sb.user_id={$user_id} AND sb.source_type='purchase'
            INNER JOIN purchases pu ON pu.id=sb.source_id AND pu.user_id={$user_id} AND pu.supplier_id={$supplier_id}
            INNER JOIN invoice_items ii ON ii.id=a.invoice_item_id
            INNER JOIN invoices i ON i.id=ii.invoice_id AND i.user_id={$user_id} AND i.accounting_status='posted'
            INNER JOIN products p ON p.id=ii.product_id
            GROUP BY i.id, i.invoice_no, i.invoice_date, ii.id, p.product_name, ii.variant_name
            ORDER BY i.invoice_date DESC, i.id DESC";
    $result = mysqli_query($conn, $sql);
    $rows = [];
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $row['sale'] = round((float)$row['sale'], 2);
        $row['cost'] = round((float)$row['cost'], 2);
        $row['profit'] = round($row['sale'] - $row['cost'], 2);
        $rows[] = $row;
    }
    return $rows;
}

function partner_shop_purchase_no($conn)
{
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $no = 'PUR-' . date('ymd') . '-' . random_int(1000, 9999);
        $taken = (int)mysqli_fetch_row(mysqli_query($conn, "SELECT (SELECT COUNT(*) FROM purchases WHERE purchase_no='" . mysqli_real_escape_string($conn, $no) . "') + (SELECT COUNT(*) FROM transactions WHERE txn_no='" . mysqli_real_escape_string($conn, $no) . "')"))[0];
        if ($taken === 0) return $no;
    }
    return 'PUR-' . date('ymd') . '-' . random_int(10000, 99999);
}

/*
 * Bring a product from the partner into the selling branch: a due purchase from the partner's
 * vendor record and a FIFO batch at the agreed cost. The product's own purchase and sale
 * prices are left unchanged. Call inside a transaction. Returns [purchase_id, purchase_no].
 */
function partner_shop_bring($conn, $user_id, $branch_id, array $partner, $product_id, $variant_name, $qty, $unit_cost, $serial_text = '', $note = '')
{
    return partner_shop_bring_items($conn, $user_id, $branch_id, $partner, [[
        'product_id' => $product_id, 'variant_name' => $variant_name, 'qty' => $qty, 'unit_cost' => $unit_cost, 'serials' => $serial_text,
    ]], $note);
}

/*
 * Several products brought at once: one due purchase with a line for each product (each with its
 * own variant, quantity, cost and serials) and a FIFO batch for each line.
 * $items: [['product_id', 'variant_name', 'qty', 'unit_cost', 'serials'], ...]. Call inside a
 * transaction. Returns [purchase_id, purchase_no].
 * $stock_branch_id: the branch the stock (and serials) go into, chosen by the admin under Multi Branch;
 * 0 = the partner's branch. The purchase (what is owed to the partner) stays with the partner's branch.
 */
function partner_shop_bring_items($conn, $user_id, $branch_id, array $partner, array $items, $note = '', $stock_branch_id = 0)
{
    $user_id = (int)$user_id;
    $branch_id = (int)$branch_id;
    if ($branch_id <= 0) throw new RuntimeException('Select a branch first.');
    $stock_branch = (int)$stock_branch_id > 0 ? (int)$stock_branch_id : $branch_id;
    $lines = [];
    foreach (array_values($items) as $index => $item) {
        $product_id = (int)($item['product_id'] ?? 0);
        $variant_name = trim((string)($item['variant_name'] ?? ''));
        $qty = trim((string)($item['qty'] ?? ''));
        $unit_cost = round((float)($item['unit_cost'] ?? 0), 2);
        $where = count($items) > 1 ? ' (line ' . ($index + 1) . ')' : '';
        $product = mysqli_fetch_assoc(mysqli_query($conn, "SELECT p.id, p.product_name FROM products p INNER JOIN product_categories c ON c.id=p.category_id AND c.user_id=p.user_id WHERE p.id={$product_id} AND p.user_id={$user_id} AND p.status='active' AND c.category_type='stock_product' LIMIT 1"));
        if (!$product) throw new RuntimeException('Select an active stock product' . $where . '.');
        if ((string)(int)$qty !== $qty || (int)$qty <= 0) throw new RuntimeException($product['product_name'] . ': quantity must be a whole number of at least 1.');
        if (!is_finite($unit_cost) || $unit_cost <= 0) throw new RuntimeException($product['product_name'] . ': enter the purchase price (cost) agreed with the partner.');
        $variants = product_variant_names($conn, $product_id, $user_id);
        if ($variants && !in_array($variant_name, $variants, true)) throw new RuntimeException($product['product_name'] . ': select the variant brought from the partner.');
        if (!$variants) $variant_name = '';
        $lines[] = ['product' => $product, 'product_id' => $product_id, 'variant_name' => $variant_name, 'qty' => (int)$qty, 'unit_cost' => $unit_cost,
            'total' => round((int)$qty * $unit_cost, 2), 'serials' => (string)($item['serials'] ?? '')];
    }
    if (!$lines) throw new RuntimeException('Add at least one product.');

    $total = round(array_sum(array_column($lines, 'total')), 2);
    $purchase_no = partner_shop_purchase_no($conn);
    $date = date('Y-m-d');
    $wallet_id = 0;
    $paid = 0.0;
    $status = 'due';
    $notes = trim('Partner Shop: brought for sale' . (trim((string)$note) !== '' ? ' — ' . trim((string)$note) : ''));
    $supplier_id = (int)$partner['supplier_id'];
    $stmt = mysqli_prepare($conn, 'INSERT INTO purchases (user_id, branch_id, purchase_no, supplier_id, payment_wallet_id, purchase_date, total_amount, paid_amount, due_amount, payment_status, notes) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    mysqli_stmt_bind_param($stmt, 'iisiisdddss', $user_id, $branch_id, $purchase_no, $supplier_id, $wallet_id, $date, $total, $paid, $total, $status, $notes);
    if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('The purchase could not be saved.');
    $purchase_id = (int)mysqli_insert_id($conn);

    $item_stmt = mysqli_prepare($conn, 'INSERT INTO purchase_items (purchase_id, product_id, variant_name, quantity, unit_cost, total_cost) VALUES (?,?,?,?,?,?)');
    $stock_stmt = mysqli_prepare($conn, "INSERT INTO stock_transactions (user_id, product_id, transaction_type, quantity, note, txn_date, reference_no) VALUES (?,?,'stock_in',?,?,?,?)");
    $stock_note = 'Partner Shop';
    foreach ($lines as $line) {
        $product_id = $line['product_id'];
        $variant_name = $line['variant_name'];
        $qty = $line['qty'];
        $unit_cost = $line['unit_cost'];
        $line_total = $line['total'];
        mysqli_stmt_bind_param($item_stmt, 'iisidd', $purchase_id, $product_id, $variant_name, $qty, $unit_cost, $line_total);
        if (!mysqli_stmt_execute($item_stmt)) throw new RuntimeException('The purchase item could not be saved.');

        // Product Serial: one serial for each piece brought.
        if (product_serial_feature_enabled() && product_serial_is_enabled($conn, $user_id, $product_id)) {
            $serials = product_serial_parse($line['serials']);
            product_serial_check_counts([$variant_name => $serials], [$variant_name => $qty], $line['product']['product_name'] . ' serials');
            product_serial_add($conn, $user_id, $product_id, $variant_name, $serials, $stock_branch, 'purchase', $purchase_id);
        }

        if (!fifo_inventory_create_batch($conn, $user_id, $product_id, $qty, $unit_cost, 'purchase', $purchase_id, $purchase_no, $date, $stock_branch, $variant_name)) {
            throw new RuntimeException('Stock could not be added.');
        }
        mysqli_query($conn, "UPDATE products SET current_stock = current_stock + {$qty} WHERE id={$product_id} AND user_id={$user_id}");
        mysqli_stmt_bind_param($stock_stmt, 'iidsss', $user_id, $product_id, $qty, $stock_note, $date, $purchase_no);
        mysqli_stmt_execute($stock_stmt);
    }

    return [$purchase_id, $purchase_no];
}

/*
 * Pay the partner in cash from one wallet of the branch: its due purchases are cleared oldest
 * first, each part saved as a normal vendor due payment. Call inside a transaction.
 */
function partner_shop_settlement_table_exists($conn)
{
    static $exists = null;
    if ($exists === null) {
        $table = mysqli_query($conn, "SHOW TABLES LIKE 'partner_settlements'");
        $exists = $table && mysqli_num_rows($table) > 0;
    }
    return $exists;
}

function partner_shop_settled_total($conn, $user_id, $partner_id)
{
    if (!partner_shop_settlement_table_exists($conn)) return 0.0;
    $result = mysqli_query($conn, 'SELECT COALESCE(SUM(amount),0) FROM partner_settlements WHERE user_id=' . (int)$user_id . ' AND partner_id=' . (int)$partner_id);
    return round((float)($result ? mysqli_fetch_row($result)[0] : 0), 2);
}

// Purchases from the partner still due, and its invoices / opening dues still due (oldest first),
// locked for the settlement.
function partner_shop_open_dues($conn, $user_id, array $partner)
{
    $user_id = (int)$user_id;
    $supplier_id = (int)$partner['supplier_id'];
    $customer_id = (int)$partner['customer_id'];
    $result = mysqli_query($conn, "SELECT id, purchase_no, paid_amount, due_amount FROM purchases WHERE user_id={$user_id} AND supplier_id={$supplier_id} AND due_amount>0 ORDER BY purchase_date ASC, id ASC FOR UPDATE");
    $purchases = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
    $entries = [];
    $result = mysqli_query($conn, "SELECT id, branch_id, invoice_no AS ref, invoice_date AS entry_date, paid_amount, due_amount FROM invoices WHERE user_id={$user_id} AND customer_id={$customer_id} AND accounting_status='posted' AND due_amount>0 FOR UPDATE");
    while ($result && ($row = mysqli_fetch_assoc($result))) $entries[] = ['type' => 'invoice'] + $row;
    $result = mysqli_query($conn, "SELECT id, branch_id, due_no AS ref, entry_date, paid_amount, due_amount FROM customer_opening_dues WHERE user_id={$user_id} AND customer_id={$customer_id} AND due_amount>0 FOR UPDATE");
    while ($result && ($row = mysqli_fetch_assoc($result))) $entries[] = ['type' => 'opening_due'] + $row;
    usort($entries, static fn($a, $b) => [(string)$a['entry_date'], (int)$a['id']] <=> [(string)$b['entry_date'], (int)$b['id']]);
    return [$purchases, $entries];
}

// The most that can be settled now: the smaller of the two dues.
function partner_shop_settle_limit($conn, $user_id, array $partner)
{
    $user_id = (int)$user_id;
    $we_owe = (float)mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(due_amount),0) FROM purchases WHERE user_id={$user_id} AND supplier_id=" . (int)$partner['supplier_id'] . " AND due_amount>0"))[0];
    $they_owe = (float)mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(due_amount),0) FROM invoices WHERE user_id={$user_id} AND customer_id=" . (int)$partner['customer_id'] . " AND accounting_status='posted' AND due_amount>0"))[0];
    $they_owe += (float)mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(due_amount),0) FROM customer_opening_dues WHERE user_id={$user_id} AND customer_id=" . (int)$partner['customer_id'] . " AND due_amount>0"))[0];
    return round(max(0, min($we_owe, $they_owe)), 2);
}

/*
 * Settle: clear $amount of what you owe the partner against the same amount of what it owes you.
 * Vendor side: payments on its purchases (oldest first) with no wallet; customer side: payments
 * on its invoices / opening dues (oldest first). No wallet, no expense: no money moved.
 * Call inside a transaction (after ensure_partner_shop_schema). Returns the settlement number.
 */
function partner_shop_settle($conn, $user_id, $branch_id, array $partner, $amount, $note = '')
{
    $user_id = (int)$user_id;
    $branch_id = (int)$branch_id;
    $amount = round((float)$amount, 2);
    if (!is_finite($amount) || $amount <= 0) throw new RuntimeException('Enter the amount to settle.');
    [$purchases, $entries] = partner_shop_open_dues($conn, $user_id, $partner);
    $we_owe = round(array_sum(array_map(static fn($p) => (float)$p['due_amount'], $purchases)), 2);
    $they_owe = round(array_sum(array_map(static fn($e) => (float)$e['due_amount'], $entries)), 2);
    $limit = round(min($we_owe, $they_owe), 2);
    if ($limit <= 0) throw new RuntimeException('Nothing to settle: one side owes nothing.');
    if ($amount > $limit + 0.004) throw new RuntimeException('You can settle up to BDT ' . number_format($limit, 2) . ' (the smaller of the two dues).');

    $settle_no = generate_short_unique_txn_no($conn, 'PSET');
    $note = trim(mb_substr((string)$note, 0, 200));
    $text = partner_settlement_note($settle_no) . ($note !== '' ? ' - ' . $note : '');
    $date = date('Y-m-d');
    $supplier_id = (int)$partner['supplier_id'];
    $customer_id = (int)$partner['customer_id'];
    $no_wallet = 0;

    // What you owe: purchases, oldest first.
    $supplier_ids = [];
    $left = $amount;
    foreach ($purchases as $purchase) {
        if ($left <= 0.004) break;
        $part = round(min($left, (float)$purchase['due_amount']), 2);
        $left = round($left - $part, 2);
        $paid = round((float)$purchase['paid_amount'] + $part, 2);
        $due = round((float)$purchase['due_amount'] - $part, 2);
        $status = $due <= 0.004 ? 'paid' : 'partial';
        $purchase_id = (int)$purchase['id'];
        $stmt = mysqli_prepare($conn, 'UPDATE purchases SET paid_amount=?, due_amount=?, payment_status=? WHERE id=? AND user_id=?');
        mysqli_stmt_bind_param($stmt, 'ddsii', $paid, $due, $status, $purchase_id, $user_id);
        mysqli_stmt_execute($stmt);
        $stmt = mysqli_prepare($conn, 'INSERT INTO supplier_payments (branch_id, user_id, supplier_id, purchase_id, wallet_id, amount, payment_date, note) VALUES (?,?,?,?,?,?,?,?)');
        mysqli_stmt_bind_param($stmt, 'iiiiidss', $branch_id, $user_id, $supplier_id, $purchase_id, $no_wallet, $part, $date, $text);
        if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('The settlement could not be saved.');
        $supplier_ids[] = (int)mysqli_insert_id($conn);
    }

    // What they owe: invoices and opening dues, oldest first.
    $customer_ids = [];
    $left = $amount;
    foreach ($entries as $entry) {
        if ($left <= 0.004) break;
        $part = round(min($left, (float)$entry['due_amount']), 2);
        $left = round($left - $part, 2);
        $paid = round((float)$entry['paid_amount'] + $part, 2);
        $due = round((float)$entry['due_amount'] - $part, 2);
        $status = $due <= 0.004 ? 'paid' : 'partial';
        $due = max(0, $due);
        $entry_id = (int)$entry['id'];
        $entry_branch = (int)$entry['branch_id'] > 0 ? (int)$entry['branch_id'] : $branch_id;
        $invoice_id = $entry['type'] === 'invoice' ? $entry_id : null;
        $opening_id = $entry['type'] === 'invoice' ? null : $entry_id;
        $stmt = mysqli_prepare($conn, 'INSERT INTO customer_payments (branch_id, user_id, customer_id, invoice_id, opening_due_id, amount, payment_date, note, receipt_no) VALUES (?,?,?,?,?,?,?,?,?)');
        mysqli_stmt_bind_param($stmt, 'iiiiidsss', $entry_branch, $user_id, $customer_id, $invoice_id, $opening_id, $part, $date, $text, $settle_no);
        if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('The settlement could not be saved.');
        $customer_ids[] = (int)mysqli_insert_id($conn);
        if ($entry['type'] === 'invoice') {
            $stmt = mysqli_prepare($conn, 'UPDATE invoices SET paid_amount=?, due_amount=?, payment_status=? WHERE id=? AND user_id=?');
        } else {
            $stmt = mysqli_prepare($conn, 'UPDATE customer_opening_dues SET paid_amount=?, due_amount=?, status=? WHERE id=? AND user_id=?');
        }
        mysqli_stmt_bind_param($stmt, 'ddsii', $paid, $due, $status, $entry_id, $user_id);
        mysqli_stmt_execute($stmt);
    }

    $partner_id = (int)$partner['id'];
    $created_by = (int)($_SESSION['login_user_id'] ?? $user_id);
    $supplier_json = json_encode($supplier_ids);
    $customer_json = json_encode($customer_ids);
    $stmt = mysqli_prepare($conn, 'INSERT INTO partner_settlements (user_id, branch_id, partner_id, settle_no, amount, settle_date, note, supplier_payment_ids, customer_payment_ids, created_by) VALUES (?,?,?,?,?,?,?,?,?,?)');
    mysqli_stmt_bind_param($stmt, 'iiisdssssi', $user_id, $branch_id, $partner_id, $settle_no, $amount, $date, $note, $supplier_json, $customer_json, $created_by);
    if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('The settlement could not be saved.');
    return $settle_no;
}

// Undo a settlement: both dues come back exactly as they were. Call inside a transaction.
function partner_shop_settle_undo($conn, $user_id, array $partner, $settlement_id)
{
    $user_id = (int)$user_id;
    $settlement_id = (int)$settlement_id;
    $result = mysqli_query($conn, 'SELECT * FROM partner_settlements WHERE id=' . $settlement_id . ' AND user_id=' . $user_id . ' AND partner_id=' . (int)$partner['id'] . ' LIMIT 1 FOR UPDATE');
    $settlement = $result ? mysqli_fetch_assoc($result) : null;
    if (!$settlement) throw new RuntimeException('Settlement not found.');
    $status_of = static fn($paid, $due) => $due <= 0.004 ? 'paid' : ($paid > 0.004 ? 'partial' : 'due');

    $ids = array_filter(array_map('intval', json_decode((string)$settlement['supplier_payment_ids'], true) ?: []));
    if ($ids) {
        $result = mysqli_query($conn, 'SELECT id, purchase_id, amount FROM supplier_payments WHERE user_id=' . $user_id . ' AND id IN (' . implode(',', $ids) . ') FOR UPDATE');
        while ($result && ($payment = mysqli_fetch_assoc($result))) {
            $purchase = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT paid_amount, due_amount FROM purchases WHERE id=' . (int)$payment['purchase_id'] . ' AND user_id=' . $user_id . ' FOR UPDATE'));
            if ($purchase) {
                $paid = max(0, round((float)$purchase['paid_amount'] - (float)$payment['amount'], 2));
                $due = round((float)$purchase['due_amount'] + (float)$payment['amount'], 2);
                $status = $status_of($paid, $due);
                $purchase_id = (int)$payment['purchase_id'];
                $stmt = mysqli_prepare($conn, 'UPDATE purchases SET paid_amount=?, due_amount=?, payment_status=? WHERE id=? AND user_id=?');
                mysqli_stmt_bind_param($stmt, 'ddsii', $paid, $due, $status, $purchase_id, $user_id);
                mysqli_stmt_execute($stmt);
            }
            mysqli_query($conn, 'DELETE FROM supplier_payments WHERE id=' . (int)$payment['id'] . ' AND user_id=' . $user_id);
        }
    }

    $ids = array_filter(array_map('intval', json_decode((string)$settlement['customer_payment_ids'], true) ?: []));
    if ($ids) {
        $result = mysqli_query($conn, 'SELECT id, invoice_id, opening_due_id, amount FROM customer_payments WHERE user_id=' . $user_id . ' AND id IN (' . implode(',', $ids) . ') FOR UPDATE');
        while ($result && ($payment = mysqli_fetch_assoc($result))) {
            $is_invoice = (int)$payment['invoice_id'] > 0;
            $doc_id = $is_invoice ? (int)$payment['invoice_id'] : (int)$payment['opening_due_id'];
            $table = $is_invoice ? 'invoices' : 'customer_opening_dues';
            $status_column = $is_invoice ? 'payment_status' : 'status';
            $doc = $doc_id > 0 ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT paid_amount, due_amount FROM {$table} WHERE id={$doc_id} AND user_id={$user_id} FOR UPDATE")) : null;
            if ($doc) {
                $paid = max(0, round((float)$doc['paid_amount'] - (float)$payment['amount'], 2));
                $due = round((float)$doc['due_amount'] + (float)$payment['amount'], 2);
                $status = $status_of($paid, $due);
                $stmt = mysqli_prepare($conn, "UPDATE {$table} SET paid_amount=?, due_amount=?, {$status_column}=? WHERE id=? AND user_id=?");
                mysqli_stmt_bind_param($stmt, 'ddsii', $paid, $due, $status, $doc_id, $user_id);
                mysqli_stmt_execute($stmt);
            }
            mysqli_query($conn, 'DELETE FROM customer_payments WHERE id=' . (int)$payment['id'] . ' AND user_id=' . $user_id);
        }
    }

    mysqli_query($conn, 'DELETE FROM partner_settlements WHERE id=' . $settlement_id . ' AND user_id=' . $user_id);
    return (string)$settlement['settle_no'];
}

function partner_shop_discount_table_exists($conn)
{
    static $exists = null;
    if ($exists === null) {
        $table = mysqli_query($conn, "SHOW TABLES LIKE 'partner_discounts'");
        $exists = $table && mysqli_num_rows($table) > 0;
    }
    return $exists;
}

// ['given' => total, 'received' => total] of a partner's discounts.
function partner_shop_discount_totals($conn, $user_id, $partner_id)
{
    $totals = ['given' => 0.0, 'received' => 0.0];
    if (!partner_shop_discount_table_exists($conn)) return $totals;
    $result = mysqli_query($conn, 'SELECT direction, COALESCE(SUM(amount),0) FROM partner_discounts WHERE user_id=' . (int)$user_id . ' AND partner_id=' . (int)$partner_id . ' GROUP BY direction');
    while ($result && ($row = mysqli_fetch_row($result))) {
        if (isset($totals[$row[0]])) $totals[$row[0]] = round((float)$row[1], 2);
    }
    return $totals;
}

/*
 * Discount: $amount taken off one due of the partner without money moving.
 *   given    — off what they owe you (with Receive from Partner): their invoices / opening dues,
 *              oldest first, as customer payments with receipt_no "PDIS-…" and no wallet.
 *   received — off what you owe them (with Pay): their purchases, oldest first, as vendor payments
 *              with no wallet and the note "Partner discount PDIS-…" (no expense: no money left).
 * Profit Report: given is taken off the profit (Discount Given), received is added (Discount Received).
 * Call inside a transaction. Returns the discount number.
 */
function partner_shop_discount_add($conn, $user_id, $branch_id, array $partner, $direction, $amount, $ref_no = '', $note = '')
{
    $user_id = (int)$user_id;
    $branch_id = (int)$branch_id;
    $amount = round((float)$amount, 2);
    $direction = $direction === 'received' ? 'received' : 'given';
    if (!is_finite($amount) || $amount <= 0) throw new RuntimeException('Enter the discount amount.');
    [$purchases, $entries] = partner_shop_open_dues($conn, $user_id, $partner);
    $lines = $direction === 'given' ? $entries : $purchases;
    $open = round(array_sum(array_map(static fn($line) => (float)$line['due_amount'], $lines)), 2);
    if ($amount > $open + 0.004) {
        throw new RuntimeException('The discount is more than ' . ($direction === 'given' ? 'they still owe you' : 'you still owe them') . ' (BDT ' . number_format($open, 2) . ').');
    }

    $discount_no = generate_short_unique_txn_no($conn, 'PDIS');
    $note = trim(mb_substr((string)$note, 0, 200));
    $text = partner_discount_note($discount_no) . ($note !== '' ? ' - ' . $note : '');
    $date = date('Y-m-d');
    $supplier_ids = [];
    $customer_ids = [];
    $left = $amount;
    foreach ($lines as $line) {
        if ($left <= 0.004) break;
        $part = round(min($left, (float)$line['due_amount']), 2);
        $left = round($left - $part, 2);
        $paid = round((float)$line['paid_amount'] + $part, 2);
        $due = max(0, round((float)$line['due_amount'] - $part, 2));
        $status = $due <= 0.004 ? 'paid' : 'partial';
        $line_id = (int)$line['id'];
        if ($direction === 'received') {
            $supplier_id = (int)$partner['supplier_id'];
            $no_wallet = 0;
            $stmt = mysqli_prepare($conn, 'UPDATE purchases SET paid_amount=?, due_amount=?, payment_status=? WHERE id=? AND user_id=?');
            mysqli_stmt_bind_param($stmt, 'ddsii', $paid, $due, $status, $line_id, $user_id);
            mysqli_stmt_execute($stmt);
            $stmt = mysqli_prepare($conn, 'INSERT INTO supplier_payments (branch_id, user_id, supplier_id, purchase_id, wallet_id, amount, payment_date, note) VALUES (?,?,?,?,?,?,?,?)');
            mysqli_stmt_bind_param($stmt, 'iiiiidss', $branch_id, $user_id, $supplier_id, $line_id, $no_wallet, $part, $date, $text);
            if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('The discount could not be saved.');
            $supplier_ids[] = (int)mysqli_insert_id($conn);
        } else {
            $customer_id = (int)$partner['customer_id'];
            $line_branch = (int)$line['branch_id'] > 0 ? (int)$line['branch_id'] : $branch_id;
            $invoice_id = $line['type'] === 'invoice' ? $line_id : null;
            $opening_id = $line['type'] === 'invoice' ? null : $line_id;
            $stmt = mysqli_prepare($conn, 'INSERT INTO customer_payments (branch_id, user_id, customer_id, invoice_id, opening_due_id, amount, payment_date, note, receipt_no) VALUES (?,?,?,?,?,?,?,?,?)');
            mysqli_stmt_bind_param($stmt, 'iiiiidsss', $line_branch, $user_id, $customer_id, $invoice_id, $opening_id, $part, $date, $text, $discount_no);
            if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('The discount could not be saved.');
            $customer_ids[] = (int)mysqli_insert_id($conn);
            $stmt = $line['type'] === 'invoice'
                ? mysqli_prepare($conn, 'UPDATE invoices SET paid_amount=?, due_amount=?, payment_status=? WHERE id=? AND user_id=?')
                : mysqli_prepare($conn, 'UPDATE customer_opening_dues SET paid_amount=?, due_amount=?, status=? WHERE id=? AND user_id=?');
            mysqli_stmt_bind_param($stmt, 'ddsii', $paid, $due, $status, $line_id, $user_id);
            mysqli_stmt_execute($stmt);
        }
    }

    $partner_id = (int)$partner['id'];
    $created_by = (int)($_SESSION['login_user_id'] ?? $user_id);
    $ref_no = trim(mb_substr((string)$ref_no, 0, 60));
    $supplier_json = json_encode($supplier_ids);
    $customer_json = json_encode($customer_ids);
    $stmt = mysqli_prepare($conn, 'INSERT INTO partner_discounts (user_id, branch_id, partner_id, direction, discount_no, ref_no, amount, discount_date, note, supplier_payment_ids, customer_payment_ids, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    mysqli_stmt_bind_param($stmt, 'iiisssdssssi', $user_id, $branch_id, $partner_id, $direction, $discount_no, $ref_no, $amount, $date, $note, $supplier_json, $customer_json, $created_by);
    if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('The discount could not be saved.');
    return $discount_no;
}

// Undo a discount: the due comes back exactly as it was. Call inside a transaction. Returns its row.
function partner_shop_discount_undo($conn, $user_id, array $partner, $discount_id)
{
    $user_id = (int)$user_id;
    $discount_id = (int)$discount_id;
    $result = mysqli_query($conn, 'SELECT * FROM partner_discounts WHERE id=' . $discount_id . ' AND user_id=' . $user_id . ' AND partner_id=' . (int)$partner['id'] . ' LIMIT 1 FOR UPDATE');
    $discount = $result ? mysqli_fetch_assoc($result) : null;
    if (!$discount) throw new RuntimeException('Discount not found.');
    $status_of = static fn($paid, $due) => $due <= 0.004 ? 'paid' : ($paid > 0.004 ? 'partial' : 'due');

    $ids = array_filter(array_map('intval', json_decode((string)$discount['supplier_payment_ids'], true) ?: []));
    if ($ids) {
        $result = mysqli_query($conn, 'SELECT id, purchase_id, amount FROM supplier_payments WHERE user_id=' . $user_id . ' AND id IN (' . implode(',', $ids) . ') FOR UPDATE');
        while ($result && ($payment = mysqli_fetch_assoc($result))) {
            $purchase_id = (int)$payment['purchase_id'];
            $purchase = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT paid_amount, due_amount FROM purchases WHERE id=' . $purchase_id . ' AND user_id=' . $user_id . ' FOR UPDATE'));
            if ($purchase) {
                $paid = max(0, round((float)$purchase['paid_amount'] - (float)$payment['amount'], 2));
                $due = round((float)$purchase['due_amount'] + (float)$payment['amount'], 2);
                $status = $status_of($paid, $due);
                $stmt = mysqli_prepare($conn, 'UPDATE purchases SET paid_amount=?, due_amount=?, payment_status=? WHERE id=? AND user_id=?');
                mysqli_stmt_bind_param($stmt, 'ddsii', $paid, $due, $status, $purchase_id, $user_id);
                mysqli_stmt_execute($stmt);
            }
            mysqli_query($conn, 'DELETE FROM supplier_payments WHERE id=' . (int)$payment['id'] . ' AND user_id=' . $user_id);
        }
    }

    $ids = array_filter(array_map('intval', json_decode((string)$discount['customer_payment_ids'], true) ?: []));
    if ($ids) {
        $result = mysqli_query($conn, 'SELECT id, invoice_id, opening_due_id, amount FROM customer_payments WHERE user_id=' . $user_id . ' AND id IN (' . implode(',', $ids) . ') FOR UPDATE');
        while ($result && ($payment = mysqli_fetch_assoc($result))) {
            $is_invoice = (int)$payment['invoice_id'] > 0;
            $doc_id = $is_invoice ? (int)$payment['invoice_id'] : (int)$payment['opening_due_id'];
            $table = $is_invoice ? 'invoices' : 'customer_opening_dues';
            $status_column = $is_invoice ? 'payment_status' : 'status';
            $doc = $doc_id > 0 ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT paid_amount, due_amount FROM {$table} WHERE id={$doc_id} AND user_id={$user_id} FOR UPDATE")) : null;
            if ($doc) {
                $paid = max(0, round((float)$doc['paid_amount'] - (float)$payment['amount'], 2));
                $due = round((float)$doc['due_amount'] + (float)$payment['amount'], 2);
                $status = $status_of($paid, $due);
                $stmt = mysqli_prepare($conn, "UPDATE {$table} SET paid_amount=?, due_amount=?, {$status_column}=? WHERE id=? AND user_id=?");
                mysqli_stmt_bind_param($stmt, 'ddsii', $paid, $due, $status, $doc_id, $user_id);
                mysqli_stmt_execute($stmt);
            }
            mysqli_query($conn, 'DELETE FROM customer_payments WHERE id=' . (int)$payment['id'] . ' AND user_id=' . $user_id);
        }
    }

    mysqli_query($conn, 'DELETE FROM partner_discounts WHERE id=' . $discount_id . ' AND user_id=' . $user_id);
    return $discount;
}

// The discounts that came with a receipt / payment ($ref_no), undone (its Edit / Del). Returns their total.
function partner_shop_discount_undo_by_ref($conn, $user_id, array $partner, $ref_no, $direction = '')
{
    $ref_no = trim((string)$ref_no);
    if ($ref_no === '' || !partner_shop_discount_table_exists($conn)) return 0.0;
    $stmt = mysqli_prepare($conn, 'SELECT id, direction FROM partner_discounts WHERE user_id=? AND partner_id=? AND ref_no=?');
    $user_id = (int)$user_id;
    $partner_id = (int)$partner['id'];
    mysqli_stmt_bind_param($stmt, 'iis', $user_id, $partner_id, $ref_no);
    mysqli_stmt_execute($stmt);
    $total = 0.0;
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC) as $row) {
        if ($direction !== '' && $row['direction'] !== $direction) continue;
        $undone = partner_shop_discount_undo($conn, $user_id, $partner, (int)$row['id']);
        $total += (float)$undone['amount'];
    }
    return round($total, 2);
}

// The discount that came with a receipt / payment ($ref_no): its amount (0 when none).
function partner_shop_discount_for_ref($conn, $user_id, $ref_no)
{
    $ref_no = trim((string)$ref_no);
    if ($ref_no === '' || !partner_shop_discount_table_exists($conn)) return 0.0;
    $stmt = mysqli_prepare($conn, 'SELECT COALESCE(SUM(amount),0) FROM partner_discounts WHERE user_id=? AND ref_no=?');
    $user_id = (int)$user_id;
    mysqli_stmt_bind_param($stmt, 'is', $user_id, $ref_no);
    mysqli_stmt_execute($stmt);
    return round((float)(mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0] ?? 0), 2);
}

/*
 * Remove a receipt received from the partner (Receive from Partner): every due line it cleared
 * gets its due back and the money comes out of the wallet(s) it went into. With
 * $check_wallet the wallet must still hold the money (a plain delete); an edit takes it out
 * and puts the new amount straight back. Call inside a transaction.
 * Returns ['amount' => total, 'date' => payment date, 'wallet_id' => first wallet].
 */
function partner_shop_receipt_delete($conn, $user_id, array $partner, $receipt_no, $check_wallet = true)
{
    $user_id = (int)$user_id;
    $customer_id = (int)$partner['customer_id'];
    $receipt_no = trim((string)$receipt_no);
    if ($receipt_no === '' || strncmp($receipt_no, 'PSET-', 5) === 0 || strncmp($receipt_no, 'PDIS-', 5) === 0) throw new RuntimeException('Receipt not found.');
    $status_of = static fn($paid, $due) => $due <= 0.004 ? 'paid' : ($paid > 0.004 ? 'partial' : 'due');

    $stmt = mysqli_prepare($conn, 'SELECT id, invoice_id, opening_due_id, amount, payment_date FROM customer_payments WHERE user_id=? AND customer_id=? AND receipt_no=? FOR UPDATE');
    mysqli_stmt_bind_param($stmt, 'iis', $user_id, $customer_id, $receipt_no);
    mysqli_stmt_execute($stmt);
    $payments = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    if (!$payments) throw new RuntimeException('Receipt ' . $receipt_no . ' was not found for this partner.');

    $like = $receipt_no . '-%';
    $stmt = mysqli_prepare($conn, "SELECT t.id, t.wallet_id, t.amount, w.wallet_name, w.balance FROM transactions t LEFT JOIN wallets w ON w.id=t.wallet_id AND w.user_id=t.user_id WHERE t.user_id=? AND t.transaction_type='receive_payment' AND (t.txn_no=? OR t.txn_no LIKE ?) ORDER BY t.id FOR UPDATE");
    mysqli_stmt_bind_param($stmt, 'iss', $user_id, $receipt_no, $like);
    mysqli_stmt_execute($stmt);
    $transactions = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);

    if ($check_wallet) {
        foreach ($transactions as $txn) {
            if ($txn['balance'] !== null && (float)$txn['balance'] + 0.004 < (float)$txn['amount']) {
                throw new RuntimeException(($txn['wallet_name'] ?: 'The wallet') . ' has only ' . number_format((float)$txn['balance'], 2) . ', so this receipt of ' . number_format((float)$txn['amount'], 2) . ' cannot be taken out of it.');
            }
        }
    }

    $total = 0.0;
    foreach ($payments as $payment) {
        $total += (float)$payment['amount'];
        $is_invoice = (int)$payment['invoice_id'] > 0;
        $doc_id = $is_invoice ? (int)$payment['invoice_id'] : (int)$payment['opening_due_id'];
        $table = $is_invoice ? 'invoices' : 'customer_opening_dues';
        $status_column = $is_invoice ? 'payment_status' : 'status';
        $doc = $doc_id > 0 ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT paid_amount, due_amount FROM {$table} WHERE id={$doc_id} AND user_id={$user_id} FOR UPDATE")) : null;
        if ($doc) {
            $paid = max(0, round((float)$doc['paid_amount'] - (float)$payment['amount'], 2));
            $due = round((float)$doc['due_amount'] + (float)$payment['amount'], 2);
            $status = $status_of($paid, $due);
            $stmt = mysqli_prepare($conn, "UPDATE {$table} SET paid_amount=?, due_amount=?, {$status_column}=? WHERE id=? AND user_id=?");
            mysqli_stmt_bind_param($stmt, 'ddsii', $paid, $due, $status, $doc_id, $user_id);
            mysqli_stmt_execute($stmt);
        }
        mysqli_query($conn, 'DELETE FROM customer_payments WHERE id=' . (int)$payment['id'] . ' AND user_id=' . $user_id);
    }

    foreach ($transactions as $txn) {
        $wallet_id = (int)$txn['wallet_id'];
        $amount = (float)$txn['amount'];
        $stmt = mysqli_prepare($conn, 'UPDATE wallets SET balance=balance-? WHERE id=? AND user_id=?');
        mysqli_stmt_bind_param($stmt, 'dii', $amount, $wallet_id, $user_id);
        mysqli_stmt_execute($stmt);
        mysqli_query($conn, 'DELETE FROM transactions WHERE id=' . (int)$txn['id'] . ' AND user_id=' . $user_id);
    }

    return ['amount' => round($total, 2), 'date' => (string)$payments[0]['payment_date'], 'wallet_id' => (int)($transactions[0]['wallet_id'] ?? 0)];
}

// Opening due of the partner: change its amount (not below what is already paid on it) or
// delete it (only while nothing is paid on it). Call inside a transaction.
function partner_shop_opening_due_change($conn, $user_id, array $partner, $opening_id, $new_amount = null)
{
    $user_id = (int)$user_id;
    $opening_id = (int)$opening_id;
    $customer_id = (int)$partner['customer_id'];
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, amount, paid_amount FROM customer_opening_dues WHERE id={$opening_id} AND user_id={$user_id} AND customer_id={$customer_id} LIMIT 1 FOR UPDATE"));
    if (!$row) throw new RuntimeException('Opening due not found.');
    $paid = round((float)$row['paid_amount'], 2);

    if ($new_amount === null) {
        if ($paid > 0.004) throw new RuntimeException('BDT ' . number_format($paid, 2) . ' is already received against this opening due: delete those receipts first.');
        mysqli_query($conn, "DELETE FROM customer_opening_dues WHERE id={$opening_id} AND user_id={$user_id}");
        return;
    }

    $new_amount = round((float)$new_amount, 2);
    if (!is_finite($new_amount) || $new_amount <= 0) throw new RuntimeException('Enter an opening due above 0.');
    if ($new_amount + 0.004 < $paid) throw new RuntimeException('BDT ' . number_format($paid, 2) . ' is already received against this opening due, so it cannot be less than that.');
    $due = round($new_amount - $paid, 2);
    $status = $due <= 0.004 ? 'paid' : ($paid > 0.004 ? 'partial' : 'due');
    $stmt = mysqli_prepare($conn, 'UPDATE customer_opening_dues SET amount=?, due_amount=?, status=? WHERE id=? AND user_id=?');
    mysqli_stmt_bind_param($stmt, 'ddsii', $new_amount, $due, $status, $opening_id, $user_id);
    mysqli_stmt_execute($stmt);
}

function partner_shop_pay($conn, $user_id, $branch_id, array $partner, $amount, $wallet_id, $note = '', &$payment_ids = [])
{
    $payment_ids = [];
    $user_id = (int)$user_id;
    $branch_id = (int)$branch_id;
    $wallet_id = (int)$wallet_id;
    $amount = round((float)$amount, 2);
    $supplier_id = (int)$partner['supplier_id'];
    if (!is_finite($amount) || $amount <= 0) throw new RuntimeException('Enter the amount paid.');
    stock_require_wallet($conn, $wallet_id, $user_id, $branch_id);
    $wallet = mysqli_fetch_assoc(mysqli_query($conn, "SELECT balance FROM wallets WHERE id={$wallet_id} AND user_id={$user_id} FOR UPDATE"));
    if ($amount > (float)$wallet['balance'] + 0.004) throw new RuntimeException('Not enough balance in the selected wallet.');

    $result = mysqli_query($conn, "SELECT id, purchase_no, paid_amount, due_amount FROM purchases WHERE user_id={$user_id} AND supplier_id={$supplier_id} AND due_amount>0 ORDER BY purchase_date ASC, id ASC FOR UPDATE");
    $purchases = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
    $due = round(array_sum(array_map(fn($p) => (float)$p['due_amount'], $purchases)), 2);
    if ($amount > $due + 0.004) throw new RuntimeException('The amount is more than you owe this partner (BDT ' . number_format($due, 2) . ').');

    $txn_no = generate_short_unique_txn_no($conn, 'SPAY');
    $note = trim((string)$note);
    $date = date('Y-m-d');
    $left = $amount;
    $line = 0;
    foreach ($purchases as $purchase) {
        if ($left <= 0.004) break;
        $part = round(min($left, (float)$purchase['due_amount']), 2);
        $left = round($left - $part, 2);
        $paid_amount = round((float)$purchase['paid_amount'] + $part, 2);
        $due_amount = round((float)$purchase['due_amount'] - $part, 2);
        $status = $due_amount <= 0.004 ? 'paid' : 'partial';
        $purchase_id = (int)$purchase['id'];
        $stmt = mysqli_prepare($conn, 'UPDATE purchases SET paid_amount=?, due_amount=?, payment_status=? WHERE id=? AND user_id=?');
        mysqli_stmt_bind_param($stmt, 'ddsii', $paid_amount, $due_amount, $status, $purchase_id, $user_id);
        mysqli_stmt_execute($stmt);

        $stmt = mysqli_prepare($conn, 'INSERT INTO supplier_payments (branch_id, user_id, supplier_id, purchase_id, wallet_id, amount, payment_date, note) VALUES (?,?,?,?,?,?,?,?)');
        mysqli_stmt_bind_param($stmt, 'iiiiidss', $branch_id, $user_id, $supplier_id, $purchase_id, $wallet_id, $part, $date, $note);
        if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('The payment could not be saved.');
        $payment_id = (int)mysqli_insert_id($conn);
        $payment_ids[] = $payment_id;

        $line++;
        $line_txn_no = $line === 1 ? $txn_no : $txn_no . '-' . $line;
        debit_wallet($conn, $wallet_id, $user_id, $part);
        $text = 'Partner: ' . (string)($partner['name'] ?? '') . ' - Paid (' . $purchase['purchase_no'] . ')';
        record_wallet_transaction($conn, $line_txn_no, $user_id, $wallet_id, 'supplier_payment', $payment_id, $part, $text, $date);
        record_supplier_payment_expense($conn, $user_id, $wallet_id, $part, $date, $text, 'supplier_payment', $payment_id);
    }
    return $txn_no;
}

// Create Invoice: the popup script and the store button beside each line's Stock.
function partner_bring_invoice_script()
{
    $config = ['url' => app_path('sales/partner_bring.php'), 'token' => stock_csrf_token()];
    $src = app_path('assets/js/partner_bring.js') . '?v=' . @filemtime(dirname(__DIR__) . '/assets/js/partner_bring.js');
    return '<script>window.PARTNER_BRING = ' . json_encode($config, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>
<script src="' . htmlspecialchars($src) . '"></script>
<script>
$(function () {
    // After bringing, the line shows its new stock (and each variant its own) without
    // touching the price or quantity already entered.
    function refreshLineStock(row, productId) {
        $.ajax({url: "get_product.php", type: "POST", data: {product_id: productId}, dataType: "json", success: function (res) {
            if (!res.success || String(row.find("select.product").val() || "") !== String(productId)) return;
            var variantStock = res.product.variant_stock || {};
            if ((res.product.variants || []).length) {
                row.data("variant-stock", variantStock);
                row.find(".variant-choice").each(function () {
                    var name = $(this).find("input").val();
                    var count = $(this).find("small");
                    if (!count.length) count = $("<small>").addClass("text-muted ml-auto").appendTo(this);
                    count.text(parseFloat(variantStock[name]) || 0);
                });
                var ticked = row.find(".product-variant").val();
                var total = 0;
                Object.keys(variantStock).forEach(function (name) { total += parseFloat(variantStock[name]) || 0; });
                row.find(".stock").val(ticked ? (parseFloat(variantStock[ticked]) || 0) : total);
            } else {
                row.find(".stock").val(res.product.available_stock);
            }
        }});
    }
    function notice(text) {
        if ($.fn.Toasts || $(document).Toasts) {
            $(document).Toasts("create", {class: "bg-success", title: "Partner Shop", body: $("<div>").text(text).html(), autohide: true, delay: 6000});
        } else {
            alert(text);
        }
    }
    $(document).on("click", ".partner-bring-btn", function () {
        var row = $(this).closest("tr");
        var productId = row.find("select.product").val();
        if (!productId) { alert("Select the product first, then bring it from a partner shop."); return; }
        var stock = parseFloat(row.find(".stock").val());
        var qty = parseInt(row.find(".qty").val(), 10) || 1;
        window.PartnerBring.open({
            productId: productId,
            variantName: row.find(".product-variant").val() || "",
            qty: Math.max(1, qty - (isFinite(stock) && stock > 0 ? stock : 0)),
            onDone: function (result) { refreshLineStock(row, productId); notice(result.message); }
        });
    });
});
</script>';
}


// Ledger amount (You Owe / They Owe): an arrow instead of + / −. ▲ red: that due grew;
// ▼ green: it went down (paid, received or settled). '' for no change.
// The amount of a ledger row, with the price x quantity of each product under it.
function partner_owe_amount_html($value, array $row)
{
    $html = partner_owe_change_html($value);
    // Products listed in Details (each with its price x quantity): the amount stays alone.
    if (!empty($row['items'])) return $html;
    if ($html === '' || empty($row['item_lines'])) return $html;
    foreach ($row['item_lines'] as $line) {
        $html .= '<div style="font-size:11px;color:#000;white-space:nowrap">(' . htmlspecialchars($line) . ')</div>';
    }
    return $html;
}

/*
 * The note the user typed (Pay / Receive / Bring / Give), without the text the app adds itself:
 * purchase "Partner Shop: brought for sale — note", invoice "Given to partner Name" (no note),
 * receipt "Due Collection - INV-… - note". '' when none.
 */
function partner_shop_user_note($kind, $text, array $partner = [])
{
    $text = trim((string)$text);
    if ($text === '') return '';
    if ($kind === 'purchase') {
        if (strpos($text, 'Partner Shop: brought for sale') === 0) {
            $parts = explode(' — ', $text, 2);
            return trim($parts[1] ?? '');
        }
        return $text;
    }
    if ($kind === 'invoice') {
        return $text === 'Given to partner ' . ($partner['name'] ?? '') ? '' : $text;
    }
    if ($kind === 'receive') {
        return preg_match('/^(?:Previous )?Due Collection - \S+ - (.+)$/s', $text, $match) ? trim($match[1]) : '';
    }
    return $text;
}

// "Note: …" in small type under the Ref No of a ledger row ('' when the row has no note).
function partner_ledger_note_html(array $row)
{
    $note = trim((string)($row['note'] ?? ''));
    return $note === '' ? '' : '<div style="font-size:11px;color:#6b7280;line-height:1.3;margin-top:2px;word-break:normal;white-space:normal">Note: ' . htmlspecialchars($note) . '</div>';
}

/*
 * Details of a ledger row (Partner Ledger page, its print and the shared link): the products one
 * under another, each with its price x quantity at the right, a dashed line between them and a
 * number when there are several, so every product of a long invoice / purchase stands apart.
 */
function partner_ledger_details_html(array $row)
{
    $items = $row['items'] ?? [];
    if (!$items) return htmlspecialchars(($row['details'] ?? '') !== '' ? $row['details'] : '-');
    $many = count($items) > 1;
    $html = '';
    foreach (array_values($items) as $index => $item) {
        $html .= '<div style="display:flex;gap:6px;align-items:baseline;padding:2px 0' . ($index > 0 ? ';border-top:1px dashed #94a3b8' : '') . '">'
            . ($many ? '<span style="flex:0 0 auto;min-width:17px;height:17px;line-height:17px;border-radius:50%;background:#dbeafe;color:#1e3a8a;font-size:10px;font-weight:bold;text-align:center;-webkit-print-color-adjust:exact;print-color-adjust:exact">' . ($index + 1) . '</span>' : '')
            . '<span style="flex:1 1 auto;min-width:0">' . htmlspecialchars($item['name']) . '</span>'
            . '<span style="flex:0 0 auto;white-space:nowrap;font-size:11px;font-weight:600;color:#111827">' . htmlspecialchars(str_replace(' x ', ' × ', $item['line'])) . '</span>'
            . '</div>';
    }
    return $html;
}

function partner_owe_change_html($value)
{
    $value = (float)$value;
    if (abs($value) <= 0.004) return '';
    $up = $value > 0;
    return '<span style="white-space:nowrap;color:' . ($up ? '#b91c1c' : '#15803d') . '" title="' . ($up ? 'Due went up' : 'Due went down') . '">'
        . '<small>' . ($up ? '&#9650;' : '&#9660;') . '</small> ' . number_format(abs($value), 2) . '</span>';
}

/*
 * A payment taken with an invoice (no receipt) on the Partner Ledger. Del: it was not received
 * — the due it paid comes back, and the wallet it went into goes down, with that invoice's wallet
 * entry. Edit: the amount changes the same way (up only as far as that due allows).
 * $new_amount 0 deletes it. Call inside a transaction.
 */
function partner_shop_payline_change($conn, $user_id, array $partner, $payment_id, $new_amount = 0.0)
{
    $user_id = (int)$user_id;
    $customer_id = (int)$partner['customer_id'];
    $payment_id = (int)$payment_id;
    $new_amount = round((float)$new_amount, 2);
    if (!is_finite($new_amount) || $new_amount < 0) throw new RuntimeException('Enter a valid amount.');
    $status_of = static fn($paid, $due) => $due <= 0.004 ? 'paid' : ($paid > 0.004 ? 'partial' : 'due');

    $payment = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, invoice_id, opening_due_id, amount, note, receipt_no FROM customer_payments WHERE id={$payment_id} AND user_id={$user_id} AND customer_id={$customer_id} FOR UPDATE"));
    if (!$payment || trim((string)$payment['receipt_no']) !== '') throw new RuntimeException('This payment was not found for this partner.');
    $note = trim((string)$payment['note']);
    if (!preg_match('/^(?:Invoice Payment|Outstanding Amount) - (\S+)/', $note, $match)) {
        throw new RuntimeException('This part was paid with returned products, not money: change the return instead.');
    }
    $source = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, invoice_no, paid_amount, due_amount, receive_wallet_id FROM invoices WHERE user_id={$user_id} AND customer_id={$customer_id} AND invoice_no='" . mysqli_real_escape_string($conn, $match[1]) . "' LIMIT 1 FOR UPDATE"));
    if (!$source) throw new RuntimeException('The invoice this money came with (' . $match[1] . ') was not found.');
    $source_id = (int)$source['id'];
    foreach ([partner_settlement_lock_message($conn, $user_id, 'invoice', $source_id),
              function_exists('cheque_document_lock_message') ? cheque_document_lock_message($conn, $user_id, 'invoice', $source_id) : ''] as $lock) {
        if ($lock !== '') throw new RuntimeException($lock);
    }
    if (function_exists('wallet_splits_get') && wallet_splits_get($conn, $user_id, 'invoice', $source_id)) {
        throw new RuntimeException('This money came into several wallets with invoice ' . $source['invoice_no'] . ': edit that invoice instead.');
    }

    $old_amount = round((float)$payment['amount'], 2);
    $delta = round($old_amount - $new_amount, 2); // > 0: less was received
    if (abs($delta) < 0.005) return ['amount' => $new_amount, 'invoice_no' => $source['invoice_no']];

    // The due it paid: an invoice, an opening due, or (an advance) the source invoice itself.
    $target_invoice = (int)$payment['invoice_id'];
    $target_opening = (int)$payment['opening_due_id'];
    if ($target_invoice > 0) {
        $target = mysqli_fetch_assoc(mysqli_query($conn, "SELECT paid_amount, due_amount FROM invoices WHERE id={$target_invoice} AND user_id={$user_id} FOR UPDATE"));
    } elseif ($target_opening > 0) {
        $target = mysqli_fetch_assoc(mysqli_query($conn, "SELECT paid_amount, due_amount FROM customer_opening_dues WHERE id={$target_opening} AND user_id={$user_id} FOR UPDATE"));
    } else {
        $target = null;
    }
    $is_advance = strncmp($note, 'Outstanding Amount - ', 21) === 0;
    if ($delta < 0 && !$is_advance && $target && (float)$target['due_amount'] + 0.004 < -$delta) {
        throw new RuntimeException('Only ' . number_format(max(0, (float)$target['due_amount']), 2) . ' more is due there, so the amount can be at most ' . number_format($old_amount + max(0, (float)$target['due_amount']), 2) . '.');
    }

    // The wallet: less received goes out of it, more received comes in.
    $wallet_id = (int)$source['receive_wallet_id'];
    $wallet = mysqli_fetch_assoc(mysqli_query($conn, "SELECT wallet_name, balance FROM wallets WHERE id={$wallet_id} AND user_id={$user_id} FOR UPDATE"));
    if (!$wallet) throw new RuntimeException('The wallet of invoice ' . $source['invoice_no'] . ' was not found.');
    if ($delta > 0 && (float)$wallet['balance'] + 0.004 < $delta) {
        throw new RuntimeException($wallet['wallet_name'] . ' has only ' . number_format((float)$wallet['balance'], 2) . ', so ' . number_format($delta, 2) . ' cannot be taken out of it.');
    }
    if ($delta > 0) debit_wallet($conn, $wallet_id, $user_id, $delta);
    else credit_wallet($conn, $wallet_id, $user_id, -$delta);

    // The source invoice's wallet entry and its money taken (paid_amount).
    $txn = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, amount FROM transactions WHERE user_id={$user_id} AND transaction_type='sales_invoice' AND reference_id={$source_id} ORDER BY id LIMIT 1 FOR UPDATE"));
    if ($txn) {
        $txn_amount = round((float)$txn['amount'] - $delta, 2);
        if ($txn_amount <= 0.004) mysqli_query($conn, 'DELETE FROM transactions WHERE id=' . (int)$txn['id']);
        else mysqli_query($conn, 'UPDATE transactions SET amount=' . $txn_amount . ' WHERE id=' . (int)$txn['id']);
    }
    $update_doc = function ($table, $id, $paid_change, $due_change) use ($conn, $user_id, $status_of) {
        $status_column = $table === 'invoices' ? 'payment_status' : 'status';
        $doc = mysqli_fetch_assoc(mysqli_query($conn, "SELECT paid_amount, due_amount FROM {$table} WHERE id=" . (int)$id . " AND user_id={$user_id}"));
        if (!$doc) return;
        $paid = max(0, round((float)$doc['paid_amount'] + $paid_change, 2));
        $due = round((float)$doc['due_amount'] + $due_change, 2);
        $stmt = mysqli_prepare($conn, "UPDATE {$table} SET paid_amount=?, due_amount=?, {$status_column}=? WHERE id=? AND user_id=?");
        $status = $status_of($paid, $due);
        mysqli_stmt_bind_param($stmt, 'ddsii', $paid, $due, $status, $id, $user_id);
        mysqli_stmt_execute($stmt);
    };
    // Source invoice: its money taken goes down by delta (all of it was taken with it).
    $update_doc('invoices', $source_id, -$delta, 0);
    // The due it paid comes back (an advance: the source invoice's credit gets smaller).
    if ($target_invoice > 0) {
        $update_doc('invoices', $target_invoice, $target_invoice === $source_id ? 0 : -$delta, $delta);
    } elseif ($target_opening > 0) {
        $update_doc('customer_opening_dues', $target_opening, -$delta, $delta);
    }

    if ($new_amount <= 0.004) {
        mysqli_query($conn, "DELETE FROM customer_payments WHERE id={$payment_id} AND user_id={$user_id}");
    } else {
        mysqli_query($conn, "UPDATE customer_payments SET amount={$new_amount} WHERE id={$payment_id} AND user_id={$user_id}");
    }
    return ['amount' => $new_amount, 'invoice_no' => $source['invoice_no']];
}
