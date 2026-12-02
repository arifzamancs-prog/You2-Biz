<?php
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/eshop_helper.php';
require_super_admin_user();
ensure_eshop_table($conn);
eshop_ensure_custom_domain_column($conn);
if(empty($_SESSION['eshop_csrf'])) $_SESSION['eshop_csrf'] = bin2hex(random_bytes(32));
$error = '';
$message = $_SESSION['super_admin_flash_message'] ?? '';
unset($_SESSION['super_admin_flash_message']);
if($_SERVER['REQUEST_METHOD'] === 'POST'){
    $company_id = (int)($_POST['company_id'] ?? 0);
    $slug = strtolower(trim((string)($_POST['slug'] ?? '')));
    $enabled = ($_POST['enabled'] ?? '') === '1' ? 1 : 0;
    // Optional: the client's own domain for this shop (empty = none).
    $custom_domain = eshop_normalize_domain($_POST['custom_domain'] ?? '');
    $own_host = eshop_normalize_domain(parse_url(app_base_url(), PHP_URL_HOST) ?: '');
    if(!hash_equals($_SESSION['eshop_csrf'], (string)($_POST['csrf'] ?? ''))){
        $error = 'Your session has changed. Refresh the page and try again.';
    }elseif(!eshop_valid_slug($slug)){
        $error = 'Use 3–64 lowercase letters, numbers or hyphens. Start and end with a letter or number.';
    }elseif(eshop_slug_is_reserved($slug)){
        $error = 'This shop URL is used by the system. Please choose another name.';
    }elseif($custom_domain === null){
        $error = 'Enter the custom domain like clientshop.com (without http:// or a path), or leave it empty.';
    }elseif($custom_domain !== '' && is_string($own_host) && $own_host !== '' && ($custom_domain === $own_host || substr($own_host, -strlen('.'.$custom_domain)) === '.'.$custom_domain)){
        $error = 'The custom domain cannot be the You2 Biz domain itself.';
    }else{
        $stmt = mysqli_prepare($conn, "SELECT id FROM users WHERE id=? AND role='admin'");
        mysqli_stmt_bind_param($stmt, 'i', $company_id);
        mysqli_stmt_execute($stmt);
        if(!mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))){
            $error = 'Company not found.';
        }else{
            try{
                // Update only this company; a slug collision must never update another shop.
                $existing = eshop_company_settings($conn, $company_id);
                $sql = $existing
                    ? 'UPDATE eshop_settings SET slug=?, enabled=?, custom_domain=? WHERE company_id=?'
                    : 'INSERT INTO eshop_settings (slug, enabled, custom_domain, company_id) VALUES (?, ?, ?, ?)';
                $save = mysqli_prepare($conn, $sql);
                $custom_domain_value = $custom_domain !== '' ? $custom_domain : null;
                mysqli_stmt_bind_param($save, 'sisi', $slug, $enabled, $custom_domain_value, $company_id);
                if(!mysqli_stmt_execute($save)) throw new RuntimeException('Save failed', mysqli_stmt_errno($save));
                // The first check of every request reads the client domains from a small file.
                eshop_custom_domain_cache_write($conn);
                $_SESSION['super_admin_flash_message'] = 'E-shop settings saved successfully.';
                $_SESSION['super_admin_flash_type'] = 'success';
                header('Location: index.php');
                exit;
            }catch(Throwable $exception){
                $error = (int)$exception->getCode() === 1062
                    ? (stripos($exception->getMessage(), 'custom_domain') !== false
                        ? 'This custom domain is already used by another shop.'
                        : 'This shop URL is already reserved by another company.')
                    : 'Unable to save E-shop settings. Please try again.';
            }
        }
    }
}

if($error !== ''){
    $_SESSION['super_admin_flash_message'] = $error;
    $_SESSION['super_admin_flash_type'] = 'danger';
}
header('Location: index.php');
exit;
