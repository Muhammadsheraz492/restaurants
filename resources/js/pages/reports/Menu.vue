<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import {
    BarChart3,
    Boxes,
    CircleDollarSign,
    Layers,
    PackagePlus,
    Percent,
    Puzzle,
    RefreshCw,
    ShoppingCart,
    TrendingUp,
    Trophy,
    UtensilsCrossed,
    Wallet,
} from 'lucide-vue-next';
import { OrderingApi } from '@/lib/ordering';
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
const activeTab = ref('performance');
const filters = ref({
    period: 'today',
    from: today,
    to: today,
    q: '',
    category_id: '',
    menu_item_id: '',
    combo_id: '',
    order_type: '',
    trend_period: 'daily',
});
const report = ref({ data: [], meta: { kpis: {}, options: {}, engineering: null } });
const loading = ref(true);
const error = autoHideRef('');
const selectedModifier = ref(null);
const selectedCombo = ref(null);

const tabs = [
    { key: 'performance', label: 'Menu performance', icon: UtensilsCrossed },
    { key: 'categories', label: 'Category performance', icon: Layers },
    { key: 'profitability', label: 'Item profitability', icon: CircleDollarSign },
    { key: 'modifiers', label: 'Modifiers & add-ons', icon: PackagePlus },
    { key: 'combos', label: 'Combo performance', icon: Boxes },
    { key: 'trends', label: 'Item trends', icon: TrendingUp },
];

const rows = computed(() => report.value.data || []);
const kpis = computed(() => report.value.meta?.kpis || {});
const options = computed(() => report.value.meta?.options || {});

const periodOptions = [
    { value: 'today', label: 'Today' },
    { value: 'yesterday', label: 'Yesterday' },
    { value: 'week', label: 'This week' },
    { value: 'month', label: 'This month' },
    { value: 'custom', label: 'Custom date' },
];

const filterFields = computed(() => {
    const period = { key: 'period', type: 'select', label: 'Period', any: 'Period', options: periodOptions };
    const dates = filters.value.period === 'custom' ? [
        { key: 'from', type: 'date', label: 'From', max: filters.value.to || today },
        { key: 'to', type: 'date', label: 'To', min: filters.value.from || '', max: today },
    ] : [];
    const search = { key: 'q', type: 'search', placeholder: activeTab.value === 'combos' ? 'Combo, code or component…' : 'Menu item, SKU or modifier…' };
    const category = { key: 'category_id', type: 'select', label: 'Category', any: 'All categories', options: options.value.categories || [] };
    const item = { key: 'menu_item_id', type: 'select', label: activeTab.value === 'combos' ? 'Component item' : 'Menu item', any: 'All menu items', options: options.value.menu_items || [] };
    const orderType = { key: 'order_type', type: 'select', label: 'Order type', any: 'All order types', options: options.value.order_types || [] };
    const common = [period, ...dates, search, category, item, orderType];
    if (activeTab.value === 'combos') {
        return [period, ...dates, search,
            { key: 'combo_id', type: 'select', label: 'Combo', any: 'All combos', options: options.value.combos || [] },
            category, item, orderType,
        ];
    }
    if (activeTab.value === 'trends') {
        return [...common, { key: 'trend_period', type: 'select', label: 'Group by', any: 'Daily', options: options.value.trend_periods || [] }];
    }

    return common;
});

function setPreset() {
    if (filters.value.period === 'custom') return;

    const end = new Date();
    const start = new Date(end);
    if (filters.value.period === 'yesterday') {
        start.setDate(start.getDate() - 1);
        end.setDate(end.getDate() - 1);
    } else if (filters.value.period === 'week') {
        const day = start.getDay() || 7;
        start.setDate(start.getDate() - day + 1);
    } else if (filters.value.period === 'month') {
        start.setDate(1);
    }
    filters.value.from = isoDate(start);
    filters.value.to = isoDate(end);
}

