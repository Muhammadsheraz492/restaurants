<script setup>
import { localToday } from '@/lib/dates';
import { computed, onMounted, ref } from 'vue';
import { OrderingApi } from '@/lib/ordering';
import { useMoney } from '@/composables/useMoney';
import { columnWidths, readableDate as paperDate, reportFilename, sizeKpis } from '@/lib/reportExport';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import ReportExportActions from '@/components/print/ReportExportActions.vue';
import {
    BadgeDollarSign, BarChart3, CirclePercent, CreditCard,
 Receipt, ShoppingCart, Store, Users, Utensils,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const { format } = useMoney();
const today = localToday();
const filters = ref({ from: today, to: today });
const report = ref('overview');
const loading = ref(false);
const error = autoHideRef('');
const totals = ref({ orders: 0, gross_sales: 0, discount: 0, net_sales: 0, tax: 0, total: 0 });
const rows = ref({ overview: [], menuItem: [], category: [], customer: [], channel: [], paymentMethod: [], discounts: [], voids: [] });

const fields = computed(() => [
    { key: 'from', type: 'date', label: 'From', max: filters.value.to || today },
    { key: 'to', type: 'date', label: 'To', min: filters.value.from || '', max: today },
]);

const tabs = [
    { key: 'overview', label: 'Overview' },
    { key: 'menuItem', label: 'By menu item sale' },
    { key: 'category', label: 'By category' },
    { key: 'customer', label: 'By customer' },
    { key: 'channel', label: 'By channel' },
    { key: 'paymentMethod', label: 'By payment method' },
    { key: 'discounts', label: 'Discounts by cashier' },
    { key: 'voids', label: 'Voids by cashier' },
];

const configs = {
    overview: { title: 'Sales overview', description: 'Daily sales totals for the selected business period.', key: 'day', itemLabel: 'days', empty: 'No completed sales for this period.', columns: [
        { key: 'day', label: 'Date' }, { key: 'orders', label: 'Orders', numeric: true }, { key: 'gross_sales', label: 'Gross sales', numeric: true },
        { key: 'discount', label: 'Discount', numeric: true }, { key: 'net_sales', label: 'Net sales', numeric: true }, { key: 'tax', label: 'Tax added', numeric: true },
        { key: 'delivery_fees', label: 'Delivery fee', numeric: true }, { key: 'rounding', label: 'Rounding', numeric: true },
        { key: 'total', label: 'Total', numeric: true }, { key: 'average_order', label: 'Avg order', numeric: true },
    ] },
    menuItem: { title: 'Sales by menu item', description: 'Qty, revenue, food cost, and profit by menu item.', key: 'menu_item_id', itemLabel: 'menu items', empty: 'No menu item sales for this period.', columns: [
        { key: 'menu_item', label: 'Menu item' }, { key: 'category', label: 'Category' }, { key: 'quantity_sold', label: 'Qty sold', numeric: true },
        { key: 'gross_sales', label: 'Gross sales', numeric: true }, { key: 'discount', label: 'Discount', numeric: true }, { key: 'net_sales', label: 'Net sales', numeric: true },
        { key: 'food_cost', label: 'Food cost', numeric: true }, { key: 'profit', label: 'Profit', numeric: true },
    ] },
    category: { title: 'Sales by category', description: 'Sales volume and profit grouped by menu category.', key: 'category_id', itemLabel: 'categories', empty: 'No category sales for this period.', columns: [
        { key: 'category', label: 'Category' }, { key: 'menu_items', label: 'Menu items', numeric: true }, { key: 'quantity_sold', label: 'Qty sold', numeric: true },
        { key: 'gross_sales', label: 'Gross sales', numeric: true }, { key: 'discount', label: 'Discount', numeric: true }, { key: 'net_sales', label: 'Net sales', numeric: true },
        { key: 'food_cost', label: 'Food cost', numeric: true }, { key: 'profit', label: 'Profit', numeric: true },
    ] },
    customer: { title: 'Sales by customer', description: 'Customer purchasing activity and average order value.', key: 'customer_id', itemLabel: 'customers', empty: 'No customer sales for this period.', columns: [
        { key: 'customer', label: 'Customer' }, { key: 'phone', label: 'Phone' }, { key: 'transactions', label: 'Transactions', numeric: true },
        { key: 'total_sales', label: 'Total sales', numeric: true }, { key: 'average_order', label: 'Avg order', numeric: true },
    ] },
    channel: { title: 'Sales by channel', description: 'Compare dine-in, takeaway, delivery, and self-order sales.', key: 'channel_code', itemLabel: 'channels', empty: 'No channel sales for this period.', columns: [
        { key: 'channel', label: 'Channel' }, { key: 'orders', label: 'Orders', numeric: true }, { key: 'total_sales', label: 'Total sales', numeric: true },
        { key: 'average_order', label: 'Avg order', numeric: true },
    ] },
    paymentMethod: { title: 'Sales by payment method', description: 'Tender count, amount, tax, and average payment by method.', key: 'payment_method_id', itemLabel: 'payment methods', empty: 'No payments for this period.', columns: [
        { key: 'method', label: 'Payment method' }, { key: 'payments', label: 'Payments', numeric: true }, { key: 'amount', label: 'Amount', numeric: true },
        { key: 'tax', label: 'Tax', numeric: true }, { key: 'average_payment', label: 'Avg payment', numeric: true },
    ] },
    discounts: { title: 'Discounts by cashier', description: 'Discounts granted on completed orders in the selected period.', key: 'cashier_id', itemLabel: 'cashiers', empty: 'No discounts for this period.', columns: [
        { key: 'cashier', label: 'Cashier' }, { key: 'orders', label: 'Orders', numeric: true }, { key: 'discount', label: 'Discount given', numeric: true },
    ] },
    voids: { title: 'Voids by cashier', description: 'Manager-approved order and line voids recorded in the selected period.', key: (row) => `${row.cashier_id}-${row.action}`, itemLabel: 'void records', empty: 'No voids for this period.', columns: [
        { key: 'cashier', label: 'Cashier' }, { key: 'action', label: 'Action' }, { key: 'count', label: 'Count', numeric: true },
    ] },
};

const current = computed(() => configs[report.value]);
const currentRows = computed(() => rows.value[report.value] || []);
const sum = (field) => currentRows.value.reduce((total, row) => total + Number(row[field] || 0), 0);
const average = (total, count) => count ? Math.round(total / count) : 0;
const topRow = (field) => [...currentRows.value].sort((a, b) => Number(b[field] || 0) - Number(a[field] || 0))[0];
const number = (value) => Number(value || 0).toLocaleString('en-PK');

const moneyFields = new Set([
    'gross_sales', 'discount', 'net_sales', 'tax', 'tax_included', 'delivery_fees', 'rounding', 'total',
    'average_order', 'food_cost', 'profit', 'total_sales', 'amount', 'average_payment',
]);
const countFields = new Set(['orders', 'quantity_sold', 'menu_items', 'transactions', 'payments', 'count']);

function printCell(row, column) {
    const value = row[column.key];
    if (value === null || value === undefined || value === '') return '-';
    if (moneyFields.has(column.key)) return format(value);
    if (countFields.has(column.key)) return number(value);
    if (column.key === 'day') return readableDate(value);
    if (column.key === 'action') return actionLabel(value);

    return value;
}

/** "05 Oct 2026", like every printed report. */
function readableDate(value) {
    return paperDate(value) || 'Any date';
}

const averageTotalFields = new Set(['average_order', 'average_payment']);

function sumRows(reportRows, field) {
    return reportRows.reduce((total, row) => total + Number(row[field] || 0), 0);
}

function aggregateValue(column, reportKey = report.value, reportRows = currentRows.value) {
    if (averageTotalFields.has(column.key)) {
        const denominator = reportKey === 'paymentMethod'
            ? sumRows(reportRows, 'payments')
            : reportKey === 'customer'
                ? sumRows(reportRows, 'transactions')
                : reportKey === 'channel'
                    ? sumRows(reportRows, 'orders')
                    : reportKey === 'overview'
                        ? totals.value.orders
                        : 0;
        const numerator = reportKey === 'overview'
            ? totals.value.net_sales
            : sumRows(reportRows, column.key === 'average_payment' ? 'amount' : 'total_sales');

        return denominator ? Math.round(Number(numerator || 0) / denominator) : 0;
    }

    if (reportKey === 'overview' && Object.prototype.hasOwnProperty.call(totals.value, column.key)) {
        return Number(totals.value[column.key] || 0);
    }

    return sumRows(reportRows, column.key);
}

function printTotalValue(column, reportKey = report.value, reportRows = currentRows.value) {
    const value = aggregateValue(column, reportKey, reportRows);

    return moneyFields.has(column.key) ? format(value) : number(value);
}


function printSummaryCards(reportKey, reportRows) {
    if (reportKey === report.value) return summaryCards.value;

    return configs[reportKey].columns
        .filter((column) => column.numeric)
        .slice(0, 5)
        .map((column) => ({
            label: column.label,
            value: aggregateValue(column, reportKey, reportRows),
            money: moneyFields.has(column.key),
        }));
}

const summaryCards = computed(() => {
    const overview = totals.value;
    const itemSales = sum('net_sales');
    const itemCost = sum('food_cost');
    const itemQuantity = sum('quantity_sold');
    const itemProfit = sum('profit');
    const customerSales = sum('total_sales');
    const customerTransactions = sum('transactions');
    const channelSales = sum('total_sales');
    const channelOrders = sum('orders');
    const payments = sum('payments');
    const paymentAmount = sum('amount');
    const discount = sum('discount');
    const voidCount = sum('count');
    const orderVoids = currentRows.value
        .filter((row) => row.action === 'void_order')
        .reduce((total, row) => total + Number(row.count || 0), 0);
    const lineVoids = currentRows.value
        .filter((row) => row.action === 'void_line')
        .reduce((total, row) => total + Number(row.count || 0), 0);

    switch (report.value) {
        case 'menuItem':
            return [
                { label: 'Menu item sales', value: itemSales, money: true, icon: BadgeDollarSign, tone: 'success' },
                { label: 'Items sold', value: itemQuantity, icon: Utensils, tone: 'brand' },
                { label: 'Food cost', value: itemCost, money: true, icon: Receipt, tone: 'warning' },
                { label: 'Profit', value: itemProfit, money: true, icon: BarChart3, tone: itemProfit < 0 ? 'danger' : 'success' },
                { label: 'Menu items', value: currentRows.value.length, icon: ShoppingCart },
            ];
        case 'category':
            return [
                { label: 'Category sales', value: itemSales, money: true, icon: BadgeDollarSign, tone: 'success' },
                { label: 'Items sold', value: itemQuantity, icon: Utensils, tone: 'brand' },
                { label: 'Food cost', value: itemCost, money: true, icon: Receipt, tone: 'warning' },
                { label: 'Profit', value: itemProfit, money: true, icon: BarChart3, tone: itemProfit < 0 ? 'danger' : 'success' },
                { label: 'Categories', value: currentRows.value.length, icon: ShoppingCart },
            ];
        case 'customer': {
            const top = topRow('total_sales');
            return [
                { label: 'Customer sales', value: customerSales, money: true, icon: BadgeDollarSign, tone: 'success' },
                { label: 'Transactions', value: customerTransactions, icon: Receipt, tone: 'brand' },
                { label: 'Customers', value: currentRows.value.length, icon: Users },
                { label: 'Avg order', value: average(customerSales, customerTransactions), money: true, icon: ShoppingCart },
                { label: 'Top customer', value: top?.customer || '—', sub: top ? format(top.total_sales) : '', icon: Users, tone: 'brand' },
            ];
        }
        case 'channel': {
            const top = topRow('total_sales');
            return [
                { label: 'Channel sales', value: channelSales, money: true, icon: BadgeDollarSign, tone: 'success' },
                { label: 'Orders', value: channelOrders, icon: Receipt, tone: 'brand' },
                { label: 'Channels', value: currentRows.value.length, icon: Store },
                { label: 'Avg order', value: average(channelSales, channelOrders), money: true, icon: ShoppingCart },
                { label: 'Best channel', value: top?.channel || '—', sub: top ? format(top.total_sales) : '', icon: Store, tone: 'brand' },
            ];
        }
        case 'paymentMethod': {
            const top = topRow('amount');
            return [
                { label: 'Amount collected', value: paymentAmount, money: true, icon: BadgeDollarSign, tone: 'success' },
                { label: 'Payments', value: payments, icon: CreditCard, tone: 'brand' },
                { label: 'Payment methods', value: currentRows.value.length, icon: CreditCard },
                { label: 'Tax collected', value: sum('tax'), money: true, icon: Receipt, tone: 'warning' },
                { label: 'Top method', value: top?.method || '—', sub: top ? format(top.amount) : '', icon: CreditCard, tone: 'brand' },
            ];
        }
        case 'discounts': {
            const top = topRow('discount');
            return [
                { label: 'Discount given', value: discount, money: true, icon: CirclePercent, tone: 'warning' },
                { label: 'Discounted orders', value: sum('orders'), icon: Receipt, tone: 'brand' },
                { label: 'Cashiers', value: currentRows.value.length, icon: Users },
                { label: 'Avg discount', value: average(discount, sum('orders')), money: true, icon: CirclePercent },
                { label: 'Largest discount', value: top?.cashier || '—', sub: top ? format(top.discount) : '', icon: CirclePercent, tone: 'warning' },
            ];
        }
        case 'voids': {
            const top = topRow('count');
            return [
                { label: 'Total voids', value: voidCount, icon: CirclePercent, tone: 'danger' },
                { label: 'Order voids', value: orderVoids, icon: Receipt, tone: 'danger' },
                { label: 'Line voids', value: lineVoids, icon: Utensils, tone: 'danger' },
                { label: 'Cashiers', value: new Set(currentRows.value.map((row) => row.cashier_id)).size, icon: Users },
                { label: 'Most voids', value: top?.cashier || '—', sub: top ? number(top.count) : '', icon: Users, tone: 'danger' },
            ];
        }
        default:
            return [
                { label: 'Total sales', value: overview.total, money: true, icon: BadgeDollarSign, tone: 'success' },
                { label: 'Net sales', value: overview.net_sales, money: true, icon: BarChart3, tone: 'brand' },
                { label: 'Completed orders', value: overview.orders, icon: ShoppingCart },
                { label: 'Average order', value: average(overview.net_sales, overview.orders), money: true, icon: Receipt },
                { label: 'Discounts', value: overview.discount, money: true, icon: CirclePercent, tone: 'warning' },
            ];
    }
});

const selectableReportTypes = computed(() => tabs.map((tab) => ({
    key: tab.key,
    label: tab.label,
    description: `${configs[tab.key].title} · ${(rows.value[tab.key] || []).length.toLocaleString('en-PK')} rows`,
})));
function salesSection(key) {
    const config = configs[key];
    const reportRows = rows.value[key] || [];
    const columns = config.columns.map((column) => ({ label: column.label, numeric: !!column.numeric }));
    const documentRows = reportRows.map((row) => ({
        type: 'row',
        cells: config.columns.map((column) => ({ text: String(printCell(row, column)), colspan: 1 })),
    }));

    if (!reportRows.length) {
        documentRows.push({ type: 'note', cells: [{ text: config.empty, colspan: columns.length }] });
    } else if (config.columns.some((column) => column.numeric)) {
        documentRows.push({
            type: 'total',
            cells: config.columns.map((column, index) => ({
                text: index === 0 ? 'TOTAL' : column.numeric ? printTotalValue(column, key, reportRows) : '',
                colspan: 1,
            })),
        });
    }

    const widths = columnWidths(columns, documentRows);

    return {
        title: config.title,
        meta: `${number(reportRows.length)} rows`,
        summary: sizeKpis(printSummaryCards(key, reportRows).map((card) => ({
            label: card.label,
            value: String(summaryValue(card)),
            sub: card.sub || '',
        }))),
        columns: columns.map((column, index) => ({ ...column, width: widths[index] })),
        rows: documentRows,
    };
}

function buildSalesDocument(keys) {
    return {
        title: 'Sales reports',
        description: 'Selected report views for the current business period.',
        kicker: 'Sales report',
        filters: [{ label: 'Period', value: `${readableDate(filters.value.from)} - ${readableDate(filters.value.to)}` }],
        sections: keys.map(salesSection),
    };
}

function params() {
    return { ...(filters.value.from ? { from: filters.value.from } : {}), ...(filters.value.to ? { to: filters.value.to } : {}) };
}

async function load() {
    loading.value = true;
    error.value = '';
    const reports = [
        { key: 'overview', label: 'overview', call: () => OrderingApi.salesOverview(params()) },
        { key: 'menuItem', label: 'menu item sales', call: () => OrderingApi.salesByMenuItem(params()) },
        { key: 'category', label: 'category sales', call: () => OrderingApi.salesByCategory(params()) },
        { key: 'customer', label: 'customer sales', call: () => OrderingApi.salesByCustomer(params()) },
        { key: 'channel', label: 'channel sales', call: () => OrderingApi.salesByChannel(params()) },
        { key: 'paymentMethod', label: 'payment method sales', call: () => OrderingApi.salesByPaymentMethod(params()) },
        { key: 'discounts', label: 'discounts', call: () => OrderingApi.discountsByCashier(params()) },
        { key: 'voids', label: 'voids', call: () => OrderingApi.voidsByCashier(params()) },
    ];

    const results = await Promise.allSettled(reports.map((item) => item.call()));
    const next = {};
    const failed = [];
    results.forEach((result, index) => {
        const item = reports[index];
        if (result.status === 'fulfilled') {
            next[item.key] = item.key === 'overview' ? result.value.data || [] : result.value.data || result.value || [];
            if (item.key === 'overview') totals.value = result.value.meta?.totals || totals.value;
        } else {
            next[item.key] = [];
            failed.push(item.label);
        }
    });
    rows.value = { ...rows.value, ...next };
    if (failed.length) error.value = `Could not load ${failed.join(', ')}.`;
    loading.value = false;
}

function actionLabel(action) {
    return String(action || '').replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
}

function summaryValue(card) {
    if (card.money) return format(card.value);
    if (typeof card.value === 'number') return number(card.value);

    return card.value;
}

onMounted(load);
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Sales reports</h1>
                <p class="text-sm text-muted-foreground">Review sales performance, discounts, and voids by date and report type.</p>
            </div>
            <ReportExportActions
                title="Sales reports"
                kicker="Sales report"
                :reports="selectableReportTypes"
                :active-report="report"
                :build-document="buildSalesDocument"
                :filename="reportFilename('sales-report', filters.from, filters.to)"
                :disabled="loading"
            />
        </div>

        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive">{{ error }}</p>

        <KpiGrid :cols="5">
            <KpiCard v-for="card in summaryCards" :key="card.label" v-bind="card" :loading="loading" />
        </KpiGrid>

        <section>
            <p class="mb-2 text-xs font-medium text-muted-foreground">Report</p>
            <div class="overflow-x-auto border-b"><div class="flex min-w-max gap-1">
                <button v-for="tab in tabs" :key="tab.key" class="tab" :class="report === tab.key ? 'tab-active' : ''" @click="report = tab.key">{{ tab.label }}</button>
            </div></div>
        </section>

        <FilterBar
            v-model="filters"
            :fields="fields"
            label-position="top"
            @change="load"
        />

        <div class="flex flex-wrap items-end justify-between gap-3">
            <div><h2 class="text-lg font-semibold">{{ current.title }}</h2><p class="text-sm text-muted-foreground">{{ current.description }}</p></div>
            <span class="text-sm text-muted-foreground">{{ filters.from || 'Any date' }} → {{ filters.to || 'Any date' }}</span>
        </div>

        <DataTable
            :columns="current.columns"
            :rows="currentRows"
            :loading="loading"
            :empty="current.empty"
            :row-key="current.key"
            :item-label="current.itemLabel"
        >
            <template #cell-gross_sales="{ row }">{{ format(row.gross_sales) }}</template>
            <template #cell-discount="{ row }">{{ format(row.discount) }}</template>
            <template #cell-net_sales="{ row }">{{ format(row.net_sales) }}</template>
            <template #cell-tax="{ row }">{{ format(row.tax) }}</template>
            <template #cell-delivery_fees="{ row }">{{ format(row.delivery_fees) }}</template>
            <template #cell-rounding="{ row }">{{ format(row.rounding) }}</template>
            <template #cell-total="{ row }"><span class="font-medium">{{ format(row.total) }}</span></template>
            <template #cell-average_order="{ row }">{{ format(row.average_order) }}</template>
            <template #cell-food_cost="{ row }">{{ format(row.food_cost) }}</template>
            <template #cell-profit="{ row }"><span :class="row.profit < 0 ? 'text-destructive' : 'font-medium'">{{ format(row.profit) }}</span></template>
            <template #cell-total_sales="{ row }">{{ format(row.total_sales) }}</template>
            <template #cell-amount="{ row }">{{ format(row.amount) }}</template>
            <template #cell-average_payment="{ row }">{{ format(row.average_payment) }}</template>
            <template #cell-action="{ row }"><span class="badge-outline">{{ actionLabel(row.action) }}</span></template>
            <template #cell-orders="{ row }">{{ number(row.orders) }}</template>
            <template #cell-quantity_sold="{ row }">{{ number(row.quantity_sold) }}</template>
            <template #cell-menu_items="{ row }">{{ number(row.menu_items) }}</template>
            <template #cell-transactions="{ row }">{{ number(row.transactions) }}</template>
            <template #cell-payments="{ row }">{{ number(row.payments) }}</template>
            <template #cell-count="{ row }">{{ number(row.count) }}</template>
        </DataTable>
    </div>
</template>
