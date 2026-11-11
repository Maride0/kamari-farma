import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

function fixture({ persisted = false, legacy = false } = {}) {
    const timers = [];
    const listeners = () => ({ events: {}, addEventListener(name, fn) { this.events[name] = fn; } });
    const classes = () => { const values = new Set(); return { add: v => values.add(v), remove: v => values.delete(v) }; };
    const forms = [];
    function makeRow(form, index = 0) {
        const input = { ...listeners(), value: 'Existing medicine' };
        const hidden = { value: 'OLD' };
        const unit = { value: index ? 'kaplet' : 'tablet', readOnly: false };
        const identity = persisted && index === 0 ? { value: '42' } : null;
        const dose = legacy && persisted && index === 0 ? null : { ...listeners(), value: '' };
        const strength = dose ? { dataset: { strength: persisted && index === 0 ? '500.000000' : '', denominator: 'TABLET' }, textContent: '' } : null;
        const equivalent = {};
        const label = {};
        const guidance = {};
        const results = { ...listeners(), children: [], classList: classes(), appendChild(b) { this.children.push(b); }, set innerHTML(value) { this.children = []; } };
        const map = { '[data-racikan-item-input]': input, '[data-racikan-item-id]': hidden, '.racikan-item-results': results, 'input[name*="[satuan_snapshot]"]': unit, '[data-quantity-label]': label, '[data-unit-guidance]': guidance, '[data-ingredient-id]': identity, '[data-dose-input]': dose, '[data-strength-preview]': strength, '[data-equivalent-preview]': equivalent };
        return { dose, strength, equivalent, input, hidden, unit, label, guidance, results, identity, name: `ingredients[${index}][id_item]`, querySelector: s => map[s], closest: () => form };
    }
    for (const output of ['bungkus', 'kapsul']) {
        const add = listeners();
        const form = listeners();
        const container = { ...listeners(), rows: [], querySelectorAll(s) { return this.rows; }, insertAdjacentHTML(position, html) { this.lastHtml = html; this.rows.push(makeRow(form, this.rows.length)); }, get lastElementChild() { return this.rows.at(-1); } };
        Object.assign(form, { add, container, querySelector(s) { return s === '[data-ingredients]' ? container : s === '[data-add-ingredient]' ? add : { value: output }; } });
        container.rows.push(makeRow(form));
        forms.push(form);
    }
    let items = [];
    const document = { currentScript: { dataset: { itemSearchUrl: '/items/racikan-search' } }, getElementById: () => ({ innerHTML: '<input name="ingredients[__INDEX__][qty]">' }), querySelector: () => null, querySelectorAll: () => forms, createElement: () => ({ dataset: {} }) };
    vm.runInNewContext(readFileSync(new URL('../../public/js/racikan-clinical-entry.js', import.meta.url), 'utf8'), { document, setTimeout: fn => { timers.push(fn); return timers.length; }, clearTimeout() {}, fetch: async () => ({ ok: true, json: async () => items }) });
    return { forms, async search(row, nextItems) { items = nextItems; row.input.value = '500 mg medicine'; row.input.events.input(); timers.shift()(); await new Promise(resolve => setImmediate(resolve)); }, select(row, index = 0) { const b = row.results.children[index]; row.results.events.click({ target: { closest: () => b } }); } };
}

test('new rows show dose per output and no authoritative physical quantity', () => {
    const f = fixture();
    assert.equal(f.forms[0].container.rows[0].label.textContent, 'Dosis per Bungkus');
    assert.equal(f.forms[1].container.rows[0].label.textContent, 'Dosis per Kapsul');
});

