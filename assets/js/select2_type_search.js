/*
 * Every Select2 box: type straight on the closed box to search (the letter opens it and goes
 * into its search), and the options whose name starts with what was typed come first, then
 * those with a word starting with it, then the rest. Enter picks the first one.
 */
(function ($) {
    'use strict';
    if (!$ || !$.fn || !$.fn.select2) return;

    var term = '';
    // Select2 does not pass the search text to the sorter: keep the latest one here.
    document.addEventListener('input', function (event) {
        if (event.target.classList && event.target.classList.contains('select2-search__field')) term = event.target.value;
    }, true);
    $(document).on('select2:open', function () { term = ''; });

    $.fn.select2.defaults.set('sorter', function (data) {
        var text = term.trim().toLowerCase();
        if (!text) return data;
        var starts = [], words = [], rest = [];
        data.forEach(function (item) {
            var name = String(item.text || '').toLowerCase();
            if (name.indexOf(text) === 0) starts.push(item);
            else if ((' ' + name.replace(/[\[\(\-_/]/g, ' ')).indexOf(' ' + text) >= 0) words.push(item);
            else rest.push(item);
        });
        return starts.concat(words, rest);
    });

    // A letter or number typed on a closed single box opens it with that letter in the search.
    $(document).on('keydown', '.select2-selection--single', function (event) {
        var key = event.key || '';
        if (key.length !== 1 || key === ' ' || event.ctrlKey || event.altKey || event.metaKey) return;
        var $select = $(this).closest('.select2-container').prev('select');
        if (!$select.length || $select.prop('disabled') || !$select.data('select2')) return;
        event.preventDefault();
        $select.select2('open');
        var field = document.querySelector('.select2-container--open .select2-search__field');
        if (!field) return;
        field.value = key;
        field.focus();
        field.dispatchEvent(new Event('input', {bubbles: true}));
    });
})(window.jQuery);
