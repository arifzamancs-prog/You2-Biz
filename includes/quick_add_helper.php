<?php

/*
 * "+ Add New …" buttons on Create Invoice and Purchase: they open the Customer / Vendor / Product
 * Add form in a popup (assets/js/modal_create.js) and put the saved one straight into the page,
 * so the invoice or purchase being made is kept.
 */

// The popup script, once per page.
function modal_create_script_tag()
{
    static $done = false;
    if ($done) return '';
    $done = true;
    return '<script src="' . htmlspecialchars(app_path('assets/js/modal_create.js') . '?v=' . @filemtime(dirname(__DIR__) . '/assets/js/modal_create.js')) . '"></script>';
}

// A small "+ Add New …" button. $kind: customer | vendor.
function quick_add_contact_button_html($kind, $class = 'ml-2')
{
    $vendor = $kind === 'vendor';
    if (function_exists('manager_has_permission') && !manager_has_permission($vendor ? 'suppliers' : 'customers')) return '';
    $url = app_path($vendor ? 'suppliers/create.php' : 'customers/create.php');
    $label = 'Add New';
    return '<a href="' . htmlspecialchars($url) . '" class="btn btn-outline-success quick-add-' . $kind . ' text-nowrap ' . $class . '" title="Add without leaving this page"><i class="fas fa-plus mr-1"></i>' . htmlspecialchars($label) . '</a>';
}

/*
 * Its popup. After the save the new contact is added to $select and chosen. $extra_attrs: extra
 * data attributes for the new option (Create Invoice keeps the customer's balance on it).
 */
function quick_add_contact_script($kind, $select, array $extra_attrs = [])
{
    $vendor = $kind === 'vendor';
    if (function_exists('manager_has_permission') && !manager_has_permission($vendor ? 'suppliers' : 'customers')) return '';
    $config = [
        'button' => '.quick-add-' . $kind,
        'url' => app_path($vendor ? 'suppliers/create.php' : 'customers/create.php'),
        'title' => $vendor ? 'Add ' . supplier_display_text('Supplier') : 'Add Customer',
        'focus' => $vendor ? '[name=supplier_name]' : '[name=customer_name]',
        'select' => $select,
        'attrs' => (object)$extra_attrs,
    ];
    $hook = $vendor ? 'onModalVendorCreated' : 'onModalCustomerCreated';
    return modal_create_script_tag() . '<script>jQuery(function($){
    var c = ' . json_encode($config) . ';
    function addContact(contact){
        if(!contact || !contact.id) return;
        var id = String(contact.id), label = String(contact.name || "") + (contact.phone ? " (Ph. " + contact.phone + ")" : "");
        var select = $(c.select);
        if(!select.find("option[value=\"" + id + "\"]").length){
            var option = $("<option>").val(id).text(label);
            $.each(c.attrs, function(name, value){ option.attr(name, value); });
            select.append(option);
        }
        select.val(id).trigger("change");
    }
    // A form that saves itself (the vendor form) calls this hook; the others answer with JSON (onCreated).
    window.' . $hook . ' = addContact;
    if(window.ModalCreate) ModalCreate.bind(c.button, {url: c.url, title: c.title, focus: c.focus, onCreated: function(res){ addContact(res.contact); }});
});</script>';
}
