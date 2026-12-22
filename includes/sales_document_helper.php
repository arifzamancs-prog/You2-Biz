<?php

/*
 * Quotation and Delivery Challan (Sales → Quotation/Challan), Inventory & Sales and Fashion house.
 *
 * They are only documents to print: saved in their own tables so they can be found, edited and
 * printed again, with their own numbers (QT-…, DC-…). Nothing here touches stock, wallets,
 * customer dues, invoices, reports or the balance sheet.
 */

require_once __DIR__ . '/project_package_helper.php';
require_once __DIR__ . '/invoice_charge_helper.php';

function sales_document_types()
{
    return ['quotation' => 'Quotation', 'challan' => 'Delivery Challan'];
}

function sales_document_type($type)
{
    return $type === 'challan' ? 'challan' : 'quotation';
}

function sales_documents_enabled($conn, $user_id)
{
    return in_array(project_package_company_type($conn, (int)$user_id), ['Stock Product', 'Fashion house'], true);
}

function ensure_sales_document_tables($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS sales_documents (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        branch_id INT NOT NULL DEFAULT 0,
        doc_type VARCHAR(20) NOT NULL,
        doc_no VARCHAR(40) NOT NULL,
        doc_date DATE NOT NULL,
        customer_id INT NOT NULL DEFAULT 0,
        customer_name VARCHAR(190) NOT NULL DEFAULT '',
        customer_phone VARCHAR(60) NOT NULL DEFAULT '',
        customer_address TEXT NULL,
        delivery_address TEXT NULL,
        valid_until DATE NULL,
        vehicle VARCHAR(190) NOT NULL DEFAULT '',
        notes TEXT NULL,
        subtotal DECIMAL(15,2) NOT NULL DEFAULT 0,
        discount_total DECIMAL(15,2) NOT NULL DEFAULT 0,
        grand_total DECIMAL(15,2) NOT NULL DEFAULT 0,
        invoice_id INT NOT NULL DEFAULT 0,
        created_by_user_id INT NOT NULL DEFAULT 0,
        created_by_name VARCHAR(190) NOT NULL DEFAULT '',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_sales_document_no (user_id, doc_no),
        KEY idx_sales_document_type (user_id, doc_type, doc_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS sales_document_items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        document_id INT NOT NULL,
        product_id INT NOT NULL DEFAULT 0,
        product_name VARCHAR(255) NOT NULL DEFAULT '',
        product_code VARCHAR(100) NOT NULL DEFAULT '',
        variant_name VARCHAR(190) NOT NULL DEFAULT '',
        quantity DECIMAL(15,3) NOT NULL DEFAULT 0,
        unit_price DECIMAL(15,2) NOT NULL DEFAULT 0,
        discount DECIMAL(15,2) NOT NULL DEFAULT 0,
        line_total DECIMAL(15,2) NOT NULL DEFAULT 0,
        KEY idx_sales_document_items (document_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Quotation line: its "Each Product" invoice charges {"base": price before them, "inputs": {charge id: value}}.
    $item_charges_column = mysqli_query($conn, "SHOW COLUMNS FROM sales_document_items LIKE 'item_charges'");
    if ($item_charges_column && mysqli_num_rows($item_charges_column) === 0) {
        mysqli_query($conn, "ALTER TABLE sales_document_items ADD COLUMN item_charges TEXT NULL AFTER line_total");
    }
    // Quotation: the invoice charges (Admin → Invoice Charges) as on the invoice: Transport, VAT, Discount…
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS sales_document_charges (
        id INT AUTO_INCREMENT PRIMARY KEY,
        document_id INT NOT NULL,
        charge_id INT NOT NULL DEFAULT 0,
        charge_name VARCHAR(190) NOT NULL DEFAULT '',
        charge_type VARCHAR(10) NOT NULL DEFAULT 'add',
        value_type VARCHAR(10) NOT NULL DEFAULT 'fixed',
        input_value DECIMAL(15,2) NOT NULL DEFAULT 0,
        amount DECIMAL(15,2) NOT NULL DEFAULT 0,
        KEY idx_sales_document_charges (document_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Delivery Challan: the buyer's PO Name, PO No and PR No.
    foreach (['po_name', 'po_no', 'pr_no'] as $column) {
        $result = mysqli_query($conn, "SHOW COLUMNS FROM sales_documents LIKE '{$column}'");
        if ($result && mysqli_num_rows($result) === 0) mysqli_query($conn, "ALTER TABLE sales_documents ADD COLUMN {$column} VARCHAR(100) NOT NULL DEFAULT '' AFTER vehicle");
    }
    // Delivery Challan: the receiver's Name (printed as "Name: …" under PR No).
    $result = mysqli_query($conn, "SHOW COLUMNS FROM sales_documents LIKE 'contact_name'");
    if ($result && mysqli_num_rows($result) === 0) mysqli_query($conn, "ALTER TABLE sales_documents ADD COLUMN contact_name VARCHAR(190) NOT NULL DEFAULT '' AFTER pr_no");
}

// The invoice charges a quotation offers: active, shown on invoices, on the invoice total.
function sales_document_charge_types($conn, $user_id)
{
    $table = mysqli_query($conn, "SHOW TABLES LIKE 'invoice_charge_types'");
    if (!$table || mysqli_num_rows($table) === 0) return [];
    $user_id = (int)$user_id;
    $apply = mysqli_query($conn, "SHOW COLUMNS FROM invoice_charge_types LIKE 'apply_on'");
    $apply_sql = $apply && mysqli_num_rows($apply) > 0 ? " AND COALESCE(apply_on,'invoice')='invoice'" : '';
    $default = mysqli_query($conn, "SHOW COLUMNS FROM invoice_charge_types LIKE 'default_value'");
    $default_sql = $default && mysqli_num_rows($default) > 0 ? 'COALESCE(default_value,0)' : '0';
    $result = mysqli_query($conn, "SELECT id, charge_name, charge_type, COALESCE(charge_value_type,'fixed') AS charge_value_type, {$default_sql} AS default_value FROM invoice_charge_types WHERE user_id={$user_id} AND status='active' AND show_on_invoice=1{$apply_sql} ORDER BY charge_name");
    return $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
}

// Next number of the company: QT-000001 / DC-000001.
function sales_document_next_no($conn, $user_id, $type)
{
    $prefix = sales_document_type($type) === 'challan' ? 'DC-' : 'QT-';
    $user_id = (int)$user_id;
    $like = mysqli_real_escape_string($conn, $prefix) . '%';
    // Only the auto numbers count (a written QT-101 does not move the QT-000… series).
    $custom_column = mysqli_query($conn, "SHOW COLUMNS FROM sales_documents LIKE 'custom_no'");
    $auto_only = $custom_column && mysqli_num_rows($custom_column) > 0 ? ' AND custom_no=0' : '';
    $row = mysqli_fetch_row(mysqli_query($conn, "SELECT MAX(CAST(SUBSTRING(doc_no, " . (strlen($prefix) + 1) . ") AS UNSIGNED)) FROM sales_documents WHERE user_id={$user_id} AND doc_no LIKE '{$like}'{$auto_only}"));
    return $prefix . str_pad((string)(((int)($row[0] ?? 0)) + 1), 6, '0', STR_PAD_LEFT);
}

function sales_document_get($conn, $user_id, $id)
{
    ensure_sales_document_tables($conn);
    $stmt = mysqli_prepare($conn, 'SELECT * FROM sales_documents WHERE id=? AND user_id=? LIMIT 1');
    $id = (int)$id;
    $user_id = (int)$user_id;
    mysqli_stmt_bind_param($stmt, 'ii', $id, $user_id);
    mysqli_stmt_execute($stmt);
    $doc = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    if (!$doc) return null;
    $result = mysqli_query($conn, 'SELECT * FROM sales_document_items WHERE document_id=' . (int)$doc['id'] . ' ORDER BY id');
    $doc['items'] = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
    $result = mysqli_query($conn, 'SELECT * FROM sales_document_charges WHERE document_id=' . (int)$doc['id'] . ' ORDER BY id');
    $doc['charges'] = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
    return $doc;
}

/*
 * Saves a document (new when $id is 0). $data: doc_type, doc_date, customer_*, delivery_address,
 * valid_until, vehicle, notes, invoice_id, items[] (product_id, variant_name, quantity, unit_price,
 * discount per unit). Returns the document id.
 */
function sales_document_save($conn, $user_id, $branch_id, $id, array $data)
{
    ensure_sales_document_tables($conn);
    $user_id = (int)$user_id;
    $id = (int)$id;
    $type = sales_document_type($data['doc_type'] ?? 'quotation');
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($data['doc_date'] ?? '')) ? $data['doc_date'] : date('Y-m-d');
    $valid_until = $type === 'quotation' && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($data['valid_until'] ?? '')) ? $data['valid_until'] : null;

    // Lines: only products of this company, named and coded as they are now.
    $lines = [];
    $subtotal = 0.0;
    $discount_total = 0.0;
    // "Each Product" invoice charges (Admin → Invoice Settings), worked out as on the invoice:
    // each changes the unit price (a percent is of the price before them).
    $product_charges = $type === 'quotation' && function_exists('invoice_product_charge_types') ? invoice_product_charge_types($conn, $user_id) : [];
    foreach (($data['items'] ?? []) as $item) {
        $product_id = (int)($item['product_id'] ?? 0);
        $qty = round((float)($item['quantity'] ?? 0), 3);
        if ($product_id <= 0 || $qty <= 0) continue;
        $product = mysqli_fetch_assoc(mysqli_query($conn, "SELECT product_name, sku FROM products WHERE id={$product_id} AND user_id={$user_id} LIMIT 1"));
        if (!$product) continue;
        $price = $type === 'quotation' ? max(0, round((float)($item['unit_price'] ?? 0), 2)) : 0.0;
        $item_charges = null;
        if ($product_charges) {
            $base = $price;
            $inputs = [];
            foreach ($product_charges as $charge_id => $charge) {
                $input = round((float)(($item['charges'] ?? [])[$charge_id] ?? 0), 2);
                if (!is_finite($input) || $input <= 0) continue;
                if ($charge['charge_value_type'] === 'percent' && $input > 100) throw new RuntimeException($charge['charge_name'] . ' percentage cannot be more than 100.');
                $per_unit = $charge['charge_value_type'] === 'percent' ? round($base * $input / 100, 2) : $input;
                $price += $charge['charge_type'] === 'less' ? -$per_unit : $per_unit;
                $inputs[(string)$charge_id] = $input;
            }
            $price = round($price, 2);
            if ($price < 0) throw new RuntimeException('Product charges cannot make a price negative.');
            if ($inputs) $item_charges = json_encode(['base' => $base, 'inputs' => $inputs]);
        }
        $discount = $type === 'quotation' ? min($price, max(0, round((float)($item['discount'] ?? 0), 2))) : 0.0;
        $line_total = round(($price - $discount) * $qty, 2);
        $subtotal += round($price * $qty, 2);
        $discount_total += round($discount * $qty, 2);
        $lines[] = [$product_id, (string)$product['product_name'], (string)($product['sku'] ?? ''), mb_substr(trim((string)($item['variant_name'] ?? '')), 0, 190), $qty, $price, $discount, $line_total, $item_charges];
    }
    if (!$lines) throw new RuntimeException('Add at least one product with a quantity.');
    $grand_total = round($subtotal - $discount_total, 2);

    // Quotation charges, worked out as on the invoice: a percent is of the products' total.
    $charge_lines = [];
    if ($type === 'quotation') {
        $net = $grand_total;
        $types = [];
        foreach (sales_document_charge_types($conn, $user_id) as $charge_type) $types[(int)$charge_type['id']] = $charge_type;
        foreach (($data['charges'] ?? []) as $charge) {
            $charge_id = (int)($charge['charge_id'] ?? 0);
            $input = max(0, round((float)($charge['value'] ?? 0), 2));
            if (!isset($types[$charge_id]) || $input <= 0) continue;
            $ct = $types[$charge_id];
            $value_type = $ct['charge_value_type'] === 'percent' ? 'percent' : 'fixed';
            $effect = $ct['charge_type'] === 'less' ? 'less' : 'add';
            $amount = round($value_type === 'percent' ? $net * $input / 100 : $input, 2);
            $grand_total = round($grand_total + ($effect === 'less' ? -$amount : $amount), 2);
            $charge_lines[] = [$charge_id, (string)$ct['charge_name'], $effect, $value_type, $input, $amount];
        }
    }

    $customer_id = (int)($data['customer_id'] ?? 0);
    $name = mb_substr(trim((string)($data['customer_name'] ?? '')), 0, 190);
    $phone = mb_substr(trim((string)($data['customer_phone'] ?? '')), 0, 60);
    $address = trim((string)($data['customer_address'] ?? ''));
    if ($customer_id > 0) {
        $customer = mysqli_fetch_assoc(mysqli_query($conn, "SELECT customer_name, phone, address FROM customers WHERE id={$customer_id} AND user_id={$user_id} LIMIT 1"));
        if (!$customer) throw new RuntimeException('Select a valid company.');
        $name = (string)$customer['customer_name'];
        $phone = $phone !== '' ? $phone : (string)($customer['phone'] ?? '');
        $address = $address !== '' ? $address : (string)($customer['address'] ?? '');
    }
    if ($name === '') $name = 'Instant Company';
    $delivery = trim((string)($data['delivery_address'] ?? ''));
    $vehicle = $type === 'challan' ? mb_substr(trim((string)($data['vehicle'] ?? '')), 0, 190) : '';
    $po_name = $type === 'challan' ? mb_substr(trim((string)($data['po_name'] ?? '')), 0, 100) : '';
    $po_no = $type === 'challan' ? mb_substr(trim((string)($data['po_no'] ?? '')), 0, 100) : '';
    // PR No: on both (a quotation has it too); PO Name / PO No only on the challan.
    $pr_no = mb_substr(trim((string)($data['pr_no'] ?? '')), 0, 100);
    $contact_name = $type === 'challan' ? mb_substr(trim((string)($data['contact_name'] ?? '')), 0, 190) : '';
    $notes = trim((string)($data['notes'] ?? ''));
    $invoice_id = (int)($data['invoice_id'] ?? 0);
    $actor_id = (int)($_SESSION['login_user_id'] ?? $user_id);
    $actor_name = (string)($_SESSION['login_name'] ?? ($_SESSION['user_name'] ?? ''));

    // "Use customized Bill No." Active: a Quotation No. / Challan No. written on the form is the number.
    require_once __DIR__ . '/custom_doc_no_helper.php';
    $custom_no_on = custom_doc_no_enabled($conn, $user_id);
    $custom_no = $custom_no_on ? custom_doc_no_clean($data['doc_no'] ?? '') : '';
    if ($custom_no !== '') {
        $no_label = $type === 'challan' ? 'Challan No.' : 'Quotation No.';
        $problem = custom_doc_no_problem($custom_no, 40, $no_label);
        if ($problem !== '') throw new RuntimeException($problem);
        // Saved and shown as QT-101 / DC-101 (a prefix already written is not doubled).
        $no_prefix = $type === 'challan' ? 'DC-' : 'QT-';
        $custom_no = $no_prefix . preg_replace('/^' . preg_quote($no_prefix, '/') . '/', '', $custom_no);
        if (strlen($custom_no) > 40) throw new RuntimeException($no_label . ' is too long.');
        $taken = mysqli_prepare($conn, 'SELECT id FROM sales_documents WHERE user_id=? AND doc_no=? AND id<>? LIMIT 1');
        mysqli_stmt_bind_param($taken, 'isi', $user_id, $custom_no, $id);
        mysqli_stmt_execute($taken);
        if (mysqli_fetch_row(mysqli_stmt_get_result($taken))) throw new RuntimeException($no_label . ' ' . $custom_no . ' is already used. Please write another number.');
    }

    mysqli_begin_transaction($conn);
    try {
        if ($id > 0) {
            $existing = sales_document_get($conn, $user_id, $id);
            if (!$existing) throw new RuntimeException('Document not found.');
            $type = $existing['doc_type'];
            $stmt = mysqli_prepare($conn, 'UPDATE sales_documents SET doc_date=?, customer_id=?, customer_name=?, customer_phone=?, customer_address=?, delivery_address=?, valid_until=?, vehicle=?, po_name=?, po_no=?, pr_no=?, contact_name=?, notes=?, subtotal=?, discount_total=?, grand_total=? WHERE id=? AND user_id=?');
            mysqli_stmt_bind_param($stmt, 'sisssssssssssdddii', $date, $customer_id, $name, $phone, $address, $delivery, $valid_until, $vehicle, $po_name, $po_no, $pr_no, $contact_name, $notes, $subtotal, $discount_total, $grand_total, $id, $user_id);
            mysqli_stmt_execute($stmt);
            if ($custom_no !== '' && $custom_no !== (string)$existing['doc_no']) {
                $no_stmt = mysqli_prepare($conn, 'UPDATE sales_documents SET doc_no=? WHERE id=? AND user_id=?');
                mysqli_stmt_bind_param($no_stmt, 'sii', $custom_no, $id, $user_id);
                mysqli_stmt_execute($no_stmt);
                $no_stmt = mysqli_prepare($conn, 'UPDATE sales_documents SET custom_no=1 WHERE id=? AND user_id=?');
                mysqli_stmt_bind_param($no_stmt, 'ii', $id, $user_id);
                mysqli_stmt_execute($no_stmt);
            }
            mysqli_query($conn, 'DELETE FROM sales_document_items WHERE document_id=' . $id);
        } else {
            // A number taken at the same moment by someone else: try the next one.
            for ($try = 0; $try < 5; $try++) {
                $doc_no = $custom_no !== '' ? $custom_no : sales_document_next_no($conn, $user_id, $type);
                $stmt = mysqli_prepare($conn, 'INSERT INTO sales_documents (user_id, branch_id, doc_type, doc_no, doc_date, customer_id, customer_name, customer_phone, customer_address, delivery_address, valid_until, vehicle, po_name, po_no, pr_no, contact_name, notes, subtotal, discount_total, grand_total, invoice_id, created_by_user_id, created_by_name) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
                $branch = (int)$branch_id;
                mysqli_stmt_bind_param($stmt, 'iisssisssssssssssdddiis', $user_id, $branch, $type, $doc_no, $date, $customer_id, $name, $phone, $address, $delivery, $valid_until, $vehicle, $po_name, $po_no, $pr_no, $contact_name, $notes, $subtotal, $discount_total, $grand_total, $invoice_id, $actor_id, $actor_name);
                try {
                    mysqli_stmt_execute($stmt);
                    break;
                } catch (mysqli_sql_exception $e) {
                    if ($try === 4 || $custom_no !== '' || (int)$e->getCode() !== 1062) throw $e;
                }
            }
            $id = (int)mysqli_insert_id($conn);
            if ($custom_no !== '') mysqli_query($conn, 'UPDATE sales_documents SET custom_no=1 WHERE id=' . $id . ' AND user_id=' . $user_id);
        }
        $stmt = mysqli_prepare($conn, 'INSERT INTO sales_document_items (document_id, product_id, product_name, product_code, variant_name, quantity, unit_price, discount, line_total, item_charges) VALUES (?,?,?,?,?,?,?,?,?,?)');
        foreach ($lines as [$product_id, $product_name, $code, $variant, $qty, $price, $discount, $line_total, $item_charges]) {
            mysqli_stmt_bind_param($stmt, 'iisssdddds', $id, $product_id, $product_name, $code, $variant, $qty, $price, $discount, $line_total, $item_charges);
            mysqli_stmt_execute($stmt);
        }
        mysqli_query($conn, 'DELETE FROM sales_document_charges WHERE document_id=' . $id);
        $stmt = mysqli_prepare($conn, 'INSERT INTO sales_document_charges (document_id, charge_id, charge_name, charge_type, value_type, input_value, amount) VALUES (?,?,?,?,?,?,?)');
        foreach ($charge_lines as [$charge_id, $charge_name, $effect, $value_type, $input, $amount]) {
            mysqli_stmt_bind_param($stmt, 'iisssdd', $id, $charge_id, $charge_name, $effect, $value_type, $input, $amount);
            mysqli_stmt_execute($stmt);
        }
        mysqli_commit($conn);
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        throw $e;
    }
    return $id;
}

function sales_document_delete($conn, $user_id, $id)
{
    ensure_sales_document_tables($conn);
    $id = (int)$id;
    $user_id = (int)$user_id;
    $doc = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id FROM sales_documents WHERE id={$id} AND user_id={$user_id} LIMIT 1"));
    if (!$doc) return false;
    mysqli_query($conn, 'DELETE FROM sales_document_items WHERE document_id=' . $id);
    mysqli_query($conn, 'DELETE FROM sales_document_charges WHERE document_id=' . $id);
    mysqli_query($conn, "DELETE FROM sales_documents WHERE id={$id} AND user_id={$user_id}");
    return true;
}

// A challan filled from an invoice: its customer and lines (quantities only).
function sales_document_from_invoice($conn, $user_id, $invoice_id)
{
    $user_id = (int)$user_id;
    $invoice_id = (int)$invoice_id;
    $invoice = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, invoice_no, customer_id, customer_name FROM invoices WHERE id={$invoice_id} AND user_id={$user_id} LIMIT 1"));
    if (!$invoice) return null;
    $phone = '';
    $address = '';
    if ((int)$invoice['customer_id'] > 0) {
        $customer = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT phone, address FROM customers WHERE id=' . (int)$invoice['customer_id'] . " AND user_id={$user_id} LIMIT 1"));
        $phone = (string)($customer['phone'] ?? '');
        $address = (string)($customer['address'] ?? '');
    }
    $items = [];
    $result = mysqli_query($conn, "SELECT ii.product_id, ii.variant_name, ii.quantity, ii.unit_price FROM invoice_items ii WHERE ii.invoice_id={$invoice_id} AND ii.quantity > 0 ORDER BY ii.id");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $items[] = ['product_id' => (int)$row['product_id'], 'variant_name' => (string)($row['variant_name'] ?? ''), 'quantity' => (float)$row['quantity'], 'unit_price' => (float)$row['unit_price'], 'discount' => 0];
    }
    return [
        'doc_type' => 'challan', 'customer_id' => (int)$invoice['customer_id'], 'customer_name' => (string)$invoice['customer_name'],
        'customer_phone' => $phone, 'customer_address' => $address, 'delivery_address' => $address,
        'notes' => 'Against invoice ' . $invoice['invoice_no'], 'invoice_id' => (int)$invoice['id'], 'invoice_no' => (string)$invoice['invoice_no'], 'items' => $items,
    ];
}

/*
 * Quotation → Create Invoice: a script for the Create Invoice page that fills in the quotation's
 * customer, lines (product, variant, price, quantity, discount) and invoice charges. Each line
 * waits for its product details to load, then takes the quotation's price. Nothing is saved: the
 * invoice is checked and saved as usual.
 */
// Links a saved invoice to the challan it was made from (only a challan not linked yet).
function sales_document_link_challan_invoice($conn, $user_id, $challan_id, $invoice_id)
{
    if ((int)$challan_id <= 0 || (int)$invoice_id <= 0) return;
    // A challan or a quotation (its first invoice) is linked; its no is the invoice's Ref. A link to
    // an invoice that was deleted since counts as none, so the new invoice takes its place.
    $stmt = mysqli_prepare($conn, "UPDATE sales_documents SET invoice_id=? WHERE id=? AND user_id=? AND doc_type IN ('challan','quotation') AND (invoice_id=0 OR NOT EXISTS (SELECT 1 FROM invoices inv WHERE inv.id=sales_documents.invoice_id AND inv.user_id=sales_documents.user_id))");
    $invoice_id = (int)$invoice_id; $challan_id = (int)$challan_id; $user_id = (int)$user_id;
    mysqli_stmt_bind_param($stmt, 'iii', $invoice_id, $challan_id, $user_id);
    mysqli_stmt_execute($stmt);
}

// The invoice a quotation / challan is linked to, if that invoice still exists (0 when it has none or
// it was deleted): the same rule as the Quotation / Challan list's Invoice button.
function sales_document_live_invoice_id($conn, array $doc)
{
    $invoice_id = (int)($doc['invoice_id'] ?? 0);
    if ($invoice_id <= 0) return 0;
    $row = mysqli_fetch_row(mysqli_query($conn, 'SELECT id FROM invoices WHERE id=' . $invoice_id . ' AND user_id=' . (int)($doc['user_id'] ?? 0) . ' LIMIT 1'));
    return $row ? (int)$row[0] : 0;
}

// The challan an invoice was made from (its no is the invoice's Ref), or ''.
function sales_document_invoice_challan_no($conn, $user_id, $invoice_id)
{
    return (string)(sales_document_invoice_challan($conn, $user_id, $invoice_id)['doc_no'] ?? '');
}

// The challan (or quotation) an invoice was made from: its row (doc_no, po_name, po_no, pr_no,
// vehicle = SCM Name…), or null.
function sales_document_invoice_challan($conn, $user_id, $invoice_id)
{
    static $cache = [];
    $key = (int)$user_id . ':' . (int)$invoice_id;
    if (array_key_exists($key, $cache)) return $cache[$key];
    $table = mysqli_query($conn, "SHOW TABLES LIKE 'sales_documents'");
    if (!$table || mysqli_num_rows($table) === 0 || (int)$invoice_id <= 0) return $cache[$key] = null;
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM sales_documents WHERE user_id=" . (int)$user_id . " AND doc_type IN ('challan','quotation') AND invoice_id=" . (int)$invoice_id . " ORDER BY doc_type='challan' DESC, id LIMIT 1"));
    return $cache[$key] = $row ?: null;
}

// The challan's own details an invoice has no box for, as [label => value] (only the filled ones):
// PO Name, PO No, PR No, SCM Name (the delivery address is not carried to the invoice).
function sales_document_challan_extra_lines($challan)
{
    if (!$challan) return [];
    $lines = [];
    foreach (['po_name' => 'PO Name', 'po_no' => 'PO No', 'pr_no' => 'PR No', 'vehicle' => 'SCM Name'] as $column => $label) {
        $value = trim((string)($challan[$column] ?? ''));
        if ($value !== '') $lines[$label] = $value;
    }
    return $lines;
}

function sales_document_invoice_prefill_script(array $doc)
{
    $is_challan = ($doc['doc_type'] ?? '') === 'challan';
    $data = [
        'no' => (string)$doc['doc_no'],
        'kind' => $is_challan ? 'challan' : 'quotation',
        'id' => (int)$doc['id'],
        'customer' => ['id' => (int)$doc['customer_id'], 'name' => (string)$doc['customer_name'], 'phone' => (string)$doc['customer_phone'], 'address' => (string)($doc['customer_address'] ?? '')],
        // A challan has no prices: the products keep their own sale price.
        'lines' => array_map(function ($i) use ($is_challan) {
            // A quotation line with product charges: its price before them and their values.
            $charged = json_decode((string)($i['item_charges'] ?? ''), true);
            $charged = is_array($charged) ? $charged : null;
            return ['product_id' => (int)$i['product_id'], 'variant' => (string)$i['variant_name'], 'qty' => (float)$i['quantity'],
                'price' => $is_challan ? null : (float)($charged['base'] ?? $i['unit_price']), 'discount' => $is_challan ? 0 : (float)$i['discount'],
                'charges' => $is_challan || !$charged ? new stdClass() : (object)($charged['inputs'] ?? [])];
        }, $doc['items'] ?? []),
        'charges' => array_map(fn($c) => ['id' => (int)$c['charge_id'], 'value' => (float)$c['input_value']], $doc['charges'] ?? []),
        // Its own notes; the quotation / challan no is the invoice's Ref.
        'notes' => trim((string)$doc['notes']),
        // Details with no box on the invoice (challan: PO Name, PO No, PR No, SCM Name; quotation:
        // PR No): shown here, and on the invoice print through the document it is linked to.
        'extra' => sales_document_challan_extra_lines($doc),
    ];
    // After the page's own $(document).ready setup (jQuery 3 runs it later than "load" can fire):
    // otherwise the Customer Type change handler is not there yet and the existing customer's box
    // stays hidden.
    return '<script>
$(window).on("load", function(){ $(function(){ setTimeout(function(){
    var q = ' . json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';
    var table = $("#productTable tbody");
    if(!table.length) return;
    $("<div class=\"alert alert-info py-2 mb-2\">").text("Filled from " + q.kind + " " + q.no + ". Check and save the invoice. Ref: " + q.no + ".").insertBefore($("#productTable").closest(".table-responsive").length ? $("#productTable").closest(".table-responsive") : $("#productTable"));
    var extra = Object.keys(q.extra || {}).map(function(label){ return label + ": " + q.extra[label]; });
    if(extra.length) $("<div class=\"small mt-1\">").text(extra.join("  ·  ") + "  (printed on the invoice)").appendTo($("#productTable").closest(".table-responsive").length ? $("#productTable").closest(".table-responsive").prev(".alert") : $("#productTable").prev(".alert"));

    // Customer: the registered one, or the instant customer\'s name, phone and address.
    if(q.customer.id > 0){
        $("#customer_type").val("existing").trigger("change");
        $("select[name=customer_id]").val(String(q.customer.id)).trigger("change");
    }else{
        $("#customer_type").val("instant").trigger("change");
        $("[name=customer_name]").val((q.customer.name === "Instant Customer" || q.customer.name === "Instant Company") ? "" : q.customer.name);
        $("[name=customer_phone]").val(q.customer.phone).trigger("input");
        $("[name=customer_address]").val(q.customer.address);
    }
    $("textarea[name=notes]").val(q.notes);
    // Challan: saved with the invoice, which is then linked to it (Ref on the print).
    $("<input type=\"hidden\" name=\"from_challan_id\">").val(q.id).appendTo(table.closest("form"));

    // The quotation\'s per-unit discount goes into the first "less" product charge (a percent is
    // worked out from the price); without one, the price itself is lowered by it.
    function setDiscount(row, line){
        if(line.price === null) return;
        var price = line.price;
        // The quotation\'s own product charge values (same charges as the invoice).
        row.find(".item-charge").each(function(){
            var match = (this.name || "").match(/item_charge\[(\d+)\]/);
            var value = match && line.charges && line.charges[match[1]] !== undefined ? parseFloat(line.charges[match[1]]) || 0 : 0;
            $(this).val(value.toFixed(2));
        });
        var box = row.find(".item-charge[data-charge-type=less]").filter(function(){ return !(parseFloat(this.value) > 0); }).first();
        if(line.discount > 0 && box.length){
            box.val((box.data("value-type") === "percent" ? (price > 0 ? line.discount / price * 100 : 0) : line.discount).toFixed(2));
        }else if(line.discount > 0){
            price = Math.max(0, price - line.discount);
        }
        row.find(".price").val(price.toFixed(2));
    }
    function pickVariant(row, variant, tries){
        if(!variant) return;
        var box = row.find(".variant-choice-input").filter(function(){ return this.value.toLowerCase() === variant.toLowerCase(); });
        if(box.length){ if(!box.prop("checked")) box.prop("checked", true).trigger("change"); return; }
        if(tries > 0) setTimeout(function(){ pickVariant(row, variant, tries - 1); }, 100);
    }
    function fill(index){
        if(index >= q.lines.length){ return charges(); }
        var line = q.lines[index];
        if(!$("#productTable tbody tr:first .product option[value=\"" + line.product_id + "\"]").length){ return fill(index + 1); }
        var row = table.find("tr").filter(function(){ return !$(this).find(".product").val(); }).first();
        if(!row.length){ $("#addRow").trigger("click"); row = table.find("tr:last"); }
        row.find(".product").val(String(line.product_id)).trigger("change");
        var tries = 60;
        (function wait(){
            // The product\'s details (stock, price) have arrived when its Stock box is filled.
            if(row.find(".stock").val() === "" && tries-- > 0){ return setTimeout(wait, 100); }
            pickVariant(row, line.variant, 50);
            setDiscount(row, line);
            row.find(".qty").val(line.qty).trigger("input").trigger("change");
            fill(index + 1);
        })();
    }
    function charges(){
        q.charges.forEach(function(c){
            $("input[name=\"charge_id[]\"][value=\"" + c.id + "\"]").closest("div").find(".charge").val(c.value.toFixed(2)).trigger("input").trigger("change");
        });
        $(".price").first().trigger("input");
    }
    setTimeout(function(){ fill(0); }, 300);
}, 0); }); });
</script>';
}
