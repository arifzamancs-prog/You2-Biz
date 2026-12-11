<?php

/*
 * Emergency system update (Super Admin → System Update).
 *
 * While it is on:
 *  - every logged-in user except the Super Admin (also while in a company with Admin Access)
 *    gets a locked screen with a warning and a 30-second countdown, then is logged out. Open
 *    pages notice it within a few seconds (they ask maintenance_status.php);
 *  - the Login, Register, Forgot / Reset Password pages take no input and show a message.
 *    The Super Admin still logs in at /admin (login.php?admin=1; only the Super Admin login works there).
 *
 * The on/off state is kept in a small file (no database), so every request can check it.
 */

const MAINTENANCE_COUNTDOWN = 30;   // seconds on the locked screen before logout
const MAINTENANCE_LATE_AFTER = 45;  // after this many seconds a request is logged out at once
const MAINTENANCE_AUTO_OFF_AFTER = 5; // seconds after the time left is over, the update turns off

function maintenance_file()
{
    return dirname(__DIR__) . '/uploads/system/maintenance.json';
}

function maintenance_state($reload = false)
{
    static $state = null;
    if ($state === null || $reload) {
        // ends_at: when the Super Admin expects the update to be done (0 = not given).
        $state = ['active' => false, 'started_at' => 0, 'ends_at' => 0];
        $file = maintenance_file();
        if (is_file($file)) {
            $data = json_decode((string)@file_get_contents($file), true);
            if (is_array($data)) {
                $state['active'] = !empty($data['active']);
                $state['started_at'] = (int)($data['started_at'] ?? 0);
                $state['ends_at'] = $state['active'] ? (int)($data['ends_at'] ?? 0) : 0;
            }
        }
        // The time left set on System Update is over: 5 seconds later the update turns off by itself.
        if ($state['active'] && $state['ends_at'] > 0 && time() >= $state['ends_at'] + MAINTENANCE_AUTO_OFF_AFTER) {
            $state = ['active' => false, 'started_at' => 0, 'ends_at' => 0];
            @file_put_contents(maintenance_file(), json_encode($state + ['auto_off_at' => time()]), LOCK_EX);
        }
    }
    return $state;
}

function maintenance_active()
{
    return maintenance_state()['active'];
}

function maintenance_write(array $data)
{
    $dir = dirname(maintenance_file());
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $ok = @file_put_contents(maintenance_file(), json_encode($data), LOCK_EX) !== false;
    maintenance_state(true);
    return $ok;
}

// On (with the expected time in minutes, 0 = not given) or off.
function maintenance_set($active, $minutes = 0)
{
    $now = time();
    $minutes = max(0, (int)$minutes);
    return maintenance_write([
        'active' => (bool)$active,
        'started_at' => $active ? $now : 0,
        'ends_at' => $active && $minutes > 0 ? $now + $minutes * 60 : 0,
    ]);
}

// While it is on: the expected time left, counted again from now (0 = no countdown).
function maintenance_set_minutes_left($minutes)
{
    $state = maintenance_state(true);
    if (!$state['active']) return false;
    $minutes = max(0, (int)$minutes);
    $state['ends_at'] = $minutes > 0 ? time() + $minutes * 60 : 0;
    return maintenance_write($state);
}

// Seconds the update has run, and seconds expected to be left (null when no time was given).
function maintenance_times()
{
    $state = maintenance_state();
    if (!$state['active']) return ['elapsed' => 0, 'remaining' => null];
    return [
        'elapsed' => max(0, time() - $state['started_at']),
        'remaining' => $state['ends_at'] > 0 ? max(0, $state['ends_at'] - time()) : null,
    ];
}

// The Super Admin keeps working (also inside a company through Admin Access).
function maintenance_user_exempt()
{
    return ($_SESSION['user_role'] ?? '') === 'super_admin'
        || !empty($_SESSION['super_admin'])
        || !empty($_SESSION['super_admin_backup']);
}

function maintenance_logged_in_message()
{
    return "System will need emergency update. Don't worry, we will come back soon.";
}

function maintenance_public_message()
{
    return "System update process is running. Don't worry, we will come back soon.";
}

