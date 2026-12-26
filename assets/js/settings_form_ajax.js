/*
 * Super Admin settings pages (System Settings, Signup Message): a form marked data-ajax-save is
 * saved in the background — no page reload. The page that comes back is read for its message
 * (shown as a toast and in the page's message spot) and for the pictures it shows (logo,
 * favicon, QR code), which replace the old ones; chosen files are cleared after saving.
 */
(function () {
    'use strict';

    function toast(text, ok) {
        if (!text) return;
        if (window.jQuery && jQuery(document).Toasts) {
            jQuery(document).Toasts('create', {
                class: ok ? 'bg-success' : 'bg-danger',
                title: ok ? 'Saved' : 'Not saved',
                body: jQuery('<div>').text(text).html(),
                autohide: true,
                delay: ok ? 4000 : 8000
            });
        } else {
            alert(text);
        }
    }

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (event.defaultPrevented || !form || !form.hasAttribute('data-ajax-save')) return;
        if (!window.fetch || !window.DOMParser || !window.FormData) return;
        event.preventDefault();

        var data = new FormData(form);
        if (event.submitter && event.submitter.name) data.append(event.submitter.name, event.submitter.value);
        var buttons = form.querySelectorAll('button[type="submit"]');
        buttons.forEach(function (button) { button.disabled = true; });
        var clicked = event.submitter;
        var clickedHtml = clicked ? clicked.innerHTML : '';
        if (clicked) clicked.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving';

        fetch(form.getAttribute('action') || (window.location.pathname + window.location.search), {method: 'POST', body: data, credentials: 'same-origin'})
            .then(function (response) {
                if (!response.ok) throw new Error('HTTP ' + response.status);
                return response.text();
            })
            .then(function (html) {
                var doc = new DOMParser().parseFromString(html, 'text/html');
                var newForm = doc.querySelector('form[data-ajax-save]');
                if (!newForm) throw new Error('Unexpected response');
                // The message: as a toast, and in place of the page's old message.
                var card = form.closest('.card-body') || document;
                var newCard = newForm.closest('.card-body') || doc;
                var message = null;
                newCard.querySelectorAll(':scope > .alert').forEach(function (a) { message = message || a; });
                card.querySelectorAll(':scope > .alert').forEach(function (a) { a.remove(); });
                if (message) {
                    form.parentNode.insertBefore(document.importNode(message, true), form);
                    toast(message.textContent.trim(), !message.classList.contains('alert-danger') && !message.classList.contains('alert-warning'));
                }
                // The saved pictures (logo, favicon, QR code) in place of the old ones.
                var oldImages = form.querySelectorAll('img');
                var newImages = newForm.querySelectorAll('img');
                if (oldImages.length === newImages.length) {
                    oldImages.forEach(function (img, i) { img.src = newImages[i].getAttribute('src'); });
                }
                form.querySelectorAll('input[type="file"]').forEach(function (input) { input.value = ''; });
            })
            .catch(function () {
                // Anything unexpected (for example a signed-out session): send the form the normal way.
                form.removeAttribute('data-ajax-save');
                form.submit();
            })
            .then(function () {
                buttons.forEach(function (button) { button.disabled = false; });
                if (clicked) clicked.innerHTML = clickedHtml;
            });
    });
})();
