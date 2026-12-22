/*
 * "Add New Product" beside the barcode box (Create Invoice) and above the lines (Purchase).
 * QuickAddProduct.init({button: '.quick-add-product', table: '#productTable', url: '/products/create.php'})
 * opens the Add Product form in a popup (assets/js/modal_create.js). When it is saved, the new
 * product is added to every Product list on the page and chosen on the first empty line (a new
 * line is added when none is empty), so the invoice or purchase being made is kept.
 */
(function () {
    'use strict';
    window.QuickAddProduct = {
        init: function (options) {
            if (!window.ModalCreate || !window.jQuery) return;
            var $ = window.jQuery;
            window.ModalCreate.bind(options.button, {url: options.url, title: 'Add Product', focus: '[name=product_name]', size: 'xl', width: 980});
            window.onModalProductCreated = function (product) {
                if (!product || !product.id) return;
                var id = String(product.id);
                var label = String(product.name || 'Product') + (product.sku ? ' [Code: ' + product.sku + ']' : '');
                $(options.table + ' select.product').each(function () {
                    if ($(this).find('option[value="' + id + '"]').length) return;
                    var option = new Option(label, id);
                    var addNew = $(this).find('option[value="__new__"]');
                    if (addNew.length) addNew.before(option); else $(this).append(option);
                });
                var row = $(options.table + ' tbody tr').filter(function () { return !$(this).find('select.product').val(); }).first();
                if (!row.length) {
                    $('#addRow').trigger('click');
                    row = $(options.table + ' tbody tr:last');
                    var select = row.find('select.product');
                    if (select.length && !select.find('option[value="' + id + '"]').length) select.append(new Option(label, id));
                }
                row.find('select.product').val(id).trigger('change');
            };
        }
    };
})();
