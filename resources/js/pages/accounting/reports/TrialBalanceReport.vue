<script setup>
import { localToday } from '@/lib/dates';
import { ref, computed, onMounted } from 'vue';
import { AccountingApi } from '@/lib/admin';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import ReportExportActions from '@/components/print/ReportExportActions.vue';
import { readableDate, reportFilename } from '@/lib/reportExport';
import { ArrowDownCircle, ArrowUpCircle, FileText, CheckCircle2, AlertTriangle } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Trial balance as of a date — every account with its cumulative movement, and
 * proof that the whole ledger still balances.
 */
const { format } = useMoney();

const TYPE_LABEL = { asset: 'Asset', liability: 'Liability', equity: 'Equity', income: 'Income', expense: 'Expense' };

const report = ref(null);
const loading = ref(true);
const error = autoHideRef('');

const filters = ref({ date: localToday() });

const fields = computed(() => [{ key: 'date', type: 'date', label: 'As of' }]);

const columns = [
    { key: 'code', label: 'Code', sortable: true },
    { key: 'name', label: 'Account name', sortable: true },
    { key: 'branch', label: 'Branch', sortable: true },
    { key: 'type', label: 'Type' },
    { key: 'debit', label: 'Debit', align: 'right', numeric: true, sortable: true },
    { key: 'credit', label: 'Credit', align: 'right', numeric: true, sortable: true },
];

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        report.value = await AccountingApi.trialBalanceReport({ date: filters.value.date || undefined });
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not run the trial balance.';
    } finally {
        loading.value = false;
    }
}

const rows = computed(() => report.value?.accounts ?? []);

const reportRoot = ref(null);
const exportFilters = computed(() => [
    { label: 'As of', value: readableDate(filters.value.date) || 'Today' },
    { label: 'Status', value: report.value?.is_balanced ? 'Balanced' : 'Not balanced' },
]);
</script>

<template>
    <div ref="reportRoot">
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Trial balance</h1>
                <p v-if="report?.branch" class="text-xs font-medium text-primary">Branch context: {{ report.branch.name }}</p>
                <p class="text-sm text-muted-foreground">
                    Verify that debits equal credits — as of a single date
                </p>
            </div>
            <ReportExportActions
                :target="reportRoot"
                title="Trial balance"
                description="Verify that debits equal credits — as of a single date"
                kicker="Accounting report"
                section-title="Accounts"
                :filters="exportFilters"
                :filename="reportFilename('trial-balance', filters.date, filters.date)"
                :disabled="loading || !report"
            />
        </div>

        <KpiGrid v-if="report" :cols="3">
            <KpiCard label="Total Debits" :value="report.total_debit" money tone="info" :icon="ArrowDownCircle" sub="left side of the books" />
            <KpiCard label="Total Credits" :value="report.total_credit" money tone="primary" :icon="ArrowUpCircle" sub="right side of the books" />
            <KpiCard label="Accounts Listed" :value="report.accounts.length" tone="muted" :icon="FileText" sub="with movement up to the date" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <!-- The balance proof sits on its own row rather than beside the
             filter bar: sharing a flex row squeezed it to nothing on a phone. -->
        <div v-if="report" class="mb-4 flex flex-wrap items-center gap-2">
            <span v-if="report.is_balanced" class="inline-flex w-full items-center gap-2 rounded-lg border border-emerald-600/30 bg-emerald-50 px-3 py-2 text-sm font-medium text-emerald-700 sm:w-auto">
                <CheckCircle2 class="size-5 shrink-0" /> Trial balance is balanced
            </span>
            <span v-else class="inline-flex w-full items-center gap-2 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm font-medium text-destructive sm:w-auto">
                <AlertTriangle class="size-5 shrink-0" /> Trial balance is not balanced
            </span>
            <span v-if="report.accounts.length" class="text-xs text-muted-foreground">
                As of {{ report.as_of_date }}
            </span>
        </div>

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            :page-size="100"
            item-label="accounts"
            empty="No postings yet on or before this date."
        >
            <template #cell-code="{ row: a }">
                <code class="rounded bg-muted px-1.5 py-0.5 text-xs">{{ a.code }}</code>
            </template>
            <template #cell-type="{ row: a }">
                <span class="rounded bg-muted px-2 py-0.5 text-xs">{{ TYPE_LABEL[a.type] || a.type }}</span>
            </template>
            <template #cell-branch="{ row: a }">
                <span class="text-sm">{{ a.branch || report?.branch?.name }}</span>
            </template>
            <template #cell-debit="{ row: a }">
                <span class="tabular-nums">{{ a.debit ? format(a.debit) : '—' }}</span>
            </template>
            <template #cell-credit="{ row: a }">
                <span class="tabular-nums">{{ a.credit ? format(a.credit) : '—' }}</span>
            </template>
            <template #footer>
                <tr v-if="report">
                    <td colspan="4" class="text-right font-semibold text-foreground">Totals</td>
                    <td class="text-right font-semibold tabular-nums">{{ format(report.total_debit) }}</td>
                    <td class="text-right font-semibold tabular-nums">{{ format(report.total_credit) }}</td>
                </tr>
            </template>
        </DataTable>

        <p v-if="report && !report.is_balanced && report.accounts.length" class="mt-3 text-sm text-destructive">
            Difference: {{ format(Math.abs(report.total_debit - report.total_credit)) }}
        </p>
    </div>
</template>
