import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

function fixture() {
    const listeners = {};
    const fields = {};
    const form = {};
    const closers = [{}, {}];
    const classes = new Set(['hidden']);
    const modal = {
        classList: { add: x => classes.add(x), remove: x => classes.delete(x), contains: x => classes.has(x) },
        querySelector: selector => selector === '[data-attendance-form]' ? form : (fields[selector] ??= {}),
        querySelectorAll: () => closers,
        addEventListener: (name, handler) => { listeners[name] = handler; },
    };
    const button = { dataset: { checkInUrl: '/kasir/pendaftaran/registrasi/REG1/check-in', patient: 'Maryam', rm: 'RM001', doctor: 'Dokter', session: '20-10-2026 · 22:00–02:00 (+1 hari)', queue: 'D01A001', registrationId: 'REG1' }, addEventListener: (name, handler) => { listeners.open = handler; } };
    closers.forEach(b => { b.addEventListener = (name, handler) => { b.close = handler; }; });
    const document = { getElementById: () => modal, querySelectorAll: () => [button], addEventListener: (name, handler) => { listeners[name] = handler; } };
    const source = readFileSync(new URL('../../resources/views/kasir/partials/attendance-confirmation.blade.php', import.meta.url), 'utf8').match(/<script>([\s\S]*?)<\/script>/)[1];
    vm.runInNewContext(source, { document });
    return { listeners, fields, form, classes, modal, closers };
}

test('shared modal opens and populates all verification fields and existing native endpoint', () => {
    const f = fixture();
    assert.ok(f.classes.has('hidden'));
    f.listeners.open();
    assert.ok(f.classes.has('flex'));
    assert.ok(!f.classes.has('hidden'));
    assert.equal(f.form.action, '/kasir/pendaftaran/registrasi/REG1/check-in');
    for (const [field, expected] of Object.entries({ patient: 'Maryam', rm: 'RM001', doctor: 'Dokter', session: '20-10-2026 · 22:00–02:00 (+1 hari)', queue: 'D01A001', registration: 'REG1' })) {
        assert.equal(f.fields[`[data-attendance-${field}]`].textContent, expected);
    }
});

test('cancel, close, backdrop and Escape hide the shared modal; inside click does not', () => {
    const f = fixture();
    for (const close of [...f.closers.map(b => b.close), () => f.listeners.click({ target: f.modal }), () => f.listeners.keydown({ key: 'Escape' })]) {
        f.listeners.open(); close(); assert.ok(f.classes.has('hidden')); assert.ok(!f.classes.has('flex'));
    }
    f.listeners.open(); f.listeners.click({ target: {} }); assert.ok(f.classes.has('flex'));
});
