/*
 * Report print on a POS (thermal) roll: when Admin -> Printing Option is POS Print, a report's
 * Print button calls posReportPrint() instead of window.print(). The report header and its tables
 * are copied into a small window sized to the roll (80mm / 58mm), every row of a list included
 * (not only the page on screen), hidden columns and the Action column left out. The page height is
 * measured so the printer feeds only as much paper as the report needs.
 * Any other print style keeps the normal A4 print (window.print()).
 * Settings come from printing_pos_report_script() (includes/printing_helper.php): window.POS_REPORT.
 */
(function () {
    'use strict';

    function esc(text) {
        return String(text).replace(/[&<>"]/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]; });
    }

    // A copy of the table with every row of the list (all DataTables pages, in the order and search
    // on screen) and without the Action column.
    function tableCopy(table) {
        var copy = table.cloneNode(false);
        copy.removeAttribute('id');
        copy.removeAttribute('style');
        copy.className = 'pr-table';
        var dt = (window.jQuery && jQuery.fn.DataTable && jQuery.fn.DataTable.isDataTable(table)) ? jQuery(table).DataTable() : null;
        ['thead', 'tbody', 'tfoot'].forEach(function (part) {
            var section = table.querySelector(':scope > ' + part);
            if (!section) return;
            var target = section.cloneNode(false);
            var rows = (part === 'tbody' && dt) ? dt.rows({search: 'applied', order: 'applied'}).nodes().toArray() : Array.prototype.slice.call(section.rows);
            rows.forEach(function (row) { target.appendChild(row.cloneNode(true)); });
            copy.appendChild(target);
        });
        copy.querySelectorAll('.report-action-column, .tt-resizer').forEach(function (el) { el.parentNode && el.parentNode.removeChild(el); });
        // A column folded away on a phone screen still prints; links print as plain text.
        copy.querySelectorAll('th, td').forEach(function (cell) {
            cell.classList.remove('dtr-hidden', 'sorting', 'sorting_asc', 'sorting_desc');
            cell.style.display = '';
            cell.style.width = '';
            cell.removeAttribute('title');
        });
        copy.querySelectorAll('a').forEach(function (a) { a.replaceWith(document.createTextNode(a.textContent)); });
        copy.querySelectorAll('.btn, button, input, .dtr-control').forEach(function (el) { el.parentNode && el.parentNode.removeChild(el); });
        return copy.outerHTML;
    }

    function headerHtml() {
        var header = document.querySelector('.report-print-header');
        if (header) {
            var copy = header.cloneNode(true);
            copy.className = 'pr-header';
            copy.removeAttribute('style');
            return copy.outerHTML;
        }
        var title = document.querySelector('.card-title');
        return '<div class="pr-header"><div class="report-print-title">' + esc(title ? title.textContent.trim() : document.title) + '</div></div>';
    }

    window.posReportPrint = function (options) {
        var cfg = window.POS_REPORT || {};
        if (!cfg.enabled) { window.print(); return; }
        options = options || {};
        var tables = Array.prototype.slice.call(document.querySelectorAll(options.tables || '#example1'));
        if (!tables.length) { window.print(); return; }

        var body = headerHtml();
        tables.forEach(function (table) {
            // A heading just above a table (h5 / h6) goes with it.
            var prev = table.previousElementSibling;
            if (prev && /^H[4-6]$/.test(prev.tagName) && tables.length > 1) body += '<div class="pr-sub">' + esc(prev.textContent.trim()) + '</div>';
            body += tableCopy(table);
        });
        body += '<div class="pr-foot">Printed: ' + esc(new Date().toLocaleString()) + '</div>';

        var narrow = !!cfg.narrow;
        var css = ''
            + '*{box-sizing:border-box;-webkit-print-color-adjust:exact;print-color-adjust:exact}'
            + '@page{size:' + cfg.width + ' 200mm;margin:' + cfg.margin + '}'
            + 'body{margin:0;background:#fff;color:#000;font-family:Arial,Helvetica,sans-serif;font-size:' + (narrow ? 9 : 10) + 'px;line-height:1.3}'
            + '.pr-wrap{width:' + cfg.width + ';padding:' + cfg.margin + ';margin:0 auto}'
            + '@media print{.pr-wrap{width:auto;padding:0}}'
            + '.pr-header{text-align:center;border-bottom:1px dashed #000;padding-bottom:5px;margin-bottom:6px}'
            + '.pr-header h2{font-size:' + (narrow ? 12 : 14) + 'px;margin:0 0 2px;font-weight:700}'
            + '.pr-header .report-print-title{font-weight:700;text-transform:uppercase;margin-top:5px;font-size:' + (narrow ? 10 : 11) + 'px}'
            + '.pr-header .report-print-range{margin-top:2px}'
            + '.pr-sub{font-weight:700;margin:8px 0 3px}'
            + '.pr-table{width:100%;border-collapse:collapse;margin-bottom:6px}'
            + '.pr-table th,.pr-table td{border-bottom:1px dashed #999;padding:3px 2px;text-align:right;vertical-align:top;font-size:inherit;word-break:break-word}'
            + '.pr-table th:first-child,.pr-table td:first-child{text-align:left}'
            + '.pr-table thead th{font-size:' + (narrow ? 7.5 : 8.5) + 'px;text-transform:uppercase;border-bottom:1px solid #000;font-weight:700}'
            + '.pr-table tfoot th,.pr-table tfoot td{border-top:1px solid #000;border-bottom:0;font-weight:700}'
            + '.pr-table small{font-size:85%}'
            + '.pr-foot{text-align:center;border-top:1px dashed #000;margin-top:6px;padding-top:4px;font-size:90%}';

        var win = window.open('', '_blank', 'width=420,height=700');
        if (!win) { window.print(); return; }
        win.document.open();
        win.document.write('<!DOCTYPE html><html><head><meta charset="utf-8"><title>' + esc(document.title) + '</title><style id="pr-base">' + css + '</style></head><body><div class="pr-wrap">' + body + '</div></body></html>');
        win.document.close();

        var printed = false;
        function go() {
            if (printed) return;
            printed = true;
            // CSS pixels are 96 per inch: page height = report height plus the margins and a small buffer.
            var wrap = win.document.querySelector('.pr-wrap');
            var heightMm = Math.max(60, Math.ceil(wrap.scrollHeight * 25.4 / 96) + 12);
            var page = win.document.createElement('style');
            page.textContent = '@page{size:' + cfg.width + ' ' + heightMm + 'mm;margin:' + cfg.margin + '}';
            win.document.head.appendChild(page);
            win.addEventListener('afterprint', function () { setTimeout(function () { try { win.close(); } catch (e) {} }, 100); });
            win.focus();
            win.print();
        }
        if (win.document.readyState === 'complete') setTimeout(go, 150);
        else win.addEventListener('load', function () { setTimeout(go, 150); });
        setTimeout(go, 1200);
    };
})();
