<script setup>
import { computed, onMounted, ref } from 'vue';
import { Activity, Bike, ChefHat, Clock3, LayoutGrid, Loader2, RefreshCw, Timer, Users } from 'lucide-vue-next';
import { useAuthStore } from '@/stores/auth';
import { useMoney } from '@/composables/useMoney';
import { OperationsApi } from '@/lib/operations';
import { PricingApi, DISCOUNT_TYPES } from '@/lib/pricing';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import DataTable from '@/components/DataTable.vue';
import ReportExportActions from '@/components/print/ReportExportActions.vue';
import { reportFilename } from '@/lib/reportExport';
import { autoHideRef } from '@/lib/autoHide';

const auth = useAuthStore();
const { format: money } = useMoney();

const toIso = (date) => {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
};
const today = toIso(new Date());
const filters = ref({ from: today, to: today, order_type: '' });
const activeTab = ref(
    auth.can('reports.tables.view') ? 'tables'
        : auth.can('reports.delivery.view') ? 'delivery'
            : auth.can('reports.promotions.view') ? 'promotion' : 'kitchen',
);
const loading = ref(false);
const error = autoHideRef('');
const data = ref({});

const tabs = computed(() => [
    { key: 'tables', label: 'Tables', icon: LayoutGrid, permission: 'reports.tables.view', load: OperationsApi.tables },
    { key: 'delivery', label: 'Delivery & riders', icon: Bike, permission: 'reports.delivery.view', load: OperationsApi.delivery },
    { key: 'promotion', label: 'Promotions', icon: Activity, permission: 'reports.promotions.view', load: loadPromotion },
    { key: 'kitchen', label: 'Kitchen', icon: ChefHat, permission: 'reports.kitchen.view', load: OperationsApi.kitchen },
].filter((tab) => auth.can(tab.permission)));

const currentTab = computed(() => tabs.value.find((tab) => tab.key === activeTab.value) || tabs.value[0]);
const activeSubTab = ref('');
const subTabs = computed(() => {
    if (activeTab.value === 'tables') return [
        { key: 'summary', label: 'Summary' },
        { key: 'tables', label: 'By table' },
        { key: 'orders', label: 'Orders' },
    ];
    if (activeTab.value === 'delivery') return [
        { key: 'daily', label: 'Daily summary' },
        { key: 'deliveries', label: 'Deliveries' },
        { key: 'riders', label: 'Riders' },
        { key: 'zones', label: 'Zones' },
    ];
    if (activeTab.value === 'promotion') return [
        { key: 'rules', label: 'By promotion' },
        { key: 'sources', label: 'By discount source' },
    ];
    if (activeTab.value === 'kitchen') return [
        { key: 'hourly', label: 'Hourly summary' },
        { key: 'tickets', label: 'Tickets' },
        { key: 'stations', label: 'Stations' },
        { key: 'items', label: 'Menu items' },
    ];

    return [];
});
const summary = computed(() => data.value.summary || {});
const options = computed(() => data.value.options || {});

function resetSubTab() {
    activeSubTab.value = subTabs.value[0]?.key || '';
}

const selectOptions = (rows, labelKey = 'name') => (rows || []).map((row) => ({ value: row.id, label: row[labelKey] }));

