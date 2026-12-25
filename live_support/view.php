<?php
/*
 * Live Support → Live View: the user's page as it looks now (lines added by a scan, what is typed),
 * for the agent to watch. The user's page sends a picture of its content only while the agent has
 * "User's screen" open, at most once a second and only when something changed (assets/js/live_support.js).
 *  POST (user's side)  : stores the picture (s/<id>-view.json)
 *  GET  (agent's side) : the picture, when it is newer than the one the agent has (?v=)
 * Files only, no database, no session.
 */
require_once __DIR__ . '/../includes/live_support_core.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$in = $post ? json_decode((string)file_get_contents('php://input', false, null, 0, 1600000), true) : $_GET;
$id = (int)($in['s'] ?? 0);
$side = $post ? 'client' : 'agent';
if ($id <= 0 || !ls_check('sync|' . $id . '|' . $side, (string)($in['t'] ?? ''))) {
    http_response_code(403);
    exit('{}');
}
if (ls_end_reason($id) !== '') exit('{"ended":1}');
$file = ls_session_file($id, 'view.json');

if ($post) {
    $html = (string)($in['html'] ?? '');
    if (strlen($html) > 1500000) exit('{"error":"too big"}');
    $data = [
        'html' => $html,
        // The page's styles are sent only when they change; otherwise the last ones are kept.
        'head' => isset($in['head']) ? mb_substr((string)$in['head'], 0, 300000) : (string)((json_decode((string)@file_get_contents($file), true) ?: [])['head'] ?? ''),
        'w' => max(320, min(4000, (int)($in['w'] ?? 1200))),
        'sy' => max(0, min(1, (float)($in['sy'] ?? 0))),
        'url' => mb_substr((string)($in['url'] ?? ''), 0, 500),
        'title' => mb_substr((string)($in['title'] ?? ''), 0, 120),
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
