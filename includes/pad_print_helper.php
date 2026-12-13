<?php

/*
 * Pad Print (Admin → Pad Print), every company type: write a letter, notice or certificate
 * on the company's A4 pad and print it. The pad is the company header (as on General Print
 * invoices) by default, or the company's own pad image, fitted to the whole A4 page.
 * Top / bottom / side spaces keep the writing clear of the pad's printed parts on every page.
 */

require_once __DIR__ . '/printing_helper.php';

function pad_print_ensure_columns($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    $columns = [
        'pad_print_file' => "VARCHAR(255) NOT NULL DEFAULT ''",
        'pad_print_top' => 'INT NOT NULL DEFAULT 45',
        'pad_print_bottom' => 'INT NOT NULL DEFAULT 22',
        'pad_print_side' => 'INT NOT NULL DEFAULT 18',
        'pad_print_objects' => 'TEXT NULL',
    ];
    foreach ($columns as $column => $definition) {
        $result = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE '{$column}'");
        if ($result && mysqli_num_rows($result) === 0) {
            mysqli_query($conn, "ALTER TABLE users ADD COLUMN {$column} {$definition}");
        }
    }
}

// The company's pad settings: file ('' = company header), spaces in mm.
function pad_print_settings($conn, $company_id)
{
    pad_print_ensure_columns($conn);
    $company_id = (int)$company_id;
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT pad_print_file, pad_print_top, pad_print_bottom, pad_print_side FROM users WHERE id={$company_id} LIMIT 1")) ?: [];
    $file = basename((string)($row['pad_print_file'] ?? ''));
    if ($file !== '' && !is_file(printing_upload_dir_path() . '/' . $file)) $file = '';
    return [
        'file' => $file,
        'url' => $file !== '' ? printing_file_url($file) : '',
        'top' => pad_print_space($row['pad_print_top'] ?? 45, 45),
        'bottom' => pad_print_space($row['pad_print_bottom'] ?? 22, 22),
        'side' => pad_print_space($row['pad_print_side'] ?? 18, 18),
    ];
}

function pad_print_space($value, $default)
{
    $value = is_numeric($value) ? (int)$value : (int)$default;
    return max(0, min(150, $value));
}

function pad_print_save($conn, $company_id, $file, $top, $bottom, $side)
{
    pad_print_ensure_columns($conn);
    $company_id = (int)$company_id;
    $file = basename((string)$file);
    $top = pad_print_space($top, 45);
    $bottom = pad_print_space($bottom, 22);
    $side = pad_print_space($side, 18);
    $stmt = mysqli_prepare($conn, 'UPDATE users SET pad_print_file=?, pad_print_top=?, pad_print_bottom=?, pad_print_side=? WHERE id=?');
    mysqli_stmt_bind_param($stmt, 'siiii', $file, $top, $bottom, $side, $company_id);
    $ok = mysqli_stmt_execute($stmt);
    // The last 3 pad images stay to choose from again; older ones leave the folder.
    if ($ok) pad_print_prune_files($company_id, $file);
    return $ok;
}

// The company's uploaded pad images, newest first: [file, url].
function pad_print_recent_files($company_id)
{
    $files = glob(printing_upload_dir_path() . '/pad-print-' . (int)$company_id . '-*') ?: [];
    usort($files, fn($a, $b) => filemtime($b) <=> filemtime($a));
    return array_map(fn($path) => ['file' => basename($path), 'url' => printing_file_url(basename($path))], $files);
}

// Keeps the 3 newest pad images (and always the one in use); deletes the rest.
function pad_print_prune_files($company_id, $in_use)
{
    foreach (array_slice(pad_print_recent_files($company_id), 3) as $old) {
        if ($old['file'] !== basename((string)$in_use)) @unlink(printing_upload_dir_path() . '/' . $old['file']);
    }
}

/*
 * Pad objects: images (seal, signature, logo, stamp…) placed anywhere on the pad by mouse.
 * Each is [file, x, y, w] in mm from the page's top-left; the height follows the image.
 * They belong to the pad, so they print on every page.
 */
const PAD_PRINT_MAX_OBJECTS = 10;

function pad_print_objects($conn, $company_id)
{
    pad_print_ensure_columns($conn);
    $company_id = (int)$company_id;
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT pad_print_objects FROM users WHERE id={$company_id} LIMIT 1")) ?: [];
    $list = json_decode((string)($row['pad_print_objects'] ?? ''), true);
    return pad_print_clean_objects($company_id, is_array($list) ? $list : []);
}

// Keeps only the company's own object images that exist, with positions inside the page.
function pad_print_clean_objects($company_id, array $list)
{
    $clean = [];
    $prefix = 'pad-object-' . (int)$company_id . '-';
    foreach ($list as $item) {
        if (!is_array($item)) continue;
        $file = basename((string)($item['file'] ?? ''));
        if (strpos($file, $prefix) !== 0 || !is_file(printing_upload_dir_path() . '/' . $file)) continue;
        $num = fn($key, $min, $max, $default) => round(max($min, min($max, is_numeric($item[$key] ?? null) ? (float)$item[$key] : $default)), 1);
        $clean[] = [
            'file' => $file,
            'url' => printing_file_url($file),
            'x' => $num('x', -100, 210, 85),
            'y' => $num('y', -100, 297, 120),
            'w' => $num('w', 5, 210, 40),
        ];
        if (count($clean) >= PAD_PRINT_MAX_OBJECTS) break;
    }
    return $clean;
}

