<script setup>
import { computed, ref, watch } from 'vue';
import { AlertTriangle, HelpCircle, Trash2 } from 'lucide-vue-next';
import PosDialog from '@/components/PosDialog.vue';
import { confirmState, answerConfirm } from '@/lib/confirm';

/**
 * Draws whatever askConfirm() is asking. Mounted once, at the root, so any
 * screen — or the HTTP layer — can ask without placing a dialog of its own.
 */
const note = ref('');

watch(
    () => confirmState.open,
    (open) => {
        if (open) note.value = '';
    },
);

const icon = computed(() => (confirmState.tone === 'danger' ? Trash2 : confirmState.tone === 'warning' ? AlertTriangle : HelpCircle));
const needsNote = computed(() => !!confirmState.reason?.required && !note.value.trim());

function confirm() {
    if (needsNote.value) return;
    answerConfirm(confirmState.reason ? { reason: note.value.trim() } : true);
}
</script>

<template>
    <PosDialog :open="confirmState.open" :title="confirmState.title" :icon="icon" :tone="confirmState.tone" size="md" :layer="200" @close="answerConfirm(false)">
        <p v-if="confirmState.message" class="whitespace-pre-line text-sm text-muted-foreground">{{ confirmState.message }}</p>

        <div v-if="confirmState.reason" class="mt-4">
            <label class="label" for="confirm-note">
                {{ confirmState.reason.label || 'Reason' }}
                <span v-if="!confirmState.reason.required" class="font-normal text-muted-foreground">(optional)</span>
            </label>
            <input id="confirm-note" v-model="note" class="input" :placeholder="confirmState.reason.placeholder || ''" maxlength="255" autofocus @keyup.enter="confirm" />
        </div>

        <template #footer>
            <div class="flex justify-end gap-2">
                <button class="btn-ghost" @click="answerConfirm(false)">Cancel</button>
                <button :class="confirmState.tone === 'danger' ? 'btn-destructive' : 'btn-primary'" :disabled="needsNote" @click="confirm">
                    {{ confirmState.confirmLabel }}
                </button>
            </div>
        </template>
    </PosDialog>
</template>
