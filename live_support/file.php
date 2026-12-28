<?php
/*
 * Live Support → a file Support picks on their own computer for an upload field on the user's page
 * (remote control). Files only, no database, no session; removed when the session ends.
 *  POST (agent)  : the file's bytes (X-LS-Name, X-LS-Type); answers {f: key}
 *  GET  (client) : ?f=key → the file, for the upload field
 */
require_once __DIR__ . '/../includes/live_support_core.php';

header('Cache-Control: no-store');
$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$id = (int)($_GET['s'] ?? 0);
$side = $post ? 'agent' : 'client';
if ($id <= 0 || !ls_check('sync|' . $id . '|' . $side, (string)($_GET['t'] ?? '')) || ls_end_reason($id) !== '') {
    http_response_code(403);
    exit('{}');
}
define('LS_FILE_MAX', 10 * 1024 * 1024);

if ($post) {
    header('Content-Type: application/json');
    $data = (string)file_get_contents('php://input', false, null, 0, LS_FILE_MAX + 1);
    if ($data === '' || strlen($data) > LS_FILE_MAX) exit('{"error":"The file must be 10 MB or smaller."}');
    $key = '';
    for ($i = 0; $i < 12; $i++) $key .= chr(97 + random_int(0, 25));
    $name = mb_substr(basename(rawurldecode((string)($_SERVER['HTTP_X_LS_NAME'] ?? 'file'))), 0, 150);
    $type = preg_replace('~[^a-z0-9.+/-]~i', '', (string)($_SERVER['HTTP_X_LS_TYPE'] ?? '')) ?: 'application/octet-stream';
    @file_put_contents(ls_session_file($id, 'file.' . $key), $data, LOCK_EX);
    @file_put_contents(ls_session_file($id, 'file.' . $key . '.meta'), json_encode(['name' => $name, 'type' => $type]), LOCK_EX);
    exit(json_encode(['f' => $key, 'name' => $name, 'type' => $type]));
}

$key = preg_replace('/[^a-z]/', '', (string)($_GET['f'] ?? ''));
$file = ls_session_file($id, 'file.' . $key);
if ($key === '' || !is_file($file)) { http_response_code(404); exit; }
$meta = json_decode((string)@file_get_contents($file . '.meta'), true) ?: [];
header('Content-Type: ' . ($meta['type'] ?? 'application/octet-stream'));
header('Content-Length: ' . filesize($file));
readfile($file);
