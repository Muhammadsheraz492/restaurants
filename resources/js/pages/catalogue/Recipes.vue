<script setup>
import { useAuthStore } from '@/stores/auth';
import { ref, computed, onMounted } from 'vue';
import { CatalogueApi } from '@/lib/catalogue';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import RecipeEditor from '@/components/RecipeEditor.vue';
import {
    Plus, Pencil, Eye, X, Loader2, ChefHat, ClipboardCheck, ClipboardX, Percent,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';
const auth = useAuthStore();

/**
 * Recipes — what each thing on the menu is actually made of.
 *
 * A recipe belongs to a VARIANT, so that is what each row is. The list opens on
 * the variants that HAVE one; the ones that do not are still counted in the
 * KPIs — their margin is a guess — and the Recipe filter is how you find them.
 */
const { format } = useMoney();

const rows = ref([]);
const kpis = ref(null);
const categories = ref([]);
const loading = ref(true);
const error = autoHideRef('');

// The list is a list of RECIPES, so it opens on the variants that have one.
// The state filter is how you go looking for the ones that do not.
const filters = ref({ q: '', category_id: '', state: 'costed' });

const fields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Item, variant, SKU or category…' },
    {
        key: 'category_id',
        type: 'select',
        label: 'Category',
        any: 'All categories',
        options: categories.value.map((c) => ({ value: String(c.id), label: c.name })),
    },
    {
        key: 'state',
        type: 'select',
        label: 'Recipe',
        any: 'Every variant',
        options: [
            { value: 'costed', label: 'Has a recipe' },
            { value: 'missing', label: 'No recipe yet' },
            { value: 'high', label: 'Food cost over 35%' },
        ],
    },
]);

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const [res, cats] = await Promise.all([
            CatalogueApi.recipes({
                q: filters.value.q || undefined,
                category_id: filters.value.category_id || undefined,
                state: filters.value.state || undefined,
            }),
            CatalogueApi.categories(),
        ]);
        rows.value = res.data;
        kpis.value = res.meta?.kpis ?? null;
        categories.value = cats;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load recipes.';
    } finally {
        loading.value = false;
    }
}

const columns = [
    { key: 'menu_item', label: 'Item', sortable: true },
    // The recipe belongs to the VARIANT, so it gets a column of its own rather
    // than a line of small print under the product's name.
    { key: 'variant', label: 'Variant', sortable: true },
    { key: 'category', label: 'Category', muted: true, sortable: true },
    { key: 'price', label: 'Price', align: 'right', numeric: true, sortable: true },
    { key: 'food_cost', label: 'Food cost', align: 'right', numeric: true, sortable: true },
    { key: 'food_cost_percent', label: 'Food cost %', align: 'right', numeric: true, sortable: true },
    { key: 'margin', label: 'Margin', align: 'right', numeric: true, sortable: true },
    { key: 'has_recipe', label: 'Recipe' },
];
const seesCost = computed(() => auth.can('catalogue.costs.view'));
const shownColumns = computed(() => columns.filter((c) => seesCost.value || !['price', 'food_cost', 'food_cost_percent', 'margin', 'cost_per_base_unit', 'value', 'unit_cost', 'selling_price'].includes(c.key)));

/** Where the margin sits: healthy, watch it, or losing money. */
function costTone(percent) {
    if (percent === null || percent === undefined) return 'text-muted-foreground';
    if (percent > 35) return 'font-medium text-destructive';
    if (percent > 28) return 'font-medium text-amber-600';

    return 'text-emerald-600';
}

/* ---- Editor dialog ------------------------------------------------------ */

// A recipe is a handful of rows against one variant; it never needed a screen
// of its own to leave this list for.
const editing = ref(null);

function openBuilder(row) {
    closeShow();
    editing.value = { variantId: row.variant_id, subtitle: `${row.menu_item} · ${row.variant}` };
}

function openCreate() {
    editing.value = { variantId: null, subtitle: '' };
}

function onSaved() {
    editing.value = null;
    load();
}

/* ---- Show dialog -------------------------------------------------------- */

const viewing = ref(null);
const detail = ref(null);
const detailLoading = ref(false);

