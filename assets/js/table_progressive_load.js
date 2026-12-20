/*
 * Big lists open fast: the page comes with its first rows, and the rest are fetched in the
 * background, part by part, and added to the DataTable (paging, search and sorting keep working;
 * the page the user is on stays where it is).
 *
 * The <table> says how far it is: data-rows-total (all rows) and data-rows-next (rows sent so
 * far). A part is the same page with ?rows_offset=N; it answers with only
 * <table id="…" data-rows-total data-rows-next><tbody>…rows…</tbody></table>.
 *
 * TableProgressiveLoad(tableId, label, url): url = the list's address (default: this page).
 * Calling it again (for example after a filter) stops the earlier loading and starts over.
 */
(function () {
    var runs = {};

    window.TableProgressiveLoad = function (tableId, label, url) {
        var $ = window.jQuery;
        var tableEl = document.getElementById(tableId);
        if (!$ || !tableEl || !$.fn.DataTable || !$.fn.DataTable.isDataTable(tableEl) || !window.fetch || !window.DOMParser) return;
        var run = (runs[tableId] || 0) + 1;
        runs[tableId] = run;
        var total = parseInt(tableEl.getAttribute('data-rows-total') || '0', 10);
        var next = parseInt(tableEl.getAttribute('data-rows-next') || '0', 10);
        var wrapper = $(tableEl).closest('.dataTables_wrapper');
        var note = wrapper.find('.tpl-loading');
        if (!note.length) note = $('<div class="tpl-loading small text-muted mt-1"></div>').appendTo(wrapper);
        if (!total || next >= total) { note.remove(); return; }

        var base = new URL(url || window.location.href, window.location.href);
        base.searchParams.delete('rows_offset');
        var table = $(tableEl).DataTable();
        var tries = 0;

        function show() {
            note.html('<i class="fas fa-spinner fa-spin mr-1"></i>' + (label || 'Loading') + '… ' + next + ' of ' + total);
        }

        function step() {
            if (runs[tableId] !== run) return;
            if (next >= total) { note.remove(); return; }
            show();
            var partUrl = new URL(base.toString());
            partUrl.searchParams.set('rows_offset', String(next));
            fetch(partUrl.toString(), { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (response) {
                    if (!response.ok) throw new Error('HTTP ' + response.status);
                    return response.text();
                })
                .then(function (html) {
                    if (runs[tableId] !== run) return;
                    var doc = new DOMParser().parseFromString(html, 'text/html');
                    var part = doc.getElementById(tableId);
                    if (!part) throw new Error('Part not found');
                    var rows = Array.prototype.map.call(part.querySelectorAll('tbody > tr'), function (row) {
                        return document.importNode(row, true);
                    });
                    var partNext = parseInt(part.getAttribute('data-rows-next') || '0', 10);
                    if (!rows.length || partNext <= next) { next = total; note.remove(); return; }
                    // draw(false): the page shown, its search and its sorting stay as they are.
                    table.rows.add($(rows)).draw(false);
                    next = partNext;
                    tries = 0;
                    tableEl.setAttribute('data-rows-next', String(next));
                    setTimeout(step, 30);
                })
                .catch(function () {
                    if (runs[tableId] !== run) return;
                    if (++tries <= 2) { setTimeout(step, 1500); return; }
                    note.html('<span class="text-danger">Some rows could not be loaded (' + next + ' of ' + total + '). Reload the page to see all.</span>');
                });
        }

        step();
    };
})();
