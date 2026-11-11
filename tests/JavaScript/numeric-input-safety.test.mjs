import test from 'node:test';
import assert from 'node:assert/strict';
import { installNumericWheelGuards } from '../../resources/js/numeric-input-safety.js';

function fixture() {
    const listeners = [];
    const scope = { addEventListener(type, listener, options) { listeners.push({ type, listener, options }); } };
    const root = { querySelectorAll(selector) { assert.equal(selector, '[data-numeric-wheel-guard]'); return [scope]; } };
    installNumericWheelGuards(root);
    const document = { activeElement: null };
    const input = { value: '1.000', step: '0.001', ownerDocument: document, matches: selector => selector === 'input[type="number"]' };
    document.activeElement = input;
    const wheel = () => {
        const event = { target: input, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
        listeners[0].listener(event);
        return event;
    };
    return { root, listeners, document, input, wheel };
}

test('focused numeric wheel is canceled without blur, edits, precision changes or autosubmit events', () => {
    const f = fixture();
    f.input.blur = f.input.dispatchEvent = () => assert.fail('must not blur or dispatch input/change');
    assert.equal(f.wheel().defaultPrevented, true);
    assert.equal(f.document.activeElement, f.input);
    assert.equal(f.input.value, '1.000');
    assert.equal(f.input.step, '0.001');
    assert.equal(f.listeners[0].options.passive, false);
    assert.deepEqual(f.listeners.map(x => x.type), ['wheel']); // Keyboard and spinner behavior is untouched.
});

test('unfocused, read-only, disabled, text, date and time controls are unaffected', () => {
    for (const kind of ['unfocused', 'readOnly', 'disabled', 'text', 'date', 'time']) {
        const f = fixture();
        if (kind === 'unfocused') f.document.activeElement = null;
        else if (kind === 'readOnly' || kind === 'disabled') f.input[kind] = true;
        else f.input.matches = () => false;
        assert.equal(f.wheel().defaultPrevented, false, kind);
    }
});

test('delegation protects new dynamic numeric rows and initialization is idempotent', () => {
    const f = fixture();
    installNumericWheelGuards(f.root);
    assert.equal(f.listeners.length, 1);
    const added = { ...f.input, value: '500' };
    f.document.activeElement = added;
    let prevented = false;
    f.listeners[0].listener({ target: added, preventDefault() { prevented = true; } });
    assert.equal(prevented, true);
    assert.equal(added.value, '500');
});

test('critical forms opt in and RME no longer registers its own duplicate wheel listener', async () => {
    const { readFileSync } = await import('node:fs');
    for (const view of [
        'admin/items/_form', 'kasir/items/_form', 'admin/dokter/form',
        'admin/settings/fee-dokter', 'admin/settings/qris',
        'dokter/ui/rme_show', 'dokter/ui/eresep_show', 'kasir/pos',
    ]) {
        const html = readFileSync(new URL(`../../resources/views/${view}.blade.php`, import.meta.url), 'utf8');
        assert.match(html, /data-numeric-wheel-guard/, view);
        assert.doesNotMatch(html, /addEventListener\(['"]wheel['"]/, 'use the shared guard only');
    }
});

test('actual POS blur/Enter autosubmit handlers remain safe with the shared wheel guard', async () => {
    const { readFileSync } = await import('node:fs');
    const { runInNewContext } = await import('node:vm');
    const view = readFileSync(new URL('../../resources/views/kasir/pos.blade.php', import.meta.url), 'utf8');
    const source = view.slice(view.indexOf('const qtyForms ='), view.indexOf('const openDrawer ='));
    const f = fixture();
    const handlers = {};
    let submits = 0;
    f.input.addEventListener = (name, listener) => { handlers[name] = listener; };
    const form = {
        dataset: {},
        querySelector: selector => selector === '[data-qty-input]' ? f.input : null,
        addEventListener() {},
        requestSubmit() { submits++; },
    };
    runInNewContext(source, { document: { querySelectorAll: () => [form] } });
    handlers.focus();
    for (let i = 0; i < 17; i++) {
        if (!f.wheel().defaultPrevented) f.input.value = String(Number(f.input.value) - .001);
    }
    handlers.blur();
    assert.equal(submits, 0);
    assert.equal(f.input.value, '1.000');
    f.input.value = '2';
    handlers.blur();
    assert.equal(submits, 1);
    handlers.keydown({ key: 'ArrowUp' });
    assert.equal(submits, 1);
    let prevented = false;
    handlers.keydown({ key: 'Enter', preventDefault() { prevented = true; } });
    assert.equal(submits, 2);
    assert.equal(prevented, true);
    assert.match(view, /name="discount_percent"\s+min="0"\s+max="100"\s+step="1"/);
});
