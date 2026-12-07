<?php
/*
|--------------------------------------------------------------------------
| Ledger documents (customer, vendor and staff ledgers)
|--------------------------------------------------------------------------
| Up to 3 documents of up to 5 MB each per customer, vendor or staff member
| (agreements, NID copies, cheques ...). Files live in uploads/ledger_documents,
| which the web server does not serve directly: every view or download goes
| through a page that checks the login first. Super Admin sees all of them on
| super_admin/ledger_documents.php.
|
| The option is off for every company until Super Admin turns it on for that company
| (users.ledger_documents_enabled, Super Admin > Subscription).
*/

require_once __DIR__ . '/schema_cache_helper.php';

const LEDGER_DOCUMENT_MAX_FILES = 3;
const LEDGER_DOCUMENT_MAX_BYTES = 5242880; // 5 MB

function ledger_document_party_types()
{
    return ['customer' => 'Customer', 'supplier' => 'Vendor', 'staff' => 'Staff'];
}

// Extension => the content types a real file of that kind reports.
function ledger_document_allowed_types()
{
    return [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
        'doc' => ['application/msword', 'application/x-ole-storage', 'application/CDFV2', 'application/vnd.ms-office'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xls' => ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/CDFV2', 'application/vnd.ms-office'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
    ];
}

// PDF and pictures open in the browser; Word and Excel files are downloaded.
function ledger_document_opens_in_browser($extension)
{
    return in_array(strtolower((string)$extension), ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true);
}

function ensure_ledger_documents_table($conn)
{
    static $checked = false;
    if($checked || !schema_once('ensure_ledger_documents_table')){
        $checked = true;
        return;
    }
    $checked = true;

    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS ledger_documents (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        party_type VARCHAR(20) NOT NULL,
        party_id BIGINT UNSIGNED NOT NULL,
        original_name VARCHAR(255) NOT NULL,
        file_name VARCHAR(255) NOT NULL,
        mime_type VARCHAR(120) NOT NULL DEFAULT '',
        file_size INT UNSIGNED NOT NULL DEFAULT 0,
        uploaded_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_ledger_documents_party (user_id, party_type, party_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// The folder, created with a rule that stops the web server from serving its files directly.
function ledger_documents_dir()
{
    $dir = dirname(__DIR__) . '/uploads/ledger_documents';
    if(!is_dir($dir)){
        @mkdir($dir, 0755, true);
    }
    if(!is_file($dir . '/.htaccess')){
        @file_put_contents($dir . '/.htaccess', "# Ledger documents are served only through the app (login required).\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
    }
    if(!is_file($dir . '/index.html')){
        @file_put_contents($dir . '/index.html', '');
    }

    return $dir;
}

function ensure_ledger_documents_enabled_column($conn)
{
    static $checked = false;
    if($checked || !schema_once('ensure_ledger_documents_enabled_column')){
        $checked = true;
        return;
    }
    $checked = true;
    $column = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'ledger_documents_enabled'");
    if($column && mysqli_num_rows($column) === 0){
        mysqli_query($conn, "ALTER TABLE users ADD COLUMN ledger_documents_enabled TINYINT(1) NOT NULL DEFAULT 0");
    }
}

// Whether Super Admin has turned Ledger Documents on for the company.
function ledger_documents_enabled($conn, $company_id)
{
    static $cache = [];
    $company_id = (int)$company_id;
    if($company_id <= 0){
        return false;
    }
    if(!array_key_exists($company_id, $cache)){
        try{
            ensure_ledger_documents_enabled_column($conn);
            $stmt = mysqli_prepare($conn, 'SELECT ledger_documents_enabled FROM users WHERE id=? LIMIT 1');
            mysqli_stmt_bind_param($stmt, 'i', $company_id);
            mysqli_stmt_execute($stmt);
            $row = mysqli_fetch_row(mysqli_stmt_get_result($stmt));
            $cache[$company_id] = !empty($row[0]);
        }catch(Throwable $e){
            $cache[$company_id] = false;
        }
    }

    return $cache[$company_id];
}

// The customer, vendor or staff member's name, or null when it is not this company's.
function ledger_document_party_name($conn, $company_id, $party_type, $party_id)
{
    $sources = [
        'customer' => 'SELECT customer_name FROM customers WHERE id=? AND user_id=? LIMIT 1',
        'supplier' => 'SELECT supplier_name FROM suppliers WHERE id=? AND user_id=? LIMIT 1',
        'staff' => 'SELECT name FROM staff WHERE id=? AND user_id=? LIMIT 1',
    ];
    if(!isset($sources[$party_type]) || (int)$party_id <= 0 || (int)$company_id <= 0){
        return null;
    }
    $stmt = mysqli_prepare($conn, $sources[$party_type]);
    if(!$stmt){
        return null;
    }
    $party_id = (int)$party_id;
    $company_id = (int)$company_id;
    mysqli_stmt_bind_param($stmt, 'ii', $party_id, $company_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_row(mysqli_stmt_get_result($stmt));

    return $row ? (string)$row[0] : null;
}

function ledger_documents_for($conn, $company_id, $party_type, $party_id)
{
    ensure_ledger_documents_table($conn);
    $stmt = mysqli_prepare($conn, 'SELECT * FROM ledger_documents WHERE user_id=? AND party_type=? AND party_id=? ORDER BY id ASC');
    $company_id = (int)$company_id;
    $party_id = (int)$party_id;
    mysqli_stmt_bind_param($stmt, 'isi', $company_id, $party_type, $party_id);
    mysqli_stmt_execute($stmt);

    return mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
}

// One document; $company_id 0 = any company (Super Admin).
function ledger_document_find($conn, $document_id, $company_id)
{
    ensure_ledger_documents_table($conn);
    $document_id = (int)$document_id;
    $company_id = (int)$company_id;
    if($company_id > 0){
        $stmt = mysqli_prepare($conn, 'SELECT * FROM ledger_documents WHERE id=? AND user_id=? LIMIT 1');
        mysqli_stmt_bind_param($stmt, 'ii', $document_id, $company_id);
    }else{
        $stmt = mysqli_prepare($conn, 'SELECT * FROM ledger_documents WHERE id=? LIMIT 1');
        mysqli_stmt_bind_param($stmt, 'i', $document_id);
    }
    mysqli_stmt_execute($stmt);

    return mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: null;
}

function ledger_document_format_size($bytes)
{
    $bytes = (int)$bytes;
    if($bytes >= 1048576){
        return number_format($bytes / 1048576, 1) . ' MB';
    }

    return number_format(max(1, (int)ceil($bytes / 1024))) . ' KB';
}

// Saves one uploaded file. Returns [ok, message].
function ledger_document_store($conn, $company_id, $party_type, $party_id, $file, $uploaded_by)
{
    ensure_ledger_documents_table($conn);

    if(count(ledger_documents_for($conn, $company_id, $party_type, $party_id)) >= LEDGER_DOCUMENT_MAX_FILES){
        return [false, 'Only ' . LEDGER_DOCUMENT_MAX_FILES . ' documents can be kept. Delete one to add another.'];
    }
    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if($error === UPLOAD_ERR_NO_FILE){
        return [false, 'Choose a file to upload.'];
    }
    if($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || (int)($file['size'] ?? 0) > LEDGER_DOCUMENT_MAX_BYTES){
        return [false, 'The file is larger than 5 MB.'];
    }
    if($error !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))){
        return [false, 'The file could not be uploaded. Please try again.'];
    }
    if((int)$file['size'] <= 0){
        return [false, 'The file is empty.'];
    }

    $original = trim(str_replace(["\r", "\n", "\0"], '', basename((string)($file['name'] ?? 'document'))));
    $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    $allowed = ledger_document_allowed_types();
    if(!isset($allowed[$extension])){
        return [false, 'Only PDF, JPG, PNG, WEBP, Word (DOC, DOCX) and Excel (XLS, XLSX) files can be uploaded.'];
    }
    // The content must match the extension (a renamed program file is refused).
    $mime = '';
    if(function_exists('finfo_open')){
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = (string)finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
    }
    if($mime !== '' && !in_array($mime, $allowed[$extension], true)){
        return [false, 'The file content does not match its type (.' . $extension . ').'];
    }

    $dir = ledger_documents_dir();
    $stored = 'doc_' . (int)$company_id . '_' . substr($party_type, 0, 1) . (int)$party_id . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(6)) . '.' . $extension;
    if(!@move_uploaded_file($file['tmp_name'], $dir . '/' . $stored)){
        return [false, 'The file could not be saved. Please try again.'];
    }

    $original = function_exists('mb_substr') ? mb_substr($original, 0, 200, 'UTF-8') : substr($original, 0, 200);
    $size = (int)$file['size'];
    $mime = $mime !== '' ? $mime : $allowed[$extension][0];
    $stmt = mysqli_prepare($conn, 'INSERT INTO ledger_documents (user_id, party_type, party_id, original_name, file_name, mime_type, file_size, uploaded_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $company_id = (int)$company_id;
    $party_id = (int)$party_id;
    $uploaded_by = (int)$uploaded_by;
    mysqli_stmt_bind_param($stmt, 'isisssii', $company_id, $party_type, $party_id, $original, $stored, $mime, $size, $uploaded_by);
    if(!mysqli_stmt_execute($stmt)){
        @unlink($dir . '/' . $stored);
        return [false, 'The document could not be saved. Please try again.'];
    }

    return [true, 'Document uploaded.'];
}

function ledger_document_remove($conn, $document)
{
    $stmt = mysqli_prepare($conn, 'DELETE FROM ledger_documents WHERE id=? AND user_id=?');
    $id = (int)$document['id'];
    $company_id = (int)$document['user_id'];
    mysqli_stmt_bind_param($stmt, 'ii', $id, $company_id);
    mysqli_stmt_execute($stmt);
    $path = ledger_documents_dir() . '/' . basename((string)$document['file_name']);
    if(is_file($path)){
        @unlink($path);
    }
}

// Removes every document of a customer, vendor or staff member (when that record is deleted).
function ledger_documents_remove_for($conn, $company_id, $party_type, $party_id)
{
    foreach(ledger_documents_for($conn, $company_id, $party_type, $party_id) as $document){
        ledger_document_remove($conn, $document);
    }
}

// Sends the file: PDF and pictures open in the browser tab, other files download.
function ledger_document_send($document, $force_download = false)
{
    $path = ledger_documents_dir() . '/' . basename((string)$document['file_name']);
    if(!is_file($path)){
        http_response_code(404);
        exit('The file was not found.');
    }
    $extension = strtolower(pathinfo((string)$document['file_name'], PATHINFO_EXTENSION));
    $types = ledger_document_allowed_types();
    $type = $types[$extension][0] ?? 'application/octet-stream';
    $name = preg_replace('/[^A-Za-z0-9._ -]+/', '_', (string)$document['original_name']) ?: ('document.' . $extension);
    $inline = !$force_download && ledger_document_opens_in_browser($extension);

    while(ob_get_level() > 0){
        ob_end_clean();
    }
    header('Content-Type: ' . $type);
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"; filename*=UTF-8\'\'' . rawurlencode((string)$document['original_name']));
    header('X-Content-Type-Options: nosniff');
    header('Content-Security-Policy: sandbox');
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}

function ledger_document_token()
{
    if(empty($_SESSION['ledger_document_token'])){
        $_SESSION['ledger_document_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['ledger_document_token'];
}

/*
| The request handler of customers/ledger_document.php, suppliers/ledger_document.php and
| staff/ledger_document.php. Those pages check the module permission first; $back is the
| ledger page the user returns to.
|   GET  ?view=ID (or &download=1)  open / download a document
|   POST action=upload              add a document
|   POST action=delete              remove a document (company admin only)
*/
function ledger_document_handle_request($conn, $party_type, $back_page)
{
    $company_id = (int)($_SESSION['user_id'] ?? 0);
    ensure_ledger_documents_table($conn);

    if(!ledger_documents_enabled($conn, $company_id)){
        http_response_code(403);
        exit('Ledger documents are not active for this company.');
    }

    if(isset($_GET['view'])){
        $document = ledger_document_find($conn, (int)$_GET['view'], $company_id);
        if(!$document || $document['party_type'] !== $party_type){
            http_response_code(404);
            exit('Document not found.');
        }
        ledger_document_send($document, !empty($_GET['download']));
    }

    $party_id = (int)($_POST['party_id'] ?? 0);
    $back = app_path($back_page . '?id=' . $party_id);
    $finish = function($ok, $message) use ($back){
        $_SESSION['ledger_document_flash'] = ['type' => $ok ? 'success' : 'danger', 'text' => $message];
        header('Location: ' . $back . '#ledger-documents');
        exit;
    };

    if(($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'){
        header('Location: ' . $back);
        exit;
    }
    // A file over PHP's post_max_size arrives with an empty POST.
    if(empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0){
        $_SESSION['ledger_document_flash'] = ['type' => 'danger', 'text' => 'The file is larger than 5 MB.'];
        header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? app_path($back_page)));
        exit;
    }
    if(!hash_equals(ledger_document_token(), (string)($_POST['token'] ?? ''))){
        $finish(false, 'This page expired. Reload it and try again.');
    }
    if(ledger_document_party_name($conn, $company_id, $party_type, $party_id) === null){
        $finish(false, 'Record not found.');
    }

    $action = (string)($_POST['action'] ?? '');
    if($action === 'upload'){
        [$ok, $message] = ledger_document_store($conn, $company_id, $party_type, $party_id, $_FILES['document'] ?? [], (int)($_SESSION['login_user_id'] ?? $company_id));
        $finish($ok, $message);
    }
    if($action === 'delete'){
        if(!function_exists('can_delete_company_records') || !can_delete_company_records()){
            $finish(false, 'Only the company admin can delete documents.');
        }
        $document = ledger_document_find($conn, (int)($_POST['document_id'] ?? 0), $company_id);
        if(!$document || $document['party_type'] !== $party_type || (int)$document['party_id'] !== $party_id){
            $finish(false, 'Document not found.');
        }
        ledger_document_remove($conn, $document);
        $finish(true, 'Document deleted.');
    }
    $finish(false, 'Invalid request.');
}

// The "Documents" card on a ledger page. $endpoint: the module's ledger_document.php.
function ledger_documents_card_html($conn, $party_type, $party_id, $endpoint)
{
    $company_id = (int)($_SESSION['user_id'] ?? 0);
    // Shown only after Super Admin turns the option on for the company.
    if(!ledger_documents_enabled($conn, $company_id)){
        return '';
    }
    $documents = ledger_documents_for($conn, $company_id, $party_type, $party_id);
    $can_delete = function_exists('can_delete_company_records') && can_delete_company_records();
    $flash = $_SESSION['ledger_document_flash'] ?? null;
    unset($_SESSION['ledger_document_flash']);
    $count = count($documents);
    $e = fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');

    ob_start();
    ?>
<div class="card" id="ledger-documents">
    <div class="card-header">
        <h3 class="card-title"><i class="fas fa-paperclip mr-2"></i>Documents</h3>
        <div class="card-tools"><span class="badge badge-<?= $count >= LEDGER_DOCUMENT_MAX_FILES ? 'secondary' : 'info'; ?>"><?= $count; ?> / <?= LEDGER_DOCUMENT_MAX_FILES; ?></span></div>
    </div>
    <div class="card-body">
        <?php if($flash){ ?><div class="alert alert-<?= $e($flash['type']); ?> py-2"><?= $e($flash['text']); ?></div><?php } ?>
        <?php if($documents){ ?>
        <div class="table-responsive">
        <table class="table table-bordered table-sm mb-3">
            <thead><tr><th>Document</th><th style="width:110px">Size</th><th style="width:170px">Uploaded</th><th style="width:<?= $can_delete ? 170 : 110; ?>px">Action</th></tr></thead>
            <tbody>
            <?php foreach($documents as $document){
                $extension = strtolower(pathinfo((string)$document['file_name'], PATHINFO_EXTENSION));
                $icon = $extension === 'pdf' ? 'fa-file-pdf text-danger' : (in_array($extension, ['doc', 'docx'], true) ? 'fa-file-word text-primary' : (in_array($extension, ['xls', 'xlsx'], true) ? 'fa-file-excel text-success' : 'fa-file-image text-info'));
                $view_url = $endpoint . '?view=' . (int)$document['id'];
            ?>
                <tr>
                    <td><a href="<?= $e($view_url); ?>" target="_blank" rel="noopener" title="<?= ledger_document_opens_in_browser($extension) ? 'Click to view' : 'Click to download'; ?>"><i class="far <?= $icon; ?> mr-1"></i><?= $e($document['original_name']); ?></a></td>
                    <td><?= $e(ledger_document_format_size($document['file_size'])); ?></td>
                    <td><?= $e(date('d-m-Y h:i A', strtotime((string)$document['created_at']))); ?></td>
                    <td class="text-nowrap">
                        <a href="<?= $e($view_url); ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary" title="View"><i class="fas fa-eye"></i></a>
                        <a href="<?= $e($view_url . '&download=1'); ?>" class="btn btn-sm btn-outline-secondary" title="Download"><i class="fas fa-download"></i></a>
                        <?php if($can_delete){ ?>
                        <form method="post" action="<?= $e($endpoint); ?>" class="d-inline" onsubmit="return confirm('Delete this document?');">
                            <input type="hidden" name="token" value="<?= $e(ledger_document_token()); ?>"><?php if(function_exists('stock_csrf_token')){ // vendor pages sit in the stock module ?><input type="hidden" name="stock_csrf" value="<?= $e(stock_csrf_token()); ?>"><?php } ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="party_id" value="<?= (int)$party_id; ?>">
                            <input type="hidden" name="document_id" value="<?= (int)$document['id']; ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete"><i class="fas fa-trash"></i></button>
                        </form>
                        <?php } ?>
                    </td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
        </div>
        <?php }else{ ?>
        <p class="text-muted mb-3">No documents uploaded yet.</p>
        <?php } ?>

        <?php if($count < LEDGER_DOCUMENT_MAX_FILES){ ?>
        <form method="post" action="<?= $e($endpoint); ?>" enctype="multipart/form-data" class="ledger-document-form">
            <input type="hidden" name="token" value="<?= $e(ledger_document_token()); ?>"><?php if(function_exists('stock_csrf_token')){ // vendor pages sit in the stock module ?><input type="hidden" name="stock_csrf" value="<?= $e(stock_csrf_token()); ?>"><?php } ?>
            <input type="hidden" name="action" value="upload">
            <input type="hidden" name="party_id" value="<?= (int)$party_id; ?>">
            <div class="input-group" style="max-width:560px">
                <div class="custom-file">
                    <input type="file" name="document" class="custom-file-input" id="ledger-document-file" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx" required>
                    <label class="custom-file-label" for="ledger-document-file">Choose document</label>
                </div>
                <div class="input-group-append"><button type="submit" class="btn btn-primary"><i class="fas fa-upload mr-1"></i>Upload</button></div>
            </div>
            <small class="form-text text-muted">Up to <?= LEDGER_DOCUMENT_MAX_FILES; ?> documents, 5 MB each: PDF, JPG, PNG, WEBP, Word or Excel.</small>
        </form>
        <script>
        (function(){
            var input = document.getElementById('ledger-document-file');
            if(!input){ return; }
            input.addEventListener('change', function(){
                var label = input.parentNode.querySelector('.custom-file-label');
                var file = input.files && input.files[0];
                if(label){ label.textContent = file ? file.name : 'Choose document'; }
                if(file && file.size > <?= LEDGER_DOCUMENT_MAX_BYTES; ?>){
                    alert('The file is larger than 5 MB.');
                    input.value = '';
                    if(label){ label.textContent = 'Choose document'; }
                }
            });
        })();
        </script>
        <?php }else{ ?>
        <small class="text-muted">The limit of <?= LEDGER_DOCUMENT_MAX_FILES; ?> documents is reached. <?= $can_delete ? 'Delete one to upload another.' : ''; ?></small>
        <?php } ?>
    </div>
</div>
    <?php

    return ob_get_clean();
}
