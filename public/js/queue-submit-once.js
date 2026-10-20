(function () {
    'use strict';

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!form.matches?.('form[data-queue-action]') || event.defaultPrevented) return;
        if (form.dataset.queueSubmitting === 'true') {
            event.preventDefault();
            return;
        }
        form.dataset.queueSubmitting = 'true';
        form.setAttribute('aria-busy', 'true');
        form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]').forEach((button) => {
            if (!button.disabled) {
                button.dataset.queueDisabled = 'true';
                button.disabled = true;
            }
        });
    });

    // A restored browser-history page must not retain the old submitting state.
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        document.querySelectorAll('form[data-queue-action]').forEach((form) => {
            delete form.dataset.queueSubmitting;
            form.removeAttribute('aria-busy');
            form.querySelectorAll('[data-queue-disabled]').forEach((button) => {
                button.disabled = false;
                delete button.dataset.queueDisabled;
            });
        });
    });
})();
