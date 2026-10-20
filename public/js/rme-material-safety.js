(function (root) {
    'use strict';
    const states = [];
    const message = 'Simpan perubahan bahan/alat terlebih dahulu sebelum finalisasi.';

    function createState() {
        let revision = 0;
        let savedRevision = 0;
        let saving = false;
        const state = {
            markDirty() { revision++; },
            beginSave() {
                if (saving) return null;
                saving = true;
                return revision;
            },
            saved(sentRevision) { savedRevision = Math.max(savedRevision, sentRevision); },
            finishSave() { saving = false; },
            blocksFinalization() { return saving || revision !== savedRevision; },
        };
        states.push(state);
        return state;
    }

    function guardFinalization(event, feedback) {
        if (!states.some(state => state.blocksFinalization())) return true;
        event.preventDefault();
        event.stopImmediatePropagation();
        if (feedback) {
            feedback.textContent = message;
            feedback.classList.remove('hidden');
            feedback.focus?.();
        }
        return false;
    }

    root.KamariMaterialSafety = { createState, guardFinalization };
})(globalThis);
