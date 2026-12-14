<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import {
    BookOpen,
    CreditCard,
    PiggyBank,
    Receipt,
    RefreshCw,
    TrendingUp,
    Trophy,
    Users,
    Wallet,
} from 'lucide-vue-next';
import { CustomersApi } from '@/lib/customers';
import { useMoney } from '@/composables/useMoney';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import DataTable from '@/components/DataTable.vue';
import ReportExportActions from '@/components/print/ReportExportActions.vue';
import { reportFilename } from '@/lib/reportExport';
import { autoHideRef } from '@/lib/autoHide';

const router = useRouter();
const { format: money } = useMoney();

function isoDate(date) {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

const today = isoDate(new Date());
const monthStart = isoDate(new Date(new Date().getFullYear(), new Date().getMonth(), 1));
const activeTab = ref('ledger');
const filters = ref({ from: monthStart, to: today, customer_id: '', customer_group: '', method: '', status: '', order_type: '', q: '' });
const report = ref({ data: [], meta: { kpis: {}, options: {} } });
const loading = ref(true);
const error = autoHideRef('');

const tabs = [
    { key: 'ledger', label: 'Ledger', icon: BookOpen, description: 'Every sale on account, recovery, return and adjustment with a running balance.' },
    { key: 'balance', label: 'Balance', icon: Wallet, description: 'Current receivable, deposits and available credit for every customer.' },
    { key: 'aging', label: 'Aging', icon: TrendingUp, description: 'Outstanding customer balances grouped by how long the debt is due.' },
    { key: 'advance', label: 'Advance', icon: PiggyBank, description: 'Money received ahead of meals and held as a customer advance.' },
    { key: 'payments', label: 'Payment history', icon: Receipt, description: 'Customer receipts received in the selected period, with method and reference.' },
    { key: 'top_customers', label: 'Top customers', icon: Trophy, description: 'Customers ranked by completed sales in the selected period.' },
    { key: 'orders', label: 'Orders', icon: Receipt, description: 'Every order with its creation time, totals, status and complete payment breakdown.' },
];

const rows = computed(() => report.value.data || []);
const kpis = computed(() => report.value.meta?.kpis || {});
const options = computed(() => report.value.meta?.options || {});

const filterFields = computed(() => {
    const search = { key: 'q', type: 'search', placeholder: 'Search customer, phone, code or reference…' };
    const customer = { key: 'customer_id', type: 'select', label: 'Customer', any: 'All customers', options: options.value.customers || [] };
    const group = { key: 'customer_group', type: 'select', label: 'Group', any: 'All groups', options: (options.value.groups || []).map((value) => ({ value, label: value })) };
    const dates = [
        { key: 'from', type: 'date', label: 'From', max: filters.value.to || today },
        { key: 'to', type: 'date', label: 'To', min: filters.value.from || '', max: today },
    ];
    const status = { key: 'status', type: 'select', label: 'Status', any: 'All statuses', options: options.value.statuses || [] };
    const orderType = { key: 'order_type', type: 'select', label: 'Order type', any: 'All order types', options: options.value.order_types || [] };

    if (activeTab.value === 'ledger') return [customer, ...dates, search, group];
    if (activeTab.value === 'payments') return [...dates, search, customer, group, {
        key: 'method', type: 'select', label: 'Payment method', any: 'All payment methods', options: options.value.methods || [],
    }];
    if (activeTab.value === 'top_customers') return [...dates, search, group];
    if (activeTab.value === 'orders') return [...dates, search, customer, status, orderType];
    return [search, group];
});

const params = computed(() => {
    const keys = activeTab.value === 'ledger'
        ? ['from', 'to', 'q', 'customer_id', 'customer_group']
        : activeTab.value === 'payments'
            ? ['from', 'to', 'q', 'customer_id', 'customer_group', 'method']
            : activeTab.value === 'top_customers'
                ? ['from', 'to', 'q', 'customer_group']
                : activeTab.value === 'orders'
                    ? ['from', 'to', 'q', 'customer_id', 'status', 'order_type']
                : ['q', 'customer_group'];

    return {
        tab: activeTab.value,
        ...Object.fromEntries(keys
            .map((key) => [key, filters.value[key]])
            .filter(([, value]) => value !== '' && value !== null && value !== undefined)),
    };
});

const columns = {
    ledger: [
        { key: 'vch', label: 'Vch #', sortable: true },
        { key: 'date', label: 'Date', sortable: true },
        { key: 'customer_name', label: 'Customer', sortable: true },
        { key: 'particulars', label: 'Particulars', sortable: true },
        { key: 'sale', label: 'Sale', numeric: true, sortable: true },
        { key: 'return', label: 'Return', numeric: true, sortable: true },
        { key: 'recovery', label: 'Recovery', numeric: true, sortable: true },
        { key: 'balance', label: 'Balance', numeric: true, sortable: true },
        { key: 'dc', label: 'D/C', align: 'right' },
    ],
    balance: [
        { key: 'code', label: 'Code', sortable: true },
        { key: 'name', label: 'Customer', sortable: true },
        { key: 'phone', label: 'Phone' },
        { key: 'customer_group', label: 'Group', sortable: true },
        { key: 'credit_limit', label: 'Credit limit', numeric: true, sortable: true },
        { key: 'current_balance', label: 'Balance', numeric: true, sortable: true },
        { key: 'available_credit', label: 'Available credit', numeric: true, sortable: true },
        { key: 'status', label: 'Status', align: 'right', sortable: true },
    ],
    aging: [
        { key: 'code', label: 'Code', sortable: true },
        { key: 'name', label: 'Customer', sortable: true },
        { key: 'phone', label: 'Phone' },
        { key: 'bucket_current', label: 'Current', numeric: true, sortable: true },
        { key: 'bucket_1_30', label: '1–30', numeric: true, sortable: true },
        { key: 'bucket_31_60', label: '31–60', numeric: true, sortable: true },
        { key: 'bucket_61_90', label: '61–90', numeric: true, sortable: true },
        { key: 'bucket_90_plus', label: '90+', numeric: true, sortable: true },
        { key: 'total_outstanding', label: 'Total', numeric: true, sortable: true },
    ],
    advance: [
        { key: 'code', label: 'Code', sortable: true },
        { key: 'name', label: 'Customer', sortable: true },
        { key: 'phone', label: 'Phone' },
        { key: 'advance_amount', label: 'Advance', numeric: true, sortable: true },
        { key: 'notes', label: 'Notes', muted: true },
    ],
    payments: [
        { key: 'date', label: 'Date', sortable: true },
        { key: 'customer_name', label: 'Customer', sortable: true },
        { key: 'label', label: 'Method', sortable: true },
        { key: 'reference', label: 'Reference' },
        { key: 'note', label: 'Note', muted: true },
        { key: 'amount', label: 'Amount', numeric: true, sortable: true },
    ],
    top_customers: [
        { key: 'rank', label: 'Rank', sortable: true },
        { key: 'code', label: 'Code', sortable: true },
        { key: 'name', label: 'Customer', sortable: true },
        { key: 'phone', label: 'Phone' },
        { key: 'order_count', label: 'Orders', numeric: true, sortable: true },
        { key: 'total_sales', label: 'Total sales', numeric: true, sortable: true },
        { key: 'total_paid', label: 'Total paid', numeric: true, sortable: true },
        { key: 'outstanding', label: 'Outstanding', numeric: true, sortable: true },
        { key: 'total_returned', label: 'Returned', numeric: true, sortable: true },
    ],
    orders: [
        { key: 'order_number', label: 'Order', sortable: true },
        { key: 'customer_name', label: 'Customer', sortable: true },
        { key: 'order_type_label', label: 'Channel', sortable: true },
        { key: 'items_count', label: 'Items', numeric: true, sortable: true },
        { key: 'total', label: 'Total', numeric: true, sortable: true },
        { key: 'amount_paid', label: 'Paid', numeric: true, sortable: true },
        { key: 'on_credit', label: 'On credit', numeric: true, sortable: true },
        { key: 'status', label: 'Status', align: 'right', sortable: true },
    ],
};

const currentColumns = computed(() => columns[activeTab.value]);

const kpiCards = computed(() => {
    const card = (label, key, icon, tone, moneyValue = false, sub = '') => ({ label, value: kpis.value[key] || 0, icon, tone, money: moneyValue, sub });

    switch (activeTab.value) {
        case 'balance':
            return [card('Customers', 'customers', Users, 'brand', false, 'in the selected book'), card('Receivable', 'receivable', Wallet, 'warning', true, 'owed to the restaurant'), card('Advances', 'advance', PiggyBank, 'success', true, 'held for customers'), card('Over limit', 'over_limit', CreditCard, 'danger'), card('With balance', 'with_activity', Receipt, 'info')];
        case 'aging':
            return [card('Customers owing', 'customers', Users, 'brand'), card('Current due', 'current', Wallet, 'info', true), card('1–30 days', 'd1_30', TrendingUp, 'warning', true), card('31–90 days', 'd31_90', TrendingUp, 'danger', true), card('90+ days', 'd90_plus', Receipt, 'danger', true)];
        case 'advance':
            return [card('Customers', 'customers', Users, 'brand'), card('Advance held', 'advance', PiggyBank, 'success', true), card('Largest advance', 'largest', TrendingUp, 'info', true), card('With notes', 'with_notes', BookOpen, 'warning'), card('Average advance', 'average', Wallet, 'success', true)];
        case 'payments':
            return [card('Receipts', 'receipts', Receipt, 'brand'), card('Received', 'received', Wallet, 'success', true), card('Cash', 'cash', CreditCard, 'info', true), card('Bank & card', 'bank_card', CreditCard, 'warning', true), card('Cheque & other', 'other', BookOpen, 'muted', true)];
        case 'top_customers':
            return [card('Customers', 'customers', Users, 'brand'), card('Orders', 'orders', Receipt, 'info'), card('Sales', 'sales', TrendingUp, 'success', true), card('Paid', 'paid', CreditCard, 'brand', true), card('Outstanding', 'outstanding', Wallet, 'warning', true)];
        case 'orders':
            return [card('Orders', 'orders', Receipt, 'brand'), card('Order total', 'order_total', TrendingUp, 'success', true), card('Paid', 'paid', CreditCard, 'info', true), card('On credit', 'on_credit', Wallet, 'warning', true), card('Cash paid', 'cash', CreditCard, 'success', true)];
        default:
            return [card('Sales on account', 'sales', TrendingUp, 'success', true), card('Returns', 'returns', Receipt, 'warning', true), card('Recoveries', 'recoveries', CreditCard, 'info', true), card('Adjustments', 'adjustments', BookOpen, 'muted', true), card('Closing balance', 'closing', Wallet, 'brand', true)];
    }
});

function signedMoney(value) {
    const amount = Number(value || 0);
    if (!amount) return money(0);
    return amount < 0 ? `−${money(Math.abs(amount))}` : money(amount);
}

function date(value) {
    return value ? String(value).replace(/-/g, '/') : '—';
}

function openCustomer(row) {
    if (row.customer_id) router.push({ name: 'customers.show', params: { id: row.customer_id } });
}

function openRow(row) {
    if (activeTab.value === 'orders') {
        router.push({ name: 'pos.sales.show', params: { id: row.id } });
        return;
    }

    openCustomer(row);
}

function statusClass(status) {
    return { owing: 'badge-warning', advance: 'badge-success', clear: 'badge-outline' }[status] || 'badge-outline';
}

async function load() {
    loading.value = true;
    error.value = '';

    try {
        report.value = await CustomersApi.customerReport(params.value);
    } catch (exception) {
        error.value = exception?.response?.data?.message || 'The customer report could not be loaded.';
        report.value = { data: [], meta: { ...(report.value.meta || {}), kpis: {} } };
    } finally {
        loading.value = false;
    }
}

async function chooseTab(tab) {
    activeTab.value = tab;
    await load();
}

onMounted(load);

// Print / Save PDF export the tab on screen (components/print/ReportExportActions.vue).
const reportRoot = ref(null);
const exportSectionTitle = computed(() => tabs.find((item) => item.key === activeTab.value)?.label || '');
</script>

<template>
    <div ref="reportRoot" class="space-y-6">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Customer reports</h1>
                <p class="text-sm text-muted-foreground">Customer accounts, balances, receipts and buying activity</p>
            </div>
            <div class="flex flex-wrap items-start gap-2">
                <button class="btn-outline" :disabled="loading" @click="load">
                    <RefreshCw class="size-4" :class="loading ? 'animate-spin' : ''" /> Refresh
                </button>
                <ReportExportActions
                    :target="reportRoot"
                    title="Customer reports"
                    description="Customer accounts, balances, receipts and buying activity"
                    kicker="Customer report"
                    :section-title="exportSectionTitle"
                    :reports="tabs"
                    :active-report="activeTab"
                    :select-report="chooseTab"
                    :filename="reportFilename('customer-report', filters.from, filters.to)"
                    :disabled="loading"
                />
            </div>
        </div>

        <KpiGrid :cols="5">
            <KpiCard v-for="card in kpiCards" :key="card.label" v-bind="card" :loading="loading" />
        </KpiGrid>

        <div class="space-y-4">
            <div class="flex gap-1 overflow-x-auto border-b pb-px">
                <button v-for="tab in tabs" :key="tab.key" type="button" class="tab shrink-0" :class="activeTab === tab.key ? 'tab-active' : ''" @click="chooseTab(tab.key)">
                    <component :is="tab.icon" class="size-4" /> {{ tab.label }}
                </button>
            </div>

            <FilterBar
                v-model="filters"
                :fields="filterFields"
                label-position="top"
                @change="load"
            />
        </div>

        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive">{{ error }}</p>

        <template v-if="activeTab === 'ledger'">
            <h2 class="font-semibold">Customer ledger</h2>
            <div v-if="!filters.customer_id" class="rounded-lg border border-primary/30 bg-primary/5 px-4 py-3 text-sm text-primary">Select a customer above to view that customer’s ledger.</div>
            <DataTable v-else :columns="currentColumns" :rows="rows" :loading="loading" row-key="id" item-label="entries" empty="No customer account activity matches these filters." :on-row-click="openRow">
                <template #cell-vch="{ row }"><span class="font-medium">{{ row.vch }}</span><div v-if="row.note" class="text-xs text-muted-foreground">{{ row.note }}</div></template>
                <template #cell-date="{ row }">{{ date(row.date) }}</template>
                <template #cell-customer_name="{ row }"><span class="font-medium">{{ row.customer_name }}</span><div class="text-xs text-muted-foreground">{{ row.customer_code || '—' }}</div></template>
                <template #cell-sale="{ row }">{{ row.sale ? money(row.sale) : '—' }}</template>
                <template #cell-return="{ row }">{{ row.return ? money(row.return) : '—' }}</template>
                <template #cell-recovery="{ row }">{{ row.recovery ? money(row.recovery) : '—' }}</template>
                <template #cell-balance="{ row }"><span class="font-medium">{{ signedMoney(row.balance) }}</span></template>
                <template #cell-dc="{ row }"><span class="badge" :class="row.dc === 'Cr' ? 'badge-success' : 'badge-warning'">{{ row.dc }}</span></template>
            </DataTable>
        </template>

        <template v-else-if="activeTab === 'balance'">
            <h2 class="font-semibold">Customer balances</h2>
            <DataTable :columns="currentColumns" :rows="rows" :loading="loading" row-key="id" item-label="customers" empty="No customers match these filters." :on-row-click="openRow">
                <template #cell-name="{ row }"><span class="font-medium">{{ row.name }}</span></template>
                <template #cell-credit_limit="{ row }">{{ row.credit_limit === null ? 'Unlimited' : money(row.credit_limit) }}</template>
                <template #cell-current_balance="{ row }"><span :class="row.current_balance < 0 ? 'text-emerald-600' : row.current_balance > 0 ? 'font-medium' : ''">{{ signedMoney(row.current_balance) }}</span></template>
                <template #cell-available_credit="{ row }">{{ row.available_credit === null ? 'Unlimited' : money(row.available_credit) }}</template>
                <template #cell-status="{ row }"><span class="badge" :class="statusClass(row.status)">{{ row.status }}</span><div v-if="row.over_limit" class="text-xs text-destructive">Over limit</div></template>
            </DataTable>
        </template>

        <template v-else-if="activeTab === 'aging'">
            <h2 class="font-semibold">Receivable aging</h2>
            <DataTable :columns="currentColumns" :rows="rows" :loading="loading" row-key="id" item-label="customers" empty="No outstanding customer balances match these filters." :on-row-click="openRow">
                <template #cell-name="{ row }"><span class="font-medium">{{ row.name }}</span></template>
                <template #cell-bucket_current="{ row }">{{ money(row.bucket_current) }}</template>
                <template #cell-bucket_1_30="{ row }">{{ money(row.bucket_1_30) }}</template>
                <template #cell-bucket_31_60="{ row }">{{ money(row.bucket_31_60) }}</template>
                <template #cell-bucket_61_90="{ row }">{{ money(row.bucket_61_90) }}</template>
                <template #cell-bucket_90_plus="{ row }"><span class="font-medium text-destructive">{{ money(row.bucket_90_plus) }}</span></template>
                <template #cell-total_outstanding="{ row }"><span class="font-medium">{{ money(row.total_outstanding) }}</span></template>
            </DataTable>
        </template>

        <template v-else-if="activeTab === 'advance'">
            <h2 class="font-semibold">Customer advances</h2>
            <DataTable :columns="currentColumns" :rows="rows" :loading="loading" row-key="id" item-label="customers" empty="No customer advances are held." :on-row-click="openRow">
                <template #cell-name="{ row }"><span class="font-medium">{{ row.name }}</span></template>
                <template #cell-advance_amount="{ row }"><span class="font-medium text-emerald-600">{{ money(row.advance_amount) }}</span></template>
                <template #cell-notes="{ row }">{{ row.notes || '—' }}</template>
            </DataTable>
        </template>

        <template v-else-if="activeTab === 'payments'">
            <h2 class="font-semibold">Payment history</h2>
            <DataTable :columns="currentColumns" :rows="rows" :loading="loading" row-key="id" item-label="receipts" empty="No customer receipts match these filters." :on-row-click="openRow">
                <template #cell-date="{ row }">{{ date(row.date) }}</template>
                <template #cell-customer_name="{ row }"><span class="font-medium">{{ row.customer_name }}</span><div class="text-xs text-muted-foreground">{{ row.customer_code || '—' }}</div></template>
                <template #cell-label="{ row }"><span class="badge badge-outline">{{ row.label }}</span></template>
                <template #cell-reference="{ row }">{{ row.reference || '—' }}</template>
                <template #cell-note="{ row }">{{ row.note || '—' }}</template>
                <template #cell-amount="{ row }"><span class="font-medium text-emerald-600">{{ money(row.amount) }}</span></template>
            </DataTable>
        </template>

        <template v-else-if="activeTab === 'orders'">
            <h2 class="font-semibold">Order detail</h2>
            <DataTable :columns="currentColumns" :rows="rows" :loading="loading" row-key="id" item-label="orders" empty="No orders match these filters." :on-row-click="openRow">
                <template #cell-order_number="{ row }"><span class="font-medium">#{{ row.order_number }}</span><div class="text-xs text-muted-foreground">{{ row.invoice_number || 'No invoice' }}</div></template>
                <template #cell-customer_name="{ row }"><span class="font-medium">{{ row.customer_name }}</span><div class="text-xs text-muted-foreground">{{ row.customer_code || row.customer_phone || 'Walk-in' }}</div></template>
                <template #cell-total="{ row }"><span class="font-medium">{{ money(row.total) }}</span></template>
                <template #cell-amount_paid="{ row }">
                    <span :class="row.amount_paid ? 'font-medium text-emerald-600' : 'text-muted-foreground'">{{ row.amount_paid ? money(row.amount_paid) : 'Unpaid' }}</span>
                    <div v-if="row.payment_methods?.length" class="text-xs text-muted-foreground">{{ row.payment_methods.map((payment) => payment.method).join(', ') }}</div>
                </template>
                <template #cell-on_credit="{ row }"><span :class="row.on_credit ? 'font-medium text-amber-600' : 'text-muted-foreground'">{{ row.on_credit ? money(row.on_credit) : '—' }}</span></template>
                <template #cell-status="{ row }"><span class="badge" :class="{ completed: 'badge-success', open: 'badge-warning', voided: 'badge-danger' }[row.status] || 'badge-outline'">{{ row.status }}</span></template>
            </DataTable>
        </template>

        <template v-else-if="activeTab === 'top_customers'">
            <h2 class="font-semibold">Top customers</h2>
            <DataTable :columns="currentColumns" :rows="rows" :loading="loading" row-key="id" item-label="customers" empty="No completed customer sales match these filters." :on-row-click="openRow">
                <template #cell-rank="{ row }"><span class="font-semibold">#{{ row.rank }}</span></template>
                <template #cell-name="{ row }"><span class="font-medium">{{ row.name }}</span></template>
                <template #cell-total_sales="{ row }"><span class="font-medium">{{ money(row.total_sales) }}</span></template>
                <template #cell-total_paid="{ row }">{{ money(row.total_paid) }}</template>
                <template #cell-outstanding="{ row }">{{ money(row.outstanding) }}</template>
                <template #cell-total_returned="{ row }">{{ row.total_returned ? money(row.total_returned) : '—' }}</template>
            </DataTable>
        </template>
    </div>
</template>
