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

test('actual cash handler sends only unformatted tender, never the display string', () => {
    const source = blade.match(/cashPayButton\?\.addEventListener\('click', \(\) => \{[\s\S]*?\n            \}\);/)[0];
    for (const value of ['', '0', '1', '292.338', '300.000', 'Rp 1.000.000']) {
        let handler;
        let sent;
        const cashAmount = input(value);
        vm.runInNewContext(source, {
            cashPayButton: { addEventListener(event, callback) { handler = callback; } },
            cashAmount, cashAmountRaw: {}, rupiah, selectedId: 'TRX-TEST', csrfToken: 'test',
            fetch(url, options) { sent = JSON.parse(options.body); return { then() {} }; },
        });
        handler();
        assert.equal(sent.cash_amount, rupiah.digits(value));
    }
});
