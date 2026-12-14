<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import {
    AlertTriangle,
    BookOpen,
    ClipboardList,
    CreditCard,
    PackageSearch,
    PiggyBank,
    Receipt,
    RefreshCw,
    TrendingUp,
    Trophy,
    Truck,
    Wallet,
} from 'lucide-vue-next';
import { PO_STATUS_TONE, PurchasingApi } from '@/lib/purchasing';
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

function isoDate(value) {
    const year = value.getFullYear();
    const month = String(value.getMonth() + 1).padStart(2, '0');
    const day = String(value.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

const now = new Date();
const today = isoDate(now);
const monthStart = isoDate(new Date(now.getFullYear(), now.getMonth(), 1));
const activeTab = ref('ledger');
const filters = ref({ from: monthStart, to: today, supplier_id: '', method: '', status: '', q: '' });
const report = ref({ data: [], meta: { kpis: {}, options: {} } });
const loading = ref(true);
const error = autoHideRef('');

const tabs = [
    { key: 'ledger', label: 'Ledger', icon: BookOpen },
    { key: 'balance', label: 'Balance', icon: Wallet },
    { key: 'aging', label: 'Aging', icon: TrendingUp },
    { key: 'advance', label: 'Advance', icon: PiggyBank },
    { key: 'payments', label: 'Payment history', icon: Receipt },
    { key: 'top_suppliers', label: 'Top suppliers', icon: Trophy },
    { key: 'supplier_products', label: 'Supplier products', icon: PackageSearch },
    { key: 'purchase_orders', label: 'Purchase orders', icon: ClipboardList },
];

const rows = computed(() => report.value.data || []);
const kpis = computed(() => report.value.meta?.kpis || {});
const options = computed(() => report.value.meta?.options || {});

const filterFields = computed(() => {
    const search = { key: 'q', type: 'search', placeholder: 'Search supplier, code, phone or reference…' };
    const supplier = { key: 'supplier_id', type: 'select', label: 'Supplier', any: activeTab.value === 'ledger' ? 'Select supplier' : 'All suppliers', options: options.value.suppliers || [] };
    const dates = [
        { key: 'from', type: 'date', label: 'From', max: filters.value.to || today },
        { key: 'to', type: 'date', label: 'To', min: filters.value.from || '', max: today },
    ];
    const method = { key: 'method', type: 'select', label: 'Payment method', any: 'All payment methods', options: options.value.methods || [] };
    const status = { key: 'status', type: 'select', label: 'Status', any: 'All statuses', options: options.value.statuses || [] };

    if (activeTab.value === 'ledger') return [supplier, ...dates, search];
    if (activeTab.value === 'payments') return [...dates, search, supplier, method];
    if (activeTab.value === 'top_suppliers') return [...dates, search, supplier];
    if (activeTab.value === 'supplier_products') return [...dates, search, supplier];
    if (activeTab.value === 'purchase_orders') return [...dates, search, supplier, status];
    return [search, supplier];
});

const params = computed(() => {
    const keys = activeTab.value === 'ledger'
        ? ['from', 'to', 'q', 'supplier_id']
        : activeTab.value === 'payments'
            ? ['from', 'to', 'q', 'supplier_id', 'method']
            : ['top_suppliers', 'supplier_products'].includes(activeTab.value)
                ? ['from', 'to', 'q', 'supplier_id']
                : activeTab.value === 'purchase_orders'
                    ? ['from', 'to', 'q', 'supplier_id', 'status']
                : ['q', 'supplier_id'];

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
        { key: 'supplier_name', label: 'Supplier', sortable: true },
        { key: 'particulars', label: 'Particulars', sortable: true },
        { key: 'purchase', label: 'Purchase / charge', numeric: true, sortable: true },
        { key: 'return', label: 'Return', numeric: true, sortable: true },
        { key: 'payment', label: 'Payment', numeric: true, sortable: true },
        { key: 'balance', label: 'Balance', numeric: true, sortable: true },
        { key: 'dc', label: 'D/C', align: 'right' },
    ],
    balance: [
        { key: 'code', label: 'Code', sortable: true },
        { key: 'name', label: 'Supplier', sortable: true },
        { key: 'phone', label: 'Phone' },
        { key: 'credit_limit', label: 'Credit limit', numeric: true, sortable: true },
        { key: 'current_balance', label: 'Balance', numeric: true, sortable: true },
        { key: 'available_credit', label: 'Available credit', numeric: true, sortable: true },
        { key: 'status', label: 'Status', align: 'right', sortable: true },
    ],
    aging: [
        { key: 'code', label: 'Code', sortable: true },
        { key: 'name', label: 'Supplier', sortable: true },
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
        { key: 'name', label: 'Supplier', sortable: true },
        { key: 'phone', label: 'Phone' },
        { key: 'advance_amount', label: 'Advance', numeric: true, sortable: true },
        { key: 'notes', label: 'Notes', muted: true },
    ],
    payments: [
        { key: 'date', label: 'Date', sortable: true },
        { key: 'number', label: 'Payment #', sortable: true },
        { key: 'supplier_name', label: 'Supplier', sortable: true },
        { key: 'method_label', label: 'Method', sortable: true },
        { key: 'reference', label: 'Reference' },
        { key: 'note', label: 'Note', muted: true },
        { key: 'amount', label: 'Amount', numeric: true, sortable: true },
    ],
    top_suppliers: [
        { key: 'rank', label: 'Rank', sortable: true },
        { key: 'code', label: 'Code', sortable: true },
        { key: 'name', label: 'Supplier', sortable: true },
        { key: 'phone', label: 'Phone' },
        { key: 'order_count', label: 'Orders', numeric: true, sortable: true },
        { key: 'total_purchases', label: 'Total purchases', numeric: true, sortable: true },
        { key: 'total_paid', label: 'Total paid', numeric: true, sortable: true },
        { key: 'outstanding', label: 'Outstanding', numeric: true, sortable: true },
    ],
    supplier_products: [
        { key: 'supplier_name', label: 'Supplier', sortable: true },
        { key: 'item_name', label: 'Product', sortable: true },
        { key: 'sku', label: 'SKU', sortable: true },
        { key: 'base_unit', label: 'Unit', sortable: true },
        { key: 'receipt_count', label: 'Receipts', numeric: true, sortable: true },
        { key: 'quantity_received', label: 'Received', numeric: true, sortable: true },
        { key: 'quantity_returned', label: 'Returned', numeric: true, sortable: true },
        { key: 'average_unit_cost', label: 'Average cost', numeric: true, sortable: true },
        { key: 'latest_unit_cost', label: 'Latest cost', numeric: true, sortable: true },
        { key: 'purchase_value', label: 'Purchase value', numeric: true, sortable: true },
        { key: 'last_received_at', label: 'Last received', sortable: true },
    ],
    purchase_orders: [
        { key: 'number', label: 'Order', sortable: true },
        { key: 'supplier_name', label: 'Supplier', sortable: true },
        { key: 'created_at', label: 'Created', sortable: true },
        { key: 'expected_at', label: 'Expected', sortable: true },
        { key: 'items', label: 'Items', numeric: true, sortable: true },
        { key: 'received_percent', label: 'Received', numeric: true, sortable: true },
        { key: 'subtotal', label: 'Subtotal', numeric: true, sortable: true },
        { key: 'tax_total', label: 'Tax', numeric: true, sortable: true },
        { key: 'total', label: 'Total', numeric: true, sortable: true },
        { key: 'status', label: 'Status', align: 'right', sortable: true },
    ],
};

const currentColumns = computed(() => columns[activeTab.value]);

const kpiCards = computed(() => {
    const card = (label, key, icon, tone, moneyValue = false, sub = '') => ({ label, value: kpis.value[key] || 0, icon, tone, money: moneyValue, sub });

    switch (activeTab.value) {
        case 'balance':
            return [card('Suppliers', 'suppliers', Truck, 'brand'), card('Total payable', 'payable', Wallet, 'warning', true), card('Advances', 'advance', PiggyBank, 'info', true), card('Over limit', 'over_limit', AlertTriangle, 'danger'), card('With balance', 'with_balance', Receipt, 'success')];
        case 'aging':
            return [card('Suppliers owing', 'suppliers', Truck, 'brand'), card('Current', 'current', Wallet, 'info', true), card('1–30 days', 'd1_30', TrendingUp, 'warning', true), card('31–90 days', 'd31_90', TrendingUp, 'danger', true), card('90+ days', 'd90_plus', AlertTriangle, 'danger', true)];
        case 'advance':
            return [card('Suppliers', 'suppliers', Truck, 'brand'), card('Advance held', 'advance', PiggyBank, 'info', true), card('Largest advance', 'largest', TrendingUp, 'warning', true), card('With notes', 'with_notes', BookOpen, 'muted'), card('Average advance', 'average', Wallet, 'success', true)];
        case 'payments':
            return [card('Payments', 'payments', Receipt, 'brand'), card('Total paid', 'paid', Wallet, 'success', true), card('Cash', 'cash', CreditCard, 'info', true), card('Bank & cheque', 'bank_cheque', CreditCard, 'warning', true), card('Other', 'other', BookOpen, 'muted', true)];
        case 'top_suppliers':
            return [card('Suppliers', 'suppliers', Truck, 'brand'), card('Orders', 'orders', Receipt, 'info'), card('Purchases', 'purchases', TrendingUp, 'warning', true), card('Paid', 'paid', CreditCard, 'success', true), card('Outstanding', 'outstanding', Wallet, 'danger', true)];
        case 'supplier_products':
            return [card('Supplier products', 'supplier_products', PackageSearch, 'brand'), card('Suppliers', 'suppliers', Truck, 'info'), card('Products', 'products', ClipboardList, 'success'), card('Net quantity', 'quantity', Receipt, 'warning'), card('Purchase value', 'purchase_value', Wallet, 'brand', true)];
        case 'purchase_orders':
            return [card('Orders', 'orders', ClipboardList, 'brand'), card('Ordered value', 'value', Wallet, 'info', true), card('Draft', 'draft', BookOpen, 'muted'), card('Awaiting delivery', 'awaiting', Truck, 'warning'), card('Received', 'received', Receipt, 'success')];
        default:
            return [card('Purchases / charges', 'purchases', TrendingUp, 'warning', true), card('Returns', 'returns', Receipt, 'info', true), card('Payments', 'payments', CreditCard, 'success', true), card('Opening balance', 'opening', BookOpen, 'muted', true), card('Closing balance', 'closing', Wallet, 'brand', true)];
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

function quantity(value) {
    return new Intl.NumberFormat(undefined, { maximumFractionDigits: 4 }).format(Number(value || 0));
}

function statusClass(status) {
    return { owing: 'badge-warning', advance: 'badge-success', clear: 'badge-outline' }[status] || 'badge-outline';
}

function openSupplier(row) {
    if (row.supplier_id) router.push({ name: 'purchasing.suppliers.show', params: { id: row.supplier_id } });
}

function openRow(row) {
    if (activeTab.value === 'purchase_orders') {
        router.push({ name: 'purchasing.orders.edit', params: { id: row.id } });
        return;
    }

    openSupplier(row);
}

async function load() {
    loading.value = true;
    error.value = '';

    try {
        report.value = await PurchasingApi.supplierReport(params.value);
    } catch (exception) {
        error.value = exception?.response?.data?.message || 'The supplier report could not be loaded.';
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
                <h1 class="text-2xl font-semibold tracking-tight">Supplier reports</h1>
                <p class="text-sm text-muted-foreground">Supplier balances, statements, payments and purchasing activity</p>
            </div>
            <div class="flex flex-wrap items-start gap-2">
            <button class="btn-outline" :disabled="loading" @click="load">
                <RefreshCw class="size-4" :class="loading ? 'animate-spin' : ''" /> Refresh
            </button>
                <ReportExportActions
                    :target="reportRoot"
                    title="Supplier reports"
                    description="Supplier balances, statements, payments and purchasing activity"
                    kicker="Supplier report"
                    :section-title="exportSectionTitle"
                    :reports="tabs"
                    :active-report="activeTab"
                    :select-report="chooseTab"
                    :filename="reportFilename('supplier-report', filters.from, filters.to)"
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
            <h2 class="font-semibold">Supplier ledger</h2>
            <div v-if="!filters.supplier_id" class="rounded-lg border border-primary/30 bg-primary/5 px-4 py-3 text-sm text-primary">Select a supplier above to view that supplier’s ledger.</div>
            <DataTable v-else :columns="currentColumns" :rows="rows" :loading="loading" row-key="id" item-label="entries" empty="No supplier account activity matches these filters." :on-row-click="openSupplier">
                <template #cell-vch="{ row }"><span class="font-medium">{{ row.vch }}</span><div v-if="row.note" class="text-xs text-muted-foreground">{{ row.note }}</div></template>
                <template #cell-date="{ row }">{{ date(row.date) }}</template>
                <template #cell-supplier_name="{ row }"><span class="font-medium">{{ row.supplier_name }}</span><div class="text-xs text-muted-foreground">{{ row.supplier_code || '—' }}</div></template>
                <template #cell-purchase="{ row }">{{ row.purchase ? money(row.purchase) : '—' }}</template>
                <template #cell-return="{ row }">{{ row.return ? money(row.return) : '—' }}</template>
                <template #cell-payment="{ row }">{{ row.payment ? money(row.payment) : '—' }}</template>
                <template #cell-balance="{ row }"><span class="font-medium">{{ signedMoney(row.balance) }}</span></template>
                <template #cell-dc="{ row }"><span class="badge" :class="row.dc === 'Dr' ? 'badge-success' : 'badge-warning'">{{ row.dc }}</span></template>
            </DataTable>
        </template>

        <template v-else-if="activeTab === 'balance'">
            <h2 class="font-semibold">Supplier balances</h2>
            <DataTable :columns="currentColumns" :rows="rows" :loading="loading" row-key="id" item-label="suppliers" empty="No suppliers match these filters." :on-row-click="openSupplier">
                <template #cell-name="{ row }"><span class="font-medium">{{ row.name }}</span></template>
                <template #cell-credit_limit="{ row }">{{ row.credit_limit === null ? 'Unlimited' : money(row.credit_limit) }}</template>
                <template #cell-current_balance="{ row }"><span :class="row.current_balance < 0 ? 'text-emerald-600' : row.current_balance > 0 ? 'font-medium' : ''">{{ signedMoney(row.current_balance) }}</span></template>
                <template #cell-available_credit="{ row }">{{ row.available_credit === null ? 'Unlimited' : money(row.available_credit) }}</template>
                <template #cell-status="{ row }"><span class="badge" :class="statusClass(row.status)">{{ row.status }}</span><div v-if="row.over_limit" class="text-xs text-destructive">Over limit</div></template>
            </DataTable>
        </template>

        <template v-else-if="activeTab === 'aging'">
            <h2 class="font-semibold">Payables aging</h2>
            <DataTable :columns="currentColumns" :rows="rows" :loading="loading" row-key="id" item-label="suppliers" empty="No outstanding supplier balances match these filters." :on-row-click="openSupplier">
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
            <h2 class="font-semibold">Supplier advances</h2>
            <DataTable :columns="currentColumns" :rows="rows" :loading="loading" row-key="id" item-label="suppliers" empty="No supplier advances are held." :on-row-click="openSupplier">
                <template #cell-name="{ row }"><span class="font-medium">{{ row.name }}</span></template>
                <template #cell-advance_amount="{ row }"><span class="font-medium text-emerald-600">{{ money(row.advance_amount) }}</span></template>
                <template #cell-notes="{ row }">{{ row.notes || '—' }}</template>
            </DataTable>
        </template>

        <template v-else-if="activeTab === 'payments'">
            <h2 class="font-semibold">Supplier payment history</h2>
            <DataTable :columns="currentColumns" :rows="rows" :loading="loading" row-key="id" item-label="payments" empty="No supplier payments match these filters." :on-row-click="openSupplier">
                <template #cell-date="{ row }">{{ date(row.date) }}</template>
                <template #cell-number="{ row }"><span class="font-medium">{{ row.number }}</span></template>
                <template #cell-supplier_name="{ row }"><span class="font-medium">{{ row.supplier_name }}</span><div class="text-xs text-muted-foreground">{{ row.supplier_code || '—' }}</div></template>
                <template #cell-method_label="{ row }"><span class="badge badge-outline">{{ row.method_label }}</span></template>
                <template #cell-reference="{ row }">{{ row.reference || '—' }}</template>
                <template #cell-note="{ row }">{{ row.note || '—' }}</template>
                <template #cell-amount="{ row }"><span class="font-medium text-emerald-600">{{ money(row.amount) }}</span></template>
            </DataTable>
        </template>

        <template v-else-if="activeTab === 'top_suppliers'">
            <h2 class="font-semibold">Top suppliers</h2>
            <DataTable :columns="currentColumns" :rows="rows" :loading="loading" row-key="id" item-label="suppliers" empty="No received purchases match these filters." :on-row-click="openSupplier">
                <template #cell-rank="{ row }"><span class="font-semibold">#{{ row.rank }}</span></template>
                <template #cell-name="{ row }"><span class="font-medium">{{ row.name }}</span></template>
                <template #cell-total_purchases="{ row }"><span class="font-medium">{{ money(row.total_purchases) }}</span></template>
                <template #cell-total_paid="{ row }">{{ money(row.total_paid) }}</template>
                <template #cell-outstanding="{ row }">{{ money(row.outstanding) }}</template>
            </DataTable>
        </template>

        <template v-else-if="activeTab === 'supplier_products'">
            <h2 class="font-semibold">Supplier products</h2>
            <DataTable :columns="currentColumns" :rows="rows" :loading="loading" row-key="id" item-label="supplier products" empty="No received supplier products match these filters." :on-row-click="openRow">
                <template #cell-supplier_name="{ row }"><span class="font-medium">{{ row.supplier_name }}</span><div class="text-xs text-muted-foreground">{{ row.supplier_code || row.supplier_phone || '—' }}</div></template>
                <template #cell-item_name="{ row }"><span class="font-medium">{{ row.item_name }}</span></template>
                <template #cell-sku="{ row }">{{ row.sku || '—' }}</template>
                <template #cell-base_unit="{ row }">{{ row.base_unit || '—' }}</template>
                <template #cell-quantity_received="{ row }">{{ quantity(row.quantity_received) }}</template>
                <template #cell-quantity_returned="{ row }">{{ row.quantity_returned ? quantity(row.quantity_returned) : '—' }}</template>
                <template #cell-average_unit_cost="{ row }">{{ money(row.average_unit_cost) }}</template>
                <template #cell-latest_unit_cost="{ row }">{{ money(row.latest_unit_cost) }}</template>
                <template #cell-purchase_value="{ row }"><span class="font-medium">{{ money(row.purchase_value) }}</span></template>
                <template #cell-last_received_at="{ row }">{{ date(row.last_received_at) }}</template>
            </DataTable>
        </template>

        <template v-else-if="activeTab === 'purchase_orders'">
            <h2 class="font-semibold">Supplier purchase orders</h2>
            <DataTable :columns="currentColumns" :rows="rows" :loading="loading" row-key="id" item-label="purchase orders" empty="No supplier purchase orders match these filters." :on-row-click="openRow">
                <template #cell-number="{ row }"><span class="font-medium">{{ row.number }}</span><div v-if="row.reference" class="text-xs text-muted-foreground">{{ row.reference }}</div></template>
                <template #cell-supplier_name="{ row }"><span class="font-medium">{{ row.supplier_name }}</span><div class="text-xs text-muted-foreground">{{ row.supplier_code || '—' }}</div></template>
                <template #cell-created_at="{ row }">{{ date(row.created_at) }}</template>
                <template #cell-expected_at="{ row }">{{ date(row.expected_at) }}</template>
                <template #cell-received_percent="{ row }">
                    <div v-if="!['draft', 'cancelled'].includes(row.status)" class="flex items-center justify-end gap-2">
                        <div class="h-1.5 w-16 overflow-hidden rounded-full bg-muted"><div class="h-full rounded-full" :class="row.received_percent >= 100 ? 'bg-emerald-500' : 'bg-amber-500'" :style="{ width: `${row.received_percent}%` }"></div></div>
                        <span class="w-9 text-xs tabular-nums text-muted-foreground">{{ row.received_percent }}%</span>
                    </div>
                    <span v-else class="text-muted-foreground">—</span>
                </template>
                <template #cell-subtotal="{ row }">{{ money(row.subtotal) }}</template>
                <template #cell-tax_total="{ row }">{{ row.tax_total ? money(row.tax_total) : '—' }}</template>
                <template #cell-total="{ row }"><span class="font-medium">{{ money(row.total) }}</span></template>
                <template #cell-status="{ row }"><span class="badge" :class="PO_STATUS_TONE[row.status] || 'badge-outline'">{{ row.status_label }}</span></template>
            </DataTable>
        </template>
    </div>
</template>
