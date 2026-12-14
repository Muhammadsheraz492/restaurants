<script setup>
import { localToday, localMonthStart } from '@/lib/dates';
import { ref, computed, onMounted } from 'vue';
import { ReportSuiteApi } from '@/lib/admin';
import { useAuthStore } from '@/stores/auth';
import { useMoney } from '@/composables/useMoney';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import ReportExportActions from '@/components/print/ReportExportActions.vue';
import { reportFilename } from '@/lib/reportExport';
import DataTable from '@/components/DataTable.vue';
import {
    Banknote,
    BarChart3,
    Boxes,
    CheckCircle2,
    ClipboardList,
    Clock,
    CreditCard,
    Download,
    FileBarChart,
    FolderTree,
    Loader2,
    Percent,
    ReceiptText,
    Scale,
    ShoppingCart,
    TrendingUp,
    Users,
    Wallet,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const { format } = useMoney();
const auth = useAuthStore();

const catalogue = ref([]);
const report = ref('hourly_sales');
const rows = ref([]);
const columns = ref([]);
const totals = ref({});
const kpis = ref([]);
const options = ref({ branches: [], users: [], shift_statuses: [] });
const loading = ref(false);
const downloading = ref(false);
const error = autoHideRef('');

const monthStart = () => {
    return localMonthStart();
};

const filters = ref({
    branch_id: '',
    cashier_id: '',
    waiter_id: '',
    status: '',
    from: monthStart(),
    to: localToday(),
});

const current = computed(() => catalogue.value.find((item) => item.key === report.value));
const firstColumnKey = computed(() => columns.value[0]?.key);
const activeBranchLabel = computed(() => {
    const user = auth.user;
    if (!user) return 'Current branch';
    const currentId = Object.prototype.hasOwnProperty.call(user, 'current_branch_id')
        ? user.current_branch_id
        : user.branch_id ?? null;
    if (currentId === null || currentId === undefined) {
        return user.is_admin ? 'All branches' : 'All assigned branches';
    }
    return (user.branches || []).find((branch) => Number(branch.id) === Number(currentId))?.name || 'Current branch';
});

const userOptions = computed(() =>
    (options.value.users || []).map((user) => ({ value: user.id, label: user.name })),
);

const statusOptions = computed(() =>
    (options.value.shift_statuses || []).map((status) => ({
        value: status,
        label: String(status).replace(/_/g, ' ').replace(/^./, (letter) => letter.toUpperCase()),
    })),
);

const fields = computed(() => {
    const base = [
        { key: 'from', type: 'date', label: 'From', max: filters.value.to },
        { key: 'to', type: 'date', label: 'To', min: filters.value.from },
    ];

    if (report.value === 'shift_closing') {
        base.splice(1, 0,
            { key: 'cashier_id', type: 'select', label: 'Cashier', any: 'All cashiers', options: userOptions.value },
            { key: 'status', type: 'select', label: 'Shift status', any: 'All statuses', options: statusOptions.value },
        );
    }

    if (report.value === 'staff_performance') {
        base.splice(1, 0,
            { key: 'cashier_id', type: 'select', label: 'Cashier', any: 'All cashiers', options: userOptions.value },
            { key: 'waiter_id', type: 'select', label: 'Waiter', any: 'All waiters', options: userOptions.value },
        );
    }

    return base;
});

const KPI_ICONS = {
    orders: ShoppingCart,
    sales: TrendingUp,
    average_order: ReceiptText,
    busiest_hour: Clock,
    busiest_sales: BarChart3,
    net_sales: TrendingUp,
    cogs: Boxes,
    gross_profit: Wallet,
    food_cost_pct: Percent,
    cashiers: Users,
    sessions: ClipboardList,
    expected: Scale,
    counted: Banknote,
    variance: Scale,
    shifts: ClipboardList,
    closed_shifts: CheckCircle2,
    expected_cash: Scale,
    items: Boxes,
    receipts: ReceiptText,
    changed_items: TrendingUp,
    payroll: Banknote,
    hours: Clock,
    payroll_pct: Percent,
    sales_per_hour: TrendingUp,
    tenders: CreditCard,
    payments: ReceiptText,
    amount: Wallet,
    cash_amount: Banknote,
    non_cash_amount: CreditCard,
    rates: Percent,
    taxable_sales: BarChart3,
    tax: Percent,
    total_sales: TrendingUp,
    categories: FolderTree,
    entries: ClipboardList,
    total: Wallet,
    paid: CheckCircle2,
    unpaid: Clock,
    staff: Users,
    discounts: Percent,
};

const KPI_TONES = {
    variance: 'warning',
    food_cost_pct: 'warning',
    payroll_pct: 'warning',
    unpaid: 'warning',
    gross_profit: 'success',
    paid: 'success',
    closed_shifts: 'success',
    counted: 'info',
    cash_amount: 'success',
};

const visibleKpis = computed(() =>
    kpis.value.map((kpi) => ({
        ...kpi,
        icon: KPI_ICONS[kpi.key] || FileBarChart,
        tone: KPI_TONES[kpi.key] || 'primary',
    })),
);

onMounted(async () => {
    try {
        const res = await ReportSuiteApi.catalogue();
        catalogue.value = res.data || [];
        options.value = {
            branches: res.meta?.branches || [],
            users: res.meta?.users || [],
            shift_statuses: res.meta?.shift_statuses || [],
        };
        if (catalogue.value.length && !catalogue.value.some((item) => item.key === report.value)) {
            report.value = catalogue.value[0].key;
        }
        await run();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the report suite.';
    }
});

function params() {
    const result = {
        from: filters.value.from || undefined,
        to: filters.value.to || undefined,
    };

    if (report.value === 'shift_closing' || report.value === 'staff_performance') {
        if (filters.value.cashier_id) result.cashier_id = filters.value.cashier_id;
    }
    if (report.value === 'staff_performance' && filters.value.waiter_id) {
        result.waiter_id = filters.value.waiter_id;
    }
    if (report.value === 'shift_closing' && filters.value.status) {
        result.status = filters.value.status;
    }

    return result;
}

async function run() {
    if (!catalogue.value.length) return;

    loading.value = true;
    error.value = '';
    try {
        const res = await ReportSuiteApi.run(report.value, params());
        rows.value = res.data || [];
        columns.value = res.meta?.columns || [];
        totals.value = res.meta?.totals || {};
        kpis.value = res.meta?.kpis || [];
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not run that report.';
        rows.value = [];
        columns.value = [];
        totals.value = {};
        kpis.value = [];
    } finally {
        loading.value = false;
    }
}

async function pick(key) {
    report.value = key;
    await run();
}

async function download() {
    downloading.value = true;
    error.value = '';
    try {
        await ReportSuiteApi.download(report.value, params());
    } catch (e) {
        error.value = 'Could not export that report.';
    } finally {
        downloading.value = false;
    }
}

function cell(row, column) {
    const value = row[column.key];

    if (value === null || value === undefined || value === '') return '—';
    if (column.format === 'money') return format(value);
    if (column.format === 'percent') return Number(value).toFixed(2) + '%';

    return value;
}

const isTotalRow = (row) => row.kind === 'total';

const totalEntries = computed(() =>
    Object.entries(totals.value).filter(([, value]) => value !== null && typeof value !== 'object'),
);

const moneyTotals = new Set([
    'sales', 'net_sales', 'cogs', 'gross_profit', 'expected', 'counted', 'variance',
    'expected_cash', 'counted_cash', 'amount', 'tax', 'tendered', 'change',
    'cash_amount', 'non_cash_amount', 'taxable_sales', 'total_sales', 'total',
    'paid', 'unpaid', 'cash', 'payroll', 'sales_per_hour', 'discounts',
]);

function totalValue(key, value) {
    if (key.includes('pct')) return Number(value).toFixed(2) + '%';
    if (moneyTotals.has(key)) return format(value);
    return Number(value).toLocaleString('en-PK');
}

// Print / Save PDF export the selected report (components/print/ReportExportActions.vue).
const reportRoot = ref(null);
// The selected report's table (shared DataTable). Its columns come from the
// report; every cell is formatted by cell().
const tableColumns = computed(() => columns.value.map((column) => ({
    key: column.key,
    label: column.label,
    align: column.align === 'right' ? 'right' : 'left',
    value: (row) => cell(row, column),
    cellClass: [
        'whitespace-nowrap',
        column.align === 'right' ? 'tabular-nums' : '',
        column.key === firstColumnKey.value ? 'font-medium text-foreground' : '',
    ].join(' '),
})));

</script>

<template>
    <div ref="reportRoot" class="space-y-4">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Report suite</h1>
                <p class="text-sm text-muted-foreground">
                    Supporting reports for <span class="font-medium text-foreground">{{ activeBranchLabel }}</span> and the selected business dates
                </p>
            </div>
            <ReportExportActions
                :target="reportRoot"
                :title="current?.label || 'Report suite'"
                :description="current?.description || ''"
                kicker="Report suite"
                :section-title="current?.label || 'Report'"
                :filename="reportFilename(current?.label || 'report', filters.from, filters.to)"
                :disabled="loading || !rows.length"
            />
        </div>

        <KpiGrid v-if="visibleKpis.length" :cols="5">
            <KpiCard
                v-for="kpi in visibleKpis"
                :key="kpi.key"
                :label="kpi.label"
                :value="kpi.value"
                :sub="kpi.sub"
                :icon="kpi.icon"
                :tone="kpi.tone"
                :money="kpi.format === 'money'"
                :percent="kpi.format === 'percent'"
            />
        </KpiGrid>

        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive">{{ error }}</p>

        <div class="grid min-w-0 gap-4 lg:grid-cols-[15rem_minmax(0,1fr)] lg:items-start">
            <!-- Narrow, sticky navigator beside the selected report. -->
            <aside class="min-w-0 lg:sticky lg:top-4 lg:max-h-[calc(100vh-2rem)]">
                <div class="table-card overflow-hidden">
                    <div class="border-b px-3 py-2.5 font-semibold">Reports</div>
                    <div class="max-h-[calc(100vh-8rem)] overflow-y-auto p-1.5">
                        <button
                            v-for="item in catalogue"
                            :key="item.key"
                            type="button"
                            class="mb-0.5 w-full rounded-md px-2.5 py-2 text-left text-sm transition"
                            :class="report === item.key ? 'bg-primary/10 text-primary' : 'hover:bg-muted'"
                            :title="item.description"
                            @click="pick(item.key)"
                        >
                            <div class="font-medium leading-5">{{ item.label }}</div>
                            <div class="mt-0.5 text-xs leading-4 text-muted-foreground">{{ item.description }}</div>
                        </button>
                    </div>
                </div>
            </aside>

            <section class="min-w-0 space-y-3">
                <div class="table-card overflow-visible">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b px-3 py-2.5 sm:px-4">
                        <div class="flex min-w-0 items-center gap-2">
                            <FileBarChart class="size-4 shrink-0 text-primary" />
                            <div class="min-w-0">
                                <h2 class="truncate font-semibold text-foreground">{{ current?.label || 'Report' }}</h2>
                                <p class="truncate text-xs text-muted-foreground">{{ filters.from }} → {{ filters.to }}</p>
                            </div>
                        </div>
                        <button class="btn-outline !h-8 !px-2.5 text-xs" :disabled="downloading || !rows.length" @click="download">
                            <Loader2 v-if="downloading" class="size-3.5 animate-spin" /><Download v-else class="size-3.5" />
                            Export
                        </button>
                    </div>

                    <div class="px-3 pt-3 sm:px-4">
                        <FilterBar v-model="filters" :fields="fields" @change="run" />
                    </div>
                </div>

                <div>
                    <DataTable
                        :columns="tableColumns"
                        :rows="rows"
                        :loading="loading"
                        :page-size="0"
                        max-height="h-[min(60vh,36rem)] min-h-64"
                        :row-type="(row) => (isTotalRow(row) ? 'total' : undefined)"
                        :row-class="(row) => (isTotalRow(row) ? 'bg-muted/40 font-semibold' : '')"
                        item-label="rows"
                        empty="No data for this range."
                    >
                        <!-- Printed and PDF only: the screen lists these totals below the table. -->
                        <template v-if="totalEntries.length" #footer>
                            <tr v-for="[key, value] in totalEntries" :key="key" class="hidden" data-export-row="total">
                                <td :colspan="columns.length || 1">{{ key.replace(/_/g, ' ') }}: {{ totalValue(key, value) }}</td>
                            </tr>
                        </template>
                    </DataTable>

                    <div v-if="totalEntries.length" class="mt-2 flex flex-wrap gap-x-4 gap-y-1 rounded-lg border bg-muted/30 px-3 py-2.5 text-xs sm:px-4">
                        <span v-for="[key, value] in totalEntries" :key="key" class="text-muted-foreground">
                            {{ key.replace(/_/g, ' ') }}:
                            <span class="font-medium text-foreground">{{ totalValue(key, value) }}</span>
                        </span>
                    </div>
                </div>
            </section>
        </div>
    </div>
</template>