async function openShow(row) {
    viewing.value = row;
    detail.value = null;
    detailLoading.value = true;
    try {
        detail.value = await CatalogueApi.variantRecipe(row.variant_id);
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load that recipe.';
    } finally {
        detailLoading.value = false;
    }
}

function closeShow() {
    viewing.value = null;
    detail.value = null;
}
// Recipe lines (shared DataTable). Cost shows only to roles that see costs.
const recipeLineColumns = computed(() => [
    { key: 'inventory_item', label: 'Ingredient' },
    { key: 'quantity', label: 'Qty', numeric: true },
    { key: 'waste_pct', label: 'Waste', numeric: true },
    ...(seesCost.value ? [{ key: 'line_cost', label: 'Cost', numeric: true }] : []),
]);

</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Recipes</h1>
                <p class="text-sm text-muted-foreground">
                    What each thing on the menu is made of — and what it costs to make
                </p>
            </div>
            <button v-if="auth.can('catalogue.recipes.edit')" class="btn-primary" @click="openCreate"><Plus class="size-4" /> New recipe</button>
        </div>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard label="Sellable variants" :value="kpis.total" tone="brand" :icon="ChefHat" sub="that could carry a recipe" />
            <KpiCard label="With a recipe" :value="kpis.costed" tone="success" :icon="ClipboardCheck" sub="their cost is known" />
            <KpiCard label="No recipe" :value="kpis.missing" tone="warning" :icon="ClipboardX" sub="margin is a guess" />
            <KpiCard
                v-if="seesCost"
                label="Over 35%"
                :value="kpis.high_cost"
                tone="danger"
                :icon="Percent"
                :sub="kpis.average_food_cost === null ? 'nothing costed yet' : `${kpis.average_food_cost}% average`"
            />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="shownColumns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="recipes"
            empty="No recipes match these filters."
            :on-row-click="openShow"
            row-key="variant_id"
        >
            <template #cell-menu_item="{ row: r }">
                <span class="font-medium text-foreground">{{ r.menu_item }}</span>
            </template>

            <template #cell-variant="{ row: r }">
                <div>{{ r.variant }}</div>
                <code v-if="r.sku" class="rounded bg-muted px-1.5 py-0.5 font-mono text-xs">{{ r.sku }}</code>
            </template>

            <template #cell-category="{ row: r }">
                <span :class="r.category ? '' : 'text-muted-foreground'">{{ r.category || 'Uncategorised' }}</span>
            </template>

            <template #cell-price="{ row: r }">{{ format(r.price) }}</template>

            <template #cell-food_cost="{ row: r }">
                <span v-if="r.has_recipe">{{ format(r.food_cost) }}</span>
                <span v-else class="text-muted-foreground">—</span>
            </template>

            <template #cell-food_cost_percent="{ row: r }">
                <span :class="costTone(r.food_cost_percent)">
                    {{ r.food_cost_percent === null ? '—' : r.food_cost_percent + '%' }}
                </span>
            </template>

            <template #cell-margin="{ row: r }">
                <span v-if="r.margin !== null" :class="r.margin <= 0 ? 'font-medium text-destructive' : ''">
                    {{ format(r.margin) }}
                </span>
                <span v-else class="text-muted-foreground">—</span>
            </template>

            <template #cell-has_recipe="{ row: r }">
                <span v-if="r.has_recipe" class="badge badge-success">
                    {{ r.lines_count }} ingredient{{ r.lines_count === 1 ? '' : 's' }}
                </span>
                <span v-else class="badge badge-warning">Not costed</span>
            </template>

            <template #actions="{ row: r }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openShow(r)"><Eye class="size-4" /> View recipe</button>
                        <button v-if="auth.can('catalogue.recipes.edit')" class="menu-item" @click="close(); openBuilder(r)">
                            <Pencil class="size-4" /> {{ r.has_recipe ? 'Edit recipe' : 'Create recipe' }}
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>

        <!-- Show dialog -->
        <teleport to="body">
            <div v-if="viewing" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="closeShow"></div>
                <div class="card relative z-10 flex sm:max-h-[85vh] w-full max-w-2xl flex-col sm:overflow-y-auto">
                    <div class="flex items-start justify-between gap-4 border-b pb-4">
                        <div class="min-w-0">
                            <h2 class="text-lg font-semibold text-foreground">{{ viewing.menu_item }}</h2>
                            <p class="mt-0.5 text-sm text-muted-foreground">
                                {{ viewing.variant }}<template v-if="viewing.sku"> · {{ viewing.sku }}</template>
                                <template v-if="seesCost">· sells at {{ format(viewing.price) }}</template>
                            </p>
                        </div>
                        <div class="flex shrink-0 items-center gap-2">
                            <button v-if="auth.can('catalogue.recipes.edit')" class="btn-outline !h-8" @click="openBuilder(viewing)">
                                <Pencil class="size-3.5" /> {{ viewing.has_recipe ? 'Edit' : 'Create' }}
                            </button>
                            <button class="btn-ghost !h-8 !w-8 !px-0" @click="closeShow"><X class="size-4" /></button>
                        </div>
                    </div>

                    <div v-if="detailLoading" class="flex items-center gap-2 py-10 text-sm text-muted-foreground">
                        <Loader2 class="size-4 animate-spin" /> Loading this recipe…
                    </div>

                    <template v-else-if="detail">
                        <div v-if="!detail.lines.length" class="py-10 text-center text-sm text-muted-foreground">
                            No recipe yet.<template v-if="seesCost"> Until there is one, this variant's margin is a guess.</template>
                        </div>

                        <template v-else>
                            <DataTable class="mt-4" :columns="recipeLineColumns" :rows="detail.lines" :page-size="0" max-height="" item-label="ingredients">
                                <template #cell-inventory_item="{ row: l }"><span class="font-medium text-foreground">{{ l.inventory_item }}</span></template>
                                <template #cell-quantity="{ row: l }">{{ l.quantity }} <span class="text-muted-foreground">{{ l.unit }}</span></template>
                                <template #cell-waste_pct="{ row: l }"><span class="text-muted-foreground">{{ l.waste_pct ? l.waste_pct + '%' : '—' }}</span></template>
                                <template #cell-line_cost="{ row: l }">{{ format(l.line_cost) }}</template>
                                <template v-if="seesCost" #footer>
                                    <tr class="font-bold">
                                        <td colspan="3" class="text-right text-muted-foreground">Food cost</td>
                                        <td class="text-right tabular-nums">{{ format(detail.food_cost) }}</td>
                                    </tr>
                                </template>
                            </DataTable>

                            <div v-if="seesCost" class="mt-4 grid gap-3 sm:grid-cols-3">
                                <div class="rounded-lg border px-3 py-2">
                                    <div class="text-xs text-muted-foreground">Sells at</div>
                                    <div class="mt-0.5 font-semibold">{{ format(detail.price) }}</div>
                                </div>
                                <div class="rounded-lg border px-3 py-2">
                                    <div class="text-xs text-muted-foreground">Margin</div>
                                    <div class="mt-0.5 font-semibold" :class="detail.price - detail.food_cost <= 0 ? 'text-destructive' : ''">
                                        {{ format(detail.price - detail.food_cost) }}
                                    </div>
                                </div>
                                <div class="rounded-lg border px-3 py-2">
                                    <div class="text-xs text-muted-foreground">Food cost</div>
                                    <div class="mt-0.5 text-lg font-bold" :class="costTone(detail.food_cost_percent)">
                                        {{ detail.food_cost_percent === null ? '—' : detail.food_cost_percent + '%' }}
                                    </div>
                                </div>
                            </div>

                            <div v-if="detail.notes" class="mt-4">
                                <div class="text-xs font-medium text-muted-foreground">Prep notes</div>
                                <p class="mt-1 text-sm text-muted-foreground">{{ detail.notes }}</p>
                            </div>
                        </template>
                    </template>
                </div>
            </div>
        </teleport>

        <!-- Writing one: the same dialog, whether the variant is known yet. -->
        <RecipeEditor
            v-if="editing"
            :variant-id="editing.variantId"
            :subtitle="editing.subtitle"
            @close="editing = null"
            @saved="onSaved"
        />
    </div>
</template>
