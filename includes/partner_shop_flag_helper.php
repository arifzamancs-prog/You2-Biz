<?php

/*
 * Partner Shop on/off for one company. Off by default; Super Admin turns it on per company,
 * and only an Inventory & Sales ('Stock Product') or Fashion Retail ('Fashion house') company can use it.
 */

require_once __DIR__ . '/project_package_helper.php';

function ensure_partner_shop_flag_column($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    $column = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'partner_shop_enabled'");
    if ($column && mysqli_num_rows($column) === 0) {
        mysqli_query($conn, "ALTER TABLE users ADD COLUMN partner_shop_enabled TINYINT(1) NOT NULL DEFAULT 0");
    }
}

function partner_shop_enabled($conn, $user_id)
{
    static $cache = [];
    $user_id = (int)$user_id;
    if ($user_id <= 0) return false;
    if (array_key_exists($user_id, $cache)) return $cache[$user_id];
    if (!in_array(project_package_company_type($conn, $user_id), ['Stock Product', 'Fashion house'], true)) return $cache[$user_id] = false;
    ensure_partner_shop_flag_column($conn);
    $row = mysqli_fetch_row(mysqli_query($conn, "SELECT partner_shop_enabled FROM users WHERE id={$user_id} LIMIT 1"));
    return $cache[$user_id] = (int)($row[0] ?? 0) === 1;
}


/*
 * Partner Shop trade is ordinary trade: its Given invoices are sales invoices of its customer
 * record and its Brought purchases are purchases of its vendor record, so they show in the
 * Invoice List, Purchase List and the Customer / Vendor Due Payment pages like any other.
 * A payment made there counts on the Partner Ledger (which reads the same payments), and a
 * payment made on the Partner Ledger clears the invoices / purchases oldest first.
 */

// Ids of the active partners' customer ($side 'customer') or vendor ('supplier') records.
function partner_shop_contact_ids($conn, $user_id, $side)
{
    static $cache = [];
    $user_id = (int)$user_id;
    $column = $side === 'supplier' ? 'supplier_id' : 'customer_id';
    $key = $user_id . ':' . $column;
    if (isset($cache[$key])) return $cache[$key];
    if (!partner_shop_enabled($conn, $user_id)) return $cache[$key] = [];
    $table = mysqli_query($conn, "SHOW TABLES LIKE 'partner_shops'");
    if (!$table || mysqli_num_rows($table) === 0) return $cache[$key] = [];
    $ids = [];
    $result = mysqli_query($conn, "SELECT {$column} FROM partner_shops WHERE user_id={$user_id} AND status='active'");
    while ($result && ($row = mysqli_fetch_row($result))) {
        if ((int)$row[0] > 0) $ids[] = (int)$row[0];
    }
    return $cache[$key] = $ids;
}

// Lists no longer leave the partners out (see above): kept so the callers need no change.
function partner_shop_exclude_sql($conn, $user_id, $column, $side)
{
    return '';
}

// The partner a customer / vendor record belongs to: ['id' => ..., 'name' => ...], or null.
function partner_shop_for_contact($conn, $user_id, $side, $contact_id)
{
    $contact_id = (int)$contact_id;
    if ($contact_id <= 0 || !in_array($contact_id, partner_shop_contact_ids($conn, $user_id, $side), true)) return null;
    $column = $side === 'supplier' ? 'supplier_id' : 'customer_id';
    $result = mysqli_query($conn, "SELECT ps.id, COALESCE(s.supplier_name, '') AS name FROM partner_shops ps LEFT JOIN suppliers s ON s.id=ps.supplier_id AND s.user_id=ps.user_id WHERE ps.user_id=" . (int)$user_id . " AND ps.{$column}={$contact_id} AND ps.status='active' LIMIT 1");
    $row = $result ? mysqli_fetch_assoc($result) : null;
    return $row ? ['id' => (int)$row['id'], 'name' => (string)$row['name']] : null;
}

// Why a due payment page does not take a partner (its Partner Ledger does).
function partner_shop_payment_message(array $partner, $side)
{
    return $partner['name'] . ' is a Partner Shop: ' . ($side === 'supplier' ? 'pay it' : 'receive from it') . ' from its Partner Ledger.';
}

// Due payment pages take a partner like any customer / vendor now: nothing to redirect.
function partner_shop_redirect_to_ledger($conn, $user_id, $side, $contact_id)
{
}


/*
 * Settle (Partner Ledger): what you owe a partner and what it owes you are cleared against each
 * other, without any money moving. Both sides are written as ordinary payments, marked:
 * the vendor payments' note starts with "Partner settlement PSET-...", the customer payments
 * carry receipt_no "PSET-...". Other pages use these marks to leave a settlement alone.
 */
function partner_settlement_note($settle_no)
{
    return 'Partner settlement ' . $settle_no;
}

