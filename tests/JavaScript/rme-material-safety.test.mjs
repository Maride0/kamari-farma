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

test('RME wiring guards before field cloning and adds the shared placeholder immediately', () => {
    const view = readFileSync(new URL('../../resources/views/dokter/ui/rme_show.blade.php', import.meta.url), 'utf8');
    assert.match(view, /rowsContainer\.appendChild\(row\);\s*var placeholder = document\.getElementById\('unsaved-material-row-template'\);\s*if \(placeholder\) rowsContainer\.appendChild\(placeholder\.content\.cloneNode\(true\)\)/);
    assert.ok(view.indexOf('guardFinalization(event,') < view.indexOf("finalizeForm.querySelectorAll('input[data-clone]')"));
    assert.match(view, /finalizeForm\.appendChild\(hidden\);\s*}\);\s*}, true\)/);
    assert.match(view, /materialState\.saved\(savedRevision\)/);
    assert.match(view, /materialState\.finishSave\(\)/);
    const scripts = [...view.matchAll(/<script>([\s\S]*?)<\/script>/g)];
    for (const script of scripts) new vm.Script(script[1]);
});
