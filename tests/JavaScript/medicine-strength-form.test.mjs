import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

function fixture({ typeValue = 'obat', mainValue = 'tablet', rows = [] } = {}) {
    const typeEvents = {};
    const mainEvents = {};
    const type = { value: typeValue, addEventListener: (name, fn) => { typeEvents[name] = fn; } };
    const main = { value: mainValue, addEventListener: (name, fn) => { mainEvents[name] = fn; } };
    const denominator = { value: mainValue };
    const value = { value: '500' };
    const unit = { value: 'MG' };
    const enabled = {};
    const events = {};
    const scheduled = [];
    const form = {
        querySelector: selector => selector === '[name="tipe_item"]' ? type : main,
        querySelectorAll: () => rows,
        addEventListener: (name, fn) => { events[name] = fn; },
    };
    const section = {
        dataset: {
            strengthSupportedUnits: JSON.stringify(['TABLET', 'KAPLET', 'KAPSUL']),
            basePreference: JSON.stringify(['tablet', 'kaplet', 'kapsul', 'ml', 'unit']),
        },
        closest: () => form,
        querySelector: selector => ({
            '[data-strength-denominator]': denominator,
            '[name="strength_value"]': value,
            '[name="strength_unit"]': unit,
            '[data-strength-enabled]': enabled,
        })[selector],
    };
    vm.runInNewContext(readFileSync(new URL('../../public/js/medicine-strength-form.js', import.meta.url), 'utf8'), {
        document: { querySelector: () => section }, setTimeout: fn => scheduled.push(fn),
    });
    return {
        section, type, main, denominator, value, unit, enabled, events, scheduled,
        dispatchChange(target) {
            (target === 'main' ? mainEvents.change : typeEvents.change)?.();
            events.change?.();
            while (scheduled.length) scheduled.shift()();
        },
    };
}

test('current main unit is authoritative over persisted base and equivalence rows', () => {
    const f = fixture({ mainValue: 'strip', rows: [{ value: 'kaplet', disabled: false }] });
    assert.equal(f.section.hidden, false);
    assert.equal(f.denominator.value, 'strip');
    assert.equal(f.section.disabled, true);
});

test('tablet, kaplet, and kapsul main units enable medicine strength and display the lowercase base', () => {
    for (const unit of ['tablet', 'kaplet', 'kapsul']) {
        const f = fixture({ mainValue: unit });
        assert.equal(f.denominator.value, unit);
        assert.equal(f.section.disabled, false);
    }
});

test('nonmedicine strength section is hidden and disabled; bottle cannot enable', () => {
    const f = fixture({ typeValue: 'jasa', mainValue: 'unit' });
    assert.equal(f.section.hidden, true);
    assert.equal(f.section.disabled, true);
    f.type.value = 'obat';
    f.main.value = 'botol';
    f.dispatchChange('type');
    assert.equal(f.section.hidden, false);
    assert.equal(f.denominator.value, 'botol');
    assert.equal(f.section.disabled, true);
    assert.equal(f.value.value, '');
    assert.equal(f.unit.value, '');
});

test('unit changes refresh denominator and ignore disabled equivalence inputs', () => {
    const f = fixture({ mainValue: 'tablet', rows: [{ value: 'ml', disabled: true }] });
    assert.equal(f.denominator.value, 'tablet');
    f.main.value = 'kapsul';
    f.dispatchChange('main');
    assert.equal(f.denominator.value, 'kapsul');
});

test('live main-unit change overrides stale edit base and equivalence state immediately', () => {
    const row = { value: 'unit', disabled: false };
    const f = fixture({ mainValue: 'pcs', rows: [row] });
    assert.equal(f.denominator.value, 'pcs');
    assert.equal(f.section.disabled, true);
    f.main.value = 'tablet';
    f.dispatchChange('main');

    assert.equal(f.denominator.value, 'tablet');
    assert.equal(f.section.disabled, false);
    assert.equal(row.disabled, false);
});

test('edit transitions from persisted supported and unsupported units follow live selection', () => {
    const supportedEdit = fixture({ mainValue: 'tablet' });
    supportedEdit.value.value = '500';
    supportedEdit.unit.value = 'MG';
    supportedEdit.enabled.checked = true;
    supportedEdit.main.value = 'pcs';
    supportedEdit.dispatchChange('main');
    assert.equal(supportedEdit.section.disabled, true);
    assert.equal(supportedEdit.denominator.value, 'pcs');
    assert.equal(supportedEdit.value.value, '');
    assert.equal(supportedEdit.unit.value, '');
    assert.equal(supportedEdit.enabled.checked, false);

    const unsupportedEdit = fixture({ mainValue: 'pcs' });
    assert.equal(unsupportedEdit.section.disabled, true);
    unsupportedEdit.main.value = 'tablet';
    unsupportedEdit.dispatchChange('main');
    assert.equal(unsupportedEdit.section.disabled, false);
    assert.equal(unsupportedEdit.denominator.value, 'tablet');
});

test('changing to an unsupported main unit clears strength and disables structured racikan', () => {
    const f = fixture({ mainValue: 'tablet' });
    f.enabled.checked = true;
    f.main.value = 'botol';
    f.dispatchChange('main');

    assert.equal(f.denominator.value, 'botol');
    assert.equal(f.section.disabled, true);
    assert.equal(f.enabled.checked, false);
});

test('unsaved create form follows current type and main-unit selections without saving or reloading', () => {
    const f = fixture({ typeValue: 'obat', mainValue: 'unit' });
    assert.equal(f.section.disabled, true);
    assert.equal(f.denominator.value, 'unit');

    f.main.value = 'tablet';
    f.dispatchChange('main');
    assert.equal(f.section.disabled, false);
    assert.equal(f.denominator.value, 'tablet');

    f.main.value = 'kapsul';
    f.dispatchChange('main');
    assert.equal(f.section.disabled, false);
    assert.equal(f.denominator.value, 'kapsul');

    f.main.value = 'unit';
    f.dispatchChange('main');
    assert.equal(f.section.disabled, true);
    assert.equal(f.denominator.value, 'unit');
    assert.equal(f.value.value, '');
    assert.equal(f.unit.value, '');
    assert.equal(f.enabled.checked, false);

    f.main.value = 'tablet';
    f.dispatchChange('main');
    f.enabled.checked = true;
    f.value.value = '250';
    f.type.value = 'lainnya';
    f.dispatchChange('type');
    assert.equal(f.section.disabled, true);
    assert.equal(f.denominator.value, 'tablet');
    assert.equal(f.value.value, '');
    assert.equal(f.unit.value, '');
    assert.equal(f.enabled.checked, false);
});
