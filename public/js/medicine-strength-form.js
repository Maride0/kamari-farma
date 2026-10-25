(function () {
    const section = document.querySelector('[data-strength-section]');
    if (!section) return;
    const form = section.closest('form');
    const type = form.querySelector('[name="tipe_item"]');
    const denominator = section.querySelector('[data-strength-denominator]');
    const value = section.querySelector('[name="strength_value"]');
    const unit = section.querySelector('[name="strength_unit"]');
    const enabled = section.querySelector('[data-strength-enabled]');
    const supportedUnits = JSON.parse(section.dataset.strengthSupportedUnits || '[]');
    const preferred = JSON.parse(section.dataset.basePreference || '[]');
    const refresh = () => {
        const medicine = type.value === 'obat';
        section.hidden = !medicine;
        const main = form.querySelector('[name="satuan_utama"]')?.value || '';
        const rows = Array.from(form.querySelectorAll('[data-satuan-kecil]')).filter(row => !row.disabled);
        const base = preferred.map(candidate => rows.find(row => row.value === candidate)?.value).find(Boolean) || rows[0]?.value || main;
        denominator.value = base.toUpperCase();
        const supported = medicine && supportedUnits.includes(denominator.value);
        if (!supported) {
            value.value = '';
            unit.value = '';
            enabled.checked = false;
        }
        section.disabled = !supported;
    };
    form.addEventListener('change', refresh);
    form.addEventListener('click', () => setTimeout(refresh, 0));
    refresh();
})();