const params = computed(() => {
    const keys = ['from', 'to', 'q', 'category_id', 'menu_item_id', 'order_type'];
    if (activeTab.value === 'combos') keys.push('combo_id');
    if (activeTab.value === 'trends') keys.push('trend_period');

    return {
        tab: activeTab.value,
        ...Object.fromEntries(keys
            .map((key) => [key, filters.value[key]])
            .filter(([, value]) => value !== '' && value !== null && value !== undefined && value !== 'auto')),
    };
});

const columns = {
    performance: [
        { key: 'menu_item', label: 'Menu item', sortable: true },
        { key: 'category', label: 'Category', sortable: true },
        { key: 'quantity_sold', label: 'Qty sold', numeric: true, sortable: true },
        { key: 'orders', label: 'Orders', numeric: true, sortable: true },
        { key: 'revenue', label: 'Revenue', numeric: true, sortable: true },
        { key: 'average_price', label: 'Avg price', numeric: true, sortable: true },
        { key: 'sales_percent', label: '% of sales', numeric: true, sortable: true },
        { key: 'gross_profit', label: 'Gross profit', numeric: true, sortable: true },
        { key: 'margin', label: 'Margin', numeric: true, sortable: true },
        { key: 'engineering', label: 'Menu engineering', align: 'right', sortable: true },
    ],
    categories: [
        { key: 'category', label: 'Category', sortable: true },
        { key: 'items', label: 'Items', numeric: true, sortable: true },
        { key: 'quantity_sold', label: 'Qty sold', numeric: true, sortable: true },
        { key: 'orders', label: 'Orders', numeric: true, sortable: true },
        { key: 'revenue', label: 'Revenue', numeric: true, sortable: true },
        { key: 'revenue_percent', label: '% revenue', numeric: true, sortable: true },
        { key: 'food_cost', label: 'Food cost', numeric: true, sortable: true },
        { key: 'gross_profit', label: 'Gross profit', numeric: true, sortable: true },
        { key: 'margin', label: 'Margin', numeric: true, sortable: true },
    ],
    profitability: [
        { key: 'menu_item', label: 'Menu item', sortable: true },
        { key: 'category', label: 'Category', sortable: true },
        { key: 'quantity_sold', label: 'Qty sold', numeric: true, sortable: true },
        { key: 'revenue', label: 'Revenue', numeric: true, sortable: true },
        { key: 'average_price', label: 'Selling price', numeric: true, sortable: true },
        { key: 'recipe_cost', label: 'Recipe cost', numeric: true, sortable: true },
        { key: 'food_cost', label: 'Total food cost', numeric: true, sortable: true },
        { key: 'gross_profit', label: 'Gross profit', numeric: true, sortable: true },
        { key: 'margin', label: 'Margin', numeric: true, sortable: true },
    ],
    modifiers: [
        { key: 'modifier', label: 'Modifier', sortable: true },
        { key: 'group', label: 'Group', sortable: true },
        { key: 'parent_items', label: 'Parent items' },
        { key: 'quantity_sold', label: 'Qty sold', numeric: true, sortable: true },
        { key: 'orders', label: 'Orders', numeric: true, sortable: true },
        { key: 'extra_revenue', label: 'Extra revenue', numeric: true, sortable: true },
        { key: 'food_cost', label: 'Food cost', numeric: true, sortable: true },
        { key: 'gross_profit', label: 'Gross profit', numeric: true, sortable: true },
    ],
    combos: [
        { key: 'combo', label: 'Combo', sortable: true },
        { key: 'category', label: 'Category', sortable: true },
        { key: 'components', label: 'Components' },
        { key: 'sold', label: 'Sold', numeric: true, sortable: true },
        { key: 'orders', label: 'Orders', numeric: true, sortable: true },
        { key: 'component_quantity', label: 'Component qty', numeric: true, sortable: true },
        { key: 'revenue', label: 'Revenue', numeric: true, sortable: true },
        { key: 'average_sale', label: 'Avg combo sale', numeric: true, sortable: true },
        { key: 'food_cost', label: 'Food cost', numeric: true, sortable: true },
        { key: 'gross_profit', label: 'Gross profit', numeric: true, sortable: true },
        { key: 'margin', label: 'Margin', numeric: true, sortable: true },
    ],
    trends: [
        { key: 'period', label: 'Period', sortable: true },
        { key: 'quantity_sold', label: 'Qty sold', numeric: true, sortable: true },
        { key: 'orders', label: 'Orders', numeric: true, sortable: true },
        { key: 'revenue', label: 'Revenue', numeric: true, sortable: true },
        { key: 'food_cost', label: 'Food cost', numeric: true, sortable: true },
        { key: 'gross_profit', label: 'Gross profit', numeric: true, sortable: true },
        { key: 'margin', label: 'Margin', numeric: true, sortable: true },
    ],
};

