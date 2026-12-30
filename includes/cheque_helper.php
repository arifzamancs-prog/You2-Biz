<?php
/*
|--------------------------------------------------------------------------
| Cheque Payment wallet
|--------------------------------------------------------------------------
| Every branch has a system wallet "Cheque Payment" (wallets.is_system = 2; the Cash
| system wallet is is_system = 1). Money received by cheque (sales invoice, due payment,
| booking invoice, also as one part of a Multi-wallet payment) is credited there, with
| the cheque number, cheque date and bank name kept in cheque_receipts.
|
| Wallets > Cheques lists them: "Pass" moves the amount to a real wallet (a normal
| transfer), "Bounce" takes it out of the Cheque Payment wallet and puts the amount back
| on the customer as a Previous Due.
|
| The wallet only appears where money comes in: pages set
| $GLOBALS['wallet_list_include_cheque'] = true before they list wallets.
*/

const CHEQUE_WALLET_NAME = 'Cheque Payment';
const CHEQUE_WALLET_FLAG = 2;

// Wallet transaction types that receive money, and the document their reference_id points at.
function cheque_receive_types()
{
    return ['sales_invoice' => 'invoice', 'receive_payment' => 'payment', 'invoice_income' => 'booking', 'dc_voucher_in' => 'dc_voucher'];
}

function cheque_table_exists($conn, $table)
{
    $result = mysqli_query($conn, "SHOW TABLES LIKE '" . mysqli_real_escape_string($conn, $table) . "'");

    return $result && mysqli_num_rows($result) > 0;
}

