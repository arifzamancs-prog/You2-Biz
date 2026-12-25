<?php
// Browser JavaScript errors (sent by the page, see includes/header.php) into the Error Log.
// POST JSON {msg, src, line, col, page}. At most 30 a session in 10 minutes. No answer body.
if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
require_once __DIR__ . '/includes/error_log_helper.php';
http_response_code(204);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') exit;
$now = time();
$window = array_values(array_filter((array)($_SESSION['el_js_times'] ?? []), fn($t) => $t > $now - 600));
if (count($window) >= 30) exit;
$window[] = $now;
$_SESSION['el_js_times'] = $window;
$data = json_decode((string)file_get_contents('php://input', false, null, 0, 8000), true);
if (!is_array($data)) exit;
$msg = mb_substr(trim((string)($data['msg'] ?? '')), 0, 1000);
if ($msg === '') exit;
// The page it happened on (the browser's address), not this endpoint.
$_SERVER['REQUEST_URI'] = mb_substr((string)($data['page'] ?? ''), 0, 500);
$_SERVER['REQUEST_METHOD'] = 'JS';
el_write('js', $msg, mb_substr((string)($data['src'] ?? ''), 0, 300), (int)($data['line'] ?? 0), ['col' => (int)($data['col'] ?? 0), 'agent' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200)]);
