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
        + '.ls-ptr{position:fixed;left:0;top:0;z-index:19995;pointer-events:none;transition:transform .45s linear;display:none}'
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
            + (agent ? '<button type="button" class="ls-btn ls-btn-view"><i class="fas fa-desktop mr-1"></i>User\'s screen</button>' : '')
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

        document.addEventListener('mousemove', function (e) { mouse = {x: e.clientX, y: e.clientY}; }, {passive: true});
        document.documentElement.addEventListener('mouseleave', function () { mouse = null; });
        document.addEventListener('click', function (e) {
            var s = spot(e.target, e.clientX, e.clientY);
            if (!s) return;
            s.n = Date.now() * 10 + Math.floor(Math.random() * 10);
            s.at = Date.now();
            clicks.push(s);
            soon(); // the other side sees the click at once, not at the next round
        }, true);
        document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') soon(); });
        // The agent sees the user's screen from the start (what they type or scan); it can be closed,
        // and stays closed on the next pages until opened again.
        if (agent) { try { if (sessionStorage.getItem('ls-view-' + S.id) !== '0') viewOpen(); } catch (e) { viewOpen(); } }
        tick();
    }

    var listening = false;
    // Another window took the session over: this one goes quiet (the session keeps running there).
    function yieldTab() {
        clearTimeout(timer);
        lvWanted(false);
        viewClose();
        [bar, ptr, edge, VIEW.panel].forEach(function (n) { if (n) n.remove(); });
        bar = ptr = edge = null;
        VIEW.panel = VIEW.frame = null;
        waitTurn();
    }
    // One request at a time; a click or a scroll asks for the next one at once (soon), so the other
    // side sees it within a moment instead of at the next round.
    var busy = false, again = false, scrollTimer = null;
    function soon() {
        if (ending || !bar) return;
        if (busy) { again = true; return; }
        tick();
    }
    window.addEventListener('scroll', function () {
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
        if (S.side === 'client') lvTick();
        busy = true;
        again = false;
        fetch(base + 'sync.php', {method: 'POST', credentials: 'same-origin', cache: 'no-store', body: JSON.stringify(body), headers: {'Content-Type': 'application/json'}})
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) { if (d && bar) show(d); })
            .catch(function () {})
            .then(function () {
                busy = false;
                if (ending || !bar) return;
                // Visible: a new round right after the last one (about 2–3 a second); hidden: slow.
                timer = setTimeout(tick, again ? 0 : (document.visibilityState === 'visible' ? 350 : 4000));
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
    var LV = {on: false, dirty: true, last: 0, sending: false, observer: null, head: '', headSent: ''};
    function lvRoot() { return document.querySelector('.content-wrapper') || document.body; }
    function lvDirty(e) { if (!e || !e.target || !e.target.closest || !e.target.closest('.ls-ui')) LV.dirty = true; }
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
                        if (!node || !node.closest || !node.closest('.ls-ui')) { LV.dirty = true; return; }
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
        if (node.namespaceURI === 'http://www.w3.org/2000/svg') { out.push(node.outerHTML.replace(/\son\w+\s*=\s*("[^"]*"|'[^']*')/gi, '')); return; }
        var name = tag.toLowerCase();
        out.push('<' + name);
        for (var i = 0; i < node.attributes.length; i++) {
            var a = node.attributes[i], an = a.name.toLowerCase();
            if (an.indexOf('on') === 0 || an === 'value' || an === 'checked' || an === 'selected' || an === 'autofocus') continue;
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
            [].forEach.call(node.options, function (o) { if (o.selected) out.push('<option selected>' + text(o.text) + '</option>'); });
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
        if (!LV.on || !LV.dirty || LV.sending || Date.now() - LV.last < 1000 || document.visibilityState !== 'visible') return;
        LV.dirty = false;
        LV.last = Date.now();
        var root = lvRoot(), out = [], payload;
        try {
            serialize(root, out);
            payload = {s: S.id, t: S.t, html: out.join(''), w: root.offsetWidth || window.innerWidth, sy: scrollRatio(), url: here(), title: document.title};
            if (payload.html.length > 1400000) payload.html = '<div style="padding:30px;font:16px Arial">This page is too large to show live.</div>';
            var head = lvHead();
            if (head !== LV.headSent) { payload.head = head; LV.headSent = head; }
        } catch (e) { return; }
        LV.sending = true;
        fetch(base + 'view.php', {method: 'POST', credentials: 'same-origin', cache: 'no-store', body: JSON.stringify(payload), headers: {'Content-Type': 'application/json'}})
            .catch(function () { LV.headSent = ''; })
            .then(function () { LV.sending = false; });
    }

    // Agent's side: "User's screen" opens a panel with that picture, refreshed every second.
    // It is shown in a sandboxed frame (no scripts run there) and scaled to fit the panel.
    var VIEW = {open: false, panel: null, frame: null, version: '', head: null, hh: '', data: null, timer: null, got: 0};
    function viewToggle() { VIEW.open ? viewClose(true) : viewOpen(true); }
    function viewOpen(byUser) {
        VIEW.open = true;
        if (byUser === true) { try { sessionStorage.removeItem('ls-view-' + S.id); } catch (e) {} }
        if (!VIEW.panel) {
            VIEW.panel = el('div', 'ls-ui ls-view',
                '<div class="ls-view-head"><i class="fas fa-desktop"></i><strong>' + esc(S.other) + '\'s screen</strong><span class="ls-view-state">connecting…</span>'
                + '<button type="button" class="ls-view-btn ls-view-big" title="Bigger / smaller">&#x2922;</button><button type="button" class="ls-view-btn ls-view-x" title="Close">&times;</button></div>'
                + '<div class="ls-view-body"><iframe sandbox="allow-same-origin" title="User\'s screen"></iframe></div>');
            document.body.appendChild(VIEW.panel);
            VIEW.frame = VIEW.panel.querySelector('iframe');
            VIEW.panel.querySelector('.ls-view-x').onclick = function () { viewClose(true); };
            VIEW.panel.querySelector('.ls-view-big').onclick = function () { VIEW.panel.classList.toggle('ls-view-max'); viewFit(); };
            window.addEventListener('resize', viewFit);
        }
        VIEW.panel.style.display = 'flex';
        viewPoll();
    }
    function viewClose(byUser) {
        VIEW.open = false;
        if (byUser === true) { try { sessionStorage.setItem('ls-view-' + S.id, '0'); } catch (e) {} }
        clearTimeout(VIEW.timer);
        if (VIEW.panel) VIEW.panel.style.display = 'none';
    }
    function viewPoll() {
        clearTimeout(VIEW.timer);
        if (!VIEW.open || ending) return;
        fetch(base + 'view.php?s=' + S.id + '&t=' + encodeURIComponent(S.t) + '&v=' + encodeURIComponent(VIEW.version) + '&hh=' + encodeURIComponent(VIEW.hh), {credentials: 'same-origin', cache: 'no-store'})
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (!d || d.ended) return;
                if (d.html !== undefined) { VIEW.version = d.v; VIEW.got = Date.now() - (d.age || 0) * 1000; viewRender(d); }
                viewState();
            })
            .catch(function () {})
            .then(function () { if (VIEW.open && !ending) VIEW.timer = setTimeout(viewPoll, 1000); });
    }
    function viewState() {
        var box = VIEW.panel && VIEW.panel.querySelector('.ls-view-state');
        if (!box) return;
        if (!VIEW.got) { box.textContent = 'waiting for the screen…'; return; }
        var s = Math.round((Date.now() - VIEW.got) / 1000);
        box.textContent = s <= 2 ? '● live' : 'last change ' + s + ' s ago';
    }
    function viewRender(d) {
        VIEW.data = d;
        var frame = VIEW.frame, doc = null;
        try { doc = frame.contentDocument; } catch (e) {}
        var fresh = !doc || !doc.body || !doc.body.classList.contains('ls-mirror') || (d.head && d.head !== VIEW.head);
        if (d.head !== undefined) { VIEW.head = d.head; VIEW.hh = d.hh || ''; }
        if (fresh) {
            frame.onload = function () { viewScroll(); };
            frame.srcdoc = '<!doctype html><html><head><meta charset="utf-8"><base href="' + attr(location.origin + (d.url || '/')) + '">' + (VIEW.head || '')
                + '<style>html,body{margin:0!important;padding:0!important;background:#f4f6f9!important;overflow:auto!important}'
                + '.content-wrapper{margin-left:0!important;min-height:0!important}*{pointer-events:none!important;caret-color:transparent}</style></head>'
                + '<body class="ls-mirror">' + d.html + '</body></html>';
        } else {
            doc.body.innerHTML = d.html;
            viewScroll();
        }
        viewFit();
    }
    function viewFit() {
        if (!VIEW.frame || !VIEW.data) return;
        var box = VIEW.panel.querySelector('.ls-view-body');
        var width = VIEW.data.w || 1200, scale = Math.min(1, box.clientWidth / width);
        VIEW.frame.style.width = width + 'px';
        VIEW.frame.style.height = Math.ceil(box.clientHeight / scale) + 'px';
        VIEW.frame.style.transform = 'scale(' + scale + ')';
    }
    function viewScroll() {
        try {
            var doc = VIEW.frame.contentDocument, root = doc.scrollingElement || doc.documentElement;
            root.scrollTop = Math.round((VIEW.data.sy || 0) * Math.max(0, root.scrollHeight - root.clientHeight));
        } catch (e) {}
    }

    function show(d) {
        if (d.ended) return ended(d.ended);
        var where = bar.querySelector('.ls-where');
        var other = d.other, name = S.side === 'agent' ? S.other : 'Live Support', me = d.me || {nav: 0, scr: 0};
        // The agent watches this page (Live View): send its picture while they do.
        if (S.side === 'client') lvWanted(!!(other && other.lv && d.age !== null && d.age <= 8));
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
