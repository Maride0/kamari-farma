// One instance enhances one native patient select. The select remains the ID source
// consumed by registration's existing shared-hidden-field synchronization.
export function patientSelector() {
    return {
        patients: [], query: '', selectedId: '', open: false, active: -1, listId: '',
        init() {
            this.patients = JSON.parse(this.$el.dataset.patients).map(patient => ({
                id: String(patient.id_pasien), name: patient.nama_pasien,
                record: patient.no_rm || patient.id_pasien,
                label: `${patient.nama_pasien} — ${patient.no_rm || patient.id_pasien}`,
            }));
            this.listId = `${this.$refs.source.id}-results`;
            const selected = this.patients.find(patient => patient.id === this.$refs.source.value);
            this.selectedId = selected?.id || '';
            this.query = selected?.label || '';
            this.publish();
        },
        get results() {
            const selected = this.patients.find(patient => patient.id === this.selectedId);
            const query = this.query === selected?.label ? '' : this.query.trim().toLowerCase();
            return this.patients.filter(patient => !query
                || patient.name.toLowerCase().includes(query)
                || patient.record.toLowerCase().includes(query)
                || patient.label.toLowerCase().includes(query));
        },
        get activeId() {
            return this.open && this.active >= 0 && this.results[this.active]
                ? `${this.listId}-${this.active}` : null;
        },
        publish() {
            this.$refs.source.value = this.selectedId;
            this.$refs.source.dispatchEvent(new Event('change', { bubbles: true }));
        },
        edit(value) {
            this.query = value;
            this.selectedId = '';
            this.publish();
            this.open = true;
            this.active = -1;
        },
        select(patient) {
            const selected = this.patients.find(option => option.id === patient.id);
            if (!selected) return;
            this.selectedId = selected.id;
            this.query = selected.label;
            this.publish();
            this.close();
            this.$refs.search.focus();
        },
        clear() {
            this.edit('');
            this.$refs.search.focus();
        },
        close() {
            this.open = false;
            this.active = -1;
        },
        navigate(event) {
            if (event.key === 'Tab') { this.close(); return; }
            if (event.key === 'Escape') {
                if (this.open) event.preventDefault();
                this.close();
                return;
            }
            if (event.key === 'Enter') {
                event.preventDefault();
                if (this.open && this.results[this.active]) this.select(this.results[this.active]);
                else this.open = true;
                return;
            }
            if (!['ArrowDown', 'ArrowUp'].includes(event.key)) return;
            event.preventDefault();
            this.open = true;
            const count = this.results.length;
            if (!count) { this.active = -1; return; }
            this.active = event.key === 'ArrowDown'
                ? (this.active + 1) % count
                : (this.active < 0 ? count - 1 : (this.active - 1 + count) % count);
            this.$nextTick(() => this.$el.querySelector(`[data-patient-option="${this.active}"]`)
                ?.scrollIntoView({ block: 'nearest' }));
        },
    };
}
