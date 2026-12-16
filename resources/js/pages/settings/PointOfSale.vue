<script setup>
import { ref, computed, onMounted } from 'vue';
import { SettingsApi } from '@/lib/settings';
import { useAuthStore } from '@/stores/auth';
import { Loader2, Monitor, Printer, MonitorSmartphone, Check } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Till defaults.
 *
 * Where a fired round goes used to be a dropdown on the terminal, which meant
 * the answer depended on whichever browser the cashier happened to be standing
 * at — and a new device started on whatever the code defaulted to. It is a
 * decision about how the restaurant runs, so it is settled here once and every
 * order follows it.
 */

const auth = useAuthStore();

const activeBranchLabel = computed(() => {
    const id = auth.user?.current_branch_id;
    if (id !== null && id !== undefined) {
        return auth.user?.branches?.find((branch) => String(branch.id) === String(id))?.name || 'Current branch';
    }

    return 'All branches';
});

const settings = ref({ kitchen_dispatch: 'both', print_width_mm: 68 });

// How wide receipts and kitchen slips are drawn. A thermal head prints less
// than the roll is wide, and how much less depends on the printer: too wide
// and the right edge (the Total column) is cut off.
const PRINT_WIDTHS = [
    { value: 72, label: '72 mm', hint: 'Full width of an 80 mm printer that prints edge to edge' },
    { value: 70, label: '70 mm', hint: '80 mm roll' },
    { value: 68, label: '68 mm (recommended)', hint: '80 mm roll; fits almost every printer' },
    { value: 66, label: '66 mm', hint: '80 mm roll, printer with wide margins' },
    { value: 64, label: '64 mm', hint: '80 mm roll, printer with very wide margins' },
    { value: 48, label: '48 mm', hint: '58 mm roll' },
];
const loading = ref(true);
const saving = ref(false);
const error = autoHideRef('');
const notice = autoHideRef('');

// Without the Kitchen display module there is no board to send to, so the only
// honest answer is paper.
const hasKitchenBoard = computed(() => auth.hasModule('kitchen'));

const DISPATCH = [
    {
        value: 'print',
        label: 'Print only',
        hint: 'A paper ticket goes to the station printer. Nothing reaches a screen.',
        icon: Printer,
        needsBoard: false,
    },
    {
        value: 'board',
        label: 'Kitchen board only',
        hint: 'The order appears on the kitchen display. No paper is used.',
        icon: Monitor,
        needsBoard: true,
    },
    {
        value: 'both',
        label: 'Print and board',
        hint: 'Both — the usual choice while the kitchen is still working off paper.',
        icon: MonitorSmartphone,
        needsBoard: true,
    },
];

const options = computed(() => DISPATCH.filter((o) => !o.needsBoard || hasKitchenBoard.value));

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const data = await SettingsApi.pos();
        settings.value = data.pos;

        // A plan that dropped the Kitchen display leaves the saved answer
        // pointing at a screen nobody has. Fall back rather than show a choice
        // that cannot work.
        if (!hasKitchenBoard.value && settings.value.kitchen_dispatch !== 'print') {
            settings.value.kitchen_dispatch = 'print';
        }
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the till settings.';
    } finally {
        loading.value = false;
    }
}

async function save() {
    saving.value = true;
    error.value = '';
    notice.value = '';
    try {
        const data = await SettingsApi.updatePos({
            kitchen_dispatch: settings.value.kitchen_dispatch,
            print_width_mm: Number(settings.value.print_width_mm),
        });
        settings.value = data.pos;
        // Keep the signed-in session in step: the terminal reads these off the
        // session payload, so without this the till would run on the old answer
        // until the next sign-in.
        if (auth.tenant) auth.tenant.pos = data.pos;
        notice.value = 'Till settings saved.';
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not save the till settings.';
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div class="space-y-6">
        <div>
            <h1 class="flex items-center gap-2 text-2xl font-semibold tracking-tight">
                <Monitor class="size-6 text-primary" /> Point of sale
            </h1>
            <p class="text-sm text-muted-foreground">
                Defaults every order follows for {{ activeBranchLabel }}, so the cashier does not answer the same question each time
            </p>
        </div>

        <p v-if="notice" class="rounded-lg border border-primary/30 bg-primary/5 px-4 py-3 text-sm text-primary">{{ notice }}</p>
        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive">{{ error }}</p>

        <p v-if="loading" class="text-muted-foreground">Loading…</p>

        <div v-else class="card max-w-2xl !p-5">
            <h2 class="font-semibold">Where kitchen orders go</h2>
            <p class="mt-0.5 text-sm text-muted-foreground">
                Applies the moment a round is sent, on every order from now on.
            </p>

            <p v-if="!hasKitchenBoard" class="mt-3 rounded-lg border bg-muted/40 px-3 py-2 text-xs text-muted-foreground">
                Your plan does not include the Kitchen display, so paper is the only route available.
            </p>

            <div class="mt-4 space-y-2">
                <button
                    v-for="o in options"
                    :key="o.value"
                    type="button"
                    class="flex w-full items-start gap-3 rounded-lg border px-4 py-3 text-left transition-colors"
                    :class="settings.kitchen_dispatch === o.value
                        ? 'border-primary bg-primary/5'
                        : 'hover:bg-accent'"
                    @click="settings.kitchen_dispatch = o.value"
                >
                    <component :is="o.icon" class="mt-0.5 size-5 shrink-0" :class="settings.kitchen_dispatch === o.value ? 'text-primary' : 'text-muted-foreground'" />
                    <span class="min-w-0 flex-1">
                        <span class="block text-sm font-medium text-foreground">{{ o.label }}</span>
                        <span class="block text-xs text-muted-foreground">{{ o.hint }}</span>
                    </span>
                    <Check v-if="settings.kitchen_dispatch === o.value" class="mt-0.5 size-4 shrink-0 text-primary" />
                </button>
            </div>

            <div class="mt-6 border-t pt-5">
                <h2 class="flex items-center gap-2 font-semibold"><Printer class="size-4 text-muted-foreground" /> Receipt printer width</h2>
                <p class="mt-0.5 text-sm text-muted-foreground">
                    If the right edge of printed receipts is cut off (for example the Total shows "1,14" instead of "1,140"), choose a smaller width.
                    If there is a wide empty margin on the right, choose a larger one.
                </p>
                <select v-model.number="settings.print_width_mm" class="input mt-3 w-full max-w-xs">
                    <option v-for="w in PRINT_WIDTHS" :key="w.value" :value="w.value">{{ w.label }}</option>
                </select>
                <p class="mt-1 text-xs text-muted-foreground">{{ PRINT_WIDTHS.find((w) => w.value === settings.print_width_mm)?.hint }}</p>
            </div>

            <div class="mt-5 flex justify-end">
                <button class="btn-primary" :disabled="saving" @click="save">
                    <Loader2 v-if="saving" class="size-4 animate-spin" /> Save
                </button>
            </div>
        </div>
    </div>
</template>