// Saves the objects; images taken off the pad leave the folder.
function pad_print_objects_save($conn, $company_id, array $list)
{
    pad_print_ensure_columns($conn);
    $company_id = (int)$company_id;
    $clean = pad_print_clean_objects($company_id, $list);
    $json = json_encode(array_map(fn($o) => ['file' => $o['file'], 'x' => $o['x'], 'y' => $o['y'], 'w' => $o['w']], $clean));
    $stmt = mysqli_prepare($conn, 'UPDATE users SET pad_print_objects=? WHERE id=?');
    mysqli_stmt_bind_param($stmt, 'si', $json, $company_id);
    mysqli_stmt_execute($stmt);
    $keep = array_column($clean, 'file');
    foreach (glob(printing_upload_dir_path() . '/pad-object-' . $company_id . '-*') ?: [] as $path) {
        if (!in_array(basename($path), $keep, true)) @unlink($path);
    }
    return $clean;
}

// The company header printed at the top of the default pad (as on General Print invoices),
// with a contact line at the foot of the page.
function pad_print_header_parts($conn, $company_id)
{
    $profile = printing_company_profile_data($conn);
    $clean = fn($v) => trim((string)$v) === 'None' ? '' : trim((string)$v);
    $name = $clean($profile['name'] ?? '');
    $address = $clean($profile['address'] ?? '');
    $phone = $clean($profile['phone'] ?? '');
    $email = $clean($profile['email'] ?? '');
    if (function_exists('printing_branch_contact') && ($branch = printing_branch_contact($conn))) {
        $address = $clean($branch['address']);
        $phone = $clean($branch['phone']);
    }
    if (function_exists('company_invoice_contact_visibility') && !company_invoice_contact_visibility($conn, (int)$company_id)['email']) $email = '';
    $website = function_exists('company_profile_website') ? trim((string)company_profile_website($conn, (int)$company_id)) : '';
    $logo = should_print_company_logo($conn) ? current_print_company_logo_url($conn) : '';
    if (function_exists('branch_brand_print_identity') && function_exists('printing_branch_id') && ($brand = branch_brand_print_identity($conn, (int)$company_id, printing_branch_id($conn)))) {
        $name = $brand['name'];
        if ($brand['logo_url'] !== '') $logo = $brand['logo_url'];
    }
    return ['name' => $name, 'address' => $address, 'phone' => $phone, 'email' => $email, 'website' => $website, 'logo' => $logo, 'vat' => print_vat_text($conn)];
}

/*
 * Saved pads: each written page is kept with a title so it can be opened, changed and printed
 * again (one company's list, newest first).
 */