const filterFields = computed(() => {
    const common = [
        { key: 'from', label: 'From', type: 'date', max: filters.value.to },
        { key: 'to', label: 'To', type: 'date', min: filters.value.from },
        {
            key: 'order_type', label: 'Order type', type: 'select', any: 'All order types', options: [
                { value: 'dine_in', label: 'Dine-in' },
                { value: 'takeaway', label: 'Takeaway' },
                { value: 'delivery', label: 'Delivery' },
                { value: 'self_order', label: 'Self-order' },
                { value: 'aggregator', label: 'Aggregator' },
            ],
        },
    ];
    const subTab = activeSubTab.value || subTabs.value[0]?.key;

    if (activeTab.value === 'tables') {
        if (subTab === 'summary') return [...common,
            { key: 'floor_id', label: 'Floor', type: 'select', options: selectOptions(options.value.floors), any: 'All floors' },
        ];

        return [...common,
            { key: 'floor_id', label: 'Floor', type: 'select', options: selectOptions(options.value.floors), any: 'All floors' },
            { key: 'table_id', label: 'Table', type: 'select', options: selectOptions(options.value.tables, 'number'), any: 'All tables' },
        ];
    }

    if (activeTab.value === 'delivery') {
        if (subTab === 'daily') return common;
        if (subTab === 'riders') return [...common,
            { key: 'rider_id', label: 'Rider', type: 'select', options: selectOptions(options.value.riders), any: 'All riders' },
        ];
        if (subTab === 'zones') return [...common,
            { key: 'delivery_zone_id', label: 'Zone', type: 'select', options: selectOptions(options.value.zones), any: 'All zones' },
        ];

        return [...common,
            { key: 'rider_id', label: 'Rider', type: 'select', options: selectOptions(options.value.riders), any: 'All riders' },
            { key: 'delivery_zone_id', label: 'Zone', type: 'select', options: selectOptions(options.value.zones), any: 'All zones' },
            { key: 'status', label: 'Status', type: 'select', options: [
                { value: 'pending', label: 'Pending' }, { value: 'assigned', label: 'Assigned' },
                { value: 'out', label: 'On the road' }, { value: 'delivered', label: 'Delivered' },
                { value: 'failed', label: 'Failed' },
            ], any: 'All statuses' },
        ];
    }

    if (activeTab.value === 'promotion') return common;

    if (subTab === 'hourly' || subTab === 'items') return common;
    if (subTab === 'stations') return [...common,
        { key: 'station_id', label: 'Station', type: 'select', options: selectOptions(options.value.stations), any: 'All stations' },
    ];

    return [...common,
        { key: 'station_id', label: 'Station', type: 'select', options: selectOptions(options.value.stations), any: 'All stations' },
        { key: 'status', label: 'Status', type: 'select', options: [
            { value: 'new', label: 'Waiting' }, { value: 'preparing', label: 'Preparing' },
            { value: 'bumped', label: 'Ready' }, { value: 'cancelled', label: 'Cancelled' },
        ], any: 'All statuses' },
    ];
});

const params = computed(() => Object.fromEntries(Object.entries(filters.value).filter(([, value]) => value !== '')));

