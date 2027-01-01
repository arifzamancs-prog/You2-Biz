/*
 * Table tools for a DataTables list (Invoice List …): drag a column's right edge to make it wider or
 * narrower, and "Columns" to hide / show columns. Both are remembered in this browser for the page
 * (localStorage), by column name. "Reset" in the Columns menu brings the table back as it was.
 * The date filter: a form marked data-table-filter in the same card as the table is made compact and
 * put on the table's top line, between "Show entries" and "Search".
 * Every list gets this by itself: the footer calls TableTools.auto(), so each DataTable (also on new
 * pages) has it on screens 768 px and wider (narrow screens keep DataTables' Responsive instead).
 * A table can opt out with data-no-table-tools.
 * A table that is not a DataTable (its own paging / search) gets the same with
 * data-table-tools="<selector of its Search box or label>": the icon goes right of it.
 */
(function () {
    var css = ''
        + '.tt-th{position:relative}'
        + '.tt-grip{position:absolute;top:0;right:0;width:8px;height:100%;cursor:col-resize;z-index:3}'
        + '.tt-grip:hover,.tt-grip.tt-on{background:rgba(13,110,253,.35)}'
        + 'body.tt-resizing,body.tt-resizing *{cursor:col-resize!important;user-select:none!important}'
        + 'table.tt-fixed td,table.tt-fixed th{overflow:hidden;text-overflow:ellipsis;box-sizing:border-box}'
        // a narrow column cuts its heading (…) instead of wrapping it letter by letter into a tall header row
        + 'table.tt-fixed thead th{white-space:nowrap!important}'
        + '.tt-grip{touch-action:none}'
        + '.tt-menu{min-width:200px;max-height:60vh;overflow:auto;padding:.4rem .6rem}'
        + '.tt-menu label{display:flex;align-items:center;gap:6px;margin:0;padding:3px 0;font-weight:400;cursor:pointer;white-space:nowrap}'
        + '.tt-filter{display:flex;align-items:center;justify-content:flex-end;gap:6px;flex-wrap:nowrap}'
        + '.tt-filter .dataTables_filter label{margin:0;white-space:nowrap}'
        + '.tt-filter .dropdown-toggle::after{display:none}'
        + '.tt-filter .dataTables_filter{margin:0}'
        // the date filter on the top line: one compact row (labels beside their boxes)
        + '.tt-compact,.tt-compact .row,.tt-compact .form-row{display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin:0!important}'
        + '.tt-compact [class*="col-"],.tt-compact .col{flex:0 0 auto!important;width:auto!important;max-width:none!important;padding:0!important;margin:0!important}'
        + '.tt-compact .form-group,.tt-compact div{display:flex;align-items:center;gap:4px;margin:0!important}'
        + '.tt-compact label{margin:0!important;white-space:nowrap;font-weight:600;font-size:.875rem}'
        + '.tt-compact .form-control,.tt-compact .custom-select{height:31px;padding:.2rem .5rem;font-size:.875rem;width:auto;min-width:0}'
        + '.tt-compact input[type=date]{width:145px}'
        + '.tt-compact .btn{padding:.25rem .6rem;font-size:.875rem;width:auto!important}'
        + '.tt-compact small,.tt-compact .form-text{display:none}';

    function addStyle() {
        if (document.getElementById('tt-style')) return;
        var style = document.createElement('style');
        style.id = 'tt-style';
        style.textContent = css;
        document.head.appendChild(style);
    }
    function load(key) { try { return JSON.parse(localStorage.getItem(key) || '{}') || {}; } catch (e) { return {}; } }
    function store(key, data) { try { localStorage.setItem(key, JSON.stringify(data)); } catch (e) {} }
    // A column's name for the saved choices: data-tt-name, else data-filter-head (a heading whose text
    // follows a filter, e.g. "All Branch Stock" / "Gulshan Stock"), else its text.
    function colKey($, th, index) {
        return th.getAttribute('data-tt-name') || th.getAttribute('data-filter-head') || $.trim($(th).text()) || ('Column ' + (index + 1));
    }
    var MIN_W = 40, MAX_W = 1600;
    // Widths are set with !important, so a page's own column CSS (width:1%!important …) cannot squeeze them.
    function setW(el, px) { ['width', 'min-width', 'max-width'].forEach(function (p) { el.style.setProperty(p, px + 'px', 'important'); }); }
    function clearW(el) { ['width', 'min-width', 'max-width'].forEach(function (p) { el.style.removeProperty(p); }); }
    function esc(text) { var d = document.createElement('div'); d.textContent = text; return d.innerHTML; }

    // dt: the DataTable API, or null for a plain table (columns hidden with CSS).
    function setup(options, $, table, dt) {
        if (table.data('tt-ready')) return;
        table.data('tt-ready', 1);
        addStyle();
        if (!dt && !table.attr('id')) table.attr('id', 'tt-plain-' + $('table').index(table));
        var plainHidden = {}, plainStyle = null;
        function plainVisible(index, show) {
            if (show) delete plainHidden[index]; else plainHidden[index] = 1;
            if (!plainStyle) { plainStyle = document.createElement('style'); document.head.appendChild(plainStyle); }
            var id = '#' + table.attr('id');
            plainStyle.textContent = Object.keys(plainHidden).map(function (i) {
                var n = parseInt(i, 10) + 1;
                return [' > thead > tr', ' > tbody > tr', ' > tfoot > tr'].map(function (part) { return id + part + ' > :nth-child(' + n + ')'; }).join(',') + '{display:none}';
            }).join('');
            if (Object.keys(plainHidden).length) table.find('colgroup').remove(); // fixed column sizes no longer fit
        }
        function setVisible(index, show) { if (dt) dt.column(index).visible(show, false); else plainVisible(index, show); }
        function redraw() { if (dt) dt.columns.adjust().draw(false); else { grips(); layout(); } }
        var key = 'table-tools:' + location.pathname + ':' + (table.attr('id') || ('table' + $('table').index(table)));
        var saved = load(key);
        saved.hidden = Array.isArray(saved.hidden) ? saved.hidden : [];
        saved.widths = saved.widths && typeof saved.widths === 'object' ? saved.widths : {};
        // A width saved in a bad moment (too narrow, too wide, not a number) is dropped.
        Object.keys(saved.widths).forEach(function (n) {
            var w = saved.widths[n];
            if (typeof w !== 'number' || !isFinite(w) || w < MIN_W || w > MAX_W) delete saved.widths[n];
        });
        var wrap = dt ? table.closest('.dataTables_wrapper') : $();
        var top = wrap.children('.row').first();

        // Column names (the header text), by index.
        var names = [];
        var labels = [];
        if (dt) dt.columns().every(function (index) { var th = this.header(); names[index] = colKey($, th, index); labels[index] = $.trim($(th).text()) || names[index]; });
        else table.find('thead tr').last().children('th,td').each(function (index) { names[index] = colKey($, this, index); labels[index] = $.trim($(this).text()) || names[index]; });

        // The middle form (date filter …) between "Show entries" and "Search".
        if (options.middle && top.children().length >= 2) {
            var form = $(options.middle);
            if (form.length) {
                top.addClass('align-items-center');
                top.children().eq(0).attr('class', 'col-md');
                top.children().eq(1).attr('class', 'col-md');
                var oldPlace = form.parent();
                form.removeClass('mb-2 mb-3 mb-4').addClass('tt-compact');
                $('<div class="col-md-auto d-flex justify-content-center"></div>').append(form).insertBefore(top.children().eq(1));
                // The place it left, now empty (a card header or a row), is not shown.
                if (oldPlace.length && !oldPlace.is('.card, body') && $.trim(oldPlace.text()) === '' && oldPlace.find('input, select, button, table, img, canvas').length === 0) oldPlace.hide();
            }
        }

        // Columns menu, left of Search.
        var filter = wrap.find('.dataTables_filter').first();
        var holder = $('<div class="tt-filter"></div>');
        var menuWrap = $('<div class="dropdown"><button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" title="Show or hide columns" aria-label="Show or hide columns"><i class="fas fa-columns"></i></button><div class="dropdown-menu dropdown-menu-right tt-menu"></div></div>');
        var menu = menuWrap.find('.tt-menu');
        menu.on('click', function (e) { e.stopPropagation(); }); // ticking keeps the menu open
        names.forEach(function (name, index) {
            var row = $('<label><input type="checkbox"> ' + esc(labels[index]) + '</label>');
            row.find('input').prop('checked', saved.hidden.indexOf(name) < 0).on('change', function () {
                var show = this.checked;
                if (!show && menu.find('input:checked').length === 0) { this.checked = true; return; } // keep at least one
                setVisible(index, show);
                saved.hidden = saved.hidden.filter(function (n) { return n !== name; });
                if (!show) saved.hidden.push(name);
                store(key, saved);
                redraw();
            });
            menu.append(row);
        });
        menu.append('<div class="dropdown-divider"></div>');
        $('<a href="#" class="small"><i class="fas fa-undo mr-1"></i>Reset columns</a>').on('click', function (e) {
            e.preventDefault();
            store(key, {});
            saved = {hidden: [], widths: {}};
            menu.find('input').prop('checked', true);
            names.forEach(function (name, index) { setVisible(index, true); });
            table.removeClass('tt-fixed').css({tableLayout: ''});
            clearW(table[0]);
            table.find('thead th').each(function () { clearW(this); });
            redraw();
        }).appendTo(menu);
        var anchor = dt ? $() : $(options.anchor || null).first();
        if (filter.length) {
            filter.before(holder);
            holder.append(filter).append(menuWrap); // the Columns button right of Search
        } else if (anchor.length) {
            anchor.before(holder);
            holder.append(anchor).append(menuWrap); // a plain table: right of its own Search
        } else if (top.length) {
            top.children().last().append(menuWrap);
        } else {
            var place = table.closest('.table-responsive');
            $('<div class="d-flex justify-content-end mb-2"></div>').append(menuWrap).insertBefore(place.length ? place : table);
        }

        // Saved hidden columns.
        names.forEach(function (name, index) { if (saved.hidden.indexOf(name) >= 0) setVisible(index, false); });

        // Resize: a grip on each header's right edge. While a width is set, the table uses fixed column
        // widths, so dragging one column moves only that column (the table grows or shrinks and scrolls
        // sideways when it is wider than the page), smoothly (one change per frame).
        function headerName(th) { return colKey($, th, $(th).index()); }
        function visibleHeaders() { return table.find('thead th').filter(function () { return this.offsetParent !== null; }); }
        function natural() {
            table.removeClass('tt-fixed').css({tableLayout: ''});
            clearW(table[0]);
            table.find('thead th').each(function () { clearW(this); });
        }
        function layout() {
            var ths = visibleHeaders();
            var used = ths.filter(function () { return saved.widths[headerName(this)]; }).length;
            if (!used) { natural(); return; }
            // Not on screen yet (a hidden tab, still loading): sized later, when it is drawn again.
            if (!table[0].offsetWidth) return;
            // Natural widths first (for columns never resized), then the saved ones.
            table.find('colgroup').remove(); // a page's own fixed column sizes give way to the user's
            table.removeClass('tt-fixed').css({tableLayout: 'auto', minWidth: '0'});
            clearW(table[0]);
            ths.each(function () { clearW(this); });
            var widths = ths.map(function () { return saved.widths[headerName(this)] || this.offsetWidth; }).get();
            // Every column's width is set firmly (!important), not only the one dragged: a page's own
            // column CSS (e.g. "width:auto!important" on Sale Price) would otherwise win on the others,
            // that column would take the spare room and a neighbour (Stock) was squeezed to nothing.
            ths.each(function (i) { setW(this, widths[i]); });
            table.addClass('tt-fixed').css({tableLayout: 'fixed'});
            table[0].style.setProperty('width', widths.reduce(function (a, b) { return a + b; }, 0) + 'px', 'important');
        }
        function grips() {
            table.find('thead th').each(function () {
                var th = this;
                $(th).addClass('tt-th');
                if ($(th).children('.tt-grip').length) return;
                var grip = $('<span class="tt-grip" title="Drag to change the width"></span>').appendTo(th);
                grip.on('click', function (e) { e.stopPropagation(); e.preventDefault(); }); // no sorting
                grip[0].addEventListener('pointerdown', function (e) {
                    if (e.button !== 0) return;
                    e.preventDefault();
                    e.stopPropagation();
                    // Every visible column keeps its present width; only this one changes.
                    visibleHeaders().each(function () { saved.widths[headerName(this)] = this.offsetWidth; });
                    layout();
                    var startX = e.clientX, startW = th.offsetWidth, tableW = table[0].offsetWidth, next = startW, frame = 0;
                    grip.addClass('tt-on');
                    $('body').addClass('tt-resizing');
                    try { grip[0].setPointerCapture(e.pointerId); } catch (x) {}
                    function apply() {
                        frame = 0;
                        setW(th, next);
                        table[0].style.setProperty('width', (tableW + next - startW) + 'px', 'important');
                    }
                    function move(m) {
                        next = Math.min(MAX_W, Math.max(MIN_W, Math.round(startW + m.clientX - startX)));
                        if (!frame) frame = requestAnimationFrame(apply);
                    }
                    function up() {
                        grip[0].removeEventListener('pointermove', move);
                        grip[0].removeEventListener('pointerup', up);
                        grip[0].removeEventListener('pointercancel', up);
                        if (frame) { cancelAnimationFrame(frame); apply(); }
                        grip.removeClass('tt-on');
                        $('body').removeClass('tt-resizing');
                        saved.widths[headerName(th)] = Math.min(MAX_W, Math.max(MIN_W, next));
                        store(key, saved);
                    }
                    grip[0].addEventListener('pointermove', move);
                    grip[0].addEventListener('pointerup', up);
                    grip[0].addEventListener('pointercancel', up);
                });
            });
        }
        grips();
        layout();
        if (dt) {
            table.on('column-visibility.dt', function () { grips(); layout(); });
            table.on('draw.dt', function () { grips(); if (!table.hasClass('tt-fixed')) layout(); });
        }
    }

    function autoSetup($, table) {
        if (table.is('[data-no-table-tools]') || table.data('tt-ready') || !table.find('thead th').length) return;
        if (!$.fn.dataTable.isDataTable(table[0])) return;
        var card = table.closest('.card'), form = card.find('form[data-table-filter]').first(), emptied = null;
        if (!form.length) {
            // The filter alone in the card just above the table: it moves up, and that card (left empty) is hidden.
            var above = card.prevAll('.card').first(), alone = above.find('form[data-table-filter]').first();
            if (alone.length && above.find('.card-header').length === 0 && $.trim(above.text()) === $.trim(alone.text())) { form = alone; emptied = above; }
        }
        setup({middle: form}, $, table, table.DataTable());
        if (emptied && form.closest('.dataTables_wrapper').length) emptied.hide();
    }

    window.TableTools = {
        // Every DataTable on the page (the footer calls this once, before the tables start).
        auto: function () {
            var $ = window.jQuery;
            if (!$ || !$.fn.dataTable || window.innerWidth < 768) return;
            $(document).on('init.dt', function (e, settings) {
                var table = $(settings.nTable);
                setTimeout(function () { autoSetup($, table); }, 0);
            });
            $(function () { setTimeout(function () {
                $('table').each(function () { autoSetup($, $(this)); });
                // Plain tables (their own paging / search): data-table-tools="<their Search box>".
                $('table[data-table-tools]').each(function () {
                    var table = $(this);
                    if (table.is('[data-no-table-tools]') || table.data('tt-ready') || $.fn.dataTable.isDataTable(this)) return;
                    setup({anchor: table.attr('data-table-tools')}, $, table, null);
                });
            }, 0); });
        },
        init: function (options) {
            var $ = window.jQuery;
            if (!$ || !$.fn.dataTable) return;
            var run = function () {
                var table = $(options.table);
                if (table.length && $.fn.dataTable.isDataTable(table[0])) setup(options, $, table, table.DataTable());
            };
            $(document).on('init.dt', function (e, settings) { if ($(settings.nTable).is(options.table)) run(); });
            $(run);
        }
    };
})();
