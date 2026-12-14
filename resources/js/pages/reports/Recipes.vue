<script setup>
import { computed, onMounted, ref } from 'vue';
import { ChefHat, ClipboardList, History, Loader2, PackageSearch, RefreshCw, TrendingUp } from 'lucide-vue-next';
import { RecipeReportsApi } from '@/lib/recipeReports';
import { useMoney } from '@/composables/useMoney';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import DataTable from '@/components/DataTable.vue';
import ReportExportActions from '@/components/print/ReportExportActions.vue';
import { reportFilename } from '@/lib/reportExport';
import { autoHideRef } from '@/lib/autoHide';

const { format: money } = useMoney();

const isoDate = (date) => {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');

    return `${year}-${month}-${day}`;
};

const today = isoDate(new Date());
const monthStart = isoDate(new Date(new Date().getFullYear(), new Date().getMonth(), 1));
const filters = ref({ from: monthStart, to: today, category_id: '', inventory_item_id: '', q: '' });
const loading = ref(true);
const error = autoHideRef('');
const activeTab = ref('overview');
const report = ref({ overview: [], breakdown: [], usage: [], profitability: [], history: [], options: {} });
const meta = ref({ kpis: {}, notes: {} });

const tabs = [
    { key: 'overview', label: 'Recipe overview', icon: ChefHat },
    { key: 'breakdown', label: 'Ingredient breakdown', icon: ClipboardList },
    { key: 'usage', label: 'Ingredient usage', icon: PackageSearch },
    { key: 'profitability', label: 'Cost & profitability', icon: TrendingUp },
    { key: 'history', label: 'Cost history', icon: History },
];

const selectOptions = (rows, label = 'name') => (rows || []).map((row) => ({ value: row.id, label: row[label] }));
const filterFields = computed(() => {
    const search = { key: 'q', type: 'search', placeholder: activeTab.value === 'usage' || activeTab.value === 'history' ? 'Search ingredients…' : 'Search recipes…' };
    const dates = [
        { key: 'from', type: 'date', label: 'From', max: filters.value.to },
        { key: 'to', type: 'date', label: 'To', min: filters.value.from },
    ];
    const category = { key: 'category_id', type: 'select', label: 'Menu category', any: 'All menu categories', options: selectOptions(report.value.options?.categories) };
    const ingredient = { key: 'inventory_item_id', type: 'select', label: 'Ingredient', any: 'All ingredients', options: selectOptions(report.value.options?.inventory_items) };

    if (activeTab.value === 'overview' || activeTab.value === 'profitability') return [search, category];
    if (activeTab.value === 'breakdown') return [search, category, ingredient];
    if (activeTab.value === 'usage') return [...dates, search, ingredient];

    return [...dates, search, ingredient];
});

const params = computed(() => {
    const keys = activeTab.value === 'overview' || activeTab.value === 'profitability'
        ? ['q', 'category_id']
        : activeTab.value === 'breakdown'
            ? ['q', 'category_id', 'inventory_item_id']
            : ['from', 'to', 'q', 'inventory_item_id'];

    return Object.fromEntries(keys
        .map((key) => [key, filters.value[key]])
        .filter(([, value]) => value !== '' && value !== null && value !== undefined));
});
const kpis = computed(() => meta.value.kpis || {});
const pct = (value) => value === null || value === undefined ? '—' : `${Number(value).toFixed(2)}%`;
const qty = (value) => value === null || value === undefined ? '—' : Number(value).toLocaleString('en-PK', { maximumFractionDigits: 4 });
const date = (value) => value ? String(value).replace(/-/g, '/') : '—';
const signedMoney = (value) => {
    if (value === null || value === undefined) return '—';
    return Number(value) < 0 ? `−${money(Math.abs(Number(value)))}` : money(value);
};

