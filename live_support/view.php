<?php
/*
 * Live Support → Live View, both ways: each side's page as it looks now (what is typed, lines added
 * by a scan …) for the other side to watch ("User's screen" for the agent, "Support's screen" for the
 * user). A page sends a picture of its content only while the other side watches, a few times a
 * second and only when something changed (assets/js/live_support.js).
 *  POST (side = who sends) : stores that side's picture (s/<id>-<side>.view)
 *  GET  (side = who watches): the other side's picture, when newer than the one it has (?v=)
 * Files only, no database, no session.
 */
require_once __DIR__ . '/../includes/live_support_core.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
// The picture may come gzip-compressed (X-LS-Gzip: 1), as the whole page is sent.
$raw = $post ? (string)file_get_contents('php://input', false, null, 0, 3000000) : '';
if ($post && ($_SERVER['HTTP_X_LS_GZIP'] ?? '') === '1') $raw = (string)@gzdecode($raw, 6000000);
$in = $post ? json_decode($raw, true) : $_GET;
$id = (int)($in['s'] ?? 0);
$side = ($in['side'] ?? '') === 'agent' ? 'agent' : 'client';
if ($id <= 0 || !ls_check('sync|' . $id . '|' . $side, (string)($in['t'] ?? ''))) {
    http_response_code(403);
    exit('{}');
}
if (ls_end_reason($id) !== '') exit('{"ended":1}');
// POST: the sender's own picture; GET: the picture of the other side.
$file = ls_session_file($id, ($post ? $side : ($side === 'agent' ? 'client' : 'agent')) . '.view');

if ($post) {
    $html = (string)($in['html'] ?? '');
    if (strlen($html) > 5000000) exit('{"error":"too big"}');
    $data = [
        'html' => $html,
        // The page's styles are sent only when they change; otherwise the last ones are kept.
        'head' => isset($in['head']) ? mb_substr((string)$in['head'], 0, 300000) : (string)((json_decode((string)@file_get_contents($file), true) ?: [])['head'] ?? ''),
        'w' => max(320, min(4000, (int)($in['w'] ?? 1200))),
        'sy' => max(0, min(1, (float)($in['sy'] ?? 0))),
        'url' => mb_substr((string)($in['url'] ?? ''), 0, 500),
        'title' => mb_substr((string)($in['title'] ?? ''), 0, 120),
        // Remote control: the user's window size and scroll (px), body classes, focused field, page id.
        'vw' => max(320, min(5000, (int)($in['vw'] ?? 0))),
        'vh' => max(200, min(4000, (int)($in['vh'] ?? 0))),
        'spx' => max(0, (int)($in['spx'] ?? 0)),
        'bc' => mb_substr((string)($in['bc'] ?? ''), 0, 500),
        'fo' => (int)($in['fo'] ?? 0),
        'pg' => mb_substr((string)($in['pg'] ?? ''), 0, 20),
    ];
    @file_put_contents($file, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    exit('{"ok":1}');
}

clearstatcache(true, $file);
$time = @filemtime($file);
if ($time === false) exit('{"v":""}');
// The picture's own fingerprint: any change (even one letter in the same second) is a new version.
$version = (string)md5_file($file);
if ((string)($in['v'] ?? '') === $version) exit(json_encode(['v' => $version, 'same' => 1]));
$data = json_decode((string)@file_get_contents($file), true) ?: [];
$data['v'] = $version;
// The styles go to the agent only when they differ from the ones it already has (?hh=).
$data['hh'] = md5((string)($data['head'] ?? ''));
if ((string)($in['hh'] ?? '') === $data['hh']) unset($data['head']);
$data['age'] = time() - $time;
echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
