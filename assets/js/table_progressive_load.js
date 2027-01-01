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
 * It loads quietly (no progress line); label is kept for the calls that pass it.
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
        // The progress line keeps its one line of space from start to end (it is emptied, not
        // removed), so the page under it does not move when loading finishes.
        if (!note.length) note = $('<div class="tpl-loading small text-muted mt-1" style="min-height:1.3em"></div>').appendTo(wrapper);
        if (!total || next >= total) { note.empty(); return; }

        var base = new URL(url || window.location.href, window.location.href);
        base.searchParams.delete('rows_offset');
        var table = $(tableEl).DataTable();
        var tries = 0;

        // Quiet (user, 2027-01-01): nothing is shown while the rest loads. The spinning icon and the
        // "Loading … N of M" line sat on the list's lower edge and made a scroll bar flash on and off,
        // so the page shook. The page is usable at once; only a failure is shown.
        function show() {}

        // Rows that came in are drawn once at the end, not after every part: redrawing each time
        // changed "Showing … of …", the page buttons and the rows shown, and the page shook. A part is
        // drawn at once only when the user would miss it: a search is typed or the page shown is not full.
        var pending = false;
        function finish() {
            if (pending) { table.draw(false); pending = false; }
            note.empty();
        }
        function needsDrawNow() {
            var info = table.page.info();
            return (table.search() || '') !== '' || info.end - info.start < info.length;
        }

        function step() {
            if (runs[tableId] !== run) return;
            if (next >= total) { finish(); return; }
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
                    if (!rows.length || partNext <= next) { next = total; finish(); return; }
                    // draw(false) when drawn: the page shown, its search and its sorting stay as they are.
                    table.rows.add($(rows));
                    if (needsDrawNow()) { table.draw(false); pending = false; } else { pending = true; }
                    next = partNext;
                    tries = 0;
                    tableEl.setAttribute('data-rows-next', String(next));
                    setTimeout(step, 30);
                })
                .catch(function () {
                    if (runs[tableId] !== run) return;
                    if (++tries <= 2) { setTimeout(step, 1500); return; }
                    if (pending) { table.draw(false); pending = false; } // the rows that did come in
                    note.html('<span class="text-danger">Some rows could not be loaded (' + next + ' of ' + total + '). Reload the page to see all.</span>');
                });
        }

        step();
    };
})();
