<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import {
    Boxes,
    PackageCheck,
    RefreshCw,
    Receipt,
    Scale,
    ShoppingCart,
    Truck,
    Undo2,
    Wallet,
} from 'lucide-vue-next';
import { PurchasingApi, RETURN_REASON_TONE } from '@/lib/purchasing';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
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
const activeTab = ref('overview');
const filters = ref({
    from: monthStart,
    to: today,
    q: '',
    supplier_id: '',
    inventory_item_id: '',
    type: '',
    reason: '',
});
const report = ref({ data: [], meta: { kpis: {}, options: {} } });
const loading = ref(true);
const error = autoHideRef('');

const tabs = [
    { key: 'overview', label: 'Overview', icon: Scale },
    { key: 'purchases', label: 'Purchases', icon: PackageCheck },
    { key: 'returns', label: 'Returns', icon: Undo2 },
    { key: 'by_supplier', label: 'By supplier', icon: Truck },
    { key: 'by_product', label: 'By product', icon: Boxes },
];

const rows = computed(() => report.value.data || []);
const kpis = computed(() => report.value.meta?.kpis || {});
const options = computed(() => report.value.meta?.options || {});

const filterFields = computed(() => {
    const dates = [
        { key: 'from', type: 'date', label: 'From', max: filters.value.to || today },
        { key: 'to', type: 'date', label: 'To', min: filters.value.from || '', max: today },
    ];
    const supplier = { key: 'supplier_id', type: 'select', label: 'Supplier', any: 'All suppliers', options: options.value.suppliers || [] };
    const product = { key: 'inventory_item_id', type: 'select', label: 'Product', any: 'All products', options: options.value.items || [] };
    const search = {
        key: 'q',
        type: 'search',
        placeholder: activeTab.value === 'by_product'
            ? 'Product name or SKU…'
            : 'Document, supplier, reference or product…',
    };

    if (activeTab.value === 'overview') {
        return [...dates, search, supplier, { key: 'type', type: 'select', label: 'Type', any: 'Purchases & returns', options: options.value.types || [] }];
    }
    if (activeTab.value === 'purchases') return [...dates, search, supplier, product];
    if (activeTab.value === 'returns') {
        return [...dates, search, supplier, product, { key: 'reason', type: 'select', label: 'Reason', any: 'All reasons', options: options.value.reasons || [] }];
    }
    if (activeTab.value === 'by_product') return [...dates, search, product, supplier];
    return [...dates, search, supplier];
});

const params = computed(() => {
    const common = ['from', 'to', 'q', 'supplier_id'];
    const keys = activeTab.value === 'overview'
        ? [...common, 'type']
        : activeTab.value === 'returns'
            ? [...common, 'inventory_item_id', 'reason']
            : ['purchases', 'by_product'].includes(activeTab.value)
                ? [...common, 'inventory_item_id']
                : common;

    return {
        tab: activeTab.value,
        ...Object.fromEntries(keys
            .map((key) => [key, filters.value[key]])
            .filter(([, value]) => value !== '' && value !== null && value !== undefined)),
    };
});

