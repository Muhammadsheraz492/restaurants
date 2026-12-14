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
import { TrendingUp, TrendingDown, Wallet, Scale } from 'lucide-vue-next';
import DataTable from '@/components/DataTable.vue';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Profit & loss over a period. Cost of sales sits between revenue and gross
 * profit; everything below that line is an operating or other expense.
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

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        report.value = await AccountingApi.profitLossReport({
            from: filters.value.from || undefined,
            to: filters.value.to || undefined,
        });
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not run the profit & loss.';
    } finally {
        loading.value = false;
    }
}

const netTone = computed(() => (report.value?.net_income >= 0 ? 'success' : 'danger'));

const reportRoot = ref(null);
// The statement as one shared DataTable: revenue, cost of sales down to gross
// profit, then expenses — each section a heading row, its lines and a total.
const statementColumns = [
    { key: 'code', label: 'Code' },
    { key: 'name', label: 'Account' },
    { key: 'branch', label: 'Branch' },
    { key: 'amount', label: 'Amount', numeric: true },
];
const statementRows = computed(() => {
    const r = report.value;
    if (!r) return [];

    const accounts = (key, list) => list.map((a) => ({
        ...a,
        rowId: `${key}-${a.account_id}`,
        kind: 'account',
        amount: a.signed_balance,
        contra: key === 'revenue' && a.signed_balance < 0,
    }));

    return [
        { rowId: 'revenue-head', kind: 'group', label: 'Revenue' },
        ...(r.revenue.accounts.length ? accounts('revenue', r.revenue.accounts) : [{ rowId: 'revenue-empty', kind: 'note', label: 'No revenue posted in this period.' }]),
        { rowId: 'revenue-total', kind: 'total', label: 'Total revenue', amount: r.revenue.total },

        { rowId: 'cogs-head', kind: 'group', label: 'Cost of Sales' },
        { rowId: 'cogs-line', kind: 'line', label: 'Food, beverage, consumables & freight — less purchase returns', amount: r.cost_of_goods_sold },
        { rowId: 'gross-profit', kind: 'total', label: 'Gross profit', amount: r.gross_profit, strong: true, negativeRed: true },

        { rowId: 'expenses-head', kind: 'group', label: 'Expenses' },
        ...(r.expenses.accounts.length ? accounts('expenses', r.expenses.accounts) : [{ rowId: 'expenses-empty', kind: 'note', label: 'No expenses posted in this period.' }]),
        { rowId: 'expenses-total', kind: 'total', label: 'Total expenses', amount: r.expenses.total },
    ];
});

</script>

<template>
    <div ref="reportRoot">
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Profit &amp; loss</h1>
                <p v-if="report?.branch" class="text-xs font-medium text-primary">Branch context: {{ report.branch.name }}</p>
                <p class="text-sm text-muted-foreground">
                    What the restaurant earned and spent over the period
                </p>
            </div>
            <ReportExportActions
                :target="reportRoot"
                title="Profit & loss"
                description="What the restaurant earned and spent over the period"
                kicker="Accounting report"
                section-title="Profit & loss"
                :filename="reportFilename('profit-and-loss', filters.from, filters.to)"
                :disabled="loading || !report"
            />
        </div>

        <KpiGrid v-if="report" :cols="4">
            <KpiCard label="Revenue" :value="report.revenue.total" money tone="info" :icon="TrendingUp" sub="sales and other income" />
            <KpiCard label="Cost of Sales" :value="report.cost_of_goods_sold" money tone="warning" :icon="TrendingDown" sub="what the sold goods cost" />
            <KpiCard label="Expenses" :value="report.expenses.total" money tone="warning" :icon="Wallet" sub="operating and other costs" />
            <KpiCard
                label="Net Profit"
                :value="report.net_income"
                money
                emphasise
                :tone="netTone"
                :icon="Scale"
                :sub="report.revenue.total ? `${report.net_income_percentage}% of revenue` : 'no revenue this period'"
            />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            v-if="report"
            :columns="statementColumns"
            :rows="statementRows"
                :page-size="0"
                max-height="sm:max-h-[32rem]"
                row-key="rowId"
                :full-row="(row) => row.kind === 'group' || row.kind === 'note'"
                :row-type="(row) => ({ group: 'group', total: 'total' })[row.kind]"
                :row-class="(row) => ({ group: 'bg-muted/40', total: 'font-semibold' })[row.kind] || ''"
            item-label="accounts"
        >
                <template #full-row="{ row }">
                    <span v-if="row.kind === 'group'" class="font-semibold uppercase tracking-wide text-muted-foreground">
                        {{ row.label }}
                        <span v-if="row.note" class="block text-xs font-normal normal-case sm:ml-2 sm:inline">{{ row.note }}</span>
                    </span>
                    <span v-else class="block py-3 text-center text-muted-foreground">{{ row.label }}</span>
                </template>
                <template #cell-code="{ row }">
                    <code v-if="row.kind === 'account'" class="rounded bg-muted px-1.5 py-0.5 text-xs">{{ row.code }}</code>
                </template>
                <template #cell-name="{ row }">
                    <template v-if="row.kind === 'account'">
                        {{ row.name }}
                        <span v-if="row.contra" class="ml-1 text-xs text-muted-foreground">(contra — returns or discounts)</span>
                    </template>
                    <span v-else-if="row.kind === 'line'" class="text-muted-foreground">{{ row.label }}</span>
                    <span v-else :class="row.strong ? '' : 'text-muted-foreground'">{{ row.label }}</span>
                </template>
                <template #cell-branch="{ row }">
                    <span v-if="row.kind === 'account'" class="text-sm">{{ row.branch || report.branch?.name }}</span>
                </template>
                <template #cell-amount="{ row }">
                    <span :class="row.negativeRed && row.amount < 0 ? 'text-destructive' : ''">{{ format(row.amount) }}</span>
                </template>
                <template #footer>
                    <tr class="font-bold" data-export-row="grand">
                        <td colspan="3" class="text-right text-foreground">Net {{ report.net_income >= 0 ? 'profit' : 'loss' }}</td>
                        <td class="text-right tabular-nums" :class="report.net_income < 0 ? 'text-destructive' : 'text-emerald-600'">{{ format(report.net_income) }}</td>
                    </tr>
                </template>
            </DataTable>

        <div v-else-if="loading" class="flex items-center gap-2 py-12 text-sm text-muted-foreground">Crunching the numbers…</div>
    </div>
</template>
