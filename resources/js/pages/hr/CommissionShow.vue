<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { HrApi, COMMISSION_LEDGER_BASIS, COMMISSION_STATUSES } from '@/lib/admin';
import { useMoney } from '@/composables/useMoney';
import { useAuthStore } from '@/stores/auth';
import DataTable from '@/components/DataTable.vue';
import { useServerList } from '@/composables/useServerList';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import { ArrowLeft, Coins, Hourglass, Loader2, Lock, Receipt, Trash2, Wallet } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/** Every commission one person earned, with the filters to narrow it down. */

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const { format } = useMoney();

const canDelete = computed(() => auth.can('hr.commissions.delete'));

const meta = ref({ totals: {} });
// Paged on the server; the cards still total the whole period.
const list = useServerList((params) => {
    const f = filters.value;
    return HrApi.commissions({
        employee_id: route.params.id,
        from: f.from || undefined,
        to: f.to || undefined,
        branch_id: route.query.branch_id || undefined,
        basis: f.basis || undefined,
        status: f.status || undefined,
        ...params,
    });
});
const rows = computed(() => list.rows);
const employee = ref(null);
const loading = computed(() => list.loading);
const error = autoHideRef('');
const notice = autoHideRef('');

const filters = ref({
    from: route.query.from || '',
    to: route.query.to || '',
    basis: '',
    status: '',
});

onMounted(async () => {
    load();
    try {
        employee.value = await HrApi.employee(route.params.id);
    } catch {
        employee.value = null;
    }
});

async function load() {
    error.value = '';
    try {
        const res = await list.reload();
        meta.value = res?.meta ?? meta.value;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load these commissions.';
    }
}

const filterFields = [
    { key: 'from', type: 'date', label: 'From' },
    { key: 'to', type: 'date', label: 'To' },
    {
        key: 'basis',
        type: 'select',
        label: 'Earned on',
        any: 'Anything',
        options: Object.entries(COMMISSION_LEDGER_BASIS).map(([value, label]) => ({ value, label })),
    },
    {
        key: 'status',
        type: 'select',
        label: 'Status',
        any: 'Any status',
        options: [
            { value: 'pending', label: 'Pending' },
            { value: 'paid', label: 'Paid' },
        ],
    },
];

const totals = computed(() => meta.value.totals || {});

const columns = [
    { key: 'period_date', label: 'Date', sortKey: 'period_date' },
    { key: 'branch', label: 'Branch', sortKey: 'branch' },
    { key: 'basis', label: 'Earned on', sortKey: 'basis' },
    { key: 'basis_amount', label: 'Value', align: 'right', sortKey: 'basis_amount' },
    { key: 'rate_applied', label: 'Rate', align: 'right' },
    { key: 'amount', label: 'Commission', align: 'right', sortKey: 'amount' },
    { key: 'status', label: 'Status', sortKey: 'status' },
];

const dateLabel = (d) =>
    d ? new Date(`${d}T00:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '—';

const statusOf = (r) => COMMISSION_STATUSES[r.status] || COMMISSION_STATUSES.pending;

const rateLabel = (r) => (r.rate_type === 'percentage' ? `${r.rate_applied}%` : format(r.rate_applied));

async function remove(row) {
    error.value = '';
    notice.value = '';
    try {
        await HrApi.deleteCommission(row.id);
        notice.value = 'Commission deleted — the row is kept for the record, but it no longer counts.';
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not delete that commission.';
    }
}
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex min-w-0 items-start gap-3">
                <button class="btn-outline !h-9 !w-9 shrink-0 !px-0" aria-label="Back to commission" @click="router.push({ name: 'hr.commissions' })">
                    <ArrowLeft class="size-4" />
                </button>
                <div class="min-w-0">
                    <h1 class="truncate text-2xl font-semibold tracking-tight">{{ employee?.name || 'Commission' }}</h1>
                    <p class="text-sm text-muted-foreground">
                        Every commission earned
                        <Loader2 v-if="loading" class="ml-1 inline size-3.5 animate-spin" />
                    </p>
                </div>
            </div>
            <router-link v-if="employee" :to="{ name: 'hr.employees.show', params: { id: employee.id } }" class="btn-outline !h-9 justify-center">
                Open employee
            </router-link>
        </div>

        <KpiGrid :cols="4">
            <KpiCard label="Entries" :value="totals.entries || 0" tone="info" :icon="Receipt" :loading="loading && !rows.length" />
            <KpiCard label="Earned" :value="totals.total || 0" money tone="brand" :icon="Coins" :loading="loading && !rows.length" />
            <KpiCard label="Pending" :value="totals.pending || 0" money tone="warning" :icon="Hourglass" sub="Picked up by the next run" :loading="loading && !rows.length" />
            <KpiCard label="Paid" :value="totals.paid || 0" money tone="success" :icon="Wallet" :loading="loading && !rows.length" />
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
            :actions="canDelete"
            item-label="entries"
            empty="Nothing earned in this period."
        >
            <template #cell-period_date="{ row: r }"><span class="text-muted-foreground">{{ dateLabel(r.period_date) }}</span></template>
            <template #cell-branch="{ row: r }"><span class="text-muted-foreground">{{ r.branch || 'Shared' }}</span></template>
            <template #cell-basis="{ row: r }">
                {{ r.basis_label }}
                <span v-if="r.reference || r.notes" class="text-xs text-muted-foreground">· {{ r.reference || r.notes }}</span>
            </template>
            <template #cell-basis_amount="{ row: r }">
                <span class="tabular-nums text-muted-foreground">{{ r.basis_amount ? format(r.basis_amount) : '—' }}</span>
            </template>
            <template #cell-rate_applied="{ row: r }"><span class="tabular-nums text-muted-foreground">{{ rateLabel(r) }}</span></template>
            <template #cell-amount="{ row: r }"><span class="font-semibold tabular-nums">{{ format(r.amount) }}</span></template>
            <template #cell-status="{ row: r }"><span :class="statusOf(r).chip">{{ statusOf(r).label }}</span></template>
            <template #actions="{ row: r }">
                <RowActions>
                    <template #default="{ close }">
                        <!-- A paid row is not offered at all: that money has
                             already gone out on a payslip. -->
                        <button v-if="r.status !== 'paid'" class="menu-item text-destructive" @click="close(); remove(r)">
                            <Trash2 class="size-4" /> Delete
                        </button>
                        <p v-else class="flex items-center gap-2 px-2 py-1.5 text-sm text-muted-foreground">
                            <Lock class="size-4" /> Paid — locked
                        </p>
                    </template>
                </RowActions>
            </template>
        </DataTable>
    </div>
</template>