// A whole page with only the message (no inputs), with 503 so search engines do not keep it.
function maintenance_page($message = null)
{
    $message = $message ?? maintenance_public_message();
    if (!headers_sent()) {
        http_response_code(503);
        header('Retry-After: 600');
        header('Cache-Control: no-store');
    }
    $logo = function_exists('app_path') ? app_path('assets/you2biz-logo-transparent.png') : '';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>System update</title>'
        . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#0f172a;font-family:Arial,Helvetica,sans-serif;color:#e5e7eb;padding:20px;box-sizing:border-box}'
        . '.box{max-width:460px;width:100%;background:#111827;border:1px solid #1f2937;border-radius:14px;padding:32px 26px;text-align:center;box-shadow:0 20px 50px rgba(0,0,0,.4)}'
        . '.box img{height:84px;max-width:80%;margin-bottom:16px;filter:drop-shadow(0 0 1px rgba(255,255,255,.9)) drop-shadow(0 0 6px rgba(255,255,255,.35))}.spin{width:46px;height:46px;margin:0 auto 18px;border:4px solid #334155;border-top-color:#38bdf8;border-radius:50%;animation:s 1s linear infinite}@keyframes s{to{transform:rotate(360deg)}}'
        . 'h1{font-size:21px;margin:0 0 10px;color:#fff}p{margin:0;font-size:15px;line-height:1.6;color:#cbd5e1}'
        . '.timer{margin-top:20px;padding-top:16px;border-top:1px solid #1f2937}.timer small{display:block;font-size:12px;color:#94a3b8;text-transform:uppercase;letter-spacing:.6px}'
        . '.timer b{display:block;font-size:34px;color:#38bdf8;font-variant-numeric:tabular-nums;margin-top:4px}</style></head><body>'
        . '<div class="box">' . ($logo !== '' ? '<img src="' . htmlspecialchars($logo) . '" alt="You2 Biz">' : '')
        . '<div class="spin"></div><h1>System update</h1><p>' . htmlspecialchars($message) . '</p>'
        // The time the Super Admin expects (System Update page) counts down; without one, the time it has run counts up.
        . '<div class="timer"><small id="mt-label"></small><b id="mt-time"></b></div></div>'
        . (function_exists('app_path')
            ? '<script>(function(){var u=' . json_encode(app_path('maintenance_status.php')) . ',t=' . json_encode(maintenance_times()) . ',at=Date.now(),asked=false;'
                . 'function f(s){s=Math.max(0,Math.floor(s));var h=Math.floor(s/3600),m=Math.floor(s%3600/60),x=s%60;return(h?h+":":"")+(h&&m<10?"0":"")+m+":"+(x<10?"0":"")+x;}'
                . 'function draw(){var gone=(Date.now()-at)/1000,l=document.getElementById("mt-label"),e=document.getElementById("mt-time");'
                . 'if(t.remaining!==null&&t.remaining!==undefined){var left=t.remaining-gone;'
                . 'var done=left<=0;if(left<-5.5&&!asked){asked=true;check();}l.textContent=done?"Almost done":"We will be back in";e.textContent=done?"Finishing the update…":f(left);e.style.fontSize=done?"18px":"";}'
                . 'else{l.textContent="Update running for";e.textContent=f(t.elapsed+gone);e.style.fontSize="";}'
                . '}'
                . 'draw();setInterval(draw,1000);'
                // Every few seconds: the latest times; when the update is turned off the page opens again by itself.
                . 'function check(){fetch(u+"?t="+Date.now(),{cache:"no-store"}).then(function(r){return r.json();})'
                . '.then(function(d){if(!d)return;if(d.active===false){location.href=location.href;return;}t={elapsed:d.elapsed,remaining:d.remaining};at=Date.now();asked=false;}).catch(function(){});}setInterval(check,5000);})();</script>'
            : '')
        . '</body></html>';
    exit;
}

/*
 * Login, Register, Forgot / Reset Password while the update is off: when it is turned on, an
 * open page changes to the message by itself (asks every few seconds), without a refresh.
 */
