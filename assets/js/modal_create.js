/*
 * "Add" in a popup on a list page, as on the Vendor list.
 * ModalCreate.bind(buttonSelector, {url: 'create.php', title: 'Add Customer', focus: '[name=customer_name]', size: 'xl'})
 * (size: 'xl' for a wide popup, or width: 980 for a set width in px; the default is large)
 * loads url?modal=1 (the create page without its layout) into a popup.
 * - A form that saves itself with AJAX (it stops the submit) keeps doing so; when it reports
 *   success inside the popup it reloads the list itself.
 * - Any other form is posted in the background: when the page answers with a redirect (saved),
 *   the list reloads; otherwise its answer (the form with the error) is shown in the popup.
 * - onCreated (Create Invoice / Purchase "+ Add New"): the form is posted with modal_return=json;
 *   a page that answers with JSON {ok, contact} has saved, the popup closes and onCreated(result)
 *   runs instead of a reload.
 */
(function () {
    'use strict';
    var modal = null;
    var current = null;

    function withModal(url) {
        return url + (url.indexOf('?') === -1 ? '?' : '&') + 'modal=1';
    }

    function build() {
        if (modal) return modal;
        var wrap = document.createElement('div');
        wrap.innerHTML =
            '<div class="modal fade" id="modal-create" tabindex="-1" role="dialog" aria-hidden="true">' +
            '<div class="modal-dialog modal-lg" role="document" id="modal-create-dialog"><div class="modal-content">' +
            '<div class="modal-header py-2"><h5 class="modal-title" id="modal-create-title"></h5>' +
            '<button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>' +
            '<div class="modal-body" id="modal-create-body"></div>' +
            '</div></div></div>' +
            // Inside the popup the page's own card frame and title are not needed.
            '<style>#modal-create .card{box-shadow:none;border:0;margin-bottom:0}#modal-create .card>.card-header{display:none}' +
            '#modal-create .card>.card-body{padding:0}' +
            // Short popup: tighter spacing; the photo drop box keeps its drag & drop line, in small text.
            '#modal-create .modal-body{padding:.75rem 1rem}#modal-create .form-group{margin-bottom:.55rem}#modal-create label{margin-bottom:.15rem}' +
            '#modal-create .form-text{margin-top:.15rem}#modal-create .file-drop{padding:6px}#modal-create .file-drop-hint{font-size:11px;margin-top:3px}</style>';
        while (wrap.firstChild) document.body.appendChild(wrap.firstChild);
        modal = document.getElementById('modal-create');
        var body = document.getElementById('modal-create-body');

        body.addEventListener('submit', function (event) {
            var form = event.target;
            // A form with its own AJAX save has already stopped the submit.
            if (event.defaultPrevented || !form || (form.method || '').toLowerCase() !== 'post' || !window.fetch) return;
            event.preventDefault();
            var data = new FormData(form);
            if (event.submitter && event.submitter.name) data.append(event.submitter.name, event.submitter.value);
            var created = current && typeof current.onCreated === 'function' ? current.onCreated : null;
            if (created) data.append('modal_return', 'json');
            var buttons = form.querySelectorAll('button[type="submit"], input[type="submit"]');
            buttons.forEach(function (button) { button.disabled = true; });
            var action = form.getAttribute('action');
            var target = action ? withModal(action) : withModal(current.url);
            fetch(target, {method: 'POST', body: data, credentials: 'same-origin'})
                .then(function (response) {
                    if (created && (response.headers.get('Content-Type') || '').indexOf('json') !== -1) {
                        return response.json().then(function (result) {
                            if (result && result.ok) { jQuery(modal).modal('hide'); created(result); return null; }
                            return (result && result.html) || '<div class="alert alert-danger">' + String((result && result.message) || 'Could not save.') + '</div>';
                        });
                    }
                    // Saved: the create page sends the browser on (to the list).
                    if (response.redirected && response.url.indexOf('modal=1') === -1) {
                        window.location.reload();
                        return null;
                    }
                    return response.text();
                })
                .then(function (html) {
                    if (html === null) return;
                    show(html);
                })
                .catch(function () { form.submit(); })
                .then(function () { buttons.forEach(function (button) { button.disabled = false; }); });
        });
        // "Back" in the page becomes "Cancel" in the popup.
        body.addEventListener('click', function (event) {
            var back = event.target.closest('a.btn');
            if (!back || back.textContent.trim() !== 'Back') return;
            event.preventDefault();
            jQuery(modal).modal('hide');
        });
        return modal;
    }

    function show(html) {
        var body = jQuery('#modal-create-body');
        body.html(html); // runs the form's own scripts
        body.find('a.btn').each(function () { if (this.textContent.trim() === 'Back') this.textContent = 'Cancel'; });
        if (current.focus) {
            var first = body.find(current.focus).first();
            window.setTimeout(function () { first.trigger('focus'); }, 250);
        }
    }

    function open(options, fallbackHref) {
        build();
        current = options;
        document.getElementById('modal-create-title').textContent = options.title || '';
        document.getElementById('modal-create-dialog').className = 'modal-dialog ' + (options.size === 'xl' ? 'modal-xl' : 'modal-lg');
        // width: a set popup width in px (narrower than xl, wider than large), e.g. 980.
        document.getElementById('modal-create-dialog').style.maxWidth = options.width ? options.width + 'px' : '';
        jQuery('#modal-create-body').html('<div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin mr-1"></i>Loading...</div>');
        jQuery(modal).modal('show');
        fetch(withModal(options.url), {credentials: 'same-origin'})
            .then(function (response) {
                if (!response.ok) throw new Error('HTTP ' + response.status);
                return response.text();
            })
            .then(show)
            .catch(function () { window.location.href = fallbackHref || options.url; });
    }

    // <a href="edit.php?id=5" data-modal-title="Edit Wallet" [data-modal-width="680"]>: the page opens in
    // the popup (lists made by DataTables too: one click handler on the page).
    document.addEventListener('click', function (event) {
        var link = event.target.closest ? event.target.closest('a[data-modal-title]') : null;
        if (!link || !window.jQuery || !window.fetch || event.ctrlKey || event.metaKey || event.shiftKey) return;
        event.preventDefault();
        open({url: link.getAttribute('href'), title: link.getAttribute('data-modal-title'), width: parseInt(link.getAttribute('data-modal-width') || '680', 10)}, link.getAttribute('href'));
    });

    window.ModalCreate = {
        open: open,
        bind: function (selector, options) {
            document.querySelectorAll(selector).forEach(function (button) {
                button.addEventListener('click', function (event) {
                    if (!window.jQuery || !window.fetch) return; // the link opens the page instead
                    event.preventDefault();
                    open(options, button.getAttribute('href'));
                });
            });
        }
    };
})();