const tableColumns = [
    { key: 'table', label: 'Table', sortable: true }, { key: 'floor', label: 'Floor', sortable: true },
    { key: 'orders', label: 'Orders', numeric: true, sortable: true }, { key: 'guests', label: 'Guests', numeric: true, sortable: true },
    { key: 'net_sales', label: 'Net sales', numeric: true, sortable: true }, { key: 'average_bill', label: 'Avg bill', numeric: true, sortable: true },
    { key: 'avg_minutes', label: 'Avg dining', numeric: true, sortable: true },
];
const floorColumns = [
    { key: 'floor', label: 'Floor', sortable: true }, { key: 'tables_used', label: 'Tables used', numeric: true, sortable: true },
    { key: 'orders', label: 'Orders', numeric: true, sortable: true }, { key: 'guests', label: 'Guests', numeric: true, sortable: true },
    { key: 'net_sales', label: 'Net sales', numeric: true, sortable: true }, { key: 'average_bill', label: 'Avg bill', numeric: true, sortable: true },
];
const tableDetailColumns = [
    { key: 'date_time', label: 'Closed', sortable: true }, { key: 'order_number', label: 'Order' }, { key: 'table', label: 'Table', sortable: true },
    { key: 'guests', label: 'Guests', numeric: true, sortable: true }, { key: 'duration_minutes', label: 'Dining time', numeric: true, sortable: true },
    { key: 'amount', label: 'Amount', numeric: true, sortable: true }, { key: 'staff', label: 'Waiter' },
];
const deliveryColumns = [
    { key: 'order_number', label: 'Order', sortable: true }, { key: 'date_time', label: 'Date / time', sortable: true },
    { key: 'zone', label: 'Zone', sortable: true }, { key: 'rider', label: 'Rider', sortable: true },
    { key: 'order_amount', label: 'Order amount', numeric: true, sortable: true }, { key: 'delivery_charge', label: 'Delivery charge', numeric: true, sortable: true }, { key: 'status', label: 'Status', sortable: true },
    { key: 'dispatched_at', label: 'Dispatched' }, { key: 'delivered_at', label: 'Delivered' }, { key: 'duration_minutes', label: 'Duration', numeric: true, sortable: true },
];
const riderColumns = [
    { key: 'rider', label: 'Rider', sortable: true }, { key: 'assigned', label: 'Assigned', numeric: true, sortable: true },
    { key: 'completed', label: 'Completed', numeric: true, sortable: true }, { key: 'failed', label: 'Failed', numeric: true, sortable: true },
    { key: 'average_minutes', label: 'Avg delivery', numeric: true, sortable: true }, { key: 'delivery_sales', label: 'Sales', numeric: true, sortable: true },
];
const zoneColumns = [
    { key: 'zone', label: 'Zone', sortable: true }, { key: 'orders', label: 'Orders', numeric: true, sortable: true },
    { key: 'completed', label: 'Completed', numeric: true, sortable: true }, { key: 'failed', label: 'Failed', numeric: true, sortable: true },
    { key: 'average_minutes', label: 'Avg delivery', numeric: true, sortable: true }, { key: 'net_sales', label: 'Net sales', numeric: true, sortable: true },
];
const dailyColumns = [
    { key: 'day', label: 'Date', sortable: true }, { key: 'orders', label: 'Orders', numeric: true, sortable: true },
    { key: 'completed', label: 'Completed', numeric: true, sortable: true }, { key: 'sales', label: 'Sales', numeric: true, sortable: true },
];
const ticketColumns = [
    { key: 'ticket', label: 'Ticket', sortable: true }, { key: 'received_at', label: 'Received', sortable: true },
    { key: 'started_at', label: 'Started' }, { key: 'ready_at', label: 'Ready' }, { key: 'prep_seconds', label: 'Prep time', numeric: true, sortable: true },
    { key: 'station', label: 'Station', sortable: true }, { key: 'status', label: 'Status', sortable: true }, { key: 'items', label: 'Items', numeric: true, sortable: true },
];
const stationColumns = [
    { key: 'station', label: 'Station', sortable: true }, { key: 'tickets', label: 'Tickets', numeric: true, sortable: true },
    { key: 'items', label: 'Items', numeric: true, sortable: true }, { key: 'completed', label: 'Ready', numeric: true, sortable: true },
    { key: 'average_seconds', label: 'Average prep', numeric: true, sortable: true }, { key: 'longest_seconds', label: 'Longest prep', numeric: true, sortable: true },
];
const itemColumns = [
    { key: 'menu_item', label: 'Menu item', sortable: true }, { key: 'quantity_prepared', label: 'Qty', numeric: true, sortable: true },
    { key: 'average_seconds', label: 'Average prep', numeric: true, sortable: true }, { key: 'fastest_seconds', label: 'Fastest', numeric: true, sortable: true },
    { key: 'longest_seconds', label: 'Longest', numeric: true, sortable: true },
];
const hourlyColumns = [
    { key: 'hour', label: 'Hour', sortable: true }, { key: 'tickets', label: 'Tickets', numeric: true, sortable: true },
    { key: 'items', label: 'Items', numeric: true, sortable: true }, { key: 'average_seconds', label: 'Average prep', numeric: true, sortable: true },
];
const promotionColumns = [
    { key: 'rule', label: 'Rule', sortable: true }, { key: 'orders', label: 'Orders', numeric: true, sortable: true },
    { key: 'lines', label: 'Lines', numeric: true, sortable: true }, { key: 'quantity', label: 'Qty', numeric: true, sortable: true },
    { key: 'giveaway', label: 'Given away', numeric: true, sortable: true }, { key: 'revenue', label: 'Revenue', numeric: true, sortable: true },
    { key: 'margin', label: 'Margin', numeric: true, sortable: true }, { key: 'margin_pct', label: 'Margin %', numeric: true, sortable: true },
];
const promotionSourceColumns = [
    { key: 'source', label: 'Source', sortable: true }, { key: 'lines', label: 'Lines', numeric: true, sortable: true },
    { key: 'quantity', label: 'Qty', numeric: true, sortable: true }, { key: 'discount', label: 'Given away', numeric: true, sortable: true },
    { key: 'revenue', label: 'Revenue', numeric: true, sortable: true },
];

