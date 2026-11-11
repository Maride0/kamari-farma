import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { readFileSync } from 'node:fs';

function safety() {
    const context = {};
    vm.runInNewContext(readFileSync(new URL('../../public/js/rme-material-safety.js', import.meta.url), 'utf8'), context);
    return context.KamariMaterialSafety;
}
function event() {
    return { prevented: false, stopped: false, preventDefault() { this.prevented = true; }, stopImmediatePropagation() { this.stopped = true; } };
}

test('clean forms permit finalization; dirty edits block with visible feedback', () => {
    const api = safety();
    const state = api.createState();
    assert.equal(api.guardFinalization(event(), null), true);
    state.markDirty();
    const e = event();
    const feedback = { classList: { remove(name) { assert.equal(name, 'hidden'); } } };
    assert.equal(api.guardFinalization(e, feedback), false);
    assert.equal(e.prevented, true);
    assert.equal(e.stopped, true);
    assert.equal(feedback.textContent, 'Simpan perubahan bahan/alat terlebih dahulu sebelum finalisasi.');
});

test('in-flight save blocks finalization and duplicate save; success releases it', () => {
    const api = safety();
    const state = api.createState();
    state.markDirty();
    const revision = state.beginSave();
    assert.equal(state.beginSave(), null);
    assert.equal(api.guardFinalization(event(), null), false);
    state.saved(revision);
    assert.equal(state.blocksFinalization(), true);
    state.finishSave();
    assert.equal(api.guardFinalization(event(), null), true);
});

test('failed save retains unsaved edits', () => {
    const state = safety().createState();
    state.markDirty();
    state.beginSave();
    state.finishSave();
    assert.equal(state.blocksFinalization(), true);
});

test('edits during save remain dirty until their own successful save', () => {
    const state = safety().createState();
    state.markDirty();
    const revision = state.beginSave();
    state.markDirty();
    state.saved(revision);
    state.finishSave();
    assert.equal(state.blocksFinalization(), true);
    const newer = state.beginSave();
    state.saved(newer);
    state.finishSave();
    assert.equal(state.blocksFinalization(), false);
});

test('a dirty second editor blocks finalization independently', () => {
    const api = safety();
    const first = api.createState();
    const second = api.createState();
    first.markDirty();
    const revision = first.beginSave();
    second.markDirty();
    first.saved(revision);
    first.finishSave();
    assert.equal(api.guardFinalization(event(), null), false);
});

test('RME material rows wait for a selected service, use delegated removal, and load eligible options', () => {
    const view = readFileSync(new URL('../../resources/views/dokter/ui/rme_show.blade.php', import.meta.url), 'utf8');
    assert.match(view, /data-material-hint>Pilih layanan terlebih dahulu\./);
    assert.match(view, /if \(!serviceSelect \|\| !serviceSelect\.value\) return;/);
    assert.match(view, /syncMaterialAvailability\(select\.closest\('\.layanan-row'\), false\)/);
    assert.match(view, /rows\.addEventListener\('click'/);
    assert.match(view, /window\.KamariRmeMaterialUi\.loadItems\(select\)/);
    assert.match(view, /Tidak ada bahan\/barang aktif/);
    assert.match(view, /Bahan tidak dapat dimuat/);
    const scripts = [...view.matchAll(/<script>([\s\S]*?)<\/script>/g)];
    for (const script of scripts) new vm.Script(script[1]);
});

test('RME material quantity step follows the selected discrete or measured unit', () => {
    const view = readFileSync(new URL('../../resources/views/dokter/ui/rme_show.blade.php', import.meta.url), 'utf8');
    assert.match(view, /data-discrete-material-units='@json\(\\App\\Services\\RmeLayananMaterialService::DISCRETE_MATERIAL_UNIT_CODES\)'/);
    assert.match(view, /var discrete = discreteUnits\.includes\(String\(unitCode\)\.trim\(\)\.toLowerCase\(\)\);\s*if \(quantity\) \{\s*quantity\.step = discrete \? '1' : '0\.001';\s*quantity\.min = discrete \? '1' : '0\.001';/);
    assert.match(view, /window\.KamariRmeMaterialUi\.updateUnit\(select\)/);
    assert.match(view, /data-material-qty/);
});
