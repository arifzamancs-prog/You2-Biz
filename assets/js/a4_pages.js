/*
 * A4 pages on screen: a long report (one .page holding a table) is shown as A4 sheets, exactly as
 * it prints, with "Page X of N" at the foot of each, so any pages can be chosen in the print dialog.
 * The table header repeats on every sheet and a row is never split. What comes before the table
 * (heading, boxes) is on the first sheet; the table totals and what comes after it, on the last.
 *
 *   A4Pages.init({page: 'main.page', table: 'table.ledger'});
 *   A4Pages.refresh();   // after rows were shown or hidden (search)
 *
 * Phones keep the single scrolling page and get the sheets only while printing.
 */
(function () {
    var opts = null;
    var src = null;
    var sheets = [];
    var narrow = window.matchMedia('(max-width: 820px)');
    // stop(): back to the single page for good (e.g. while print settings are being arranged).
    var stopped = false;

    function addStyle() {
        if (document.getElementById('a4-pages-style')) return;
        var style = document.createElement('style');
        style.id = 'a4-pages-style';
        style.textContent =
            '.a4-sheet{position:relative}' +
            '.a4-page-no{position:absolute;left:0;right:0;bottom:6mm;text-align:center;font-size:10px;color:#6b7280}' +
            '@media print{@page{size:A4;margin:0}.a4-sheet{break-after:page;page-break-after:always}.a4-sheet.a4-last{break-after:auto;page-break-after:auto}}';
        document.head.appendChild(style);
    }

    function clear() {
        sheets.forEach(function (sheet) {
            if (sheet.parentNode) sheet.parentNode.removeChild(sheet);
        });
        sheets = [];
        if (src) src.style.display = '';
    }

    // A sheet is the report's own .page box (same look) with a fixed A4 size.
    function prepare(sheet) {
        sheet.classList.add('a4-sheet');
        sheet.style.display = '';
        sheet.style.width = '210mm';
        sheet.style.height = '297mm';
        sheet.style.minHeight = '0';
        sheet.style.maxWidth = 'none';
        sheet.style.overflow = 'hidden';
        sheet.style.boxSizing = 'border-box';
        sheet.style.padding = opts.padding;
        Array.prototype.forEach.call(sheet.querySelectorAll('[id]'), function (el) { el.removeAttribute('id'); });
        Array.prototype.forEach.call(sheet.querySelectorAll('script'), function (el) { el.parentNode.removeChild(el); });
        src.parentNode.insertBefore(sheet, src);
        sheets.push(sheet);
        return sheet;
    }

    function overflows(sheet) {
        return sheet.scrollHeight > sheet.clientHeight + 1;
    }

    function paginate() {
        clear();
        if (!src || stopped) return;
        var srcTable = src.querySelector(opts.table);
        if (!srcTable || !srcTable.tBodies.length) return;

        var rows = Array.prototype.filter.call(srcTable.tBodies[0].rows, function (row) {
            return row.style.display !== 'none';
        });

        // First sheet: everything up to the table, with an empty table body.
        var first = src.cloneNode(true);
        var firstTable = first.querySelector(opts.table);
        var tfoot = firstTable.tFoot;
        if (tfoot) firstTable.removeChild(tfoot);
        var after = [];
        while (firstTable.nextSibling) {
            after.push(firstTable.nextSibling);
            firstTable.parentNode.removeChild(firstTable.nextSibling);
        }
        firstTable.tBodies[0].innerHTML = '';
        // Table with header only, for the next sheets.
        var emptyTable = firstTable.cloneNode(true);

        var sheet = prepare(first);
        var body = firstTable.tBodies[0];

        function nextTableSheet() {
            var next = src.cloneNode(false);
            next.appendChild(emptyTable.cloneNode(true));
            sheet = prepare(next);
            body = sheet.querySelector(opts.table).tBodies[0];
        }

        rows.forEach(function (row) {
            var copy = row.cloneNode(true);
            copy.style.display = '';
            body.appendChild(copy);
            if (overflows(sheet) && body.rows.length > 1) {
                body.removeChild(copy);
                nextTableSheet();
                body.appendChild(copy);
            }
        });

        // Totals stay with at least the last row.
        if (tfoot) {
            var table = sheet.querySelector(opts.table);
            table.appendChild(tfoot);
            if (overflows(sheet) && body.rows.length > 1) {
                var last = body.rows[body.rows.length - 1];
                table.removeChild(tfoot);
                body.removeChild(last);
                nextTableSheet();
                body.appendChild(last);
                sheet.querySelector(opts.table).appendChild(tfoot);
            }
        }

        // Signatures, "Powered by" and the like, on a new sheet when the last one is full.
        after.forEach(function (node) {
            sheet.appendChild(node);
            if (node.nodeType === 1 && overflows(sheet) && sheet.children.length > 1) {
                sheet.removeChild(node);
                sheet = prepare(src.cloneNode(false));
                sheet.appendChild(node);
            }
        });

        sheets[sheets.length - 1].classList.add('a4-last');
        if (sheets.length > 1) {
            sheets.forEach(function (page, index) {
                var number = document.createElement('div');
                number.className = 'a4-page-no';
                number.textContent = 'Page ' + (index + 1) + ' of ' + sheets.length;
                page.appendChild(number);
            });
        }
        src.style.display = 'none';
    }

    function refresh() {
        if (narrow.matches) clear();
        else paginate();
    }

    window.A4Pages = {
        init: function (options) {
            opts = {page: 'main.page', table: 'table', padding: '14mm 12mm'};
            for (var key in options) opts[key] = options[key];
            src = document.querySelector(opts.page);
            if (!src) return;
            addStyle();
            if (document.readyState === 'complete') refresh();
            else window.addEventListener('load', refresh);
            if (narrow.addEventListener) narrow.addEventListener('change', refresh);
            window.addEventListener('beforeprint', paginate);
            window.addEventListener('afterprint', refresh);
        },
        refresh: refresh,
        stop: function () { stopped = true; clear(); }
    };
})();
