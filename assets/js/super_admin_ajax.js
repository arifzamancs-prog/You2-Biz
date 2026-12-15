/*
 * Super Admin companies page without page reloads. A form inside a company row (or a
 * subscription request) is posted in the background; the page that comes back after the
 * save is read and only the changed parts are swapped in: the message, the summary cards,
 * the company rows and the request list. Forms in a popup (Create Company, Single User
 * Licence) still reload the page.
 */
(function () {
    'use strict';

    function companyTable() {
        var row = document.querySelector('tr[data-company-id]');
        return row ? row.closest('table') : document.getElementById('sa-company-list');
    }

    function notify(text, ok) {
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

    // A number shown in a summary card: replaces only its leading text, keeping the hint.
    function setLeadingText(target, source) {
        if (!target || !source) return;
        var value = source.firstChild && source.firstChild.nodeType === 3 ? source.firstChild.nodeValue : '';
        if (target.firstChild && target.firstChild.nodeType === 3) target.firstChild.nodeValue = value;
    }

    function apply(html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        if (!doc.querySelector('tr[data-company-id]') && !doc.getElementById('sa-flash-slot')) return false;

        // Message.
        var slot = document.getElementById('sa-flash-slot');
        var newSlot = doc.getElementById('sa-flash-slot');
        if (slot && newSlot) {
            slot.innerHTML = newSlot.innerHTML;
            var alertBox = slot.querySelector('.alert');
            if (alertBox) notify(alertBox.textContent.trim(), !alertBox.classList.contains('alert-danger') && !alertBox.classList.contains('alert-warning'));
        }

        // Summary cards.
        doc.querySelectorAll('.dash-card[data-card]').forEach(function (newCard) {
            var card = document.querySelector('.dash-card[data-card="' + newCard.getAttribute('data-card') + '"]');
            if (!card) return;
            setLeadingText(card.querySelector('.small-box h3'), newCard.querySelector('.small-box h3'));
            setLeadingText(card.querySelector('.info-box-number'), newCard.querySelector('.info-box-number'));
        });

        // Company rows.
        var table = companyTable();
        var dt = table && window.jQuery && jQuery.fn.DataTable && jQuery.fn.DataTable.isDataTable(table) ? jQuery(table).DataTable() : null;
        var rows = dt ? dt.rows().nodes().toArray() : Array.prototype.slice.call(document.querySelectorAll('tr[data-company-id]'));
        var known = {};
        rows.forEach(function (tr) {
            var id = tr.getAttribute('data-company-id');
            if (!id) return;
            known[id] = true;
            var fresh = doc.querySelector('tr[data-company-id="' + id + '"]');
            if (!fresh) {
                if (dt) dt.row(tr).remove(); else tr.remove();
                return;
            }
            Array.prototype.slice.call(tr.attributes).forEach(function (attr) {
                if (attr.name.indexOf('data-') === 0 && !fresh.hasAttribute(attr.name)) tr.removeAttribute(attr.name);
            });
            Array.prototype.slice.call(fresh.attributes).forEach(function (attr) {
                if (attr.name.indexOf('data-') === 0) tr.setAttribute(attr.name, attr.value);
            });
            if (tr.innerHTML !== fresh.innerHTML) tr.innerHTML = fresh.innerHTML;
            if (dt) dt.row(tr).invalidate();
            tr.querySelectorAll('select[name="subscription_status"]').forEach(function (select) {
                select.dispatchEvent(new CustomEvent('change', {bubbles: true, detail: {initial: true}}));
            });
        });
        var added = Array.prototype.some.call(doc.querySelectorAll('tr[data-company-id]'), function (tr) {
            return !known[tr.getAttribute('data-company-id')];
        });
        if (dt) dt.draw(false);

        // Subscription requests.
        var requests = document.getElementById('sa-requests-card');
        var newRequests = doc.getElementById('sa-requests-card');
        if (requests && !newRequests) {
            requests.remove();
        } else if (requests && newRequests) {
            var oldTable = requests.querySelector('table');
            if (oldTable && window.jQuery && jQuery.fn.DataTable && jQuery.fn.DataTable.isDataTable(oldTable)) jQuery(oldTable).DataTable().destroy();
            requests.innerHTML = newRequests.innerHTML;
            var requestTable = requests.querySelector('#subscriptionRequestsTable');
            if (requestTable && window.jQuery && jQuery.fn.DataTable) jQuery(requestTable).DataTable({responsive: true, autoWidth: false, pageLength: 10, order: []});
        } else if (!requests && newRequests) {
            added = true;
        }
        // A company or request that was not on the page yet: show it with a normal reload.
        if (added) window.location.reload();
        return true;
    }

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (event.defaultPrevented || !form || (form.method || '').toLowerCase() !== 'post') return;
        if (form.dataset.noAjax === 'true' || form.closest('.modal')) return;
        if (!form.closest('tr[data-company-id]') && !form.closest('#sa-requests-card')) return;
        if (!window.fetch || !window.DOMParser) return;
        // A button that sends the form elsewhere or to a new tab (Admin Access) is left to
        // the browser; posting it here would save the company form instead.
        var submitter = event.submitter;
        if (submitter && (submitter.hasAttribute('formaction') || submitter.hasAttribute('formtarget'))) return;
        event.preventDefault();

        var data = new FormData(form);
        if (event.submitter && event.submitter.name) data.append(event.submitter.name, event.submitter.value);
        var buttons = form.querySelectorAll('button[type="submit"], input[type="submit"]');
        buttons.forEach(function (button) { button.disabled = true; });
        form.style.opacity = '0.6';

        fetch(form.getAttribute('action') || (window.location.pathname + window.location.search), {method: 'POST', body: data, credentials: 'same-origin'})
            .then(function (response) {
                if (!response.ok) throw new Error('HTTP ' + response.status);
                return response.text();
            })
            .then(function (html) {
                if (!apply(html)) throw new Error('Unexpected response');
            })
            .catch(function () {
                // Anything unexpected (for example a signed-out session): reload to show the real state.
                window.location.reload();
            })
            .then(function () {
                buttons.forEach(function (button) { button.disabled = false; });
                form.style.opacity = '';
            });
    });
})();
