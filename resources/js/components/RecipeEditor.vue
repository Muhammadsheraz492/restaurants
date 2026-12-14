<script setup>
import { useAuthStore } from '@/stores/auth';
import { ref, computed, onMounted } from 'vue';
import { CatalogueApi } from '@/lib/catalogue';
import { useMoney } from '@/composables/useMoney';
import SearchableSelect from '@/components/SearchableSelect.vue';
import NumberInput from '@/components/NumberInput.vue';
import { Save, Plus, Trash2, Loader2, X } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const auth = useAuthStore();

/**
 * Writing a recipe, in a dialog.
 *
 * It never had a screen of its own worth leaving the list for — the recipe is
 * a handful of rows against one variant, so it is edited where the variant is
 * already on show: the recipe list, or the item's page.
 *
 * Two ways in. With a variant the recipe loads straight away; without one the
 * item is chosen first and its variants offered, because a recipe belongs to a
 * VARIANT — a Large and a Regular are not made of the same amount of anything.
 */
const props = defineProps({
    /** Editing a known variant; leave null to have the dialog ask for one. */
    variantId: { type: [Number, String], default: null },
    /** Shown under the title when the caller already knows what this is. */
    subtitle: { type: String, default: '' },
});

const emit = defineEmits(['close', 'saved']);

const { format } = useMoney();

const variantId = ref(props.variantId || '');
const picking = !props.variantId;

const loading = ref(true);
const saving = ref(false);
const error = autoHideRef('');
const price = ref(0);
const notes = ref('');
const items = ref([]);
const units = ref([]);
const lines = ref([]);
let ingredientsRequest = null;

// Every variant that does NOT have a recipe yet — the only ones worth offering
// on a NEW recipe. An existing one is edited from its own row.
const uncosted = ref([]);
const menuVariants = ref(0);
const menuItemId = ref('');
const loadingRecipe = ref(false);

const menuItemOptions = computed(() => {
    const seen = new Map();
    for (const r of uncosted.value) {
        if (!seen.has(r.menu_item_id)) {
            seen.set(r.menu_item_id, { value: r.menu_item_id, label: r.menu_item, hint: r.category || '' });
        }
    }

    return [...seen.values()];
});

const variants = computed(() => uncosted.value.filter((r) => r.menu_item_id === menuItemId.value));

const variantOptions = computed(() =>
    variants.value.map((v) => ({ value: v.variant_id, label: v.variant, hint: seesCost.value ? format(v.price) : '' })),
);

// Line costs, food cost and price only for "Costs & margins".
const seesCost = computed(() => auth.can('catalogue.costs.view'));

const chosenItem = computed(() => menuItemOptions.value.find((i) => i.value === menuItemId.value) || null);

onMounted(async () => {
    try {
        const [invItems, unitRes] = await Promise.all([
            loadIngredients(),
            CatalogueApi.units(),
        ]);
        items.value = invItems;
        units.value = unitRes.data;

        if (picking) {
            const res = await CatalogueApi.recipes({ state: 'missing' });
            uncosted.value = res.data;
            menuVariants.value = Number(res.meta?.kpis?.total ?? 0);
        }
        else await loadRecipe();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not open the recipe.';
    } finally {
        loading.value = false;
    }
});

/** Refresh when the picker opens, so items added in another screen are visible. */
async function loadIngredients() {
    if (!ingredientsRequest) {
        ingredientsRequest = CatalogueApi.inventoryItems()
            .then((result) => {
                items.value = Array.isArray(result) ? result : [];
                return items.value;
            })
            .finally(() => {
                ingredientsRequest = null;
            });
    }

    return ingredientsRequest;
}

/** Choosing a product offers its variants; one variant is taken as read. */
async function onItemPicked(id) {
    menuItemId.value = id;
    variantId.value = '';
    lines.value = [];
    price.value = 0;
    notes.value = '';

    if (!id) return;

    if (variants.value.length === 1) await onVariantPicked(variants.value[0].variant_id);
}

async function onVariantPicked(id) {
    variantId.value = id;
    if (!id) return;

    await loadRecipe();
}

async function loadRecipe() {
    loadingRecipe.value = true;
    try {
        const recipe = await CatalogueApi.variantRecipe(variantId.value);
        price.value = recipe.price;
        notes.value = recipe.notes || '';
        lines.value = recipe.lines.map((l) => ({
            inventory_item_id: l.inventory_item_id,
            inventory_item: l.inventory_item,
            base_unit: l.base_unit,
            unit_id: l.unit_id,
            quantity: l.quantity,
            waste_pct: l.waste_pct,
        }));

        // A recipe with nothing in it starts with one empty row, so there is
        // somewhere to type rather than a button to hunt for first.
        if (!lines.value.length) addLine();
    } finally {
        loadingRecipe.value = false;
    }
}

