import test from 'node:test';
import assert from 'node:assert/strict';
import { patientSelector } from '../../resources/js/patient-selector.js';

const patients = [
    { id_pasien: 'P1', nama_pasien: 'Amelia', no_rm: 'RM001' },
    { id_pasien: 'P2', nama_pasien: 'Amelia', no_rm: 'RM002' },
    { id_pasien: 'P3', nama_pasien: 'Maryam', no_rm: 'RM003' },
];
function fixture(selected = '') {
    const source = new EventTarget();
    source.id = 'registration-patient';
    source.value = selected;
    const hidden = [{ value: '' }, { value: '' }];
    source.addEventListener('change', () => hidden.forEach(input => { input.value = source.value; }));
    const component = patientSelector();
    const scrolled = [];
    component.$el = { dataset: { patients: JSON.stringify(patients) }, querySelector: selector => ({ scrollIntoView(options) { scrolled.push({ selector, options }); } }) };
    component.$refs = { source, search: { focus() {} } };
    component.$nextTick = callback => callback();
    component.init();
    return { component, source, hidden, scrolled };
}
function key(component, value) {
    const event = { key: value, prevented: false, preventDefault() { this.prevented = true; } };
    component.navigate(event);
    return event;
}

test('case-insensitive name and medical record search distinguishes duplicate names', () => {
    const { component: c } = fixture();
    c.edit('aMeLiA');
    assert.deepEqual(c.results.map(p => p.label), ['Amelia — RM001', 'Amelia — RM002']);
    c.edit('  rm002 ');
    assert.deepEqual(c.results.map(p => p.id), ['P2']);
});

test('mouse selection synchronizes only the ID to both forms and survives mode switching', () => {
    const { component: c, source, hidden } = fixture();
    c.select(c.patients[1]);
    assert.equal(source.value, 'P2');
    assert.deepEqual(hidden.map(input => input.value), ['P2', 'P2']);
    assert.equal(c.query, 'Amelia — RM002');
    // Tabs close/open the same component rather than creating new patient state.
    c.close(); c.open = true;
    assert.equal(c.selectedId, 'P2');
    assert.deepEqual(hidden.map(input => input.value), ['P2', 'P2']);
});

test('any typed edit clears the prior ID immediately, including a matching typed label', () => {
    const { component: c, hidden } = fixture('P1');
    c.edit('Amelia — RM002');
    assert.equal(c.selectedId, '');
    assert.deepEqual(hidden.map(input => input.value), ['', '']);
    key(c, 'Enter');
    assert.equal(c.selectedId, ''); // Typing a label is not selection.
    c.edit('nonexistent patient');
    assert.equal(c.results.length, 0);
    assert.equal(c.activeId, null);
    c.select({ id: 'fabricated-id' });
    assert.deepEqual(hidden.map(input => input.value), ['', '']);
});

test('clear removes both the selected ID and text without creating a patient', () => {
    const { component: c, hidden } = fixture('P2');
    c.clear();
    assert.equal(c.query, '');
    assert.equal(c.selectedId, '');
    assert.deepEqual(hidden.map(input => input.value), ['', '']);
});

test('ArrowDown/ArrowUp select an active option, scroll it into view and Enter commits it', () => {
    const { component: c, hidden, scrolled } = fixture();
    assert.equal(key(c, 'ArrowDown').prevented, true);
    assert.equal(c.activeId, 'registration-patient-results-0');
    key(c, 'ArrowDown');
    key(c, 'ArrowUp');
    assert.equal(c.active, 0);
    assert.equal(scrolled.length, 3);
    assert.equal(key(c, 'Enter').prevented, true);
    assert.deepEqual(hidden.map(input => input.value), ['P1', 'P1']);
    assert.equal(c.open, false);
    assert.equal(c.activeId, null);
});

test('Escape closes without changing selection; Tab closes without trapping focus', () => {
    const { component: c, hidden } = fixture('P1');
    c.open = true;
    assert.equal(key(c, 'Escape').prevented, true);
    assert.equal(c.open, false);
    c.open = true;
    assert.equal(key(c, 'Tab').prevented, false);
    assert.equal(c.open, false);
    assert.deepEqual(hidden.map(input => input.value), ['P1', 'P1']);
    c.clear(); c.edit('missing'); key(c, 'ArrowDown');
    assert.equal(c.active, -1);
    assert.equal(c.activeId, null);
});

test('valid old patient ID restores the label; stale IDs restore no patient', () => {
    assert.equal(fixture('P3').component.query, 'Maryam — RM003');
    const { component: c, hidden } = fixture('deleted-id');
    assert.equal(c.query, '');
    assert.equal(c.selectedId, '');
    assert.deepEqual(hidden.map(input => input.value), ['', '']);
});