const labelDate = (value) => value ? value.replace(/^\d{4}-/, '').replace(/-/g, '/') : '—';
const stamp = (value) => value ? value.slice(0, 16).replace('T', ' ') : '—';
const duration = (secondsOrMinutes, seconds = true) => {
    if (secondsOrMinutes === null || secondsOrMinutes === undefined) return '—';
    const total = seconds ? Number(secondsOrMinutes) : Number(secondsOrMinutes) * 60;
    const minutes = Math.floor(total / 60);
    const remainder = total % 60;
    return minutes ? `${minutes}m ${String(remainder).padStart(2, '0')}s` : `${remainder}s`;
};
const statusLabel = (status) => ({ pending: 'Pending', assigned: 'Assigned', out: 'On the road', delivered: 'Delivered', failed: 'Failed', new: 'Waiting', preparing: 'Preparing', bumped: 'Ready', cancelled: 'Cancelled' }[status] || status || '—');
const statusClass = (status) => ({ delivered: 'badge-success', bumped: 'badge-success', failed: 'badge-danger', cancelled: 'badge-danger', out: 'badge-warning', assigned: 'badge-warning', preparing: 'badge-outline', new: 'badge-warning' }[status] || 'badge-outline');
const promotion = computed(() => data.value.promotion || { uptake: { data: [], meta: {} }, sources: { data: [], meta: {} } });
const promotionSourceRows = computed(() => promotion.value.sources?.data || []);

const kpis = computed(() => {
    if (activeTab.value === 'tables') return [
        { label: 'Dine-in sales', value: summary.value.dine_in_sales, money: true, icon: LayoutGrid, tone: 'brand', sub: 'completed table orders' },
        { label: 'Dine-in orders', value: summary.value.dine_in_orders, icon: Activity, tone: 'info', sub: 'completed orders' },
        { label: 'Average table bill', value: summary.value.average_table_bill, money: true, icon: Users, tone: 'success', sub: 'per order' },
        { label: 'Average dining time', value: duration(summary.value.average_dining_minutes, false), icon: Clock3, tone: 'warning', sub: 'seated to closed' },
        { label: 'Tables used', value: summary.value.tables_used, icon: LayoutGrid, tone: 'primary', sub: `${summary.value.guests_served || 0} guests served` },
    ];
    if (activeTab.value === 'delivery') return [
        { label: 'Delivery sales', value: summary.value.delivery_sales, money: true, icon: Bike, tone: 'brand', sub: 'completed deliveries' },
        { label: 'Delivery orders', value: summary.value.delivery_orders, icon: Activity, tone: 'info', sub: 'runs in range' },
        { label: 'Completed deliveries', value: summary.value.completed_deliveries, icon: Bike, tone: 'success', sub: 'delivered' },
        { label: 'Failed deliveries', value: summary.value.failed_deliveries, icon: Activity, tone: 'danger', sub: 'failed runs' },
        { label: 'Average delivery time', value: duration(summary.value.average_delivery_minutes, false), icon: Clock3, tone: 'warning', sub: 'dispatched to delivered' },
    ];
    if (activeTab.value === 'promotion') {
        const meta = promotion.value.uptake?.meta || {};
        return [
            { label: 'Promo uptake', value: meta.uptake_pct == null ? '—' : `${Number(meta.uptake_pct).toFixed(2)}%`, icon: Activity, tone: 'brand', sub: `${meta.promoted_lines || 0} of ${meta.total_lines || 0} lines` },
            { label: 'Given away', value: meta.giveaway || 0, money: true, icon: Activity, tone: 'warning', sub: `across ${meta.orders || 0} orders` },
            { label: 'Promo margin', value: meta.margin || 0, money: true, icon: Activity, tone: 'success', sub: `on ${money(meta.revenue || 0)} revenue` },
            { label: 'Total discount', value: promotion.value.sources?.meta?.total_discount || 0, money: true, icon: Activity, tone: 'info', sub: 'line + order level' },
            { label: 'Promotion rules', value: (promotion.value.uptake?.data || []).length, icon: Activity, tone: 'primary', sub: 'used in range' },
        ];
    }
    return [
        { label: 'Kitchen tickets', value: summary.value.tickets, icon: ChefHat, tone: 'brand', sub: 'fired in range' },
        { label: 'Items prepared', value: summary.value.items_prepared, icon: Activity, tone: 'info', sub: 'ticket quantities' },
        { label: 'Average prep time', value: duration(summary.value.average_prep_seconds), icon: Timer, tone: 'success', sub: 'started or fired to ready' },
        { label: 'Longest prep time', value: duration(summary.value.longest_prep_seconds), icon: Clock3, tone: 'danger', sub: 'ready tickets' },
        { label: 'Active stations', value: summary.value.active_stations, icon: ChefHat, tone: 'primary', sub: 'with tickets in range' },
    ];
});

