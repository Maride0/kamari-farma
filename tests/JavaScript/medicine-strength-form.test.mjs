import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

function fixture({ typeValue = 'obat', mainValue = 'tablet', rows = [] } = {}) {
    const type = { value: typeValue };
    const main = { value: mainValue };
    const denominator = {};
    const enabled = {};
    const guidance = {};
    const events = {};
    const form = {
        querySelector: selector => selector === '[name="tipe_item"]' ? type : main,
        querySelectorAll: () => rows,
        addEventListener: (name, fn) => { events[name] = fn; },
    };
    const section = {
        closest: () => form,
        querySelector: selector => ({ '[data-strength-denominator]': denominator, '[data-strength-enabled]': enabled, '[data-strength-guidance]': guidance })[selector],
    };
    vm.runInNewContext(readFileSync(new URL('../../public/js/medicine-strength-form.js', import.meta.url), 'utf8'), {
        document: { querySelector: () => section }, setTimeout: fn => fn(),
    });
    return { section, type, main, denominator, enabled, guidance, events };
}

test('medicine uses proposed physical base, including package equivalence', () => {
    const f = fixture({ mainValue: 'strip', rows: [{ value: 'kaplet', disabled: false }] });
    assert.equal(f.section.hidden, false);
    assert.equal(f.denominator.value, 'KAPLET');
    assert.equal(f.enabled.disabled, false);
});

test('nonmedicine strength section is hidden and disabled; bottle cannot enable', () => {
    const f = fixture({ typeValue: 'jasa', mainValue: 'unit' });
    assert.equal(f.section.hidden, true);
    assert.equal(f.section.disabled, true);
    f.type.value = 'obat';
    f.main.value = 'botol';
    f.events.change();
    assert.equal(f.section.hidden, false);
    assert.equal(f.denominator.value, 'BOTOL');
    assert.equal(f.enabled.disabled, true);
    assert.match(f.guidance.textContent, /TABLET, KAPLET, atau KAPSUL/);
});

test('unit changes refresh denominator and ignore disabled equivalence inputs', () => {
    const f = fixture({ mainValue: 'tablet', rows: [{ value: 'ml', disabled: true }] });
    assert.equal(f.denominator.value, 'TABLET');
    f.main.value = 'kapsul';
    f.events.click();
    assert.equal(f.denominator.value, 'KAPSUL');
});
