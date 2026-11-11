import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/dokter/ui/eresep_show.blade.php', import.meta.url), 'utf8');
const source = [...blade.matchAll(/<script>([\s\S]*?)<\/script>/g)].map(match => match[1]).find(script => script.includes('const dirtyOthers'));

function fixture({ fail = false } = {}) {
    class Form {
        constructor(id, name) {
            this.dataset = id ? { racikanId: id } : {};
            this.action = `/fixture/${id || 'new'}`;
            this.events = {};
            this.fields = [
                ['nama_racikan', name], ['qty_hasil', '10'], ['aturan_pakai', 'twice'], ['catatan', 'saved note'],
                ['ingredients[0][ingredient_id]', '101'], ['ingredients[0][id_item]', 'MED1'], ['ingredients[0][qty]', '1'],
                ['ingredients[1][ingredient_id]', '102'], ['ingredients[1][id_item]', 'MED2'], ['ingredients[1][qty]', '2'],
            ].map(([name, value]) => ({ name, value, defaultValue: value, disabled: false }));
            this.status = {};
            this.valid = true;
        }
        field(name) { return this.fields.find(field => field.name === name); }
        querySelector(selector) {
            if (selector === '[data-racikan-cancel-status]') return this.status;
            const name = selector.match(/^\[name="([^"]+)"\]$/)?.[1];
            return this.field(name);
        }
        cloneNode() {
            const copy = new Form(this.dataset.racikanId, '');
            copy.fields = this.fields.map(field => ({ ...field }));
            return copy;
        }
        reset() { this.fields.forEach(field => field.value = field.defaultValue); }
        get childNodes() { return [{ fields: this.fields.map(field => ({ ...field })) }]; }
        replaceChildren(node) { this.fields = node.fields; this.status = {}; }
        addEventListener(type, fn) { (this.events[type] ??= []).push(fn); }
        async dispatchEvent(event) { for (const fn of this.events[event.type] || []) await fn(event); }
        reportValidity() { return this.valid; }
        async submit() {
            const event = { type: 'submit', prevented: false, preventDefault() { this.prevented = true; } };
            await this.dispatchEvent(event);
            return event;
        }
        async cancel() { await this.dispatchEvent({ type: 'click', target: { closest: () => ({}) } }); }
    }
    class Data {
        constructor(form) { this.rows = form.fields.filter(field => !field.disabled).map(field => [field.name, field.value]); }
        entries() { return this.rows.values(); }
        forEach(fn) { this.rows.forEach(([key, value]) => fn(value, key)); }
        append(key, value) { this.rows.push([key, value]); }
    }
    const a = new Form('A', 'Puyer A');
    const b = new Form('B', 'Puyer B');
    const ordinary = new Form(null, 'ordinary');
    ordinary.fields = [{ name: 'draft_revision', value: 'a'.repeat(64) }, { name: 'items[7][qty]', value: '4' }];
    const finalize = new Form(null, 'final');
    const feedback = { textContent: '', hidden: true, classList: { remove() { feedback.hidden = false; }, add() { feedback.hidden = true; } }, scrollIntoView() {} };
    const requests = [];
    let reloads = 0;
    const document = {
        getElementById: id => ({ 'eresep-form': ordinary, 'eresep-finalize-form': finalize, 'draft-action-error': feedback }[id]),
        querySelectorAll(selector) {
            if (selector === '[data-racikan-form]') return [a, b];
            if (selector === '[data-racikan-delete]') return [];
            return [...a.fields, ...b.fields, ...ordinary.fields];
        },
    };
    vm.runInNewContext(source, {
        document, FormData: Data, Event: class { constructor(type) { this.type = type; } }, confirm: () => true,
        fetch: async (url, options) => { requests.push({ url, rows: options.body.rows }); return { ok: !fail, json: async () => ({ message: 'Fixture validation error' }) }; },
        window: { location: { reload() { reloads++; } } },
    });
    return { a, b, ordinary, finalize, requests, feedback, reloads: () => reloads };
}