const overviewColumns = [
    { key: 'menu_item', label: 'Menu item', sortable: true },
    { key: 'variant', label: 'Variant', sortable: true },
    { key: 'category', label: 'Category', sortable: true },
    { key: 'recipe_cost', label: 'Recipe cost', numeric: true, sortable: true },
    { key: 'price', label: 'Selling price', numeric: true, sortable: true },
    { key: 'food_cost_percent', label: 'Food cost %', numeric: true, sortable: true },
    { key: 'margin', label: 'Margin', numeric: true, sortable: true },
    { key: 'yield', label: 'Yield', numeric: true, sortable: true },
];
const breakdownColumns = [
    { key: 'menu_item', label: 'Menu item', sortable: true },
    { key: 'variant', label: 'Variant', sortable: true },
    { key: 'ingredient', label: 'Ingredient', sortable: true },
    { key: 'quantity', label: 'Qty', numeric: true, sortable: true },
    { key: 'unit', label: 'Unit', sortable: true },
    { key: 'quantity_base', label: 'Base qty', numeric: true, sortable: true },
    { key: 'base_unit', label: 'Base unit', sortable: true },
    { key: 'waste_percent', label: 'Waste %', numeric: true, sortable: true },
    { key: 'unit_cost', label: 'Unit cost', numeric: true, sortable: true },
    { key: 'line_cost', label: 'Line cost', numeric: true, sortable: true },
];
const usageColumns = [
    { key: 'ingredient', label: 'Ingredient', sortable: true },
    { key: 'quantity_used', label: 'Consumed', numeric: true, sortable: true },
    { key: 'base_unit', label: 'Base unit', sortable: true },
    { key: 'orders', label: 'Orders', numeric: true, sortable: true },
    { key: 'unit_cost', label: 'Avg unit cost', numeric: true, sortable: true },
    { key: 'consumed_cost', label: 'Consumed cost', numeric: true, sortable: true },
];
const profitabilityColumns = [
    { key: 'menu_item', label: 'Menu item', sortable: true },
    { key: 'variant', label: 'Variant', sortable: true },
    { key: 'price', label: 'Selling price', numeric: true, sortable: true },
    { key: 'recipe_cost', label: 'Recipe cost', numeric: true, sortable: true },
    { key: 'food_cost_percent', label: 'Food cost %', numeric: true, sortable: true },
    { key: 'margin', label: 'Margin', numeric: true, sortable: true },
    { key: 'margin_percent', label: 'Margin %', numeric: true, sortable: true },
    { key: 'ingredients_count', label: 'Ingredients', numeric: true, sortable: true },
];
const historyColumns = [
    { key: 'date', label: 'Date', sortable: true },
    { key: 'kind', label: 'Type', sortable: true },
    { key: 'event', label: 'Event', sortable: true },
    { key: 'item', label: 'Ingredient / recipe', sortable: true },
    { key: 'quantity_base', label: 'Qty', numeric: true, sortable: true },
    { key: 'base_unit', label: 'Unit', sortable: true },
    { key: 'unit_cost', label: 'Unit cost', numeric: true, sortable: true },
    { key: 'value', label: 'Value', numeric: true, sortable: true },
    { key: 'reference', label: 'Reference' },
];

async function load() {
    loading.value = true;
    error.value = '';

    try {
        const response = await RecipeReportsApi.index(params.value);
        report.value = response.data || report.value;
        meta.value = response.meta || { kpis: {}, notes: {} };
    } catch (exception) {
        error.value = exception?.response?.data?.message || 'The recipe report could not be loaded.';
        report.value = { overview: [], breakdown: [], usage: [], profitability: [], history: [], options: report.value.options || {} };
    } finally {
        loading.value = false;
    }
}

async function chooseTab(key) {
    activeTab.value = key;
    await load();
}

onMounted(load);

// Print / Save PDF export the tab on screen (components/print/ReportExportActions.vue).
const reportRoot = ref(null);
const exportSectionTitle = computed(() => tabs.find((item) => item.key === activeTab.value)?.label || '');
</script>

