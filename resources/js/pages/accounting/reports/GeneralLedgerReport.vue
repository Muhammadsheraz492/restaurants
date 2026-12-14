<script setup>
import { localToday, localMonthStart } from '@/lib/dates';
import { computed, onMounted, ref } from 'vue';
import { AccountingApi } from '@/lib/admin';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import Pagination from '@/components/Pagination.vue';
import ReportExportActions from '@/components/print/ReportExportActions.vue';
import { reportFilename } from '@/lib/reportExport';
import { BookOpen, FileText, Scale, TrendingDown, TrendingUp } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const { format } = useMoney();
const filters = ref({
    from: localMonthStart(),
    to: localToday(),
    account_id: '',
    account_type: '',
});
const rows = ref([]);
const meta = ref({ current_page: 1, last_page: 1, per_page: 25, total: 0, kpis: {}, accounts: [], account_types: [] });
const loading = ref(true);
const error = autoHideRef('');
const reportRoot = ref(null);

const typeLabels = { asset: 'Asset', liability: 'Liability', equity: 'Equity', income: 'Income', expense: 'Expense' };
const fields = computed(() => [
    { key: 'from', type: 'date', label: 'From', max: filters.value.to },
    { key: 'to', type: 'date', label: 'To', min: filters.value.from },
    {
        key: 'account_type', type: 'select', label: 'Account type', any: 'All account types',
        options: (meta.value.account_types || []).map((value) => ({ value, label: typeLabels[value] || value })),
    },
    {
        key: 'account_id', type: 'select', label: 'Account', any: 'All accounts',
        options: (meta.value.accounts || []).map((account) => ({ value: account.id, label: `${account.code} — ${account.name}` })),
    },
]);

const columns = [
    { key: 'business_date', label: 'Date', sortable: true },
    { key: 'branch', label: 'Branch', sortable: true },
    { key: 'reference', label: 'Entry #', sortable: true },
    { key: 'account', label: 'Account', sortable: true },
    { key: 'account_type', label: 'Account type' },
    { key: 'description', label: 'Particulars', muted: true },
    { key: 'debit', label: 'Debit', numeric: true, sortable: true },
    { key: 'credit', label: 'Credit', numeric: true, sortable: true },
];

const kpis = computed(() => meta.value.kpis || {});

async function load(page = 1) {
    loading.value = true;
    error.value = '';
    try {
        const response = await AccountingApi.generalLedgerReport({
            ...Object.fromEntries(Object.entries(filters.value).filter(([, value]) => value !== '' && value !== null)),
            page,
            per_page: meta.value.per_page,
        });
        rows.value = response.data || [];
        meta.value = response.meta || meta.value;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the general ledger.';
        rows.value = [];
    } finally {
        loading.value = false;
    }
}

// The screen shows one server page; a printout and PDF need every line that
// matches the filters, so fetch them all (100 at a time, the API's cap) first.
const exportPage = ref(1);
async function loadAllForExport() {
    exportPage.value = meta.value.current_page;
    const query = Object.fromEntries(Object.entries(filters.value).filter(([, value]) => value !== '' && value !== null));
    const all = [];
    let page = 1;
    let lastPage = 1;
    do {
        const response = await AccountingApi.generalLedgerReport({ ...query, page, per_page: 100 });
        all.push(...(response.data || []));
        lastPage = response.meta?.last_page || 1;
        page += 1;
    } while (page <= lastPage);
    rows.value = all;
}

function restoreAfterExport() {
    return load(exportPage.value);
}

function changePage(page) {
    load(page);
}

function changePerPage(size) {
    meta.value.per_page = size;
    load(1);
}

onMounted(() => load());
</script>

<template>
    <div ref="reportRoot">
        <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">General ledger</h1>
                <p v-if="meta.branch" class="text-xs font-medium text-primary">Branch context: {{ meta.branch.name }}</p>
                <p class="text-sm text-muted-foreground">All posted journal lines by account, in newest-first order.</p>
            </div>
            <ReportExportActions
                :target="reportRoot"
                title="General ledger"
                description="All posted journal lines by account, in newest-first order."
                kicker="Accounting report"
                section-title="Ledger lines"
                :filename="reportFilename('general-ledger', filters.from, filters.to)"
                :before-export="loadAllForExport"
                :after-export="restoreAfterExport"
                :disabled="loading"
            />
        </div>

        <KpiGrid :cols="5" class="!mb-4 !gap-3">
            <KpiCard compact label="Accounts" :value="kpis.accounts || 0" tone="muted" :icon="BookOpen" :loading="loading" />
            <KpiCard compact label="Journal entries" :value="kpis.postings || 0" tone="brand" :icon="FileText" :loading="loading" />
            <KpiCard compact label="Total debit" :value="kpis.debit || 0" money tone="info" :icon="TrendingUp" :loading="loading" />
            <KpiCard compact label="Total credit" :value="kpis.credit || 0" money tone="success" :icon="TrendingDown" :loading="loading" />
            <KpiCard compact label="Difference" :value="Math.abs(kpis.difference || 0)" money :tone="kpis.difference ? 'danger' : 'primary'" :icon="Scale" :loading="loading" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" label-position="top" @change="load(1)" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive">{{ error }}</p>

        <DataTable :columns="columns" :rows="rows" :loading="loading" :page-size="0" row-key="id" item-label="ledger lines" empty="No posted journal lines match these filters.">
            <template #cell-business_date="{ row }">{{ row.business_date || '—' }}</template>
            <template #cell-branch="{ row }"><span>{{ row.branch || 'Shared / legacy' }}</span></template>
            <template #cell-reference="{ row }"><code class="rounded bg-muted px-1.5 py-0.5 text-xs">{{ row.reference }}</code></template>
            <template #cell-account="{ row }"><span class="font-medium">{{ row.account_code }} — {{ row.account }}</span></template>
            <template #cell-account_type="{ row }"><span class="badge">{{ typeLabels[row.account_type] || row.account_type }}</span></template>
            <template #cell-debit="{ row }"><span class="tabular-nums">{{ row.debit ? format(row.debit) : '—' }}</span></template>
            <template #cell-credit="{ row }"><span class="tabular-nums">{{ row.credit ? format(row.credit) : '—' }}</span></template>
            <!-- Printed and PDF only: the screen shows these totals below the table. -->
            <template #footer>
                <tr class="hidden" data-export-row="total">
                    <td colspan="6">Filtered totals</td>
                    <td class="text-right">{{ format(kpis.debit || 0) }}</td>
                    <td class="text-right">{{ format(kpis.credit || 0) }}</td>
                </tr>
            </template>
        </DataTable>

        <div v-if="!loading && meta.total" class="mt-2 flex flex-wrap items-center justify-end gap-x-5 gap-y-1 rounded-lg border bg-muted/30 px-4 py-2.5 text-sm">
            <span class="font-medium text-muted-foreground">Filtered totals</span>
            <span>Debit <strong class="tabular-nums">{{ format(kpis.debit || 0) }}</strong></span>
            <span>Credit <strong class="tabular-nums">{{ format(kpis.credit || 0) }}</strong></span>
        </div>

        <Pagination
            v-if="!loading && meta.total"
            :page="meta.current_page"
            :last-page="meta.last_page"
            :total="meta.total"
            :per-page="meta.per_page"
            item-label="ledger lines"
            @update:page="changePage"
            @update:per-page="changePerPage"
        />
    </div>
</template>
