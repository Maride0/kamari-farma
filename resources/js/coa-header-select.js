export function bindCoaHeaderSelect(typeSelect, headerSelect) {
    const options = Array.from(headerSelect.options, (option) => option.cloneNode(true));
    const update = () => {
        const selected = headerSelect.value;
        const compatible = options.filter((option) => !option.value || option.dataset.type === typeSelect.value);
        headerSelect.replaceChildren(...compatible.map((option) => {
            const copy = option.cloneNode(true);
            copy.hidden = false;
            copy.disabled = false;
            return copy;
        }));
        headerSelect.value = compatible.some((option) => option.value === selected) ? selected : '';
    };
    update();
    typeSelect.addEventListener('change', update);
}

if (typeof document !== 'undefined') {
    document.querySelectorAll('form').forEach((form) => {
        const type = form.querySelector('[data-coa-type]');
        const header = form.querySelector('[data-coa-header]');
        if (type && header) bindCoaHeaderSelect(type, header);
    });
}
