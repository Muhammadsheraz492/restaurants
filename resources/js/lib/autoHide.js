import { customRef, getCurrentScope, onScopeDispose } from 'vue';

/**
 * A ref for a message that should not outstay its welcome — an error or a
 * "saved" notice. Setting it shows it; a few seconds later it clears itself
 * back to the starting value. Setting it again restarts the clock.
 */
export function autoHideRef(initial = '', ms = 6000) {
    let timer = null;

    if (getCurrentScope()) {
        onScopeDispose(() => clearTimeout(timer));
    }

    return customRef((track, trigger) => {
        let value = initial;

        return {
            get() {
                track();
                return value;
            },
            set(next) {
                clearTimeout(timer);
                value = next;
                if (next) {
                    timer = setTimeout(() => {
                        value = initial;
                        trigger();
                    }, ms);
                }
                trigger();
            },
        };
    });
}
