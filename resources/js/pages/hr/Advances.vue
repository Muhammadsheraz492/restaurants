<script setup>
import { localToday } from '@/lib/dates';
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { HrApi, ADVANCE_KINDS, ADVANCE_STATUSES } from '@/lib/admin';
import { askConfirm } from '@/lib/confirm';
import { useMoney } from '@/composables/useMoney';
import { useAuthStore } from '@/stores/auth';
import DataTable from '@/components/DataTable.vue';
import { useServerList } from '@/composables/useServerList';
import DatePicker from '@/components/DatePicker.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import NumberInput from '@/components/NumberInput.vue';
import RowActions from '@/components/RowActions.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import {
    ArrowLeft, Ban, CreditCard, HandCoins, History, Loader2, Plus, Trash2, Undo2, Users, Wallet, X,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Advances and loans.
 *
 * An advance comes out of the next payslip in one go; a loan is spread over
 * instalments. Payroll does the recovering — here you issue one, take a
 * repayment made in cash, or write one off.
 */

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const { format, toPaisa, toRupees } = useMoney();

const canManage = computed(() => auth.can('hr.advances.manage'));

const meta = ref({ totals: {} });
const employees = ref([]);
// Paged on the server; the totals row still covers every matching advance.
const list = useServerList((params) => {
    const f = filters.value;
    return HrApi.advances({
        q: f.q || undefined,
        employee_id: f.employee_id || undefined,
        kind: f.kind || undefined,
        status: f.status || undefined,
        ...params,
    });
});
const loading = computed(() => list.loading);
const busy = ref(false);
const error = autoHideRef('');
// Failures inside a dialog are shown in that dialog, not on the page behind it.
const dialogError = autoHideRef('');
const notice = autoHideRef('');

const filters = ref({
    q: '',
    employee_id: route.query.employee_id || '',
    kind: '',
    status: '',
});

onMounted(async () => {
    load();
    try {
        employees.value = await HrApi.employees({ active_only: 1 });
    } catch {
        employees.value = [];
    }
});

async function load() {
    error.value = '';
    try {
        const res = await list.reload();
        meta.value = res?.meta ?? meta.value;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the advances.';
    }
}

const filterFields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Staff name…' },
    {
        key: 'employee_id',
        type: 'select',
        label: 'Employee',
        any: 'All employees',
        options: employees.value.map((e) => ({ value: e.id, label: e.name })),
    },
    {
        key: 'kind',
        type: 'select',
        label: 'Kind',
        any: 'Advances and loans',
        options: Object.entries(ADVANCE_KINDS).map(([value, label]) => ({ value, label })),
    },
    {
        key: 'status',
        type: 'select',
        label: 'Status',
        any: 'Any status',
        options: [
            { value: 'outstanding', label: 'Outstanding' },
            { value: 'recovered', label: 'Recovered' },
            { value: 'written_off', label: 'Written off' },
        ],
    },
]);

const totals = computed(() => meta.value.totals || {});

const columns = [
    { key: 'reference', label: 'Reference', sortKey: 'reference' },
    { key: 'employee', label: 'Employee', sortKey: 'employee' },
    { key: 'branch', label: 'Branch', sortKey: 'branch' },
    { key: 'kind', label: 'Kind', sortKey: 'kind' },
    { key: 'amount', label: 'Amount', align: 'right', sortKey: 'amount' },
    { key: 'recovered_amount', label: 'Recovered', align: 'right', sortKey: 'recovered_amount' },
    { key: 'outstanding', label: 'Outstanding', align: 'right', sortKey: 'outstanding' },
    { key: 'recovery', label: 'Recovery' },
    { key: 'status', label: 'Status', sortKey: 'status' },
];

const statusOf = (r) => ADVANCE_STATUSES[r.status] || ADVANCE_STATUSES.outstanding;