// Discount (Partner Ledger): marked the same way, "Partner discount PDIS-..." / receipt_no "PDIS-...".
function partner_discount_note($discount_no)
{
    return 'Partner discount ' . $discount_no;
}

// Why a document (invoice / purchase / vendor payment) that is part of a settlement cannot be
// changed or deleted here; '' when it is not.
function partner_settlement_lock_message($conn, $user_id, $doc_type, $doc_id)
{
    $user_id = (int)$user_id;
    $doc_id = (int)$doc_id;
    if ($doc_id <= 0) return '';
    foreach (['PSET' => 'Partner settlement', 'PDIS' => 'Partner discount'] as $prefix => $words) {
        $mark = "'" . $words . ' ' . $prefix . "-%'";
        if ($doc_type === 'invoice') {
            $sql = "SELECT COUNT(*) FROM customer_payments WHERE user_id={$user_id} AND invoice_id={$doc_id} AND receipt_no LIKE '{$prefix}-%'";
        } elseif ($doc_type === 'purchase') {
            $sql = "SELECT COUNT(*) FROM supplier_payments WHERE user_id={$user_id} AND purchase_id={$doc_id} AND note LIKE {$mark}";
        } elseif ($doc_type === 'supplier_payment') {
            $sql = "SELECT COUNT(*) FROM supplier_payments WHERE user_id={$user_id} AND id={$doc_id} AND note LIKE {$mark}";
        } else {
            return '';
        }
        $result = mysqli_query($conn, $sql);
        $count = $result ? (int)(mysqli_fetch_row($result)[0] ?? 0) : 0;
        if ($count > 0) {
            return $prefix === 'PSET'
                ? 'Part of this is settled with the Partner Shop (no cash). Undo that settlement on the Partner Ledger first.'
                : 'A partner discount is on this (no cash). Undo that discount on the Partner Ledger first.';
        }
    }
    return '';
}


/*
 * Create Invoice / Create Purchase may also be used with a Partner Shop's customer / vendor
 * record; the entry then belongs to the partner's ledger. These pages mark the partner in their
 * list ("(Partner)"), show a note when it is chosen, and say so after saving.
 */
// [customer or vendor id => ['id' => partner id, 'name' => ..., 'url' => ledger]] of the active partners.
function partner_shop_contact_map($conn, $user_id, $side)
{
    $map = [];
    $ids = partner_shop_contact_ids($conn, $user_id, $side);
    if (!$ids) return $map;
    $column = $side === 'supplier' ? 'supplier_id' : 'customer_id';
    $result = mysqli_query($conn, "SELECT ps.id, ps.{$column} AS contact_id, COALESCE(s.supplier_name, '') AS name FROM partner_shops ps LEFT JOIN suppliers s ON s.id=ps.supplier_id AND s.user_id=ps.user_id WHERE ps.user_id=" . (int)$user_id . " AND ps.status='active'");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $map[(int)$row['contact_id']] = ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'url' => app_path('sales/partner_ledger.php') . '?id=' . (int)$row['id']];
    }
    return $map;
}

// The note under the customer / vendor box, filled in when a partner is chosen.
function partner_shop_choice_note_html($id)
{
    return '<div id="' . htmlspecialchars($id) . '" class="alert alert-info py-1 px-2 mt-1 mb-0 small" style="display:none"></div>';
}

// Script: when the chosen option of $select_selector has data-partner-name, the note says the
// entry goes to that partner's ledger (with its link).
function partner_shop_choice_note_script($select_selector, $note_id, $what)
{
    return '<script>(function(){
    function partnerNote(){
        var select = document.querySelector(' . json_encode($select_selector) . '), note = document.getElementById(' . json_encode($note_id) . ');
        if (!select || !note) return;
        var option = select.options[select.selectedIndex];
        var name = option ? option.getAttribute("data-partner-name") : "";
        if (!name) { note.style.display = "none"; note.innerHTML = ""; return; }
        note.innerHTML = "";
        var icon = document.createElement("i"); icon.className = "fas fa-handshake mr-1"; note.appendChild(icon);
        note.appendChild(document.createTextNode(name + " is a Partner Shop: this ' . $what . ' also shows on its Partner Ledger. "));
        var link = document.createElement("a"); link.href = option.getAttribute("data-partner-url"); link.target = "_blank"; link.className = "font-weight-bold"; link.textContent = "Open Ledger"; note.appendChild(link);
        note.style.display = "";
    }
    document.addEventListener("change", function(event){ if (event.target.matches && event.target.matches(' . json_encode($select_selector) . ')) partnerNote(); });
    document.addEventListener("DOMContentLoaded", function(){
        if (window.jQuery) jQuery(document).on("change select2:select select2:clear", ' . json_encode($select_selector) . ', partnerNote);
        partnerNote();
    });
})();</script>';
}
