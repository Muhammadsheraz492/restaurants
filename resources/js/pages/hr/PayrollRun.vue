<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { HrApi, PAY_TYPES, PAYROLL_STATUSES, SALARY_TYPES } from '@/lib/admin';
import { useMoney } from '@/composables/useMoney';
import { askConfirm } from '@/lib/confirm';
import DataTable from '@/components/DataTable.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import {
    ArrowLeft, Ban, CheckCircle2, Coins, FileText, Loader2, Pencil, RefreshCw, Timer, Users, Wallet, X,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * One payroll run: the lines it produced, what can still be done to it, and a
 * payslip for anybody on it.
 */

const route = useRoute();
const router = useRouter();
const { format } = useMoney();

const run = ref(null);
const loading = ref(true);
const busy = ref(false);
const error = autoHideRef('');
const notice = autoHideRef('');

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        run.value = await HrApi.payrollRun(route.params.id);
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load that payroll run.';
    } finally {
        loading.value = false;
    }
}

async function act(fn, message) {
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        run.value = await fn(route.params.id);
        notice.value = message;
    } catch (e) {
        error.value = Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || 'That action could not be completed.';
    } finally {
        busy.value = false;
    }
}

const recalculate = () => act(HrApi.recalculatePayroll, 'Rebuilt from the latest attendance, salaries and commission.');
async function approve() {
    const ok = await askConfirm({
        title: `Approve ${run.value?.number || 'this run'}?`,
        message: run.value?.posts_on_approval
            ? 'The run is locked: advances are recovered, commission is marked paid and the salary cost is written to the journal. It cannot be edited or recalculated afterwards.'
            : 'The run is locked: advances are recovered and commission is marked paid. The journal entry is written when you mark it paid. It cannot be edited or recalculated afterwards.',
        confirmLabel: 'Approve',
    });
    if (ok) {
        act(HrApi.approvePayroll, run.value?.posts_on_approval
            ? 'Approved — advances recovered, commission marked paid and the salary cost written to the journal.'
            : 'Approved — advances recovered and commission marked paid. The journal entry is written when it is marked paid.');
    }
}
const payMethod = ref('cash');
const PAY_FROM = { cash: 'Cash in hand', bank: 'Bank transfer', cheque: 'Cheque' };

async function markPaid() {
    const ok = await askConfirm({
        title: `Mark ${run.value?.number || 'this run'} as paid?`,
        message: `${format(run.value?.net_total || 0)} paid from ${PAY_FROM[payMethod.value]}.`,
        confirmLabel: 'Mark paid',
    });
    if (ok) act((id) => HrApi.markPayrollPaid(id, { payment_method: payMethod.value }), 'Marked as paid.');
}
const cancel = () => act(HrApi.cancelPayroll, 'Draft cancelled.');

const status = computed(() => PAYROLL_STATUSES[run.value?.status] || PAYROLL_STATUSES.draft);