// CREATE TABLE commits an open transaction, so the tables are created only when missing
// (call this before mysqli_begin_transaction).
function ensure_cheque_tables($conn)
{
    static $done = false;
    if($done){
        return;
    }
    $done = true;

    if(!cheque_table_exists($conn, 'cheque_receipts')){
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS cheque_receipts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            branch_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            wallet_id BIGINT UNSIGNED NOT NULL,
            transaction_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            txn_no VARCHAR(60) NOT NULL DEFAULT '',
            source_type VARCHAR(20) NOT NULL DEFAULT '',
            reference_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            customer_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            amount DECIMAL(15,2) NOT NULL DEFAULT 0,
            cheque_no VARCHAR(60) NOT NULL,
            cheque_date DATE NULL,
            bank_name VARCHAR(120) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            cleared_wallet_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            cleared_txn_no VARCHAR(60) NOT NULL DEFAULT '',
            cleared_at DATETIME NULL,
            cleared_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            bounce_due_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            status_note VARCHAR(255) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_cheque_receipts_company (user_id, status),
            KEY idx_cheque_receipts_source (user_id, source_type, reference_id),
            KEY idx_cheque_receipts_txn (transaction_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    // Cheque details typed on an invoice saved as pending; used when it is posted later.
    if(!cheque_table_exists($conn, 'cheque_drafts')){
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS cheque_drafts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            doc_type VARCHAR(20) NOT NULL,
            doc_id BIGINT UNSIGNED NOT NULL,
            cheque_no VARCHAR(60) NOT NULL,
            cheque_date DATE NULL,
            bank_name VARCHAR(120) NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_cheque_draft (user_id, doc_type, doc_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
}

// direction: 'in' = a cheque received (money in the Cheque Payment wallet until it is passed),
// 'out' = a cheque we issued (Debit/Credit Voucher Debit / Pay): no wallet moves until it is
// passed, then the chosen wallet pays it. Only the pages that issue or list cheques call this.
function ensure_cheque_direction_column($conn)
{
    static $done = false;
    if($done){
        return;
    }
    $done = true;
    if(!cheque_table_exists($conn, 'cheque_receipts')){
        return;
    }
    $column = mysqli_query($conn, "SHOW COLUMNS FROM cheque_receipts LIKE 'direction'");
    if($column && mysqli_num_rows($column) === 0){
        mysqli_query($conn, "ALTER TABLE cheque_receipts ADD COLUMN direction VARCHAR(3) NOT NULL DEFAULT 'in' AFTER source_type");
    }
}

// A cheque we issued (direction 'out'), waiting in Wallets -> Cheques to be passed or bounced.
function cheque_issue_record($conn, $user_id, $branch_id, $wallet_id, $txn_no, $doc_type, $reference_id, $customer_id, $amount, $details)
{
    $stmt = mysqli_prepare($conn, "INSERT INTO cheque_receipts
        (user_id, branch_id, wallet_id, transaction_id, txn_no, source_type, direction, reference_id, customer_id, amount, cheque_no, cheque_date, bank_name)
        VALUES (?, ?, ?, 0, ?, ?, 'out', ?, ?, ?, ?, ?, ?)");
    $user_id = (int)$user_id;
    $branch_id = (int)$branch_id;
    $wallet_id = (int)$wallet_id;
    $reference_id = (int)$reference_id;
    $customer_id = (int)$customer_id;
    $amount = round((float)$amount, 2);
    $txn_no = (string)$txn_no;
    $doc_type = (string)$doc_type;
    mysqli_stmt_bind_param($stmt, 'iiissiidsss', $user_id, $branch_id, $wallet_id, $txn_no, $doc_type, $reference_id, $customer_id, $amount, $details['cheque_no'], $details['cheque_date'], $details['bank_name']);
    if(!mysqli_stmt_execute($stmt)){
        throw new Exception('The cheque could not be saved.');
    }
}

// The branch's Cheque Payment wallet (created when missing). Plain INSERTs: safe in a transaction.
function ensure_cheque_wallet($conn, $user_id, $branch_id)
{
    $user_id = (int)$user_id;
    $branch_id = (int)$branch_id;
    if($user_id <= 0){
        return 0;
    }
    $stmt = mysqli_prepare($conn, "SELECT id, is_system, status FROM wallets WHERE user_id=? AND branch_id=? AND wallet_name=? LIMIT 1");
    $name = CHEQUE_WALLET_NAME;
    mysqli_stmt_bind_param($stmt, 'iis', $user_id, $branch_id, $name);
    mysqli_stmt_execute($stmt);
    $wallet = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    if($wallet){
        // A wallet with this name made by hand before this option existed is left alone.
        return (int)$wallet['is_system'] === CHEQUE_WALLET_FLAG ? (int)$wallet['id'] : 0;
    }
    $stmt = mysqli_prepare($conn, "INSERT IGNORE INTO wallets (user_id, branch_id, wallet_name, description, balance, status, is_system) VALUES (?, ?, ?, 'Cheques received, waiting to be passed', 0, 'active', " . CHEQUE_WALLET_FLAG . ")");
    mysqli_stmt_bind_param($stmt, 'iis', $user_id, $branch_id, $name);
    mysqli_stmt_execute($stmt);

    return (int)mysqli_insert_id($conn);
}

function is_cheque_wallet($conn, $wallet_id)
{
    static $cache = [];
    $wallet_id = (int)$wallet_id;
    if($wallet_id <= 0){
        return false;
    }
    if(!array_key_exists($wallet_id, $cache)){
        $row = mysqli_fetch_row(mysqli_query($conn, 'SELECT is_system FROM wallets WHERE id=' . $wallet_id . ' LIMIT 1'));
        $cache[$wallet_id] = $row && (int)$row[0] === CHEQUE_WALLET_FLAG;
    }

    return $cache[$wallet_id];
}

function is_cheque_wallet_name($name)
{
    return strcasecmp(trim((string)$name), CHEQUE_WALLET_NAME) === 0;
}

// Cheque details from the form (cheque_no, cheque_date, cheque_bank); null when none was typed.
function cheque_request_details()
{
    $fields = ['cheque_no', 'cheque_date', 'cheque_bank'];
    $typed = false;
    foreach($fields as $field){
        if(trim((string)($_POST[$field] ?? '')) !== ''){
            $typed = true;
        }
    }
    if(!$typed){
        return null;
    }

    return [
        'cheque_no' => trim((string)($_POST['cheque_no'] ?? '')),
        'cheque_date' => cheque_normalize_date($_POST['cheque_date'] ?? ''),
        'bank_name' => trim((string)($_POST['cheque_bank'] ?? '')),
    ];
}

// "25-12-2026" or "2026-12-25" -> "2026-12-25"; '' when it is not a date.
function cheque_normalize_date($value)
{
    $value = trim((string)$value);
    foreach(['d-m-Y', 'Y-m-d', 'd/m/Y'] as $format){
        $date = DateTime::createFromFormat('!' . $format, $value);
        if($date && $date->format($format) === $value){
            return $date->format('Y-m-d');
        }
    }

    return '';
}

// '' when the details are complete, otherwise what is missing.
function cheque_details_error($details)
{
    if(!$details || $details['cheque_no'] === '' || $details['cheque_date'] === '' || $details['bank_name'] === ''){
        return 'Cheque Payment: enter the cheque number, cheque date and bank name.';
    }
    if(strlen($details['cheque_no']) > 60 || strlen($details['bank_name']) > 120){
        return 'Cheque Payment: the cheque number or bank name is too long.';
    }

    return '';
}

// Whether the posted payment uses the Cheque Payment wallet (alone or as a Multi-wallet part).
function cheque_request_uses_cheque_wallet($conn, $wallet_field = 'receive_wallet_id')
{
    if(is_cheque_wallet($conn, (int)($_POST[$wallet_field] ?? 0))){
        return true;
    }
    foreach((array)($_POST['wallet_split'] ?? []) as $wallet_id => $amount){
        if((float)$amount > 0 && is_cheque_wallet($conn, (int)$wallet_id)){
            return true;
        }
    }

    return false;
}

function cheque_save_draft($conn, $user_id, $doc_type, $doc_id, $details)
{
    $stmt = mysqli_prepare($conn, "INSERT INTO cheque_drafts (user_id, doc_type, doc_id, cheque_no, cheque_date, bank_name) VALUES (?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE cheque_no=VALUES(cheque_no), cheque_date=VALUES(cheque_date), bank_name=VALUES(bank_name)");
    $user_id = (int)$user_id;
    $doc_id = (int)$doc_id;
    mysqli_stmt_bind_param($stmt, 'isisss', $user_id, $doc_type, $doc_id, $details['cheque_no'], $details['cheque_date'], $details['bank_name']);
    mysqli_stmt_execute($stmt);
}

function cheque_draft($conn, $user_id, $doc_type, $doc_id)
{
    if(!cheque_table_exists($conn, 'cheque_drafts')){
        return null;
    }
    $stmt = mysqli_prepare($conn, 'SELECT cheque_no, cheque_date, bank_name FROM cheque_drafts WHERE user_id=? AND doc_type=? AND doc_id=? LIMIT 1');
    $user_id = (int)$user_id;
    $doc_id = (int)$doc_id;
    mysqli_stmt_bind_param($stmt, 'isi', $user_id, $doc_type, $doc_id);
    mysqli_stmt_execute($stmt);

    return mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: null;
}

// Cheque details already saved for a document: its live cheque, else its draft (edit forms).
function cheque_details_for_document($conn, $user_id, $doc_type, $doc_id)
{
    if((int)$doc_id <= 0 || !cheque_table_exists($conn, 'cheque_receipts')){
        return null;
    }
    $stmt = mysqli_prepare($conn, "SELECT c.cheque_no, c.cheque_date, c.bank_name FROM cheque_receipts c
        INNER JOIN transactions t ON t.id=c.transaction_id
        WHERE c.user_id=? AND c.source_type=? AND c.reference_id=? ORDER BY c.id DESC LIMIT 1");
    $user_id = (int)$user_id;
    $doc_id = (int)$doc_id;
    mysqli_stmt_bind_param($stmt, 'isi', $user_id, $doc_type, $doc_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    return $row ?: cheque_draft($conn, $user_id, $doc_type, $doc_id);
}

// For printing a document: its cheque (no, date as dd-mm-yyyy, bank, amount), or null.
// A pending (not yet posted) invoice shows the cheque typed on its form.
function cheque_print_details($conn, $user_id, $doc_type, $doc_id)
{
    $doc_id = (int)$doc_id;
    $user_id = (int)$user_id;
    if($doc_id <= 0 || !cheque_table_exists($conn, 'cheque_receipts')){
        return null;
    }
    $stmt = mysqli_prepare($conn, "SELECT c.cheque_no, c.cheque_date, c.bank_name, c.amount FROM cheque_receipts c
        INNER JOIN transactions t ON t.id=c.transaction_id
        WHERE c.user_id=? AND c.source_type=? AND c.reference_id=? ORDER BY c.id DESC LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'isi', $user_id, $doc_type, $doc_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: cheque_draft($conn, $user_id, $doc_type, $doc_id);
    if(!$row || trim((string)($row['cheque_no'] ?? '')) === ''){
        return null;
    }
    $date = cheque_normalize_date((string)($row['cheque_date'] ?? ''));
    return [
        'cheque_no' => trim((string)$row['cheque_no']),
        'cheque_date' => $date !== '' ? date('d-m-Y', strtotime($date)) : trim((string)($row['cheque_date'] ?? '')),
        'bank_name' => trim((string)($row['bank_name'] ?? '')),
        'amount' => isset($row['amount']) ? (float)$row['amount'] : null,
    ];
}

// A document whose cheque was already passed or bounced cannot be edited or deleted
// (its money has left the Cheque Payment wallet). Returns the message, or ''.
function cheque_document_lock_message($conn, $user_id, $doc_type, $doc_id)
{
    if((int)$doc_id <= 0 || !cheque_table_exists($conn, 'cheque_receipts')){
        return '';
    }
    $stmt = mysqli_prepare($conn, "SELECT c.cheque_no, c.status FROM cheque_receipts c
        INNER JOIN transactions t ON t.id=c.transaction_id
        WHERE c.user_id=? AND c.source_type=? AND c.reference_id=? AND c.status<>'pending' LIMIT 1");
    $user_id = (int)$user_id;
    $doc_id = (int)$doc_id;
    mysqli_stmt_bind_param($stmt, 'isi', $user_id, $doc_type, $doc_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    return $row ? 'Cheque ' . $row['cheque_no'] . ' of this payment is already ' . $row['status'] . ', so it cannot be changed or deleted.' : '';
}

function cheque_customer_for($conn, $user_id, $doc_type, $reference_id)
{
    $reference_id = (int)$reference_id;
    $user_id = (int)$user_id;
    if($doc_type === 'invoice'){
        $row = mysqli_fetch_row(mysqli_query($conn, "SELECT customer_id FROM invoices WHERE id={$reference_id} AND user_id={$user_id} LIMIT 1"));
        return (int)($row[0] ?? 0);
    }
    // Debit/Credit Voucher: the voucher's customer (0 for a vendor).
    if($doc_type === 'dc_voucher'){
        $row = mysqli_fetch_row(mysqli_query($conn, "SELECT party_id FROM dc_vouchers WHERE id={$reference_id} AND user_id={$user_id} AND party_type='customer' LIMIT 1"));
        return (int)($row[0] ?? 0);
    }
    if($doc_type === 'booking'){
        $row = mysqli_fetch_row(mysqli_query($conn, "SELECT customer_id FROM booking_invoices WHERE id={$reference_id} AND user_id={$user_id} LIMIT 1"));
        return (int)($row[0] ?? 0);
    }
    // Due payment: the customer chosen on the form.
    if((int)($_POST['customer_id'] ?? 0) > 0){
        return (int)$_POST['customer_id'];
    }
    $row = mysqli_fetch_row(mysqli_query($conn, "SELECT customer_id FROM customer_payments WHERE id={$reference_id} AND user_id={$user_id} LIMIT 1"));

    return (int)($row[0] ?? 0);
}

// Called by record_wallet_transaction() after it saved a row: money received into the
// Cheque Payment wallet becomes a cheque waiting to be passed.
function cheque_after_transaction($conn, $transaction_id, $txn_no, $user_id, $branch_id, $wallet_id, $transaction_type, $reference_id, $amount)
{
    $types = cheque_receive_types();
    if(!isset($types[$transaction_type]) || (float)$amount <= 0 || !is_cheque_wallet($conn, $wallet_id)){
        return;
    }
    $doc_type = $types[$transaction_type];
    $details = cheque_request_details();
    if(!$details && $doc_type !== 'payment'){
        $details = cheque_draft($conn, $user_id, $doc_type, $reference_id);
    }
    $error = cheque_details_error($details);
    if($error !== ''){
        throw new Exception($error);
    }

    $customer_id = cheque_customer_for($conn, $user_id, $doc_type, $reference_id);
    // A cheque is followed up with its customer: Instant Customer (no customer) cannot pay by cheque.
    // (A Debit/Credit Voucher always has its party: a vendor's cheque has no customer.)
    if($customer_id <= 0 && $doc_type !== 'dc_voucher'){
        throw new Exception('Instant Customer cannot pay by Cheque. Enter the customer (name and phone) or choose another wallet.');
    }
    $stmt = mysqli_prepare($conn, "INSERT INTO cheque_receipts
        (user_id, branch_id, wallet_id, transaction_id, txn_no, source_type, reference_id, customer_id, amount, cheque_no, cheque_date, bank_name)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $user_id = (int)$user_id;
    $branch_id = (int)$branch_id;
    $wallet_id = (int)$wallet_id;
    $transaction_id = (int)$transaction_id;
    $reference_id = (int)$reference_id;
    $amount = round((float)$amount, 2);
    $txn_no = (string)$txn_no;
    mysqli_stmt_bind_param($stmt, 'iiiissiidsss', $user_id, $branch_id, $wallet_id, $transaction_id, $txn_no, $doc_type, $reference_id, $customer_id, $amount, $details['cheque_no'], $details['cheque_date'], $details['bank_name']);
    if(!mysqli_stmt_execute($stmt)){
        throw new Exception('The cheque could not be saved.');
    }
}

// Cheque Payment wallet ids of the company (for the form script).
function cheque_wallet_ids($conn, $user_id)
{
    $ids = [];
    $result = mysqli_query($conn, 'SELECT id FROM wallets WHERE user_id=' . (int)$user_id . ' AND is_system=' . CHEQUE_WALLET_FLAG);
    while($result && ($row = mysqli_fetch_row($result))){
        $ids[] = (int)$row[0];
    }

    return $ids;
}

/*
| The cheque number / date / bank boxes. Hidden until the form's wallet box ($wallet_field)
| is the Cheque Payment wallet, or a Multi-wallet amount is entered for it; then required.
*/
function cheque_fields_html($conn, $user_id, $wallet_field = 'receive_wallet_id', $prefill = null)
{
    static $instance = 0;
    $instance++;
    $ids = cheque_wallet_ids($conn, $user_id);
    if(!$ids){
        return '';
    }
    $prefill = $prefill ?: [];
    $no = trim((string)($_POST['cheque_no'] ?? ($prefill['cheque_no'] ?? '')));
    $date_raw = trim((string)($_POST['cheque_date'] ?? ($prefill['cheque_date'] ?? '')));
    $date = $date_raw !== '' && cheque_normalize_date($date_raw) !== '' ? date('d-m-Y', strtotime(cheque_normalize_date($date_raw))) : $date_raw;
    $bank = trim((string)($_POST['cheque_bank'] ?? ($prefill['bank_name'] ?? '')));
    $box = 'cheque-details-' . $instance;
    $e = fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');

    ob_start();
    ?>
<div class="cheque-details mt-2 p-2 border rounded" id="<?= $box; ?>" data-wallet-field="<?= $e($wallet_field); ?>" data-cheque-wallets="<?= $e(implode(',', $ids)); ?>" style="display:none;border-color:#17a2b8 !important;background:#f3fbfd">
    <div class="font-weight-bold text-info mb-2"><i class="fas fa-money-check mr-1"></i>Cheque details</div>
    <div class="form-row">
        <div class="col-md-4 mb-2"><label class="small mb-1">Cheque No.</label><input type="text" name="cheque_no" class="form-control form-control-sm" maxlength="60" value="<?= $e($no); ?>" autocomplete="off"></div>
        <div class="col-md-4 mb-2"><label class="small mb-1">Cheque Date</label><div class="input-group input-group-sm cheque-date-group" style="position:relative"><input type="text" name="cheque_date" class="form-control form-control-sm cheque-date" placeholder="dd-mm-yyyy" value="<?= $e($date); ?>" autocomplete="off"><div class="input-group-append"><button type="button" class="btn btn-outline-info cheque-date-open" tabindex="-1" title="Pick a date"><i class="far fa-calendar-alt"></i></button></div><input type="date" class="cheque-date-picker" tabindex="-1" aria-hidden="true" style="position:absolute;left:0;bottom:0;width:100%;height:1px;opacity:0;pointer-events:none;border:0;padding:0"></div></div>
        <div class="col-md-4 mb-2"><label class="small mb-1">Bank Name</label><input type="text" name="cheque_bank" class="form-control form-control-sm" maxlength="120" value="<?= $e($bank); ?>" autocomplete="off"></div>
    </div>
</div>
<script>
(function(){
    var box = document.getElementById(<?= json_encode($box); ?>);
    if(!box){ return; }
    var form = box.closest('form') || document;
    var ids = box.getAttribute('data-cheque-wallets').split(',');
    var field = box.getAttribute('data-wallet-field');
    function usesCheque(){
        var select = form.querySelector('[name="' + field + '"]');
        if(select && ids.indexOf(String(select.value)) !== -1){ return true; }
        var found = false;
        ids.forEach(function(id){
            var input = form.querySelector('[name="wallet_split[' + id + ']"]');
            if(input && parseFloat(input.value) > 0 && select && String(select.value).toLowerCase() === 'multi'){ found = true; }
        });
        return found;
    }
    // Instant Customer: no customer chosen and no name / phone / address typed.
    function isInstant(){
        var id = form.querySelector('[name="customer_id"]');
        if(!id || parseInt(id.value, 10) > 0){ return false; }
        return !['customer_name', 'customer_phone', 'customer_address'].some(function(name){
            var input = form.querySelector('[name="' + name + '"]');
            return input && String(input.value || '').trim() !== '';
        });
    }
    var instantNote = document.createElement('div');
    instantNote.className = 'alert alert-danger py-1 px-2 mb-2 small cheque-instant-note';
    instantNote.innerHTML = '<i class="fas fa-exclamation-triangle mr-1"></i>' + "Instant Customer cannot pay by Cheque. Enter the customer (name and phone) or choose another wallet.";
    instantNote.style.display = 'none';
    box.insertBefore(instantNote, box.children[1] || null);
    function refresh(){
        var on = usesCheque();
        box.style.display = on ? '' : 'none';
        instantNote.style.display = on && isInstant() ? '' : 'none';
        box.querySelectorAll('input:not(.cheque-date-picker)').forEach(function(input){ input.required = on; });
    }
    form.addEventListener('change', refresh);
    form.addEventListener('input', refresh);
    // Pages change the wallet box with jQuery too (e.g. the POS after a sale); jQuery loads
    // at the end of the page, so its listener is added once the page is ready.
    var hookJquery = function(){ if(window.jQuery){ jQuery(form).on('change input', refresh); } };
    if(document.readyState === 'loading'){ document.addEventListener('DOMContentLoaded', hookJquery); }else{ hookJquery(); }
    // dd-mm-yyyy check before sending.
    form.addEventListener('submit', function(event){
        if(!usesCheque()){ return; }
        if(isInstant()){
            event.preventDefault();
            event.stopImmediatePropagation();
            alert("Instant Customer cannot pay by Cheque. Enter the customer (name and phone) or choose another wallet.");
            return;
        }
        var date = box.querySelector('.cheque-date');
        if(date && !/^\d{2}-\d{2}-\d{4}$/.test(date.value.trim())){
            event.preventDefault();
            alert('Cheque Date: use dd-mm-yyyy.');
            date.focus();
        }
    }, true);
    var dateBox = box.querySelector('.cheque-date'), picker = box.querySelector('.cheque-date-picker');
    function openCalendar(){
        if(!picker || typeof picker.showPicker !== 'function'){ return; }
        var m = /^(\d{2})-(\d{2})-(\d{4})$/.exec(dateBox.value.trim());
        picker.value = m ? m[3] + '-' + m[2] + '-' + m[1] : '';
        try{ picker.showPicker(); }catch(e){}
    }
    if(dateBox && picker){
        dateBox.addEventListener('click', openCalendar);
        box.querySelector('.cheque-date-open').addEventListener('click', function(){ dateBox.focus(); openCalendar(); });
        picker.addEventListener('change', function(){
            var p = /^(\d{4})-(\d{2})-(\d{2})$/.exec(picker.value);
            if(!p){ return; }
            dateBox.value = p[3] + '-' + p[2] + '-' + p[1];
            dateBox.dispatchEvent(new Event('input', {bubbles: true}));
            dateBox.dispatchEvent(new Event('change', {bubbles: true}));
        });
    }
    refresh();
})();
</script>
    <?php

    return ob_get_clean();
}
