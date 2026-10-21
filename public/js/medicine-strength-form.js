(function () {
    const section = document.querySelector('[data-strength-section]');
    if (!section) return;
    const form = section.closest('form');
    const type = form.querySelector('[name="tipe_item"]');
    const denominator = section.querySelector('[data-strength-denominator]');
    const enabled = section.querySelector('[data-strength-enabled]');
    const guidance = section.querySelector('[data-strength-guidance]');
    const solid = ['TABLET', 'KAPLET', 'KAPSUL'];
    const preferred = ['tablet', 'kaplet', 'kapsul', 'ml', 'unit'];
    const refresh = () => {
        const medicine = type.value === 'obat';
        section.hidden = !medicine;
        section.disabled = !medicine;
        const main = form.querySelector('[name="satuan_utama"]')?.value || '';
        const rows = Array.from(form.querySelectorAll('[data-satuan-kecil]')).filter(row => !row.disabled);
        const base = rows.find(row => preferred.includes(row.value))?.value || rows[0]?.value || main;
        denominator.value = base.toUpperCase();
        const supported = solid.includes(denominator.value);
        enabled.disabled = !supported;
        guidance.textContent = medicine && !supported ? 'Pilih satuan dasar TABLET, KAPLET, atau KAPSUL untuk mengisi kekuatan obat.' : '';
    };
    form.addEventListener('change', refresh);
    form.addEventListener('click', () => setTimeout(refresh, 0));
    refresh();
})();
