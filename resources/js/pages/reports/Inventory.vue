<script setup>
import { localToday, localMonthStart } from '@/lib/dates';
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { InventoryApi, STOCK_MOVEMENT_PILLS } from '@/lib/inventory';
import { useMoney } from '@/composables/useMoney';
import FilterBar from '@/components/FilterBar.vue';
import DataTable from '@/components/DataTable.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import ReportExportActions from '@/components/print/ReportExportActions.vue';
import { reportFilename } from '@/lib/reportExport';
import {
    Archive, ArrowDownToLine, ArrowLeftRight, BarChart3, Boxes, CalendarClock,
    Clock3, DollarSign, Factory, Package, PackageCheck, PackageOpen, PackageX,
    RefreshCw, Scale, ScrollText, ShieldAlert, ShoppingCart, Trash2, Utensils,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const router = useRouter();
const { format } = useMoney();
const today = () => localToday();
const monthStart = () => localMonthStart();

const tabs = [
    { key: 'current', label: 'Current stock', icon: Boxes, description: 'Live stock, value and reorder status' },
    { key: 'ledger', label: 'Stock ledger', icon: ScrollText, description: 'Every stock movement with running balance' },
    { key: 'valuation', label: 'Stock valuation', icon: DollarSign, description: 'Inventory value with batch drilldown' },
    { key: 'low_stock', label: 'Low & out', icon: PackageX, description: 'Items below their reorder level' },
    { key: 'movement', label: 'Product movement', icon: ArrowLeftRight, description: 'Receipts, usage and closing over the selected period' },
    { key: 'usage', label: 'Usage & consumption', icon: Utensils, description: 'Recipe, staff meal and complimentary usage' },
    { key: 'losses', label: 'Loss & adjustments', icon: ShieldAlert, description: 'Wastage, damage, expiry and corrections' },
    { key: 'batches', label: 'Batch & expiry', icon: CalendarClock, description: 'Batch quantities and expiry risk' },
];
const activeTab = ref('current');
const filters = ref({ from: monthStart(), to: today(), q: '', category_id: '', inventory_item_id: '', batch: '', type: '', reference_type: '', created_by: '', status: '', loss_type: '', expiry: '' });
const report = ref({ data: [], meta: { kpis: {}, options: {}, details: {} } });
const loading = ref(true);
const error = autoHideRef('');
const selectedMovement = ref(null);
const selectedUsage = ref(null);
const selectedValuation = ref(null);
const options = computed(() => report.value.meta?.options || {});
const kpis = computed(() => report.value.meta?.kpis || {});
const rows = computed(() => activeTab.value === 'current' && filters.value.status ? (report.value.data || []).filter((row) => row.status === filters.value.status) : (report.value.data || []));

const fieldsByTab = {
    current: ['q', 'category_id', 'status'], ledger: ['from', 'to', 'q', 'category_id', 'inventory_item_id', 'type'],
    valuation: ['q', 'category_id'], low_stock: ['q', 'category_id', 'status'], movement: ['from', 'to', 'q', 'category_id', 'inventory_item_id'],
    usage: ['from', 'to', 'q', 'category_id', 'inventory_item_id'], losses: ['from', 'to', 'q', 'category_id', 'inventory_item_id', 'loss_type'],
    batches: ['q', 'category_id', 'inventory_item_id', 'expiry'],
};
const filterFields = computed(() => fieldsByTab[activeTab.value].map((key) => {
    if (key === 'q') return { key, type: 'search', placeholder: 'Product, SKU or category…' };
    if (key === 'from' || key === 'to') return { key, type: 'date', label: key === 'from' ? 'From' : 'To' };
    const labels = { category_id: 'Category', inventory_item_id: 'Product', batch: 'Batch', type: 'Movement type', reference_type: 'Reference type', created_by: 'User', status: 'Status', loss_type: 'Loss type', expiry: 'Expiry' };
    const optionKeys = { category_id: 'categories', inventory_item_id: 'items', batch: 'batches', type: 'movement_types', reference_type: 'reference_types', created_by: 'users', status: 'statuses', loss_type: 'loss_types', expiry: 'expiry_periods' };
    return { key, type: 'select', label: labels[key], options: options.value[optionKeys[key]] || [], any: `All ${labels[key].toLowerCase()}` };
}));
const tab = computed(() => tabs.find((item) => item.key === activeTab.value) || tabs[0]);

function card(label, amount, icon, tone, sub, money = false) { return { label, value: amount || 0, icon, tone, sub, money }; }
const kpiCards = computed(() => {
    switch (activeTab.value) {
        case 'ledger': return [card('Entries', kpis.value.entries, ScrollText, 'brand', 'ledger rows in range'), card('Opening qty', kpis.value.opening_qty, Archive, 'muted', 'before selected period'), card('Qty in', kpis.value.in_qty, ArrowDownToLine, 'success', 'received or adjusted in'), card('Qty out', kpis.value.out_qty, ArrowDownToLine, 'danger', 'sold, used or written off'), card('Net value', kpis.value.net_value, Scale, 'info', 'in value less out value', true)];
        case 'valuation': return [card('Inventory value', kpis.value.total_value, DollarSign, 'success', 'current stock at batch cost', true), card('Items valued', kpis.value.items, Boxes, 'brand', 'items with stock'), card('Active batches', kpis.value.batches, Package, 'info', 'batches holding stock'), card('Largest item', kpis.value.largest_value, BarChart3, 'warning', 'highest item value', true), card('Average cost', kpis.value.average_cost, Factory, 'muted', 'mixed base units', true)];
        case 'low_stock': return [card('Low stock', kpis.value.low, ShieldAlert, 'warning', 'at or below reorder level'), card('Out of stock', kpis.value.out, PackageX, 'danger', 'nothing available'), card('Below reorder', kpis.value.below_reorder, PackageOpen, 'brand', 'needs replenishment'), card('Critical', kpis.value.critical, ShieldAlert, 'danger', 'at or below half reorder'), card('Shortage', kpis.value.shortage, ArrowDownToLine, 'muted', 'base units to reorder')];
        case 'movement': return [card('Items', kpis.value.items, Boxes, 'brand', 'included in the period'), card('Total in', kpis.value.total_in, ArrowDownToLine, 'success', 'receipts and additions'), card('Total out', kpis.value.total_out, ArrowDownToLine, 'danger', 'sales and consumption'), card('Movement', kpis.value.movement, ArrowLeftRight, 'info', 'in plus out'), card('Fast movers', kpis.value.fast, BarChart3, 'warning', `${kpis.value.slow || 0} slow · ${kpis.value.no_movement || 0} none`)];
        case 'usage': return [card('Usage cost', kpis.value.cost, DollarSign, 'danger', 'cost of outgoing usage', true), card('Recipe usage', kpis.value.recipe_usage, Utensils, 'brand', 'sale-linked stock usage'), card('Staff meals', kpis.value.staff_meal, ShoppingCart, 'warning', 'staff meal quantity'), card('Complimentary', kpis.value.complimentary, PackageCheck, 'info', 'complimentary quantity'), card('Other usage', kpis.value.other_usage, ArrowLeftRight, 'muted', 'other outgoing movements')];
        case 'losses': return [card('Total loss', kpis.value.total_loss, Trash2, 'danger', 'wastage, damage and expiry', true), card('Wastage', kpis.value.wastage, Trash2, 'warning', 'wastage cost', true), card('Expired', kpis.value.expired, Clock3, 'danger', 'expired stock cost', true), card('Damage', kpis.value.damage, ShieldAlert, 'danger', 'damaged stock cost', true), card('Adjustments', kpis.value.adjustment_difference, Scale, 'info', `${format(kpis.value.staff_complimentary || 0)} staff/comps`, true)];
        case 'batches': return [card('Active batches', kpis.value.batches, Package, 'brand', 'with stock remaining'), card('Expired', kpis.value.expired, PackageX, 'danger', format(kpis.value.expired_value || 0)), card('Expiring soon', kpis.value.expiring_soon, CalendarClock, 'warning', format(kpis.value.next7_value || 0)), card('Expired value', kpis.value.expired_value, DollarSign, 'danger', 'remaining stock', true), card('Next 7 days', kpis.value.next7_value, Clock3, 'warning', 'remaining stock value', true)];
        default: return [card('Items', kpis.value.items, Boxes, 'brand', 'tracked in inventory'), card('Stock value', kpis.value.total_value, DollarSign, 'success', 'on hand right now', true), card('Low stock', kpis.value.low_stock, ShieldAlert, 'warning', 'at or below reorder level'), card('Out of stock', kpis.value.out_of_stock, PackageX, 'danger', 'nothing available'), card('Expiring soon', kpis.value.expiring_soon, CalendarClock, 'warning', 'within seven days')];
    }
});

const columns = {
    current: [{ key: 'name', label: 'Product', sortable: true }, { key: 'category', label: 'Category', muted: true }, { key: 'available', label: 'Available', numeric: true, sortable: true }, { key: 'base_unit', label: 'Unit' }, { key: 'avg_cost', label: 'Avg cost', numeric: true }, { key: 'stock_value', label: 'Stock value', numeric: true, sortable: true }, { key: 'reorder_level', label: 'Reorder level', numeric: true }, { key: 'status', label: 'Status', align: 'right', sortable: true }],
    ledger: [{ key: 'business_date', label: 'Date', sortable: true }, { key: 'product', label: 'Product', sortable: true }, { key: 'batch', label: 'Batch', muted: true }, { key: 'movement', label: 'Movement' }, { key: 'reference', label: 'Reference', muted: true }, { key: 'qty_in', label: 'Qty in', numeric: true }, { key: 'qty_out', label: 'Qty out', numeric: true }, { key: 'balance', label: 'Balance', numeric: true }, { key: 'unit_cost', label: 'Unit cost', numeric: true }, { key: 'user', label: 'User', muted: true }],
    valuation: [{ key: 'product', label: 'Product', sortable: true }, { key: 'qty', label: 'Qty', numeric: true, sortable: true }, { key: 'unit', label: 'Unit' }, { key: 'cost_per_unit', label: 'Cost / unit', numeric: true }, { key: 'stock_value', label: 'Stock value', numeric: true, sortable: true }, { key: 'share_percent', label: '% of value', numeric: true }],
    low_stock: [{ key: 'name', label: 'Product', sortable: true }, { key: 'current', label: 'Current', numeric: true, sortable: true }, { key: 'reorder_level', label: 'Reorder level', numeric: true }, { key: 'shortage', label: 'Shortage', numeric: true }, { key: 'status', label: 'Status', align: 'right', sortable: true }],
    movement: [{ key: 'product', label: 'Product', sortable: true }, { key: 'total_in', label: 'Total in', numeric: true }, { key: 'total_out', label: 'Total out', numeric: true }, { key: 'closing', label: 'Closing', numeric: true }, { key: 'movement', label: 'Movement', numeric: true }, { key: 'movement_class', label: 'Speed', align: 'right' }],
    usage: [{ key: 'product', label: 'Product', sortable: true }, { key: 'recipe_usage', label: 'Recipe usage', numeric: true }, { key: 'staff_meal', label: 'Staff meal', numeric: true }, { key: 'complimentary', label: 'Complimentary', numeric: true }, { key: 'other_usage', label: 'Other usage', numeric: true }, { key: 'total_usage', label: 'Total usage', numeric: true }, { key: 'cost', label: 'Cost', numeric: true, sortable: true }],
    losses: [{ key: 'business_date', label: 'Date', sortable: true }, { key: 'product', label: 'Product', sortable: true }, { key: 'loss_type', label: 'Type' }, { key: 'batch', label: 'Batch', muted: true }, { key: 'quantity', label: 'Qty', numeric: true }, { key: 'value', label: 'Value', numeric: true }, { key: 'reason', label: 'Reason', muted: true }, { key: 'user', label: 'User', muted: true }],
    batches: [{ key: 'product', label: 'Product', sortable: true }, { key: 'batch', label: 'Batch' }, { key: 'received_at', label: 'Received' }, { key: 'initial_qty', label: 'Initial qty', numeric: true }, { key: 'remaining', label: 'Remaining', numeric: true }, { key: 'unit', label: 'Unit' }, { key: 'unit_cost', label: 'Unit cost', numeric: true }, { key: 'expiry', label: 'Expiry', sortable: true }, { key: 'days_left', label: 'Days left', numeric: true }, { key: 'status', label: 'Status', align: 'right' }],
};

function money(amount) { return format(Number(amount) || 0); }
function quantity(amount) { return Number(amount || 0).toLocaleString(undefined, { maximumFractionDigits: 4 }); }
function statusLabel(value) { return ({ in_stock: 'In stock', low_stock: 'Low stock', out_of_stock: 'Out of stock' }[value] || value || '—'); }
function movementClassLabel(value) { return ({ fast: 'Fast mover', slow: 'Slow mover', no_movement: 'No movement' }[value] || value || '—'); }
function statusClass(value) { return ({ in_stock: 'badge-success', low_stock: 'badge-warning', out_of_stock: 'badge-danger', expired: 'badge-danger', expiring_soon: 'badge-warning', good: 'badge-success', no_expiry: 'badge-outline' }[value] || 'badge-outline'); }
function movementPill(type) { return STOCK_MOVEMENT_PILLS[type] || 'bg-muted text-muted-foreground'; }
function requestParams() {
    const params = { tab: activeTab.value };
    fieldsByTab[activeTab.value].forEach((key) => { const value = filters.value[key]; if (value !== undefined && value !== null && value !== '') params[key] = value; });
    return params;
}
async function load() {
    loading.value = true; error.value = '';
    try {
        const response = await InventoryApi.inventoryReport(requestParams());
        report.value = response;
        if (selectedMovement.value && !(response.data || []).some((row) => row.id === selectedMovement.value.id)) selectedMovement.value = null;
        if (selectedUsage.value && !(response.data || []).some((row) => row.id === selectedUsage.value.id)) selectedUsage.value = null;
        if (selectedValuation.value && !(response.data || []).some((row) => row.id === selectedValuation.value.id)) selectedValuation.value = null;
    } catch (exception) {
        error.value = exception?.response?.data?.message || 'The inventory report could not be loaded.';
        report.value = { data: [], meta: { kpis: {}, options: options.value, details: {} } };
    } finally { loading.value = false; }
}
async function chooseTab(key) { activeTab.value = key; selectedMovement.value = null; selectedUsage.value = null; selectedValuation.value = null; await load(); }
function openStock(row) { const id = row.inventory_item_id || row.id; if (id) router.push({ name: 'inventory.stock.show', params: { id } }); }
function detailsFor(key, id) { return report.value.meta?.details?.[key]?.[id] || []; }
const movementDetails = computed(() => selectedMovement.value ? detailsFor('movement_breakdown', selectedMovement.value.inventory_item_id) : []);
const usageDetails = computed(() => selectedUsage.value ? (report.value.meta?.details?.recipe_breakdown || []).filter((row) => row.inventory_item_id === selectedUsage.value.inventory_item_id) : []);
const valuationDetails = computed(() => selectedValuation.value ? (report.value.meta?.details?.batches || []).filter((row) => row.inventory_item_id === selectedValuation.value.inventory_item_id) : []);
onMounted(load);

// Print / Save PDF export the tab on screen (components/print/ReportExportActions.vue).
const reportRoot = ref(null);
const exportSectionTitle = computed(() => tabs.find((item) => item.key === activeTab.value)?.label || '');
</script>

<template>
    <div ref="reportRoot">
        <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
            <div><h1 class="text-2xl font-semibold tracking-tight">Inventory reports</h1><p class="text-sm text-muted-foreground">Stock position, movements, valuation, usage, losses and expiry</p></div>
            <div class="flex flex-wrap items-start gap-2">
                <button class="btn-outline" :disabled="loading" @click="load"><RefreshCw class="size-4" :class="loading ? 'animate-spin' : ''" /> Refresh</button>
                <ReportExportActions
                    :target="reportRoot"
                    title="Inventory reports"
                    description="Stock position, movements, valuation, usage, losses and expiry"
                    kicker="Inventory report"
                    :section-title="exportSectionTitle"
                    :reports="tabs"
                    :active-report="activeTab"
                    :select-report="chooseTab"
                    :filename="reportFilename('inventory-report', filters.from, filters.to)"
                    :disabled="loading"
                />
            </div>
        </div>

        <KpiGrid :cols="5"><KpiCard v-for="card in kpiCards" :key="card.label" v-bind="card" :loading="loading" /></KpiGrid>

        <div class="mb-4 flex gap-1 overflow-x-auto border-b pb-px">
            <button v-for="item in tabs" :key="item.key" type="button" class="tab shrink-0" :class="activeTab === item.key ? 'tab-active' : ''" @click="chooseTab(item.key)"><component :is="item.icon" class="size-4" /> {{ item.label }}</button>
        </div>
        <p class="mb-3 text-sm text-muted-foreground">{{ tab.description }}</p>
        <FilterBar v-model="filters" :fields="filterFields" label-position="top" @change="load" />
        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive">{{ error }}</p>

        <template v-if="activeTab === 'current'"><DataTable :columns="columns.current" :rows="rows" :loading="loading" row-key="id" item-label="items" empty="No current stock matches these filters." :on-row-click="openStock">
            <template #cell-name="{ row }"><div class="font-medium text-foreground">{{ row.name }}</div><div class="text-xs text-muted-foreground">{{ row.sku || 'No SKU' }} · {{ row.batches }} batch{{ row.batches === 1 ? '' : 'es' }}</div></template>
            <template #cell-available="{ row }"><span :class="row.available <= 0 ? 'font-medium text-destructive' : ''">{{ quantity(row.available) }}</span></template><template #cell-avg_cost="{ row }">{{ money(row.avg_cost) }}</template><template #cell-stock_value="{ row }"><span class="font-medium">{{ money(row.stock_value) }}</span></template><template #cell-status="{ row }"><span class="badge" :class="statusClass(row.status)">{{ statusLabel(row.status) }}</span></template>
        </DataTable></template>

        <template v-else-if="activeTab === 'ledger'"><DataTable :columns="columns.ledger" :rows="rows" :loading="loading" row-key="id" item-label="entries" empty="No stock movements match these filters." :on-row-click="openStock">
            <template #cell-product="{ row }"><span class="font-medium">{{ row.product }}</span><div class="text-xs text-muted-foreground">{{ row.category || 'Uncategorised' }}</div></template><template #cell-movement="{ row }"><span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium" :class="movementPill(row.movement_type)">{{ row.movement }}</span></template><template #cell-qty_in="{ row }"><span class="text-emerald-600">{{ row.qty_in ? '+' + quantity(row.qty_in) : '—' }}</span><span v-if="row.qty_in"> {{ row.unit }}</span></template><template #cell-qty_out="{ row }"><span class="text-destructive">{{ row.qty_out ? '−' + quantity(row.qty_out) : '—' }}</span><span v-if="row.qty_out"> {{ row.unit }}</span></template><template #cell-balance="{ row }">{{ quantity(row.balance) }} {{ row.unit }}</template><template #cell-unit_cost="{ row }">{{ money(row.unit_cost) }}</template>
        </DataTable></template>

        <template v-else-if="activeTab === 'valuation'"><DataTable :columns="columns.valuation" :rows="rows" :loading="loading" row-key="id" item-label="items" empty="No inventory valuation rows found." :on-row-click="(row) => selectedValuation = row">
            <template #cell-product="{ row }"><span class="font-medium">{{ row.product }}</span><div class="text-xs text-muted-foreground">{{ row.batch_count }} batch{{ row.batch_count === 1 ? '' : 'es' }} · click for detail</div></template><template #cell-qty="{ row }">{{ quantity(row.qty) }}</template><template #cell-cost_per_unit="{ row }">{{ money(row.cost_per_unit) }}</template><template #cell-stock_value="{ row }"><span class="font-medium">{{ money(row.stock_value) }}</span></template><template #cell-share_percent="{ row }">{{ Number(row.share_percent).toFixed(2) }}%</template>
        </DataTable><div v-if="selectedValuation" class="mt-4 table-card"><div class="border-b px-5 py-3"><h2 class="font-semibold">Batch valuation · {{ selectedValuation.product }}</h2><p class="text-sm text-muted-foreground">Cost layers currently holding stock</p></div><DataTable :columns="[{ key: 'batch', label: 'Batch' }, { key: 'qty', label: 'Qty', numeric: true }, { key: 'unit', label: 'Unit' }, { key: 'cost_per_unit', label: 'Cost / unit', numeric: true }, { key: 'stock_value', label: 'Value', numeric: true }, { key: 'expiry', label: 'Expiry' }]" :rows="valuationDetails" :loading="loading" row-key="id" item-label="batches" max-height="" empty="No active batches for this item."><template #cell-qty="{ row }">{{ quantity(row.qty) }}</template><template #cell-cost_per_unit="{ row }">{{ money(row.cost_per_unit) }}</template><template #cell-stock_value="{ row }">{{ money(row.stock_value) }}</template></DataTable></div></template>

        <template v-else-if="activeTab === 'low_stock'"><DataTable :columns="columns.low_stock" :rows="rows" :loading="loading" row-key="id" item-label="items" empty="No low or out-of-stock items match these filters." :on-row-click="openStock"><template #cell-name="{ row }"><span class="font-medium">{{ row.name }}</span><div class="text-xs text-muted-foreground">{{ row.category || 'Uncategorised' }} · {{ row.sku || 'No SKU' }} · {{ row.base_unit || '—' }}</div></template><template #cell-current="{ row }"><span class="font-medium text-destructive">{{ quantity(row.current) }} {{ row.base_unit }}</span></template><template #cell-reorder_level="{ row }">{{ quantity(row.reorder_level) }} {{ row.base_unit }}</template><template #cell-shortage="{ row }">{{ quantity(row.shortage) }} {{ row.base_unit }}</template><template #cell-status="{ row }"><span class="badge" :class="statusClass(row.status)">{{ statusLabel(row.status) }}</span></template></DataTable></template>

        <template v-else-if="activeTab === 'movement'"><DataTable :columns="columns.movement" :rows="rows" :loading="loading" row-key="id" item-label="items" empty="No movement data found for this period." :on-row-click="(row) => selectedMovement = row"><template #cell-product="{ row }"><span class="font-medium">{{ row.product }}</span><div class="text-xs text-muted-foreground">{{ row.unit }} · click for breakdown</div></template><template #cell-total_in="{ row }">{{ quantity(row.total_in) }}</template><template #cell-total_out="{ row }">{{ quantity(row.total_out) }}</template><template #cell-closing="{ row }">{{ quantity(row.closing) }}</template><template #cell-movement="{ row }">{{ quantity(row.movement) }}</template><template #cell-movement_class="{ row }"><span class="badge" :class="row.movement_class === 'fast' ? 'badge-warning' : row.movement_class === 'no_movement' ? 'badge-outline' : 'badge-success'">{{ movementClassLabel(row.movement_class) }}</span></template></DataTable><div v-if="selectedMovement" class="mt-4 table-card"><div class="border-b px-5 py-3"><h2 class="font-semibold">Movement breakdown · {{ selectedMovement.product }}</h2><p class="text-sm text-muted-foreground">{{ report.meta?.from }} to {{ report.meta?.to }}</p></div><DataTable :columns="[{ key: 'movement', label: 'Movement' }, { key: 'qty_in', label: 'Qty in', numeric: true }, { key: 'qty_out', label: 'Qty out', numeric: true }, { key: 'value', label: 'Value', numeric: true }]" :rows="movementDetails" :loading="loading" row-key="id" item-label="movement types" max-height="" empty="No movement breakdown available."><template #cell-movement="{ row }"><span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium" :class="movementPill(row.movement_type)">{{ row.movement }}</span></template><template #cell-qty_in="{ row }">{{ quantity(row.qty_in) }}</template><template #cell-qty_out="{ row }">{{ quantity(row.qty_out) }}</template><template #cell-value="{ row }">{{ money(row.value) }}</template></DataTable></div></template>

        <template v-else-if="activeTab === 'usage'"><DataTable :columns="columns.usage" :rows="rows" :loading="loading" row-key="id" item-label="products" empty="No usage or consumption was recorded in this period." :on-row-click="(row) => selectedUsage = row"><template #cell-product="{ row }"><span class="font-medium">{{ row.product }}</span><div class="text-xs text-muted-foreground">{{ row.unit }} · click for recipe detail</div></template><template #cell-recipe_usage="{ row }">{{ quantity(row.recipe_usage) }}</template><template #cell-staff_meal="{ row }">{{ quantity(row.staff_meal) }}</template><template #cell-complimentary="{ row }">{{ quantity(row.complimentary) }}</template><template #cell-other_usage="{ row }">{{ quantity(row.other_usage) }}</template><template #cell-total_usage="{ row }"><span class="font-medium">{{ quantity(row.total_usage) }}</span></template><template #cell-cost="{ row }">{{ money(row.cost) }}</template></DataTable><div v-if="selectedUsage" class="mt-4 table-card"><div class="border-b px-5 py-3"><h2 class="font-semibold">Recipe usage detail · {{ selectedUsage.product }}</h2><p class="text-sm text-muted-foreground">Expected ingredient use from completed order recipes</p></div><DataTable :columns="[{ key: 'recipe', label: 'Recipe' }, { key: 'quantity', label: 'Qty', numeric: true }, { key: 'cost', label: 'Cost', numeric: true }]" :rows="usageDetails" :loading="loading" row-key="id" item-label="recipes" max-height="" empty="No recipe lines are attached to completed sales in this period."><template #cell-quantity="{ row }">{{ quantity(row.quantity) }}</template><template #cell-cost="{ row }">{{ money(row.cost) }}</template></DataTable></div></template>

        <template v-else-if="activeTab === 'losses'"><DataTable :columns="columns.losses" :rows="rows" :loading="loading" row-key="id" item-label="entries" empty="No losses or adjustments were recorded in this period."><template #cell-product="{ row }"><span class="font-medium">{{ row.product }}</span><div class="text-xs text-muted-foreground">{{ row.category || 'Uncategorised' }} · {{ row.unit || '—' }}</div></template><template #cell-loss_type="{ row }"><span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium" :class="movementPill(row.type)">{{ row.loss_type }}</span></template><template #cell-quantity="{ row }">{{ quantity(row.quantity) }} {{ row.unit }}</template><template #cell-value="{ row }"><span class="font-medium">{{ money(row.value) }}</span></template></DataTable></template>

        <template v-else-if="activeTab === 'batches'"><DataTable :columns="columns.batches" :rows="rows" :loading="loading" row-key="id" item-label="batches" empty="No active stock batches match these filters." :on-row-click="openStock"><template #cell-product="{ row }"><span class="font-medium">{{ row.product }}</span><div class="text-xs text-muted-foreground">{{ row.category || 'Uncategorised' }}</div></template><template #cell-initial_qty="{ row }">{{ quantity(row.initial_qty) }}</template><template #cell-remaining="{ row }"><span :class="row.status === 'expired' ? 'text-destructive font-medium' : ''">{{ quantity(row.remaining) }}</span></template><template #cell-unit_cost="{ row }">{{ money(row.unit_cost) }}</template><template #cell-days_left="{ row }">{{ row.days_left === null ? '—' : row.days_left }}</template><template #cell-status="{ row }"><span class="badge" :class="statusClass(row.status)">{{ row.status === 'expiring_soon' ? 'Expiring soon' : row.status === 'no_expiry' ? 'No expiry' : row.status }}</span></template></DataTable></template>
    </div>
</template>