const columns = {
    overview: [
        { key: 'type', label: 'Type', sortable: true },
        { key: 'document', label: 'Document', sortable: true },
        { key: 'date', label: 'Date', sortable: true },
        { key: 'supplier_name', label: 'Supplier', sortable: true },
        { key: 'reference', label: 'Reference / reason' },
        { key: 'items', label: 'Items', numeric: true, sortable: true },
        { key: 'subtotal', label: 'Subtotal', numeric: true, sortable: true },
        { key: 'tax_total', label: 'Tax', numeric: true, sortable: true },
        { key: 'net_amount', label: 'Net amount', numeric: true, sortable: true },
    ],
    purchases: [
        { key: 'number', label: 'Receipt', sortable: true },
        { key: 'purchase_order', label: 'Purchase order', sortable: true },
        { key: 'received_at', label: 'Received', sortable: true },
        { key: 'supplier_name', label: 'Supplier', sortable: true },
        { key: 'reference', label: 'Supplier reference' },
        { key: 'items', label: 'Items', numeric: true, sortable: true },
        { key: 'quantity', label: 'Qty', numeric: true, sortable: true },
        { key: 'subtotal', label: 'Subtotal', numeric: true, sortable: true },
        { key: 'tax_total', label: 'Tax', numeric: true, sortable: true },
        { key: 'total', label: 'Total', numeric: true, sortable: true },
        { key: 'due_date', label: 'Due', sortable: true },
    ],
    returns: [
        { key: 'number', label: 'Return', sortable: true },
        { key: 'returned_at', label: 'Returned', sortable: true },
        { key: 'supplier_name', label: 'Supplier', sortable: true },
        { key: 'reason', label: 'Reason', sortable: true },
        { key: 'items', label: 'Items', numeric: true, sortable: true },
        { key: 'quantity', label: 'Qty', numeric: true, sortable: true },
        { key: 'subtotal', label: 'Subtotal', numeric: true, sortable: true },
        { key: 'tax_total', label: 'Tax reversed', numeric: true, sortable: true },
        { key: 'total', label: 'Returned value', numeric: true, sortable: true },
        { key: 'notes', label: 'Notes', muted: true },
    ],
    by_supplier: [
        { key: 'code', label: 'Code', sortable: true },
        { key: 'name', label: 'Supplier', sortable: true },
        { key: 'phone', label: 'Phone' },
        { key: 'purchase_documents', label: 'Purchases', numeric: true, sortable: true },
        { key: 'purchase_total', label: 'Purchase value', numeric: true, sortable: true },
        { key: 'return_documents', label: 'Returns', numeric: true, sortable: true },
        { key: 'return_total', label: 'Returned value', numeric: true, sortable: true },
        { key: 'tax', label: 'Net tax', numeric: true, sortable: true },
        { key: 'net_total', label: 'Net purchases', numeric: true, sortable: true },
    ],
    by_product: [
        { key: 'name', label: 'Product', sortable: true },
        { key: 'sku', label: 'SKU', sortable: true },
        { key: 'unit', label: 'Unit' },
        { key: 'suppliers', label: 'Suppliers', numeric: true, sortable: true },
        { key: 'receipts', label: 'Receipts', numeric: true, sortable: true },
        { key: 'purchased_quantity', label: 'Purchased', numeric: true, sortable: true },
        { key: 'returned_quantity', label: 'Returned', numeric: true, sortable: true },
        { key: 'net_quantity', label: 'Net quantity', numeric: true, sortable: true },
        { key: 'average_cost', label: 'Average cost', numeric: true, sortable: true },
        { key: 'purchase_value', label: 'Purchase value', numeric: true, sortable: true },
        { key: 'return_value', label: 'Return value', numeric: true, sortable: true },
        { key: 'net_value', label: 'Net value', numeric: true, sortable: true },
    ],
};

const currentColumns = computed(() => columns[activeTab.value]);

function card(label, key, icon, tone, moneyValue = false, sub = '') {
    return { label, value: kpis.value[key] ?? 0, icon, tone, money: moneyValue, sub };
}

const kpiCards = computed(() => {
    switch (activeTab.value) {
        case 'purchases':
            return [card('Receipts', 'receipts', Receipt, 'brand'), card('Suppliers', 'suppliers', Truck, 'info'), card('Qty received', 'quantity', Boxes, 'success'), card('Purchase tax', 'tax', Wallet, 'warning', true), card('Purchase value', 'purchases', ShoppingCart, 'brand', true)];
        case 'returns':
            return [card('Returns', 'returns', Undo2, 'brand'), card('Suppliers', 'suppliers', Truck, 'info'), card('Qty returned', 'quantity', Boxes, 'warning'), card('Tax reversed', 'tax', Receipt, 'success', true), card('Returned value', 'returned_value', Wallet, 'warning', true)];
        case 'by_supplier':
            return [card('Suppliers', 'suppliers', Truck, 'brand'), card('Receipts', 'receipts', Receipt, 'info'), card('Purchases', 'purchases', ShoppingCart, 'success', true), card('Returns', 'returns', Undo2, 'warning', true), card('Net purchases', 'net_purchases', Scale, 'brand', true)];
        case 'by_product':
            return [card('Products', 'products', Boxes, 'brand'), card('Suppliers', 'suppliers', Truck, 'info'), card('Purchased quantity', 'purchased_quantity', PackageCheck, 'success'), card('Returned quantity', 'returned_quantity', Undo2, 'warning'), card('Net value', 'net_value', Wallet, 'brand', true)];
        default:
            return [card('Purchase documents', 'purchase_documents', PackageCheck, 'brand'), card('Purchase value', 'purchases', ShoppingCart, 'success', true), card('Return documents', 'return_documents', Undo2, 'warning'), card('Returned value', 'returns', Wallet, 'warning', true), card('Net purchases', 'net_purchases', Scale, 'brand', true)];
    }
});

