(function (root) {
    'use strict';

    const digits = (value) => String(value ?? '').replace(/[^0-9]/g, '').replace(/^0+(?=\d)/, '');
    const format = (value) => digits(value).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    const currency = (value) => `Rp ${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(value || 0)}`;

    function sync(input, rawInput) {
        const before = input.value;
        const caret = input.selectionStart ?? before.length;
        const digitsBefore = before.slice(0, caret).replace(/[^0-9]/g, '').length;
        rawInput.value = digits(before);
        input.value = format(rawInput.value);
        let position = 0;
        let seen = 0;
        while (position < input.value.length && seen < digitsBefore) {
            if (/\d/.test(input.value[position])) seen++;
            position++;
        }
        input.setSelectionRange(position, position);
        return rawInput.value;
    }

    root.KamariRupiah = { digits, format, currency, sync };
})(globalThis);
