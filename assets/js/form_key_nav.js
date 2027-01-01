/*
 * Keyboard on the invoice / purchase forms (Create Invoice, Create Invoice(CB), Edit Invoice,
 * Create Purchase, Edit Purchase):
 *  - the page opens with the first box ready (the Customer / Vendor list): type to search it, or
 *    Enter to open its list;
 *  - Tab goes to the next box (the browser's own Tab);
 *  - Esc goes back to the box before. Esc that closes an open list or a popup only closes it.
 *  - + works as Tab and - as Esc (user, 2027-01-01): the number pad's + / - everywhere but Notes;
 *    the main keyboard's + / - only on a list or a button (in a box being typed in they are letters,
 *    e.g. "pro-2" or a phone number).
 * FormKeyNav('.customer-select') — the box to start on (a Select2 list or a plain field).
 */
(function () {
    'use strict';
    function isSelect2(node) { return node && node.tagName === 'SELECT' && node.classList.contains('select2-hidden-accessible'); }
    // The Select2 box shown for a hidden <select>, or the field itself.
    function shown(node) {
        if (isSelect2(node)) {
            var box = node.nextElementSibling && node.nextElementSibling.querySelector('.select2-selection');
            if (box) return box;
        }
        return node;
    }
    // The boxes Tab goes through, in page order (visible, usable, not inside a popup / Live Support).
    function boxes() {
        return [].filter.call(document.querySelectorAll('input, select, textarea, button, a[href], [tabindex]'), function (node) {
            if (node.disabled || node.tabIndex < 0 || node.type === 'hidden' || isSelect2(node)) return false;
            if (node.closest('.modal, .ls-ui, .main-sidebar, .main-header, .select2-dropdown')) return false;
            return node.offsetParent !== null || node.getClientRects().length > 0;
        });
    }
    var active = false, userActed = false;
    // A click or a key from the person: from then on the focus is theirs.
    ['mousedown', 'keydown', 'touchstart'].forEach(function (type) {
        window.addEventListener(type, function (e) { if (e.isTrusted) userActed = true; }, true);
    });
    window.FormKeyNav = function (selector) {
        active = true;
        var started = false;
        var startBox = null;
        // Something the person is using now (a box in the page, not the menu / header): left alone.
        function busyElsewhere() {
            var a = document.activeElement;
            if (!a || a === document.body || a === startBox) return false;
            if (a.closest('.main-header, .main-sidebar, .navbar')) return false;
            return /^(INPUT|SELECT|TEXTAREA)$/.test(a.tagName) || a.isContentEditable || a.classList.contains('select2-selection');
        }
        function focusStart() {
            if (!startBox || busyElsewhere() || document.activeElement === startBox) return;
            try { startBox.focus({preventScroll: true}); } catch (e) { startBox.focus(); }
        }
        function start() {
            if (started) return;
            // The first of the boxes named that is on screen (e.g. Instant / Existing Customer, or the
            // customer list when Existing is chosen); a box hidden on the page cannot take the focus.
            var node = null;
            [].some.call(document.querySelectorAll(selector), function (candidate) {
                var seen = shown(candidate);
                if (seen.getClientRects().length && getComputedStyle(seen).visibility !== 'hidden') { node = candidate; return true; }
                return false;
            });
            if (!node) node = document.querySelector(selector);
            if (!node) return;
            // A Select2 list is ready once its box is there (it is made when the page loads).
            var waitsForSelect2 = node.tagName === 'SELECT' && window.jQuery && jQuery.fn.select2
                && (node.classList.contains('customer-select') || node.classList.contains('supplier-select') || node.classList.contains('product'));
            if (waitsForSelect2 && !isSelect2(node) && start.tries++ < 100) {
                setTimeout(start, 30);
                return;
            }
            started = true;
            startBox = shown(node);
            // Enter on the box opens its list (a Select2 list, or the browser's own list).
            startBox.addEventListener('keydown', function (e) {
                if (e.key !== 'Enter' || e.ctrlKey || e.altKey) return;
                if (isSelect2(node)) {
                    if (!node.nextElementSibling || !node.nextElementSibling.classList.contains('select2-container--open')) {
                        e.preventDefault();
                        jQuery(node).select2('open');
                    }
                } else if (node.tagName === 'SELECT' && typeof node.showPicker === 'function') {
                    e.preventDefault();
                    try { node.showPicker(); } catch (err) {}
                }
            });
            // Ready at once. While the page is still opening, the focus that goes to the header / menu
            // (their own scripts) comes straight back here, so the cursor does not wander first;
            // once the person clicks or presses a key it is theirs.
            focusStart();
            var guardUntil = Date.now() + 2500;
            // The menu keeps its own scroll (a focus passing through it must not scroll it down).
            var menuScroll = [].map.call(document.querySelectorAll('.main-sidebar .sidebar, .main-sidebar .os-viewport'), function (el) { return [el, el.scrollTop]; });
            document.addEventListener('focusin', function (e) {
                if (userActed || Date.now() > guardUntil) return;
                if (e.target.closest && e.target.closest('.main-header, .main-sidebar, .navbar')) {
                    focusStart();
                    menuScroll.forEach(function (pair) { pair[0].scrollTop = pair[1]; });
                }
            }, true);
            setTimeout(function () { if (!userActed && (document.activeElement === document.body || !document.activeElement)) focusStart(); }, 600);
        }
        start.tries = 0;
        // As soon as the page's boxes are there (not after all its pictures have loaded).
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
        else start();
    };
    // Esc: one box back. Checked before the lists and popups handle the key (capture), so an Esc
    // that closes an open list or a popup does only that.
    // A box the person types letters into (not a list, a button, a tick box or a read-only box).
    function typingBox(node) {
        if (!node) return false;
        if (node.isContentEditable || node.tagName === 'TEXTAREA') return true;
        if (node.tagName !== 'INPUT' || node.readOnly) return false;
        return !/^(button|submit|reset|checkbox|radio|file|image|range|color)$/i.test(node.type || 'text');
    }
    window.addEventListener('keydown', function (e) {
        if (!active || e.ctrlKey || e.altKey || e.metaKey) return;
        var pad = e.code === 'NumpadAdd' || e.code === 'NumpadSubtract';
        var dir = 0;
        if (e.key === 'Escape') dir = -1;
        else if (e.key === '+' || e.key === '-' || pad) {
            var here = document.activeElement;
            // The number pad: everywhere but a text area (Notes); the main keyboard: only off a typing box.
            if (pad ? (here && (here.tagName === 'TEXTAREA' || here.isContentEditable)) : typingBox(here)) return;
            dir = (e.key === '+' || e.code === 'NumpadAdd') ? 1 : -1;
        }
        if (!dir) return;
        if (document.querySelector('.select2-container--open, .modal.show, .ls-ask, .swal2-container, .inv-preview')) return;
        var list = boxes(), at = list.indexOf(document.activeElement);
        var next = at < 0 ? (dir > 0 ? list[0] : null) : list[at + dir];
        if (next) {
            e.preventDefault();
            next.focus();
            // Landing on a box with text: all of it is chosen, so typing replaces it (as Tab does).
            if (next.select && next.tagName === 'INPUT' && !next.readOnly) { try { next.select(); } catch (err) {} }
        }
    }, true);
})();
