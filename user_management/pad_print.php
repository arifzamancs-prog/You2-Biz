<?php

// Admin → Pad Print: write on the company's A4 pad (company header or the company's own pad image) and print.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/pad_print_helper.php';

require_admin_module_access();

$company_id = (int)$_SESSION['user_id'];
if (empty($_SESSION['pad_print_csrf'])) $_SESSION['pad_print_csrf'] = bin2hex(random_bytes(32));
$message = (string)($_SESSION['pad_print_flash'] ?? '');
$message_type = (string)($_SESSION['pad_print_flash_type'] ?? 'success');
// Pad Settings opens only after its own save (or its error), not after saving a pad.
$open_settings = !empty($_SESSION['pad_print_open_settings']);
unset($_SESSION['pad_print_flash'], $_SESSION['pad_print_flash_type'], $_SESSION['pad_print_open_settings']);

// Pad objects (from the page, without reloading it): upload one, or save their places and sizes.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['add_object', 'save_objects'], true)) {
    header('Content-Type: application/json');
    if (!hash_equals($_SESSION['pad_print_csrf'], (string)($_POST['csrf'] ?? ''))) {
        echo json_encode(['ok' => false, 'error' => 'Request could not be verified. Please reload the page.']);
        exit;
    }
    $objects = pad_print_objects($conn, $company_id);
    if ($_POST['action'] === 'add_object') {
        if (count($objects) >= PAD_PRINT_MAX_OBJECTS) {
            echo json_encode(['ok' => false, 'error' => 'At most ' . PAD_PRINT_MAX_OBJECTS . ' objects can be on the pad.']);
            exit;
        }
        [$ok, $file, $changed, $error] = printing_upload_file('object_file', '', 'pad-object');
        if (!$ok || !$changed) {
            echo json_encode(['ok' => false, 'error' => $ok ? 'Choose an image first.' : $error]);
            exit;
        }
        // A new object starts near the middle of the page, a little apart from the last one.
        $step = count($objects) * 6;
        $objects[] = ['file' => $file, 'x' => 85 + $step, 'y' => 120 + $step, 'w' => 40];
    } else {
        $posted = json_decode((string)($_POST['objects'] ?? '[]'), true);
        $objects = is_array($posted) ? $posted : $objects;
    }
    echo json_encode(['ok' => true, 'objects' => pad_print_objects_save($conn, $company_id, $objects)]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['pad_print_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $_SESSION['pad_print_flash'] = 'Request could not be verified. Please try again.';
        $_SESSION['pad_print_flash_type'] = 'danger';
    } elseif (($_POST['action'] ?? '') === 'save_doc') {
        // Save the written pad (new or the one that is open) and keep it open.
        $saved_id = pad_print_document_save($conn, $company_id, (int)($_POST['doc_id'] ?? 0), $_POST['title'] ?? '', $_POST['content'] ?? '', (string)($_POST['boxes'] ?? '[]'));
        $_SESSION['pad_print_flash'] = 'Saved.';
        header('Location: pad_print.php?doc=' . $saved_id);
        exit;
    } elseif (($_POST['action'] ?? '') === 'delete_doc') {
        $_SESSION['pad_print_flash'] = pad_print_document_delete($conn, $company_id, (int)($_POST['doc_id'] ?? 0)) ? 'Deleted.' : 'Not found.';
    } else {
        $current = pad_print_settings($conn, $company_id);
        [$ok, $file, $changed, $error] = printing_upload_file('pad_file', $current['file'], 'pad-print');
        if (!$ok) {
            $_SESSION['pad_print_flash'] = $error;
            $_SESSION['pad_print_open_settings'] = 1;
            $_SESSION['pad_print_flash_type'] = 'danger';
        } else {
            // No new image: the pad chosen from the company header or the last 3 uploaded images.
            if (!$changed && isset($_POST['pad_choice'])) {
                $choice = basename((string)$_POST['pad_choice']);
                $file = $choice === '' || in_array($choice, array_column(pad_print_recent_files($company_id), 'file'), true) ? $choice : $current['file'];
            }
            pad_print_save($conn, $company_id, $file, $_POST['pad_top'] ?? 45, $_POST['pad_bottom'] ?? 22, $_POST['pad_side'] ?? 18);
            $_SESSION['pad_print_flash'] = 'Pad settings saved.';
        }
        // Keep the open written pad open after saving settings.
        if ((int)($_POST['doc_id'] ?? 0) > 0) {
            header('Location: pad_print.php?doc=' . (int)$_POST['doc_id']);
            exit;
        }
    }
    header('Location: pad_print.php');
    exit;
}

$pad = pad_print_settings($conn, $company_id);
$recent_pads = array_slice(pad_print_recent_files($company_id), 0, 3);
$pad_objects = pad_print_objects($conn, $company_id);
// Saved pads (right side) and the one that is open.
$documents = pad_print_documents($conn, $company_id);
$open_doc = isset($_GET['doc']) ? pad_print_document($conn, $company_id, (int)$_GET['doc']) : null;
$head = pad_print_header_parts($conn, $company_id);
$esc = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