const currentColumns = computed(() => columns[activeTab.value]);

function card(label, key, icon, tone = 'primary', moneyValue = false, percentValue = false, sub = '') {
    return { label, value: kpis.value[key] ?? 0, icon, tone, money: moneyValue, percent: percentValue, sub };
}

const kpiCards = computed(() => {
    switch (activeTab.value) {
        case 'performance':
            return [
                card('Total menu items', 'total_menu_items', UtensilsCrossed, 'brand'),
                card('Items sold', 'items_sold', ShoppingCart, 'info'),
                card('Total qty sold', 'quantity_sold', Boxes, 'success'),
                card('Menu revenue', 'revenue', CircleDollarSign, 'success', true),
                card('Top selling item', 'top_item', Trophy, 'brand', false, false, `${kpis.value.top_item_quantity || 0} sold`),
            ];
        case 'categories':
            return [card('Categories', 'categories', Layers, 'brand'), card('Items sold', 'items', UtensilsCrossed, 'info'), card('Qty sold', 'quantity_sold', Boxes, 'success'), card('Revenue', 'revenue', Wallet, 'success', true), card('Top category', 'top_category', Trophy, 'brand')];
        case 'profitability':
            return [card('Items', 'items', UtensilsCrossed, 'brand'), card('Revenue', 'revenue', Wallet, 'success', true), card('Food cost', 'food_cost', ShoppingCart, 'warning', true), card('Gross profit', 'gross_profit', CircleDollarSign, 'success', true), card('Overall margin', 'margin', Percent, 'brand', false, true, kpis.value.uncosted_items ? `Excludes ${kpis.value.uncosted_items} item(s) with no recipe` : kpis.value.best_margin_item ? `Best: ${kpis.value.best_margin_item}` : '')];
        case 'modifiers':
            return [card('Modifiers sold', 'modifiers', Puzzle, 'brand'), card('Qty sold', 'quantity_sold', PackagePlus, 'info'), card('Orders', 'orders', ShoppingCart, 'success'), card('Extra revenue', 'extra_revenue', Wallet, 'success', true), card('Top modifier', 'top_modifier', Trophy, 'brand')];
        case 'combos':
            return [card('Combos sold', 'combos', Boxes, 'brand'), card('Combo sales', 'sold', ShoppingCart, 'info'), card('Revenue', 'revenue', Wallet, 'success', true), card('Gross profit', 'gross_profit', CircleDollarSign, 'success', true), card('Top combo', 'top_combo', Trophy, 'brand')];
        default:
            return [card('Menu item', 'item', UtensilsCrossed, 'brand'), card('Periods', 'periods', BarChart3, 'info'), card('Qty sold', 'quantity_sold', Boxes, 'success'), card('Revenue', 'revenue', Wallet, 'success', true), card('Gross profit', 'gross_profit', TrendingUp, 'brand', true)];
    }
});

function number(value) {
    return Number(value || 0).toLocaleString('en-PK', { maximumFractionDigits: 2 });
}

function percent(value) {
    return `${Number(value || 0).toFixed(1)}%`;
}