const dateLabel = (d) =>
    d ? new Date(`${d}T00:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '—';

/* ---- Issue -------------------------------------------------------------- */
const form = ref({ open: false, data: {} });

function openForm() {
    dialogError.value = '';
    error.value = '';
    form.value = {
        open: true,
        data: {
            employee_id: filters.value.employee_id || '',
            kind: 'advance',
            recovery_type: 'full',
            amount: '',
            installments_total: 3,
            advanced_on: localToday(),
            starts_on: '',
            reason: '',
            payment_method: 'cash',
        },
    };
}

const byInstalments = computed(() => form.value.data.recovery_type === 'installment');
const instalmentSize = computed(() => {
    const amount = Number(form.value.data.amount || 0);
    const count = Math.max(1, Number(form.value.data.installments_total || 1));

    return amount ? Math.ceil((amount * 100) / count) : 0;
});

async function save() {
    busy.value = true;
    dialogError.value = '';
    try {
        const d = form.value.data;
        await HrApi.createAdvance({
            employee_id: d.employee_id,
            kind: d.kind,
            recovery_type: d.recovery_type,
            amount: toPaisa(d.amount),
            installments_total: byInstalments.value ? Number(d.installments_total) : 1,
            advanced_on: d.advanced_on,
            starts_on: d.starts_on || null,
            reason: d.reason || null,
            payment_method: d.payment_method || 'cash',
        });
        form.value.open = false;
        notice.value = 'Recorded. Payroll will recover it from the next run.';
        await load();
    } catch (e) {
        dialogError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not record that.';
    } finally {
        busy.value = false;
    }
}

/* ---- One row ------------------------------------------------------------ */
const detail = ref({ open: false, row: null, loading: false });
const repayAmount = ref('');

async function openDetail(row) {
    dialogError.value = '';
    detail.value = { open: true, row: null, loading: true };
    repayAmount.value = '';
    try {
        detail.value.row = await HrApi.advance(row.id);
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not open that one.';
        detail.value.open = false;
    } finally {
        detail.value.loading = false;
    }
}

async function repay() {
    busy.value = true;
    dialogError.value = '';
    try {
        const res = await HrApi.repayAdvance(detail.value.row.id, { amount: toPaisa(repayAmount.value) });
        detail.value.row = res.data;
        repayAmount.value = '';
        notice.value = res.message;
        await load();
    } catch (e) {
        dialogError.value = e.response?.data?.message || 'Could not record that repayment.';
    } finally {
        busy.value = false;
    }
}

async function writeOff(row) {
    busy.value = true;
    error.value = '';
    dialogError.value = '';
    try {
        const res = await HrApi.writeOffAdvance(row.id, {});
        notice.value = res.message;
        if (detail.value.open) detail.value.row = res.data;
        await load();
    } catch (e) {
        (detail.value.open ? dialogError : error).value = e.response?.data?.message || 'Could not write that off.';
    } finally {
        busy.value = false;
    }
}

async function remove(row) {
    const confirmed = await askConfirm({
        title: 'Delete ' + row.reference + '?',
        message: 'This removes the advance and reverses its original payment journal entry. It cannot be recovered from this screen.',
        confirmLabel: 'Delete & reverse',
        tone: 'danger',
    });

    if (!confirmed) return;

    busy.value = true;
    error.value = '';
    try {
        const res = await HrApi.deleteAdvance(row.id);
        notice.value = res.data?.message || 'Deleted and journal reversed.';
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not delete that one.';
    } finally {
        busy.value = false;
    }
}
// Recovery history in the advance detail (shared DataTable).
const historyColumns = [
    { key: 'date', label: 'Date' },
    { key: 'source', label: 'How' },
    { key: 'amount', label: 'Taken', numeric: true },
    { key: 'balance_after', label: 'Left after', numeric: true },
];

</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex min-w-0 items-start gap-3">
                <button class="btn-outline !h-9 !w-9 shrink-0 !px-0" aria-label="Back to payroll" @click="router.push({ name: 'hr.payroll' })">
                    <ArrowLeft class="size-4" />
                </button>
                <div class="min-w-0">
                    <h1 class="text-2xl font-semibold tracking-tight">Advances &amp; loans</h1>
                    <p class="text-sm text-muted-foreground">
                        Money paid out early, recovered from later payslips
                        <Loader2 v-if="loading" class="ml-1 inline size-3.5 animate-spin" />
                    </p>
                </div>
            </div>
            <button v-if="canManage" class="btn-primary !h-9" @click="openForm"><Plus class="size-4" /> New advance</button>
        </div>

        <KpiGrid :cols="4">
            <KpiCard label="Outstanding" :value="totals.outstanding || 0" money tone="warning" :icon="CreditCard" :sub="`${totals.people || 0} staff`" :loading="loading && !list.rows.length" />
            <KpiCard label="Issued" :value="totals.issued || 0" money tone="brand" :icon="HandCoins" :loading="loading && !list.rows.length" />
            <KpiCard label="Recovered" :value="totals.recovered || 0" money tone="success" :icon="Wallet" :loading="loading && !list.rows.length" />
            <KpiCard label="Entries" :value="totals.entries || 0" tone="info" :icon="Users" :loading="loading && !list.rows.length" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="filterFields" @change="load" />

        <p v-if="notice" class="rounded-lg border border-primary/30 bg-primary/5 px-4 py-2.5 text-sm text-primary">{{ notice }}</p>
        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="columns"
            :rows="list.rows"
            :loading="loading"
            :server="list.state"
            @change="list.change"
            :actions="canManage"
            item-label="advances"
            empty="Nothing has been advanced yet."
            :on-row-click="openDetail"
        >
            <template #cell-reference="{ row: r }">
                <div class="min-w-0">
                    <p class="truncate font-medium text-foreground hover:underline">{{ r.reference }}</p>
                    <p class="truncate text-xs text-muted-foreground">
                        {{ dateLabel(r.advanced_on) }}
                        <span v-if="r.from_payroll">· carried from payroll</span>
                    </p>
                </div>
            </template>
            <template #cell-employee="{ row: r }"><span class="font-medium text-foreground">{{ r.employee }}</span></template>
            <template #cell-branch="{ row: r }"><span class="text-muted-foreground">{{ r.branch || 'Shared' }}</span></template>
            <template #cell-kind="{ row: r }"><span class="badge-outline">{{ r.kind_label }}</span></template>
            <template #cell-amount="{ row: r }"><span class="tabular-nums">{{ format(r.amount) }}</span></template>
            <template #cell-recovered_amount="{ row: r }">
                <span class="tabular-nums text-emerald-700">{{ format(r.recovered_amount) }}</span>
            </template>
            <template #cell-outstanding="{ row: r }">
                <span class="font-semibold tabular-nums" :class="r.outstanding ? '' : 'text-muted-foreground'">{{ format(r.outstanding) }}</span>
            </template>
            <template #cell-recovery="{ row: r }">
                <span class="text-sm text-muted-foreground">
                    <template v-if="r.recovery_type === 'installment'">
                        {{ format(r.installment_amount) }} × {{ r.installments_left }} left
                    </template>
                    <template v-else>All at once</template>
                    <span v-if="!r.has_started" class="text-amber-700">· from {{ dateLabel(r.starts_on) }}</span>
                </span>
            </template>
            <template #cell-status="{ row: r }"><span :class="statusOf(r).chip">{{ statusOf(r).label }}</span></template>
            <template #actions="{ row: r }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openDetail(r)"><History class="size-4" /> Open</button>
                        <button v-if="r.outstanding > 0" class="menu-item" @click="close(); writeOff(r)">
                            <Ban class="size-4" /> Write off
                        </button>
                        <button v-if="r.status === 'outstanding' && !r.recovered_amount" class="menu-item text-destructive" @click="close(); remove(r)">
                            <Trash2 class="size-4" /> Delete
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>

        <!-- Issue -->
        <teleport to="body">
            <div v-if="form.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="form.open = false"></div>
                <div class="card relative z-10 w-full max-w-md sm:max-h-[calc(100svh-2rem)] sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">New advance or loan</h2>
                    <p class="mt-1 text-sm text-muted-foreground">Payroll recovers it automatically from the next run onwards.</p>

                    <div class="mt-4 space-y-3">
                        <div>
                            <label class="label">Employee *</label>
                            <SearchableSelect
                                v-model="form.data.employee_id"
                                :options="employees.map((e) => ({ value: e.id, label: e.name }))"
                                placeholder="Pick an employee"
                                :clearable="false"
                            />
                        </div>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div>
                                <label class="label">Kind *</label>
                                <SearchableSelect
                                    v-model="form.data.kind"
                                    :options="Object.entries(ADVANCE_KINDS).map(([value, label]) => ({ value, label }))"
                                    :clearable="false"
                                />
                            </div>
                            <div>
                                <label class="label">Amount (Rs) *</label>
                                <NumberInput v-model="form.data.amount" min="0" step="1" />
                            </div>
                            <div>
                                <label class="label">Paid from *</label>
                                <SearchableSelect
                                    v-model="form.data.payment_method"
                                    :options="[{ value: 'cash', label: 'Cash in hand' }, { value: 'bank', label: 'Bank transfer' }, { value: 'cheque', label: 'Cheque' }]"
                                    :clearable="false"
                                />
                            </div>
                        </div>
                        <div>
                            <label class="label">Take it back *</label>
                            <SearchableSelect
                                v-model="form.data.recovery_type"
                                :options="[
                                    { value: 'full', label: 'All at once, next payslip' },
                                    { value: 'installment', label: 'By instalments' },
                                ]"
                                :clearable="false"
                            />
                        </div>
                        <div v-if="byInstalments">
                            <label class="label">Number of instalments *</label>
                            <NumberInput v-model="form.data.installments_total" min="1" max="60" step="1" />
                            <p class="field-hint">About {{ format(instalmentSize) }} per payslip.</p>
                        </div>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div><label class="label">Given on *</label><DatePicker v-model="form.data.advanced_on" /></div>
                            <div>
                                <label class="label">Start recovering</label>
                                <DatePicker v-model="form.data.starts_on" />
                                <p class="field-hint">Leave empty to start with the next run.</p>
                            </div>
                        </div>
                        <div><label class="label">Reason</label><input v-model="form.data.reason" class="input" placeholder="Optional" /></div>
                    </div>


                    <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="form.open = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !form.data.employee_id || !form.data.amount" @click="save">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> Record
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- One row: what has been taken, and taking more -->
        <teleport to="body">
            <div v-if="detail.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="detail.open = false"></div>
                <div class="card relative z-10 flex max-h-[calc(100svh-2rem)] w-full max-w-lg flex-col sm:max-h-[85vh]">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h2 class="truncate text-lg font-semibold text-foreground">
                                {{ detail.row?.reference }} · {{ detail.row?.employee }}
                            </h2>
                            <p class="mt-0.5 text-sm text-muted-foreground">
                                {{ detail.row?.kind_label }} · {{ detail.row?.recovery_label }} · given {{ dateLabel(detail.row?.advanced_on) }}
                            </p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="detail.open = false"><X class="size-4" /></button>
                    </div>

                    <p v-if="detail.loading" class="mt-6 text-muted-foreground">Loading…</p>

                    <div v-else-if="detail.row" class="mt-4 min-h-0 flex-1 space-y-4 overflow-auto">
                        <div class="grid grid-cols-3 gap-3">
                            <div class="rounded-lg border border-border bg-muted/30 p-3">
                                <p class="text-xs text-muted-foreground">Amount</p>
                                <p class="mt-0.5 font-semibold tabular-nums">{{ format(detail.row.amount) }}</p>
                            </div>
                            <div class="rounded-lg border border-border bg-muted/30 p-3">
                                <p class="text-xs text-muted-foreground">Recovered</p>
                                <p class="mt-0.5 font-semibold tabular-nums text-emerald-700">{{ format(detail.row.recovered_amount) }}</p>
                            </div>
                            <div class="rounded-lg border border-border bg-muted/30 p-3">
                                <p class="text-xs text-muted-foreground">Outstanding</p>
                                <p class="mt-0.5 font-semibold tabular-nums">{{ format(detail.row.outstanding) }}</p>
                            </div>
                        </div>

                        <p v-if="detail.row.outstanding > 0" class="text-sm text-muted-foreground">
                            The next payslip takes <span class="font-medium text-foreground">{{ format(detail.row.next_deduction) }}</span>.
                        </p>

                        <div v-if="canManage && detail.row.outstanding > 0" class="flex flex-wrap items-end gap-2 rounded-lg border p-3">
                            <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>
                            <div class="min-w-32 flex-1">
                                <label class="label">Repayment in cash (Rs)</label>
                                <NumberInput v-model="repayAmount" min="0" step="1" />
                            </div>
                            <button class="btn-outline !h-9" :disabled="busy || !repayAmount" @click="repay">
                                <Undo2 class="size-4" /> Record
                            </button>
                            <button class="btn-ghost !h-9 text-destructive" :disabled="busy" @click="writeOff(detail.row)">
                                <Ban class="size-4" /> Write off
                            </button>
                        </div>

                        <div>
                            <p class="mb-2 flex items-center gap-1.5 text-sm font-medium text-foreground">
                                <History class="size-4 text-muted-foreground" /> Recovery history
                            </p>
                            <p v-if="!detail.row.history?.length" class="rounded-lg border border-dashed px-3 py-4 text-center text-sm text-muted-foreground">
                                Nothing recovered yet.
                            </p>
                            <DataTable v-else :columns="historyColumns" :rows="detail.row.history" :row-key="(h) => `${h.date}-${h.amount}-${h.balance_after}`" :page-size="0" max-height="" item-label="recoveries">
                                <template #cell-date="{ row: h }"><span class="text-muted-foreground">{{ dateLabel(h.date) }}</span></template>
                                <template #cell-source="{ row: h }">{{ h.source === 'payroll' ? 'Payroll' : 'Paid back' }}</template>
                                <template #cell-amount="{ row: h }"><span class="font-medium">{{ format(h.amount) }}</span></template>
                                <template #cell-balance_after="{ row: h }"><span class="text-muted-foreground">{{ format(h.balance_after) }}</span></template>
                            </DataTable>
                        </div>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
