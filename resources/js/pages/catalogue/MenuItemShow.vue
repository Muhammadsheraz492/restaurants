<script setup>
import { setPageTitle } from '@/lib/pageMeta';
import { ref, computed, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { CatalogueApi } from '@/lib/catalogue';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import RecipeEditor from '@/components/RecipeEditor.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import {
    ArrowLeft, Pencil, Copy, Loader2, UtensilsCrossed, Layers,
    CircleDollarSign, Percent, ChefHat, SlidersHorizontal, Eye, X, Plus,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * One menu item in full: what it is, what it sells for, what it costs to make
 * and what a customer can change about it.
 *
 * Food cost is the number this page exists for — a variant priced without
 * reference to its recipe is a guess, and a margin below the line is money
 * lost on every single sale.
 */
const { format } = useMoney();
const route = useRoute();
const router = useRouter();

const item = ref(null);
const loading = ref(true);
const error = autoHideRef('');
// Failures inside a dialog are shown in that dialog, not on the page behind it.
const dialogError = autoHideRef('');
const busy = ref(false);

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        item.value = await CatalogueApi.menuItem(route.params.id);
        setPageTitle(item.value.name);
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load that item.';
    } finally {
        loading.value = false;
    }
}

const variants = computed(() => item.value?.variants ?? []);

const priceFrom = computed(() =>
    variants.value.length ? Math.min(...variants.value.map((v) => v.price)) : 0,
);

/** The worst margin across the variants — the one that decides the risk. */
const worstFoodCost = computed(() => {
    const costed = variants.value.filter((v) => v.food_cost_percent !== null && v.food_cost_percent !== undefined);

    return costed.length ? Math.max(...costed.map((v) => v.food_cost_percent)) : null;
});

const costedCount = computed(() =>
    variants.value.filter((v) => v.food_cost != null && v.food_cost > 0).length,
);

/** The next variant whose cost is still a guess — what the header button offers. */
const firstUncosted = computed(() => variants.value.find((v) => !v.food_cost) || null);

function foodCostTone(percent) {
    if (percent === null || percent === undefined) return 'text-muted-foreground';
    if (percent > 35) return 'font-medium text-destructive';
    if (percent > 28) return 'font-medium text-amber-600';

    return 'text-emerald-600';
}

const variantColumns = [
    { key: 'name', label: 'Variant', sortable: true },
    { key: 'sku', label: 'SKU', sortable: true },
    { key: 'price', label: 'Price', align: 'right', numeric: true, sortable: true },
    { key: 'food_cost', label: 'Food cost', align: 'right', numeric: true },
    { key: 'food_cost_percent', label: 'Food cost %', align: 'right', numeric: true, sortable: true },
    { key: 'margin', label: 'Margin', align: 'right', numeric: true },
    { key: 'is_active', label: 'Status' },
];

const groupColumns = [
    { key: 'name', label: 'Group', sortable: true },
    { key: 'rules', label: 'Rules' },
    { key: 'is_required', label: 'Required' },
];

function openEdit() {
    router.push({ name: 'catalogue.menu-items.edit', params: { id: item.value.id } });
}

/**
 * Writing a recipe happens here, in a dialog — leaving the item's page to do
 * it meant losing sight of the very prices the recipe is judged against.
 */
const editingRecipe = ref(null);

function openRecipe(variant) {
    closeRecipe();
    editingRecipe.value = variant;
}

async function onRecipeSaved() {
    editingRecipe.value = null;
    // Food cost and margin are read off the item, so it has to come back.
    await load();
}

/* ---- Recipe of one variant ---------------------------------------------- */

/**
 * The recipe belongs to a variant, not to the item, so it is read here one
 * variant at a time rather than loaded up front for every row — most of the
 * time somebody opens this page to check a price, not a method.
 */
const recipeOf = ref(null);
const recipe = ref(null);
const recipeLoading = ref(false);

