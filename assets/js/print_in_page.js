/*
 * Print without a new tab: a link with data-print-in-page loads its page (an invoice print page)
 * in a hidden frame on this page and opens the print dialog here. data-reload="1": the list
 * reloads when the dialog closes (Pay & Print posts the invoice first). If the frame ends on a
 * page that is not a print page (an error, a form), this tab goes there instead.
 * window.printInPage(url, reloadAfter) does the same from a script.
 */
(function () {
    'use strict';
    function printInPage(url, reloadAfter) {
        var old = document.getElementById('print-in-page-frame');
        if (old) old.remove();
        var frame = document.createElement('iframe');
        frame.id = 'print-in-page-frame';
        frame.setAttribute('aria-hidden', 'true');
        frame.style.cssText = 'position:fixed;right:0;bottom:0;width:1px;height:1px;border:0;opacity:0;pointer-events:none';
        frame.onload = function () {
            var w = null, path = '';
            try { w = frame.contentWindow; path = w.location.pathname; } catch (e) {}
            if (!w || !/print/i.test(path)) { window.location.href = w && path ? w.location.href : url; return; }
            try {
                if (typeof w.preparePosPrintPage === 'function') w.preparePosPrintPage();
                if (reloadAfter) w.addEventListener('afterprint', function () { window.location.reload(); });
                window.setTimeout(function () {
                    w.focus();
                    w.print();
                    // Browsers without afterprint: print() waits for the dialog, then reload.
                    if (reloadAfter && !('onafterprint' in w)) window.location.reload();
                }, 300);
            } catch (e) {
                window.location.href = url;
            }
        };
        frame.src = url;
        document.body.appendChild(frame);
    }
    window.printInPage = printInPage;
    document.addEventListener('click', function (e) {
        var link = e.target.closest ? e.target.closest('a[data-print-in-page]') : null;
        if (!link || e.ctrlKey || e.metaKey || e.shiftKey) return; // Ctrl+click still opens a tab
        e.preventDefault();
        printInPage(link.href, link.getAttribute('data-reload') === '1');
    });
})();
