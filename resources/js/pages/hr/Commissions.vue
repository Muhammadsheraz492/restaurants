<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { HrApi } from '@/lib/admin';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import { ArrowLeft, Coins, Hourglass, Loader2, Users, Wallet } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * The commission ledger, one line per employee. Rows are written as deliveries,
 * orders and shifts happen — nothing is entered here by hand. Clicking somebody
 * opens every entry behind their total.
 */

const router = useRouter();
const { format } = useMoney();

const rows = ref([]);
const meta = ref({ totals: {} });
const loading = ref(true);
const error = autoHideRef('');

const filters = ref({ from: '', to: '' });

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await HrApi.commissionSummary({
            from: filters.value.from || undefined,
            to: filters.value.to || undefined,
        });
        rows.value = res.data;
        meta.value = res.meta;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the commission ledger.';
    } finally {
        loading.value = false;
    }
}

const filterFields = [
    { key: 'from', type: 'date', label: 'From' },
    { key: 'to', type: 'date', label: 'To' },
];

const totals = computed(() => meta.value.totals || {});

const periodLabel = computed(() => {
    if (!meta.value.from) return '';
    const opts = { day: 'numeric', month: 'short', year: 'numeric' };
    const f = new Date(`${meta.value.from}T00:00:00`).toLocaleDateString('en-GB', opts);
    const t = new Date(`${meta.value.to}T00:00:00`).toLocaleDateString('en-GB', opts);
    return `${f} – ${t}`;
});

const columns = [
    { key: 'employee', label: 'Employee', sortable: true },
    { key: 'branch', label: 'Branch', sortable: true },
    { key: 'bases', label: 'Earns on' },
    { key: 'entries', label: 'Entries', align: 'right', sortable: true },
    { key: 'pending', label: 'Pending', align: 'right', sortable: true },
    { key: 'paid', label: 'Paid', align: 'right', sortable: true },
    { key: 'total', label: 'Total', align: 'right', sortable: true },
];

const initials = (name) =>
    (name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0].toUpperCase()).join('');

const positionLabel = (p) => (p ? p.charAt(0).toUpperCase() + p.slice(1).replace(/_/g, ' ') : '');

function openEmployee(row) {
    router.push({
        name: 'hr.commissions.employee',
        params: { id: row.employee_id },
        query: { from: meta.value.from, to: meta.value.to, branch_id: row.branch_id || undefined },
    });
}
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex min-w-0 items-start gap-3">
                <button class="btn-outline !h-9 !w-9 shrink-0 !px-0" aria-label="Back to payroll" @click="router.push({ name: 'hr.payroll' })">
                    <ArrowLeft class="size-4" />
                </button>
                <div class="min-w-0">
                    <h1 class="text-2xl font-semibold tracking-tight">Commission</h1>
                    <p class="text-sm text-muted-foreground">
                        What each person earned in {{ periodLabel || '…' }}
                        <Loader2 v-if="loading" class="ml-1 inline size-3.5 animate-spin" />
                    </p>
                </div>
            </div>
        </div>

        <KpiGrid :cols="4">
            <KpiCard label="Staff earning" :value="totals.employees || 0" tone="info" :icon="Users" :sub="`${totals.entries || 0} entries`" :loading="loading && !rows.length" />
            <KpiCard label="Earned" :value="totals.total || 0" money tone="brand" :icon="Coins" :loading="loading && !rows.length" />
            <KpiCard label="Pending" :value="totals.pending || 0" money tone="warning" :icon="Hourglass" sub="Picked up by the next run" :loading="loading && !rows.length" />
            <KpiCard label="Paid" :value="totals.paid || 0" money tone="success" :icon="Wallet" :loading="loading && !rows.length" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="filterFields" @change="load" />

        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            item-label="employees"
            empty="Nobody earned commission in this period."
            :on-row-click="openEmployee"
            row-key="row_key"
        >
            <template #cell-employee="{ row: r }">
                <div class="flex items-center gap-2.5">
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary/10 text-xs font-semibold text-primary">{{ initials(r.employee) }}</span>
                    <div class="min-w-0">
                        <p class="truncate font-medium text-foreground hover:underline">{{ r.employee }}</p>
                        <p class="truncate text-xs text-muted-foreground">{{ positionLabel(r.position) || '—' }}</p>
                    </div>
                </div>
            </template>
            <template #cell-branch="{ row: r }"><span class="text-muted-foreground">{{ r.branch || 'Shared' }}</span></template>
            <template #cell-bases="{ row: r }">
                <span v-for="b in r.bases" :key="b" class="badge-outline mr-1">{{ b }}</span>
            </template>
            <template #cell-entries="{ row: r }"><span class="tabular-nums">{{ r.entries }}</span></template>
            <template #cell-pending="{ row: r }">
                <span class="tabular-nums" :class="r.pending ? 'text-amber-700' : 'text-muted-foreground'">{{ format(r.pending) }}</span>
            </template>
            <template #cell-paid="{ row: r }"><span class="tabular-nums text-muted-foreground">{{ format(r.paid) }}</span></template>
            <template #cell-total="{ row: r }"><span class="font-semibold tabular-nums">{{ format(r.total) }}</span></template>
        </DataTable>

        <p class="text-xs text-muted-foreground">
            Commission is recorded automatically as deliveries, orders and shifts happen. Open somebody to see every entry.
        </p>
    </div>
</template>
