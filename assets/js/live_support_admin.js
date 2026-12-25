/*
 * Super Admin → company card → Live Support: choose an online login (admin or staff), send the
 * request, wait for Accept, then join (super_admin/live_support.php). Config: window.LS_ADMIN.
 */
(function () {
    var A = window.LS_ADMIN;
    if (!A || !window.fetch) return;

    var css = '.lsa-back{position:fixed;inset:0;z-index:2050;background:rgba(15,23,42,.45);display:flex;align-items:flex-start;justify-content:center;padding-top:9vh}'
        + '.lsa-box{background:#fff;border-radius:10px;box-shadow:0 20px 50px rgba(0,0,0,.3);width:min(460px,94vw);max-height:80vh;display:flex;flex-direction:column}'
        + '.lsa-head{display:flex;align-items:center;padding:10px 14px;border-bottom:1px solid #e9ecef;font-weight:700}'
        + '.lsa-head .lsa-x{margin-left:auto;border:0;background:none;font-size:22px;line-height:1;color:#888;cursor:pointer}'
        + '.lsa-body{padding:10px 14px;overflow:auto}'
        + '.lsa-row{display:flex;align-items:center;gap:10px;padding:7px 0;border-bottom:1px solid #f1f3f5}'
        + '.lsa-row:last-child{border-bottom:0}'
        + '.lsa-dot{width:9px;height:9px;border-radius:50%;background:#adb5bd;flex:0 0 9px}.lsa-dot.on{background:#28a745;box-shadow:0 0 0 3px rgba(40,167,69,.2)}'
        + '.lsa-name{font-weight:600;font-size:14px}.lsa-sub{font-size:12px;color:#6c757d}'
        + '.lsa-row .btn{margin-left:auto;white-space:nowrap}'
        + '.lsa-wait{text-align:center;padding:18px 6px}.lsa-wait .fa-headset{font-size:30px;color:#0d6efd;margin-bottom:8px}';
    var style = document.createElement('style');
    style.textContent = css;
    document.head.appendChild(style);

    var back = null, company = 0, pollTimer = null, requestId = 0, waitStart = 0;

    function esc(text) {
        return String(text == null ? '' : text).replace(/[&<>"']/g, function (c) {
            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
        });
    }
    function post(data) {
        var body = new URLSearchParams();
        body.append('csrf', A.csrf);
        for (var key in data) if (Object.prototype.hasOwnProperty.call(data, key)) body.append(key, data[key]);
        return fetch(A.url, {method: 'POST', credentials: 'same-origin', body: body}).then(function (r) { return r.json(); });
    }
    function body(html) { back.querySelector('.lsa-body').innerHTML = html; }

    function open(id, name) {
        close();
        company = id;
        back = document.createElement('div');
        back.className = 'lsa-back';
        back.innerHTML = '<div class="lsa-box"><div class="lsa-head"><i class="fas fa-headset text-primary mr-2"></i>Live Support — ' + esc(name)
            + '<button type="button" class="lsa-x" title="Close">&times;</button></div><div class="lsa-body"></div></div>';
        document.body.appendChild(back);
        back.querySelector('.lsa-x').onclick = close;
        back.addEventListener('mousedown', function (e) { if (e.target === back) close(); });
        loadUsers();
    }
    function close() {
        clearTimeout(pollTimer);
        if (requestId) post({action: 'cancel', id: requestId}).catch(function () {});
        requestId = 0;
        if (back) back.remove();
        back = null;
    }

    function loadUsers() {
        body('<div class="text-muted py-3 text-center">Loading…</div>');
        fetch(A.url + '?action=users&company=' + company, {credentials: 'same-origin', cache: 'no-store'})
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!back) return;
                var users = d.users || [];
                var warn = d.storage_ok === false ? '<div class="alert alert-danger py-2 px-2 mb-2" style="font-size:13px">Live Support cannot work on this server: the folder <b>storage/live</b> cannot be written. Give PHP write permission to the site folder (or create storage/live with write permission).</div>' : '';
                if (!users.length) { body(warn + '<div class="text-muted py-3 text-center">No login found.</div>'); return; }
                var html = users.map(function (u) {
                    return '<div class="lsa-row"><span class="lsa-dot' + (u.online ? ' on' : '') + '"></span><div><div class="lsa-name">' + esc(u.name) + '</div>'
                        + '<div class="lsa-sub">' + esc(u.role) + (u.branch ? ' · ' + esc(u.branch) : '') + ' · ' + esc(u.seen_text) + '</div></div>'
                        + (u.online ? '<button type="button" class="btn btn-sm btn-primary" data-user="' + u.id + '" data-name="' + esc(u.name) + '">Send request</button>'
                            : '<span class="btn btn-sm btn-light disabled">Offline</span>') + '</div>';
                }).join('');
                body(warn + html + '<div class="text-right mt-2"><button type="button" class="btn btn-sm btn-outline-secondary lsa-refresh"><i class="fas fa-sync-alt mr-1"></i>Refresh</button></div>');
                back.querySelector('.lsa-refresh').onclick = loadUsers;
                back.querySelectorAll('[data-user]').forEach(function (btn) {
                    btn.onclick = function () { send(btn.getAttribute('data-user'), btn.getAttribute('data-name')); };
                });
            })
            .catch(function () { if (back) body('<div class="text-danger py-3 text-center">Could not load. Try again.</div>'); });
    }

    function send(user, name) {
        body('<div class="text-muted py-3 text-center">Sending…</div>');
        post({action: 'request', company: company, user: user}).then(function (d) {
            if (!back) return;
            if (d.error) { result('<span class="text-danger">' + esc(d.error) + '</span>'); return; }
            requestId = d.id;
            waitStart = Date.now();
            body('<div class="lsa-wait"><i class="fas fa-headset"></i><div class="lsa-name">Request sent to ' + esc(name) + '</div>'
                + '<div class="lsa-sub mb-3">Waiting for Accept… <span class="lsa-clock">0:00</span></div>'
                + '<button type="button" class="btn btn-sm btn-outline-danger lsa-cancel">Cancel request</button></div>');
            back.querySelector('.lsa-cancel').onclick = function () {
                post({action: 'cancel', id: requestId}).catch(function () {});
                requestId = 0;
                clearTimeout(pollTimer);
                loadUsers();
            };
            poll(name);
        }).catch(function () { result('<span class="text-danger">Could not send. Try again.</span>'); });
    }

    function poll(name) {
        clearTimeout(pollTimer);
        pollTimer = setTimeout(function () {
            if (!back || !requestId) return;
            var seconds = Math.floor((Date.now() - waitStart) / 1000);
            var clock = back.querySelector('.lsa-clock');
            if (clock) clock.textContent = Math.floor(seconds / 60) + ':' + ('0' + seconds % 60).slice(-2);
            fetch(A.url + '?action=status&id=' + requestId, {credentials: 'same-origin', cache: 'no-store'})
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    if (!back) return;
                    if (d.status === 'requested') { poll(name); return; }
                    var id = requestId;
                    requestId = 0;
                    if (d.status === 'active') {
                        body('<div class="lsa-wait"><i class="fas fa-check-circle text-success" style="font-size:30px"></i><div class="lsa-name mt-2">' + esc(name) + ' accepted. Opening…</div></div>');
                        var form = document.createElement('form');
                        form.method = 'post';
                        form.action = A.url;
                        form.innerHTML = '<input type="hidden" name="action" value="join"><input type="hidden" name="id" value="' + id + '"><input type="hidden" name="csrf" value="' + esc(A.csrf) + '">';
                        document.body.appendChild(form);
                        form.submit();
                        return;
                    }
                    var text = {rejected: esc(name) + ' rejected the request.', no_answer: 'No answer from ' + esc(name) + '.', cancelled: 'The request was cancelled.'}[d.status] || 'The request ended.';
                    result(text);
                })
                .catch(function () { poll(name); });
        }, 2000);
    }

    function result(html) {
        body('<div class="lsa-wait"><div class="lsa-name mb-3">' + html + '</div><button type="button" class="btn btn-sm btn-outline-primary lsa-again">Back to the list</button></div>');
        back.querySelector('.lsa-again').onclick = loadUsers;
    }

    // The company list is swapped by paging / search, so the buttons are found by delegation.
    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('.js-live-support') : null;
        if (!btn) return;
        e.preventDefault();
        open(parseInt(btn.getAttribute('data-company'), 10) || 0, btn.getAttribute('data-name') || '');
    });
})();
