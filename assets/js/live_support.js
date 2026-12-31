/*
 * Live Support (includes/live_support_core.php). Two jobs:
 *  1. idle: every few seconds (visible tab only) ask live_support/ping.php "any request for me?";
 *     a request shows Accept / Reject.
 *  2. session: swap page, pointer and clicks with the other side (live_support/sync.php) and show
 *     theirs: a named pointer, a ring on each click, End. The page and the scroll follow the side
 *     that moved last, at once (no button).
 * The client only ever sees "Live Support".
 */
(function () {
    var C = window.LS_CFG;
    if (!C || !window.fetch || !window.JSON) return;
    var base = C.base;

    function el(tag, cls, html) {
        var node = document.createElement(tag);
        if (cls) node.className = cls;
        if (html !== undefined) node.innerHTML = html;
        return node;
    }
    function esc(text) {
        return String(text == null ? '' : text).replace(/[&<>"']/g, function (c) {
            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
        });
    }
    // A request that hangs (a network hiccup) is given up after ms, so the next round can go: without
    // this one stuck request stopped the rounds, and Support had to reopen "User's window".
    function fetchT(url, opts, ms) {
        if (!window.AbortController) return fetch(url, opts);
        var ctl = new AbortController();
        setTimeout(function () { try { ctl.abort(); } catch (e) {} }, ms || 15000);
        var o = {};
        for (var k in opts) o[k] = opts[k];
        o.signal = ctl.signal;
        return fetch(url, o);
    }
    function post(url, data) {
        var body = new URLSearchParams();
        for (var key in data) if (Object.prototype.hasOwnProperty.call(data, key)) body.append(key, data[key]);
        return fetch(url, {method: 'POST', credentials: 'same-origin', body: body, cache: 'no-store'})
            .then(function (r) { return r.json(); });
    }

    var css = ''
        + '.ls-ui{font-family:"Source Sans Pro",-apple-system,Segoe UI,Roboto,Arial,sans-serif}'
        + '.ls-ask{position:fixed;inset:0;z-index:20000;background:rgba(15,23,42,.45);display:flex;align-items:center;justify-content:center}'
        + '.ls-ask-box{background:#fff;border-radius:12px;box-shadow:0 20px 50px rgba(0,0,0,.3);padding:22px 24px;width:min(380px,92vw);text-align:center}'
        + '.ls-ask-icon{width:54px;height:54px;border-radius:50%;background:#e8f2ff;color:#0d6efd;display:inline-flex;align-items:center;justify-content:center;font-size:24px;margin-bottom:10px}'
        + '.ls-ask-title{font-size:18px;font-weight:700;color:#1f2d3d;margin-bottom:6px}'
        + '.ls-ask-text{font-size:13.5px;color:#5c6b7a;margin-bottom:16px}'
        + '.ls-ask-msg{font-size:13px;color:#dc3545;margin:-6px 0 10px}'
        + '.ls-btn{border:0;border-radius:6px;padding:7px 18px;font-size:14px;font-weight:600;cursor:pointer;margin:0 4px}'
        + '.ls-btn-ok{background:#28a745;color:#fff}.ls-btn-no{background:#eef0f3;color:#333}.ls-btn-end{background:#dc3545;color:#fff;padding:3px 12px;font-size:12.5px}'
        + '.ls-bar{position:fixed;bottom:10px;left:50%;transform:translateX(-50%);z-index:19990;background:#0d6efd;color:#fff;border-radius:20px;'
        + 'padding:4px 6px 4px 14px;font-size:13px;box-shadow:0 4px 14px rgba(13,110,253,.35);display:flex;align-items:center;gap:8px;max-width:94vw;white-space:nowrap}'
        + '.ls-bar .ls-dot{width:8px;height:8px;border-radius:50%;background:#7CFC9A;box-shadow:0 0 0 3px rgba(124,252,154,.3)}'
        + '.ls-bar .ls-where{overflow:hidden;text-overflow:ellipsis;max-width:40vw;opacity:.95}'
        + '.ls-ptr{position:fixed;left:0;top:0;z-index:19995;pointer-events:none;transition:transform .13s linear;display:none}'
        // The user's pointer (and click rings) drawn on Support's copy of the user's window.
        + '.ls-vptr{position:absolute;left:0;top:0;z-index:3;pointer-events:none;transition:transform .13s linear;display:none}'
        + '.ls-vptr svg{display:block;filter:drop-shadow(0 1px 2px rgba(0,0,0,.4))}'
        + '.ls-vptr span{position:absolute;left:16px;top:18px;background:#0d6efd;color:#fff;font-size:11.5px;font-weight:600;padding:1px 7px;border-radius:9px;white-space:nowrap}'
        + '.ls-vring{position:absolute;z-index:3;pointer-events:none;width:34px;height:34px;margin:-17px 0 0 -17px;border:3px solid #0d6efd;border-radius:50%;animation:ls-ring .8s ease-out forwards}'
        + '.ls-ptr svg{display:block;filter:drop-shadow(0 1px 2px rgba(0,0,0,.4))}'
        + '.ls-ptr span{position:absolute;left:16px;top:18px;background:#e8590c;color:#fff;font-size:11.5px;font-weight:600;padding:1px 7px;border-radius:9px;white-space:nowrap}'
        + '.ls-ring{position:fixed;z-index:19994;pointer-events:none;width:34px;height:34px;margin:-17px 0 0 -17px;border:3px solid #e8590c;border-radius:50%;animation:ls-ring .8s ease-out forwards}'
        + '@keyframes ls-ring{from{transform:scale(.3);opacity:1}to{transform:scale(1.6);opacity:0}}'
        + '.ls-edge{position:fixed;left:50%;transform:translateX(-50%);z-index:19993;background:#e8590c;color:#fff;font-size:12px;font-weight:600;padding:3px 12px;border-radius:12px;cursor:pointer;display:none}'
        + '.ls-toast{position:fixed;top:12px;left:50%;transform:translateX(-50%);z-index:20001;background:#343a40;color:#fff;padding:8px 16px;border-radius:8px;font-size:13.5px;box-shadow:0 6px 18px rgba(0,0,0,.25)}'
        + '.ls-btn-view{background:#fff;color:#0d6efd;padding:3px 12px;font-size:12.5px}'
        + '.ls-view{position:fixed;right:12px;bottom:56px;width:min(900px,62vw);height:72vh;z-index:19992;background:#fff;border-radius:10px;box-shadow:0 12px 40px rgba(0,0,0,.35);display:flex;flex-direction:column;overflow:hidden}'
        + '.ls-view.ls-view-max{left:12px;right:12px;top:12px;width:auto;height:auto}'
        + '.ls-view-head{display:flex;align-items:center;gap:8px;background:#343a40;color:#fff;padding:5px 10px;font-size:13px}'
        + '.ls-view-state{opacity:.8;font-size:12px}.ls-view-btn{margin-left:auto;border:0;background:none;color:#fff;font-size:18px;line-height:1;cursor:pointer;padding:0 4px}.ls-view-x{margin-left:4px;font-size:22px}'
        + '.ls-view-body{flex:1;position:relative;overflow:hidden;background:#f4f6f9}.ls-view-body iframe{border:0;position:absolute;left:0;top:0;transform-origin:0 0;background:#f4f6f9}'
        // Remote control (agent): the user's window, full screen; mouse and keys go to the user's page.
        + '.ls-view.ls-remote{left:0;right:0;top:0;bottom:0;width:auto;height:auto;border-radius:0;z-index:19980}'
        + '.ls-remote .ls-view-body{background:#1f2937}.ls-remote .ls-view-body iframe{box-shadow:0 0 0 1px #111,0 6px 30px rgba(0,0,0,.5)}'
        + '.ls-cover{position:absolute;inset:0;z-index:2;cursor:default;outline:none}'
        + '.ls-kbd{position:absolute;left:-9999px;top:0;width:10px;height:10px;opacity:0}'
        + '.ls-pick{position:absolute;z-index:5;background:#fff;border:1px solid #ccd;border-radius:6px;box-shadow:0 8px 24px rgba(0,0,0,.3);max-height:320px;overflow:auto;min-width:180px;font-size:13.5px}'
        + '.ls-pick div{padding:5px 10px;cursor:pointer;white-space:nowrap}.ls-pick div:hover,.ls-pick div.on{background:#0d6efd;color:#fff}'
        + '@media print{.ls-ui{display:none!important}}';
    var styled = false;
    function addStyle() {
        if (styled) return;
        styled = true;
        var style = el('style');
        style.textContent = css;
        document.head.appendChild(style);
    }
    function toast(text) {
        addStyle();
        var box = el('div', 'ls-ui ls-toast', esc(text));
        document.body.appendChild(box);
        setTimeout(function () { box.remove(); }, 5000);
    }

    /* ---------- one tab only ----------
     * The browser tab and the installed desktop app (or a second tab) share one login. Live Support
     * runs only in the tab that accepted / joined; the others stay quiet. If that tab is closed or
     * stops answering for a while, the next tab in use takes over. */
    var TAB = '';
    try { TAB = sessionStorage.getItem('ls-tab') || ''; if (!TAB) { TAB = Date.now().toString(36) + Math.random().toString(36).slice(2, 8); sessionStorage.setItem('ls-tab', TAB); } } catch (e) {}
    // Per session and side: the agent's and the client's windows never take each other's turn.
    function ownerKey() { var x = S || C.session || {}; return 'ls-owner-' + (x.id || 0) + '-' + (x.side || ''); }
    function owns() {
        if (!TAB) return true;
        try {
            var v = JSON.parse(localStorage.getItem(ownerKey()) || 'null');
            return !v || v.tab === TAB || Date.now() - (v.at || 0) > 12000;
        } catch (e) { return true; }
    }
    function claim() { try { if (TAB) localStorage.setItem(ownerKey(), JSON.stringify({tab: TAB, at: Date.now()})); } catch (e) {} }
    function release() { try { var v = JSON.parse(localStorage.getItem(ownerKey()) || 'null'); if (v && v.tab === TAB) localStorage.removeItem(ownerKey()); } catch (e) {} }
    var waitTimer = null;
    function waitTurn() {
        clearTimeout(waitTimer);
        waitTimer = setTimeout(function () {
            if (!C.session || ending) return;
            if (owns()) startSession(); else waitTurn();
        }, 3000);
    }

    /* ---------- 1. waiting for a request ---------- */
    var asking = false, shown = 0, askBox = null;
    function ping() {
        if (!C.idle || C.session || asking || askBox || document.visibilityState !== 'visible') return;
        asking = true;
        fetch(base + 'ping.php?u=' + encodeURIComponent(C.idle.u) + '&t=' + encodeURIComponent(C.idle.t), {credentials: 'same-origin', cache: 'no-store'})
            .then(function (r) { return r.ok ? r.json() : {}; })
            .then(function (d) { if (d && d.request && d.request !== shown && !C.session) showRequest(d.request); })
            .catch(function () {})
            .then(function () { asking = false; });
    }
    function showRequest(id) {
        shown = id;
        addStyle();
        askBox = el('div', 'ls-ui ls-ask',
            '<div class="ls-ask-box"><div class="ls-ask-icon"><i class="fas fa-headset"></i></div>'
            + '<div class="ls-ask-title">Live Support wants to help you</div>'
            + '<div class="ls-ask-text">While you allow it, Live Support sees the page you are on and you see each other\'s pointer. You can end it any time.</div>'
            + '<div class="ls-ask-msg"></div>'
            + '<button type="button" class="ls-btn ls-btn-ok">Accept</button><button type="button" class="ls-btn ls-btn-no">Reject</button></div>');
        document.body.appendChild(askBox);
        var timer = setTimeout(close, 115000);
        function close() { clearTimeout(timer); if (askBox) askBox.remove(); askBox = null; }
        function answer(value) {
            try { localStorage.setItem('ls-answered', String(id)); } catch (e) {}
            askBox.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
            post(base + 'respond.php', {id: id, answer: value, csrf: C.csrf}).then(function (d) {
                if (d && d.error) {
                    askBox.querySelector('.ls-ask-msg').textContent = d.error;
                    setTimeout(close, 2500);
                    return;
                }
                close();
                if (value === 'accept' && d && d.session) { C.session = d.session; S = null; claim(); startSession(); }
            }).catch(close);
        }
        askBox.querySelector('.ls-btn-ok').onclick = function () { answer('accept'); };
        askBox.querySelector('.ls-btn-no').onclick = function () { answer('reject'); };
    }
    // Answered in another window (the app or another tab): close this one's request box too.
    window.addEventListener('storage', function (e) {
        if (e.key === 'ls-answered' && askBox && String(shown) === e.newValue) { askBox.remove(); askBox = null; }
    });
    if (C.idle) {
        setTimeout(ping, 2000);
        setInterval(ping, (C.idle.every || 20) * 1000);
        document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') ping(); });
    }

    /* ---------- 2. the running session ---------- */
    // A short CSS path to an element (from the nearest unique id), so the other screen finds the
    // same element even with a different window size.
    function pathOf(node) {
        var parts = [];
        while (node && node.nodeType === 1 && node !== document.body && node !== document.documentElement && parts.length < 14) {
            if (node.id && /^[A-Za-z][\w-]*$/.test(node.id) && document.querySelectorAll('#' + node.id).length === 1) {
                parts.unshift('#' + node.id);
                return parts.join('>');
            }
            var index = 1, sibling = node;
            while ((sibling = sibling.previousElementSibling)) if (sibling.tagName === node.tagName) index++;
            parts.unshift(node.tagName.toLowerCase() + ':nth-of-type(' + index + ')');
            node = node.parentElement;
        }
        parts.unshift('body');
        return parts.join('>');
    }
    function spot(target, clientX, clientY) {
        if (!target || target.closest && target.closest('.ls-ui')) return null;
        var rect = target.getBoundingClientRect();
        return {
            p: pathOf(target),
            x: rect.width ? Math.round((clientX - rect.left) / rect.width * 1000) / 1000 : 0,
            y: rect.height ? Math.round((clientY - rect.top) / rect.height * 1000) / 1000 : 0
        };
    }
    function place(s) {
        var node = null;
        try { node = document.querySelector(s.p); } catch (e) {}
        if (!node) return null;
        var rect = node.getBoundingClientRect();
        if (!rect.width && !rect.height) return null;
        return {x: rect.left + s.x * rect.width, y: rect.top + s.y * rect.height};
    }
    function here() { return location.pathname + location.search; }

    var S, bar, ptr, edge, mouse = null, clicks = [], seenClicks = {}, firstReply = true, timer = null, ending = false;

    function startSession() {
        S = C.session;
        if (!S || bar) return;
        if (!owns()) { waitTurn(); return; } // another window has this session
        claim();
        addStyle();
        var agent = S.side === 'agent';
        bar = el('div', 'ls-ui ls-bar',
            '<span class="ls-dot"></span><strong>Live Support</strong>'
            + (agent ? '<span>· helping ' + esc(S.other) + (S.company ? ' (' + esc(S.company) + ')' : '') + '</span>' : '<span>is connected</span>')
            + '<span class="ls-where"></span>'
            + (agent ? '<button type="button" class="ls-btn ls-btn-view"><i class="fas fa-desktop mr-1"></i>User\'s window</button>' : '')
            + '<button type="button" class="ls-btn ls-btn-end">End</button>');
        ptr = el('div', 'ls-ui ls-ptr',
            '<svg width="20" height="22" viewBox="0 0 20 22"><path d="M2 1l15 11-6.5 1.2L14 20l-3 1.3-3.4-6.9L2 18z" fill="#e8590c" stroke="#fff" stroke-width="1.5"/></svg>'
            + '<span>' + esc(agent ? S.other : 'Live Support') + '</span>');
        edge = el('div', 'ls-ui ls-edge');
        document.body.appendChild(bar);
        document.body.appendChild(ptr);
        document.body.appendChild(edge);
        bar.querySelector('.ls-btn-end').onclick = endSession;
        if (agent) bar.querySelector('.ls-btn-view').onclick = viewToggle;
        if (listening) { if (agent) { try { if (sessionStorage.getItem('ls-view-' + S.id) !== '0') viewOpen(); } catch (e) { viewOpen(); } } tick(); return; }
        listening = true;

        document.addEventListener('mousemove', function (e) { mouse = {x: e.clientX, y: e.clientY}; active(); }, {passive: true});
        // Typing and keys: the other side sees them within a moment (the rounds speed up).
        document.addEventListener('keydown', function () { active(); }, true);
        document.addEventListener('input', function () { active(); }, true);
        document.documentElement.addEventListener('mouseleave', function () { mouse = null; });
        document.addEventListener('click', function (e) {
            var s = spot(e.target, e.clientX, e.clientY);
            if (!s) return;
            s.n = Date.now() * 10 + Math.floor(Math.random() * 10);
            s.at = Date.now();
            clicks.push(s);
            // The user's click, as Support's copy of this window knows it (element number).
            if (S.side === 'client' && LV.on) { var lc = lsiSpot(e.target, e.clientX, e.clientY); if (lc) { lc.n = s.n; lc.at = s.at; lclicks.push(lc); } }
            lastAct = Date.now();
            soon(); // the other side sees the click at once, not at the next round
        }, true);
        document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') soon(); });
        // The agent works in the user's window from the start (remote control); closing it shows the
        // agent's own page, and it stays closed until opened again.
        if (agent) { try { if (sessionStorage.getItem('ls-view-' + S.id) !== '0') viewOpen(); } catch (e) { viewOpen(); } }
        window.addEventListener('resize', function () { if (LV.on) { LV.dirty = true; lvSoon(); } });
        startKeepAlive();
        tick();
    }

    var listening = false;
    // A tab in the background: Chrome slows its timers to about once a minute after a few minutes, and
    // the other side would see "connection lost". A small worker (not slowed) keeps the rounds going.
    var keepAlive = null;
    function startKeepAlive() {
        if (keepAlive || !window.Worker || !window.Blob) return;
        try {
            var url = URL.createObjectURL(new Blob(['setInterval(function(){postMessage(1)},4000);'], {type: 'text/javascript'}));
            keepAlive = new Worker(url);
            keepAlive.onmessage = function () { if (document.visibilityState !== 'visible' && bar && !busy && !ending) tick(); };
        } catch (e) { keepAlive = null; }
    }
    // Another window took the session over: this one goes quiet (the session keeps running there).
    function yieldTab() {
        clearTimeout(timer);
        lvWanted(false);
        viewClose();
        [bar, ptr, edge, VIEW.panel].forEach(function (n) { if (n) n.remove(); });
        bar = ptr = edge = null;
        VIEW.panel = VIEW.frame = VIEW.ptr = null;
        waitTurn();
    }
    // One request at a time; a click or a scroll asks for the next one at once (soon), so the other
    // side sees it within a moment instead of at the next round.
    var busy = false, again = false, scrollTimer = null, tickAt = 0;
    // Smooth: while either side moves the mouse, types or scrolls, the rounds run fast (about 8 a
    // second); when both are still they slow down again (no extra load while nobody does anything).
    var lastAct = 0, otherAct = 0, lastSoon = 0, otherSig = '', lclicks = [];
    function active() {
        var now = Date.now();
        lastAct = now;
        if (now - lastSoon > 90) { lastSoon = now; soon(); }
    }
    function roundGap() {
        if (document.visibilityState !== 'visible') return 4000;
        var now = Date.now();
        return (now - lastAct < 4000 || now - otherAct < 4000) ? 110 : 350;
    }
    // An element of this page under a point, by the number Support's copy of it knows (data-lsi).
    function lsiSpot(target, x, y) {
        var node = target, id = 0;
        while (node && node.nodeType === 1 && !(id = LSI.ids.get(node) || 0)) node = node.parentElement;
        if (!id || LSI.map.get(id) !== node) return null;
        var r = node.getBoundingClientRect();
        return {id: id, fx: r.width ? Math.round((x - r.left) / r.width * 1000) / 1000 : 0.5, fy: r.height ? Math.round((y - r.top) / r.height * 1000) / 1000 : 0.5, pg: LSI.pg};
    }
    // Watchdog: a round or the picture that has not moved for a while is started again, whatever
    // stopped it (a request the browser never finished, a timer the browser dropped …).
    setInterval(function () {
        if (ending || !bar) return;
        var now = Date.now();
        if (tickAt && now - tickAt > 25000) { busy = false; tick(); }
        if (VIEW.open && VIEW.pollAt && now - VIEW.pollAt > 20000) viewPoll();
        if (LV.sending && LV.sendAt && now - LV.sendAt > 30000) { LV.sending = false; LV.headSent = ''; LV.lastHtml = ''; LV.dirty = true; lvSoon(); }
    }, 5000);
    function soon() {
        if (ending || !bar) return;
        if (busy) { again = true; return; }
        tick();
    }
    window.addEventListener('scroll', function () {
        lastAct = Date.now();
        if (LV.on) { LV.dirty = true; lvSoon(); }
        if (scrollTimer) return;
        scrollTimer = setTimeout(function () { scrollTimer = null; soon(); }, 120);
    }, {passive: true});
    function tick() {
        clearTimeout(timer);
        if (ending || !bar || busy) return;
        if (!owns()) { yieldTab(); return; }
        claim();
        var visible = document.visibilityState === 'visible';
        var now = Date.now();
        clicks = clicks.filter(function (c) { return now - c.at < 3000; }); // a click is shown once, then dropped
        var pointer = null;
        if (visible && mouse) {
            var target = document.elementFromPoint(mouse.x, mouse.y);
            pointer = spot(target, mouse.x, mouse.y);
        }
        var body = {s: S.id, side: S.side, t: S.t, visible: visible ? 1 : 0, state: {
            url: here(), title: document.title.replace(/\s*[|\-–]\s*You2.*$/i, ''), ptr: pointer, sy: scrollRatio(), lv: VIEW.open ? 1 : 0, br: S.br === undefined ? -1 : S.br,
            clicks: clicks.map(function (c) { return {n: c.n, p: c.p, x: c.x, y: c.y}; })
        }};
        if (S.side === 'client' && LV.on) {
            // Support sees this window as a copy: the pointer and clicks by element number on it.
            lclicks = lclicks.filter(function (c) { return now - c.at < 3000; });
            body.state.lp = visible && mouse ? lsiSpot(document.elementFromPoint(mouse.x, mouse.y), mouse.x, mouse.y) : null;
            body.state.lc = lclicks.map(function (c) { return {n: c.n, id: c.id, fx: c.fx, fy: c.fy, pg: c.pg}; });
        }
        if (S.side === 'agent') {
            // Remote control: working in the user's window, the pointer on it, the commands not yet old.
            RC.cmds = RC.cmds.filter(function (c) { return now - c.at < 10000; });
            body.state.rm = VIEW.open ? 1 : 0;
            body.state.rp = VIEW.open ? RC.rp : null;
            body.state.cmds = RC.cmds.map(function (c) { return {n: c.n, k: c.k, id: c.id, pg: c.pg, v: c.v, fx: c.fx, fy: c.fy, i: c.i, dx: c.dx, dy: c.dy, sh: c.sh}; });
        }
        lvTick();
        busy = true;
        again = false;
        tickAt = Date.now();
        fetchT(base + 'sync.php', {method: 'POST', credentials: 'same-origin', cache: 'no-store', body: JSON.stringify(body), headers: {'Content-Type': 'application/json'}}, 9000)
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) { if (d && bar) show(d); })
            .catch(function () {})
            .then(function () {
                busy = false;
                if (ending || !bar) return;
                // Visible: fast while someone is active, about 3 a second when still; hidden: slow.
                timer = setTimeout(tick, again ? 0 : roundGap());
            });
    }

    function maxScroll() { return Math.max(1, document.documentElement.scrollHeight - window.innerHeight); }
    function scrollRatio() { return Math.round(window.scrollY / maxScroll() * 1000) / 1000; }
    // A page to follow the other side to. A link that does something (delete, approve, pay …) is
    // opened without its action part, so the action never runs a second time.
    function followUrl(url) {
        if (!url || url.charAt(0) !== '/' || url.charAt(1) === '/') return null;
        var q = url.indexOf('?'), path = q < 0 ? url : url.slice(0, q);
        if (/(logout|delete|remove|destroy)/i.test(path)) return null;
        if (q >= 0 && /[?&][^=&]*(action|delete|del|remove|approve|reject|cancel|confirm|toggle|post|pay|restore|mark|status|send|void)[^=&]*=/i.test(url.slice(q))) return path;
        return url;
    }
    var navigating = false;

    /* ---------- Live View: the user's page, live, for the agent ---------- */
    // User's side: while the agent watches, a picture of the page content (with what is typed, the
    // lines added by a scan …) is sent when something changed, at most once a second. Long option
    // lists are cut to the chosen option; scripts, hidden fields and passwords are never sent.
    var LV = {on: false, dirty: true, last: 0, sending: false, observer: null, head: '', headSent: '', lastHtml: ''};
    // The whole window (menu, header, pop-ups) is sent, so Support sees and works in all of it.
    function lvRoot() { return document.body; }
    // Every element sent gets a number (data-lsi); Support's clicks and typing name an element by it.
    var LSI = {next: 1, ids: new WeakMap(), map: new Map(), pg: Date.now().toString(36) + Math.random().toString(36).slice(2, 6)};
    function lsiOf(node) {
        var id = LSI.ids.get(node);
        if (!id) { id = LSI.next++; LSI.ids.set(node, id); }
        LSI.map.set(id, node);
        return id;
    }
    function lvDirty(e) { if (!e || !e.target || !e.target.closest || !e.target.closest('.ls-ui')) { LV.dirty = true; lvSoon(); } }
    // A change is sent within a moment (not at the next round): typing, a scan, a line added …
    var lvSoonTimer = null;
    function lvSoon() {
        if (lvSoonTimer) return;
        lvSoonTimer = setTimeout(function () { lvSoonTimer = null; lvTick(); if (LV.dirty) lvSoon(); }, 60);
    }
    function lvWanted(on) {
        if (on === LV.on) return;
        LV.on = on;
        if (on) {
            LV.dirty = true;
            LV.headSent = '';
            try {
                LV.observer = new MutationObserver(function (list) {
                    for (var i = 0; i < list.length; i++) {
                        var t = list[i].target;
                        var node = t.nodeType === 1 ? t : t.parentElement;
                        if (!node || !node.closest || !node.closest('.ls-ui')) { LV.dirty = true; lvSoon(); return; }
                    }
                });
                LV.observer.observe(lvRoot(), {subtree: true, childList: true, attributes: true, characterData: true});
            } catch (e) {}
            document.addEventListener('input', lvDirty, true);
            document.addEventListener('change', lvDirty, true);
        } else {
            if (LV.observer) LV.observer.disconnect();
            LV.observer = null;
            document.removeEventListener('input', lvDirty, true);
            document.removeEventListener('change', lvDirty, true);
        }
    }
    var VOID = {AREA: 1, BASE: 1, BR: 1, COL: 1, EMBED: 1, HR: 1, IMG: 1, INPUT: 1, LINK: 1, META: 1, SOURCE: 1, TRACK: 1, WBR: 1};
    var SKIP = {SCRIPT: 1, NOSCRIPT: 1, IFRAME: 1, TEMPLATE: 1, OBJECT: 1, EMBED: 1, LINK: 1, META: 1, BASE: 1};
    function attr(value) { return String(value).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;'); }
    function text(value) { return String(value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }
    function serialize(node, out) {
        if (node.nodeType === 3) { out.push(text(node.nodeValue)); return; }
        if (node.nodeType !== 1) return;
        var tag = node.tagName.toUpperCase();
        if (SKIP[tag] || (node.classList && node.classList.contains('ls-ui'))) return;
        if (tag === 'INPUT' && String(node.type).toLowerCase() === 'hidden') return;
        if (tag === 'CANVAS') { out.push('<div style="width:' + node.offsetWidth + 'px;height:' + node.offsetHeight + 'px;background:#f1f3f5"></div>'); return; }
        if (node.namespaceURI === 'http://www.w3.org/2000/svg') { out.push(node.outerHTML.replace(/\son\w+\s*=\s*("[^"]*"|'[^']*')/gi, '').replace(/^<svg/i, '<svg data-lsi="' + lsiOf(node) + '"')); return; }
        var name = tag.toLowerCase();
        out.push('<' + name + ' data-lsi="' + lsiOf(node) + '"');
        for (var i = 0; i < node.attributes.length; i++) {
            var a = node.attributes[i], an = a.name.toLowerCase();
            if (an.indexOf('on') === 0 || an === 'value' || an === 'checked' || an === 'selected' || an === 'autofocus' || an === 'data-lsi') continue;
            out.push(' ' + an + '="' + attr(a.value) + '"');
        }
        if (tag === 'INPUT') {
            var type = String(node.type).toLowerCase();
            if (type === 'checkbox' || type === 'radio') { if (node.checked) out.push(' checked'); }
            else out.push(' value="' + attr(type === 'password' ? (node.value ? '••••••' : '') : node.value) + '"');
        }
        out.push('>');
        if (VOID[tag]) return;
        if (tag === 'TEXTAREA') out.push(text(node.value));
        else if (tag === 'SELECT') {
            // The options too (Support picks one from them); a very long list: the chosen one and the first 300.
            [].forEach.call(node.options, function (o, i) { if (o.selected || i < 300) out.push('<option data-i="' + i + '"' + (o.selected ? ' selected' : '') + '>' + text(o.text) + '</option>'); });
        } else {
            for (var c = node.firstChild; c; c = c.nextSibling) serialize(c, out);
        }
        out.push('</' + name + '>');
    }
    function lvHead() {
        var parts = [];
        [].forEach.call(document.querySelectorAll('link[rel~="stylesheet"][href], style'), function (n) {
            if (n.closest && n.closest('.ls-ui')) return;
            if (n.tagName === 'LINK') parts.push('<link rel="stylesheet" href="' + attr(n.href) + '">');
            else parts.push('<style>' + n.textContent + '</style>');
        });
        return parts.join('');
    }
    function lvTick() {
        if (!LV.on || !LV.dirty || LV.sending || Date.now() - LV.last < 100 || document.visibilityState !== 'visible') return;
        LV.dirty = false;
        LV.last = Date.now();
        var root = lvRoot(), out = [], payload;
        try {
            LSI.map = new Map();
            for (var ch = root.firstChild; ch; ch = ch.nextSibling) serialize(ch, out);
            var fo = document.activeElement && document.activeElement !== document.body ? (LSI.ids.get(document.activeElement) || 0) : 0;
            payload = {s: S.id, t: S.t, html: out.join(''), w: window.innerWidth, vw: window.innerWidth, vh: window.innerHeight, spx: Math.round(window.scrollY),
                sy: scrollRatio(), bc: document.body.className, fo: fo, pg: LSI.pg, url: here(), title: document.title};
            if (payload.html.length > 4500000) payload.html = '<div style="padding:30px;font:16px Arial">This page is too large to show live.</div>';
            payload.side = S.side;
            var head = lvHead();
            // Nothing changed on screen (only invisible changes): nothing to send.
            var sig = payload.spx + '|' + payload.vw + 'x' + payload.vh + '|' + payload.fo + '|' + payload.bc;
            if (payload.html === LV.lastHtml && head === LV.headSent && sig === LV.lastSig) return;
            LV.lastHtml = payload.html;
            LV.lastSig = sig;
            if (head !== LV.headSent) { payload.head = head; LV.headSent = head; }
        } catch (e) { return; }
        LV.sending = true;
        LV.sendAt = Date.now();
        lvPost(JSON.stringify(payload))
            .catch(function () { LV.headSent = ''; LV.lastHtml = ''; LV.dirty = true; })
            .then(function () { LV.sending = false; if (LV.dirty) lvSoon(); });
    }

    // The picture is gzip-compressed when the browser can (the whole page, a few times a second).
    function lvPost(json) {
        var send = function (body, gz) {
            var headers = {'Content-Type': 'application/json'};
            if (gz) headers['X-LS-Gzip'] = '1';
            return fetchT(base + 'view.php', {method: 'POST', credentials: 'same-origin', cache: 'no-store', body: body, headers: headers}, 20000);
        };
        if (!window.CompressionStream || !window.Response) return send(json, false);
        try {
            var stream = new Blob([json]).stream().pipeThrough(new CompressionStream('gzip'));
            return new Response(stream).blob().then(function (blob) { return send(blob, true); }, function () { return send(json, false); });
        } catch (e) { return send(json, false); }
    }

    // "User's screen" (agent) / "Support's screen" (user): a panel with the other side's picture,
    // refreshed a few times a second.
    // It is shown in a sandboxed frame (no scripts run there) and scaled to fit the panel.
    var VIEW = {open: false, panel: null, frame: null, version: '', head: null, hh: '', data: null, timer: null, got: 0, scale: 1};
    function viewToggle() { VIEW.open ? viewClose(true) : viewOpen(true); }
    // Agent: the user's window, full screen and live; a click, typing or the wheel on it is done on
    // the user's own page (remote control). The user sees it happen in their window.
    function viewOpen(byUser) {
        if (S.side !== 'agent') return;
        VIEW.open = true;
        if (byUser === true) { try { sessionStorage.removeItem('ls-view-' + S.id); } catch (e) {} }
        if (!VIEW.panel) {
            VIEW.panel = el('div', 'ls-ui ls-view ls-remote',
                '<div class="ls-view-head"><i class="fas fa-desktop"></i><strong>' + esc(S.other) + '\'s window</strong><span class="ls-view-state">connecting…</span>'
                + '<span style="margin-left:auto;opacity:.75;font-size:12px">Click and type here: it happens on ' + esc(S.other) + '\'s screen</span>'
                + '<button type="button" class="ls-view-btn ls-view-print" title="Print this page on your own printer" style="margin-left:10px;font-size:13px"><i class="fas fa-print"></i> Print here</button>'
                + '<button type="button" class="ls-view-btn ls-view-x" title="Hide (your own page)" style="margin-left:6px">&times;</button></div>'
                + '<div class="ls-view-body"><iframe sandbox="allow-same-origin allow-modals" title="User\'s window"></iframe><div class="ls-cover" tabindex="0"></div><textarea class="ls-kbd" autocomplete="off" spellcheck="false"></textarea></div>');
            document.body.appendChild(VIEW.panel);
            VIEW.frame = VIEW.panel.querySelector('iframe');
            VIEW.panel.querySelector('.ls-view-x').onclick = function () { viewClose(true); };
            // The user's page as shown here, on Support's own printer (or saved as PDF).
            VIEW.panel.querySelector('.ls-view-print').onclick = function () { try { VIEW.frame.contentWindow.focus(); VIEW.frame.contentWindow.print(); } catch (e) {} };
            window.addEventListener('resize', viewFit);
            remoteWire();
        }
        VIEW.panel.style.display = 'flex';
        viewPoll();
        soon();
    }
    function viewClose(byUser) {
        VIEW.open = false;
        if (byUser === true) { try { sessionStorage.setItem('ls-view-' + S.id, '0'); } catch (e) {} }
        clearTimeout(VIEW.timer);
        if (VIEW.panel) VIEW.panel.style.display = 'none';
        if (S && bar) soon();
    }
    function viewPoll() {
        clearTimeout(VIEW.timer);
        if (!VIEW.open || ending) return;
        VIEW.pollAt = Date.now();
        fetchT(base + 'view.php?s=' + S.id + '&side=' + S.side + '&t=' + encodeURIComponent(S.t) + '&v=' + encodeURIComponent(VIEW.version) + '&hh=' + encodeURIComponent(VIEW.hh), {credentials: 'same-origin', cache: 'no-store'}, 10000)
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (!d || d.ended) return;
                if (d.html !== undefined) { VIEW.version = d.v; VIEW.got = Date.now() - (d.age || 0) * 1000; viewRender(d); }
                viewState();
            })
            .catch(function () {})
            .then(function () { if (VIEW.open && !ending) VIEW.timer = setTimeout(viewPoll, document.visibilityState === 'visible' ? 120 : 3000); });
    }
    function viewState() {
        var box = VIEW.panel && VIEW.panel.querySelector('.ls-view-state');
        if (!box) return;
        if (!VIEW.got) { box.textContent = 'waiting for the screen…'; return; }
        var s = Math.round((Date.now() - VIEW.got) / 1000);
        box.textContent = s <= 3 ? '● live' : 'last change ' + s + ' s ago';
    }
    function viewRender(d) {
        VIEW.data = d;
        var frame = VIEW.frame, doc = null;
        try { doc = frame.contentDocument; } catch (e) {}
        var fresh = !doc || !doc.body || !doc.body.classList.contains('ls-mirror') || (d.head && d.head !== VIEW.head);
        if (d.head !== undefined) { VIEW.head = d.head; VIEW.hh = d.hh || ''; }
        var focusCss = d.fo ? '[data-lsi="' + d.fo + '"]{outline:2px solid #e8590c!important;outline-offset:1px}' : '';
        if (fresh) {
            frame.onload = function () { viewScroll(); };
            frame.srcdoc = '<!doctype html><html><head><meta charset="utf-8"><base href="' + attr(location.origin + (d.url || '/')) + '">' + (VIEW.head || '')
                + '<style>*{caret-color:transparent}html{scroll-behavior:auto!important}</style><style id="ls-focus">' + focusCss + '</style></head>'
                + '<body class="' + attr((d.bc || '') + ' ls-mirror') + '">' + d.html + '</body></html>';
        } else {
            doc.body.className = (d.bc || '') + ' ls-mirror';
            doc.body.innerHTML = d.html;
            var fs = doc.getElementById('ls-focus');
            if (fs) fs.textContent = focusCss;
            viewScroll();
        }
        viewFit();
    }
    // The user's window at its own size (vw × vh), scaled to fit the agent's screen.
    function viewFit() {
        if (!VIEW.frame || !VIEW.data) return;
        var box = VIEW.panel.querySelector('.ls-view-body');
        var w = VIEW.data.vw || VIEW.data.w || 1200, h = VIEW.data.vh || 800;
        var scale = Math.min(box.clientWidth / w, box.clientHeight / h, 1.5);
        VIEW.scale = scale;
        VIEW.frame.style.width = w + 'px';
        VIEW.frame.style.height = h + 'px';
        var left = Math.max(0, (box.clientWidth - w * scale) / 2), top = Math.max(0, (box.clientHeight - h * scale) / 2);
        VIEW.frame.style.left = left + 'px';
        VIEW.frame.style.top = top + 'px';
        VIEW.frame.style.transform = 'scale(' + scale + ')';
    }
    function viewScroll() {
        try {
            var doc = VIEW.frame.contentDocument, root = doc.scrollingElement || doc.documentElement;
            root.scrollTop = VIEW.data.spx !== undefined ? VIEW.data.spx : Math.round((VIEW.data.sy || 0) * Math.max(0, root.scrollHeight - root.clientHeight));
        } catch (e) {}
    }

    /* ---------- Remote control ---------- */
    // Agent: what the mouse and keys do on the user's window becomes commands (cmds), sent with the next
    // round at once; the agent's pointer (rp) shows on the user's screen.
    var RC = {cmds: [], rp: null, seq: 0, wheel: null, wheelTimer: null, pick: null};
    function rcSend(cmd) {
        if (!VIEW.data) return;
        cmd.n = Date.now() * 100 + (RC.seq++ % 100);
        cmd.pg = VIEW.data.pg || '';
        cmd.at = Date.now();
        RC.cmds.push(cmd);
        soon();
    }
    // The element of the user's page under a point of the cover, and where on it (0–1).
    function rcHit(clientX, clientY) {
        var doc = null;
        try { doc = VIEW.frame.contentDocument; } catch (e) {}
        if (!doc) return null;
        var rect = VIEW.frame.getBoundingClientRect();
        var x = (clientX - rect.left) / VIEW.scale, y = (clientY - rect.top) / VIEW.scale;
        var node = doc.elementFromPoint(x, y);
        while (node && node.nodeType === 1 && !node.hasAttribute('data-lsi')) node = node.parentElement;
        if (!node || node.nodeType !== 1) return null;
        var r = node.getBoundingClientRect();
        return {node: node, id: parseInt(node.getAttribute('data-lsi'), 10), fx: r.width ? (x - r.left) / r.width : 0.5, fy: r.height ? (y - r.top) / r.height : 0.5, x: x, y: y};
    }
    function rcPickClose() { if (RC.pick) { RC.pick.remove(); RC.pick = null; } }
    function rcPickFile(mirrorInput) {
        var id = parseInt(mirrorInput.getAttribute('data-lsi'), 10);
        var picker = document.createElement('input');
        picker.type = 'file';
        if (mirrorInput.hasAttribute('multiple')) picker.multiple = true;
        if (mirrorInput.getAttribute('accept')) picker.accept = mirrorInput.getAttribute('accept');
        picker.onchange = function () {
            var files = [].slice.call(picker.files || []);
            if (!files.length) return;
            var state = VIEW.panel.querySelector('.ls-view-state');
            if (state) state.textContent = 'sending file…';
            Promise.all(files.map(function (file) {
                return fetch(base + 'file.php?s=' + S.id + '&t=' + encodeURIComponent(S.t), {method: 'POST', credentials: 'same-origin', body: file,
                    headers: {'X-LS-Name': encodeURIComponent(file.name), 'X-LS-Type': file.type || 'application/octet-stream'}}).then(function (r) { return r.json(); });
            })).then(function (list) {
                var bad = list.filter(function (x) { return !x || !x.f; });
                if (bad.length) { toast((bad[0] && bad[0].error) || 'The file could not be sent.'); return; }
                rcSend({k: 'file', id: id, v: JSON.stringify(list.map(function (x) { return {f: x.f, n: x.name, t: x.type}; }))});
            }).catch(function () { toast('The file could not be sent.'); });
        };
        picker.click();
    }
    function remoteWire() {
        var cover = VIEW.panel.querySelector('.ls-cover'), kbd = VIEW.panel.querySelector('.ls-kbd');
        var focusKbd = function () { try { kbd.focus({preventScroll: true}); } catch (e) { kbd.focus(); } };
        cover.addEventListener('mousemove', function (e) {
            var hit = rcHit(e.clientX, e.clientY);
            RC.rp = hit ? {id: hit.id, fx: Math.round(hit.fx * 1000) / 1000, fy: Math.round(hit.fy * 1000) / 1000, pg: (VIEW.data && VIEW.data.pg) || ''} : null;
            active(); // the user sees Support's pointer move at once
        });
        cover.addEventListener('mouseleave', function () { RC.rp = null; });
        cover.addEventListener('mousedown', function (e) { e.preventDefault(); focusKbd(); });
        cover.addEventListener('click', function (e) {
            e.preventDefault();
            rcPickClose();
            focusKbd();
            var hit = rcHit(e.clientX, e.clientY);
            if (!hit) return;
            // An upload field: the file is picked here, on Support's computer, and put in the field there.
            var fileInput = hit.node.closest('input[type=file]');
            if (!fileInput && hit.node.closest('label[for]')) {
                var forId = hit.node.closest('label[for]').getAttribute('for');
                var labelled = forId ? hit.node.ownerDocument.getElementById(forId) : null;
                if (labelled && labelled.matches('input[type=file]')) fileInput = labelled;
            }
            if (fileInput) { rcPickFile(fileInput); return; }
            // A list (select): its options open here; the one picked is chosen on the user's page.
            var sel = hit.node.closest('select');
            if (sel) {
                var pick = el('div', 'ls-pick');
                [].forEach.call(sel.querySelectorAll('option'), function (o) {
                    var item = el('div', o.selected ? 'on' : '', esc(o.textContent));
                    item.onclick = function (ev) { ev.stopPropagation(); rcSend({k: 'select', id: parseInt(sel.getAttribute('data-lsi'), 10), i: parseInt(o.getAttribute('data-i'), 10) || 0}); rcPickClose(); focusKbd(); };
                    pick.appendChild(item);
                });
                var body = VIEW.panel.querySelector('.ls-view-body'), br = body.getBoundingClientRect();
                pick.style.left = Math.min(e.clientX - br.left, br.width - 200) + 'px';
                pick.style.top = Math.min(e.clientY - br.top, br.height - 330) + 'px';
                body.appendChild(pick);
                RC.pick = pick;
                return;
            }
            rcSend({k: 'click', id: hit.id, fx: Math.round(hit.fx * 1000) / 1000, fy: Math.round(hit.fy * 1000) / 1000});
        });
        cover.addEventListener('wheel', function (e) {
            e.preventDefault();
            var hit = rcHit(e.clientX, e.clientY);
            if (!RC.wheel) RC.wheel = {id: hit ? hit.id : 0, dx: 0, dy: 0};
            RC.wheel.dx += e.deltaX;
            RC.wheel.dy += e.deltaY * (e.deltaMode === 1 ? 40 : 1);
            if (!RC.wheelTimer) RC.wheelTimer = setTimeout(function () {
                RC.wheelTimer = null;
                var w = RC.wheel;
                RC.wheel = null;
                if (w) rcSend({k: 'wheel', id: w.id, dx: Math.round(w.dx), dy: Math.round(w.dy)});
            }, 90);
        }, {passive: false});
        // Keys: letters (Bangla too) through the hidden box's text; the other keys by name.
        var KEYS = {Backspace: 1, Delete: 1, Enter: 1, Tab: 1, Escape: 1, ArrowUp: 1, ArrowDown: 1, ArrowLeft: 1, ArrowRight: 1, Home: 1, End: 1};
        kbd.addEventListener('keydown', function (e) {
            if (KEYS[e.key]) { e.preventDefault(); rcSend({k: 'key', v: e.key, sh: e.shiftKey ? 1 : 0}); return; }
            if ((e.ctrlKey || e.metaKey) && (e.key === 'a' || e.key === 'A')) { e.preventDefault(); rcSend({k: 'key', v: 'SelectAll'}); }
        });
        kbd.addEventListener('input', function () {
            lastAct = Date.now();
            if (kbd.value !== '') { rcSend({k: 'text', v: kbd.value}); kbd.value = ''; }
        });
    }

    // User: Support's commands done on this page (each once), and Support's pointer shown on it.
    var RX = {last: 0};
    try { RX.last = parseFloat(sessionStorage.getItem('ls-cmd-' + (C.session ? C.session.id : 0))) || 0; } catch (e) {}
    function rxNode(cmd) {
        if (cmd.pg && cmd.pg !== LSI.pg) return null; // made on a page that is no longer open
        var node = LSI.map.get(cmd.id);
        return node && node.isConnected ? node : null;
    }
    function rxKeyEvent(target, type, key) {
        var codes = {Enter: 13, Tab: 9, Escape: 27, Backspace: 8, Delete: 46, ArrowUp: 38, ArrowDown: 40, ArrowLeft: 37, ArrowRight: 39, Home: 36, End: 35};
        var ev = new KeyboardEvent(type, {key: key, code: key, bubbles: true, cancelable: true});
        var code = codes[key] || (key.length === 1 ? key.toUpperCase().charCodeAt(0) : 0);
        try { Object.defineProperty(ev, 'keyCode', {get: function () { return code; }}); Object.defineProperty(ev, 'which', {get: function () { return code; }}); } catch (e) {}
        return target.dispatchEvent(ev);
    }
    function rxEditable(node) {
        if (!node) return false;
        if (node.isContentEditable) return true;
        if (node.tagName === 'TEXTAREA') return true;
        return node.tagName === 'INPUT' && !/^(checkbox|radio|button|submit|reset|file|image|hidden|range|color)$/i.test(node.type || '');
    }
    function rxInsert(node, value) {
        if (!rxEditable(node)) return;
        var ok = false;
        try { ok = document.execCommand('insertText', false, value); } catch (e) {}
        if (!ok) {
            try {
                var start = node.selectionStart, end = node.selectionEnd;
                if (typeof start === 'number') node.setRangeText(value, start, end, 'end');
                else node.value = (node.value || '') + value;
            } catch (e) { node.value = (node.value || '') + value; }
            node.dispatchEvent(new Event('input', {bubbles: true}));
        }
    }
    function rxFocusables() {
        return [].filter.call(document.querySelectorAll('input,select,textarea,button,a[href],[tabindex]:not([tabindex="-1"])'), function (n) {
            return !n.disabled && n.offsetParent !== null && !(n.closest && n.closest('.ls-ui')) && n.type !== 'hidden';
        });
    }
    function rxRun(cmd) {
        var active = document.activeElement && document.activeElement !== document.body ? document.activeElement : null;
        if (cmd.k === 'click') {
            var node = rxNode(cmd);
            if (!node) return;
            var r = node.getBoundingClientRect();
            if (r.bottom < 0 || r.top > window.innerHeight) node.scrollIntoView({block: 'center'});
            r = node.getBoundingClientRect();
            var opts = {bubbles: true, cancelable: true, view: window, clientX: r.left + cmd.fx * r.width, clientY: r.top + cmd.fy * r.height, button: 0};
            try { node.dispatchEvent(new PointerEvent('pointerdown', opts)); } catch (e) {}
            node.dispatchEvent(new MouseEvent('mousedown', opts));
            if (typeof node.focus === 'function' && /^(INPUT|TEXTAREA|SELECT|BUTTON|A)$/.test(node.tagName)) node.focus();
            try { node.dispatchEvent(new PointerEvent('pointerup', opts)); } catch (e) {}
            node.dispatchEvent(new MouseEvent('mouseup', opts));
            if (node.isConnected) node.click();
            ring(opts.clientX, opts.clientY);
        } else if (cmd.k === 'select') {
            var sel = rxNode(cmd);
            if (!sel || sel.tagName !== 'SELECT' || !sel.options[cmd.i]) return;
            sel.selectedIndex = cmd.i;
            sel.dispatchEvent(new Event('input', {bubbles: true}));
            sel.dispatchEvent(new Event('change', {bubbles: true}));
        } else if (cmd.k === 'file') {
            // Files Support picked: fetched and put in the upload field, as if chosen here.
            var input = rxNode(cmd), list = [];
            try { list = JSON.parse(cmd.v || '[]'); } catch (e) {}
            if (!input || input.type !== 'file' || !list.length || !window.DataTransfer) return;
            Promise.all(list.map(function (x) {
                return fetch(base + 'file.php?s=' + S.id + '&t=' + encodeURIComponent(S.t) + '&f=' + encodeURIComponent(x.f), {credentials: 'same-origin'})
                    .then(function (r) { return r.blob(); }).then(function (blob) { return new File([blob], x.n || 'file', {type: x.t || blob.type}); });
            })).then(function (files) {
                var dt = new DataTransfer();
                files.forEach(function (f) { dt.items.add(f); });
                input.files = dt.files;
                input.dispatchEvent(new Event('input', {bubbles: true}));
                input.dispatchEvent(new Event('change', {bubbles: true}));
            }).catch(function () {});
        } else if (cmd.k === 'wheel') {
            var target = rxNode(cmd), box = target;
            while (box && box !== document.body && box !== document.documentElement) {
                var st = getComputedStyle(box);
                if (/(auto|scroll)/.test(st.overflowY + st.overflowX) && (box.scrollHeight > box.clientHeight + 2 || box.scrollWidth > box.clientWidth + 2)) break;
                box = box.parentElement;
            }
            if (box && box !== document.body && box !== document.documentElement) box.scrollBy(cmd.dx, cmd.dy);
            else window.scrollBy(cmd.dx, cmd.dy);
        } else if (cmd.k === 'text') {
            if (!active) return;
            for (var i = 0; i < cmd.v.length; i++) rxKeyEvent(active, 'keydown', cmd.v.charAt(i));
            rxInsert(active, cmd.v);
            rxKeyEvent(active, 'keyup', cmd.v.charAt(cmd.v.length - 1));
        } else if (cmd.k === 'key') {
            var key = cmd.v, t = active || document.body;
            if (key === 'SelectAll') { if (rxEditable(active) && active.select) active.select(); return; }
            if (key === 'Tab') {
                var list = rxFocusables(), at = list.indexOf(active);
                var next = list[(at + (cmd.sh ? -1 : 1) + list.length) % list.length];
                if (next) next.focus();
                return;
            }
            var go = rxKeyEvent(t, 'keydown', key);
            if (go && rxEditable(active)) {
                if (key === 'Backspace') { try { document.execCommand('delete'); } catch (e) {} }
                else if (key === 'Delete') { try { document.execCommand('forwardDelete'); } catch (e) {} }
                else if (key === 'ArrowLeft' || key === 'ArrowRight' || key === 'Home' || key === 'End') {
                    try {
                        var len = (active.value || '').length, pos = active.selectionStart || 0;
                        pos = key === 'Home' ? 0 : key === 'End' ? len : Math.max(0, Math.min(len, pos + (key === 'ArrowLeft' ? -1 : 1)));
                        active.setSelectionRange(pos, pos);
                    } catch (e) {}
                } else if (key === 'Enter') {
                    if (active.tagName === 'TEXTAREA') rxInsert(active, '\n');
                    else if (active.form && typeof active.form.requestSubmit === 'function') active.form.requestSubmit();
                }
            }
            rxKeyEvent(t, 'keyup', key);
        }
    }
    /* While Support works in this window: the browser's own boxes (alert / confirm / prompt, print) are
       shown inside the page instead, so Support sees them and can press OK; a page that would open in a
       new tab opens here. Both sides can answer. Outside remote control nothing changes. */
    var DLG = {installed: false, orig: {}, bypass: null, trigger: null};
    function remoteOn() { return RX.on && Date.now() - (RX.onAt || 0) < 10000; }
    function dlgReplay(trigger) {
        if (!trigger) return;
        if (trigger.type === 'submit' && trigger.form && trigger.form.isConnected) {
            if (typeof trigger.form.requestSubmit === 'function') trigger.form.requestSubmit(trigger.submitter && trigger.submitter.isConnected ? trigger.submitter : undefined);
            else trigger.form.submit();
        } else if (trigger.el && trigger.el.isConnected) {
            trigger.el.click();
        }
    }
    function dlgShow(message, kind, done, value) {
        var wrap = document.createElement('div');
        wrap.className = 'ls-dlg';
        wrap.setAttribute('style', 'position:fixed;inset:0;z-index:19970;background:rgba(15,23,42,.45);display:flex;align-items:center;justify-content:center');
        var box = '<div style="background:#fff;border-radius:10px;box-shadow:0 18px 45px rgba(0,0,0,.35);padding:20px 22px;width:min(420px,92vw);font:15px Arial,sans-serif;color:#1f2d3d">'
            + '<div style="white-space:pre-wrap;margin-bottom:14px">' + esc(message == null ? '' : message) + '</div>'
            + (kind === 'prompt' ? '<input type="text" class="ls-dlg-input" style="width:100%;box-sizing:border-box;padding:6px 8px;margin-bottom:14px;border:1px solid #ccd;border-radius:5px">' : '')
            + '<div style="text-align:right">'
            + (kind === 'alert' ? '' : '<button type="button" class="ls-dlg-no" style="border:0;background:#eef0f3;border-radius:6px;padding:7px 16px;margin-right:6px;cursor:pointer">Cancel</button>')
            + '<button type="button" class="ls-dlg-ok" style="border:0;background:#0d6efd;color:#fff;border-radius:6px;padding:7px 18px;cursor:pointer">' + (kind === 'print' ? 'Print' : 'OK') + '</button></div></div>';
        wrap.innerHTML = box;
        document.body.appendChild(wrap);
        var input = wrap.querySelector('.ls-dlg-input');
        if (input) { input.value = value == null ? '' : String(value); input.focus(); }
        var close = function (ok) { wrap.remove(); if (done) done(ok, input ? input.value : null); };
        wrap.querySelector('.ls-dlg-ok').onclick = function () { close(true); };
        var no = wrap.querySelector('.ls-dlg-no');
        if (no) no.onclick = function () { close(false); };
        if (input) input.addEventListener('keydown', function (e) { if (e.key === 'Enter') close(true); });
    }
    function dlgInstall() {
        if (DLG.installed) return;
        DLG.installed = true;
        DLG.orig = {alert: window.alert, confirm: window.confirm, prompt: window.prompt, open: window.open, print: window.print};
        // What started a box: the click or the form sent, done again after OK (the box then says yes).
        document.addEventListener('click', function (e) { if (!(e.target.closest && e.target.closest('.ls-dlg, .ls-ui'))) DLG.trigger = {type: 'click', el: e.target}; }, true);
        document.addEventListener('submit', function (e) { DLG.trigger = {type: 'submit', form: e.target, submitter: e.submitter}; }, true);
        window.confirm = function (message) {
            if (!remoteOn()) return DLG.orig.confirm.call(window, message);
            if (DLG.bypass && DLG.bypass.kind === 'confirm') { DLG.bypass = null; return true; }
            var trigger = DLG.trigger;
            dlgShow(message, 'confirm', function (ok) {
                if (!ok) return;
                DLG.bypass = {kind: 'confirm'};
                dlgReplay(trigger);
                setTimeout(function () { DLG.bypass = null; }, 1500);
            });
            return false;
        };
        window.alert = function (message) {
            if (!remoteOn()) return DLG.orig.alert.call(window, message);
            dlgShow(message, 'alert');
        };
        window.prompt = function (message, value) {
            if (!remoteOn()) return DLG.orig.prompt.call(window, message, value);
            if (DLG.bypass && DLG.bypass.kind === 'prompt') { var answer = DLG.bypass.value; DLG.bypass = null; return answer; }
            var trigger = DLG.trigger;
            dlgShow(message, 'prompt', function (ok, text) {
                if (!ok) return;
                DLG.bypass = {kind: 'prompt', value: text};
                dlgReplay(trigger);
                setTimeout(function () { DLG.bypass = null; }, 1500);
            }, value);
            return null;
        };
        window.print = function () {
            if (!remoteOn()) return DLG.orig.print.call(window);
            dlgShow('Print this page on this computer?', 'print', function (ok) { if (ok) setTimeout(function () { DLG.orig.print.call(window); }, 50); });
        };
        // A new tab (link target, form target, window.open): opened in this window instead.
        window.open = function (url) {
            if (!remoteOn() || !url || url === 'about:blank') return DLG.orig.open.apply(window, arguments);
            location.assign(url);
            return null;
        };
        document.addEventListener('click', function (e) {
            if (!remoteOn()) return;
            var a = e.target.closest ? e.target.closest('a[href]') : null;
            if (!a || !a.target || a.target === '_self' || /^(javascript:|#)/i.test(a.getAttribute('href') || '')) return;
            a.dataset.lsTarget = a.target;
            a.target = '_self';
        }, true);
        document.addEventListener('submit', function (e) {
            if (remoteOn() && e.target.target && e.target.target !== '_self') e.target.target = '_self';
        }, true);
    }
    function ring(x, y) {
        var r = el('div', 'ls-ui ls-ring');
        r.style.left = x + 'px';
        r.style.top = y + 'px';
        document.body.appendChild(r);
        setTimeout(function () { r.remove(); }, 900);
    }
    function rxApply(other) {
        RX.on = true;
        RX.onAt = Date.now();
        dlgInstall();
        var list = (other.cmds || []).filter(function (c) { return c.n > RX.last; }).sort(function (a, b) { return a.n - b.n; });
        list.forEach(function (cmd) {
            RX.last = cmd.n;
            try { rxRun(cmd); } catch (e) {}
        });
        if (list.length) {
            try { sessionStorage.setItem('ls-cmd-' + S.id, String(RX.last)); } catch (e) {}
            LV.dirty = true;
            lvSoon();
        }
        // Support's pointer on this page.
        ptr.style.display = 'none';
        if (other.rp && (!other.rp.pg || other.rp.pg === LSI.pg)) {
            var node = LSI.map.get(other.rp.id);
            if (node && node.isConnected) {
                var r = node.getBoundingClientRect();
                if (r.width || r.height) {
                    ptr.style.display = 'block';
                    ptr.style.transform = 'translate(' + Math.round(r.left + other.rp.fx * r.width) + 'px,' + Math.round(r.top + other.rp.fy * r.height) + 'px)';
                }
            }
        }
    }

    function show(d) {
        if (d.ended) return ended(d.ended);
        var where = bar.querySelector('.ls-where');
        var other = d.other, name = S.side === 'agent' ? S.other : 'Live Support', me = d.me || {nav: 0, scr: 0};
        // The other side is moving / typing: keep the rounds fast so it is seen smoothly.
        if (other) {
            var sig = JSON.stringify([other.ptr, other.lp, other.rp, other.url, other.sy, (other.cmds || []).length, (other.lc || []).length, (other.clicks || []).length]);
            if (sig !== otherSig) { otherSig = sig; otherAct = Date.now(); }
        }
        // The agent watches this page (Live View): send its picture while they do.
        lvWanted(!!(other && other.lv && d.age !== null && d.age <= 8));
        // Remote control: the agent works in the user's window, so neither side follows the other's page.
        if (S.side === 'agent' && VIEW.open) {
            ptr.style.display = 'none';
            // The user's own pointer and clicks, on the copy of their window.
            vptrShow(other && d.age !== null && d.age <= 8 ? other : null);
            where.textContent = d.alive !== null && d.alive > 20 ? '· connection lost, waiting…'
                : (!other || d.age === null ? '· waiting for ' + name + '…' : (d.age > 8 ? '· ' + name + '\'s screen is not open' : ''));
            return;
        }
        if (S.side === 'client' && other && other.rm && d.age !== null && d.age <= 8) {
            where.textContent = '· Support is working on your screen';
            edge.style.display = 'none';
            rxApply(other);
            firstReply = false;
            return;
        }
        // The agent works in the user's branch: when the user changes it, the agent's page follows.
        if (S.side === 'agent' && other && d.age !== null && d.age <= 8 && other.br >= 0 && S.br !== other.br && !navigating) {
            navigating = true;
            where.textContent = '· switching to ' + name + '\'s branch…';
            var bf = el('form');
            bf.method = 'post';
            bf.action = base + '../branch_context.php';
            bf.innerHTML = '<input type="hidden" name="branch_id" value="' + other.br + '"><input type="hidden" name="return_to" value="' + esc(here()) + '">';
            document.body.appendChild(bf);
            bf.submit();
            return;
        }
        ptr.style.display = 'none';
        edge.style.display = 'none';
        if (d.alive !== null && d.alive > 20) { where.textContent = '· connection lost, waiting…'; return; }
        if (!other || d.age === null) { where.textContent = S.side === 'client' ? '· joining…' : '· waiting for ' + name + '…'; return; }
        if (d.age > 8) { where.textContent = '· ' + name + (S.side === 'agent' ? '\'s screen is not open' : ' is away'); return; }
        if (other.url !== here()) {
            // Instant follow: whoever opened a page last leads; at the same moment the client follows.
            var target = followUrl(other.url);
            var lead = other.nav > me.nav || (other.nav === me.nav && S.side === 'client');
            if (lead && target && target !== here()) {
                where.textContent = '· opening ' + (other.title || target) + '…';
                if (!navigating) { navigating = true; location.href = target; }
            } else {
                where.textContent = '· ' + name + ' is coming…';
            }
            firstReply = false;
            return;
        }
        where.textContent = '';
        // Instant scroll: whoever scrolled last leads.
        if (other.scr > me.scr && Math.abs((other.sy || 0) - scrollRatio()) > 0.01) {
            window.scrollTo(0, Math.round((other.sy || 0) * maxScroll()));
        }
        if (other.ptr) {
            var at = place(other.ptr);
            if (at) {
                if (at.y < 0 || at.y > window.innerHeight) {
                    edge.textContent = (at.y < 0 ? '▲ ' : '▼ ') + name;
                    edge.style.top = at.y < 0 ? '64px' : '';
                    edge.style.bottom = at.y < 0 ? '' : '58px';
                    edge.style.display = 'block';
                    edge.onclick = function () { window.scrollBy({top: at.y - window.innerHeight / 2, behavior: 'smooth'}); };
                } else {
                    ptr.style.display = 'block';
                    ptr.style.transform = 'translate(' + Math.round(at.x) + 'px,' + Math.round(at.y) + 'px)';
                }
            }
        }
        (other.clicks || []).forEach(function (c) {
            if (seenClicks[c.n]) return;
            seenClicks[c.n] = 1;
            if (firstReply) return; // clicks from before this page opened are not replayed
            var at = place(c);
            if (!at) return;
            var ring = el('div', 'ls-ui ls-ring');
            ring.style.left = at.x + 'px';
            ring.style.top = at.y + 'px';
            document.body.appendChild(ring);
            setTimeout(function () { ring.remove(); }, 900);
        });
        firstReply = false;
    }

    // Agent, in the user's window: the user's pointer (blue, with their name) and a ring on each click.
    var vSeen = {};
    function vptrPoint(s) {
        if (!s || !VIEW.frame || !VIEW.data || (s.pg && s.pg !== VIEW.data.pg)) return null;
        var doc = null;
        try { doc = VIEW.frame.contentDocument; } catch (e) {}
        var node = doc && doc.querySelector('[data-lsi="' + parseInt(s.id, 10) + '"]');
        if (!node) return null;
        var r = node.getBoundingClientRect();
        if (!r.width && !r.height) return null;
        return {x: (parseFloat(VIEW.frame.style.left) || 0) + (r.left + s.fx * r.width) * VIEW.scale, y: (parseFloat(VIEW.frame.style.top) || 0) + (r.top + s.fy * r.height) * VIEW.scale};
    }
    function vptrShow(other) {
        var body = VIEW.panel && VIEW.panel.querySelector('.ls-view-body');
        if (!body) return;
        if (!VIEW.ptr) {
            VIEW.ptr = el('div', 'ls-vptr', '<svg width="20" height="22" viewBox="0 0 20 22"><path d="M2 1l15 11-6.5 1.2L14 20l-3 1.3-3.4-6.9L2 18z" fill="#0d6efd" stroke="#fff" stroke-width="1.5"/></svg><span>' + esc(S.other) + '</span>');
            body.appendChild(VIEW.ptr);
        }
        var at = other ? vptrPoint(other.lp) : null;
        VIEW.ptr.style.display = at ? 'block' : 'none';
        if (at) VIEW.ptr.style.transform = 'translate(' + Math.round(at.x) + 'px,' + Math.round(at.y) + 'px)';
        ((other && other.lc) || []).forEach(function (c) {
            if (vSeen[c.n]) return;
            vSeen[c.n] = 1;
            var p = vptrPoint(c);
            if (!p) return;
            var r = el('div', 'ls-vring');
            r.style.left = p.x + 'px';
            r.style.top = p.y + 'px';
            body.appendChild(r);
            setTimeout(function () { r.remove(); }, 900);
        });
    }

    function leaveAsAgent() {
        // The agent goes back to Super Admin (live_support/end.php restores the session).
        var form = el('form');
        form.method = 'post';
        form.action = base + 'end.php';
        form.innerHTML = '<input type="hidden" name="csrf" value="' + esc(C.csrf) + '">';
        document.body.appendChild(form);
        form.submit();
    }
    function teardown() {
        ending = true;
        clearTimeout(timer);
        lvWanted(false);
        viewClose();
        if (keepAlive) { try { keepAlive.terminate(); } catch (e) {} keepAlive = null; }
        [bar, ptr, edge, VIEW.panel].forEach(function (n) { if (n) n.remove(); });
        bar = null;
        release();
        clearTimeout(waitTimer);
        C.session = null;
    }
    function endSession() {
        if (ending) return;
        if (S.side === 'agent') { ending = true; leaveAsAgent(); return; }
        post(base + 'end.php', {csrf: C.csrf}).catch(function () {}).then(function () {
            teardown();
            toast('Live Support session ended.');
        });
    }
    function ended(by) {
        if (ending) return;
        if (S.side === 'agent') {
            ending = true;
            toast(by === 'client' ? S.other + ' ended the session.' : 'The session ended (connection lost).');
            setTimeout(leaveAsAgent, 1800);
            return;
        }
        post(base + 'end.php', {csrf: C.csrf}).catch(function () {});
        teardown();
        toast(by === 'agent' ? 'Live Support ended the session.' : 'Live Support session ended.');
    }

    if (C.session) startSession();
})();
