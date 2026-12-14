<script setup>
import { localToday, localMonthStart, localMonthEnd } from '@/lib/dates';
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { HrApi, PAY_TYPES, SALARY_TYPES } from '@/lib/admin';
import { useMoney } from '@/composables/useMoney';
import DatePicker from '@/components/DatePicker.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import DataTable from '@/components/DataTable.vue';
import {
    AlertTriangle, ArrowLeft, CalendarRange, CreditCard, Gift, Loader2, Save, Search, Users, Wallet,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Start — or change — a payroll run.
 *
 * Two kinds. A REGULAR run works each salary out from attendance, commission
 * and components. A BONUS run pays one amount per person and nothing else, so
 * an Eid payout never has to pretend to be a month's wages.
 *
 * The same screen edits a draft, because "who is in this run" is exactly what
 * you come back to change.
 */

const route = useRoute();
const router = useRouter();
const { format } = useMoney();

const editing = computed(() => Boolean(route.params.id));


const form = ref({
    run_type: 'regular',
    period_start: localMonthStart(),
    period_end: localMonthEnd(),
    notes: '',
});

const run = ref(null);
const rows = ref([]);
const meta = ref({ totals: {} });
const selected = ref(new Set());
const skipAdvance = ref(new Set());
const search = ref('');
const loading = ref(true);
const saving = ref(false);
const error = autoHideRef('');

const isBonus = computed(() => form.value.run_type === 'bonus');

const runTypeOptions = [
    { value: 'regular', label: 'Regular salary' },
    { value: 'bonus', label: 'Bonus' },
];

// Until the draft is loaded, its saved ticks must not be overwritten by the
// "everyone" default the candidate list applies.
let restored = !editing.value;

onMounted(async () => {
    if (editing.value) {
        try {
            run.value = await HrApi.payrollRun(route.params.id);

            if (!run.value.is_draft) {
                error.value = 'Only a draft run can be changed.';
            }

            form.value = {
                run_type: run.value.run_type || 'regular',
                period_start: run.value.period_start,
                period_end: run.value.period_end,
                notes: run.value.notes || '',
            };

        } catch (e) {
            error.value = e.response?.data?.message || 'Could not load that payroll run.';
        }
    }

    await loadCandidates();
});

watch(() => [form.value.period_start, form.value.period_end], (next, prev) => {
    if (prev && (next[0] !== prev[0] || next[1] !== prev[1])) loadCandidates();
});

async function loadCandidates() {
    if (!form.value.period_start || !form.value.period_end) return;

    loading.value = true;
    try {
        const res = await HrApi.payrollCandidates({
            period_start: form.value.period_start,
            period_end: form.value.period_end,
        });
        rows.value = res.data;
        meta.value = res.meta;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the staff list.';
    } finally {
        loading.value = false;
    }
}

const visible = computed(() => {
    const q = search.value.trim().toLowerCase();

    return q ? rows.value.filter((r) => (r.name || '').toLowerCase().includes(q)) : rows.value;
});

// Everybody can be in a run: no salary structure just means no base pay,
// and their attendance, commission and components still belong on a payslip.
const selectable = computed(() => visible.value);
const allSelected = computed(() =>
    selectable.value.length > 0 && selectable.value.every((r) => selected.value.has(r.id)),
);

function toggle(row) {
    const next = new Set(selected.value);
    next.has(row.id) ? next.delete(row.id) : next.add(row.id);
    selected.value = next;
}

function toggleAll() {
    const next = new Set(selected.value);
    const select = !allSelected.value;
    selectable.value.forEach((r) => (select ? next.add(r.id) : next.delete(r.id)));
    selected.value = next;
}

function toggleAdvance(row, recover) {
    const next = new Set(skipAdvance.value);
    recover ? next.delete(row.id) : next.add(row.id);
    skipAdvance.value = next;
}

const chosen = computed(() => rows.value.filter((r) => selected.value.has(r.id)));
const baseTotal = computed(() => chosen.value.reduce((s, r) => s + Number(r.base_amount || 0), 0));
// What a bonus run comes to: the sum of everyone's Bonus component.
const bonusTotal = computed(() => chosen.value.reduce((s, r) => s + Number(r.standing_bonus || 0), 0));
const chosenWithAdvances = computed(() => chosen.value.filter((r) => r.outstanding_advance > 0));
const advanceTotal = computed(() =>
    chosenWithAdvances.value
        .filter((r) => !skipAdvance.value.has(r.id))
        .reduce((s, r) => s + Number(r.outstanding_advance || 0), 0),
);
const alreadyPaid = computed(() => chosen.value.filter((r) => r.already_paid));
// Somebody with no Bonus component cannot be in a bonus run at all: the
// server refuses it rather than paying them nothing.
const missingBonus = computed(() => (isBonus.value ? chosen.value.filter((r) => !r.standing_bonus) : []));

const canSave = computed(() => selected.value.size > 0 && (!isBonus.value || missingBonus.value.length === 0));

async function save() {
    saving.value = true;
    error.value = '';
    try {
        const payload = {
            run_type: form.value.run_type,
            period_start: form.value.period_start,
            period_end: form.value.period_end,
            notes: form.value.notes || null,
            employee_ids: [...selected.value],
            advance_opt_outs: [...skipAdvance.value],
        };

        const saved = editing.value
            ? await HrApi.updatePayroll(route.params.id, payload)
            : await HrApi.createPayroll(payload);

        router.push({ name: 'hr.payroll.run', params: { id: saved.id } });
    } catch (e) {
        error.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not save the payroll run.';
    } finally {
        saving.value = false;
    }
}

const positionLabel = (p) => (p ? p.charAt(0).toUpperCase() + p.slice(1).replace(/_/g, ' ') : '—');
// Staff picker for the run (shared DataTable). A bonus run shows the bonus
// component; a salary run shows base pay and advance recovery.
const staffColumns = computed(() => [
    { key: 'select', label: '', width: 'w-10' },
    { key: 'name', label: 'Employee' },
    { key: 'salary', label: 'Salary' },
    ...(isBonus.value
        ? [{ key: 'standing_bonus', label: 'Bonus component', numeric: true }]
        : [
            { key: 'base_amount', label: 'Base pay', numeric: true },
            { key: 'outstanding_advance', label: 'Advance owed', numeric: true },
            { key: 'recover', label: 'Recover it', align: 'center' },
        ]),
]);

</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex min-w-0 items-start gap-3">
                <button class="btn-outline !h-9 !w-9 shrink-0 !px-0" aria-label="Back to payroll" @click="router.push({ name: 'hr.payroll' })">
                    <ArrowLeft class="size-4" />
                </button>
                <div class="min-w-0">
                    <h1 class="text-2xl font-semibold tracking-tight">
                        {{ editing ? `Edit ${run?.number || 'run'}` : isBonus ? 'New bonus run' : 'New payroll run' }}
                    </h1>
                    <p class="text-sm text-muted-foreground">
                        {{ isBonus ? 'One amount per person — no attendance, no deductions' : 'Pick the period, then tick who is in it' }}
                        <Loader2 v-if="loading" class="ml-1 inline size-3.5 animate-spin" />
                    </p>
                </div>
            </div>
            <button class="btn-primary !h-9" :disabled="saving || !canSave" @click="save">
                <Loader2 v-if="saving" class="size-4 animate-spin" />
                <Save v-else-if="editing" class="size-4" />
                <Wallet v-else class="size-4" />
                {{ editing ? 'Save & recalculate' : 'Create & calculate' }}
            </button>
        </div>

        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <div class="grid gap-4 lg:grid-cols-3">
            <div class="space-y-4 lg:col-span-2">
                <section class="card !p-0">
                    <header class="border-b px-4 py-3">
                        <h2 class="flex items-center gap-2 text-base font-semibold">
                            <CalendarRange class="size-4 text-muted-foreground" /> The run
                        </h2>
                        <p class="text-xs text-muted-foreground">
                            A regular run works the salary out from attendance, commission and components. A bonus run pays a flat amount.
                        </p>
                    </header>
                    <div class="grid gap-4 p-4 sm:grid-cols-2">
                        <div>
                            <label class="label">Kind of run *</label>
                            <SearchableSelect v-model="form.run_type" :options="runTypeOptions" :clearable="false" />
                            <p class="field-hint">Changing the kind rebuilds the run: a bonus pays only the amounts below.</p>
                        </div>
                        <div><label class="label">Notes</label><input v-model="form.notes" class="input" placeholder="Optional" /></div>
                        <div><label class="label">Period start *</label><DatePicker v-model="form.period_start" :clearable="false" /></div>
                        <div><label class="label">Period end *</label><DatePicker v-model="form.period_end" :clearable="false" /></div>
                    </div>
                </section>

                <section class="card !p-0">
                    <header class="flex flex-col gap-3 border-b px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                        <div class="min-w-0">
                            <h2 class="flex items-center gap-2 text-base font-semibold">
                                <Users class="size-4 text-muted-foreground" /> Who is in this run
                            </h2>
                            <p class="text-xs text-muted-foreground">
                                Anyone can be in a run. No salary structure simply means no base pay.
                            </p>
                        </div>
                        <div class="relative w-full sm:w-56">
                            <Search class="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                            <input v-model="search" class="input !pl-8" placeholder="Search staff…" />
                        </div>
                    </header>

                    <DataTable
                        :columns="staffColumns"
                        :rows="visible"
                        :loading="loading"
                        :page-size="0"
                        max-height="max-h-[30rem]"
                        table-class="min-w-[720px]"
                        :on-row-click="toggle"
                        item-label="staff"
                        empty="No staff match that search."
                    >
                        <template #head-select>
                            <input type="checkbox" class="size-4 accent-primary" :checked="allSelected" aria-label="Select all" @change="toggleAll" />
                        </template>
                        <template #cell-select="{ row: r }">
                            <input
                                type="checkbox"
                                class="size-4 accent-primary"
                                :checked="selected.has(r.id)"
                                :aria-label="`Include ${r.name}`"
                                @click.stop
                                @change="toggle(r)"
                            />
                        </template>
                        <template #cell-name="{ row: r }">
                            <p class="font-medium text-foreground">{{ r.name }}</p>
                            <p class="text-xs text-muted-foreground">
                                {{ positionLabel(r.position) }}
                                <span v-if="r.already_paid && !isBonus" class="text-destructive">· already paid for this period</span>
                                <span v-else-if="!r.has_salary" class="text-amber-700">· no salary structure — no base pay</span>
                            </p>
                        </template>
                        <template #cell-salary="{ row: r }">
                            <span class="text-muted-foreground">
                                {{ SALARY_TYPES[r.salary_type] || '—' }}
                                <span v-if="r.pay_type" class="text-xs">· {{ PAY_TYPES[r.pay_type] }}</span>
                            </span>
                        </template>
                        <template #cell-standing_bonus="{ row: r }">
                            <span v-if="r.standing_bonus" class="font-medium">{{ format(r.standing_bonus) }}</span>
                            <span v-else class="text-xs text-destructive">No Bonus component</span>
                        </template>
                        <template #cell-base_amount="{ row: r }">{{ format(r.base_amount) }}</template>
                        <template #cell-outstanding_advance="{ row: r }">
                            <span :class="r.outstanding_advance ? 'text-amber-700' : 'text-muted-foreground'">
                                {{ r.outstanding_advance ? format(r.outstanding_advance) : '—' }}
                            </span>
                        </template>
                        <template #cell-recover="{ row: r }">
                            <span @click.stop>
                                <ToggleSwitch
                                    v-if="r.outstanding_advance > 0"
                                    :model-value="!skipAdvance.has(r.id)"
                                    :label="`Recover ${r.name}'s advance`"
                                    :disabled="!selected.has(r.id)"
                                    @update:model-value="(v) => toggleAdvance(r, v)"
                                />
                                <span v-else class="text-xs text-muted-foreground">—</span>
                            </span>
                        </template>
                    </DataTable>
                </section>
            </div>

            <!-- What this run comes to -->
            <section class="card space-y-4 !p-4 lg:self-start">
                <h2 class="flex items-center gap-2 text-base font-semibold">
                    <component :is="isBonus ? Gift : Users" class="size-4 text-muted-foreground" />
                    Summary
                </h2>

                <dl class="space-y-2 text-sm">
                    <div class="flex items-center justify-between">
                        <dt class="text-muted-foreground">Selected</dt>
                        <dd class="font-medium tabular-nums">{{ selected.size }} of {{ meta.totals?.employees || 0 }}</dd>
                    </div>
                    <div v-if="isBonus" class="flex items-center justify-between border-t pt-2">
                        <dt class="text-muted-foreground">Bonus total</dt>
                        <dd class="font-semibold tabular-nums">{{ format(bonusTotal) }}</dd>
                    </div>
                    <template v-else>
                        <div class="flex items-center justify-between">
                            <dt class="text-muted-foreground">Base pay</dt>
                            <dd class="font-medium tabular-nums">{{ format(baseTotal) }}</dd>
                        </div>
                        <div class="flex items-center justify-between border-t pt-2">
                            <dt class="text-muted-foreground">Advances to recover</dt>
                            <dd class="font-semibold tabular-nums text-amber-700">{{ format(advanceTotal) }}</dd>
                        </div>
                    </template>
                </dl>

                <div v-if="isBonus && missingBonus.length" class="rounded-lg border border-destructive/30 bg-destructive/5 p-3">
                    <p class="text-xs text-destructive">
                        {{ missingBonus.map((r) => r.name).join(', ') }} {{ missingBonus.length === 1 ? 'has' : 'have' }} no Bonus
                        component, so the run cannot be created. Untick them, or assign it first.
                    </p>
                    <router-link :to="{ name: 'hr.salary-components' }" class="mt-1 inline-block text-xs font-medium text-primary hover:underline">
                        Open Salary components
                    </router-link>
                </div>

                <div v-if="!isBonus && chosenWithAdvances.length" class="rounded-lg border border-amber-200 bg-amber-50 p-3">
                    <p class="mb-2 flex items-center gap-1.5 text-xs font-medium text-amber-800">
                        <CreditCard class="size-3.5" /> Advance deductions
                    </p>
                    <div class="space-y-1">
                        <div v-for="r in chosenWithAdvances" :key="r.id" class="flex items-center justify-between gap-2 text-xs">
                            <span class="truncate text-amber-900">{{ r.name }}</span>
                            <span :class="skipAdvance.has(r.id) ? 'text-muted-foreground line-through' : 'font-medium text-amber-800'">
                                {{ format(r.outstanding_advance) }}
                            </span>
                        </div>
                    </div>
                </div>

                <div v-if="!isBonus && alreadyPaid.length" class="rounded-lg border border-destructive/30 bg-destructive/5 p-3">
                    <p class="mb-1 flex items-center gap-1.5 text-xs font-medium text-destructive">
                        <AlertTriangle class="size-3.5" /> Already paid for this period
                    </p>
                    <p class="text-xs text-destructive/90">
                        {{ alreadyPaid.map((r) => r.name).join(', ') }} — an approved run already covers them.
                    </p>
                </div>

                <p class="text-xs text-muted-foreground">
                    <template v-if="isBonus">
                        A bonus run pays each person's <strong>Bonus component</strong> — assign it under Salary components and the
                        amount follows. No attendance, no commission, no deductions, and no advance recovery.
                    </template>
                    <template v-else>
                        These are contract figures. What actually gets paid comes from attendance, commission and deductions once the
                        run is calculated.
                    </template>
                </p>
            </section>
        </div>
    </div>
</template>