<template>
    <div ref="reportRoot">
        <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Recipe reports</h1>
                <p class="text-sm text-muted-foreground">Recipe cost, ingredients consumed, margin and cost changes</p>
            </div>
            <div class="flex flex-wrap items-start gap-2">
                <button class="btn-outline" :disabled="loading" @click="load">
                    <Loader2 v-if="loading" class="size-4 animate-spin" />
                    <RefreshCw v-else class="size-4" />
                    Refresh
                </button>
                <ReportExportActions
                    :target="reportRoot"
                    title="Recipe reports"
                    description="Recipe cost, ingredients consumed, margin and cost changes"
                    kicker="Recipe report"
                    :section-title="exportSectionTitle"
                    :reports="tabs"
                    :active-report="activeTab"
                    :select-report="chooseTab"
                    :filename="reportFilename('recipe-report', filters.from, filters.to)"
                    :disabled="loading"
                />
            </div>
        </div>

        <KpiGrid :cols="5">
            <KpiCard label="Costed recipes" :value="kpis.recipes || 0" :icon="ChefHat" tone="brand" :loading="loading" sub="sellable variants with a recipe" />
            <KpiCard label="Missing recipes" :value="kpis.missing || 0" :icon="ClipboardList" tone="warning" :loading="loading" sub="variants needing ingredients" />
            <KpiCard label="Average food cost" :value="pct(kpis.average_food_cost_percent)" :icon="TrendingUp" tone="info" :loading="loading" sub="across costed recipes" />
            <KpiCard label="Average margin" :value="kpis.average_margin || 0" :icon="TrendingUp" tone="success" :loading="loading" money sub="selling price less recipe cost" />
            <KpiCard label="Ingredient usage cost" :value="kpis.ingredient_usage_cost || 0" :icon="PackageSearch" tone="danger" :loading="loading" money sub="sold recipes in selected dates" />
        </KpiGrid>

        <div class="mb-4 flex gap-1 overflow-x-auto border-b pb-px">
            <button v-for="tab in tabs" :key="tab.key" class="tab shrink-0" :class="activeTab === tab.key ? 'tab-active' : ''" @click="chooseTab(tab.key)">
                <component :is="tab.icon" class="size-4" /> {{ tab.label }}
            </button>
        </div>

        <FilterBar
            v-model="filters"
            :fields="filterFields"
            label-position="top"
            @change="load"
        />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive">{{ error }}</p>

        <template v-if="activeTab === 'overview'">
            <h2 class="mb-3 font-semibold">Recipe overview</h2>
            <DataTable :columns="overviewColumns" :rows="report.overview" :loading="loading" row-key="variant_id" :page-size="25" item-label="recipes" empty="No menu variants found for these filters.">
                <template #cell-menu_item="{ row }"><span class="font-medium">{{ row.menu_item }}</span></template>
                <template #cell-recipe_cost="{ row }">{{ row.recipe_cost === null ? 'Not costed' : money(row.recipe_cost) }}</template>
                <template #cell-price="{ row }">{{ money(row.price) }}</template>
                <template #cell-food_cost_percent="{ row }">{{ pct(row.food_cost_percent) }}</template>
                <template #cell-margin="{ row }">{{ row.margin === null ? '—' : money(row.margin) }}</template>
                <template #cell-yield="{ row }">{{ row.yield === null ? '—' : `${qty(row.yield)} ${row.yield_unit}` }}</template>
            </DataTable>
            <p class="mt-2 text-xs text-muted-foreground">Yield is one portion because recipes are attached to sellable variants.</p>
        </template>

        <template v-else-if="activeTab === 'breakdown'">
            <h2 class="mb-3 font-semibold">Ingredient breakdown</h2>
            <DataTable :columns="breakdownColumns" :rows="report.breakdown" :loading="loading" row-key="id" :page-size="25" item-label="recipe lines" empty="No recipe ingredients found for these filters.">
                <template #cell-menu_item="{ row }"><span class="font-medium">{{ row.menu_item }}</span></template>
                <template #cell-quantity="{ row }">{{ qty(row.quantity) }}</template>
                <template #cell-quantity_base="{ row }">{{ qty(row.quantity_base) }}</template>
                <template #cell-waste_percent="{ row }">{{ Number(row.waste_percent).toFixed(2) }}%</template>
                <template #cell-unit_cost="{ row }">{{ money(row.unit_cost) }}</template>
                <template #cell-line_cost="{ row }">{{ money(row.line_cost) }}</template>
            </DataTable>
        </template>

        <template v-else-if="activeTab === 'usage'">
            <h2 class="mb-3 font-semibold">Ingredient usage</h2>
            <DataTable :columns="usageColumns" :rows="report.usage" :loading="loading" row-key="inventory_item_id" :page-size="25" item-label="ingredients" empty="No recipe ingredient usage was recorded in this date range.">
                <template #cell-ingredient="{ row }"><span class="font-medium">{{ row.ingredient }}</span></template>
                <template #cell-quantity_used="{ row }">{{ qty(row.quantity_used) }}</template>
                <template #cell-unit_cost="{ row }">{{ money(row.unit_cost) }}</template>
                <template #cell-consumed_cost="{ row }">{{ money(row.consumed_cost) }}</template>
            </DataTable>
            <p class="mt-2 text-xs text-muted-foreground">Usage is based on sale movements created when completed orders deducted recipe stock.</p>
        </template>

        <template v-else-if="activeTab === 'profitability'">
            <h2 class="mb-3 font-semibold">Cost &amp; profitability</h2>
            <DataTable :columns="profitabilityColumns" :rows="report.profitability" :loading="loading" row-key="variant_id" :page-size="25" item-label="recipes" empty="No costed recipes found for these filters.">
                <template #cell-menu_item="{ row }"><span class="font-medium">{{ row.menu_item }}</span></template>
                <template #cell-price="{ row }">{{ money(row.price) }}</template>
                <template #cell-recipe_cost="{ row }">{{ money(row.recipe_cost) }}</template>
                <template #cell-food_cost_percent="{ row }">{{ pct(row.food_cost_percent) }}</template>
                <template #cell-margin="{ row }"><span :class="row.margin < 0 ? 'text-destructive font-medium' : ''">{{ money(row.margin) }}</span></template>
                <template #cell-margin_percent="{ row }">{{ pct(row.margin_percent) }}</template>
            </DataTable>
        </template>

        <template v-else>
            <h2 class="mb-3 font-semibold">Cost history</h2>
            <p v-if="meta.notes?.history_available === false" class="mb-3 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                Recipe cost history is not enabled on this server yet. Run <code>php artisan migrate --force</code> after deploying the latest code.
            </p>
            <DataTable :columns="historyColumns" :rows="report.history" :loading="loading" row-key="id" :page-size="25" item-label="cost events" empty="No ingredient cost events found in this date range.">
                <template #cell-date="{ row }">{{ date(row.date) }}</template>
                <template #cell-kind="{ row }"><span class="badge">{{ row.kind }}</span></template>
                <template #cell-item="{ row }"><span class="font-medium">{{ row.item }}</span></template>
                <template #cell-quantity_base="{ row }">{{ row.quantity_base === null ? '—' : qty(row.quantity_base) }}</template>
                <template #cell-unit_cost="{ row }">{{ money(row.unit_cost) }}</template>
                <template #cell-value="{ row }">{{ signedMoney(row.value) }}</template>
            </DataTable>
            <p class="mt-2 text-xs text-muted-foreground">{{ meta.notes?.history }}</p>
        </template>
    </div>
</template>
