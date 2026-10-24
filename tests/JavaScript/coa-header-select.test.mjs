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
        value: '1', options: [option(''), option('1', 'aset'), option('2', 'kewajiban'), option('4', 'pendapatan')],
        replaceChildren(...children) { this.options = children; },
    };
    bindCoaHeaderSelect(type, header);
    assert.deepEqual(header.options.map((item) => item.value), ['', '1']);
    assert.equal(header.value, '1');
    assert.ok(header.options.every((item) => !item.disabled && !item.hidden));
    type.value = 'pendapatan';
    change();
    assert.deepEqual(header.options.map((item) => item.value), ['', '4']);
    assert.equal(header.value, '');
    header.value = '4';
    change();
    assert.equal(header.value, '4');
    type.value = 'aset';
    change();
    assert.deepEqual(header.options.map((item) => item.value), ['', '1']);
    assert.equal(header.value, '');
});
