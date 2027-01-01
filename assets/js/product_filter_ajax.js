/*
 * Category / Sub Cat. filter without a page reload.
 * productFilterAjax(formId, tableId): on a change the same page is fetched with the new
 * filter, and only the table rows, the filter itself (sub category list, "found" count) and
 * headings marked data-filter-head are replaced. The address bar keeps the filter, so a refresh shows the same list.
 */
(function () {
    window.productFilterAjax = function (formId, tableId) {
        var form = document.getElementById(formId);
        if (!form || form.dataset.ajaxReady === '1') return;
        form.dataset.ajaxReady = '1';
        var requestNo = 0;

        function load(url) {
            var $ = window.jQuery;
            if (!window.fetch || !window.DOMParser || !$ || !$.fn.DataTable || !$.fn.DataTable.isDataTable('#' + tableId)) {
                window.location.href = url;
                return;
            }
            var current = ++requestNo;
            form.style.opacity = '0.6';
            form.style.pointerEvents = 'none';
            fetch(url, {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
                .then(function (response) {
                    if (!response.ok) throw new Error('HTTP ' + response.status);
                    return response.text();
                })
                .then(function (html) {
                    if (current !== requestNo) return;
                    var doc = new DOMParser().parseFromString(html, 'text/html');
                    var newForm = doc.getElementById(formId);
                    var newTable = doc.getElementById(tableId);
                    if (!newForm || !newTable) throw new Error('Filter result not found');
                    form.innerHTML = newForm.innerHTML;
                    // Column headings that follow the filter (Branch: "All Branch Stock" / "{Branch} Stock").
                    Array.prototype.forEach.call(newTable.querySelectorAll('[data-filter-head]'), function (head) {
                        var mine = document.querySelector('#' + tableId + ' [data-filter-head="' + head.getAttribute('data-filter-head') + '"]');
                        if (mine) mine.textContent = head.textContent;
                    });
                    var rows = Array.prototype.map.call(newTable.querySelectorAll('tbody > tr'), function (row) {
                        return document.importNode(row, true);
                    });
                    var table = $('#' + tableId).DataTable();
                    table.clear();
                    if (rows.length) table.rows.add($(rows));
                    table.page('first').draw(false);
                    if (window.history && history.replaceState) history.replaceState(null, '', url);
                    // A long list comes in parts: the rest of the filtered list is added in the background.
                    var tableEl = document.getElementById(tableId);
                    ['data-rows-total', 'data-rows-next'].forEach(function (name) {
                        if (newTable.hasAttribute(name)) tableEl.setAttribute(name, newTable.getAttribute(name));
                        else tableEl.removeAttribute(name);
                    });
                    if (window.TableProgressiveLoad) window.TableProgressiveLoad(tableId, 'Loading products', url);
                })
                .catch(function () {
                    if (current === requestNo) window.location.href = url;
                })
                .then(function () {
                    if (current !== requestNo) return;
                    form.style.opacity = '';
                    form.style.pointerEvents = '';
                });
        }

        function filterUrl() {
            var params = new URLSearchParams(window.location.search);
            Array.prototype.forEach.call(form.querySelectorAll('select[name]'), function (select) {
                if (select.value !== '' && !select.disabled) params.set(select.name, select.value);
                else params.delete(select.name);
            });
            var query = params.toString();
            return window.location.pathname + (query ? '?' + query : '');
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            load(filterUrl());
        });
        form.addEventListener('change', function (event) {
            var select = event.target;
            if (!select || !select.name) return;
            // A filter the page applies itself, on the rows it has (Products: Category / Sub Cat. / Model).
            if (select.hasAttribute('data-client-filter')) return;
            // The first list is Category, the second Sub Cat.; a new category starts with
            // all of its sub categories.
            var selects = form.querySelectorAll('select[name]');
            var sub = selects[1];
            if (select === selects[0] && sub) {
                sub.value = '';
                sub.disabled = true;
            }
            load(filterUrl());
        });
        // "N found" (clear filter) also clears without a reload.
        form.addEventListener('click', function (event) {
            var link = event.target.closest ? event.target.closest('a[href]') : null;
            if (!link) return;
            event.preventDefault();
            Array.prototype.forEach.call(form.querySelectorAll('select[name]'), function (select) { select.value = ''; });
            load(filterUrl());
        });
    };
})();
