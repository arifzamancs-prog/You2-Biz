/*
 * Create Invoice / Create Invoice(CB): a preview of the invoice before it is saved, in the same
 * print style as the printed invoice (print_invoice.php in preview mode draws it from the form;
 * nothing is saved).
 *  - the mouse kept on "Pay & Print" for 3 seconds, or
 *  - Ctrl+P (on this page it opens the preview instead of the browser's print).
 * It shows in the page itself, in place of the form (no popup, no scroll box of its own: the page
 * scrolls); Back / Esc brings the form back as it was.
 * "Pay & Print" in it saves and prints as the button does.
 * "Preview & Save" (the Save button): the preview comes first; Enter saves, Esc goes back to the form.
 * Config: window.INVOICE_PREVIEW = {url: print_invoice.php}.
 */
(function ($) {
    'use strict';
    if (!$) return;
    var cfg = window.INVOICE_PREVIEW || {};
    var box = null, hoverTimer = null, mode = 'print', saving = false, hidden = $(), scrollBack = 0;

    var css = '.inv-preview{margin-bottom:16px}'
        + '.ip-card{background:#fff;border-radius:8px;box-shadow:0 1px 3px rgba(0,0,0,.12);display:flex;flex-direction:column}'
        + '.ip-bar{display:flex;justify-content:space-between;align-items:center;gap:10px;background:#343a40;color:#fff;padding:8px 14px;border-radius:8px 8px 0 0;font-size:14px;position:sticky;top:0;z-index:5}'
        + '.ip-bar small{opacity:.75}.ip-bar .ip-actions{display:flex;gap:8px}'
        + '.ip-body{position:relative;background:#eef1f5;min-height:200px}'
        + '.ip-body iframe{border:0;width:100%;height:600px;display:block;background:#fff}'
        + '.ip-wait{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;color:#6c757d;font-size:14px}';

    // mode: 'save' (from Preview & Save: Enter saves) or 'print' (hover / Ctrl+P: Enter = Pay & Print).
    function open(asSave) {
        mode = asSave === true ? 'save' : 'print';
        clearTimeout(hoverTimer);
        var source = document.querySelector('form[action="save_invoice.php"]');
        if (!source || !cfg.url) return;
        if (box) close();
        if (!document.getElementById('inv-preview-css')) $('<style id="inv-preview-css">').text(css).appendTo('head');
        var buttons = mode === 'save'
            ? '<button type="button" class="btn btn-secondary btn-sm ip-close">Back <small>(Esc)</small></button><button type="button" class="btn btn-primary btn-sm ip-save"><i class="fas fa-save mr-1"></i>Save <small>(Enter)</small></button>'
            : '<button type="button" class="btn btn-secondary btn-sm ip-close">Back <small>(Esc)</small></button><button type="button" class="btn btn-success btn-sm ip-pay"><i class="fas fa-print mr-1"></i>Pay &amp; Print <small>(Enter)</small></button>';
        // In the page, where the form was: the form (and the list under it) step aside meanwhile.
        var formCard = $(source).closest('.card');
        if (!formCard.length) formCard = $(source);
        hidden = formCard.add(formCard.nextAll('.card')).filter(':visible');
        scrollBack = window.scrollY;
        box = $('<div class="inv-preview">').html(
            '<div class="ip-card" aria-label="Invoice preview">'
            + '<div class="ip-bar"><span><i class="fas fa-eye mr-1"></i>Invoice preview <small>(not saved yet)</small></span><span class="ip-actions">' + buttons + '</span></div>'
            + '<div class="ip-body"><div class="ip-wait"><i class="fas fa-spinner fa-spin mr-2"></i>Preparing the preview…</div><iframe name="inv-preview-frame" title="Invoice preview" scrolling="no"></iframe></div>'
            + '</div>').insertBefore(formCard);
        hidden.hide();
        window.scrollTo(0, Math.max(0, box.offset().top - 70));
        box.find('.ip-x, .ip-close').on('click', close);
        box.find('.ip-pay').on('click', confirm);
        box.find('.ip-save').on('click', confirm);
        // The frame as tall as the invoice, so only the page scrolls (again once its pictures are in).
        var frame = box.find('iframe');
        var fit = function () {
            try {
                var doc = frame[0].contentDocument;
                if (doc && doc.documentElement) frame.css('height', Math.max(300, doc.documentElement.scrollHeight) + 'px');
            } catch (e) {}
        };
        frame.on('load', function () {
            if (!box) return;
            box.find('.ip-wait').remove();
            fit();
            setTimeout(fit, 300);
            setTimeout(fit, 1200);
        });

        // The form as it is now, sent to the print page in preview mode (into the frame).
        var post = document.createElement('form');
        post.method = 'post';
        post.action = cfg.url;
        post.target = 'inv-preview-frame';
        post.style.display = 'none';
        var add = function (name, value) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            post.appendChild(input);
        };
        new FormData(source).forEach(function (value, name) { if (typeof value === 'string' && name !== 'action') add(name, value); });
        add('invoice_preview', '1');
        add('customer_type', $('#customer_type').val() || '');
        document.body.appendChild(post);
        post.submit();
        post.remove();
    }
    // Back: the form again, as it was, where it was.
    function close() {
        if (box) { box.remove(); box = null; }
        hidden.show();
        hidden = $();
        window.scrollTo(0, scrollBack);
    }
    // Enter / the green or blue button: save (Preview & Save) or Pay & Print, as the page's own button does.
    function confirm() {
        var saveMode = mode === 'save';
        close();
        if (saveMode) {
            saving = true;
            var button = document.getElementById('save-invoice-button');
            if (button) button.click();
            saving = false;
        } else {
            $('#print-invoice-button').trigger('click');
        }
    }
    // The Save button: the preview first (the real save runs from the preview's Save / Enter).
    document.addEventListener('click', function (e) {
        var button = e.target.closest ? e.target.closest('#save-invoice-button') : null;
        if (!button || saving || button.disabled) return;
        e.preventDefault();
        e.stopImmediatePropagation();
        open(true);
    }, true);

    $(document).on('mouseenter', '#print-invoice-button', function () {
        clearTimeout(hoverTimer);
        if (this.disabled) return;
        hoverTimer = setTimeout(open, 3000);
    }).on('mouseleave click', '#print-invoice-button', function () { clearTimeout(hoverTimer); });

    window.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && !e.altKey && (e.key === 'p' || e.key === 'P')) {
            if (!document.getElementById('print-invoice-button')) return;
            e.preventDefault();
            e.stopImmediatePropagation();
            open();
            return;
        }
        if (e.key === 'Enter' && box && !e.ctrlKey && !e.altKey) {
            e.preventDefault();
            e.stopImmediatePropagation();
            confirm();
            return;
        }
        if (e.key === 'Escape' && box) {
            e.preventDefault();
            e.stopImmediatePropagation(); // not also "one box back" (form_key_nav.js)
            close();
        }
    }, true);
})(window.jQuery);
