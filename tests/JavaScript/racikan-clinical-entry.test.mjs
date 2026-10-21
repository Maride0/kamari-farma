import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

function fixture({ persisted = false } = {}) {
    const timers = [];
    const listeners = () => ({ events: {}, addEventListener(name, fn) { this.events[name] = fn; } });
    const classes = () => { const values = new Set(); return { add: v => values.add(v), remove: v => values.delete(v) }; };
    const forms = [];
    function makeRow(form, index = 0) {
        const input = { ...listeners(), value: 'Existing medicine' };
        const hidden = { value: 'OLD' };
        const unit = { value: index ? 'kaplet' : 'tablet', readOnly: false };
        const identity = persisted && index === 0 ? { value: '42' } : null;
        const label = {};
        const guidance = {};
        const results = { ...listeners(), children: [], classList: classes(), appendChild(b) { this.children.push(b); }, set innerHTML(value) { this.children = []; } };
        const map = { '[data-racikan-item-input]': input, '[data-racikan-item-id]': hidden, '.racikan-item-results': results, 'input[name*="[satuan_snapshot]"]': unit, '[data-quantity-label]': label, '[data-unit-guidance]': guidance, '[data-ingredient-id]': identity };
        return { input, hidden, unit, label, guidance, results, identity, name: `ingredients[${index}][id_item]`, querySelector: s => map[s], closest: () => form };
    }
    for (const output of ['bungkus', 'kapsul']) {
        const add = listeners();
        const form = {};
        const container = { ...listeners(), rows: [], querySelectorAll(s) { return this.rows; }, insertAdjacentHTML(position, html) { this.lastHtml = html; this.rows.push(makeRow(form, this.rows.length)); }, get lastElementChild() { return this.rows.at(-1); } };
        Object.assign(form, { add, container, querySelector(s) { return s === '[data-ingredients]' ? container : s === '[data-add-ingredient]' ? add : { value: output }; } });
        container.rows.push(makeRow(form));
        forms.push(form);
    }
    let items = [];
    const document = { currentScript: { dataset: { itemSearchUrl: '/items' } }, getElementById: () => ({ innerHTML: '<input name="ingredients[__INDEX__][qty]">' }), querySelector: () => null, querySelectorAll: () => forms, createElement: () => ({ dataset: {} }) };
    vm.runInNewContext(readFileSync(new URL('../../public/js/racikan-clinical-entry.js', import.meta.url), 'utf8'), { document, setTimeout: fn => { timers.push(fn); return timers.length; }, clearTimeout() {}, fetch: async () => ({ ok: true, json: async () => items }) });
    return { forms, async search(row, nextItems) { items = nextItems; row.input.value = '500 mg medicine'; row.input.events.input(); timers.shift()(); await new Promise(resolve => setImmediate(resolve)); }, select(row, index = 0) { const b = row.results.children[index]; row.results.events.click({ target: { closest: () => b } }); } };
}

test('each group derives its quantity label and keeps units read-only', () => {
    const f = fixture();
    assert.equal(f.forms[0].container.rows[0].label.textContent, 'Jumlah per Bungkus');
    assert.equal(f.forms[1].container.rows[0].label.textContent, 'Jumlah per Kapsul');
    for (const form of f.forms) assert.equal(form.container.rows[0].unit.readOnly, true);
});

test('item selection replaces stale unit with item-specific clinical unit; medicine names are not parsed', async () => {
    const f = fixture();
    const row = f.forms[0].container.rows[0];
    await f.search(row, [{ id_item: 'NEW', nama_item: 'Medicine 500 mg', satuan: 'strip', racikan_unit: 'kaplet' }]);
    assert.equal(row.hidden.value, '');
    assert.equal(row.unit.value, '');
    f.select(row);
    assert.equal(row.hidden.value, 'NEW');
    assert.equal(row.unit.value, 'kaplet');
    assert.equal(row.guidance.textContent, '');
    assert.equal(f.forms[1].container.rows[0].unit.value, 'tablet');
});

test('missing clinical unit never falls back to a package or name-inferred mg value', async () => {
    const f = fixture();
    const row = f.forms[0].container.rows[0];
    await f.search(row, [{ id_item: 'AMBIGUOUS', nama_item: 'Medicine 500 mg', satuan: 'strip', racikan_unit: null }]);
    f.select(row);
    assert.equal(row.unit.value, '');
    assert.match(row.guidance.textContent, /belum tersedia/);
});

test('additional ingredient rows reuse the shared template and same unit behavior', () => {
    const f = fixture();
    const form = f.forms[0];
    form.add.events.click();
    assert.equal(form.container.rows.length, 2);
    assert.match(form.container.lastHtml, /ingredients\[1\]/);
    assert.equal(form.container.lastElementChild.unit.readOnly, true);
    assert.equal(form.container.lastElementChild.label.textContent, 'Jumlah per Bungkus');
});


test('persisted ingredient identity keeps medicine and unit fixed without binding search', () => {
    const f = fixture({ persisted: true });
    const row = f.forms[0].container.rows[0];
    assert.equal(row.identity.value, '42');
    assert.equal(row.input.readOnly, true);
    assert.equal(row.unit.readOnly, true);
    assert.equal(row.input.events.input, undefined);
    assert.equal(row.results.events.click, undefined);
    assert.equal(row.hidden.value, 'OLD');
});

test('adding a new row never copies the persisted ingredient ID', () => {
    const f = fixture({ persisted: true });
    const form = f.forms[0];
    form.add.events.click();
    assert.equal(form.container.rows[0].identity.value, '42');
    assert.equal(form.container.lastElementChild.identity, null);
    assert.equal(typeof form.container.lastElementChild.input.events.input, 'function');
});
