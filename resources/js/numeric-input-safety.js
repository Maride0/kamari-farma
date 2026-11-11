const installedScopes = new WeakSet();

// Opt in stable form containers so newly inserted rows inherit protection.
// Cancel only native wheel stepping; never blur, rewrite values, or emit events.
export function installNumericWheelGuards(root) {
    for (const scope of root.querySelectorAll('[data-numeric-wheel-guard]')) {
        if (installedScopes.has(scope)) continue;
        installedScopes.add(scope);
        scope.addEventListener('wheel', (event) => {
            const input = event.target;
            if (input?.matches?.('input[type="number"]')
                && input === input.ownerDocument.activeElement
                && !input.disabled && !input.readOnly) {
                event.preventDefault();
            }
        }, { passive: false });
    }
}