function pad_print_ensure_documents_table($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS pad_print_documents (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        title VARCHAR(190) NOT NULL DEFAULT '',
        content MEDIUMTEXT NULL,
        created_by_name VARCHAR(190) NOT NULL DEFAULT '',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_pad_print_documents_user (user_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Moveable text boxes (T tool) of each saved pad.
    $result = mysqli_query($conn, "SHOW COLUMNS FROM pad_print_documents LIKE 'boxes'");
    if ($result && mysqli_num_rows($result) === 0) {
        mysqli_query($conn, 'ALTER TABLE pad_print_documents ADD COLUMN boxes MEDIUMTEXT NULL AFTER content');
    }
}

/*
 * Moveable text boxes: [x, y, w, html], x / y / w in mm from the first page's top-left
 * (a y past 297 lands on the next page). The text keeps only the toolbar's formatting.
 */
function pad_print_clean_boxes($list)
{
    if (is_string($list)) $list = json_decode($list, true);
    if (!is_array($list)) return [];
    $clean = [];
    foreach ($list as $item) {
        if (!is_array($item)) continue;
        $html = pad_print_clean_html((string)($item['html'] ?? ''));
        if (trim(strip_tags(str_replace('&nbsp;', ' ', $html))) === '') continue;
        $num = fn($key, $min, $max, $default) => round(max($min, min($max, is_numeric($item[$key] ?? null) ? (float)$item[$key] : $default)), 1);
        $clean[] = ['x' => $num('x', -20, 210, 60), 'y' => $num('y', -20, 3000, 60), 'w' => $num('w', 10, 210, 70), 'html' => $html];
        if (count($clean) >= 40) break;
    }
    return $clean;
}

function pad_print_documents($conn, $company_id)
{
    pad_print_ensure_documents_table($conn);
    $company_id = (int)$company_id;
    $result = mysqli_query($conn, "SELECT id, title, created_at, updated_at FROM pad_print_documents WHERE user_id={$company_id} ORDER BY COALESCE(updated_at, created_at) DESC, id DESC");
    return $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
}

function pad_print_document($conn, $company_id, $id)
{
    pad_print_ensure_documents_table($conn);
    $stmt = mysqli_prepare($conn, 'SELECT * FROM pad_print_documents WHERE id=? AND user_id=? LIMIT 1');
    $id = (int)$id;
    $company_id = (int)$company_id;
    mysqli_stmt_bind_param($stmt, 'ii', $id, $company_id);
    mysqli_stmt_execute($stmt);
    return mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: null;
}

// Saves (new when $id is 0); returns the id.
function pad_print_document_save($conn, $company_id, $id, $title, $content, $boxes = [])
{
    pad_print_ensure_documents_table($conn);
    $company_id = (int)$company_id;
    $id = (int)$id;
    $content = pad_print_clean_html($content);
    $boxes = json_encode(pad_print_clean_boxes($boxes), JSON_UNESCAPED_UNICODE);
    $title = mb_substr(trim((string)$title), 0, 190);
    if ($title === '') {
        $plain = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br>', '</p>', '</div>'], ' ', $content)), ENT_QUOTES, 'UTF-8')));
        if ($plain === '') {
            // Only text boxes written: the title comes from the first one.
            $first = pad_print_clean_boxes($boxes)[0]['html'] ?? '';
            $plain = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br>', '</p>', '</div>'], ' ', $first)), ENT_QUOTES, 'UTF-8')));
        }
        $title = $plain !== '' ? mb_substr($plain, 0, 60) : 'Pad ' . date('d-m-Y h:i A');
    }
    if ($id > 0 && pad_print_document($conn, $company_id, $id)) {
        $stmt = mysqli_prepare($conn, 'UPDATE pad_print_documents SET title=?, content=?, boxes=? WHERE id=? AND user_id=?');
        mysqli_stmt_bind_param($stmt, 'sssii', $title, $content, $boxes, $id, $company_id);
        mysqli_stmt_execute($stmt);
        return $id;
    }
    $by = (string)($_SESSION['login_name'] ?? ($_SESSION['user_name'] ?? ''));
    $stmt = mysqli_prepare($conn, 'INSERT INTO pad_print_documents (user_id, title, content, boxes, created_by_name) VALUES (?,?,?,?,?)');
    mysqli_stmt_bind_param($stmt, 'issss', $company_id, $title, $content, $boxes, $by);
    mysqli_stmt_execute($stmt);
    return (int)mysqli_insert_id($conn);
}

function pad_print_document_delete($conn, $company_id, $id)
{
    pad_print_ensure_documents_table($conn);
    $stmt = mysqli_prepare($conn, 'DELETE FROM pad_print_documents WHERE id=? AND user_id=?');
    $id = (int)$id;
    $company_id = (int)$company_id;
    mysqli_stmt_bind_param($stmt, 'ii', $id, $company_id);
    mysqli_stmt_execute($stmt);
    return mysqli_stmt_affected_rows($stmt) > 0;
}

// Only the formatting the pad's toolbar makes is kept (text, bold, lists, alignment, size);
// scripts, links, events and anything else are taken out before saving.
function pad_print_clean_html($html)
{
    $html = (string)$html;
    if (trim($html) === '') return '';
    $allowed = ['p', 'br', 'b', 'strong', 'i', 'em', 'u', 'ul', 'ol', 'li', 'div', 'span', 'font', 'h1', 'h2', 'h3', 'h4', 'blockquote'];
    $doc = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="pad-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $root = $doc->getElementById('pad-root');
    if (!$root) return htmlspecialchars(strip_tags($html), ENT_QUOTES, 'UTF-8');
    $clean = function ($node) use (&$clean, $allowed) {
        for ($child = $node->firstChild; $child; $child = $next) {
            $next = $child->nextSibling;
            if ($child instanceof DOMComment || $child instanceof DOMProcessingInstruction) { $node->removeChild($child); continue; }
            if (!($child instanceof DOMElement)) continue;
            $tag = strtolower($child->tagName);
            if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'link', 'meta'], true)) { $node->removeChild($child); continue; }
            $clean($child);
            if (!in_array($tag, $allowed, true)) {
                // Unknown tag: keep its text, drop the tag.
                while ($child->firstChild) $node->insertBefore($child->firstChild, $child);
                $node->removeChild($child);
                continue;
            }
            $keep = [];
            if ($child->hasAttribute('style') && preg_match('/text-align\s*:\s*(left|right|center|justify)/i', $child->getAttribute('style'), $m)) $keep['style'] = 'text-align:' . strtolower($m[1]);
            if ($tag === 'font' && preg_match('/^[1-7]$/', $child->getAttribute('size'))) $keep['size'] = $child->getAttribute('size');
            if ($child->hasAttribute('align') && preg_match('/^(left|right|center|justify)$/i', $child->getAttribute('align'))) $keep['align'] = strtolower($child->getAttribute('align'));
            while ($child->attributes->length) $child->removeAttribute($child->attributes->item(0)->name);
            foreach ($keep as $name => $value) $child->setAttribute($name, $value);
        }
    };
    $clean($root);
    $out = '';
    foreach ($root->childNodes as $child) $out .= $doc->saveHTML($child);
    return $out;
}
