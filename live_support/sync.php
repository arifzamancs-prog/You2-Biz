<?php
/*
 * Live Support: the two sides of a running session swap what they show (page, pointer, clicks)
 * a few times a second. Files only — no database, no session — and only these two people call it.
 * A side that stays silent for LS_TIMEOUT seconds ends the session.
 */
require_once __DIR__ . '/../includes/live_support_core.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$raw = (string)file_get_contents('php://input', false, null, 0, 16384);
$in = json_decode($raw, true);
$id = (int)($in['s'] ?? 0);
$side = ($in['side'] ?? '') === 'agent' ? 'agent' : 'client';
if ($id <= 0 || !ls_check('sync|' . $id . '|' . $side, (string)($in['t'] ?? ''))) {
    http_response_code(403);
    exit('{}');
}

$ended = ls_end_reason($id);
if ($ended !== '') exit(json_encode(['ended' => $ended]));

$other = $side === 'agent' ? 'client' : 'agent';
@touch(ls_session_file($id, $side . '.alive'));

$mine = json_decode((string)@file_get_contents(ls_session_file($id, $side . '.json')), true) ?: [];
// Only the tab the person is looking at shows its pointer (hidden tabs just keep the session alive).
if (!empty($in['visible']) && is_array($in['state'] ?? null)) {
    $state = $in['state'];
    $clean = [
        'url' => mb_substr((string)($state['url'] ?? ''), 0, 500),
        'title' => mb_substr((string)($state['title'] ?? ''), 0, 120),
        'ptr' => null,
        'clicks' => [],
        'sy' => max(0, min(1, round((float)($state['sy'] ?? 0), 3))),
        // The agent has Live View open: the user's page sends its picture (live_support/view.php).
        'lv' => !empty($state['lv']) ? 1 : 0,
        'br' => (int)($state['br'] ?? -1),
        // Remote control (agent): rm = working in the user's window; rp = the agent's pointer on it;
        // cmds = clicks / typing / scrolling for the user's page to do (each once, by its number n).
        'rm' => !empty($state['rm']) ? 1 : 0,
        'rp' => null,
        'cmds' => [],
    ];
    // The user's pointer and clicks by element number, for Support's copy of the user's window.
    if ($side === 'client') {
        $clean['lp'] = null;
        $clean['lc'] = [];
        if (is_array($state['lp'] ?? null)) {
            $clean['lp'] = ['id' => (int)($state['lp']['id'] ?? 0), 'fx' => (float)($state['lp']['fx'] ?? 0), 'fy' => (float)($state['lp']['fy'] ?? 0), 'pg' => mb_substr((string)($state['lp']['pg'] ?? ''), 0, 20)];
        }
        foreach (array_slice((array)($state['lc'] ?? []), -5) as $click) {
            if (!is_array($click)) continue;
            $clean['lc'][] = ['n' => (float)($click['n'] ?? 0), 'id' => (int)($click['id'] ?? 0), 'fx' => (float)($click['fx'] ?? 0), 'fy' => (float)($click['fy'] ?? 0), 'pg' => mb_substr((string)($click['pg'] ?? ''), 0, 20)];
        }
    }
    if ($side === 'agent' && is_array($state['rp'] ?? null)) {
        $clean['rp'] = ['id' => (int)($state['rp']['id'] ?? 0), 'fx' => (float)($state['rp']['fx'] ?? 0), 'fy' => (float)($state['rp']['fy'] ?? 0), 'pg' => mb_substr((string)($state['rp']['pg'] ?? ''), 0, 20)];
    }
    if ($side === 'agent') {
        foreach (array_slice((array)($state['cmds'] ?? []), -40) as $cmd) {
            if (!is_array($cmd) || !in_array($cmd['k'] ?? '', ['click', 'text', 'key', 'select', 'wheel', 'file'], true)) continue;
            $clean['cmds'][] = [
                'n' => (float)($cmd['n'] ?? 0), 'k' => (string)$cmd['k'], 'id' => (int)($cmd['id'] ?? 0), 'pg' => mb_substr((string)($cmd['pg'] ?? ''), 0, 20),
                'v' => mb_substr((string)($cmd['v'] ?? ''), 0, 2000), 'fx' => (float)($cmd['fx'] ?? 0), 'fy' => (float)($cmd['fy'] ?? 0),
                'i' => (int)($cmd['i'] ?? 0), 'dx' => (float)($cmd['dx'] ?? 0), 'dy' => (float)($cmd['dy'] ?? 0), 'sh' => !empty($cmd['sh']) ? 1 : 0,
            ];
        }
    }
    // Who leads: the side that opened its page (nav) or scrolled (scr) last is followed by the other.
    // A newly opened page does not lead the scroll (it starts at the top).
    $now = round(microtime(true), 3);
    $moved = ($mine['url'] ?? null) !== $clean['url'];
    $clean['nav'] = $moved ? $now : (float)($mine['nav'] ?? $now);
    $clean['scr'] = $moved ? 0 : (abs((float)($mine['sy'] ?? 0) - $clean['sy']) > 0.01 ? $now : (float)($mine['scr'] ?? 0));
    $mine = $clean;
    if (is_array($state['ptr'] ?? null)) {
        $clean['ptr'] = ['p' => mb_substr((string)($state['ptr']['p'] ?? ''), 0, 400), 'x' => (float)($state['ptr']['x'] ?? 0), 'y' => (float)($state['ptr']['y'] ?? 0)];
    }
    foreach (array_slice((array)($state['clicks'] ?? []), -5) as $click) {
        if (!is_array($click)) continue;
        $clean['clicks'][] = ['n' => (int)($click['n'] ?? 0), 'p' => mb_substr((string)($click['p'] ?? ''), 0, 400), 'x' => (float)($click['x'] ?? 0), 'y' => (float)($click['y'] ?? 0)];
    }
    @file_put_contents(ls_session_file($id, $side . '.json'), json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
}

$alive = @filemtime(ls_session_file($id, $other . '.alive'));
if ($alive !== false && $alive < time() - LS_TIMEOUT) {
    ls_mark_end($id, 'timeout');
    exit(json_encode(['ended' => 'timeout']));
}

$state_file = ls_session_file($id, $other . '.json');
$state_time = @filemtime($state_file);
$out = [
    'other' => $state_time !== false ? json_decode((string)@file_get_contents($state_file), true) : null,
    'age' => $state_time !== false ? time() - $state_time : null,
    'alive' => $alive !== false ? time() - $alive : null,
    'me' => ['nav' => (float)($mine['nav'] ?? 0), 'scr' => (float)($mine['scr'] ?? 0)],
];
echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