async function viewRecipe(variant) {
    recipeOf.value = variant;
    recipe.value = null;
    recipeLoading.value = true;
    try {
        recipe.value = await CatalogueApi.variantRecipe(variant.id);
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load that recipe.';
        recipeOf.value = null;
    } finally {
        recipeLoading.value = false;
    }
}

function closeRecipe() {
    recipeOf.value = null;
    recipe.value = null;
}

/* ---- Duplicate ---------------------------------------------------------- */

const duplicating = ref(false);

async function confirmDuplicate() {
    busy.value = true;
    dialogError.value = '';
    try {
        const copy = await CatalogueApi.duplicateMenuItem(item.value.id);
        duplicating.value = false;
        // Straight into the copy, which is where the edits are going anyway.
        router.push({ name: 'catalogue.menu-items.edit', params: { id: copy.id } });
    } catch (e) {
        dialogError.value = e.response?.data?.message || 'Could not duplicate that item.';
    } finally {
        busy.value = false;
    }
}
const recipeLineColumns = [
    { key: 'inventory_item', label: 'Ingredient' },
    { key: 'quantity', label: 'Qty', numeric: true },
    { key: 'waste_pct', label: 'Waste', numeric: true },
    { key: 'line_cost', label: 'Cost', numeric: true },
];

