(function () {
    const searchUrl = document.currentScript?.dataset.itemSearchUrl;
    const template = document.getElementById('racikan-ingredient-template');
    if (!template || !searchUrl) return;
    const rowHtml = (index) => template.innerHTML.replaceAll('__INDEX__', String(index));

    const setupSearch = (row) => {
        const input = row.querySelector('[data-racikan-item-input]');
        const hidden = row.querySelector('[data-racikan-item-id]');
        const results = row.querySelector('.racikan-item-results');
        const unit = row.querySelector('input[name*="[satuan_snapshot]"]');
        if (!input || !hidden || !results) return;
        const output = row.closest('[data-racikan-form]')?.querySelector('[name="satuan_hasil_snapshot"]')?.value || 'bungkus';
        row.querySelector('[data-quantity-label]').textContent = `Jumlah per ${output.charAt(0).toUpperCase() + output.slice(1)}`;
        const guidance = row.querySelector('[data-unit-guidance]');
        unit.readOnly = true;
        if (row.querySelector('[data-ingredient-id]')?.value) {
            input.readOnly = true;
            return;
        }
        let timer;
        const render = (items) => {
            results.innerHTML = '';
            if (!items.length) {
                results.innerHTML = '<div class="px-3 py-2 text-xs text-slate-500">Tidak ada obat aktif</div>';
                return;
            }
            items.forEach((item) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'block w-full px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50';
                button.textContent = item.nama_item;
                button.dataset.id = item.id_item;
                button.dataset.unit = item.racikan_unit || '';
                results.appendChild(button);
            });
        };
        input.addEventListener('input', () => {
            hidden.value = '';
            unit.value = '';
            guidance.textContent = 'Pilih obat untuk menentukan satuan.';
            if (timer) clearTimeout(timer);
            const query = input.value.trim();
            if (!query) { results.classList.add('hidden'); return; }
            timer = setTimeout(() => fetch(`${searchUrl}?q=${encodeURIComponent(query)}`).then((response) => response.ok ? response.json() : []).then(render).then(() => results.classList.remove('hidden')).catch(() => results.classList.add('hidden')), 250);
        });
        input.addEventListener('blur', () => setTimeout(() => results.classList.add('hidden'), 150));
        results.addEventListener('click', (event) => {
            const button = event.target.closest('button');
            if (!button) return;
            input.value = button.textContent.trim();
            hidden.value = button.dataset.id || '';
            unit.value = button.dataset.unit || '';
            guidance.textContent = unit.value ? '' : 'Satuan klinis obat belum tersedia. Periksa master satuan.';
            results.classList.add('hidden');
        });
    };

    const addRacikan = document.querySelector('[data-add-racikan]');
    addRacikan?.querySelector('[data-cancel-racikan]')?.addEventListener('click', () => {
        const form = addRacikan.querySelector('form');
        form.reset();
        const container = form.querySelector('[data-ingredients]');
        container.innerHTML = rowHtml(0);
        setupSearch(container.firstElementChild);
        addRacikan.open = false;
        addRacikan.querySelector('summary').focus();
    });

    document.querySelectorAll('[data-racikan-form]').forEach((form) => {
        const container = form.querySelector('[data-ingredients]');
        if (!container) return;
        container.querySelectorAll('[data-ingredient-row]').forEach(setupSearch);
        form.querySelector('[data-add-ingredient]')?.addEventListener('click', () => {
            const indexes = Array.from(container.querySelectorAll('input[name^="ingredients["]')).map((input) => Number((input.name.match(/ingredients\[(\d+)\]/) || [])[1] || 0));
            const index = indexes.length ? Math.max(...indexes) + 1 : 0;
            container.insertAdjacentHTML('beforeend', rowHtml(index));
            setupSearch(container.lastElementChild);
        });
        container.addEventListener('click', (event) => {
            if (event.target.closest('[data-remove-ingredient]')) {
                const rows = container.querySelectorAll('[data-ingredient-row]');
                if (rows.length > 1) event.target.closest('[data-ingredient-row]').remove();
            }
        });
    });
})();
