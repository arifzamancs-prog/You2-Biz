<?php
/*
 * Super Admin → a company → Create Invoice (includes/associate_company_helper.php).
 *
 * POST action (JSON, Super Admin session):
 *   check  - is the company already a customer of the Associate Company (Customer ID = company ID)?
 *            If not: its profile (name, phone, email), the Associate Company's staff for Ref., and
 *            any customer with the same phone / email.
 *   create - adds the company as that customer (Ref. = the chosen staff member).
 *   use    - an existing customer.
 *   All three end with the popup URL of the Associate Company's Create Invoice page.
 *
 * GET view=invoice | print: the Associate Company's own create_invoice/index.php or print.php,
 * run as that company for this one request only. The Super Admin session comes back when the
 * request ends, so the Super Admin panel (and every other tab) stays logged in as Super Admin.
 * GET view=done: the invoice is saved; the popup tells the Super Admin page to download its PDF.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../includes/app_config.php';

if (empty($_SESSION['super_admin']) || $_SESSION['super_admin'] !== true) {
    header('Location: ' . app_path('login.php'));
    exit;
}

// Company search for Super Admin → Settings → Associate Company: "Name [ID: x]" (20 at a time).
if (isset($_GET['companies'])) {
    require_once __DIR__ . '/../includes/auth.php';
    require_once __DIR__ . '/../includes/db.php';
    header('Content-Type: application/json; charset=utf-8');
    $term = trim((string)$_GET['companies']);
    $like = '%' . $term . '%';
    $id = ctype_digit($term) ? (int)$term : 0;
    $stmt = mysqli_prepare($conn, "SELECT id, name FROM users WHERE role='admin' AND (?='' OR id=? OR name LIKE ? OR phone LIKE ? OR email LIKE ?) ORDER BY (id=?) DESC, name LIMIT 20");
    mysqli_stmt_bind_param($stmt, 'sisssi', $term, $id, $like, $like, $like, $id);
    mysqli_stmt_execute($stmt);
    $results = [];
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC) as $row) {
        $results[] = ['id' => (int)$row['id'], 'text' => $row['name'] . ' [ID: ' . (int)$row['id'] . ']'];
    }
    echo json_encode(['results' => $results], JSON_UNESCAPED_UNICODE);
    exit;
}

$__assoc_action = (string)($_POST['action'] ?? '');
$__assoc_view = (string)($_GET['view'] ?? 'invoice');

// ---------- the customer step (JSON) ----------
if ($__assoc_action !== '') {
    require_once __DIR__ . '/../includes/auth.php';
    require_once __DIR__ . '/../includes/db.php';
    require_once __DIR__ . '/../includes/associate_company_helper.php';
    require_once __DIR__ . '/../includes/contact_unique_helper.php';
    require_once __DIR__ . '/../includes/input_validation_helper.php';
    require_once __DIR__ . '/../includes/lead_management_helper.php';
    header('Content-Type: application/json; charset=utf-8');
    $reply = static function (array $data) {
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    };
    if (!hash_equals((string)($_SESSION['admin_access_csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) {
        $reply(['ok' => false, 'message' => 'This page expired. Reload Super Admin and try again.']);
    }
    $associate = associate_company_row($conn);
    if (!$associate) {
        $reply(['ok' => false, 'message' => 'Set the Associate Company first (Super Admin → Settings).']);
    }
    $associate_id = (int)$associate['id'];
    $company = associate_company_row($conn, (int)($_POST['company_id'] ?? 0));
    if (!$company) {
        $reply(['ok' => false, 'message' => 'Company not found.']);
    }
    if ((int)$company['id'] === $associate_id) {
        $reply(['ok' => false, 'message' => 'This is the Associate Company itself.']);
    }
    $code = (string)(int)$company['id'];

    // The popup: the Associate Company's Create Invoice page with this customer chosen.
    $open = static function ($customer_id) use ($associate, $company, $reply) {
        $_SESSION['associate_invoice'] = [
            'company_id' => (int)$associate['id'],
            'company_name' => (string)$associate['name'],
            'customer_id' => (int)$customer_id,
            'for_company_id' => (int)$company['id'],
            'session' => associate_company_session($associate),
        ];
        unset($_SESSION['associate_ctx_session']);
        $reply(['ok' => true, 'frame' => app_path('super_admin/associate_invoice.php?view=invoice'), 'associate' => $associate['name'] . ' [ID: ' . (int)$associate['id'] . ']']);
    };
    $customer_by_code = static function () use ($conn, $associate_id, $code) {
        $stmt = mysqli_prepare($conn, 'SELECT id, customer_name, customer_code, phone, email FROM customers WHERE user_id=? AND customer_code=? LIMIT 1');
        mysqli_stmt_bind_param($stmt, 'is', $associate_id, $code);
        mysqli_stmt_execute($stmt);
        return mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: null;
    };

    if ($__assoc_action === 'check') {
        $existing = $customer_by_code();
        if ($existing) {
            $open((int)$existing['id']);
        }
        // Same phone / email under another Customer ID: shown so the customer is not made twice.
        $matches = [];
        $phone = trim((string)$company['phone']);
        $email = trim((string)$company['email']);
        $stmt = mysqli_prepare($conn, "SELECT id, customer_name, customer_code, phone, email FROM customers WHERE user_id=? AND ((?<>'' AND phone=?) OR (?<>'' AND email=?)) LIMIT 5");
        mysqli_stmt_bind_param($stmt, 'issss', $associate_id, $phone, $phone, $email, $email);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($result)) {
            $matches[] = ['id' => (int)$row['id'], 'text' => $row['customer_name'] . ' [ID: ' . ($row['customer_code'] ?: '-') . '] ' . trim($row['phone'] . ' ' . $row['email'])];
        }
        $staff = [];
        $stmt = mysqli_prepare($conn, "SELECT id, name FROM staff WHERE user_id=? AND status='active' ORDER BY name");
        mysqli_stmt_bind_param($stmt, 'i', $associate_id);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($result)) {
            $staff[] = ['id' => (int)$row['id'], 'name' => (string)$row['name']];
        }
        $photo = associate_company_photo_file($conn, $company);
        $reply(['ok' => true, 'new' => true, 'associate' => $associate['name'] . ' [ID: ' . $associate_id . ']', 'staff' => $staff, 'matches' => $matches,
            'customer' => ['code' => $code, 'name' => (string)$company['name'], 'phone' => $phone, 'email' => $email,
                'address' => trim((string)$company['address']) === 'None' ? '' : trim((string)$company['address']),
                'photo' => $photo !== '' ? app_path('uploads/avatars/' . rawurlencode($photo)) : '']]);
    }

    if ($__assoc_action === 'use') {
        $customer_id = (int)($_POST['customer_id'] ?? 0);
        $stmt = mysqli_prepare($conn, 'SELECT id FROM customers WHERE id=? AND user_id=? LIMIT 1');
        mysqli_stmt_bind_param($stmt, 'ii', $customer_id, $associate_id);
        mysqli_stmt_execute($stmt);
        if (!mysqli_fetch_row(mysqli_stmt_get_result($stmt))) {
            $reply(['ok' => false, 'message' => 'Customer not found.']);
        }
        $open($customer_id);
    }

    if ($__assoc_action === 'create') {
        $existing = $customer_by_code();
        if ($existing) {
            $open((int)$existing['id']);
        }
        $name = normalize_person_name((string)($_POST['customer_name'] ?? ''));
        $phone = trim((string)($_POST['phone'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $ref_staff_id = (int)($_POST['ref_staff_id'] ?? 0);
        $address = mb_substr(trim((string)($_POST['address'] ?? '')), 0, 500);
        $error = validate_person_name($name, 'Customer name');
        if ($error === '') $error = validate_phone_input($phone, 'Phone', true);
        if ($error === '') $error = validate_email_input($email, 'Email', true);
        if ($error === '' && $address === '') $error = 'Address is required.';
        // What is typed here is the company's profile too: the same checks as Edit Profile.
        if ($error === '') $error = contact_duplicate_message_in_table($conn, 'users', 'User', 'email', $email, (int)$company['id']);
        if ($error === '') $error = contact_duplicate_message_in_table($conn, 'users', 'User', 'phone', $phone, (int)$company['id']);
        // A new profile photo (JPG / PNG, up to 2 MB), as the company's Profile page takes it.
        $photo_upload = $_FILES['photo'] ?? null;
        $has_photo = is_array($photo_upload) && (int)($photo_upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        $photo_ext = '';
        if ($error === '' && $has_photo) {
            $photo_ext = strtolower(pathinfo((string)$photo_upload['name'], PATHINFO_EXTENSION));
            if ((int)$photo_upload['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$photo_upload['tmp_name'])) $error = 'The photo could not be uploaded.';
            elseif (!in_array($photo_ext, ['jpg', 'jpeg', 'png'], true) || !@getimagesize((string)$photo_upload['tmp_name'])) $error = 'Photo: choose a JPG or PNG picture.';
            elseif ((int)$photo_upload['size'] > 2 * 1024 * 1024) $error = 'Photo: the maximum size is 2 MB.';
        }
        if ($error === '' && $ref_staff_id <= 0) $error = 'Select the Ref.';
        if ($error === '') {
            $stmt = mysqli_prepare($conn, "SELECT id FROM staff WHERE id=? AND user_id=? AND status='active' LIMIT 1");
            mysqli_stmt_bind_param($stmt, 'ii', $ref_staff_id, $associate_id);
            mysqli_stmt_execute($stmt);
            if (!mysqli_fetch_row(mysqli_stmt_get_result($stmt))) $error = 'The selected Ref. is not valid.';
        }
        // The same customer rules as Create Customer (the company's own login phone / email is allowed:
        // this customer is that company).
        if ($error === '') {
            $duplicate = '';
            if (contact_has_duplicate_in_table($conn, 'customers', 'Customer', 'phone', $phone, 0, $duplicate, $associate_id)
                || contact_has_duplicate_in_table($conn, 'customers', 'Customer', 'email', $email, 0, $duplicate, $associate_id)) {
                $error = $duplicate;
            }
        }
        if ($error !== '') {
            $reply(['ok' => false, 'message' => $error]);
        }
        // The company's profile in Super Admin follows what was typed here.
        $company_id = (int)$company['id'];
        if ($has_photo) {
            $avatar = time() . '_' . $company_id . '.' . $photo_ext;
            if (!move_uploaded_file((string)$photo_upload['tmp_name'], dirname(__DIR__) . '/uploads/avatars/' . $avatar)) {
                $reply(['ok' => false, 'message' => 'The photo could not be saved.']);
            }
            $company['avatar'] = $avatar;
        }
        $stmt = mysqli_prepare($conn, "UPDATE users SET name=?, phone=?, email=?, address=?, avatar=? WHERE id=? AND role='admin' LIMIT 1");
        $avatar_save = (string)($company['avatar'] ?? '');
        mysqli_stmt_bind_param($stmt, 'sssssi', $name, $phone, $email, $address, $avatar_save, $company_id);
        if (!mysqli_stmt_execute($stmt)) {
            $reply(['ok' => false, 'message' => 'The company profile could not be updated.']);
        }
        // The company's profile photo (when it has its own) becomes the customer's photo: a copy,
        // so the customer keeps it even if the company changes its photo.
        $customer_photo = associate_company_copy_photo($conn, $company, $associate_id);
        $stmt = mysqli_prepare($conn, "INSERT INTO customers (user_id, customer_code, customer_name, ref_staff_id, phone, email, address, photo, extra_data, status) VALUES (?, ?, ?, ?, ?, ?, ?, NULLIF(?, ''), '{}', 'active')");
        mysqli_stmt_bind_param($stmt, 'ississss', $associate_id, $code, $name, $ref_staff_id, $phone, $email, $address, $customer_photo);
        if (!mysqli_stmt_execute($stmt)) {
            if ($customer_photo !== '') @unlink(dirname(__DIR__) . '/' . $customer_photo);
            $reply(['ok' => false, 'message' => 'The customer could not be saved.']);
        }
        $customer_id = (int)mysqli_insert_id($conn);
        // Added with a Ref.: the staff member's Successful List shows it (as Create Customer does).
        // (A staff member without a manager login: the lead is the Associate Company admin's.)
        $login_keep = [$_SESSION['login_user_id'] ?? null, $_SESSION['login_name'] ?? null];
        $_SESSION['login_user_id'] = $associate_id;
        $_SESSION['login_name'] = (string)$associate['name'];
        try {
            lead_record_direct_customer($conn, $associate_id, $customer_id, $name, $phone, $email, $ref_staff_id);
        } catch (Throwable $lead_error) {
            error_log('Associate customer lead: ' . $lead_error->getMessage());
        }
        $_SESSION['login_user_id'] = $login_keep[0];
        $_SESSION['login_name'] = $login_keep[1];
        $open($customer_id);
    }

    $reply(['ok' => false, 'message' => 'Invalid request.']);
}

// ---------- the invoice is saved ----------
if ($__assoc_view === 'done' || $__assoc_view === 'blocked') {
    require_once __DIR__ . '/../includes/auth.php';
    require_once __DIR__ . '/../includes/db.php';
    $ctx = $_SESSION['associate_invoice'] ?? [];
    $e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    $invoice = null;
    if ($__assoc_view === 'done' && !empty($ctx['company_id'])) {
        $id = (int)($_GET['id'] ?? 0);
        $company_id = (int)$ctx['company_id'];
        $stmt = mysqli_prepare($conn, 'SELECT bi.id, bi.invoice_no, bi.status, bi.amount, c.customer_name FROM booking_invoices bi LEFT JOIN customers c ON c.id=bi.customer_id AND c.user_id=bi.user_id WHERE bi.id=? AND bi.user_id=? LIMIT 1');
        mysqli_stmt_bind_param($stmt, 'ii', $id, $company_id);
        mysqli_stmt_execute($stmt);
        $invoice = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: null;
    }
    $print_url = $invoice ? app_path('super_admin/associate_invoice.php?view=print&id=' . (int)$invoice['id']) : '';
    ?><!DOCTYPE html>
<html><head><meta charset="utf-8"><title>Invoice</title>
<style>body{font-family:"Source Sans Pro",Arial,sans-serif;margin:0;padding:40px 20px;text-align:center;color:#1f2d3d;background:#f8fafc}.box{max-width:520px;margin:0 auto;background:#fff;border:1px solid #dbe4f0;border-radius:10px;padding:28px}.btn{display:inline-block;margin:6px 4px;padding:8px 16px;border-radius:6px;text-decoration:none;border:1px solid #007bff;color:#007bff;cursor:pointer;background:#fff;font-size:14px}.btn.primary{background:#007bff;color:#fff}.ok{color:#28a745;font-size:42px}.no{color:#dc3545;font-size:42px}</style>
</head><body><div class="box">
<?php if ($invoice) { ?>
    <div class="ok">&#10004;</div>
    <h2 style="margin:8px 0">Invoice <?= $e($invoice['invoice_no']); ?> created</h2>
    <p><?= $e($invoice['customer_name']); ?> &middot; BDT <?= number_format((float)$invoice['amount'], 2); ?> &middot; <?= $e(ucfirst((string)$invoice['status'])); ?></p>
    <p style="color:#6c757d">The PDF is downloading.</p>
    <button type="button" class="btn primary" id="again">Download PDF again</button>
    <a class="btn" href="<?= $e($print_url); ?>" target="_blank" rel="noopener">Open / Print</a>
    <a class="btn" href="<?= $e(app_path('super_admin/associate_invoice.php?view=invoice')); ?>">Create another invoice</a>
    <script>
    (function () {
        var data = {associateInvoice: {url: <?= json_encode($print_url); ?>, name: <?= json_encode((string)$invoice['invoice_no']); ?>}};
        function send() { if (window.parent && window.parent !== window) window.parent.postMessage(data, window.location.origin); }
        send();
        document.getElementById('again').addEventListener('click', send);
    })();
    </script>
<?php } else { ?>
    <div class="no">&#10006;</div>
    <h2 style="margin:8px 0">Could not open the invoice</h2>
    <p><?= $e($_GET['msg'] ?? 'Open Create Invoice again from Super Admin.'); ?></p>
    <a class="btn" href="<?= $e(app_path('super_admin/associate_invoice.php?view=invoice')); ?>">Back to Create Invoice</a>
<?php } ?>
</div></body></html><?php
    exit;
}

// ---------- the Associate Company's own page, as that company, for this request only ----------
$__assoc_ctx = $_SESSION['associate_invoice'] ?? null;
if (!is_array($__assoc_ctx) || empty($__assoc_ctx['company_id']) || !in_array($__assoc_view, ['invoice', 'print'], true)) {
    header('Location: ' . app_path('super_admin/associate_invoice.php?view=blocked'));
    exit;
}
$__assoc_super = $_SESSION;
$__assoc_company_session = $__assoc_super['associate_ctx_session'] ?? null;
if (!is_array($__assoc_company_session) || (int)($__assoc_company_session['user_id'] ?? 0) !== (int)$__assoc_ctx['company_id']) {
    $__assoc_company_session = $__assoc_ctx['session'];
}
unset($__assoc_super['associate_ctx_session']);
$_SESSION = $__assoc_company_session;

// When the request ends (also after a redirect + exit): the page's redirects are pointed back
// here, the company session is kept aside for the next popup request and the Super Admin
// session is put back before PHP saves the session.
register_shutdown_function(static function () use ($__assoc_super, $__assoc_ctx) {
    $location = '';
    foreach (headers_list() as $header) {
        if (stripos($header, 'Location:') === 0) $location = trim(substr($header, 9));
    }
    if ($location !== '' && !headers_sent()) {
        $here = app_path('super_admin/associate_invoice.php');
        if (preg_match('~(?:^|/)print\.php\?id=(\d+)~', $location, $m)) {
            $target = $here . '?view=done&id=' . (int)$m[1];
        } elseif (strpos($location, 'saved=pending') !== false && isset($GLOBALS['conn'])) {
            // Saved as Pending: the invoice this request added.
            $company_id = (int)$__assoc_ctx['company_id'];
            $before = (int)($GLOBALS['__assoc_last_invoice'] ?? 0);
            try {
                $result = mysqli_query($GLOBALS['conn'], "SELECT MAX(id) FROM booking_invoices WHERE user_id={$company_id} AND id>{$before}");
                $row = $result ? mysqli_fetch_row($result) : null;
            } catch (Throwable $error) {
                $row = null;
            }
            $target = (int)($row[0] ?? 0) > 0 ? $here . '?view=done&id=' . (int)$row[0] : $here . '?view=invoice';
        } elseif (preg_match('~(?:^|/)index\.php(\?.*)?$~', $location, $m) && strpos($location, 'create_invoice') === false && strpos($location, '/') === false) {
            $query = ltrim((string)($m[1] ?? ''), '?');
            $target = $here . '?view=invoice' . ($query !== '' ? '&' . $query : '');
        } else {
            // Anything else (permission, login …) is not opened inside the popup.
            parse_str((string)parse_url($location, PHP_URL_QUERY), $query);
            $target = $here . '?view=blocked&msg=' . urlencode((string)($query['error'] ?? 'This page cannot be opened here.'));
        }
        header_remove('Location');
        header('Location: ' . $target);
    }
    $company_now = $_SESSION;
    $_SESSION = $__assoc_super;
    $_SESSION['associate_ctx_session'] = $company_now;
});

// The page inside the popup: no menu, header or footer bar; its own links point back here.
ob_start(static function ($html) use ($__assoc_view) {
    if (stripos($html, '</head>') === false) return $html;
    $style = '<style>.main-header,.main-sidebar,.main-footer,.quick-panel,.quick-panel-toggle,#quick-panel,.app-quick-panel,a[href*="customer_ledger.php"]{display:none!important}'
        . 'body{padding-top:0!important}.content-wrapper{margin-left:0!important;margin-top:0!important;padding-top:6px!important;min-height:0!important}</style>';
    $pos = stripos($html, '</head>');
    $html = substr($html, 0, $pos) . $style . substr($html, $pos);
    // Save & Print: stays in the popup (no new tab); the saved invoice downloads as a PDF.
    $html = str_replace("this.target = '_blank';", "this.target = ''; return;", $html);
    $html = str_replace('href="print.php?id=', 'href="associate_invoice.php?view=print&amp;id=', $html);
    return $html;
});

chdir(dirname(__DIR__) . '/create_invoice');
if ($__assoc_view === 'print') {
    include dirname(__DIR__) . '/create_invoice/print.php';
} else {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' && (int)($__assoc_ctx['customer_id'] ?? 0) > 0) {
        // The customer is chosen already (the page reads it from the form values).
        $_POST['customer_id'] = (int)$__assoc_ctx['customer_id'];
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        // The last invoice before this save (to find a Pending one it adds).
        require_once dirname(__DIR__) . '/includes/auth.php';
        require_once dirname(__DIR__) . '/includes/db.php';
        $__assoc_company = (int)$__assoc_ctx['company_id'];
        try {
            $__assoc_result = mysqli_query($conn, "SELECT COALESCE(MAX(id),0) FROM booking_invoices WHERE user_id={$__assoc_company}");
            $GLOBALS['__assoc_last_invoice'] = $__assoc_result ? (int)(mysqli_fetch_row($__assoc_result)[0] ?? 0) : 0;
        } catch (Throwable $__assoc_error) {
            $GLOBALS['__assoc_last_invoice'] = 0;
        }
    }
    include dirname(__DIR__) . '/create_invoice/index.php';
}