const dateLabel = (d) =>
    d ? new Date(`${d}T00:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '—';

const columns = [
    { key: 'employee', label: 'Employee', sortable: true },
    { key: 'days_worked', label: 'Days', align: 'right', sortable: true },
    { key: 'hours_worked', label: 'Hours', align: 'right', sortable: true },
    { key: 'base_pay', label: 'Base', align: 'right', sortable: true },
    { key: 'overtime_pay', label: 'Overtime', align: 'right', sortable: true },
    { key: 'commission_pay', label: 'Commission', align: 'right', sortable: true },
    { key: 'gross_pay', label: 'Gross', align: 'right', sortable: true },
    { key: 'deductions', label: 'Deductions', align: 'right', sortable: true },
    { key: 'advance_recovered', label: 'Advance', align: 'right', sortable: true },
    { key: 'net_pay', label: 'Net', align: 'right', sortable: true },
];

/* ---- Payslip ------------------------------------------------------------ */
const slip = ref({ open: false, loading: false, data: null });

async function openSlip(line) {
    slip.value = { open: true, loading: true, data: null };
    try {
        slip.value.data = await HrApi.payslip(route.params.id, line.id);
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load that payslip.';
        slip.value.open = false;
    } finally {
        slip.value.loading = false;
    }
}

const slipLine = computed(() => slip.value.data?.line || {});
const slipComponents = computed(() => slip.value.data?.components || []);
const earningComponents = computed(() => slipComponents.value.filter((c) => c.type === 'earning'));
const deductionComponents = computed(() => slipComponents.value.filter((c) => c.type === 'deduction'));
// Commission lines on a payslip (shared DataTable).
const commissionColumns = [
    { key: 'period_date', label: 'Date' },
    { key: 'basis_label', label: 'Earned on' },
    { key: 'basis_amount', label: 'Value', numeric: true },
    { key: 'amount', label: 'Amount', numeric: true },
];

</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div class="flex min-w-0 items-start gap-3">
                <button class="btn-outline !h-9 !w-9 shrink-0 !px-0" aria-label="Back to payroll" @click="router.push({ name: 'hr.payroll' })">
                    <ArrowLeft class="size-4" />
                </button>
                <div class="min-w-0">
                    <h1 class="flex flex-wrap items-center gap-2 text-2xl font-semibold tracking-tight">
                        {{ run?.number || 'Payroll run' }}
                        <span v-if="run" :class="status.chip">{{ status.label }}</span>
                    </h1>
                    <p class="text-sm text-muted-foreground">
                        {{ dateLabel(run?.period_start) }} – {{ dateLabel(run?.period_end) }}
                        <template v-if="run?.posted_at"> · approved {{ run.posted_at }}</template>
                        <template v-if="run?.branch"> · {{ run.branch }}</template>
                        <Loader2 v-if="loading" class="ml-1 inline size-3.5 animate-spin" />
                    </p>
                </div>
            </div>

            <div v-if="run" class="flex flex-wrap items-center gap-2">
                <button v-if="run.is_draft" class="btn-outline !h-9" @click="router.push({ name: 'hr.payroll.edit', params: { id: run.id } })">
                    <Pencil class="size-4" /> Edit
                </button>
                <button v-if="run.is_draft" class="btn-outline !h-9" :disabled="busy" @click="recalculate">
                    <RefreshCw class="size-4" /> Recalculate
                </button>
                <button v-if="run.is_draft" class="btn-outline !h-9 text-destructive" :disabled="busy" @click="cancel">
                    <Ban class="size-4" /> Cancel
                </button>
                <button v-if="run.is_draft" class="btn-primary !h-9" :disabled="busy || !run.lines.length" @click="approve">
                    <CheckCircle2 class="size-4" /> Approve
                </button>
                <SearchableSelect
                    v-if="run.is_approved"
                    v-model="payMethod"
                    class="w-44"
                    :options="Object.entries(PAY_FROM).map(([value, label]) => ({ value, label }))"
                    :clearable="false"
                    :disabled="busy"
                />
                <button v-if="run.is_approved" class="btn-primary !h-9" :disabled="busy" @click="markPaid">
                    <Wallet class="size-4" /> Mark paid
                </button>
            </div>
        </div>

        <p v-if="notice" class="rounded-lg border border-primary/30 bg-primary/5 px-4 py-2.5 text-sm text-primary">{{ notice }}</p>
        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <template v-if="run">
            <KpiGrid :cols="5">
                <KpiCard label="Staff" :value="run.employees" tone="info" :icon="Users" />
                <KpiCard label="Gross" :value="run.gross_total" money tone="brand" :icon="FileText" />
                <KpiCard label="Overtime" :value="run.overtime_total" money tone="primary" :icon="Timer" />
                <KpiCard label="Commission" :value="run.commission_total" money tone="warning" :icon="Coins" />
                <KpiCard label="Net payable" :value="run.net_total" money tone="success" :icon="Wallet" emphasise
                    :sub="`${format(run.deduction_total)} withheld`" />
            </KpiGrid>

            <p
                v-if="run.skipped?.length"
                class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800"
            >
                <span class="font-medium">{{ run.skipped.length }} selected but not paid:</span>
                {{ run.skipped.map((s) => `${s.name} (${s.reason.toLowerCase()})`).join(', ') }}
            </p>

            <DataTable
                :columns="columns"
                :rows="run.lines"
                :loading="loading"
                item-label="payslips"
                empty="No lines — nobody active has a salary structure on file."
                :on-row-click="openSlip"
            >
                <template #cell-employee="{ row: l }">
                    <div class="min-w-0">
                        <p class="truncate font-medium text-foreground hover:underline">{{ l.employee }}</p>
                        <p class="truncate text-xs text-muted-foreground">
                            {{ SALARY_TYPES[l.salary_type] || 'Fixed salary' }} · {{ PAY_TYPES[l.pay_type] }}
                        </p>
                    </div>
                </template>
                <template #cell-days_worked="{ row: l }">
                    <span class="tabular-nums">{{ l.days_worked }}</span>
                    <span v-if="l.days_absent" class="ml-1 text-xs text-destructive">−{{ l.days_absent }}</span>
                </template>
                <template #cell-hours_worked="{ row: l }">
                    <span class="tabular-nums">{{ l.hours_worked }}</span>
                    <span v-if="l.overtime_hours" class="ml-1 text-xs text-sky-700">+{{ l.overtime_hours }}</span>
                </template>
                <template #cell-base_pay="{ row: l }"><span class="tabular-nums">{{ format(l.base_pay) }}</span></template>
                <template #cell-overtime_pay="{ row: l }">
                    <span class="tabular-nums" :class="l.overtime_pay ? '' : 'text-muted-foreground'">{{ format(l.overtime_pay) }}</span>
                </template>
                <template #cell-commission_pay="{ row: l }">
                    <span class="tabular-nums" :class="l.commission_pay ? 'text-amber-700' : 'text-muted-foreground'">{{ format(l.commission_pay) }}</span>
                </template>
                <template #cell-gross_pay="{ row: l }"><span class="font-medium tabular-nums">{{ format(l.gross_pay) }}</span></template>
                <template #cell-deductions="{ row: l }">
                    <span class="tabular-nums" :class="l.deductions ? 'text-destructive' : 'text-muted-foreground'">{{ format(l.deductions) }}</span>
                </template>
                <template #cell-advance_recovered="{ row: l }">
                    <span class="tabular-nums" :class="l.advance_recovered ? '' : 'text-muted-foreground'">{{ format(l.advance_recovered) }}</span>
                </template>
                <template #cell-net_pay="{ row: l }"><span class="font-semibold tabular-nums">{{ format(l.net_pay) }}</span></template>
            </DataTable>
        </template>

        <!-- Payslip -->
        <teleport to="body">
            <div v-if="slip.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="slip.open = false"></div>
                <div class="card relative z-10 flex max-h-[calc(100svh-2rem)] w-full max-w-2xl flex-col sm:max-h-[85vh]">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h2 class="truncate text-lg font-semibold text-foreground">{{ slipLine.employee || 'Payslip' }}</h2>
                            <p class="mt-0.5 text-sm text-muted-foreground">
                                {{ run?.number }} · {{ dateLabel(run?.period_start) }} – {{ dateLabel(run?.period_end) }}
                            </p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="slip.open = false"><X class="size-4" /></button>
                    </div>

                    <p v-if="slip.loading" class="mt-6 text-muted-foreground">Loading…</p>

                    <div v-else-if="slip.data" class="mt-4 min-h-0 flex-1 space-y-4 overflow-auto">
                        <p v-if="slipLine.notes" class="rounded-lg border border-amber-300/40 bg-amber-500/10 px-3 py-2 text-sm text-amber-800">
                            {{ slipLine.notes }}
                        </p>
                        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                            <div class="rounded-lg border border-border bg-muted/30 p-3">
                                <p class="text-xs text-muted-foreground">Days paid</p>
                                <p class="mt-0.5 font-semibold tabular-nums">{{ slipLine.days_worked }} / {{ slipLine.working_days }}</p>
                            </div>
                            <div class="rounded-lg border border-border bg-muted/30 p-3">
                                <p class="text-xs text-muted-foreground">Absent · leave · off</p>
                                <p class="mt-0.5 font-semibold tabular-nums">{{ slipLine.days_absent }} · {{ slipLine.days_leave }} · {{ slipLine.days_off }}</p>
                            </div>
                            <div class="rounded-lg border border-border bg-muted/30 p-3">
                                <p class="text-xs text-muted-foreground">Day rate</p>
                                <p class="mt-0.5 font-semibold tabular-nums">{{ format(slipLine.base_rate) }}</p>
                            </div>
                            <div class="rounded-lg border border-border bg-muted/30 p-3">
                                <p class="text-xs text-muted-foreground">Hour rate</p>
                                <p class="mt-0.5 font-semibold tabular-nums">{{ format(slipLine.hourly_rate) }}</p>
                            </div>
                        </div>

                        <div class="rounded-lg border border-border">
                            <div class="flex items-center justify-between border-b border-border px-4 py-2.5 text-sm">
                                <span class="text-muted-foreground">Base pay</span>
                                <span class="font-medium tabular-nums">{{ format(slipLine.base_pay) }}</span>
                            </div>
                            <div class="flex items-center justify-between border-b border-border px-4 py-2.5 text-sm">
                                <span class="text-muted-foreground">
                                    Overtime
                                    <template v-if="slipLine.overtime_hours">
                                        · {{ slipLine.overtime_hours }} h × {{ slipLine.overtime_multiplier }}
                                    </template>
                                </span>
                                <span class="font-medium tabular-nums">{{ format(slipLine.overtime_pay) }}</span>
                            </div>
                            <div class="flex items-center justify-between border-b border-border px-4 py-2.5 text-sm">
                                <span class="text-muted-foreground">Commission</span>
                                <span class="font-medium tabular-nums">{{ format(slipLine.commission_pay) }}</span>
                            </div>
                            <!-- Allowances and bonuses, each one named -->
                            <div
                                v-for="c in earningComponents"
                                :key="c.id"
                                class="flex items-center justify-between border-b border-border px-4 py-2.5 text-sm"
                            >
                                <span class="text-muted-foreground">
                                    {{ c.name }}
                                    <span v-if="c.calc_type === 'percentage'" class="text-xs">· {{ c.value }}% of base</span>
                                </span>
                                <span class="font-medium tabular-nums">{{ format(c.amount) }}</span>
                            </div>
                            <div v-if="slipLine.minimum_topup" class="flex items-center justify-between border-b border-border px-4 py-2.5 text-sm">
                                <span class="text-muted-foreground">Topped up to the guaranteed minimum</span>
                                <span class="font-medium tabular-nums">{{ format(slipLine.minimum_topup) }}</span>
                            </div>
                            <div class="flex items-center justify-between border-b border-border bg-muted/30 px-4 py-2.5 text-sm">
                                <span class="font-medium">Gross</span>
                                <span class="font-semibold tabular-nums">{{ format(slipLine.gross_pay) }}</span>
                            </div>
                            <div
                                v-for="c in deductionComponents"
                                :key="c.id"
                                class="flex items-center justify-between border-b border-border px-4 py-2.5 text-sm"
                            >
                                <span class="text-muted-foreground">
                                    {{ c.name }}
                                    <span v-if="c.calc_type === 'percentage'" class="text-xs">· {{ c.value }}% of base</span>
                                </span>
                                <span class="font-medium tabular-nums text-destructive">−{{ format(c.amount) }}</span>
                            </div>
                            <div class="flex items-center justify-between border-b border-border px-4 py-2.5 text-sm">
                                <span class="text-muted-foreground">
                                    {{ deductionComponents.length ? 'Other deductions' : 'Deductions' }}
                                </span>
                                <span class="font-medium tabular-nums text-destructive">
                                    −{{ format(slipLine.deductions - (slipLine.deductions_total || 0)) }}
                                </span>
                            </div>
                            <div class="flex items-center justify-between border-b border-border px-4 py-2.5 text-sm">
                                <span class="text-muted-foreground">Advance recovered</span>
                                <span class="font-medium tabular-nums text-destructive">−{{ format(slipLine.advance_recovered) }}</span>
                            </div>
                            <div class="flex items-center justify-between px-4 py-3">
                                <span class="font-semibold">Net pay</span>
                                <span class="text-lg font-semibold tabular-nums">{{ format(slipLine.net_pay) }}</span>
                            </div>
                        </div>

                        <div v-if="slip.data.commissions.length">
                            <p class="mb-2 text-sm font-medium text-foreground">Commission on this payslip</p>
                            <DataTable :columns="commissionColumns" :rows="slip.data.commissions" :page-size="0" max-height="" item-label="commissions">
                                <template #cell-period_date="{ row: c }"><span class="text-muted-foreground">{{ dateLabel(c.period_date) }}</span></template>
                                <template #cell-basis_label="{ row: c }">
                                    {{ c.basis_label }}
                                    <span v-if="c.reference" class="text-xs text-muted-foreground">· {{ c.reference }}</span>
                                </template>
                                <template #cell-basis_amount="{ row: c }"><span class="text-muted-foreground">{{ c.basis_amount ? format(c.basis_amount) : '—' }}</span></template>
                                <template #cell-amount="{ row: c }"><span class="font-medium">{{ format(c.amount) }}</span></template>
                            </DataTable>
                        </div>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
