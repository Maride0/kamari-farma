import test from 'node:test';
import assert from 'node:assert/strict';
import { bindCoaHeaderSelect } from '../../resources/js/coa-header-select.js';

function option(value, type = '') {
    return { value, dataset: { type }, hidden: true, disabled: true, cloneNode() { return option(this.value, this.dataset.type); } };
}

test('header options follow type, preserve a valid selection, and clear mismatches', () => {
    let change;
    const type = { value: 'aset', addEventListener(event, callback) { assert.equal(event, 'change'); change = callback; } };
    const header = {
        value: '11', options: [option(''), option('11', 'aset'), option('12', 'aset'), option('13', 'aset'),
            option('21', 'kewajiban'), option('31', 'ekuitas'), option('41', 'pendapatan'), option('42', 'pendapatan'), option('51', 'beban')],
        replaceChildren(...children) { this.options = children; },
    };
    bindCoaHeaderSelect(type, header);
    assert.deepEqual(header.options.map((item) => item.value), ['', '11', '12', '13']);
    assert.equal(header.value, '11');
    assert.ok(header.options.every((item) => !item.disabled && !item.hidden));
    type.value = 'pendapatan';
    change();
    assert.deepEqual(header.options.map((item) => item.value), ['', '41', '42']);
    assert.equal(header.value, '');
    header.value = '42';
    change();
    assert.equal(header.value, '42');
    type.value = 'aset';
    change();
    assert.deepEqual(header.options.map((item) => item.value), ['', '11', '12', '13']);
    assert.equal(header.value, '');
    for (const [value, expected] of [['kewajiban', ['21']], ['ekuitas', ['31']], ['beban', ['51']]]) {
        type.value = value;
        change();
        assert.deepEqual(header.options.map((item) => item.value), ['', ...expected]);
    }
});