const itemById = (id) => items.value.find((i) => String(i.id) === String(id));

const unitById = (id) => units.value.find((u) => String(u.id) === String(id));

/** The family a unit belongs to: itself when it is a base, else its base. */
const familyOf = (u) => (u.is_base ? u.id : u.base_unit_id);

/** The family an ingredient is measured in — its own unit may be a derived one. */
function familyOfItem(item) {
    const unit = unitById(item?.base_unit_id);

    return unit ? familyOf(unit) : null;
}

/**
 * The ingredient's OWN unit and every unit that shares its base.
 *
 * Flour is kept in grams, so it can be written as g or kg — never as a litre
 * or a piece. Offering those only invites a line that cannot be costed at all.
 *
 * Compared FAMILY to family, not against the item's unit id: an item kept in
 * kg is itself a derived unit, and matching on the id left the list empty —
 * which showed the unit's raw id in the box instead of its code.
 */
function unitOptionsFor(line) {
    const item = itemById(line.inventory_item_id);
    const family = familyOfItem(item);
    if (!family) return [];

    return units.value
        .filter((u) => familyOf(u) === family)
        .map((u) => ({
            value: u.id,
            label: u.code,
            hint: u.is_base ? 'base' : `= ${u.conversion_factor} ${u.base_unit}`,
        }));
}

/**
 * Mirror of the server's UnitConverter, for a live cost preview.
 *
 * Each unit carries how many of its BASE it is worth, so a conversion is:
 * down to the shared base, then back up.
 */
function toBase(qty, fromUnitId, baseUnitId) {
    if (!fromUnitId || !baseUnitId || fromUnitId === baseUnitId) return qty;

    const from = unitById(fromUnitId);
    const target = unitById(baseUnitId);
    if (!from || !target) return null;
    if (familyOf(from) !== familyOf(target)) return null;

    const factor = (u) => (u.is_base ? 1 : Number(u.conversion_factor) || 0);
    const targetFactor = factor(target);
    if (!targetFactor) return null;

    return (qty * factor(from)) / targetFactor;
}

function lineCost(l) {
    const item = itemById(l.inventory_item_id);
    if (!item) return null;
    const base = toBase(parseFloat(l.quantity) || 0, l.unit_id, item.base_unit_id);
    if (base === null) return null;

    return base * item.cost_per_base_unit * (1 + (parseFloat(l.waste_pct) || 0) / 100);
}

const foodCost = computed(() => {
    let total = 0;
    for (const l of lines.value) {
        const c = lineCost(l);
        if (c !== null) total += c;
    }

    return Math.round(total);
});

const foodCostPercent = computed(() =>
    price.value > 0 ? Math.round((foodCost.value / price.value) * 10000) / 100 : null,
);

const ingredientOptions = computed(() => {
    const options = items.value.map((i) => ({ value: i.id, label: i.name, hint: i.base_unit || '' }));
    const known = new Set(options.map((o) => String(o.value)));

    // Keep a saved line visible even if its inventory item was deactivated or
    // the list was changed while this dialog was open.
    for (const line of lines.value) {
        if (!line.inventory_item_id || known.has(String(line.inventory_item_id))) continue;

        options.push({
            value: line.inventory_item_id,
            label: line.inventory_item || ('Ingredient #' + line.inventory_item_id),
            hint: line.base_unit || '',
        });
        known.add(String(line.inventory_item_id));
    }

    return options;
});

/** Do not let the same inventory ingredient get added twice to one recipe. */
function ingredientOptionsFor(line) {
    const usedElsewhere = new Set(
        lines.value
            .filter((other) => other !== line && other.inventory_item_id)
            .map((other) => String(other.inventory_item_id)),
    );

    return ingredientOptions.value.filter(
        (option) => !usedElsewhere.has(String(option.value))
            || String(option.value) === String(line.inventory_item_id),
    );
}

function addLine() {
    lines.value.push({ inventory_item_id: '', unit_id: '', quantity: 0, waste_pct: 0 });
}
function removeLine(i) {
    lines.value.splice(i, 1);
}

/** A new ingredient brings its own unit; a changed one drops a stale choice. */
function onItemChange(l) {
    const item = itemById(l.inventory_item_id);
    const family = familyOfItem(item);
    if (!family) return;

    const unit = unitById(l.unit_id);
    if (!unit || familyOf(unit) !== family) l.unit_id = item.base_unit_id;
}