function clearTabFilters() {
    filters.value = { ...filters.value, floor_id: '', table_id: '', rider_id: '', delivery_zone_id: '', station_id: '', status: '' };
}

function clearSubTabFilters() {
    const allowed = new Set(filterFields.value.map((field) => field.key));
    const keys = ['floor_id', 'table_id', 'rider_id', 'delivery_zone_id', 'station_id', 'status'];
    filters.value = {
        ...filters.value,
        ...Object.fromEntries(keys.filter((key) => !allowed.has(key)).map((key) => [key, ''])),
    };
}

async function load() {
    if (!currentTab.value) return;
    loading.value = true;
    error.value = '';
    try {
        data.value = await currentTab.value.load(params.value);
    } catch (e) {
        error.value = e?.response?.data?.message || 'The operations report could not be loaded.';
        data.value = {};
    } finally {
        loading.value = false;
    }
}

async function loadPromotion(query) {
    const [uptake, sources] = await Promise.all([
        PricingApi.promotionUptake(query),
        PricingApi.discountsBySource(query),
    ]);

    return { promotion: { uptake, sources } };
}

async function chooseTab(key) {
    activeTab.value = key;
    resetSubTab();
    clearTabFilters();
    await load();
}

async function chooseSubTab(key) {
    activeSubTab.value = key;
    clearSubTabFilters();
    await load();
}

onMounted(async () => {
    activeTab.value = tabs.value[0]?.key || '';
    resetSubTab();
    await load();
});

// Print / Save PDF export the tab on screen (components/print/ReportExportActions.vue).
const reportRoot = ref(null);
// The picker offers this tab's sub-reports. Switching for an export keeps the
// filters the user set, unlike clicking a sub-tab, which clears its own.
async function selectSubTabForExport(key) {
    activeSubTab.value = key;
    await load();
}
const exportSectionTitle = computed(() => [currentTab.value?.label, subTabs.value.find((item) => item.key === activeSubTab.value)?.label].filter(Boolean).join(' · '));
</script>