test('selection uses structured fields without parsing name and updates equivalent on dose input', async () => {
    const f = fixture(); const row = f.forms[0].container.rows[0];
    await f.search(row, [{ id_item: 'NEW', nama_item: 'Unreliable name 999 mg', strength_value: '500.000000', denominator: 'TABLET', strength_label: '500 mg/TABLET' }]);
    assert.equal(row.hidden.value, '');
    f.select(row);
    assert.equal(row.hidden.value, 'NEW');
    assert.equal(row.strength.textContent, '500 mg/TABLET');
    row.dose.value = '250'; row.dose.events.input();
    assert.equal(row.equivalent.textContent, '0,5 TABLET per bungkus');
    row.dose.value = '50'; row.dose.events.input();
    assert.equal(row.equivalent.textContent, '0,1 TABLET per bungkus');
    row.dose.value = '0.000001'; row.dose.events.input();
    assert.equal(row.equivalent.textContent, '<0,01 TABLET per bungkus');
    await f.search(row, []);
    assert.equal(row.strength.dataset.strength, '');
    assert.equal(row.equivalent.textContent, '—');
});

test('missing structured strength never falls back to name or selling unit', async () => {
    const f = fixture(); const row = f.forms[0].container.rows[0];
    await f.search(row, [{ id_item: 'BAD', nama_item: 'Medicine 500 mg', satuan: 'strip' }]);
    f.select(row); row.dose.value = '250'; row.dose.events.input();
    assert.equal(row.equivalent.textContent, '—');
});

test('legacy persisted identity keeps manual medicine and unit fixed without search', () => {
    const f = fixture({ persisted: true, legacy: true }); const row = f.forms[0].container.rows[0];
    assert.equal(row.identity.value, '42');
    assert.equal(row.input.readOnly, true);
    assert.equal(row.unit.readOnly, true);
    assert.equal(row.input.events.input, undefined);
    assert.equal(row.results.events.click, undefined);
    assert.equal(row.label.textContent, 'Jumlah per Bungkus');
});

test('structured persisted row retains saved strength and allows dose preview only', () => {
    const f = fixture({ persisted: true }); const row = f.forms[0].container.rows[0];
    assert.equal(row.input.events.input, undefined);
    assert.equal(row.identity.value, '42');
    row.dose.value = '125'; row.dose.events.input();
    assert.equal(row.equivalent.textContent, '0,25 TABLET per bungkus');
    assert.equal(row.strength.dataset.strength, '500.000000');
});

test('new row never copies existing identity or strength snapshots', () => {
    const f = fixture({ persisted: true }); const form = f.forms[0];
    form.add.events.click();
    assert.equal(form.container.rows.length, 2);
    assert.match(form.container.lastHtml, /ingredients\[1\]/);
    assert.equal(form.container.lastElementChild.identity, null);
    assert.equal(form.container.lastElementChild.strength.dataset.strength, '');
    assert.equal(typeof form.container.lastElementChild.input.events.input, 'function');
});

test('recurring preview rounds for display without submitting physical quantity', () => {
    const f = fixture({ persisted: true }); const row = f.forms[0].container.rows[0];
    row.strength.dataset.strength = '3'; row.dose.value = '2'; row.dose.events.input();
    assert.equal(row.equivalent.textContent, '0,67 TABLET per bungkus');
});


test('localized strength and equivalent do not alter decimal calculation operands', async () => {
    const f = fixture(); const row = f.forms[0].container.rows[0];
    await f.search(row, [{ id_item: 'FRACTION', nama_item: 'Medicine', strength_value: '0.750000', denominator: 'KAPLET', strength_label: '0.75 mg/KAPLET' }]);
    f.select(row);
    assert.equal(row.strength.textContent, '0,75 mg/KAPLET');
    assert.equal(row.strength.dataset.strength, '0.750000');
    row.dose.value = '0.25'; row.dose.events.input();
    assert.equal(row.equivalent.textContent, '0,33 KAPLET per bungkus');
    assert.equal(row.dose.value, '0.25');
});


test('strength display rounds only its label and retains all operand decimals', async () => {
    const f = fixture(); const row = f.forms[0].container.rows[0];
    await f.search(row, [{ id_item: 'SMALL', nama_item: 'Medicine', strength_value: '0.123456', denominator: 'TABLET', strength_label: '0.123456 mg/TABLET' }]);
    f.select(row);
    assert.equal(row.strength.textContent, '0,12 mg/TABLET');
    assert.equal(row.strength.dataset.strength, '0.123456');
});
