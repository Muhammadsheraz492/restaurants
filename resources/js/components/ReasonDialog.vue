<script setup>
import { ref, watch } from 'vue';
import { AlertTriangle, Loader2 } from 'lucide-vue-next';
import PosDialog from '@/components/PosDialog.vue';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Confirms a sensitive till action — void, discount, price override, reprint,
 * table transfer — and takes the reason for it.
 *
 * This used to demand a manager's PIN as well. The PIN was removed at the
 * owner's instruction: the permission catalogue already decides who may void or
 * discount, so a second secret on top of it slowed the queue down without
 * deciding anything the role had not already decided.
 *
 * The reason stays, and is not optional. It is what makes "voids by cashier"
 * and "discounts by cashier" worth reading.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    action: { type: String, default: 'this action' },
    busy: { type: Boolean, default: false },
    error: { type: String, default: '' },
});

const emit = defineEmits(['confirm', 'cancel', 'update:open']);

const reason = ref('');
const localError = autoHideRef('');

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen) {
            reason.value = '';
            localError.value = '';
        }
    }
);

function submit() {
    if (!reason.value.trim()) {
        localError.value = 'Give a reason — it goes on the record against your name.';

        return;
    }

    localError.value = '';
    emit('confirm', { reason: reason.value.trim() });
}

function cancel() {
    emit('update:open', false);
    emit('cancel');
}
</script>

<template>
    <PosDialog
        :open="open"
        :title="`Confirm ${action}`"
        subtitle="Recorded against your name and shown on the daily reports"
        :icon="AlertTriangle"
        tone="warning"
        size="md"
        :busy="busy"
        @close="cancel"
    >
        <label class="label" for="action-reason">Reason</label>
        <input
            id="action-reason"
            v-model="reason"
            class="input"
            placeholder="Why is this needed?"
            autofocus
            @keyup.enter="submit"
        />
        <p v-if="localError || error" class="mt-3 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">
            {{ localError || error }}
        </p>

        <template #footer>
            <div class="flex justify-end gap-2">
                <button class="btn-ghost" :disabled="busy" @click="cancel">Cancel</button>
                <button class="btn-primary" :disabled="busy || !reason.trim()" @click="submit">
                    <Loader2 v-if="busy" class="size-4 animate-spin" /> Confirm
                </button>
            </div>
        </template>
    </PosDialog>
</template>
