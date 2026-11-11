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
    const mainUnit = form.querySelector('[name="satuan_utama"]');
    const refresh = () => {
        const medicine = type?.value === 'obat';
        section.hidden = !medicine;
        const currentUnit = (mainUnit?.value || '').trim().toLowerCase();
        const denominatorCode = currentUnit.toUpperCase();
        denominator.value = currentUnit;
        const supported = medicine && supportedUnits.includes(denominatorCode);
        if (!supported) {
            value.value = '';
            unit.value = '';
            enabled.checked = false;
        }
        section.disabled = !supported;
    };
    mainUnit?.addEventListener('change', refresh);
    type?.addEventListener('change', refresh);
    refresh();
})();
