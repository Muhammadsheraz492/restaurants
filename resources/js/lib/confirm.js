import { reactive } from 'vue';
export const confirmState = reactive({
    open: false,
    title: '',
    message: '',
    confirmLabel: 'Confirm',
    tone: 'primary',
    reason: null,
    resolve: null,
});

export function askConfirm({ title = 'Are you sure?', message = '', confirmLabel = 'Confirm', tone = 'primary', reason = null } = {}) {
    confirmState.resolve?.(false);

    return new Promise((resolve) => {
        Object.assign(confirmState, { open: true, title, message, confirmLabel, tone, reason, resolve });
    });
}

export function answerConfirm(value) {
    const resolve = confirmState.resolve;
    Object.assign(confirmState, { open: false, resolve: null });
    resolve?.(value);
}
