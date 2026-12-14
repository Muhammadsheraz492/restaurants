<script setup>
import { localToday, localMonthStart } from '@/lib/dates';
import { ref, computed, onMounted } from 'vue';
import { AccountingApi } from '@/lib/admin';
import { useMoney } from '@/composables/useMoney';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import ReportExportActions from '@/components/print/ReportExportActions.vue';
import { reportFilename } from '@/lib/reportExport';
import { Banknote, ArrowDownCircle, ArrowUpCircle, TrendingUp, TrendingDown, Scale } from 'lucide-vue-next';
import DataTable from '@/components/DataTable.vue';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Cash flow over a period: every movement through the cash and bank accounts,
 * classed by what was on the other side of the posting — the everyday run of
 * the restaurant (operating), fixed-asset spend (investing) and capital or
 * loans (financing).
 */
const { format } = useMoney();

const report = ref(null);
const loading = ref(true);
const error = autoHideRef('');

const monthStart = () => {
    return localMonthStart();
};

const filters = ref({ from: monthStart(), to: localToday() });

const fields = computed(() => [
    { key: 'from', type: 'date', label: 'From' },
    { key: 'to', type: 'date', label: 'To' },
]);

const CATEGORIES = [
    { key: 'operating', label: 'Operating activities', icon: TrendingUp, note: 'Sales, supplier payments, payroll and the everyday run' },
    { key: 'investing', label: 'Investing activities', icon: TrendingDown, note: 'Fixed assets bought or sold' },
    { key: 'financing', label: 'Financing activities', icon: Scale, note: 'Owner funds, loans and drawings' },
];

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        report.value = await AccountingApi.cashFlowReport({
            from: filters.value.from || undefined,
            to: filters.value.to || undefined,
        });
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not run the cash flow.';
    } finally {
        loading.value = false;
    }
}

const netTone = computed(() => (report.value?.net_change >= 0 ? 'success' : 'danger'));

function rowsFor(category) {
    return (report.value?.rows ?? []).filter((r) => r.category === category);
}

const reportRoot = ref(null);
// The cash flow as one shared DataTable: per category a heading row, its
// movements (or a note) and the category's net.
const flowColumns = [
    { key: 'business_date', label: 'Date' },
    { key: 'branch', label: 'Branch' },
    { key: 'description', label: 'Description' },
    { key: 'account', label: 'Other account' },
    { key: 'reference', label: 'Reference', align: 'right' },
    { key: 'amount', label: 'Amount', numeric: true },
];
const flowRows = computed(() => {
    if (!report.value) return [];

    return CATEGORIES.flatMap((cat) => {
        const movements = rowsFor(cat.key);
        return [
            { rowId: `${cat.key}-head`, kind: 'group', label: cat.label, note: cat.note },
            ...(movements.length
                ? movements.map((r, index) => ({ ...r, rowId: `${cat.key}-${r.reference}-${index}`, kind: 'movement' }))
                : [{ rowId: `${cat.key}-empty`, kind: 'note', label: 'Nothing in this period.' }]),
            { rowId: `${cat.key}-total`, kind: 'total', label: `Net ${cat.label.toLowerCase()}`, amount: report.value.categories[cat.key] },
        ];
    });
});

</script>

<template>
    <div ref="reportRoot">
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Cash flow</h1>
                <p v-if="report?.branch" class="text-xs font-medium text-primary">Branch context: {{ report.branch.name }}</p>
                <p class="text-sm text-muted-foreground">
                    How cash moved through the tills and the bank over the period
                </p>
            </div>
            <ReportExportActions
                :target="reportRoot"
                title="Cash flow"
                description="How cash moved through the tills and the bank over the period"
                kicker="Accounting report"
                section-title="Cash flow"
                :filename="reportFilename('cash-flow', filters.from, filters.to)"
                :disabled="loading || !report"
            />
        </div>

        <KpiGrid v-if="report" :cols="3">
            <KpiCard label="Opening Balance" :value="report.opening" money tone="info" :icon="ArrowUpCircle" sub="cash &amp; bank carried into the period" />
            <KpiCard
                label="Net Cash Flow"
                :value="report.net_change"
                money
                emphasise
                :tone="netTone"
                :icon="Banknote"
                :sub="report.net_change >= 0 ? 'cash came in over the period' : 'more went out than came in'"
            />
            <KpiCard label="Closing Balance" :value="report.closing" money tone="primary" :icon="ArrowDownCircle" sub="cash &amp; bank at the end of the period" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            v-if="report"
            :columns="flowColumns"
            :rows="flowRows"
                :page-size="0"
                max-height="sm:max-h-[32rem]"
                row-key="rowId"
                :full-row="(row) => row.kind === 'group' || row.kind === 'note'"
                :row-type="(row) => ({ group: 'group', total: 'total' })[row.kind]"
                :row-class="(row) => ({ group: 'bg-muted/40', total: 'font-semibold' })[row.kind] || ''"
            item-label="movements"
        >
                <template #full-row="{ row }">
                    <span v-if="row.kind === 'group'" class="font-semibold uppercase tracking-wide text-muted-foreground">
                        {{ row.label }}
                        <span v-if="row.note" class="block text-xs font-normal normal-case sm:ml-2 sm:inline">{{ row.note }}</span>
                    </span>
                    <span v-else class="block py-3 text-center text-muted-foreground">{{ row.label }}</span>
                </template>
                <template #cell-business_date="{ row }">
                    <span v-if="row.kind === 'movement'" class="font-medium text-foreground">{{ row.business_date }}</span>
                </template>
                <template #cell-branch="{ row }">
                    <span v-if="row.kind === 'movement'" class="text-sm">{{ row.branch || report.branch?.name }}</span>
                </template>
                <template #cell-description="{ row }">
                    <span v-if="row.kind === 'movement'" class="block max-w-64 truncate text-muted-foreground">{{ row.description || '—' }}</span>
                    <span v-else class="text-muted-foreground">{{ row.label }}</span>
                </template>
                <template #cell-account="{ row }">
                    <template v-if="row.kind === 'movement'">{{ row.account_code ? `${row.account_code} · ${row.account_name}` : '—' }}</template>
                </template>
                <template #cell-reference="{ row }">
                    <code v-if="row.kind === 'movement'" class="rounded bg-muted px-1.5 py-0.5 text-xs">{{ row.reference }}</code>
                </template>
                <template #cell-amount="{ row }">
                    <span v-if="row.kind === 'movement'" class="font-medium" :class="row.amount < 0 ? 'text-destructive' : 'text-emerald-600'">
                        {{ row.amount >= 0 ? '+' : '−' }}{{ format(Math.abs(row.amount)) }}
                    </span>
                    <span v-else :class="row.amount < 0 ? 'text-destructive' : ''">{{ format(row.amount) }}</span>
                </template>
                <template #footer>
                    <tr class="font-bold" data-export-row="grand">
                        <td colspan="5" class="text-right text-foreground">Net increase / (decrease) in cash</td>
                        <td class="text-right tabular-nums" :class="report.net_change < 0 ? 'text-destructive' : 'text-emerald-600'">{{ format(report.net_change) }}</td>
                    </tr>
                </template>
            </DataTable>

        <div v-else-if="loading" class="flex items-center gap-2 py-12 text-sm text-muted-foreground">Crunching the numbers…</div>
    </div>
</template>