// The default pad: the company header at the top, a contact line at the foot (each page).
$contact = array_filter([$head['phone'] !== '' ? 'Phone: ' . $head['phone'] : '', $head['email'] !== '' ? 'Email: ' . $head['email'] : '', $head['website']]);
$default_pad_html = '<div class="pad-head">'
    . ($head['logo'] !== '' ? '<img class="pad-logo" src="' . $esc($head['logo']) . '" alt="">' : '')
    . '<div class="pad-company"><div class="pad-name">' . $esc($head['name']) . '</div>'
    . ($head['address'] !== '' ? '<div class="pad-line">' . nl2br($esc($head['address'])) . '</div>' : '')
    . ($contact ? '<div class="pad-line">' . $esc(implode('  |  ', $contact)) . '</div>' : '')
    . ($head['vat'] !== '' ? '<div class="pad-line">' . $esc($head['vat']) . '</div>' : '')
    . '</div></div>'
    . '<div class="pad-foot">' . $esc(trim($head['name'] . ($head['address'] !== '' ? ' — ' . preg_replace('/\s+/', ' ', $head['address']) : ''))) . '</div>';
$pad_background_html = $pad['url'] !== ''
    ? '<img class="pad-image" src="' . $esc($pad['url']) . '" alt="">'
    : $default_pad_html;

// Shared by the screen sheet and the print window.
$pad_css = '.pad-bg{position:absolute;inset:0;pointer-events:none}'
    . '.pad-image{width:100%;height:100%;object-fit:fill;display:block}'
    . '.pad-head{position:absolute;left:14mm;right:14mm;top:10mm;display:flex;align-items:center;gap:12px;padding-bottom:6mm;border-bottom:2px solid #111827}'
    . '.pad-logo{max-height:22mm;max-width:40mm;object-fit:contain}'
    . '.pad-company{flex:1;min-width:0}.pad-name{font-size:22px;font-weight:bold;color:#111827;letter-spacing:.3px}'
    . '.pad-line{font-size:12px;color:#4b5563;line-height:1.45}'
    . '.pad-foot{position:absolute;left:14mm;right:14mm;bottom:9mm;padding-top:3mm;border-top:1px solid #9ca3af;text-align:center;font-size:11px;color:#6b7280}'
    . '.pad-objs{position:absolute;left:0;top:0;width:210mm;height:297mm;overflow:hidden;pointer-events:none}'
    . '.pad-obj{position:absolute}.pad-obj img{width:100%;height:auto;display:block}'
    . '.pad-text{font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.6;color:#111827;word-wrap:break-word}'
    . '.pad-text p{margin:0 0 8px}.pad-text ul,.pad-text ol{margin:0 0 8px 22px;padding:0}'
    . '.pad-box{position:absolute;z-index:4;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.6;color:#111827;word-wrap:break-word}'
    . '.pad-box-text{min-height:1.6em;padding:1px 3px}.pad-box-text p{margin:0}.pad-box-text ul,.pad-box-text ol{margin:0 0 0 22px;padding:0}';

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>