</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
            <div class="flex min-w-0 items-center gap-3">
                <router-link class="btn-outline !w-9 !px-0" :to="{ name: 'catalogue.menu-items' }">
                    <ArrowLeft class="size-4" />
                </router-link>
                <div class="min-w-0">
                    <h1 class="flex flex-wrap items-center gap-2 text-2xl font-semibold tracking-tight">
                        {{ item?.name || 'Menu item' }}
                        <span v-if="item" class="badge" :class="item.is_active ? 'badge-success' : 'badge-outline'">
                            {{ item.is_active ? 'Active' : 'Inactive' }}
                        </span>
                        <span v-if="item?.is_active && !item.is_available" class="badge badge-warning">Sold out</span>
                    </h1>
                    <p v-if="item" class="text-sm text-muted-foreground">
                        <code v-if="item.sku" class="rounded bg-muted px-1.5 py-0.5 font-mono text-xs">{{ item.sku }}</code>
                        <span v-if="item.sku"> · </span>{{ item.category || 'Uncategorised' }}
                    </p>
                </div>
            </div>

            <div v-if="item" class="flex shrink-0 items-center gap-2">
                <button class="btn-outline" @click="dialogError = ''; duplicating = true"><Copy class="size-4" /> Duplicate</button>
                <button class="btn-primary" @click="openEdit"><Pencil class="size-4" /> Edit</button>
            </div>
        </div>

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <div v-if="loading" class="flex items-center gap-2 py-10 text-sm text-muted-foreground">
            <Loader2 class="size-4 animate-spin" /> Loading this item…
        </div>

        <template v-else-if="item">
            <KpiGrid :cols="4">
                <KpiCard label="Price from" :value="priceFrom" money tone="brand" :icon="CircleDollarSign" sub="cheapest variant" />
                <KpiCard label="Variants" :value="variants.length" tone="info" :icon="Layers" :sub="`${costedCount} with a recipe`" />
                <KpiCard
                    label="Worst food cost"
                    :value="worstFoodCost === null ? '—' : `${worstFoodCost}%`"
                    emphasise
                    :tone="worstFoodCost === null ? 'muted' : worstFoodCost > 35 ? 'danger' : worstFoodCost > 28 ? 'warning' : 'success'"
                    :icon="Percent"
                    :sub="worstFoodCost === null ? 'no recipes costed yet' : 'across its variants'"
                />
                <KpiCard
                    label="Modifier groups"
                    :value="item.modifier_groups.length"
                    tone="muted"
                    :icon="SlidersHorizontal"
                    sub="choices offered on it"
                />
            </KpiGrid>

            <div class="grid gap-6 lg:grid-cols-3">
                <div class="space-y-6 lg:col-span-2">
                    <!-- Variants: the things actually rung up. -->
                    <div>
                        <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
                            <div>
                                <h2 class="font-semibold text-foreground">Variants</h2>
                                <p class="text-sm text-muted-foreground">
                                    What a customer actually buys — each carries its own code and price
                                </p>
                            </div>
                            <!-- The way in for the next variant still costing nothing. -->
                            <button v-if="firstUncosted" class="btn-outline !h-8 !text-xs" @click="openRecipe(firstUncosted)">
                                <ChefHat class="size-3.5" /> Add recipe
                            </button>
                        </div>

                        <DataTable
                            :columns="variantColumns"
                            :rows="variants"
                            actions
                            item-label="variants"
                            empty="No variants — this item cannot be sold."
                            :page-size="0"
                        >
                            <template #cell-name="{ row: v }">
                                <div class="flex items-center gap-2">
                                    <span class="font-medium text-foreground">{{ v.name }}</span>
                                    <span v-if="v.is_default" class="badge badge-outline">Default</span>
                                </div>
                            </template>

                            <template #cell-sku="{ row: v }">
                                <code v-if="v.sku" class="rounded bg-muted px-1.5 py-0.5 font-mono text-xs">{{ v.sku }}</code>
                                <span v-else class="text-muted-foreground">—</span>
                            </template>

                            <template #cell-price="{ row: v }">
                                <span class="font-medium" :class="v.price ? '' : 'text-destructive'">{{ format(v.price) }}</span>
                            </template>

                            <template #cell-food_cost="{ row: v }">
                                <span v-if="v.food_cost" class="text-muted-foreground">{{ format(v.food_cost) }}</span>
                                <span v-else class="text-xs text-muted-foreground">No recipe</span>
                            </template>

                            <template #cell-food_cost_percent="{ row: v }">
                                <span :class="foodCostTone(v.food_cost_percent)">
                                    {{ v.food_cost_percent === null || v.food_cost_percent === undefined ? '—' : v.food_cost_percent + '%' }}
                                </span>
                            </template>

                            <template #cell-margin="{ row: v }">
                                <span v-if="v.food_cost" :class="v.price - v.food_cost <= 0 ? 'font-medium text-destructive' : ''">
                                    {{ format(v.price - v.food_cost) }}
                                </span>
                                <span v-else class="text-muted-foreground">—</span>
                            </template>

                            <template #cell-is_active="{ row: v }">
                                <span class="badge" :class="v.is_active ? 'badge-success' : 'badge-outline'">
                                    {{ v.is_active ? 'Active' : 'Inactive' }}
                                </span>
                            </template>

                            <template #actions="{ row: v }">
                                <div class="flex items-center justify-end gap-1.5">
                                    <!-- Costed variants get a look at the recipe first;
                                         uncosted ones only need the way in to write one. -->
                                    <button
                                        v-if="v.food_cost"
                                        class="btn-outline !h-8 !px-2 !text-xs"
                                        @click="viewRecipe(v)"
                                    >
                                        <Eye class="size-3.5" />
                                    </button>
                                    <button class="btn-outline !h-8 !px-2 !text-xs" @click="openRecipe(v)">
                                        <component :is="v.food_cost ? Pencil : Plus" class="size-3.5" />
                                        {{ v.food_cost ? 'Edit' : 'Add' }}
                                    </button>
                                </div>
                            </template>
                        </DataTable>
                    </div>

                    <!-- What a customer can change about it. -->
                    <div>
                        <div class="mb-3">
                            <h2 class="font-semibold text-foreground">Modifier groups</h2>
                            <p class="text-sm text-muted-foreground">The choices offered when this item is rung up</p>
                        </div>

                        <DataTable
                            :columns="groupColumns"
                            :rows="item.modifier_groups"
                            item-label="groups"
                            empty="No modifier groups attached — the item is sold exactly as it is."
                            :page-size="0"
                        >
                            <template #cell-name="{ row: g }">
                                <span class="font-medium text-foreground">{{ g.name }}</span>
                            </template>

                            <template #cell-rules="{ row: g }">
                                <span class="text-muted-foreground">
                                    Pick {{ g.min_selections }}–{{ g.max_selections === null ? 'any' : g.max_selections }}
                                </span>
                            </template>

                            <template #cell-is_required="{ row: g }">
                                <span class="badge" :class="g.is_required ? 'badge-warning' : 'badge-outline'">
                                    {{ g.is_required ? 'Required' : 'Optional' }}
                                </span>
                            </template>
                        </DataTable>
                    </div>
                </div>

                <!-- Details -->
                <div class="space-y-6">
                    <div class="card p-5">
                        <h2 class="text-sm font-semibold uppercase tracking-wide text-muted-foreground">Details</h2>

                        <img
                            v-if="item.image_url"
                            :src="item.image_url"
                            alt=""
                            class="mt-4 aspect-video w-full rounded-lg object-cover"
                        />
                        <div
                            v-else
                            class="mt-4 flex aspect-video w-full items-center justify-center rounded-lg bg-muted text-muted-foreground"
                        >
                            <UtensilsCrossed class="size-8" />
                        </div>

                        <dl class="mt-4 space-y-3 text-sm">
                            <div>
                                <dt class="text-xs font-medium text-muted-foreground">Description</dt>
                                <dd class="mt-1 text-muted-foreground">{{ item.description || '—' }}</dd>
                            </div>
                            <div class="flex items-center justify-between gap-2">
                                <dt class="text-muted-foreground">Category</dt>
                                <dd>{{ item.category || 'Uncategorised' }}</dd>
                            </div>
                            <div class="flex items-center justify-between gap-2">
                                <dt class="text-muted-foreground">Tax</dt>
                                <dd>
                                    <template v-if="item.tax">
                                        {{ item.tax.name }} · {{ item.tax.rate }}%
                                        {{ item.tax.is_inclusive ? 'included' : 'on top' }}
                                    </template>
                                    <span v-else class="text-muted-foreground">None</span>
                                </dd>
                            </div>
                            <div class="flex items-center justify-between gap-2">
                                <dt class="text-muted-foreground">Half and half</dt>
                                <dd>{{ item.allows_half_and_half ? 'Allowed' : 'Not allowed' }}</dd>
                            </div>
                            <div class="flex items-center justify-between gap-2">
                                <dt class="text-muted-foreground">Linked inventory</dt>
                                <dd>{{ item.linked_inventory_item || '—' }}</dd>
                            </div>
                            <div class="flex items-center justify-between gap-2">
                                <dt class="text-muted-foreground">Available for sale</dt>
                                <dd>
                                    <span class="badge" :class="item.is_available ? 'badge-success' : 'badge-warning'">
                                        {{ item.is_available ? 'Yes' : 'Sold out' }}
                                    </span>
                                </dd>
                            </div>
                        </dl>
                    </div>
                </div>
            </div>
        </template>

        <!-- Writing the recipe of one variant, without leaving this page. -->
        <RecipeEditor
            v-if="editingRecipe"
            :variant-id="editingRecipe.id"
            :subtitle="`${item?.name} · ${editingRecipe.name}`"
            @close="editingRecipe = null"
            @saved="onRecipeSaved"
        />

        <!-- The recipe behind one variant -->
        <teleport to="body">
            <div v-if="recipeOf" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="closeRecipe"></div>
                <div class="card relative z-10 flex sm:max-h-[85vh] w-full max-w-2xl flex-col sm:overflow-y-auto">
                    <div class="flex items-start justify-between gap-4 border-b pb-4">
                        <div class="min-w-0">
                            <h2 class="text-lg font-semibold text-foreground">{{ item?.name }} · {{ recipeOf.name }}</h2>
                            <p class="mt-0.5 text-sm text-muted-foreground">
                                <template v-if="recipeOf.sku">{{ recipeOf.sku }} · </template>
                                sells at {{ format(recipeOf.price) }}
                            </p>
                        </div>
                        <div class="flex shrink-0 items-center gap-2">
                            <button class="btn-outline !h-8 !px-2 sm:!px-4" title="Edit recipe" @click="openRecipe(recipeOf)">
                                <Pencil class="size-3.5" /> <span class="hidden sm:inline">Edit</span>
                            </button>
                            <button class="btn-ghost !h-8 !w-8 !px-0" @click="closeRecipe"><X class="size-4" /></button>
                        </div>
                    </div>

                    <div v-if="recipeLoading" class="flex items-center gap-2 py-10 text-sm text-muted-foreground">
                        <Loader2 class="size-4 animate-spin" /> Loading this recipe…
                    </div>

                    <template v-else-if="recipe">
                        <div v-if="!recipe.lines.length" class="py-10 text-center text-sm text-muted-foreground">
                            No recipe yet — until there is one, this variant's margin is a guess.
                        </div>

                        <template v-else>
                            <DataTable class="mt-4" :columns="recipeLineColumns" :rows="recipe.lines" :page-size="0" max-height="" item-label="ingredients">
                                <template #cell-inventory_item="{ row: l }"><span class="font-medium text-foreground">{{ l.inventory_item }}</span></template>
                                <template #cell-quantity="{ row: l }">{{ l.quantity }} <span class="text-muted-foreground">{{ l.unit }}</span></template>
                                <template #cell-waste_pct="{ row: l }"><span class="text-muted-foreground">{{ l.waste_pct ? l.waste_pct + '%' : '—' }}</span></template>
                                <template #cell-line_cost="{ row: l }">{{ format(l.line_cost) }}</template>
                                <template #footer>
                                    <tr class="font-bold">
                                        <td colspan="3" class="text-right text-muted-foreground">Food cost</td>
                                        <td class="text-right tabular-nums">{{ format(recipe.food_cost) }}</td>
                                    </tr>
                                </template>
                            </DataTable>

                            <div class="mt-4 grid gap-3 sm:grid-cols-3">
                                <div class="rounded-lg border px-3 py-2">
                                    <div class="text-xs text-muted-foreground">Sells at</div>
                                    <div class="mt-0.5 font-semibold">{{ format(recipe.price) }}</div>
                                </div>
                                <div class="rounded-lg border px-3 py-2">
                                    <div class="text-xs text-muted-foreground">Margin</div>
                                    <div
                                        class="mt-0.5 font-semibold"
                                        :class="recipe.price - recipe.food_cost <= 0 ? 'text-destructive' : ''"
                                    >
                                        {{ format(recipe.price - recipe.food_cost) }}
                                    </div>
                                </div>
                                <div class="rounded-lg border px-3 py-2">
                                    <div class="text-xs text-muted-foreground">Food cost</div>
                                    <div class="mt-0.5 text-lg font-bold" :class="foodCostTone(recipe.food_cost_percent)">
                                        {{ recipe.food_cost_percent === null ? '—' : recipe.food_cost_percent + '%' }}
                                    </div>
                                </div>
                            </div>

                            <div v-if="recipe.notes" class="mt-4">
                                <div class="text-xs font-medium text-muted-foreground">Prep notes</div>
                                <p class="mt-1 text-sm text-muted-foreground">{{ recipe.notes }}</p>
                            </div>
                        </template>
                    </template>
                </div>
            </div>
        </teleport>

        <!-- Duplicate -->
        <teleport to="body">
            <div v-if="duplicating" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="duplicating = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Duplicate {{ item?.name }}?</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        The copy takes its {{ variants.length }} variant{{ variants.length === 1 ? '' : 's' }},
                        their recipes and its modifier groups, with fresh codes. It arrives
                        <strong>inactive</strong> so a half-edited copy never reaches the till, and the photo is
                        not copied.
                    </p>
                    <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="duplicating = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy" @click="confirmDuplicate">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> Duplicate
                        </button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