test('one dirty racikan saves normally and carries sparse ordinary fields and revision', async () => {
    const f = fixture(); f.a.field('qty_hasil').value = '12';
    await f.a.submit();
    assert.equal(f.requests.length, 1);
    assert.equal(f.reloads(), 1);
    assert.ok(f.requests[0].rows.some(([key, value]) => key === 'draft[items][7][qty]' && value === '4'));
    assert.ok(f.requests[0].rows.some(([key, value]) => key === 'draft[draft_revision]' && value === 'a'.repeat(64)));
});

test('two dirty forms block both saves and identify the other persisted racikan', async () => {
    const f = fixture(); f.a.field('nama_racikan').value = 'Edited A'; f.b.field('nama_racikan').value = 'Edited B';
    await f.a.submit();
    assert.match(f.feedback.textContent, /Puyer B.*\(B\)/);
    assert.match(f.feedback.textContent, /Batalkan Perubahan/);
    await f.b.submit();
    assert.match(f.feedback.textContent, /Puyer A.*\(A\)/);
    assert.equal(f.requests.length, 0);
    assert.equal(f.reloads(), 0);
    assert.equal(f.a.field('nama_racikan').value, 'Edited A');
    assert.equal(f.b.field('nama_racikan').value, 'Edited B');
});

test('cancel restores only A, including removed and added ingredients, with no request or deletion', async () => {
    const f = fixture(); const baselineA = f.a.fields.map(field => [field.name, field.value]);
    f.a.field('qty_hasil').value = '33';
    f.a.fields = f.a.fields.filter(field => !field.name.startsWith('ingredients[0]'));
    f.a.fields.push({ name: 'ingredients[8][id_item]', value: 'NEW', defaultValue: '' });
    f.b.field('qty_hasil').value = '77'; f.ordinary.fields[1].value = '19';
    let restored = 0; f.a.addEventListener('racikan:restored', () => restored++);
    await f.a.cancel();
    assert.deepEqual(f.a.fields.map(field => [field.name, field.value]), baselineA);
    assert.equal(f.b.field('qty_hasil').value, '77');
    assert.equal(f.ordinary.fields[1].value, '19');
    assert.equal(f.a.dataset.racikanId, 'A');
    assert.equal(restored, 1);
    assert.match(f.a.status.textContent, /dibatalkan/);
    assert.equal(f.requests.length, 0);
    assert.equal(f.reloads(), 0);
    await f.b.submit();
    assert.equal(f.requests.length, 1);
    assert.equal(f.reloads(), 1);
});

test('cancel is repeatable and recomputes clean state without changing the baseline', async () => {
    const f = fixture();
    for (const value of ['21', '22']) { f.a.field('qty_hasil').value = value; await f.a.cancel(); assert.equal(f.a.field('qty_hasil').value, '10'); }
    f.b.field('qty_hasil').value = '30';
    await f.b.submit();
    assert.equal(f.requests.length, 1);
});

test('ordinary save and finalize remain blocked until all dirty racikans are handled', async () => {
    const f = fixture(); f.a.field('qty_hasil').value = '11'; f.b.field('qty_hasil').value = '12';
    assert.equal((await f.ordinary.submit()).prevented, true);
    assert.match(f.feedback.textContent, /Puyer A.*Puyer B/);
    assert.equal((await f.finalize.submit()).prevented, true);
    await f.a.cancel();
    assert.equal((await f.ordinary.submit()).prevented, true);
    assert.match(f.feedback.textContent, /Puyer B/);
    await f.b.cancel();
    assert.equal((await f.ordinary.submit()).prevented, false);
    assert.equal((await f.finalize.submit()).prevented, false);
    assert.equal(f.requests.length, 0);
});

test('client validation and failed saves retain edits, and cancel still restores the saved baseline', async () => {
    const f = fixture({ fail: true }); f.a.field('qty_hasil').value = '44'; f.a.valid = false;
    await f.a.submit(); assert.equal(f.requests.length, 0);
    f.a.valid = true; await f.a.submit();
    assert.equal(f.requests.length, 1);
    assert.equal(f.reloads(), 0);
    assert.equal(f.a.field('qty_hasil').value, '44');
    assert.match(f.feedback.textContent, /Fixture validation error/);
    await f.a.cancel();
    assert.equal(f.a.field('qty_hasil').value, '10');
    assert.equal(f.requests.length, 1);
});
