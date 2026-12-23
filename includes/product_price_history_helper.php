<?php
// Create / Edit Invoice: the mouse resting on a line's Price box shows that product's last 3 sales
// (date, price, qty, invoice no, customer) in a small box (sales/product_price_history.php).
function product_price_history_script()
{
    $url = json_encode(app_path('sales/product_price_history.php'));
    return <<<HTML
<style>
#pph-tip{position:absolute;z-index:2000;background:#fff;border:1px solid #cfd8e3;border-radius:6px;box-shadow:0 6px 18px rgba(0,0,0,.12);padding:6px 8px;font-size:12px;min-width:250px;display:none}
#pph-tip .pph-title{font-weight:700;color:#495057;margin-bottom:3px}
#pph-tip table{width:100%;border-collapse:collapse}
#pph-tip td{padding:2px 4px;border-top:1px solid #eef1f4;white-space:nowrap}
#pph-tip td.pph-price{font-weight:700;text-align:right}
#pph-tip .pph-muted{color:#8a94a1}
</style>
<script>
(function () {
    var url = {$url}, cache = {}, tip = null, current = null, timer = null;
    function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]; }); }
    function box() {
        if (!tip) { tip = document.createElement('div'); tip.id = 'pph-tip'; document.body.appendChild(tip); }
        return tip;
    }
    function place(input) {
        var r = input.getBoundingClientRect(), t = box();
        t.style.left = (window.pageXOffset + r.left) + 'px';
        t.style.top = (window.pageYOffset + r.bottom + 4) + 'px';
    }
    function render(input, rows) {
        if (current !== input) return;
        var html = '<div class="pph-title">Last sales</div>';
        if (!rows.length) html += '<div class="pph-muted">Not sold before.</div>';
        else {
            html += '<table>';
            rows.forEach(function (row) {
                html += '<tr><td>' + esc(row.date) + '</td><td class="pph-price">' + esc(row.price) + '</td><td class="pph-muted">× ' + esc(row.qty) + '</td><td class="pph-muted">' + esc(row.customer) + '</td></tr>';
            });
            html += '</table>';
        }
        var t = box(); t.innerHTML = html; place(input); t.style.display = 'block';
    }
    function show(input) {
        var row = input.closest('tr'), select = row ? row.querySelector('select[name="product_id[]"]') : null;
        var id = select ? parseInt(select.value, 10) : 0;
        if (!id) return;
        current = input;
        if (cache[id]) { render(input, cache[id]); return; }
        fetch(url + '?product_id=' + id, {credentials: 'same-origin'})
            .then(function (r) { return r.json(); })
            .then(function (data) { cache[id] = (data && data.rows) || []; render(input, cache[id]); })
            .catch(function () {});
    }
    function hide() { current = null; if (tip) tip.style.display = 'none'; }
    document.addEventListener('mouseover', function (e) {
        var input = e.target.closest ? e.target.closest('input[name="price[]"]') : null;
        if (!input || input === current) return;
        clearTimeout(timer);
        timer = setTimeout(function () { show(input); }, 250);
    });
    document.addEventListener('mouseout', function (e) {
        var input = e.target.closest ? e.target.closest('input[name="price[]"]') : null;
        if (!input) return;
        clearTimeout(timer);
        hide();
    });
    // A new product on the line: its own history next time.
    document.addEventListener('change', function (e) { if (e.target && e.target.name === 'product_id[]') hide(); });
})();
</script>
HTML;
}
