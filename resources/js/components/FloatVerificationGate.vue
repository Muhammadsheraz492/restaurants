<script setup>
import { ref, computed, onMounted } from 'vue';
import { RegisterApi } from '@/lib/register';
import { useMoney } from '@/composables/useMoney';
import { Wallet, Loader2, AlertTriangle, CheckCircle2 } from 'lucide-vue-next';
import NumberInput from '@/components/NumberInput.vue';
import { autoHideRef } from '@/lib/autoHide';

/**
 * The opening-float check, shown the moment someone signs in with a drawer
 * waiting for them.
 *
 * It is deliberately a wall, not a notice: a manager has put cash in a drawer
 * and named this person as the one taking it, and nothing else in the app
 * should happen until they have counted it. There is no close button and no
 * permission behind it — counting your own float is a duty, not a privilege, so
 * it cannot be switched off on the Roles screen. The only ways past are
 * confirming the count or signing out.
 *
 * Whatever they type is accepted. A mismatch is shown plainly and recorded as a
 * float variance against the manager who set it; it never blocks the shift,
 * because a wrong float must not stop the till from opening.
 */

const emit = defineEmits(['verified', 'logout']);

// Only the till is walled off: selling needs a counted float, but the rest of
// the app (and cancelling a drawer opened by mistake) must stay reachable.
const props = defineProps({ blocking: { type: Boolean, default: true } });

const { format, toPaisa } = useMoney();

const session = ref(null);
const counted = ref('');
const notes = ref('');
const busy = ref(false);
const error = autoHideRef('');

onMounted(check);

/** Look for a drawer opened for this user and still awaiting their count. */
async function check() {
    try {
        const current = await RegisterApi.current();
        session.value = current?.status === 'pending' ? current : null;
    } catch (_) {
        // Never let this block the app on a network hiccup — the API refuses
        // sales without a verified session anyway.
        session.value = null;
    }
}

defineExpose({ check });

const expected = computed(() => session.value?.opening_float ?? 0);

/** Live difference, so they see a shortage before they commit to it. */
const difference = computed(() => {
    if (counted.value === '') return null;

    return toPaisa(counted.value) - expected.value;
});

async function confirm() {
    busy.value = true;
    error.value = '';
    try {
        await RegisterApi.verify(session.value.id, {
            counted_float: toPaisa(counted.value || 0),
            notes: notes.value || null,
        });
        session.value = null;
        counted.value = '';
        notes.value = '';
        emit('verified');
        // The till loaded its drawer as "pending"; tell it the float is in so
        // it unlocks without a reload.
        window.dispatchEvent(new CustomEvent('drawer-verified'));
    } catch (e) {
        error.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not confirm the float. Try again.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Teleport to="body">
        <div v-if="session && props.blocking" class="fixed inset-0 z-[60] flex items-center justify-center bg-black/60 p-4">
            <div class="relative sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto rounded-xl border bg-card p-6 shadow-xl">
                <div class="flex items-start gap-3">
                    <div class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary">
                        <Wallet class="size-6" />
                    </div>
                    <div>
                        <h2 class="text-lg font-semibold text-foreground">Count your cash drawer</h2>
                        <p class="mt-1 text-sm text-muted-foreground">
                            <span class="font-medium text-foreground">{{ session.opened_by || 'A manager' }}</span>
                            opened this drawer for you. Count what is in it before you start selling.
                        </p>
                    </div>
                </div>

                <div class="mt-5 rounded-lg bg-muted/50 p-3">
                    <div class="flex items-center justify-between text-sm">
                        <span class="text-muted-foreground">Cash they say is in the drawer</span>
                        <span class="text-base font-semibold text-foreground">{{ format(expected) }}</span>
                    </div>
                </div>

                <div class="mt-4 space-y-3">
                    <div>
                        <label class="label">Cash you counted (Rs)</label>
                        <NumberInput v-model="counted" min="0" step="0.01" placeholder="0.00" autofocus @keyup.enter="counted !== '' && !busy && confirm()" />
                    </div>

                    <!-- The whole point of the prompt: say plainly what is missing. -->
                    <div
                        v-if="difference !== null"
                        class="flex items-start gap-2 rounded-lg px-3 py-2 text-sm"
                        :class="
                            difference === 0
                                ? 'bg-emerald-50 text-emerald-700'
                                : difference < 0
                                  ? 'bg-destructive/10 text-destructive'
                                  : 'bg-amber-50 text-amber-700'
                        "
                    >
                        <CheckCircle2 v-if="difference === 0" class="mt-0.5 size-4 shrink-0" />
                        <AlertTriangle v-else class="mt-0.5 size-4 shrink-0" />
                        <span v-if="difference === 0">The drawer matches. You are good to go.</span>
                        <span v-else-if="difference < 0">
                            <strong>{{ format(Math.abs(difference)) }} short.</strong>
                            Recount, or tell your manager now — this is recorded against the drawer.
                        </span>
                        <span v-else>
                            <strong>{{ format(difference) }} extra.</strong>
                            Recount, or tell your manager now — this is recorded against the drawer.
                        </span>
                    </div>

                    <div v-if="difference !== null && difference !== 0">
                        <label class="label">What happened? <span class="text-muted-foreground">(optional)</span></label>
                        <input v-model="notes" class="input" placeholder="Short by one 500 note" />
                    </div>

                    <p v-if="error" class="text-sm text-destructive">{{ error }}</p>
                </div>

                <button class="btn-primary mt-5 w-full" :disabled="busy || counted === ''" @click="confirm">
                    <Loader2 v-if="busy" class="size-4 animate-spin" />
                    Confirm and start my shift
                </button>

                <p class="mt-3 text-center text-xs text-muted-foreground">
                    You cannot take orders until this is done.
                    <button class="underline underline-offset-2 hover:text-foreground" @click="emit('logout')">
                        Sign out instead
                    </button>
                </p>
            </div>
        </div>
    </Teleport>
</template>
