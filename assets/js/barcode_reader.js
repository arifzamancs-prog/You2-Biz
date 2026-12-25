/*
 * Barcode reader helper (Create Invoice scan box, Barcode Test on My Stock / Products).
 * A reader "types" the code like a keyboard, so the computer's keyboard settings can change what
 * arrives: Avro / Bijoy on (Bangla digits ১২৩ or Bangla letters), Caps Lock, another layout.
 * This gets the real code back as far as possible:
 *  - keyChar(): the physical key pressed (event.code), the same whatever the layout or Caps Lock;
 *  - normalize(): Bangla (and other) digits to 0-9, Avro's Bangla letters back to Latin, upper case;
 *  - candidates(): every likely form of a scan, best first — the caller uses the first one it knows;
 *  - hasBangla(): the scan came in Bangla (the keyboard is in Avro / Bijoy).
 */
(function () {
    if (window.BarcodeReader) return;

    var digitBlocks = [0x09E6, 0x0660, 0x06F0, 0x0966, 0xFF10]; // Bangla, Arabic, Persian, Hindi, full width
    // Avro Phonetic's Bangla back to the Latin keys that make it (best guess; digits are exact).
    var bangla = {
        'ক': 'K', 'খ': 'KH', 'গ': 'G', 'ঘ': 'GH', 'ঙ': 'NG', 'চ': 'C', 'ছ': 'CH', 'জ': 'J', 'ঝ': 'JH', 'ঞ': 'NG',
        'ট': 'T', 'ঠ': 'TH', 'ড': 'D', 'ঢ': 'DH', 'ণ': 'N', 'ত': 'T', 'থ': 'TH', 'দ': 'D', 'ধ': 'DH', 'ন': 'N',
        'প': 'P', 'ফ': 'F', 'ব': 'B', 'ভ': 'V', 'ম': 'M', 'য': 'Z', 'র': 'R', 'ল': 'L', 'শ': 'S', 'ষ': 'SH',
        'স': 'S', 'হ': 'H', 'ড়': 'R', 'ঢ়': 'RH', 'য়': 'Y', 'ৎ': 'T', 'ং': 'NG', 'ঃ': ':', 'ঁ': '',
        'অ': 'O', 'আ': 'A', 'ই': 'I', 'ঈ': 'I', 'উ': 'U', 'ঊ': 'U', 'ঋ': 'RI', 'এ': 'E', 'ঐ': 'OI', 'ও': 'O', 'ঔ': 'OU',
        'া': 'A', 'ি': 'I', 'ী': 'I', 'ু': 'U', 'ূ': 'U', 'ৃ': 'RI', 'ে': 'E', 'ৈ': 'OI', 'ো': 'O', 'ৌ': 'OU',
        '্': '', '।': '.', '\u200C': '', '\u200D': ''
    };

    function digits(text) {
        return String(text).replace(/[\u09E6-\u09EF\u0660-\u0669\u06F0-\u06F9\u0966-\u096F\uFF10-\uFF19]/g, function (c) {
            var code = c.charCodeAt(0);
            for (var i = 0; i < digitBlocks.length; i++) {
                if (code >= digitBlocks[i] && code <= digitBlocks[i] + 9) return String(code - digitBlocks[i]);
            }
            return c;
        });
    }

    function normalize(text) {
        var out = digits(String(text || '').normalize ? String(text || '').normalize('NFC') : String(text || ''));
        // full-width Latin letters and dash
        out = out.replace(/[\uFF21-\uFF3A\uFF41-\uFF5A\uFF0D\uFF0E]/g, function (c) { return String.fromCharCode(c.charCodeAt(0) - 0xFEE0); });
        // Other keyboard languages: German types ß for the dash key; long dashes.
        out = out.replace(/[\u00DF\u2013\u2014\u2212]/g, '-');
        // ড় ঢ় য় (written with the nukta sign, or as one character)
        out = out.replace(/\u09A1\u09BC|\u09DC/g, 'R').replace(/\u09A2\u09BC|\u09DD/g, 'RH').replace(/\u09AF\u09BC|\u09DF/g, 'Y');
        out = out.replace(/[\u0980-\u09FF\u200C\u200D]/g, function (c) { return Object.prototype.hasOwnProperty.call(bangla, c) ? bangla[c] : ''; });
        return out.replace(/\s+/g, '').toUpperCase();
    }

    // The character of the physical key (a reader sends US-keyboard keys), or '' when unknown.
    function keyChar(event) {
        var code = event && event.code;
        if (!code) return '';
        var m = /^Key([A-Z])$/.exec(code);
        if (m) return m[1];
        m = /^(?:Digit|Numpad)(\d)$/.exec(code);
        if (m) return event.shiftKey && code.indexOf('Digit') === 0 ? '' : m[1];
        if (code === 'Minus') return event.shiftKey ? '_' : '-';
        if (code === 'NumpadSubtract') return '-';
        if (code === 'Period' || code === 'NumpadDecimal') return event.shiftKey ? '' : '.';
        if (code === 'Slash' || code === 'NumpadDivide') return event.shiftKey ? '' : '/';
        return '';
    }

    function hasBangla(text) {
        return /[\u0980-\u09FF]/.test(String(text || ''));
    }

    // Not plain English letters / digits: the keyboard is in another language (Bangla, German …).
    function hasForeign(text) {
        return /[^\x20-\x7E]/.test(String(text || ''));
    }

    // The message for a scan that was not found, when the keyboard language is the likely cause.
    function keyboardMessage(text) {
        if (hasBangla(text)) return 'The keyboard is in Bangla (Avro / Bijoy). Switch it to English and scan again.';
        if (hasForeign(text)) return 'The keyboard language is not English (e.g. German: - comes as \u00DF). Set Windows keyboard to English (US) and scan again.';
        return '';
    }

    // raw: what arrived as text; keys: the same scan rebuilt from the physical keys.
    function candidates(raw, keys) {
        var list = [];
        [keys, String(raw || '').trim().toUpperCase(), normalize(keys), normalize(raw)].forEach(function (value) {
            value = String(value || '').trim().toUpperCase();
            if (value && list.indexOf(value) < 0) list.push(value);
        });
        return list;
    }

    // Follows the typing in one box or on the page: text (as it arrived) and keys (physical keys).
    function Recorder() { this.reset(); }
    Recorder.prototype.reset = function () { this.text = ''; this.keys = ''; };
    Recorder.prototype.add = function (event) {
        if (event.key === 'Backspace') { this.text = this.text.slice(0, -1); this.keys = this.keys.slice(0, -1); return; }
        var fromKey = keyChar(event);
        var typed = event.key && event.key.length === 1 ? event.key : '';
        if (!typed && !fromKey) return;
        this.text += typed || fromKey;
        // Avro / IME send the Bangla character without a physical key: keep the character.
        this.keys += fromKey || typed;
    };

    window.BarcodeReader = {
        normalize: normalize,
        keyChar: keyChar,
        hasBangla: hasBangla,
        hasForeign: hasForeign,
        keyboardMessage: keyboardMessage,
        candidates: candidates,
        Recorder: Recorder,
        banglaMessage: 'The keyboard is in Bangla (Avro / Bijoy). Switch it to English and scan again.'
    };
})();