function maintenance_public_watch_html()
{
    if (!function_exists('app_path')) return '';
    return '<script>(function(){var u=' . json_encode(app_path('maintenance_status.php')) . ';'
        . 'setInterval(function(){fetch(u+"?t="+Date.now(),{cache:"no-store"}).then(function(r){return r.json();})'
        . '.then(function(d){if(d&&d.active===true)location.href=location.href;}).catch(function(){});},5000);})();</script>';
}

/*
 * Called by auth.php on every logged-in request. During the countdown pages still open (the
 * screen is locked over them) but nothing is saved; after it the session ends at once.
 */
function maintenance_guard_request()
{
    if (!maintenance_active() || maintenance_user_exempt()) return;

    $late = time() - maintenance_state()['started_at'] > MAINTENANCE_LATE_AFTER;
    $is_post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    if (!$late && !$is_post) return;

    if ($late) {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    }
    $ajax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
        || stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
    if ($ajax) {
        http_response_code(503);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'ok' => false, 'message' => maintenance_public_message()]);
        exit;
    }
    if ($late) {
        header('Location: ' . app_path('login.php'));
        exit;
    }
    maintenance_page(maintenance_logged_in_message());
}

/*
 * Locked screen for logged-in users (printed by the footer). It shows at once while the update
 * is on, or as soon as an open page hears of it, counts down 30 seconds and logs out.
 */
function maintenance_watch_html()
{
    if (maintenance_user_exempt() || empty($_SESSION['user_id'])) return '';
    $config = json_encode([
        'active' => maintenance_active(),
        'status' => app_path('maintenance_status.php'),
        'logout' => app_path('logout.php'),
        'seconds' => MAINTENANCE_COUNTDOWN,
        'message' => maintenance_logged_in_message(),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    return '<script>(function(){var c=' . $config . ',shown=false;'
        . 'function lock(){if(shown)return;shown=true;'
        . 'var o=document.createElement("div");o.id="maintenance-lock";o.setAttribute("role","alertdialog");o.setAttribute("aria-modal","true");'
        . 'o.style.cssText="position:fixed;inset:0;z-index:2147483647;background:rgba(15,23,42,.94);display:flex;align-items:center;justify-content:center;padding:20px;font-family:Arial,Helvetica,sans-serif";'
        . 'o.innerHTML=\'<div style="max-width:440px;width:100%;background:#111827;border:1px solid #334155;border-radius:14px;padding:30px 24px;text-align:center;color:#e5e7eb;box-shadow:0 20px 50px rgba(0,0,0,.5)">\''
        . '+\'<div style="font-size:40px;line-height:1;margin-bottom:12px">&#9888;</div>\''
        . '+\'<h2 style="margin:0 0 10px;font-size:20px;color:#fff">System update</h2>\''
        . '+\'<p style="margin:0 0 18px;font-size:15px;line-height:1.6;color:#cbd5e1" id="maintenance-lock-text"></p>\''
        . '+\'<div style="font-size:46px;font-weight:bold;color:#38bdf8" id="maintenance-lock-count"></div>\''
        . '+\'<div style="font-size:13px;color:#94a3b8;margin-top:4px">seconds until you are logged out</div></div>\';'
        . 'document.body.appendChild(o);document.getElementById("maintenance-lock-text").textContent=c.message;'
        . 'document.addEventListener("keydown",function(e){e.preventDefault();e.stopPropagation();},true);'
        . 'if(document.activeElement)document.activeElement.blur();'
        . 'var n=c.seconds,el=document.getElementById("maintenance-lock-count");el.textContent=n;'
        . 'var t=setInterval(function(){n--;el.textContent=Math.max(n,0);if(n<=0){clearInterval(t);location.href=c.logout;}},1000);}'
        . 'function poll(){if(shown)return;fetch(c.status+"?t="+Date.now(),{cache:"no-store",credentials:"same-origin"}).then(function(r){return r.json();}).then(function(d){if(d&&d.active)lock();}).catch(function(){});}'
        . 'if(c.active){if(document.body)lock();else document.addEventListener("DOMContentLoaded",lock);}'
        . 'setInterval(poll,5000);'
        . '})();</script>';
}
