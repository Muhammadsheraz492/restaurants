<script setup>
import { localToday } from '@/lib/dates';
import { ref, computed, onMounted } from 'vue';
import { AccountingApi } from '@/lib/admin';
import { useMoney } from '@/composables/useMoney';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import ReportExportActions from '@/components/print/ReportExportActions.vue';
import { readableDate, reportFilename } from '@/lib/reportExport';
import { Landmark, Wallet, PiggyBank, CheckCircle2, AlertTriangle } from 'lucide-vue-next';
import DataTable from '@/components/DataTable.vue';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Balance sheet as of a date: what the restaurant owns against what it owes.
 * The period profit (income − expenses) is folded into equity as retained
 * earnings, so the two sides of the sheet always meet.
 */
const { format } = useMoney();

const report = ref(null);
const loading = ref(true);
const error = autoHideRef('');

const filters = ref({ date: localToday() });

const fields = computed(() => [{ key: 'date', type: 'date', label: 'As of' }]);

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        report.value = await AccountingApi.balanceSheetReport({ date: filters.value.date || undefined });
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not run the balance sheet.';
    } finally {
        loading.value = false;
    }
}

const hasData = computed(() =>
    Boolean(report.value && (report.value.assets.accounts.length || report.value.liabilities.accounts.length || report.value.equity.accounts.length)),
);

const reportRoot = ref(null);
const exportFilters = computed(() => [
    { label: 'As of', value: readableDate(filters.value.date) || 'Today' },
    { label: 'Status', value: report.value?.is_balanced ? 'Balanced' : 'Not balanced' },
]);
// The sheet as one shared DataTable: a heading row per section, its accounts
// (or a note when it has none) and the section total.
const sheetColumns = [
    { key: 'code', label: 'Code' },
    { key: 'name', label: 'Account' },
    { key: 'branch', label: 'Branch' },
    { key: 'amount', label: 'Amount', numeric: true },
];
const sheetRows = computed(() => {
    const r = report.value;
    if (!r) return [];

    const section = (key, label, accounts, empty, totalLabel, total, extra = [], showEmpty = !accounts.length) => [
        { rowId: `${key}-head`, kind: 'group', label },
        ...(showEmpty ? [{ rowId: `${key}-empty`, kind: 'note', label: empty }] : []),
        ...accounts.map((a) => ({ ...a, rowId: `${key}-${a.account_id}`, kind: 'account' })),
        ...extra,
        { rowId: `${key}-total`, kind: 'total', label: totalLabel, amount: total },
    ];

    return [
        ...section('assets', 'Assets', r.assets.accounts, 'No asset balances on this date.', 'Total assets', r.assets.total),
        ...section('liabilities', 'Liabilities', r.liabilities.accounts, 'No liabilities on this date.', 'Total liabilities', r.liabilities.total),
        // Retained earnings always shows; the note only when there is nothing at all.
        ...section('equity', 'Equity', r.equity.accounts, 'No equity on this date.', 'Total equity', r.equity.total,
            [{ rowId: 'equity-retained', kind: 'retained', amount: r.equity.retained_earnings }],
            !r.equity.accounts.length && !r.equity.retained_earnings),
    ];
});

</script>

<template>
    <div ref="reportRoot">
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Balance sheet</h1>
                <p v-if="report?.branch" class="text-xs font-medium text-primary">Branch context: {{ report.branch.name }}</p>
                <p class="text-sm text-muted-foreground">
                    What the restaurant owns, and what it is funded by
                </p>
            </div>
            <ReportExportActions
                :target="reportRoot"
                title="Balance sheet"
                description="What the restaurant owns, and what it is funded by"
                kicker="Accounting report"
                section-title="Balance sheet"
                :filters="exportFilters"
                :filename="reportFilename('balance-sheet', filters.date, filters.date)"
                :disabled="loading || !report"
            />
        </div>

        <KpiGrid v-if="report" :cols="3">
            <KpiCard label="Total Assets" :value="report.assets.total" money tone="info" :icon="Landmark" sub="what the restaurant owns" />
            <KpiCard label="Total Liabilities" :value="report.liabilities.total" money tone="warning" :icon="Wallet" sub="what it owes others" />
            <KpiCard label="Total Equity" :value="report.equity.total" money tone="success" :icon="PiggyBank" sub="owner funds + retained earnings" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <!-- The balance proof sits on its own row: sharing a flex row with the
             filter bar squeezed it to nothing on a phone. -->
        <div v-if="report" class="mb-4 flex flex-wrap items-center gap-2">
            <span v-if="report.is_balanced" class="inline-flex w-full items-center gap-2 rounded-lg border border-emerald-600/30 bg-emerald-50 px-3 py-2 text-sm font-medium text-emerald-700 sm:w-auto">
                <CheckCircle2 class="size-5 shrink-0" /> Assets equal liabilities + equity
            </span>
            <span v-else class="inline-flex w-full items-center gap-2 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm font-medium text-destructive sm:w-auto">
                <AlertTriangle class="size-5 shrink-0" /> The sheet does not balance
            </span>
            <span class="text-xs text-muted-foreground">As of {{ report.as_of_date }}</span>
        </div>

        <DataTable
            v-if="report"
            :columns="sheetColumns"
            :rows="sheetRows"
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
                    <span v-if="row.kind === 'total'" class="text-muted-foreground">{{ row.label }}</span>
                    <span v-else-if="row.kind === 'retained'" class="text-muted-foreground">
                        Retained earnings
                        <!-- Block, not inline: on a phone an inline
                             aside stretched the table sideways. -->
                        <span class="block text-xs sm:inline">(profit to date, not yet closed to the books)</span>
                    </span>
                    <template v-else>{{ row.name }}</template>
                </template>
                <template #cell-branch="{ row }">
                    <span v-if="row.kind === 'account'" class="text-sm">{{ row.branch || report.branch?.name }}</span>
                    <span v-else-if="row.kind === 'retained'" class="text-sm">{{ report.branch?.name }}</span>
                </template>
                <template #cell-amount="{ row }">
                    <span :class="row.kind === 'retained' && row.amount < 0 ? 'text-destructive' : ''">{{ format(row.amount) }}</span>
                </template>
                <template #footer>
                    <tr class="font-bold" data-export-row="grand">
                        <td colspan="3" class="text-right text-foreground">Total liabilities &amp; equity</td>
                        <td class="text-right tabular-nums">{{ format(report.total_liabilities_and_equity) }}</td>
                    </tr>
                </template>
            </DataTable>

        <div v-else-if="loading" class="flex items-center gap-2 py-12 text-sm text-muted-foreground">Crunching the numbers…</div>
    </div>
</template>