<style>
<?= $pad_css; ?>
.pad-set{display:flex;flex-wrap:wrap;align-items:stretch;gap:10px;padding:10px;background:linear-gradient(180deg,#f8fafc,#eef2f7);border:1px solid #e2e8f0;border-radius:10px}
.d-contents{display:contents}
.pad-group{display:flex;flex-wrap:wrap;align-items:center;gap:10px;padding:7px 12px;background:#fff;border:1px solid #e5e7eb;border-radius:8px;box-shadow:0 1px 2px rgba(15,23,42,.05)}
.pad-group-head{display:flex;align-items:center;gap:7px;font-weight:600;font-size:13px;color:#1f2937;white-space:nowrap}
.pad-group-icon{width:28px;height:28px;border-radius:7px;display:inline-flex;align-items:center;justify-content:center;font-size:13px}
.pad-ico-blue{background:#dbeafe;color:#1d4ed8}
.pad-ico-amber{background:#fef3c7;color:#b45309}
.pad-ico-purple{background:#ede9fe;color:#6d28d9}
.pad-obj-count{background:#ede9fe;color:#6d28d9;font-size:11px}
.pad-upload{position:relative;overflow:hidden;cursor:pointer;white-space:nowrap;font-weight:400}
.pad-upload input{position:absolute;inset:0;opacity:0;cursor:pointer;font-size:0}
.pad-num{display:flex;flex-direction:column;align-items:center;gap:1px;margin:0;font-size:10px;font-weight:600;color:#6b7280;text-transform:uppercase;letter-spacing:.4px}
.pad-num input{width:54px;height:26px;padding:1px 4px;text-align:center;font-size:13px}
.pad-set-save{align-self:center;margin-left:auto;padding:.35rem .9rem}
.pad-choices{display:flex;flex-wrap:wrap;gap:6px}
.pad-choice{display:flex;margin:0;cursor:pointer;font-weight:400}
.pad-choice input{display:none}
.pad-thumb{width:30px;height:42px;border:2px solid #d1d5db;border-radius:4px;background:#fff;display:flex;align-items:center;justify-content:center;overflow:hidden;transition:border-color .15s,transform .15s}
.pad-choice:hover .pad-thumb{border-color:#93c5fd;transform:translateY(-1px)}
.pad-thumb img{width:100%;height:100%;object-fit:fill}
.pad-thumb-header{font-size:13px;color:#6b7280}
.pad-choice.chosen .pad-thumb{border-color:#2563eb;box-shadow:0 0 0 2px rgba(37,99,235,.25)}
.btn.pad-settings-open{background:#2563eb;border-color:#2563eb;color:#fff}
.pad-toolbar{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-bottom:10px}
.pad-toolbar .btn{min-width:34px}
.pad-toolbar select{width:auto}
.pad-stage{background:#e5e7eb;padding:16px;border-radius:6px;overflow:auto}
.pad-sheet{position:relative;width:210mm;min-height:297mm;margin:0 auto;background:#fff;box-shadow:0 2px 14px rgba(0,0,0,.15)}
.pad-sheet .pad-bg{height:297mm;bottom:auto}
.pad-sheet .pad-text{position:relative;z-index:2;min-height:297mm;outline:none;box-sizing:border-box}
.pad-sheet .pad-objs{z-index:1}
.pad-sheet.arranging .pad-objs{z-index:3}
.pad-sheet.arranging .pad-text{opacity:.55}
.pad-obj-tool{display:none}
.pad-sheet.arranging .pad-obj{pointer-events:auto;cursor:move;outline:1px dashed #2563eb;touch-action:none}
.pad-sheet.arranging .pad-obj:hover,.pad-sheet.arranging .pad-obj.moving{outline:2px solid #2563eb}
.pad-sheet.arranging .pad-obj-tool{display:flex;position:absolute;align-items:center;justify-content:center;color:#fff;background:#2563eb;border-radius:50%;width:18px;height:18px;font-size:11px}
.pad-obj-remove{top:-9px;right:-9px;background:#dc2626 !important;cursor:pointer}
.pad-obj-resize{right:-9px;bottom:-9px;cursor:nwse-resize}
.pad-boxes{position:absolute;left:0;top:0;width:0;height:0;z-index:4}
.pad-sheet .pad-box-text{outline:none;cursor:text}
.pad-sheet .pad-box{outline:1px dashed transparent}
.pad-sheet .pad-box:hover,.pad-sheet .pad-box:focus-within,.pad-sheet .pad-box.moving{outline-color:#7c3aed}
.pad-box-tool{display:none;position:absolute;align-items:center;justify-content:center;color:#fff;background:#7c3aed;border-radius:50%;width:18px;height:18px;font-size:10px;user-select:none;touch-action:none}
.pad-box:hover .pad-box-tool,.pad-box:focus-within .pad-box-tool,.pad-box.moving .pad-box-tool{display:flex}
.pad-box-move{left:-9px;top:-9px;cursor:move}
.pad-box-remove{right:-9px;top:-9px;background:#dc2626;cursor:pointer}
.pad-box-resize{right:-9px;bottom:-9px;cursor:ew-resize}
.pad-arrange-bar{display:none;position:fixed;left:50%;bottom:18px;transform:translateX(-50%);z-index:1050;padding:8px 12px;border-radius:8px;background:#1e40af;color:#fff;align-items:center;gap:14px;box-shadow:0 6px 20px rgba(0,0,0,.25)}
.pad-arrange-bar.show{display:flex}
.pad-sheet .pad-text:empty:before{content:attr(data-placeholder);color:#9ca3af}
</style>

<div class="card">
    <div class="card-header d-flex align-items-center flex-wrap" style="gap:8px">
        <h3 class="card-title mb-0 mr-auto"><i class="fas fa-file-alt mr-2"></i>Pad Print</h3>
        <button type="button" class="btn btn-outline-secondary btn-sm<?= $open_settings ? ' pad-settings-open' : ''; ?>" id="pad-settings-btn" data-toggle="collapse" data-target="#pad-settings"><i class="fas fa-cog mr-1"></i>Pad Settings</button>
    </div>
    <div class="card-body">
        <?php if ($message !== '') { ?><div class="alert alert-<?= $esc($message_type); ?> py-2"><?= $esc($message); ?></div><?php } ?>

        <div id="pad-settings" class="collapse<?= $open_settings ? ' show' : ''; ?> mb-3">
            <div class="pad-set">
            <form method="post" enctype="multipart/form-data" id="pad-settings-form" class="d-contents">
                <input type="hidden" name="csrf" value="<?= $esc($_SESSION['pad_print_csrf']); ?>">
                <input type="hidden" name="action" value="settings">
                <input type="hidden" name="doc_id" value="<?= (int)($open_doc['id'] ?? 0); ?>">
                <?php // Choose the pad: the company header or one of the last 3 uploaded images, or upload a new one. ?>
                <div class="pad-group">
                    <div class="pad-group-head"><span class="pad-group-icon pad-ico-blue"><i class="fas fa-file-image"></i></span>Pad</div>
                    <div class="pad-choices">
                        <label class="pad-choice<?= $pad['file'] === '' ? ' chosen' : ''; ?>" title="Company header">
                            <input type="radio" name="pad_choice" value="" <?= $pad['file'] === '' ? 'checked' : ''; ?>>
                            <span class="pad-thumb pad-thumb-header"><i class="fas fa-heading"></i></span>
                        </label>
                        <?php foreach ($recent_pads as $recent_pad) { ?>
                        <label class="pad-choice<?= $pad['file'] === $recent_pad['file'] ? ' chosen' : ''; ?>" title="<?= $pad['file'] === $recent_pad['file'] ? 'In use' : 'Uploaded pad'; ?>">
                            <input type="radio" name="pad_choice" value="<?= $esc($recent_pad['file']); ?>" data-url="<?= $esc($recent_pad['url']); ?>" <?= $pad['file'] === $recent_pad['file'] ? 'checked' : ''; ?>>
                            <span class="pad-thumb"><img src="<?= $esc($recent_pad['url']); ?>" alt=""></span>
                        </label>
                        <?php } ?>
                        <span class="pad-choice chosen d-none" id="pad-new-choice" title="New pad (press Save Settings)"><span class="pad-thumb"><img alt=""></span></span>
                    </div>
                    <label class="btn btn-light btn-sm border pad-upload mb-0" title="Upload a pad image (A4)"><i class="fas fa-upload mr-1"></i>Upload<input type="file" name="pad_file" id="pad-file" accept=".png,.jpg,.jpeg,.webp"></label>
                </div>
                <div class="pad-group">
                    <div class="pad-group-head"><span class="pad-group-icon pad-ico-amber"><i class="fas fa-ruler-combined"></i></span>Writing space <small class="text-muted font-weight-normal">mm</small></div>
                    <label class="pad-num">Top<input type="number" min="0" max="150" name="pad_top" class="form-control form-control-sm" value="<?= (int)$pad['top']; ?>"></label>
                    <label class="pad-num">Bottom<input type="number" min="0" max="150" name="pad_bottom" class="form-control form-control-sm" value="<?= (int)$pad['bottom']; ?>"></label>
                    <label class="pad-num">Sides<input type="number" min="0" max="150" name="pad_side" class="form-control form-control-sm" value="<?= (int)$pad['side']; ?>"></label>
                </div>
            </form>
            <?php // Objects (seal, signature, logo…): an uploaded image goes on the pad at once, then drag / resize it there. ?>
            <div class="pad-group">
                <div class="pad-group-head"><span class="pad-group-icon pad-ico-purple"><i class="fas fa-stamp"></i></span>Objects <span class="badge badge-pill pad-obj-count" id="pad-object-count">0</span></div>
                <label class="btn btn-light btn-sm border pad-upload mb-0" title="Seal, signature, logo…"><i class="fas fa-upload mr-1"></i>Upload<input type="file" id="pad-object-file" accept=".png,.jpg,.jpeg,.webp"></label>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="pad-object-arrange"><i class="fas fa-arrows-alt mr-1"></i>Move Objects</button>
                <small id="pad-object-status" class="text-muted"></small>
            </div>
            <button type="submit" form="pad-settings-form" class="btn btn-primary btn-sm pad-set-save"><i class="fas fa-save mr-1"></i>Save Settings</button>
            </div>
        </div>

        <div class="row">
        <div class="col-xl-9">
        <?php // Saved with a name asked for in a small window (Save); New opens a blank pad. ?>
        <form method="post" id="pad-save-form" class="d-none">
            <input type="hidden" name="csrf" value="<?= $esc($_SESSION['pad_print_csrf']); ?>">
            <input type="hidden" name="action" value="save_doc">
            <input type="hidden" name="doc_id" value="<?= (int)($open_doc['id'] ?? 0); ?>">
            <input type="hidden" name="content" id="pad-content">
            <input type="hidden" name="boxes" id="pad-boxes-input">
            <input type="hidden" name="title" id="pad-title" value="<?= $esc($open_doc['title'] ?? ''); ?>">
        </form>
        <div class="pad-toolbar" id="pad-toolbar">
            <button type="button" class="btn btn-light border" data-cmd="bold" title="Bold"><i class="fas fa-bold"></i></button>
            <button type="button" class="btn btn-light border" data-cmd="italic" title="Italic"><i class="fas fa-italic"></i></button>
            <button type="button" class="btn btn-light border" data-cmd="underline" title="Underline"><i class="fas fa-underline"></i></button>
            <button type="button" class="btn btn-light border font-weight-bold" id="pad-add-box" title="Moveable text" style="font-family:Georgia,serif">T</button>
            <span class="mx-1"></span>
            <button type="button" class="btn btn-light border" data-cmd="justifyLeft" title="Left"><i class="fas fa-align-left"></i></button>
            <button type="button" class="btn btn-light border" data-cmd="justifyCenter" title="Center"><i class="fas fa-align-center"></i></button>
            <button type="button" class="btn btn-light border" data-cmd="justifyRight" title="Right"><i class="fas fa-align-right"></i></button>
            <button type="button" class="btn btn-light border" data-cmd="justifyFull" title="Justify"><i class="fas fa-align-justify"></i></button>
            <span class="mx-1"></span>
            <button type="button" class="btn btn-light border" data-cmd="insertUnorderedList" title="Bullet list"><i class="fas fa-list-ul"></i></button>
            <button type="button" class="btn btn-light border" data-cmd="insertOrderedList" title="Numbered list"><i class="fas fa-list-ol"></i></button>
            <select class="form-control form-control-sm" id="pad-size" title="Text size">
                <option value="2">Small</option>
                <option value="3" selected>Normal</option>
                <option value="4">Large</option>
                <option value="5">Larger</option>
                <option value="6">Heading</option>
            </select>
            <button type="button" class="btn btn-light border text-danger" id="pad-clear" title="Clear the page"><i class="fas fa-eraser mr-1"></i>Clear</button>
            <span class="mx-1"></span>
            <a href="pad_print.php" class="btn btn-outline-secondary" id="pad-new" title="Open a new blank pad"><i class="fas fa-plus mr-1"></i>New</a>
            <button type="button" class="btn btn-primary" id="pad-save" title="Save this pad"><i class="fas fa-save mr-1"></i>Save</button>
            <button type="button" class="btn btn-success" id="pad-print" title="Print"><i class="fas fa-print mr-1"></i>Print</button>
        </div>

        <div class="modal fade" id="pad-name-modal" tabindex="-1" role="dialog" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-sm" role="document">
                <form class="modal-content" id="pad-name-form">
                    <div class="modal-header py-2"><h5 class="modal-title"><i class="fas fa-save mr-1 text-primary"></i>Save Pad</h5><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>
                    <div class="modal-body">
                        <label class="mb-1" for="pad-name">Name</label>
                        <input type="text" id="pad-name" class="form-control" maxlength="190" placeholder="e.g. Offer letter - ABC Traders" autocomplete="off">
                    </div>
                    <div class="modal-footer py-2">
                        <button type="button" class="btn btn-light border" data-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Save</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="pad-stage">
            <div class="pad-arrange-bar" id="pad-arrange-bar">
                <span><i class="fas fa-arrows-alt mr-1"></i>Moving objects</span>
                <button type="button" class="btn btn-success btn-sm" id="pad-arrange-done"><i class="fas fa-lock mr-1"></i>Fix Objects</button>
            </div>
            <div class="pad-sheet" id="pad-sheet">
                <div class="pad-bg"><?= $pad_background_html; ?></div>
                <div class="pad-objs" id="pad-objs"></div>
                <div class="pad-boxes" id="pad-boxes"></div>
                <div class="pad-text" id="pad-text" contenteditable="true" spellcheck="true"
                     data-placeholder="Write here…"
                     style="padding:<?= (int)$pad['top']; ?>mm <?= (int)$pad['side']; ?>mm <?= (int)$pad['bottom']; ?>mm"><?= $open_doc ? pad_print_clean_html($open_doc['content'] ?? '') : ''; ?></div>
            </div>
        </div>
        </div>

        <?php // Saved pads: click one to open it. ?>
        <div class="col-xl-3 mt-3 mt-xl-0">
            <div class="border rounded">
                <div class="px-3 py-2 border-bottom bg-light d-flex align-items-center"><strong class="mr-auto"><i class="far fa-folder-open mr-1"></i>Saved Pads</strong><span class="badge badge-secondary"><?= count($documents); ?></span></div>
                <div class="p-2 border-bottom"><input type="search" id="pad-search" class="form-control form-control-sm" placeholder="Search saved pads"></div>
                <div class="list-group list-group-flush" id="pad-list" style="max-height:70vh;overflow:auto">
                    <?php if (!$documents) { ?><div class="text-muted small p-3">Nothing saved yet. Write and press Save.</div><?php } ?>
                    <?php foreach ($documents as $document) { $active = $open_doc && (int)$open_doc['id'] === (int)$document['id']; ?>
                    <div class="list-group-item list-group-item-action d-flex align-items-start py-2<?= $active ? ' active' : ''; ?>" data-title="<?= $esc(mb_strtolower($document['title'])); ?>">
                        <a href="pad_print.php?doc=<?= (int)$document['id']; ?>" class="flex-grow-1 text-reset text-decoration-none" style="min-width:0">
                            <div class="text-truncate font-weight-bold"><?= $esc($document['title']); ?></div>
                            <small class="<?= $active ? '' : 'text-muted'; ?>"><?= $esc(date('d-m-Y h:i A', strtotime((string)($document['updated_at'] ?: $document['created_at'])))); ?></small>
                        </a>
                        <form method="post" class="ml-2" onsubmit="return confirm('Delete this saved pad?');">
                            <input type="hidden" name="csrf" value="<?= $esc($_SESSION['pad_print_csrf']); ?>">
                            <input type="hidden" name="action" value="delete_doc">
                            <input type="hidden" name="doc_id" value="<?= (int)$document['id']; ?>">
                            <button type="submit" class="btn btn-link btn-sm p-0 <?= $active ? 'text-white' : 'text-danger'; ?>" title="Delete"><i class="fas fa-trash-alt"></i></button>
                        </form>
                    </div>
                    <?php } ?>
                </div>
            </div>
        </div>
        </div>
    </div>
</div>

<?php ob_start(); ?>
<script>
(function () {
    var text = document.getElementById('pad-text');
    // Unsaved changes: asked before leaving the page (Save clears the warning).
    var dirty = false;
    var save = function () { dirty = true; };
    text.addEventListener('input', save);
    window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
    // Save: asks for the name (the open pad's name is filled in), then saves.
    var saveForm = document.getElementById('pad-save-form'), nameInput = document.getElementById('pad-name');
    document.getElementById('pad-save').addEventListener('click', function () {
        nameInput.value = document.getElementById('pad-title').value;
        if (window.jQuery && jQuery.fn.modal) {
            jQuery('#pad-name-modal').modal('show');
        } else {
            var name = prompt('Name', nameInput.value);
            if (name === null) return;
            nameInput.value = name;
            document.getElementById('pad-name-form').dispatchEvent(new Event('submit', { cancelable: true }));
        }
    });
    if (window.jQuery) jQuery('#pad-name-modal').on('shown.bs.modal', function () { nameInput.focus(); nameInput.select(); });
    document.getElementById('pad-name-form').addEventListener('submit', function (e) {
        e.preventDefault();
        document.getElementById('pad-title').value = nameInput.value.trim();
        document.getElementById('pad-content').value = text.innerHTML;
        document.getElementById('pad-boxes-input').value = JSON.stringify(boxesData());
        dirty = false;
        saveForm.submit();
    });

    // The toolbar works on the text being written: the page or a moveable text box.
    var active = text;
    document.getElementById('pad-sheet').addEventListener('focusin', function (e) {
        if (e.target === text || e.target.classList.contains('pad-box-text')) active = e.target;
    });
    var editing = function () {
        if (!document.body.contains(active)) active = text;
        if (document.activeElement !== active) active.focus();
        return active;
    };

    // T tool: moveable text boxes. Drag by the top-left handle, widen from the right corner,
    // × removes. Each box is saved with the pad.
    var boxLayer = document.getElementById('pad-boxes'), sheetEl = document.getElementById('pad-sheet');
    var mmPx = function () { return sheetEl.getBoundingClientRect().width / 210; };
    var addBox = function (b, focus) {
        var box = document.createElement('div');
        box.className = 'pad-box';
        box.style.left = b.x + 'mm';
        box.style.top = b.y + 'mm';
        box.style.width = b.w + 'mm';
        box.dataset.x = b.x; box.dataset.y = b.y; box.dataset.w = b.w;
        box.innerHTML = '<div class="pad-box-text" contenteditable="true" spellcheck="true"></div>'
            + '<span class="pad-box-tool pad-box-move" title="Move"><i class="fas fa-arrows-alt"></i></span>'
            + '<span class="pad-box-tool pad-box-remove" title="Remove">&times;</span>'
            + '<span class="pad-box-tool pad-box-resize" title="Width"><i class="fas fa-arrows-alt-h"></i></span>';
        var inner = box.firstChild;
        inner.innerHTML = b.html;
        inner.addEventListener('input', save);
        boxLayer.appendChild(box);
        if (focus) {
            inner.focus();
            var range = document.createRange();
            range.selectNodeContents(inner);
            var sel = window.getSelection();
            sel.removeAllRanges();
            sel.addRange(range);
        }
        return box;
    };
    var boxesData = function () {
        return Array.prototype.map.call(boxLayer.querySelectorAll('.pad-box'), function (box) {
            return { x: +box.dataset.x, y: +box.dataset.y, w: +box.dataset.w, html: box.querySelector('.pad-box-text').innerHTML };
        }).filter(function (b) { return b.html.replace(/<[^>]*>|&nbsp;|\s/g, '') !== ''; });
    };
    var boxesHtml = function () {
        return boxesData().map(function (b) {
            return '<div class="pad-box" style="left:' + b.x + 'mm;top:' + b.y + 'mm;width:' + b.w + 'mm"><div class="pad-box-text">' + b.html + '</div></div>';
        }).join('');
    };
    (<?= json_encode(pad_print_clean_boxes($open_doc['boxes'] ?? '[]'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>).forEach(function (b) { addBox(b, false); });
    var addBoxBtn = document.getElementById('pad-add-box');
    addBoxBtn.addEventListener('mousedown', function (e) { e.preventDefault(); });
    addBoxBtn.addEventListener('click', function () {
        // A new box appears in the part of the page that is on screen.
        var rect = sheetEl.getBoundingClientRect(), mm = mmPx();
        var y = Math.max(10, Math.min(rect.height / mm - 20, (Math.max(0, -rect.top) + 140) / mm));
        var count = boxLayer.querySelectorAll('.pad-box').length % 6;
        addBox({ x: 60 + count * 5, y: Math.round(y + count * 5), w: 70, html: 'Text' }, true);
        save();
    });
    var boxDrag = null;
    boxLayer.addEventListener('pointerdown', function (e) {
        var tool = e.target.closest('.pad-box-tool');
        if (!tool) return;
        var box = tool.closest('.pad-box');
        e.preventDefault();
        if (tool.classList.contains('pad-box-remove')) {
            if (box.querySelector('.pad-box-text').textContent.trim() !== '' && !confirm('Remove this text?')) return;
            box.remove();
            active = text;
            save();
            return;
        }
        boxDrag = { box: box, resize: tool.classList.contains('pad-box-resize'), sx: e.clientX, sy: e.clientY, x: +box.dataset.x, y: +box.dataset.y, w: +box.dataset.w, mm: mmPx() };
        box.classList.add('moving');
        tool.setPointerCapture(e.pointerId);
    });
    boxLayer.addEventListener('pointermove', function (e) {
        if (!boxDrag) return;
        var b = boxDrag, dx = (e.clientX - b.sx) / b.mm, dy = (e.clientY - b.sy) / b.mm, r = function (v) { return Math.round(v * 10) / 10; };
        if (b.resize) {
            var w = r(Math.max(10, Math.min(210, b.w + dx)));
            b.box.dataset.w = w;
            b.box.style.width = w + 'mm';
        } else {
            var x = r(Math.max(-5, Math.min(200, b.x + dx))), y = r(Math.max(-5, Math.min(sheetEl.getBoundingClientRect().height / b.mm - 5, b.y + dy)));
            b.box.dataset.x = x; b.box.dataset.y = y;
            b.box.style.left = x + 'mm';
            b.box.style.top = y + 'mm';
        }
    });
    var endBoxDrag = function () {
        if (!boxDrag) return;
        boxDrag.box.classList.remove('moving');
        boxDrag = null;
        save();
    };
    boxLayer.addEventListener('pointerup', endBoxDrag);
    boxLayer.addEventListener('pointercancel', endBoxDrag);
    document.getElementById('pad-search').addEventListener('input', function () {
        var q = this.value.trim().toLowerCase();
        document.querySelectorAll('#pad-list [data-title]').forEach(function (item) { item.style.display = !q || item.getAttribute('data-title').indexOf(q) !== -1 ? '' : 'none'; });
    });
    document.querySelectorAll('#pad-list form').forEach(function (form) { form.addEventListener('submit', function () { dirty = false; }); });

    // Toolbar: keep the selection in the page while a button is pressed.
    document.querySelectorAll('#pad-toolbar [data-cmd]').forEach(function (button) {
        button.addEventListener('mousedown', function (e) { e.preventDefault(); });
        button.addEventListener('click', function () { editing(); document.execCommand(button.getAttribute('data-cmd'), false, null); save(); });
    });
    document.getElementById('pad-size').addEventListener('change', function () { editing(); document.execCommand('fontSize', false, this.value); save(); });
    // Pad choice: the picked one is outlined and shown on the page at once (Save Settings keeps it).
    // A new pad image chosen with Upload is shown the same way before it is saved.
    var defaultPad = <?= json_encode($default_pad_html, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var padFile = document.getElementById('pad-file'), newChoice = document.getElementById('pad-new-choice');
    var showPad = function (url) {
        var bg = document.querySelector('#pad-sheet .pad-bg');
        if (!url) { bg.innerHTML = defaultPad; return; }
        bg.innerHTML = '';
        var img = document.createElement('img');
        img.className = 'pad-image';
        img.alt = '';
        img.src = url;
        bg.appendChild(img);
    };
    var markChoices = function () {
        document.querySelectorAll('.pad-choice input').forEach(function (input) { input.closest('.pad-choice').classList.toggle('chosen', input.checked); });
    };
    document.querySelectorAll('.pad-choice input').forEach(function (radio) {
        radio.addEventListener('change', function () {
            padFile.value = '';
            newChoice.classList.add('d-none');
            markChoices();
            showPad(radio.getAttribute('data-url'));
        });
    });
    padFile.addEventListener('change', function () {
        if (!padFile.files.length) return;
        var url = URL.createObjectURL(padFile.files[0]);
        document.querySelectorAll('.pad-choice input').forEach(function (input) { input.checked = false; });
        markChoices();
        newChoice.querySelector('img').src = url;
        newChoice.classList.remove('d-none');
        showPad(url);
    });
    if (window.jQuery) jQuery('#pad-settings').on('show.bs.collapse hide.bs.collapse', function (e) {
        document.getElementById('pad-settings-btn').classList.toggle('pad-settings-open', e.type === 'show');
    });
    // Pad objects: shown on the sheet; with "Move Objects" on they are dragged into place, resized
    // from the corner and removed with ×. Every change is saved at once; "Fix Objects" locks them.
    var sheet = document.getElementById('pad-sheet'), layer = document.getElementById('pad-objs');
    var objects = <?= json_encode($pad_objects, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var csrf = <?= json_encode($_SESSION['pad_print_csrf']); ?>;
    var status = document.getElementById('pad-object-status'), arrangeBtn = document.getElementById('pad-object-arrange');
    var say = function (msg, bad) { status.textContent = msg; status.className = bad ? 'text-danger' : 'text-muted'; };
    var objectsHtml = function (withTools) {
        return objects.map(function (o, i) {
            var img = document.createElement('img');
            img.src = o.url;
            return '<div class="pad-obj" data-i="' + i + '" style="left:' + o.x + 'mm;top:' + o.y + 'mm;width:' + o.w + 'mm">'
                + '<img src="' + img.src.replace(/"/g, '&quot;') + '" alt="" draggable="false">'
                + (withTools ? '<span class="pad-obj-tool pad-obj-remove" title="Remove">&times;</span><span class="pad-obj-tool pad-obj-resize" title="Resize"><i class="fas fa-expand-alt"></i></span>' : '')
                + '</div>';
        }).join('');
    };
    var renderObjects = function () {
        layer.innerHTML = objectsHtml(true);
        document.getElementById('pad-object-count').textContent = objects.length;
    };
    var post = function (data) {
        data.append('csrf', csrf);
        return fetch('pad_print.php', { method: 'POST', body: data, credentials: 'same-origin' }).then(function (r) { return r.json(); });
    };
    var saveObjects = function () {
        var data = new FormData();
        data.append('action', 'save_objects');
        data.append('objects', JSON.stringify(objects.map(function (o) { return { file: o.file, x: o.x, y: o.y, w: o.w }; })));
        say('Saving…');
        post(data).then(function (res) {
            if (!res.ok) { say(res.error || 'Could not save.', true); return; }
            say('Saved.');
        }).catch(function () { say('Could not save. Check the connection.', true); });
    };
    var setArranging = function (on) {
        sheet.classList.toggle('arranging', on);
        arrangeBtn.innerHTML = on ? '<i class="fas fa-lock mr-1"></i>Fix Objects' : '<i class="fas fa-arrows-alt mr-1"></i>Move Objects';
        arrangeBtn.className = 'btn btn-sm ' + (on ? 'btn-success' : 'btn-outline-secondary');
        document.getElementById('pad-arrange-bar').classList.toggle('show', on);
        if (on) sheet.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };
    arrangeBtn.addEventListener('click', function () { setArranging(!sheet.classList.contains('arranging')); });
    document.getElementById('pad-arrange-done').addEventListener('click', function () { setArranging(false); say('Objects fixed.'); });
    if (window.jQuery) jQuery('#pad-settings').on('hide.bs.collapse', function () { setArranging(false); });
    // An image chosen with Upload goes on the pad at once.
    document.getElementById('pad-object-file').addEventListener('change', function () {
        var input = this;
        if (!input.files.length) return;
        var data = new FormData();
        data.append('action', 'add_object');
        data.append('object_file', input.files[0]);
        say('Uploading…');
        post(data).then(function (res) {
            if (!res.ok) { say(res.error || 'Upload failed.', true); input.value = ''; return; }
            objects = res.objects;
            renderObjects();
            input.value = '';
            say('Added. Drag it into place.');
            setArranging(true);
        }).catch(function () { say('Upload failed. Check the connection.', true); });
    });
    // Drag / resize in mm, so the place is the same on screen (any zoom) and on paper.
    var drag = null;
    layer.addEventListener('pointerdown', function (e) {
        if (!sheet.classList.contains('arranging')) return;
        var box = e.target.closest('.pad-obj');
        if (!box) return;
        var o = objects[+box.getAttribute('data-i')];
        if (e.target.closest('.pad-obj-remove')) {
            if (!confirm('Remove this object from the pad?')) return;
            objects.splice(+box.getAttribute('data-i'), 1);
            renderObjects();
            saveObjects();
            return;
        }
        e.preventDefault();
        drag = { box: box, o: o, resize: !!e.target.closest('.pad-obj-resize'), sx: e.clientX, sy: e.clientY, x: o.x, y: o.y, w: o.w, mm: sheet.getBoundingClientRect().width / 210 };
        box.classList.add('moving');
        box.setPointerCapture(e.pointerId);
    });
    layer.addEventListener('pointermove', function (e) {
        if (!drag) return;
        var dx = (e.clientX - drag.sx) / drag.mm, dy = (e.clientY - drag.sy) / drag.mm, o = drag.o, r = function (v) { return Math.round(v * 10) / 10; };
        if (drag.resize) {
            o.w = r(Math.max(5, Math.min(210, drag.w + dx)));
            drag.box.style.width = o.w + 'mm';
        } else {
            // Kept at least partly on the page so it can always be grabbed again.
            o.x = r(Math.max(5 - o.w, Math.min(205, drag.x + dx)));
            o.y = r(Math.max(-5, Math.min(290, drag.y + dy)));
            drag.box.style.left = o.x + 'mm';
            drag.box.style.top = o.y + 'mm';
        }
    });
    var endDrag = function () {
        if (!drag) return;
        drag.box.classList.remove('moving');
        var moved = drag.o.x !== drag.x || drag.o.y !== drag.y || drag.o.w !== drag.w;
        drag = null;
        if (moved) saveObjects();
    };
    layer.addEventListener('pointerup', endDrag);
    layer.addEventListener('pointercancel', endDrag);
    renderObjects();

    document.getElementById('pad-clear').addEventListener('click', function () {
        if (!confirm('Clear everything written on the pad?')) return;
        text.innerHTML = '';
        boxLayer.innerHTML = '';
        active = text;
        save();
    });

    // Print: a clean A4 window. The pad sits behind every page (fixed); the free spaces at the top
    // and bottom repeat on each page through the table's head and foot.
    document.getElementById('pad-print').addEventListener('click', function () {
        var top = <?= (int)$pad['top']; ?>, bottom = <?= (int)$pad['bottom']; ?>, side = <?= (int)$pad['side']; ?>;
        var html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Pad Print</title><style>'
            + '*{-webkit-print-color-adjust:exact;print-color-adjust:exact;box-sizing:border-box}'
            + '@page{size:A4;margin:0}html,body{margin:0;padding:0;background:#fff}'
            + <?= json_encode($pad_css); ?>
            + '.pad-bg{position:fixed;left:0;top:0;width:210mm;height:297mm;z-index:0}'
            + 'table.pad-flow{position:relative;z-index:1;width:210mm;border-collapse:collapse}'
            + 'table.pad-flow td{padding:0 ' + side + 'mm;vertical-align:top}'
            + '.pad-top{height:' + top + 'mm}.pad-bottom{height:' + bottom + 'mm}'
            + '</style></head><body>'
            + '<div class="pad-bg">' + document.querySelector('#pad-sheet .pad-bg').innerHTML + '<div class="pad-objs">' + objectsHtml(false) + '</div></div>'
            + '<table class="pad-flow"><thead><tr><td><div class="pad-top"></div></td></tr></thead>'
            + '<tfoot><tr><td><div class="pad-bottom"></div></td></tr></tfoot>'
            + '<tbody><tr><td><div class="pad-text">' + text.innerHTML + '</div></td></tr></tbody></table>'
            + boxesHtml()
            + '</body></html>';
        // Printed from a hidden frame on this page: no new tab opens.
        var old = document.getElementById('pad-print-frame');
        if (old) old.remove();
        var frame = document.createElement('iframe');
        frame.id = 'pad-print-frame';
        frame.setAttribute('aria-hidden', 'true');
        frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden';
        document.body.appendChild(frame);
        var doc = frame.contentWindow.document;
        doc.open();
        doc.write(html);
        doc.close();
        var printed = false;
        var go = function () {
            if (printed) return;
            printed = true;
            frame.contentWindow.focus();
            frame.contentWindow.print();
        };
        // Wait for the pad image / logo, then print (at most 1.5 s).
        var images = Array.prototype.slice.call(doc.images), left = images.length;
        if (!left) setTimeout(go, 100);
        images.forEach(function (img) {
            if (img.complete) { if (--left === 0) setTimeout(go, 100); return; }
            img.addEventListener('load', function () { if (--left === 0) setTimeout(go, 100); });
            img.addEventListener('error', function () { if (--left === 0) setTimeout(go, 100); });
        });
        setTimeout(go, 1500);
    });
})();
</script>
<?php $page_script = ob_get_clean(); ?>

<?php require_once '../includes/footer.php'; ?>
