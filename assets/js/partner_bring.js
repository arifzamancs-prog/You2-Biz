/*
 * "Bring from Partner Shop" popup (Create Invoice). window.PARTNER_BRING = {url, token}.
 * PartnerBring.open({productId, variantName, qty, onDone}) asks for the partner, quantity and
 * the cost agreed with it, then saves a due purchase so the product is in stock to sell.
 */
(function () {
    var config = window.PARTNER_BRING || {};
    var modal = null;
    var state = {};

    function esc(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) {
            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
        });
    }

    function post(data) {
        var body = new FormData();
        Object.keys(data).forEach(function (key) { body.append(key, data[key]); });
        body.append('stock_csrf', config.token || '');
        return fetch(config.url, {method: 'POST', body: body, credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(function (response) { return response.text(); })
            .then(function (text) {
                try { return JSON.parse(text); } catch (e) { throw new Error('Unexpected server response. Reload the page and try again.'); }
            });
    }

    function build() {
        if (modal) return modal;
        var wrap = document.createElement('div');
        wrap.innerHTML =
            '<div class="modal fade" id="partner-bring-modal" tabindex="-1" role="dialog" aria-labelledby="partner-bring-title" aria-hidden="true">' +
            '<div class="modal-dialog modal-dialog-centered" role="document"><form class="modal-content" autocomplete="off">' +
            '<div class="modal-header py-2"><h5 class="modal-title" id="partner-bring-title"><i class="fas fa-store mr-2"></i>Bring from Partner Shop</h5>' +
            '<button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>' +
            '<div class="modal-body">' +
            '<div class="pb-message"></div>' +
            '<div class="form-group mb-2"><label class="mb-1">Product</label><input type="text" class="form-control pb-product" readonly></div>' +
            '<div class="form-group mb-2"><label class="mb-1">Partner Shop</label><select class="form-control pb-partner" required></select></div>' +
            '<div class="pb-new-partner d-none"><div class="form-row">' +
            '<div class="col-7 form-group mb-2"><input type="text" class="form-control pb-new-name" placeholder="Shop name"></div>' +
            '<div class="col-5 form-group mb-2"><input type="text" class="form-control pb-new-phone" inputmode="numeric" placeholder="Phone (optional)"></div>' +
            '</div></div>' +
            '<div class="form-group mb-2 pb-variant-group d-none"><label class="mb-1">Variant</label><select class="form-control pb-variant"></select></div>' +
            '<div class="form-row">' +
            '<div class="col-4 form-group mb-2"><label class="mb-1">Qty</label><input type="number" min="1" step="1" class="form-control pb-qty" required></div>' +
            '<div class="col-4 form-group mb-2"><label class="mb-1">Cost (each)</label><input type="number" min="0.01" step="0.01" class="form-control pb-cost" required></div>' +
            '<div class="col-4 form-group mb-2"><label class="mb-1">Total</label><input type="text" class="form-control pb-total" readonly></div>' +
            '</div>' +
            '<div class="form-group mb-2 pb-serial-group d-none"><label class="mb-1">Serials <small class="text-muted">(one per piece; Enter or comma between)</small></label><textarea class="form-control pb-serials" rows="2"></textarea></div>' +
            '<div class="form-group mb-0"><label class="mb-1">Note <small class="text-muted">(optional)</small></label><input type="text" class="form-control pb-note" maxlength="200"></div>' +
            '<small class="text-muted d-block mt-2">It comes into this branch stock at this cost, and you owe the partner for it until you pay.</small>' +
            '</div>' +
            '<div class="modal-footer py-2"><button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>' +
            '<button type="submit" class="btn btn-primary pb-save"><i class="fas fa-check mr-1"></i>Bring to Stock</button></div>' +
            '</form></div></div>';
        modal = wrap.firstChild;
        document.body.appendChild(modal);

        var q = function (selector) { return modal.querySelector(selector); };
        var total = function () {
            var value = (parseInt(q('.pb-qty').value, 10) || 0) * (parseFloat(q('.pb-cost').value) || 0);
            q('.pb-total').value = value ? value.toFixed(2) : '';
        };
        q('.pb-qty').addEventListener('input', total);
        q('.pb-cost').addEventListener('input', total);
        q('.pb-partner').addEventListener('change', function () {
            q('.pb-new-partner').classList.toggle('d-none', this.value !== '__new__');
            if (this.value === '__new__') q('.pb-new-name').focus();
        });
        q('form').addEventListener('submit', function (event) {
            event.preventDefault();
            var button = q('.pb-save');
            if (button.disabled) return;
            button.disabled = true;
            q('.pb-message').innerHTML = '';
            post({
                action: 'save',
                product_id: state.productId,
                partner_id: q('.pb-partner').value,
                new_partner_name: q('.pb-new-name').value,
                new_partner_phone: q('.pb-new-phone').value,
                variant_name: state.variants.length ? q('.pb-variant').value : '',
                qty: q('.pb-qty').value,
                unit_cost: q('.pb-cost').value,
                serials: q('.pb-serials').value,
                note: q('.pb-note').value
            }).then(function (result) {
                if (!result.success) throw new Error(result.message || 'Could not bring the product.');
                window.jQuery(modal).modal('hide');
                if (typeof state.onDone === 'function') state.onDone(result, {variantName: state.variants.length ? q('.pb-variant').value : ''});
            }).catch(function (error) {
                q('.pb-message').innerHTML = '<div class="alert alert-danger py-2">' + esc(error.message) + '</div>';
            }).then(function () { button.disabled = false; });
        });
        // A scanner Enter in the serial box starts the next serial instead of saving.
        q('.pb-serials').addEventListener('keydown', function (event) {
            if (event.key !== 'Enter') return;
            event.preventDefault();
            var value = this.value.replace(/[\s,]+$/, '');
            this.value = value === '' ? '' : value + ', ';
        });
        return modal;
    }

    window.PartnerBring = {
        open: function (options) {
            options = options || {};
            if (!options.productId) { alert('Select a product first.'); return; }
            build();
            var q = function (selector) { return modal.querySelector(selector); };
            state = {productId: options.productId, variants: [], onDone: options.onDone};
            post({action: 'info', product_id: options.productId}).then(function (result) {
                if (!result.success) throw new Error(result.message || 'Product not found.');
                var product = result.product;
                state.variants = product.variants || [];
                q('.pb-message').innerHTML = '';
                q('.pb-product').value = product.name;
                var partner = q('.pb-partner');
                partner.innerHTML = '<option value="">Select partner shop</option>' + (result.partners || []).map(function (p) {
                    return '<option value="' + p.id + '">' + esc(p.name) + '</option>';
                }).join('') + (result.can_add_partner ? '<option value="__new__">+ New Partner Shop</option>' : '');
                if ((result.partners || []).length === 1) partner.value = String(result.partners[0].id);
                if (!(result.partners || []).length && result.can_add_partner) partner.value = '__new__';
                q('.pb-new-partner').classList.toggle('d-none', partner.value !== '__new__');
                q('.pb-new-name').value = '';
                q('.pb-new-phone').value = '';
                q('.pb-variant-group').classList.toggle('d-none', !state.variants.length);
                q('.pb-variant').innerHTML = '<option value="">Select variant</option>' + state.variants.map(function (name) {
                    return '<option value="' + esc(name) + '">' + esc(name) + '</option>';
                }).join('');
                q('.pb-variant').value = options.variantName && state.variants.indexOf(options.variantName) !== -1 ? options.variantName : '';
                q('.pb-variant').required = state.variants.length > 0;
                q('.pb-qty').value = Math.max(1, parseInt(options.qty, 10) || 1);
                q('.pb-cost').value = product.purchase_price > 0 ? product.purchase_price.toFixed(2) : '';
                q('.pb-cost').dispatchEvent(new Event('input'));
                q('.pb-serial-group').classList.toggle('d-none', !product.serial);
                q('.pb-serials').value = '';
                q('.pb-note').value = '';
                window.jQuery(modal).modal('show');
            }).catch(function (error) { alert(error.message); });
        }
    };
})();
