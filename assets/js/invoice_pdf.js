/*
 * Invoice PDF download (Invoice List → the PDF button, class "invoice-pdf", href = the print page).
 * The invoice's own print page is opened in a hidden frame and saved as an A4 PDF exactly as it
 * prints (logo, Bangla text, PAID seal …): html2canvas takes its picture, jsPDF writes the file.
 * The two libraries (assets/vendor) are loaded only the first time a PDF is asked for, so the list
 * itself stays as fast as before. Config: window.INVOICE_PDF = {libs: [html2canvas, jspdf]}.
 */
(function () {
    var config = window.INVOICE_PDF || {};
    var ready = null;

    function script(src) {
        return new Promise(function (resolve, reject) {
            var tag = document.createElement('script');
            tag.src = src;
            tag.onload = resolve;
            tag.onerror = reject;
            document.head.appendChild(tag);
        });
    }
    function libraries() {
        if (!ready) {
            ready = (window.html2canvas ? Promise.resolve() : script(config.libs[0]))
                .then(function () { return window.jspdf ? null : script(config.libs[1]); });
            ready.catch(function () { ready = null; });
        }
        return ready;
    }
    function wait(ms) { return new Promise(function (resolve) { setTimeout(resolve, ms); }); }
    // Every picture of the page (logo, header image, seal) has loaded.
    function images(doc) {
        return Promise.all([].map.call(doc.images, function (img) {
            if (img.complete) return null;
            return new Promise(function (resolve) { img.onload = img.onerror = resolve; });
        }));
    }

    function save(canvas, name) {
        var PDF = window.jspdf.jsPDF;
        var pdf = new PDF('p', 'mm', 'a4');
        var pageW = 210, pageH = 297;
        var imageH = canvas.height * pageW / canvas.width;
        if (imageH <= pageH * 1.08) {
            // One page (a little taller is shrunk to fit, centred).
            var h = Math.min(imageH, pageH), w = h === imageH ? pageW : canvas.width * pageH / canvas.height;
            pdf.addImage(canvas.toDataURL('image/jpeg', 0.92), 'JPEG', (pageW - w) / 2, 0, w, h);
        } else {
            // Longer invoices: cut into A4 pages.
            var slice = Math.floor(canvas.width * pageH / pageW);
            for (var y = 0, page = 0; y < canvas.height; y += slice, page++) {
                var part = document.createElement('canvas');
                part.width = canvas.width;
                part.height = Math.min(slice, canvas.height - y);
                var ctx = part.getContext('2d');
                ctx.fillStyle = '#fff';
                ctx.fillRect(0, 0, part.width, part.height);
                ctx.drawImage(canvas, 0, y, canvas.width, part.height, 0, 0, canvas.width, part.height);
                if (page) pdf.addPage();
                pdf.addImage(part.toDataURL('image/jpeg', 0.92), 'JPEG', 0, 0, pageW, part.height * pageW / canvas.width);
            }
        }
        pdf.save(String(name || 'invoice').replace(/[\\/:*?"<>|]+/g, '-') + '.pdf');
    }

    function make(button) {
        if (button.getAttribute('data-busy')) return;
        button.setAttribute('data-busy', '1');
        var icon = button.innerHTML;
        button.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
        var frame = document.createElement('iframe');
        frame.setAttribute('aria-hidden', 'true');
        frame.style.cssText = 'position:fixed;left:-12000px;top:0;width:1000px;height:1414px;border:0';
        function finish(message) {
            frame.remove();
            button.innerHTML = icon;
            button.removeAttribute('data-busy');
            if (message) alert(message);
        }
        var loaded = new Promise(function (resolve) { frame.onload = resolve; });
        frame.src = button.getAttribute('href');
        document.body.appendChild(frame);
        Promise.all([libraries(), loaded])
            .then(function () { return images(frame.contentDocument); })
            .then(function () { return wait(400); }) // fonts and the page's own layout scripts
            .then(function () {
                var doc = frame.contentDocument;
                var sheet = doc.querySelector('main.page') || doc.querySelector('.page') || doc.body;
                return window.html2canvas(sheet, {
                    scale: 2, useCORS: true, backgroundColor: '#ffffff', logging: false,
                    // the print page's buttons (and anything marked no-print) and the pad editor are not part of the invoice
                    ignoreElements: function (node) {
                        var cls = node.classList;
                        return !!cls && (cls.contains('toolbar') || cls.contains('inv-set') || cls.contains('inv-box-tool') || cls.contains('no-print'));
                    }
                });
            })
            .then(function (canvas) { save(canvas, button.getAttribute('data-name')); finish(''); })
            .catch(function () { finish('The PDF could not be made. Please use Print and choose "Save as PDF".'); });
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('.invoice-pdf') : null;
        if (!button) return;
        event.preventDefault();
        make(button);
    });
})();