<template>
    <div ref="reportRoot">
        <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Operations report</h1>
                <p class="text-sm text-muted-foreground">Tables, delivery, kitchen and promotion performance in one view</p>
            </div>
            <div class="flex flex-wrap items-start gap-2">
                <button class="btn-outline" :disabled="loading" @click="load">
                    <Loader2 v-if="loading" class="size-4 animate-spin" />
                    <RefreshCw v-else class="size-4" />
                    Refresh
                </button>
                <ReportExportActions
                    :target="reportRoot"
                    title="Operations report"
                    description="Tables, delivery, kitchen and promotion performance in one view"
                    kicker="Operations report"
                    :section-title="exportSectionTitle"
                    :reports="subTabs"
                    :active-report="activeSubTab"
                    :select-report="selectSubTabForExport"
                    :filename="reportFilename('operations-report', filters.from, filters.to)"
                    :disabled="loading"
                />
            </div>
        </div>

        <!-- Operations hierarchy: headline numbers, report tab, then filters. -->
        <KpiGrid v-if="currentTab" :cols="5">
            <KpiCard v-for="kpi in kpis" :key="kpi.label" v-bind="kpi" :loading="loading" />
        </KpiGrid>

        <div v-if="tabs.length" class="mb-4 flex gap-1 overflow-x-auto border-b pb-px">
            <button v-for="tab in tabs" :key="tab.key" class="tab shrink-0" :class="activeTab === tab.key ? 'tab-active' : ''" @click="chooseTab(tab.key)">
                <component :is="tab.icon" class="size-4" /> {{ tab.label }}
            </button>
        </div>

        <FilterBar
            v-if="currentTab"
            v-model="filters"
            :fields="filterFields"
            label-position="top"
            @change="load"
        />

        <div v-if="subTabs.length" class="mb-5 mt-4 flex gap-1 overflow-x-auto border-b pb-px">
            <button
                v-for="subTab in subTabs"
                :key="subTab.key"
                class="tab shrink-0"
                :class="activeSubTab === subTab.key ? 'tab-active' : ''"
                @click="chooseSubTab(subTab.key)"
            >
                {{ subTab.label }}
            </button>
        </div>

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive">{{ error }}</p>

        <template v-if="activeTab === 'tables'">
            <template v-if="activeSubTab === 'summary'">
                <div class="card mb-6">
                    <div class="mb-3"><h2 class="font-semibold">Current table status</h2><p class="text-xs text-muted-foreground">Live status, independent of the report date</p></div>
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <div v-for="state in ['free', 'seated', 'ordered', 'billed']" :key="state" class="rounded-lg bg-muted/50 p-3"><p class="text-xs capitalize text-muted-foreground">{{ state === 'billed' ? 'Paid' : state }}</p><p class="mt-1 text-xl font-semibold">{{ data.status?.[state] ?? 0 }}</p></div>
                    </div>
                </div>
                <h2 class="mb-3 font-semibold">Floor summary</h2>
                <DataTable :columns="floorColumns" :rows="data.floors || []" :loading="loading" row-key="floor" :page-size="25" item-label="floors" empty="No floor summary for this period."><template #cell-net_sales="{ row }">{{ money(row.net_sales) }}</template><template #cell-average_bill="{ row }">{{ money(row.average_bill) }}</template></DataTable>
            </template>
            <template v-else-if="activeSubTab === 'tables'">
                <h2 class="mb-3 font-semibold">Table performance</h2>
                <DataTable :columns="tableColumns" :rows="data.tables || []" :loading="loading" row-key="dining_table_id" :page-size="25" item-label="tables" empty="No table activity for this period.">
                    <template #cell-table="{ row }"><span class="font-medium">{{ row.table }}</span></template>
                    <template #cell-net_sales="{ row }">{{ money(row.net_sales) }}</template><template #cell-average_bill="{ row }">{{ money(row.average_bill) }}</template><template #cell-avg_minutes="{ row }">{{ duration(row.avg_minutes, false) }}</template>
                </DataTable>
            </template>
            <template v-else>
                <h2 class="mb-3 font-semibold">Table orders</h2>
                <DataTable :columns="tableDetailColumns" :rows="data.details || []" :loading="loading" :page-size="25" item-label="orders" empty="No table orders for this period."><template #cell-date_time="{ row }">{{ stamp(row.date_time) }}</template><template #cell-duration_minutes="{ row }">{{ duration(row.duration_minutes, false) }}</template><template #cell-amount="{ row }">{{ money(row.amount) }}</template></DataTable>
            </template>
        </template>

        <template v-else-if="activeTab === 'delivery'">
            <template v-if="activeSubTab === 'daily'">
                <h2 class="mb-3 font-semibold">Daily delivery summary</h2>
                <DataTable :columns="dailyColumns" :rows="data.daily || []" :loading="loading" row-key="day" :page-size="25" item-label="days" empty="No delivery activity for this period."><template #cell-day="{ row }">{{ labelDate(row.day) }}</template><template #cell-sales="{ row }">{{ money(row.sales) }}</template></DataTable>
            </template>
            <template v-else-if="activeSubTab === 'deliveries'">
                <h2 class="mb-3 font-semibold">Deliveries</h2>
                <DataTable :columns="deliveryColumns" :rows="data.orders || []" :loading="loading" :page-size="25" item-label="deliveries" empty="No delivery activity for this period."><template #cell-order_number="{ row }"><span class="font-medium">#{{ row.order_number || row.id }}</span></template><template #cell-date_time="{ row }">{{ stamp(row.date_time) }}</template><template #cell-order_amount="{ row }">{{ money(row.order_amount) }}</template><template #cell-delivery_charge="{ row }">{{ money(row.delivery_charge) }}</template><template #cell-status="{ row }"><span :class="statusClass(row.status)">{{ statusLabel(row.status) }}</span></template><template #cell-dispatched_at="{ row }">{{ stamp(row.dispatched_at) }}</template><template #cell-delivered_at="{ row }">{{ stamp(row.delivered_at) }}</template><template #cell-duration_minutes="{ row }">{{ duration(row.duration_minutes, false) }}</template></DataTable>
            </template>
            <template v-else-if="activeSubTab === 'riders'">
                <h2 class="mb-3 font-semibold">Rider performance</h2>
                <DataTable :columns="riderColumns" :rows="data.riders || []" :loading="loading" :page-size="25" item-label="riders" empty="No rider activity for this period."><template #cell-average_minutes="{ row }">{{ duration(row.average_minutes, false) }}</template><template #cell-delivery_sales="{ row }">{{ money(row.delivery_sales) }}</template></DataTable>
            </template>
            <template v-else>
                <h2 class="mb-3 font-semibold">Zone performance</h2>
                <DataTable :columns="zoneColumns" :rows="data.zones || []" :loading="loading" :page-size="25" item-label="zones" empty="No delivery zones for this period."><template #cell-average_minutes="{ row }">{{ duration(row.average_minutes, false) }}</template><template #cell-net_sales="{ row }">{{ money(row.net_sales) }}</template></DataTable>
            </template>
        </template>

        <template v-else-if="activeTab === 'promotion'">
            <template v-if="activeSubTab === 'rules'">
                <h2 class="mb-3 font-semibold">Promotion performance</h2>
            <DataTable :columns="promotionColumns" :rows="promotion.uptake?.data || []" :loading="loading" :page-size="25" row-key="price_rule_id" item-label="rules" empty="No promoted sales for this period.">
                <template #cell-rule="{ row }"><span class="font-medium">{{ row.rule }}</span><span class="block text-xs text-muted-foreground">{{ DISCOUNT_TYPES[row.discount_type] || row.discount_type || 'Promotion rule' }}</span></template>
                <template #cell-giveaway="{ row }"><span :class="row.giveaway ? 'font-medium text-amber-600' : 'text-muted-foreground'">{{ row.giveaway ? money(row.giveaway) : '—' }}</span></template>
                <template #cell-revenue="{ row }">{{ money(row.revenue) }}</template><template #cell-margin="{ row }"><span :class="row.margin < 0 ? 'text-destructive' : 'font-medium'">{{ money(row.margin) }}</span></template><template #cell-margin_pct="{ row }">{{ row.margin_pct == null ? '—' : `${Number(row.margin_pct).toFixed(2)}%` }}</template>
            </DataTable>
            </template>
            <template v-else>
            <h2 class="mb-3 font-semibold">Discount source</h2>
            <DataTable :columns="promotionSourceColumns" :rows="promotionSourceRows" :loading="loading" :page-size="25" row-key="source" item-label="sources" empty="No discounts for this period.">
                <template #cell-source="{ row }"><span class="font-medium">{{ row.source === 'order_level' ? 'Whole-order discount' : (row.source || 'Unknown') }}</span></template>
                <template #cell-lines="{ row }">{{ row.lines == null ? '—' : row.lines }}</template><template #cell-quantity="{ row }">{{ row.quantity == null ? '—' : row.quantity }}</template><template #cell-discount="{ row }">{{ money(row.discount) }}</template><template #cell-revenue="{ row }">{{ row.revenue == null ? '—' : money(row.revenue) }}</template>
            </DataTable>
            <p class="mt-2 text-xs text-muted-foreground">Line discounts are grouped by source. Whole-order discounts are shown separately because they are stored on the order, not on an item line.</p>
            </template>
        </template>

        <template v-else-if="activeTab === 'kitchen'">
            <template v-if="activeSubTab === 'hourly'">
                <h2 class="mb-3 font-semibold">Hourly kitchen summary</h2>
                <DataTable :columns="hourlyColumns" :rows="data.hourly || []" :loading="loading" row-key="hour" :page-size="25" item-label="hours" empty="No kitchen tickets for this period."><template #cell-average_seconds="{ row }">{{ duration(row.average_seconds) }}</template></DataTable>
            </template>
            <template v-else-if="activeSubTab === 'tickets'">
                <h2 class="mb-3 font-semibold">Kitchen tickets</h2>
            <DataTable :columns="ticketColumns" :rows="data.tickets || []" :loading="loading" :page-size="25" item-label="tickets" empty="No kitchen tickets for this period."><template #cell-ticket="{ row }"><span class="font-medium">{{ row.ticket }}</span></template><template #cell-received_at="{ row }">{{ stamp(row.received_at) }}</template><template #cell-started_at="{ row }">{{ stamp(row.started_at) }}</template><template #cell-ready_at="{ row }">{{ stamp(row.ready_at) }}</template><template #cell-prep_seconds="{ row }">{{ duration(row.prep_seconds) }}</template><template #cell-status="{ row }"><span :class="statusClass(row.status)">{{ statusLabel(row.status) }}</span></template></DataTable>
            <p class="mt-2 text-xs text-muted-foreground">Prep time is measured from the kitchen start time, or ticket fire time when it was never started, to ready. Delayed tickets are not shown because no preparation target is configured.</p>
            </template>
            <template v-else-if="activeSubTab === 'stations'">
            <h2 class="mb-3 font-semibold">Station performance</h2>
            <DataTable :columns="stationColumns" :rows="data.stations || []" :loading="loading" :page-size="25" item-label="stations" empty="No station activity for this period."><template #cell-average_seconds="{ row }">{{ duration(row.average_seconds) }}</template><template #cell-longest_seconds="{ row }">{{ duration(row.longest_seconds) }}</template></DataTable>
            </template>
            <template v-else>
            <h2 class="mb-3 font-semibold">Menu item preparation</h2>
            <DataTable :columns="itemColumns" :rows="data.items || []" :loading="loading" :page-size="25" item-label="items" empty="No item-level prep timestamps for this period."><template #cell-average_seconds="{ row }">{{ duration(row.average_seconds) }}</template><template #cell-fastest_seconds="{ row }">{{ duration(row.fastest_seconds) }}</template><template #cell-longest_seconds="{ row }">{{ duration(row.longest_seconds) }}</template></DataTable>
            </template>
        </template>

        <p v-if="!tabs.length" class="rounded-lg border border-dashed p-8 text-center text-sm text-muted-foreground">You do not have access to any operations report.</p>
    </div>
</template>
