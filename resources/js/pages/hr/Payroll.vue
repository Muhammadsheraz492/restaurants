<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { HrApi, PAYROLL_STATUSES } from '@/lib/admin';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import { CalendarRange, Coins, FileText, Loader2, Pencil, Plus, Settings2, Trash2, Wallet } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Payroll runs. A draft is rebuilt as often as needed; approving locks it,
 * recovers advances, marks commission paid and writes the journal.
 */

const router = useRouter();
const { format } = useMoney();

const runs = ref([]);
const totals = ref({});
const loading = ref(true);
const error = autoHideRef('');

const filters = ref({ status: '' });

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await HrApi.payrollRuns({ status: filters.value.status || undefined });
        runs.value = res.data;
        totals.value = res.meta?.totals || {};
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the payroll runs.';
    } finally {
        loading.value = false;
    }
}

const filterFields = [
    {
        key: 'status',
        type: 'select',
        label: 'Status',
        any: 'Any status',
        options: [
            { value: 'draft', label: 'Draft' },
            { value: 'approved', label: 'Approved' },
            { value: 'paid', label: 'Paid' },
            { value: 'cancelled', label: 'Cancelled' },
        ],
    },
];

const columns = [
    { key: 'number', label: 'Run', sortable: true },
    { key: 'branch', label: 'Branch', sortable: true },
    { key: 'period', label: 'Period' },
    { key: 'employees', label: 'Staff', align: 'right', sortable: true },
    { key: 'gross_total', label: 'Gross', align: 'right', sortable: true },
    { key: 'deduction_total', label: 'Deductions', align: 'right', sortable: true },
    { key: 'net_total', label: 'Net', align: 'right', sortable: true },
    { key: 'status', label: 'Status', sortable: true },
];

const statusOf = (r) => PAYROLL_STATUSES[r.status] || PAYROLL_STATUSES.draft;

const dateLabel = (d) =>
    d ? new Date(`${d}T00:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '—';

function openRun(row) {
    router.push({ name: 'hr.payroll.run', params: { id: row.id } });
}

async function remove(row) {
    error.value = '';
    try {
        await HrApi.deletePayroll(row.id);
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not delete that run.';
    }
}
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="min-w-0">
                <h1 class="text-2xl font-semibold tracking-tight">Payroll</h1>
                <p class="text-sm text-muted-foreground">
                    Base pay, overtime and commission per period
                    <Loader2 v-if="loading" class="ml-1 inline size-3.5 animate-spin" />
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <button class="btn-outline !h-9" @click="router.push({ name: 'hr.commissions' })">
                    <Coins class="size-4" /> Commission
                </button>
                <button class="btn-outline !h-9" @click="router.push({ name: 'hr.payroll.settings' })">
                    <Settings2 class="size-4" /> Settings
                </button>
                <button class="btn-primary !h-9" @click="router.push({ name: 'hr.payroll.new' })">
                    <Plus class="size-4" /> New run
                </button>
            </div>
        </div>

        <KpiGrid :cols="4">
            <KpiCard label="Runs" :value="totals.runs || 0" tone="info" :icon="CalendarRange" :sub="`${totals.drafts || 0} in draft`" :loading="loading && !runs.length" />
            <KpiCard label="Net paid out" :value="totals.net_total || 0" money tone="success" :icon="Wallet" :loading="loading && !runs.length" />
            <KpiCard label="Awaiting payment" :value="totals.unpaid_total || 0" money tone="warning" :icon="Coins" :loading="loading && !runs.length" />
            <KpiCard label="Latest period" :value="runs.length ? dateLabel(runs[0].period_end) : '—'" tone="brand" :icon="FileText" :loading="loading && !runs.length" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="filterFields" @change="load" />

        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="columns"
            :rows="runs"
            :loading="loading"
            actions
            item-label="runs"
            empty="No payroll runs yet."
            :on-row-click="openRun"
        >
            <template #cell-number="{ row: r }">
                <div class="min-w-0">
                    <p class="truncate font-medium text-foreground hover:underline">{{ r.number }}</p>
                    <p v-if="r.notes" class="truncate text-xs text-muted-foreground">{{ r.notes }}</p>
                </div>
            </template>
            <template #cell-branch="{ row: r }"><span class="text-muted-foreground">{{ r.branch || 'Shared' }}</span></template>
            <template #cell-period="{ row: r }">
                <span class="text-muted-foreground">{{ dateLabel(r.period_start) }} – {{ dateLabel(r.period_end) }}</span>
            </template>
            <template #cell-employees="{ row: r }"><span class="tabular-nums">{{ r.employees }}</span></template>
            <template #cell-gross_total="{ row: r }"><span class="tabular-nums">{{ format(r.gross_total) }}</span></template>
            <template #cell-deduction_total="{ row: r }"><span class="tabular-nums text-muted-foreground">{{ format(r.deduction_total) }}</span></template>
            <template #cell-net_total="{ row: r }"><span class="font-semibold tabular-nums">{{ format(r.net_total) }}</span></template>
            <template #cell-status="{ row: r }"><span :class="statusOf(r).chip">{{ statusOf(r).label }}</span></template>
            <template #actions="{ row: r }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openRun(r)"><Wallet class="size-4" /> Open run</button>
                        <button
                            v-if="r.status === 'draft'"
                            class="menu-item"
                            @click="close(); router.push({ name: 'hr.payroll.edit', params: { id: r.id } })"
                        >
                            <Pencil class="size-4" /> Edit
                        </button>
                        <button v-if="r.status === 'draft'" class="menu-item text-destructive" @click="close(); remove(r)">
                            <Trash2 class="size-4" /> Delete draft
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>

    </div>
</template>
