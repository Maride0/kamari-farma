import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import '../../public/js/pos-rupiah.js';

const rupiah = globalThis.KamariRupiah;
const input = (value, caret = value.length) => ({ value, selectionStart: caret, setSelectionRange(start, end) { this.selectionStart = start; this.selectionEnd = end; } });

for (const [raw, display] of [['', ''], ['0', '0'], ['1', '1'], ['1000', '1.000'], ['300000', '300.000'], ['1000000', '1.000.000'], ['Rp 300.000', '300.000'], ['300.000', '300.000'], ['0001', '1']]) {
    test(`formats ${JSON.stringify(raw)} and retains digits-only raw`, () => {
        const field = input(raw);
        const hidden = {};
        rupiah.sync(field, hidden);
        assert.equal(field.value, display);
        assert.equal(hidden.value, rupiah.digits(raw));
        assert.match(hidden.value, /^[0-9]*$/);
    });
}

test('caret stays beside the same digits during a middle edit', () => {
    const field = input('3100.000', 2);
    rupiah.sync(field, {});
    assert.equal(field.value, '3.100.000');
    assert.equal(field.selectionStart, 3);
});

const blade = readFileSync(new URL('../../resources/views/kasir/pos.blade.php', import.meta.url), 'utf8');
test('live change uses raw numbers for exact, overpaid and insufficient tender', () => {
    const source = blade.match(/const updateChange = \(value\) => \{[\s\S]*?\n            \};/)[0];
    for (const [amount, expected] of [[292338, 'Rp 0'], [300000, 'Rp 7.662'], [1, 'Rp 0'], [0, 'Rp 0']]) {
        const cashChange = {};
        vm.runInNewContext(`${source}\nupdateChange(${amount});`, { cashChange, totalAmount: 292338, rupiah });
        assert.equal(cashChange.textContent, expected);
    }
});

const cashSource = blade.match(/cashPayButton\?\.addEventListener\('click', async \(\) => \{[\s\S]*?\n            \}\);/)[0];
function cashContext(value, response) {
    const context = {
        cashAmount: input(value), cashAmountRaw: {}, rupiah, selectedId: 'TRX-TEST', csrfToken: 'test',
        cashSubmitting: false, cashChange: {},
        cashPaymentError: { textContent: '', classList: { add() {}, remove() {} } },
        cashPayButton: { addEventListener(event, callback) { context.handler = callback; } },
        window: { location: { href: 'unchanged', reload() { throw new Error('Unexpected reload'); } } },
        async fetch(url, options) { context.sent = JSON.parse(options.body); return response; },
    };
    vm.runInNewContext(cashSource, context);
    return context;
}

test('actual cash handler sends only unformatted tender, never the display string', async () => {
    for (const value of ['', '0', '1', '292.338', '300.000', 'Rp 1.000.000']) {
        const context = cashContext(value, { ok: false, async json() { return { message: 'Rejected' }; } });
        await context.handler();
        assert.equal(context.sent.cash_amount, rupiah.digits(value));
    }
});

test('422/409 failures show backend errors without redirecting or losing tender', async () => {
    for (const payload of [{ errors: { cash_amount: ['Uang kurang'] } }, { message: 'QRIS masih aktif' }]) {
        const context = cashContext('300.000', { ok: false, async json() { return payload; } });
        await context.handler();
        assert.equal(context.window.location.href, 'unchanged');
        assert.equal(context.cashAmount.value, '300.000');
        assert.equal(context.cashPaymentError.textContent, payload.message || 'Uang kurang');
        assert.equal(context.cashPayButton.disabled, false);
    }
});

test('success displays authoritative change and redirects only after success', async () => {
    const context = cashContext('300.000', { ok: true, async json() { return { success: true, cash_amount: 300000, total: 292338, change: 7662 }; } });
    await context.handler();
    assert.equal(context.cashChange.textContent, 'Rp 7.662');
    assert.notEqual(context.window.location.href, 'unchanged');
});

test('double clicks cannot dispatch a second request while the first is pending', async () => {
    let resolve;
    let calls = 0;
    const context = cashContext('300.000', null);
    context.fetch = () => { calls++; return new Promise(done => { resolve = done; }); };
    const first = context.handler();
    await context.handler();
    assert.equal(calls, 1);
    resolve({ ok: false, async json() { return { message: 'Rejected' }; } });
    await first;
});