function date(value) {
    return value ? String(value).replace(/-/g, '/') : '—';
}

function quantity(value) {
    return new Intl.NumberFormat(undefined, { maximumFractionDigits: 4 }).format(Number(value || 0));
}

function signedMoney(value) {
    const amount = Number(value || 0);
    return amount < 0 ? `−${money(Math.abs(amount))}` : money(amount);
}

function openSupplier(row) {
    if (row.supplier_id) router.push({ name: 'purchasing.suppliers.show', params: { id: row.supplier_id } });
}

function openProduct(row) {
    if (row.inventory_item_id) router.push({ name: 'catalogue.inventory.show', params: { id: row.inventory_item_id } });
}

async function load() {
    loading.value = true;
    error.value = '';

    try {
        report.value = await PurchasingApi.purchaseReport(params.value);
    } catch (exception) {
        error.value = exception?.response?.data?.message || 'The purchase report could not be loaded.';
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
                <h1 class="text-2xl font-semibold tracking-tight">Purchase reports</h1>
                <p class="text-sm text-muted-foreground">Received purchases and confirmed supplier returns in one report</p>
            </div>
            <div class="flex flex-wrap items-start gap-2">
                <button class="btn-outline" :disabled="loading" @click="load">
                    <RefreshCw class="size-4" :class="loading ? 'animate-spin' : ''" /> Refresh
                </button>
                <ReportExportActions
                    :target="reportRoot"
                    title="Purchase reports"
                    description="Received purchases and confirmed supplier returns in one report"
                    kicker="Purchase report"
                    :section-title="exportSectionTitle"
                    :reports="tabs"
                    :active-report="activeTab"
                    :select-report="chooseTab"
                    :filename="reportFilename('purchase-report', filters.from, filters.to)"
                    :disabled="loading"
                />
            </div>
        </div>

        <KpiGrid :cols="5">
            <KpiCard v-for="item in kpiCards" :key="item.label" v-bind="item" :loading="loading" />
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

        <DataTable
            :columns="currentColumns"
            :rows="rows"
            :loading="loading"
            row-key="id"
            :item-label="activeTab === 'by_supplier' ? 'suppliers' : activeTab === 'by_product' ? 'products' : 'documents'"
            :empty="activeTab === 'returns' ? 'No confirmed purchase returns match these filters.' : 'No purchases or returns match these filters.'"
            :on-row-click="activeTab === 'by_supplier' ? openSupplier : activeTab === 'by_product' ? openProduct : null"
        >
            <template v-if="activeTab === 'overview'" #cell-type="{ row }">
                <span class="badge" :class="row.type === 'purchase' ? 'badge-success' : 'badge-warning'">{{ row.type_label }}</span>
            </template>
            <template v-if="activeTab === 'overview'" #cell-document="{ row }">
                <span class="font-medium">{{ row.document }}</span>
                <div v-if="row.related_document" class="text-xs text-muted-foreground">{{ row.related_document }}</div>
            </template>
            <template v-if="activeTab === 'overview'" #cell-date="{ row }">{{ date(row.date) }}</template>
            <template v-if="activeTab === 'overview'" #cell-reference="{ row }">{{ row.reference || row.detail || '—' }}</template>
            <template v-if="activeTab === 'overview'" #cell-net_amount="{ row }">
                <span class="font-medium" :class="row.net_amount < 0 ? 'text-amber-600' : ''">{{ signedMoney(row.net_amount) }}</span>
            </template>

            <template #cell-supplier_name="{ row }">
                <span class="font-medium">{{ row.supplier_name }}</span>
                <div class="text-xs text-muted-foreground">{{ row.supplier_code || '—' }}</div>
            </template>

            <template v-if="activeTab === 'purchases'" #cell-number="{ row }"><span class="font-medium">{{ row.number }}</span></template>
            <template v-if="activeTab === 'purchases'" #cell-purchase_order="{ row }">{{ row.purchase_order || '—' }}</template>
            <template v-if="activeTab === 'purchases'" #cell-received_at="{ row }">{{ date(row.received_at) }}</template>
            <template v-if="activeTab === 'purchases'" #cell-reference="{ row }">{{ row.reference || '—' }}</template>
            <template v-if="activeTab === 'purchases'" #cell-quantity="{ row }">{{ quantity(row.quantity) }}</template>
            <template v-if="activeTab === 'purchases'" #cell-due_date="{ row }">{{ date(row.due_date) }}</template>

            <template v-if="activeTab === 'returns'" #cell-number="{ row }"><span class="font-medium">{{ row.number }}</span></template>
            <template v-if="activeTab === 'returns'" #cell-returned_at="{ row }">{{ date(row.returned_at) }}</template>
            <template v-if="activeTab === 'returns'" #cell-reason="{ row }"><span class="badge" :class="RETURN_REASON_TONE[row.reason] || 'badge-outline'">{{ row.reason_label }}</span></template>
            <template v-if="activeTab === 'returns'" #cell-quantity="{ row }">{{ quantity(row.quantity) }}</template>
            <template v-if="activeTab === 'returns'" #cell-notes="{ row }">{{ row.notes || '—' }}</template>

            <template v-if="activeTab === 'by_supplier'" #cell-name="{ row }"><span class="font-medium">{{ row.name }}</span></template>
            <template v-if="activeTab === 'by_product'" #cell-name="{ row }"><span class="font-medium">{{ row.name }}</span></template>
            <template v-if="activeTab === 'by_product'" #cell-sku="{ row }">{{ row.sku || '—' }}</template>
            <template v-if="activeTab === 'by_product'" #cell-unit="{ row }">{{ row.unit || '—' }}</template>
            <template v-if="activeTab === 'by_product'" #cell-purchased_quantity="{ row }">{{ quantity(row.purchased_quantity) }}</template>
            <template v-if="activeTab === 'by_product'" #cell-returned_quantity="{ row }">{{ quantity(row.returned_quantity) }}</template>
            <template v-if="activeTab === 'by_product'" #cell-net_quantity="{ row }">{{ quantity(row.net_quantity) }}</template>

            <template #cell-subtotal="{ row }">{{ money(row.subtotal) }}</template>
            <template #cell-tax_total="{ row }">{{ row.tax_total ? money(row.tax_total) : '—' }}</template>
            <template #cell-total="{ row }"><span class="font-medium">{{ money(row.total) }}</span></template>
            <template #cell-purchase_total="{ row }">{{ money(row.purchase_total) }}</template>
            <template #cell-return_total="{ row }">{{ row.return_total ? money(row.return_total) : '—' }}</template>
            <template #cell-tax="{ row }">{{ signedMoney(row.tax) }}</template>
            <template #cell-net_total="{ row }"><span class="font-medium">{{ signedMoney(row.net_total) }}</span></template>
            <template #cell-average_cost="{ row }">{{ money(row.average_cost) }}</template>
            <template #cell-purchase_value="{ row }">{{ money(row.purchase_value) }}</template>
            <template #cell-return_value="{ row }">{{ row.return_value ? money(row.return_value) : '—' }}</template>
            <template #cell-net_value="{ row }"><span class="font-medium">{{ signedMoney(row.net_value) }}</span></template>
        </DataTable>
    </div>
</template>
