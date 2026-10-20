import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

function fixture() {
    const listeners = {};
    const button = { disabled: false, dataset: {} };
    const preDisabled = { disabled: true, dataset: {} };
    const form = {
        dataset: {}, attributes: {}, matches: (selector) => selector === 'form[data-queue-action]',
        setAttribute(key, value) { this.attributes[key] = value; },
        removeAttribute(key) { delete this.attributes[key]; },
        querySelectorAll(selector) { return selector === '[data-queue-disabled]' ? [button, preDisabled].filter(b => b.dataset.queueDisabled) : [button, preDisabled]; },
    };
    const document = { addEventListener(name, handler) { listeners[name] = handler; }, querySelectorAll() { return [form]; } };
    const window = { addEventListener(name, handler) { listeners[name] = handler; } };
    vm.runInNewContext(readFileSync(new URL('../../public/js/queue-submit-once.js', import.meta.url), 'utf8'), { document, window });
    const submit = (target = form, cancelled = false) => {
        const event = { target, defaultPrevented: cancelled, preventDefault() { this.defaultPrevented = true; } };
        listeners.submit(event);
        return event;
    };
    return { form, button, preDisabled, submit, listeners };
}

test('first submit remains native and disables buttons; second submit is prevented', () => {
    const f = fixture();
    assert.equal(f.submit().defaultPrevented, false);
    assert.equal(f.button.disabled, true);
    assert.equal(f.form.attributes['aria-busy'], 'true');
    assert.equal(f.submit().defaultPrevented, true);
});

test('unrelated forms and cancelled submits remain untouched', () => {
    const f = fixture();
    assert.equal(f.submit({ matches: () => false }).defaultPrevented, false);
    assert.equal(f.submit(f.form, true).defaultPrevented, true);
    assert.equal(f.button.disabled, false);
    assert.equal(f.form.dataset.queueSubmitting, undefined);
});

test('browser-history restore releases only controls disabled by this handler', () => {
    const f = fixture();
    f.submit();
    f.listeners.pageshow({ persisted: true });
    assert.equal(f.button.disabled, false);
    assert.equal(f.preDisabled.disabled, true);
    assert.equal(f.form.attributes['aria-busy'], undefined);
    assert.equal(f.submit().defaultPrevented, false);
});
