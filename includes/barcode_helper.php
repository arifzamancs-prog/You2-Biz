<?php

require_once __DIR__ . '/product_category_helper.php';

// One fixed barcode per product, and per variant when the product has variants.
function ensure_product_barcode_table($conn)
{
    static $done = false;

    if($done){
        return;
    }

    $done = true;
    mysqli_query(
        $conn,
        "CREATE TABLE IF NOT EXISTS product_barcodes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            product_id INT NOT NULL,
            variant_name VARCHAR(100) NOT NULL DEFAULT '',
            barcode VARCHAR(64) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_product_barcode_value (user_id, barcode),
            UNIQUE KEY uniq_product_barcode_item (user_id, product_id, variant_name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

// Code128 prints plain ASCII only; anything else is left out of the barcode value.
function product_barcode_clean($value)
{
    return strtoupper(preg_replace('/[^A-Za-z0-9\-\.]/', '', (string)$value));
}

// The product Code when it can be printed, otherwise "P" + product id.
function product_barcode_base($product)
{
    $code = product_barcode_clean($product['sku'] ?? '');

    return $code !== '' ? substr($code, 0, 40) : 'P' . str_pad((string)(int)$product['id'], 6, '0', STR_PAD_LEFT);
}

// [product_id => [variant_name => barcode]] for the given products, creating missing barcodes.
// $items: [['product' => product row, 'variant' => variant name], ...]
function product_barcodes_for_items($conn, $user_id, $items)
{
    ensure_product_barcode_table($conn);
    $user_id = (int)$user_id;
    $map = [];
    $used = [];
    $result = mysqli_query($conn, "SELECT product_id, variant_name, barcode FROM product_barcodes WHERE user_id={$user_id}");

    $by_lower = [];
    while($row = mysqli_fetch_assoc($result)){
        $map[(int)$row['product_id']][(string)$row['variant_name']] = $row['barcode'];
        $by_lower[(int)$row['product_id']][mb_strtolower((string)$row['variant_name'])] = (string)$row['variant_name'];
        $used[strtoupper($row['barcode'])] = true;
    }

    $insert = mysqli_prepare($conn, 'INSERT INTO product_barcodes (user_id, product_id, variant_name, barcode) VALUES (?,?,?,?)');
    $rename = mysqli_prepare($conn, 'UPDATE product_barcodes SET variant_name=? WHERE user_id=? AND product_id=? AND variant_name=?');

    foreach($items as $item){
        $product_id = (int)$item['product']['id'];
        $variant = (string)$item['variant'];

        if(isset($map[$product_id][$variant])){
            continue;
        }

        // The variant was renamed only in letter case (e.g. after a category change): keep its barcode.
        $saved_name = $by_lower[$product_id][mb_strtolower($variant)] ?? null;
        if($saved_name !== null && $saved_name !== $variant){
            mysqli_stmt_bind_param($rename, 'siis', $variant, $user_id, $product_id, $saved_name);
            if(mysqli_stmt_execute($rename)){
                $map[$product_id][$variant] = $map[$product_id][$saved_name];
                unset($map[$product_id][$saved_name]);
                $by_lower[$product_id][mb_strtolower($variant)] = $variant;
                continue;
            }
        }

        $value = product_barcode_base($item['product']);

        if($variant !== ''){
            $suffix = product_barcode_clean($variant);
            $value .= '-' . ($suffix !== '' ? substr($suffix, 0, 20) : 'V' . ((int)($item['position'] ?? 0) + 1));
        }

        $candidate = $value;

        for($n = 2; isset($used[strtoupper($candidate)]); $n++){
            $candidate = $value . '-' . $n;
        }

        mysqli_stmt_bind_param($insert, 'iiss', $user_id, $product_id, $variant, $candidate);

        if(mysqli_stmt_execute($insert)){
            $map[$product_id][$variant] = $candidate;
            $used[strtoupper($candidate)] = true;
        }
    }

    return $map;
}

// Scanner lookup for the sales screen: [CODE => [product_id, variant]] where variant is the variant
// name, '' for a product without variants, or null when the code names a product whose variant
// still has to be picked. It follows the same rules as the labels, so printed labels and product
// Codes (e.g. a maker's barcode saved as the Code) both scan.
// $products: rows with id and sku; $variant_map: [product_id => [variant names in label order]].
function product_barcode_lookup_map($conn, $user_id, $products, $variant_map)
{
    $map = [];
    $add = function($code, $product_id, $variant) use (&$map){
        $code = strtoupper(trim((string)$code));
        if($code !== '' && !isset($map[$code])){
            $map[$code] = [(int)$product_id, $variant];
        }
    };

    ensure_product_barcode_table($conn);
    $user_id = (int)$user_id;
    $result = mysqli_query($conn, "SELECT product_id, variant_name, barcode FROM product_barcodes WHERE user_id={$user_id}");

    while($row = mysqli_fetch_assoc($result)){
        // A product-level label of a product with variants: the variant is picked on the invoice.
        $variant = (string)$row['variant_name'];
        $current = array_map('strval', $variant_map[(int)$row['product_id']] ?? []);
        if($variant === '' && $current){
            $variant = null;
        }elseif($variant !== '' && !in_array($variant, $current, true)){
            // Label printed before the product's variants changed (e.g. a new category):
            // match the variant ignoring letter case, otherwise let the cashier pick it.
            $match = null;
            foreach($current as $name){
                if(mb_strtolower($name) === mb_strtolower($variant)){ $match = $name; break; }
            }
            $variant = $match !== null ? $match : ($current ? null : '');
        }
        $add($row['barcode'], $row['product_id'], $variant);
    }

    foreach($products as $product){
        $product_id = (int)$product['id'];
        $variants = array_values($variant_map[$product_id] ?? []);
        $whole = $variants ? null : '';
        $base = product_barcode_base($product);
        $add($base, $product_id, $whole);
        $add($product['sku'] ?? '', $product_id, $whole);
        $add('P' . str_pad((string)$product_id, 6, '0', STR_PAD_LEFT), $product_id, $whole);

        foreach($variants as $position => $variant){
            if((string)$variant === ''){
                continue;
            }
            $suffix = product_barcode_clean($variant);
            $add($base . '-' . ($suffix !== '' ? substr($suffix, 0, 20) : 'V' . ($position + 1)), $product_id, (string)$variant);
        }
    }

    // Serials in stock (Product Serial): scanning one adds its product with that serial.
    if(function_exists('product_serial_scan_map')){
        foreach(product_serial_scan_map($conn, $user_id) as $code => $hit){
            if(!isset($map[$code])) $map[$code] = $hit;
        }
    }

    return $map;
}

// The reader helper (assets/js/barcode_reader.js): gets the real code back when the keyboard is in
// Bangla (Avro / Bijoy), Caps Lock is on or another layout is set. Loaded once per page.
function barcode_reader_script_tag()
{
    static $done = false;
    if ($done) return '';
    $done = true;
    $file = dirname(__DIR__) . '/assets/js/barcode_reader.js';
    return '<script src="' . htmlspecialchars(app_path('assets/js/barcode_reader.js') . '?v=' . (int)@filemtime($file)) . '"></script>';
}

// The scan box shown above the product lines of the sales screen.
// "+ Add New" beside the Product heading (Create Invoice, Purchase): opens the Add Product form in a
// popup; '' without the Products permission.
function quick_add_product_button_html($class = 'ml-2')
{
    if (function_exists('manager_has_permission') && !manager_has_permission('products')) return '';
    return '<a href="' . htmlspecialchars(app_path('products/create.php')) . '" class="btn btn-outline-success btn-xs py-0 px-1 font-weight-normal quick-add-product ' . $class . '" title="Add a new product without leaving this page"><i class="fas fa-plus mr-1"></i>Add New</a>';
}

// Its popup and what happens after the save (assets/js/quick_add_product.js); $table: the lines table.
function quick_add_product_script($table)
{
    if (function_exists('manager_has_permission') && !manager_has_permission('products')) return '';
    require_once __DIR__ . '/quick_add_helper.php';
    $v = static fn($file) => htmlspecialchars(app_path('assets/js/' . $file) . '?v=' . @filemtime(dirname(__DIR__) . '/assets/js/' . $file));
    return modal_create_script_tag() . '<script src="' . $v('quick_add_product.js') . '"></script>'
        . '<script>jQuery(function(){ if(window.QuickAddProduct) QuickAddProduct.init({button: ".quick-add-product", table: ' . json_encode((string)$table) . ', url: ' . json_encode(app_path('products/create.php')) . '}); });</script>';
}

// $after: shown right of the box (Create Invoice: the Add New Product button).
function barcode_scan_input_html($after = '')
{
    return '<div class="d-flex flex-wrap align-items-center mb-2">
        <div class="input-group" style="max-width:420px">
            <div class="input-group-prepend"><span class="input-group-text"><i class="fas fa-barcode"></i></span></div>
            <input type="text" id="barcode-scan" class="form-control" placeholder="Scan barcode or type code and press Enter" autocomplete="off">
        </div>
        ' . $after . '
        <small id="barcode-scan-message" class="ml-2"></small>
    </div>';
}

// Adds the scanned product to #productTable: a repeat scan of the same item raises its Qty.
// Works with the product lines of both apps (.product select, .qty, .variant-choice-input, #addRow).
function barcode_scan_script($map)
{
    return barcode_reader_script_tag() . '<script>
(function(){
    const barcodeMap = ' . json_encode($map, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_FORCE_OBJECT) . ';
    const input = document.getElementById("barcode-scan");
    const message = $("#barcode-scan-message");
    if(!input) return;

    // Each part is its own span, so the fixed words can be translated (Bangla) apart from names and codes.
    function say(ok, parts){
        message.empty().toggleClass("text-success", ok).toggleClass("text-danger", !ok);
        parts.forEach(function(part, i){ message.append(i ? " " : "").append($("<span>").text(part)); });
    }

    function chosenVariant(row){
        const checked = row.find(".variant-choice-input:checked");
        if(!checked.length) return null;
        return checked.val() === "__none__" ? "" : checked.val();
    }

    // Ticks the variant once the line has its variant boxes (they may arrive by AJAX).
    function pickVariant(row, variant, tries){
        const box = row.find(".variant-choice-input").filter(function(){
            return this.value.toLowerCase() === String(variant).toLowerCase() || (variant === "" && this.value === "__none__");
        });
        if(box.length){
            if(!box.prop("checked")) box.prop("checked", true).trigger("change");
            return;
        }
        if(tries > 0) setTimeout(function(){ pickVariant(row, variant, tries - 1); }, 100);
    }

    // raw: the text as it arrived; keys: the same scan from the physical keys (barcode_reader.js).
    // The first likely form that is a known code wins (Avro / Bijoy / Caps Lock do not matter).
    function addScanned(raw, keys){
        const reader = window.BarcodeReader;
        const tries = reader ? reader.candidates(raw, keys) : [String(raw || "").trim().toUpperCase()];
        let code = tries.find(function(value){ return barcodeMap[value]; }) || (reader ? reader.normalize(keys || raw) : tries[0]) || "";
        if(!code) return;
        const hit = barcodeMap[code];
        if(!hit && reader && reader.keyboardMessage(raw)){
            say(false, ["No product found for barcode", code, "-", reader.keyboardMessage(raw)]);
            return;
        }
        const productId = hit ? String(hit[0]) : "";
        const variant = hit ? hit[1] : null;
        const serial = hit && hit[2] ? String(hit[2]) : "";
        const option = productId ? $("#productTable tbody tr:first .product option[value=\"" + productId + "\"]") : $();
        if(!hit || !option.length){
            say(false, ["No product found for barcode", code]);
            return;
        }
        const name = $.trim(option.first().text()) + (variant ? " - " + variant : "");
        const rows = $("#productTable tbody tr");
        // A scanned serial is written in the serial field of its line.
        const serialsOf = function(row){ return String(row.find(".iw-serial").val() || "").split(/[\r\n,]+/).map(function(v){ return v.trim(); }).filter(Boolean); };
        const putSerial = function(row){ if(!serial) return; const list = serialsOf(row); list.push(serial); row.find(".iw-serial").val(list.join(", ")); };
        if(serial){
            const used = rows.filter(function(){ return serialsOf($(this)).some(function(v){ return v.toLowerCase() === serial.toLowerCase(); }); });
            if(used.length){ say(false, ["Serial already on this invoice:", serial]); return; }
        }

        // Same product (and same variant) already on the invoice: one more of it.
        const same = rows.filter(function(){
            const row = $(this);
            if(row.find(".product").val() !== productId) return false;
            if(variant === null) return false;
            if(row.data("has-variants") === true) return variant !== "" && chosenVariant(row) === variant;
            return variant === "";
        }).first();
        if(same.length){
            const qty = same.find(".qty");
            // With serials, the quantity grows only when every piece already has its serial.
            if(!serial || serialsOf(same).length >= (parseFloat(qty.val()) || 0)) qty.val((parseFloat(qty.val()) || 0) + 1).trigger("change");
            putSerial(same);
            say(true, serial ? [name, "Qty", qty.val(), "SN", serial] : [name, "Qty", qty.val()]);
            return;
        }

        let row = rows.filter(function(){ return !$(this).find(".product").val(); }).first();
        if(!row.length){
            $("#addRow").trigger("click");
            row = $("#productTable tbody tr:last");
        }
        row.find(".qty").val(1);
        row.find(".product").val(productId).trigger("change");
        if(variant !== null && variant !== "") pickVariant(row, variant, 100);
        putSerial(row);
        say(true, variant === null ? ["Added:", name, "Select the variant."] : (serial ? ["Added:", name, "SN", serial] : ["Added:", name]));
    }

    const boxKeys = window.BarcodeReader ? new BarcodeReader.Recorder() : null;
    input.addEventListener("keydown", function(event){
        if(event.key !== "Enter"){
            if(boxKeys){ if(input.value === "") boxKeys.reset(); boxKeys.add(event); }
            return;
        }
        event.preventDefault();
        addScanned(input.value, boxKeys && boxKeys.text.length === input.value.length ? boxKeys.keys : "");
        if(boxKeys) boxKeys.reset();
        input.value = "";
    });

    // A scanner types very fast and ends with Enter. When nothing else has the focus, a scan still lands here.
    const pageKeys = window.BarcodeReader ? new BarcodeReader.Recorder() : null;
    let buffer = "", last = 0;
    document.addEventListener("keydown", function(event){
        const target = event.target;
        if(target === input || /^(INPUT|TEXTAREA|SELECT)$/.test(target.tagName) || target.isContentEditable) return;
        const now = Date.now();
        if(now - last > 60){ buffer = ""; if(pageKeys) pageKeys.reset(); }
        last = now;
        if(event.key === "Enter"){
            const keys = pageKeys ? pageKeys.keys : "";
            const known = (window.BarcodeReader ? BarcodeReader.candidates(buffer, keys) : [buffer.trim().toUpperCase()]).some(function(value){ return barcodeMap[value]; });
            // Short product Codes (e.g. "02") count when they are a known barcode.
            if(buffer.length >= 3 || (buffer && known)){ event.preventDefault(); addScanned(buffer, keys); }
            buffer = "";
            if(pageKeys) pageKeys.reset();
        }else if(event.key.length === 1){
            buffer += event.key;
            if(pageKeys) pageKeys.add(event);
        }
    });
})();
</script>';
}

// Barcode Test (My Stock and Products, Inventory & Sales / Fashion Retail): nothing is shown
// until the scanner is triggered at a label or at a barcode on the screen; then a popup gives
// the result at once (it closes by itself, or on a click). No click is needed before the scan:
// the scanner's fast typing is caught anywhere on the page. The result uses the same lookup as the sales screen, so what passes here also
// scans on the invoice. A short beep says pass (high) or fail (low).
function barcode_test_panel_html($conn, $user_id)
{
    require_once __DIR__ . '/product_category_helper.php';
    $user_id = (int)$user_id;
    $products = [];
    $result = mysqli_query($conn, "SELECT id, product_name, sku, status FROM products WHERE user_id={$user_id} AND COALESCE(status,'active')<>'hidden'");
    while($result && $row = mysqli_fetch_assoc($result)){
        $products[] = $row;
    }
    $map = product_barcode_lookup_map($conn, $user_id, $products, product_variant_names_by_product($conn, $user_id));
    $names = [];
    foreach($products as $product){
        $names[(int)$product['id']] = [
            'name' => (string)$product['product_name'],
            'code' => (string)($product['sku'] ?? ''),
            'active' => ($product['status'] ?? 'active') === 'active',
        ];
    }
    $json = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_FORCE_OBJECT;

    return barcode_reader_script_tag() . '<div id="barcode-test-result" class="alert shadow" role="status" aria-live="assertive" style="display:none;position:fixed;top:70px;right:20px;z-index:2000;width:420px;max-width:calc(100vw - 40px);cursor:pointer" title="Click to close"></div>
<script>
(function(){
    var map = ' . json_encode($map, $json) . ';
    var names = ' . json_encode($names, $json) . ';
    var result = document.getElementById("barcode-test-result");
    if(!result) return;
    var hideTimer = null;
    result.addEventListener("click", function(){ result.style.display = "none"; });

    function beep(ok){
        try {
            var Ctx = window.AudioContext || window.webkitAudioContext;
            if(!Ctx) return;
            var ctx = beep.ctx || (beep.ctx = new Ctx());
            var osc = ctx.createOscillator(), gain = ctx.createGain();
            osc.type = ok ? "sine" : "square";
            osc.frequency.value = ok ? 1250 : 280;
            gain.gain.value = 0.08;
            osc.connect(gain); gain.connect(ctx.destination);
            osc.start(); osc.stop(ctx.currentTime + (ok ? 0.12 : 0.4));
        } catch(e) {}
    }

    function show(kind, title, lines){
        result.className = "alert shadow alert-" + kind;
        result.style.display = "block";
        clearTimeout(hideTimer);
        hideTimer = setTimeout(function(){ result.style.display = "none"; }, 7000);
        result.textContent = "";
        var head = document.createElement("div");
        head.className = "font-weight-bold";
        head.style.fontSize = "1.15rem";
        head.textContent = title;
        result.appendChild(head);
        lines.forEach(function(line){
            var div = document.createElement("div");
            div.textContent = line;
            result.appendChild(div);
        });
        // A short flash so a repeat scan of the same code is noticed too.
        result.style.transition = "none"; result.style.opacity = ".35";
        setTimeout(function(){ result.style.transition = "opacity .25s"; result.style.opacity = "1"; }, 30);
    }

    function addLog(){}

    // info: { scanned: came from the reader (fast keys), ms: how long the reader took,
    //         noEnter: the reader sent no Enter after the code }.
    function readerLine(code, info){
        if(!info.scanned) return "Typed by hand: the reader was not used for this one.";
        return "Reader: working (read " + code.length + " characters in " + Math.max(1, Math.round(info.ms)) + " ms)";
    }

    function test(raw, info){
        info = info || {};
        var reader = window.BarcodeReader;
        var tries = reader ? reader.candidates(raw, info.keys || "") : [String(raw || "").trim().toUpperCase()];
        var code = tries.find(function(value){ return map[value]; }) || tries[0] || "";
        if(!code) return;
        var bangla = reader && reader.hasForeign(raw);
        var readerText = readerLine(code, info);
        var enterWarning = "The reader did not send Enter after the code: turn on its Enter (CR) suffix, or scans will not add products on the invoice.";
        var via = info.scanned ? "scan" : "typed";
        var hit = map[code.toUpperCase()];
        var product = hit ? names[String(hit[0])] : null;
        if(!hit || !product){
            beep(false);
            var failLines = [readerText];
            if(bangla) failLines.push(reader.keyboardMessage(raw));
            if(info.noEnter) failLines.push(enterWarning);
            failLines.push("No product has this barcode or Code, so it will not scan on the invoice.");
            show("danger", (info.scanned ? "\u2718 Reader works, barcode NOT found: " : "\u2718 Barcode NOT found: ") + code, failLines);
            addLog(false, code, "not found (" + via + ")");
            return;
        }
        var lines = [readerText];
        if(bangla) lines.push("Keyboard not in English; corrected (" + String(raw).trim() + " \u2192 " + code + "). Keep the keyboard in English to be safe.");
        if(info.noEnter) lines.push(enterWarning);
        lines.push("Product: " + product.name + (product.code ? " (Code: " + product.code + ")" : ""));
        if(hit[1] === null) lines.push("Variant: picked on the invoice (this is the product label)");
        else if(hit[1] !== "") lines.push("Variant: " + hit[1]);
        if(hit[2]) lines.push("Serial: " + hit[2]);
        if(!product.active){
            beep(false);
            lines.push("This product is Inactive, so it is not offered on the invoice.");
            show("warning", "\u26A0 Barcode read, product inactive: " + code, lines);
            addLog(false, code, product.name + " (inactive, " + via + ")");
            return;
        }
        if(info.noEnter){
            beep(false);
            show("warning", "\u26A0 Barcode works, reader needs Enter: " + code, lines);
            addLog(false, code, product.name + " (no Enter)");
            return;
        }
        beep(true);
        show("success", (info.scanned ? "\u2714 Reader and barcode work: " : "\u2714 Barcode works: ") + code, lines);
        addLog(true, code, product.name + (hit[1] ? " - " + hit[1] : "") + " (" + via + ")");
    }

    // A reader types far faster than a person: under 60 ms a key on average.
    function fromReader(count, ms){
        return count >= 2 && ms / Math.max(1, count - 1) < 60;
    }

    // A reader types very fast (usually ending with Enter): caught anywhere on the page,
    // unless a box has the focus (that typing belongs to the box). Only a scan shows a result.
    var buffer = "", first = 0, last = 0, pageTimer = null;
    var keys = window.BarcodeReader ? new BarcodeReader.Recorder() : null;
    document.addEventListener("keydown", function(event){
        var target = event.target;
        if(target && (target.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(target.tagName))) return;
        if(event.ctrlKey || event.altKey || event.metaKey) return;
        var now = Date.now();
        if(now - last > 80){ buffer = ""; first = now; if(keys) keys.reset(); }
        last = now;
        clearTimeout(pageTimer);
        if(event.key === "Enter"){
            if(buffer.length >= 2){ event.preventDefault(); test(buffer, { scanned: true, ms: last - first, keys: keys ? keys.keys : "" }); }
            buffer = "";
            if(keys) keys.reset();
            return;
        }
        if(event.key && event.key.length === 1){
            buffer += event.key;
            if(keys) keys.add(event);
            // No Enter after the code: test it once the fast typing stops.
            pageTimer = setTimeout(function(){
                if(buffer.length >= 3){ test(buffer, { scanned: true, ms: last - first, noEnter: true, keys: keys ? keys.keys : "" }); }
                buffer = "";
                if(keys) keys.reset();
            }, 350);
        }
    }, true);
})();
</script>';
}