async function save() {
    saving.value = true;
    error.value = '';
    const payload = {
        notes: notes.value || null,
        lines: lines.value
            .filter((l) => l.inventory_item_id && l.unit_id)
            .map((l) => ({
                inventory_item_id: l.inventory_item_id,
                unit_id: l.unit_id,
                quantity: parseFloat(l.quantity) || 0,
                waste_pct: parseFloat(l.waste_pct) || 0,
            })),
    };
    try {
        await CatalogueApi.saveVariantRecipe(variantId.value, payload);
        emit('saved', variantId.value);
    } catch (e) {
        error.value = Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || 'Failed to save.';
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <teleport to="body">
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
            <div class="fixed inset-0 bg-black/50" @click="emit('close')"></div>

            <div class="card relative z-10 flex max-h-[calc(100svh-2rem)] sm:max-h-[88vh] w-full max-w-3xl flex-col overflow-hidden">
                <!-- Save and Cancel up here, not below a long list of ingredients. -->
                <div class="flex items-start justify-between gap-4 border-b pb-4">
                    <div class="min-w-0">
                        <h2 class="text-lg font-semibold text-foreground">{{ picking ? 'New recipe' : 'Recipe' }}</h2>
                        <p class="mt-0.5 text-sm text-muted-foreground">
                            {{ subtitle || 'What one of these is made of, and what that costs' }}
                        </p>
                    </div>
                    <div class="flex shrink-0 items-center gap-2">
                        <button type="button" class="btn-ghost hidden !h-8 sm:inline-flex" @click="emit('close')">Cancel</button>
                        <button type="button" class="btn-primary hidden !h-8 sm:inline-flex" :disabled="saving || !variantId" @click="save">
                            <Loader2 v-if="saving" class="size-4 animate-spin" />
                            <Save v-else class="size-4" />
                            {{ saving ? 'Saving…' : 'Save recipe' }}
                        </button>
                        <button type="button" class="btn-ghost !h-8 !w-8 !px-0" @click="emit('close')"><X class="size-4" /></button>
                    </div>
                </div>

                <div class="-mx-1 flex-1 overflow-y-auto px-1 py-4">
                    <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">
                        {{ error }}
                    </p>

                    <div v-if="loading" class="flex items-center gap-2 py-10 text-sm text-muted-foreground">
                        <Loader2 class="size-4 animate-spin" /> Loading…
                    </div>

                    <template v-else>
                        <!-- Only when opened without a variant already chosen.
                             Only variants with no recipe are offered: an
                             existing one is edited from its own row. -->
                        <p
                            v-if="picking && !menuItemOptions.length"
                            class="rounded-lg border border-dashed px-4 py-10 text-center text-sm text-muted-foreground"
                        >
                            <template v-if="menuVariants === 0">No menu items yet. Add them under Catalogue › Menu items first.</template>
                            <template v-else>Every variant on the menu already has a recipe. Edit one from the list instead.</template>
                        </p>

                        <div v-else-if="picking" class="mb-5 grid gap-3 rounded-lg border bg-muted/30 p-3 sm:grid-cols-2">
                            <div>
                                <label class="label">Menu item</label>
                                <SearchableSelect
                                    :model-value="menuItemId"
                                    :options="menuItemOptions"
                                    :clearable="false"
                                    placeholder="Search the menu…"
                                    @update:model-value="onItemPicked"
                                />
                            </div>
                            <div>
                                <label class="label">Variant</label>
                                <SearchableSelect
                                    :model-value="variantId"
                                    :options="variantOptions"
                                    :clearable="false"
                                    :disabled="!variants.length"
                                    :placeholder="chosenItem ? 'Choose a variant…' : 'Pick a menu item first'"
                                    @update:model-value="onVariantPicked"
                                />
                                <p v-if="chosenItem && variants.length === 1" class="mt-1 text-xs text-muted-foreground">
                                    Only one variant of this item still needs a recipe, so it was chosen for you.
                                </p>
                            </div>
                        </div>

                        <template v-if="variantId">
                            <div v-if="loadingRecipe" class="flex items-center gap-2 py-6 text-sm text-muted-foreground">
                                <Loader2 class="size-4 animate-spin" /> Loading this recipe…
                            </div>

                            <template v-else>
                                <p class="mb-2 text-sm text-muted-foreground">
                                    Quantity is what goes into ONE of these. Waste covers trim and peel — what you
                                    buy but do not serve.
                                </p>

                                <!-- Column headings, so nobody has to guess what a
                                     box is for from its placeholder. -->
                                <div class="hidden gap-2 px-1 pb-1 text-xs font-medium text-muted-foreground sm:flex">
                                    <span class="min-w-[10rem] flex-1">Ingredient</span>
                                    <span class="w-24 text-center">Qty</span>
                                    <span class="w-28">Unit</span>
                                    <span class="w-20 text-center">Waste %</span>
                                    <span v-if="seesCost" class="w-24 text-right">Line cost</span>
                                    <span class="w-9"></span>
                                </div>

                                <div class="space-y-2">
                                    <div v-for="(l, i) in lines" :key="i" class="flex flex-wrap items-center gap-2 rounded-lg border p-2 sm:border-0 sm:p-0">
                                        <div class="basis-full sm:min-w-[10rem] sm:flex-1 sm:basis-auto">
                                            <SearchableSelect
                                                v-model="l.inventory_item_id"
                                                :options="ingredientOptionsFor(l)"
                                                :clearable="false"
                                                placeholder="Search ingredients…"
                                                @open="loadIngredients"
                                                @update:model-value="onItemChange(l)"
                                            />
                                        </div>
                                        <!-- sm:contents flattens these into the row on a desk. -->
                                        <div class="grid basis-full grid-cols-[1fr_1fr_4.5rem] items-end gap-2 sm:contents">
                                            <div>
                                                <label class="mb-1 block text-[11px] font-medium text-muted-foreground sm:hidden">Qty</label>
                                                <NumberInput v-model="l.quantity" step="0.0001" min="0" class="w-full sm:w-24" placeholder="0" align="center" />
                                            </div>
                                            <div class="min-w-0 sm:w-28">
                                                <label class="mb-1 block text-[11px] font-medium text-muted-foreground sm:hidden">Unit</label>
                                                <SearchableSelect
                                                    v-model="l.unit_id"
                                                    :options="unitOptionsFor(l)"
                                                    :clearable="false"
                                                    :disabled="!l.inventory_item_id"
                                                    :placeholder="l.inventory_item_id ? 'Unit' : '—'"
                                                />
                                            </div>
                                            <div>
                                                <label class="mb-1 block text-[11px] font-medium text-muted-foreground sm:hidden">Waste %</label>
                                                <NumberInput v-model="l.waste_pct" min="0" max="100" class="w-full sm:w-20" placeholder="0" align="center" />
                                            </div>
                                        </div>
                                        <div class="flex basis-full items-center justify-between sm:contents">
                                            <span v-if="seesCost" class="text-sm text-muted-foreground sm:w-24 sm:text-right">
                                                <span class="sm:hidden">Line cost </span>{{ lineCost(l) === null ? '—' : format(Math.round(lineCost(l))) }}
                                            </span>
                                            <button type="button" class="btn-ghost !h-9 !w-9 !px-0 text-destructive" @click="removeLine(i)">
                                                <Trash2 class="size-4" />
                                            </button>
                                        </div>
                                    </div>

                                    <button type="button" class="btn-outline !h-8 !text-xs" @click="addLine">
                                        <Plus class="size-4" /> Add ingredient
                                    </button>
                                </div>

                                <div class="mt-4">
                                    <label class="label">Prep notes</label>
                                    <textarea
                                        v-model="notes"
                                        rows="2"
                                        class="input"
                                        placeholder="Anything the kitchen needs to know — order of assembly, resting time…"
                                    ></textarea>
                                </div>
                            </template>
                        </template>

                        <p
                            v-else-if="menuItemOptions.length"
                            class="rounded-lg border border-dashed px-4 py-10 text-center text-sm text-muted-foreground"
                        >
                            Choose a menu item and variant above to start its recipe.
                        </p>
                    </template>
                </div>

                <!-- What it all costs, kept in view while the rows are edited. -->
                <div v-if="variantId && seesCost" class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 border-t pt-4 text-sm sm:justify-end">
                    <div class="flex items-center gap-2">
                        <span class="text-muted-foreground">Food cost</span>
                        <span class="font-semibold text-foreground">{{ format(foodCost) }}</span>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="text-muted-foreground">Price</span>
                        <span class="font-semibold text-foreground">{{ format(price) }}</span>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="text-muted-foreground">Food cost %</span>
                        <span
                            class="text-xl font-bold"
                            :class="foodCostPercent != null && foodCostPercent > 35 ? 'text-destructive' : 'text-primary'"
                        >
                            {{ foodCostPercent != null ? foodCostPercent + '%' : '—' }}
                        </span>
                    </div>
                </div>
                <div class="mt-3 flex justify-end gap-2 border-t pt-3 sm:hidden">
                    <button type="button" class="btn-ghost" @click="emit('close')">Cancel</button>
                    <button type="button" class="btn-primary" :disabled="saving || !variantId" @click="save">
                        <Loader2 v-if="saving" class="size-4 animate-spin" />
                        <Save v-else class="size-4" />
                        {{ saving ? 'Saving…' : 'Save recipe' }}
                    </button>
                </div>
            </div>
        </div>
    </teleport>
</template>
