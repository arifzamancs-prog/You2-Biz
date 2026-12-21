<?php

// Invoice Settings (from the Print Invoice page): choose / upload the pad, upload and place objects. JSON.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/invoice_pad_helper.php';

header('Content-Type: application/json');
$company_id = (int)($_SESSION['user_id'] ?? 0);
$reply = function ($data) { echo json_encode($data); exit; };

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $company_id <= 0 || !invoice_pad_can_edit()) {
    http_response_code(403);
    $reply(['ok' => false, 'error' => 'Not allowed.']);
}
if (empty($_SESSION['invoice_pad_csrf']) || !hash_equals($_SESSION['invoice_pad_csrf'], (string)($_POST['csrf'] ?? ''))) {
    $reply(['ok' => false, 'error' => 'Request could not be verified. Please reload the page.']);
}

$action = (string)($_POST['action'] ?? '');
// Which print the settings belong to: invoice, quotation or challan.
$kind = invoice_pad_kind((string)($_POST['kind'] ?? 'invoice'));
// Reset: back to how the print was at first: normal header, no objects or text, and the seal,
// PAID, banner and other parts in their own places. Uploaded pads stay to choose from again.
if ($action === 'reset') {
    // The settings in use go into the history first, so Reset can bring them back.
    invoice_pad_history_push($conn, $company_id, $kind, 'before_reset');
    invoice_pad_save_file($conn, $company_id, '', $kind);
    invoice_pad_objects_save($conn, $company_id, [], $kind);
    // Traditional Style stays chosen; its parts go back to their default places.
    $reset_keep = array_intersect_key(invoice_pad_settings($conn, $company_id, $kind)['stamps'], ['bill_style' => 1]);
    invoice_pad_stamps_save($conn, $company_id, $reset_keep, $kind);
    invoice_pad_boxes_save($conn, $company_id, '[]', $kind);
    $reply(['ok' => true]);
}
// Reset's list: saved settings, newest first.
if ($action === 'history') {
    $list = [];
    foreach (invoice_pad_history($conn, $company_id, $kind) as $i => $entry) {
        $time = strtotime((string)($entry['at'] ?? ''));
        $list[] = ['i' => $i, 'label' => (string)($entry['label'] ?? 'saved'), 'at' => $time ? date('d-m-Y h:i A', $time) : ''];
    }
    $reply(['ok' => true, 'history' => $list]);
}
if ($action === 'restore') {
    $index = (int)($_POST['index'] ?? -1);
    $entry_ok = isset(invoice_pad_history($conn, $company_id, $kind)[$index]);
    if (!$entry_ok) $reply(['ok' => false, 'error' => 'These settings are no longer kept.']);
    // The entry is read before the present settings are added, so the index stays right.
    $entry = invoice_pad_history($conn, $company_id, $kind)[$index];
    invoice_pad_history_push($conn, $company_id, $kind, 'before_restore');
    $list = invoice_pad_history($conn, $company_id, $kind);
    $found = array_search($entry, $list, true);
    invoice_pad_history_restore($conn, $company_id, $kind, $found === false ? $index : $found);
    $reply(['ok' => true]);
}
if ($action === 'choose_pad') {
    $ok = invoice_pad_save_file($conn, $company_id, (string)($_POST['file'] ?? ''), $kind);
    $reply($ok ? ['ok' => true] : ['ok' => false, 'error' => 'Pad not found.']);
}
if ($action === 'upload_pad') {
    [$ok, $file, $changed, $error] = printing_upload_file('pad_file', '', $kind . '-pad');
    if (!$ok || !$changed) $reply(['ok' => false, 'error' => $ok ? 'Choose an image first.' : $error]);
    invoice_pad_save_file($conn, $company_id, $file, $kind);
    $reply(['ok' => true]);
}

$objects = invoice_pad_settings($conn, $company_id, $kind)['objects'];
if ($action === 'add_object') {
    if (count($objects) >= INVOICE_PAD_MAX_OBJECTS) $reply(['ok' => false, 'error' => 'At most ' . INVOICE_PAD_MAX_OBJECTS . ' objects can be on the invoice.']);
    [$ok, $file, $changed, $error] = printing_upload_file('object_file', '', $kind . '-object');
    if (!$ok || !$changed) $reply(['ok' => false, 'error' => $ok ? 'Choose an image first.' : $error]);
    // A new object starts near the middle of the sheet, a little apart from the last one.
    $step = count($objects) * 6;
    $objects[] = ['file' => $file, 'x' => 85 + $step, 'y' => 120 + $step, 'w' => 40];
} elseif ($action === 'save_objects') {
    $posted = json_decode((string)($_POST['objects'] ?? '[]'), true);
    if (is_array($posted)) $objects = $posted;
    // Seal / PAID places come along when they have been moved.
    if (isset($_POST['stamps'])) invoice_pad_stamps_save($conn, $company_id, json_decode((string)$_POST['stamps'], true), $kind);
    if (isset($_POST['boxes'])) invoice_pad_boxes_save($conn, $company_id, (string)$_POST['boxes'], $kind);
} else {
    $reply(['ok' => false, 'error' => 'Unknown action.']);
}
$saved_objects = invoice_pad_objects_save($conn, $company_id, $objects, $kind);
// Save Settings: these settings are kept in the history (Reset can bring them back).
if ($action === 'save_objects' && !empty($_POST['commit'])) invoice_pad_history_push($conn, $company_id, $kind, 'saved');
$reply(['ok' => true, 'objects' => $saved_objects]);
