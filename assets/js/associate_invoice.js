/*
 * Super Admin → company card → Create Invoice (super_admin/associate_invoice.php).
 * 1. Is the company a customer of the Associate Company (Customer ID = company ID)? If not, a
 *    short form (Customer ID, Name, Phone, Email, Ref.) adds it.
 * 2. The Associate Company's Create Invoice page opens in the popup with that customer chosen.
 * 3. Saved: the popup sends {associateInvoice: {url, name}} and the invoice downloads as a PDF
 *    (assets/js/invoice_pdf.js, the same PDF as Invoice List → PDF).
 * Config: window.ASSOCIATE_INVOICE = {url, csrf}.
 */
(function ($) {
    var cfg = window.ASSOCIATE_INVOICE || {};
    var modal = null;

    function esc(text) {
        return String(text == null ? '' : text).replace(/[&<>"']/g, function (c) {
            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
        });
    }
    function box() {
        if (modal) return modal;
        modal = $('<div class="modal fade" id="associate-invoice-modal" tabindex="-1" role="dialog" aria-hidden="true">'
            + '<div class="modal-dialog modal-dialog-centered" role="document"><div class="modal-content">'
            + '<div class="modal-header py-2"><h5 class="modal-title"><i class="fas fa-file-invoice mr-2 text-primary"></i><span class="ai-title">Create Invoice</span></h5>'
            + '<button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>'
            + '<div class="modal-body ai-body"></div></div></div></div>').appendTo(document.body);
        // Closing the popup ends the page inside it.
        modal.on('hidden.bs.modal', function () { modal.find('.ai-body').empty(); });
        return modal;
    }
    function size(wide) {
        box().find('.modal-dialog').toggleClass('modal-xl', !!wide).css('max-width', wide ? '96vw' : '');
    }
    function body(html) { box().find('.ai-body').html(html); }
    function error(text) { return '<div class="alert alert-danger mb-0">' + esc(text) + '</div>'; }

    function send(data) {
        data.csrf = cfg.csrf;
        return $.ajax({url: cfg.url, method: 'POST', data: data, dataType: 'json'});
    }
    function reply(res) {
        if (!res || !res.ok) { size(false); body(error(res && res.message ? res.message : 'Something went wrong.')); return; }
        if (res.frame) { frame(res.frame, res.associate); return; }
        if (res.new) form(res);
    }
    function failed() { size(false); body(error('The request failed. Check the connection and try again.')); }

    // The Associate Company's Create Invoice page.
    function frame(url, associate) {
        size(true);
        box().find('.ai-title').text('Create Invoice: ' + (associate || ''));
        body('<iframe src="' + esc(url) + '" style="width:100%;height:78vh;border:0;border-radius:6px;background:#f4f6f9" title="Create Invoice"></iframe>');
    }

    // The company is not a customer yet: Customer ID = company ID, Ref. from the staff list.
    function form(res) {
        var c = res.customer, staff = res.staff || [], matches = res.matches || [];
        size(false);
        box().find('.ai-title').text('New customer in ' + res.associate);
        var html = '<form class="ai-form" autocomplete="off">';
        if (matches.length) {
            html += '<div class="alert alert-warning py-2 small"><strong>Same phone / email found:</strong>';
            matches.forEach(function (m) {
                html += '<div class="d-flex align-items-center justify-content-between mt-1"><span>' + esc(m.text) + '</span>'
                    + '<button type="button" class="btn btn-sm btn-warning ml-2 ai-use" data-id="' + m.id + '">Use this customer</button></div>';
            });
            html += '</div>';
        }
        // The company's profile photo: seen here, and changed (it changes in the company's profile too).
        html += '<div class="d-flex align-items-center mb-3">'
            + '<div class="ai-photo mr-3" style="width:72px;height:72px;border-radius:10px;border:1px solid #dbe4f0;background:#f4f6f9;display:flex;align-items:center;justify-content:center;overflow:hidden;flex:none">'
            + (c.photo ? '<img src="' + esc(c.photo) + '" alt="" style="width:100%;height:100%;object-fit:cover">' : '<i class="fas fa-building fa-2x text-muted"></i>') + '</div>'
            + '<div><label class="btn btn-outline-primary btn-sm mb-1"><i class="fas fa-camera mr-1"></i>' + (c.photo ? 'Change photo' : 'Add photo')
            + '<input type="file" name="photo" accept=".jpg,.jpeg,.png" class="d-none"></label>'
            + '<div class="small text-muted">JPG or PNG, up to 2 MB. Saved as the company\'s profile photo and the customer photo.</div></div></div>';
        html += '<div class="form-row">'
            + '<div class="form-group col-md-4"><label class="small mb-1">Customer ID *</label><input type="text" class="form-control form-control-sm" value="' + esc(c.code) + '" readonly></div>'
            + '<div class="form-group col-md-8"><label class="small mb-1">Customer Name *</label><input type="text" name="customer_name" class="form-control form-control-sm" value="' + esc(c.name) + '" required></div>'
            + '<div class="form-group col-md-6"><label class="small mb-1">Phone *</label><input type="text" name="phone" class="form-control form-control-sm" value="' + esc(c.phone) + '" required></div>'
            + '<div class="form-group col-md-6"><label class="small mb-1">Email *</label><input type="email" name="email" class="form-control form-control-sm" value="' + esc(c.email) + '" required></div>'
            + '<div class="form-group col-md-12"><label class="small mb-1">Address *</label><textarea name="address" class="form-control form-control-sm" rows="2" maxlength="500" required>' + esc(c.address) + '</textarea></div>'
            + '<div class="form-group col-md-12"><label class="small mb-1">Ref. *</label><select name="ref_staff_id" class="form-control form-control-sm" required><option value="">Select Ref.</option>';
        staff.forEach(function (s) { html += '<option value="' + s.id + '">' + esc(s.name) + '</option>'; });
        html += '</select>' + (staff.length ? '' : '<small class="text-danger">The Associate Company has no active staff.</small>') + '</div></div>'
            + '<div class="small text-muted mb-2"><i class="fas fa-info-circle mr-1"></i>Name, phone, email, address and photo changed here are saved in the company\'s profile too.</div>'
            + '<div class="ai-error"></div>'
            + '<button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-user-plus mr-1"></i>Create customer &amp; open invoice</button></form>';
        body(html);
        var f = box().find('.ai-form');
        f.on('click', '.ai-use', function () {
            body('<div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin mr-2"></i>Opening…</div>');
            send({action: 'use', company_id: f.data('company'), customer_id: $(this).data('id')}).done(reply).fail(failed);
        });
        f.data('company', box().data('company'));
        f.on('change', '[name=photo]', function () {
            var file = this.files && this.files[0];
            if (!file) return;
            if (file.size > 2 * 1024 * 1024) { alert('Photo: the maximum size is 2 MB.'); this.value = ''; return; }
            var url = URL.createObjectURL(file);
            f.find('.ai-photo').html('<img src="' + url + '" alt="" style="width:100%;height:100%;object-fit:cover">');
        });
        f.on('submit', function (e) {
            e.preventDefault();
            var button = f.find('[type=submit]').prop('disabled', true);
            var data = new FormData(f[0]);
            data.append('action', 'create');
            data.append('company_id', box().data('company'));
            data.append('csrf', cfg.csrf);
            $.ajax({url: cfg.url, method: 'POST', data: data, dataType: 'json', processData: false, contentType: false})
                .done(function (res) {
                    if (res && res.ok) { reply(res); return; }
                    button.prop('disabled', false);
                    f.find('.ai-error').html('<div class="alert alert-danger py-2 small">' + esc(res && res.message ? res.message : 'Could not save.') + '</div>');
                })
                .fail(function () { button.prop('disabled', false); f.find('.ai-error').html(error('The request failed.')); });
        });
    }

    $(document).on('click', '.associate-invoice-btn', function (e) {
        e.preventDefault();
        var company = $(this).data('company');
        box().data('company', company).find('.ai-title').text('Create Invoice: ' + $(this).data('name'));
        size(false);
        body('<div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin mr-2"></i>Checking the customer…</div>');
        box().modal('show');
        send({action: 'check', company_id: company}).done(reply).fail(failed);
    });

    // The invoice is saved inside the popup: download its PDF.
    window.addEventListener('message', function (event) {
        if (event.origin !== window.location.origin || !event.data || !event.data.associateInvoice) return;
        var data = event.data.associateInvoice;
        var link = $('<a class="invoice-pdf d-none"></a>').attr('href', data.url).attr('data-name', data.name || 'invoice').appendTo(document.body);
        link[0].click();
        setTimeout(function () { link.remove(); }, 60000);
    });
})(jQuery);
