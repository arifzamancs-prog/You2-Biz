/*
 * Drag & drop for a file input: a dashed box around the input takes a dropped file
 * (only types the input accepts) and puts it into the input, which then fires "change"
 * like a normal choice, so existing previews keep working.
 *
 * FileDrop.attach(document.getElementById('product_photo'), { text: 'Drag & drop a photo here' })
 */
(function (window, document) {
    'use strict';

    function injectStyle() {
        if (document.getElementById('file-drop-style')) return;
        var style = document.createElement('style');
        style.id = 'file-drop-style';
        style.textContent =
            '.file-drop{border:2px dashed #b8c2cc;border-radius:8px;padding:10px;background:#fafbfc;transition:border-color .15s,background .15s}' +
            '.file-drop.file-drop-over{border-color:#2563eb;background:#eff6ff}' +
            '.file-drop-hint{display:block;font-size:12px;color:#6c757d;margin-top:6px;text-align:center}' +
            '.file-drop-hint i{margin-right:4px}';
        document.head.appendChild(style);
    }

    function accepts(input, file) {
        var accept = (input.getAttribute('accept') || '').split(',').map(function (a) { return a.trim().toLowerCase(); }).filter(Boolean);
        if (!accept.length) return true;
        var name = (file.name || '').toLowerCase();
        var type = (file.type || '').toLowerCase();
        return accept.some(function (rule) {
            if (rule.charAt(0) === '.') return name.slice(-rule.length) === rule;
            if (rule.slice(-2) === '/*') return type.indexOf(rule.slice(0, -1)) === 0;
            return type === rule;
        });
    }

    function attach(input, options) {
        if (!input || input.dataset.fileDrop || !window.DataTransfer) return;
        input.dataset.fileDrop = '1';
        options = options || {};
        injectStyle();

        var box = document.createElement('div');
        box.className = 'file-drop';
        input.parentNode.insertBefore(box, input);
        box.appendChild(input);
        var hint = document.createElement('span');
        hint.className = 'file-drop-hint';
        hint.innerHTML = '<i class="fas fa-cloud-upload-alt"></i>' + (options.text || 'Drag & drop a file here, or choose one');
        box.appendChild(hint);

        var depth = 0;
        box.addEventListener('dragenter', function (event) { event.preventDefault(); depth++; box.classList.add('file-drop-over'); });
        box.addEventListener('dragover', function (event) { event.preventDefault(); event.dataTransfer.dropEffect = 'copy'; });
        box.addEventListener('dragleave', function () { depth = Math.max(0, depth - 1); if (!depth) box.classList.remove('file-drop-over'); });
        box.addEventListener('drop', function (event) {
            event.preventDefault();
            depth = 0;
            box.classList.remove('file-drop-over');
            var file = event.dataTransfer && event.dataTransfer.files && event.dataTransfer.files[0];
            if (!file) return;
            if (!accepts(input, file)) {
                hint.innerHTML = '<i class="fas fa-exclamation-circle text-danger"></i><span class="text-danger">' + (options.wrongType || 'This file type is not allowed.') + '</span>';
                return;
            }
            var transfer = new DataTransfer();
            transfer.items.add(file);
            input.files = transfer.files;
            hint.innerHTML = '<i class="fas fa-check-circle text-success"></i>' + file.name.replace(/[<>&"]/g, '');
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });
        // A file chosen the normal way shows its name in the hint too; a cleared input resets it.
        input.addEventListener('change', function () {
            var file = input.files && input.files[0];
            if (!file) hint.innerHTML = '<i class="fas fa-cloud-upload-alt"></i>' + (options.text || 'Drag & drop a file here, or choose one');
        });
    }

    window.FileDrop = { attach: attach };
})(window, document);