function engineeringLabel(value) {
    return { star: 'Star', plowhorse: 'Plowhorse', puzzle: 'Puzzle', dog: 'Dog', no_recipe: 'Needs a recipe' }[value] || value;
}

function engineeringClass(value) {
    return { star: 'badge-success', plowhorse: 'badge-warning', puzzle: 'badge', dog: 'badge-outline', no_recipe: 'badge-danger' }[value] || 'badge-outline';
}

function drillCategory(row) {
    if (!row.category_id) return;
    filters.value.category_id = row.category_id;
    activeTab.value = 'performance';
    load();
}

function openMenuItem(row) {
    if (row.menu_item_id) router.push({ name: 'catalogue.menu-items.show', params: { id: row.menu_item_id } });
}

function rowClick(row) {
    if (activeTab.value === 'categories') return drillCategory(row);
    if (activeTab.value === 'modifiers') {
        selectedModifier.value = row;
        return;
    }
    if (activeTab.value === 'combos') {
        selectedCombo.value = row;
        return;
    }
    if (['performance', 'profitability'].includes(activeTab.value)) openMenuItem(row);
}

async function load() {
    setPreset();
    loading.value = true;
    error.value = '';
    selectedModifier.value = null;
    selectedCombo.value = null;

    try {
        report.value = await OrderingApi.menuReport(params.value);
    } catch (exception) {
        error.value = exception?.response?.data?.message || 'The menu report could not be loaded.';
        report.value = { data: [], meta: { ...(report.value.meta || {}), kpis: {}, engineering: null } };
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
                <h1 class="text-2xl font-semibold tracking-tight">Menu reports</h1>
                <p class="text-sm text-muted-foreground">Menu sales, profitability, modifiers, combos and demand trends</p>
            </div>
            <div class="flex flex-wrap items-start gap-2">
                <button class="btn-outline" :disabled="loading" @click="load">
                    <RefreshCw class="size-4" :class="loading ? 'animate-spin' : ''" /> Refresh
                </button>
                <ReportExportActions
                    :target="reportRoot"
                    title="Menu reports"
                    description="Menu sales, profitability, modifiers, combos and demand trends"
                    kicker="Menu report"
                    :section-title="exportSectionTitle"
                    :reports="tabs"
                    :active-report="activeTab"
                    :select-report="chooseTab"
                    :filename="reportFilename('menu-report', filters.from, filters.to)"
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
            :item-label="activeTab === 'categories' ? 'categories' : activeTab === 'modifiers' ? 'modifiers' : activeTab === 'combos' ? 'combos' : activeTab === 'trends' ? 'periods' : 'menu items'"
            :empty="activeTab === 'modifiers' ? 'No modifiers were sold in this period.' : activeTab === 'combos' ? 'No combos were sold in this period.' : 'No completed menu-item sales match these filters.'"
            :on-row-click="activeTab === 'trends' ? null : rowClick"
        >
            <template #cell-menu_item="{ row }"><span class="font-medium">{{ row.menu_item }}</span><div class="text-xs text-muted-foreground">{{ row.sku || '—' }}</div></template>
            <template #cell-category="{ row }"><span :class="activeTab === 'categories' ? 'font-medium' : ''">{{ row.category }}</span><div v-if="activeTab === 'categories'" class="text-xs text-muted-foreground">Click to view its items</div></template>
            <template #cell-revenue="{ row }"><span class="font-medium">{{ money(row.revenue) }}</span></template>
            <template #cell-average_price="{ row }">{{ money(row.average_price) }}</template>
            <template #cell-sales_percent="{ row }">{{ percent(row.sales_percent) }}</template>
            <template #cell-revenue_percent="{ row }">{{ percent(row.revenue_percent) }}</template>
            <template #cell-recipe_cost="{ row }"><span v-if="row.recipe_cost === null" class="text-muted-foreground">No recipe</span><template v-else>{{ money(row.recipe_cost) }}</template></template>
            <template #cell-food_cost="{ row }">{{ money(row.food_cost) }}</template>
            <template #cell-gross_profit="{ row }"><span v-if="row.gross_profit === null" class="text-muted-foreground" title="No recipe cost">—</span><span v-else :class="row.gross_profit < 0 ? 'text-destructive' : 'font-medium'">{{ money(row.gross_profit) }}</span></template>
            <template #cell-margin="{ row }"><span v-if="row.margin === null" class="text-muted-foreground" title="No recipe cost">—</span><span v-else :class="row.margin < 0 ? 'text-destructive' : ''">{{ percent(row.margin) }}</span><div v-if="row.margin !== null && row.uncosted_revenue > 0" class="text-xs text-muted-foreground">excl. {{ money(row.uncosted_revenue) }} uncosted</div></template>
            <template #cell-engineering="{ row }"><span class="badge" :class="engineeringClass(row.engineering)">{{ engineeringLabel(row.engineering) }}</span></template>
            <template #cell-parent_items="{ row }"><span class="line-clamp-2 max-w-72" :title="row.parent_items">{{ row.parent_items || '—' }}</span><div class="text-xs text-muted-foreground">Click for item breakdown</div></template>
            <template #cell-extra_revenue="{ row }"><span class="font-medium">{{ money(row.extra_revenue) }}</span></template>
            <template #cell-combo="{ row }"><span class="font-medium">{{ row.combo }}</span><div class="text-xs text-muted-foreground">{{ row.code || '—' }}</div></template>
            <template #cell-components="{ row }"><span class="line-clamp-2 max-w-72" :title="row.components">{{ row.components || '—' }}</span><div class="text-xs text-muted-foreground">Click for component breakdown</div></template>
            <template #cell-average_sale="{ row }">{{ money(row.average_sale) }}</template>
        </DataTable>

        <section v-if="selectedModifier" class="space-y-3">
            <div><h2 class="font-semibold">{{ selectedModifier.modifier }} by menu item</h2><p class="text-sm text-muted-foreground">Quantity and extra revenue from each parent item</p></div>
            <DataTable :columns="[{ key: 'menu_item', label: 'Menu item', sortable: true }, { key: 'quantity_sold', label: 'Qty sold', numeric: true, sortable: true }, { key: 'orders', label: 'Orders', numeric: true, sortable: true }, { key: 'revenue', label: 'Extra revenue', numeric: true, sortable: true }]" :rows="selectedModifier.breakdown || []" row-key="id" item-label="menu items" max-height="max-h-80" :on-row-click="openMenuItem">
                <template #cell-menu_item="{ row }"><span class="font-medium">{{ row.menu_item }}</span></template>
                <template #cell-revenue="{ row }">{{ money(row.revenue) }}</template>
            </DataTable>
        </section>

        <section v-if="selectedCombo" class="space-y-3">
            <div><h2 class="font-semibold">{{ selectedCombo.combo }} components</h2><p class="text-sm text-muted-foreground">Allocated combo revenue, recipe cost and profit by component</p></div>
            <DataTable :columns="[{ key: 'component', label: 'Component', sortable: true }, { key: 'quantity', label: 'Qty', numeric: true, sortable: true }, { key: 'revenue', label: 'Revenue', numeric: true, sortable: true }, { key: 'food_cost', label: 'Food cost', numeric: true, sortable: true }, { key: 'gross_profit', label: 'Gross profit', numeric: true, sortable: true }]" :rows="selectedCombo.breakdown || []" row-key="id" item-label="components" max-height="max-h-80" :on-row-click="openMenuItem">
                <template #cell-component="{ row }"><span class="font-medium">{{ row.component }}</span></template>
                <template #cell-revenue="{ row }">{{ money(row.revenue) }}</template>
                <template #cell-food_cost="{ row }">{{ money(row.food_cost) }}</template>
                <template #cell-gross_profit="{ row }"><span :class="row.gross_profit < 0 ? 'text-destructive' : 'font-medium'">{{ money(row.gross_profit) }}</span></template>
            </DataTable>
        </section>
    </div>
</template>
