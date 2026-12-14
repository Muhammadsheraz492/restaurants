<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import { CatalogueApi } from '@/lib/catalogue';
import FormSection from '@/components/FormSection.vue';
import NumberInput from '@/components/NumberInput.vue';
import ImageUpload from '@/components/ImageUpload.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import { ArrowLeft, Save, Plus, Trash2, Wand2, Loader2, Star, AlertCircle } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const router = useRouter();
const route = useRoute();
const id = computed(() => route.params.id || null);
const isEdit = computed(() => !!id.value);

const loading = ref(true);
const saving = ref(false);
const error = autoHideRef('');

const categories = ref([]);
const taxes = ref([]);
const allGroups = ref([]);
const inventoryItems = ref([]);

const form = ref(blankForm());

function blankForm() {
    return {
    name: '',
    category_id: '',
    tax_id: '',
    description: '',
    sku: '',
    // Left true until the person edits the code themselves, so the live
    // suggestion stops overwriting a deliberate choice.
    sku_auto: true,
    // Stored path of the product photo, plus the URL the record loaded with.
    image: null,
    image_url: null,
    linked_inventory_item_id: '',
    allows_half_and_half: false,
    is_active: true,
    is_available: true,
    variants: [blankVariant()],
    // attached modifier groups keyed by group id
    groups: {},
    };
}

const linkInventory = ref(false);
watch(linkInventory, (on) => {
    if (!on) form.value.linked_inventory_item_id = '';
});

const inventoryOptions = computed(() =>
    inventoryItems.value.map((i) => ({
        value: i.id,
        label: i.name,
        hint: `${Number(i.on_hand_base || 0)} ${i.base_unit || ''} on hand`.trim(),
    })),
);

function blankVariant() {
    return {
        id: null, name: '', sku: '', sku_auto: true,
        name_auto: true,
        price_rs: 0, is_default: true, food_cost_percent: null,
    };
}
const hasVariants = ref(false);

const defaultVariant = computed(() => form.value.variants.find((v) => v.is_default) || form.value.variants[0]);

// The Details-card price IS the default variant's price.
const price = computed({
    get: () => defaultVariant.value?.price_rs ?? 0,
    set: (value) => {
        if (defaultVariant.value) defaultVariant.value.price_rs = value;
    },
});

const parked = ref([]);
const parkedCount = computed(() => parked.value.length);

function toggleVariants(on) {
    hasVariants.value = on;

    if (on) {
        form.value.variants.push(...parked.value);
        parked.value = [];
        return;
    }

    const keep = defaultVariant.value || blankVariant();
    parked.value = form.value.variants.filter((v) => v !== keep);
    keep.is_default = true;

    if (!parked.value.length) {
        keep.name_auto = true;
        keep.name = form.value.name;
    }
    form.value.variants = [keep];
}

watch(
    () => form.value.name,
    (name) => {
        form.value.variants.forEach((v) => {
            if (v.name_auto) v.name = name;
        });
    },
);

/**
 * The same rule the server uses, run live as the name is typed —
 * MARGHERITA-PIZZA. The server adds a -2 only if that exact code is taken.
 */
function skuFrom(name) {
    const slug = String(name || '')
        .normalize('NFKD')
        .replace(/[^\w\s-]/g, '')
        .trim()
        .replace(/[\s_]+/g, '-')
        .replace(/-+/g, '-')
        .replace(/^-|-$/g, '')
        .toUpperCase();

    return (slug || 'ITEM').slice(0, 24);
}

// Typing the name writes the code, until somebody types a code of their own.
watch(
    () => form.value.name,
    (name) => {
        if (form.value.sku_auto) form.value.sku = skuFrom(name);
    },
);

const categoryOptions = computed(() => categories.value.map((c) => ({ value: c.id, label: c.name })));

const taxOptions = computed(() =>
    taxes.value.map((t) => ({
        value: t.id,
        label: t.name,
        hint: `${t.rate}%${t.is_inclusive ? ' inc' : ''}`,
    })),
);

/*
 * Load the product the address points at — on mount AND whenever the id in
 * the address changes. The router keeps this page alive when going from one
 * product straight to another (or from edit to "new"), so loading only on
 * mount left the first product's details, modifier groups included, on screen
 * while Save wrote them onto the second product.
 */
async function load() {
    loading.value = true;
    error.value = '';
    form.value = blankForm();
    linkInventory.value = false;
    hasVariants.value = false;
    try {
        [categories.value, taxes.value, allGroups.value, inventoryItems.value] = await Promise.all([
            CatalogueApi.categories(),
            CatalogueApi.taxes(),
            CatalogueApi.modifierGroups(),
            CatalogueApi.inventoryItems(),
        ]);
        if (isEdit.value) {
            const item = await CatalogueApi.menuItem(id.value);
            form.value = {
                name: item.name,
                category_id: item.category_id || '',
                tax_id: item.tax_id || '',
                description: item.description || '',
                sku: item.sku || '',
                // An existing code is never rewritten by the name.
                sku_auto: false,
                image: item.image || null,
                image_url: item.image_url || null,
                linked_inventory_item_id: item.linked_inventory_item_id || '',
                allows_half_and_half: item.allows_half_and_half,
                is_active: item.is_active,
                is_available: item.is_available,
                variants: item.variants.map((v) => ({
                    id: v.id,
                    name: v.name,
                    sku: v.sku || '',
                    // An existing code is never rewritten by the name.
                    sku_auto: !v.sku,
                    name_auto: v.is_default && v.name === item.name,
                    price_rs: v.price / 100,
                    is_default: v.is_default,
                    food_cost_percent: v.food_cost_percent,
                })),
                groups: Object.fromEntries(
                    item.modifier_groups.map((g) => [g.modifier_group_id, {
                        attached: g.is_enabled !== false,
                        assigned: true,
                        persisted: true,
                        min_selections: g.min_selections,
                        max_selections: g.max_selections ?? '',
                        is_required: g.is_required,
                    }])
                ),
            };
            linkInventory.value = !!item.linked_inventory_item_id;
            hasVariants.value = item.variants.length > 1 || !item.variants.every((v) => v.name === item.name);
        }
    } finally {
        loading.value = false;
    }
}

onMounted(load);
watch(id, (next, prev) => {
    if (next !== prev) load();
});

function addVariant() {
    if (!hasVariants.value) toggleVariants(true);
    form.value.variants.push({
        id: null, name: '', sku: '', sku_auto: true, name_auto: false,
        price_rs: 0, is_default: false, food_cost_percent: null,
    });
}

/**
 * A variant's code is the ITEM's with the variant's name on the end —
 * MARGHERITA-PIZZA-LARGE — because what gets scanned and rung up is a variant,
 * not the product. It follows the name until somebody types a code of their own.
 *
 * A variant that is simply the item under its own name takes the item's code
 * as it is: MARGHERITA-PIZZA, not MARGHERITA-PIZZA-MARGHERITA-PIZZA.
 */
function variantSku(variantName) {
    const base = form.value.sku || skuFrom(form.value.name);

    if (skuFrom(variantName) === skuFrom(form.value.name)) return base;

    return `${base}-${skuFrom(variantName)}`.slice(0, 48);
}

watch(
    () => form.value.variants.map((v) => [v.name, v.sku_auto]),
    () => {
        form.value.variants.forEach((v) => {
            if (v.sku_auto) v.sku = v.name ? variantSku(v.name) : '';
        });
    },
    { deep: true },
);

// Renaming the product, or its code, re-derives every code that still follows.
watch(
    () => [form.value.name, form.value.sku],
    () => {
        form.value.variants.forEach((v) => {
            if (v.sku_auto && v.name) v.sku = variantSku(v.name);
        });
    },
);
function removeVariant(i) {
    if (form.value.variants.length === 1) return;
    form.value.variants.splice(i, 1);
    if (!form.value.variants.some((v) => v.is_default)) form.value.variants[0].is_default = true;
}
function setDefault(i) {
    form.value.variants.forEach((v, idx) => (v.is_default = idx === i));
}
// The other products a group is already attached to — a group is shared, so
// switching it on here does not take it off them.
function otherProducts(g) {
    return (g.menu_items || [])
        .filter((i) => String(i.id) !== String(id.value))
        .map((i) => i.name);
}

function groupState(gid) {
    if (!form.value.groups[gid]) {
        form.value.groups[gid] = {
            attached: false,
            assigned: false,
            persisted: false,
            min_selections: 0,
            max_selections: '',
            is_required: false,
        };
    }
    return form.value.groups[gid];
}

/**
 * Attaching a "choose one" group caps it at one pick straight away, since
 * that is the only ceiling that makes sense for a radio list.
 */
function toggleGroup(g, on) {
    if (on && !canAttachGroup(g)) return;
    const s = groupState(g.id);
    s.attached = on;
    if (on) {
        s.assigned = true;
    } else if (!s.persisted) {
        // On a new item, tapping on and then back off should not create a
        // disabled assignment when the item is first saved.
        s.assigned = false;
    }
    if (on && g.selection_type === 'single' && s.max_selections === '') s.max_selections = 1;
}

function clampCount(s, key) {
    const n = parseInt(s[key], 10);
    if (!Number.isFinite(n)) {
        s[key] = key === 'min_selections' ? 0 : '';
        return;
    }
    s[key] = Math.max(key === 'min_selections' ? 0 : 1, n);
}

/**
 * The floor cannot sit above the ceiling — a rule the till could never
 * satisfy. Checked live so the message appears next to the fields, and the
 * save button stays off until it is fixed.
 */
function groupError(gid) {
    const s = form.value.groups[gid];
    if (!s?.attached) return '';
    const min = Number(s.min_selections) || 0;
    const group = allGroups.value.find((g) => String(g.id) === String(gid));
    const options = Number(group?.active_modifiers_count ?? group?.modifiers_count ?? 0);
    const limit = options === 1 ? '1 option' : `${options} options`;
    if (group && min > options) return `Min cannot be more than the ${limit} in this group.`;
    if (s.max_selections === '') return '';
    const max = Number(s.max_selections);
    if (group && max > options) return `Max cannot be more than the ${limit} in this group.`;
    if (min > max) return `Min (${min}) cannot be greater than max (${max}).`;
    return '';
}

const hasActiveOptions = (g) =>
    g.is_active !== false && Number(g.active_modifiers_count ?? g.modifiers_count ?? 0) > 0;

const isAssignedToProduct = (g) =>
    // A new product cannot be selected in a modifier group's product list
    // until it exists. Creation must therefore be allowed to create the pivot.
    !isEdit.value || (g.menu_item_ids || []).some((itemId) => String(itemId) === String(id.value));

const canAttachGroup = (g) => hasActiveOptions(g) && isAssignedToProduct(g);

// Keep an already attached empty/inactive group visible so it can be removed,
// but do not offer unassigned or unusable groups as something a product can
// enable. Assignment happens in the modifier group's product list first.
const visibleGroups = computed(() => allGroups.value.filter((g) =>
    hasActiveOptions(g) || form.value.groups[g.id]?.attached,
));

const attachedGroups = computed(() => allGroups.value.filter((g) => form.value.groups[g.id]?.attached));
const hasGroupErrors = computed(() => attachedGroups.value.some((g) => groupError(g.id)));
const canSave = computed(() => !saving.value && !!form.value.name.trim() && !hasGroupErrors.value);

const attachedCount = computed(() => attachedGroups.value.length);

const SELECTION_LABEL = { single: 'Choose one', multiple: 'Choose many' };

async function submit() {
    if (hasGroupErrors.value) {
        error.value = 'Fix the modifier group picks marked in red first.';
        return;
    }
    // Variants switched off but still parked: the item still has them, so
    // they go back in and the switch comes back on rather than losing rows.
    if (!hasVariants.value && parked.value.length) toggleVariants(true);
    saving.value = true;
    error.value = '';
    const payload = {
        name: form.value.name,
        category_id: form.value.category_id || null,
        tax_id: form.value.tax_id || null,
        description: form.value.description || null,
        sku: form.value.sku || null,
        image: form.value.image || null,
        linked_inventory_item_id: form.value.linked_inventory_item_id || null,
        allows_half_and_half: form.value.allows_half_and_half,
        is_active: form.value.is_active,
        is_available: form.value.is_available,
        variants: form.value.variants.map((v, i) => ({
            id: v.id || undefined,
            name: v.name,
            // Blank lets the server derive it from the item's code.
            sku: v.sku || null,
            price: Math.round((parseFloat(v.price_rs) || 0) * 100),
            is_default: v.is_default,
            sort_order: i,
        })),
        modifier_groups: Object.entries(form.value.groups)
            // Keep disabled existing assignments in the payload. The item
            // editor changes availability; it must not erase group ownership.
            .filter(([, s]) => s.assigned)
            .map(([gid, s], i) => ({
                modifier_group_id: Number(gid),
                min_selections: Number(s.min_selections) || 0,
                max_selections: s.max_selections === '' ? null : Number(s.max_selections),
                is_required: s.is_required,
                is_enabled: !!s.attached,
                sort_order: i,
            })),
    };
    try {
        if (isEdit.value) await CatalogueApi.updateMenuItem(id.value, payload);
        else await CatalogueApi.createMenuItem(payload);
        router.push({ name: 'catalogue.menu-items' });
    } catch (e) {
        error.value = Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || 'Failed to save.';
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div>
        <!-- Save and Cancel live up here, in reach without scrolling past the
             variants and modifiers to find them. -->
        <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
            <div class="flex min-w-0 items-center gap-3">
                <button class="btn-ghost !h-9 !w-9 !px-0" @click="router.push({ name: 'catalogue.menu-items' })">
                    <ArrowLeft class="size-4" />
                </button>
                <div class="min-w-0">
                    <h1 class="truncate text-2xl font-semibold tracking-tight">
                        {{ isEdit ? form.name || 'Edit menu item' : 'New menu item' }}
                    </h1>
                    <p class="text-sm text-muted-foreground">Details, variants, modifiers and recipes</p>
                </div>
            </div>

            <div class="flex shrink-0 items-center gap-2">
                <button type="button" class="btn-ghost" @click="router.push({ name: 'catalogue.menu-items' })">Cancel</button>
                <button type="button" class="btn-primary" :disabled="!canSave" @click="submit">
                    <Loader2 v-if="saving" class="size-4 animate-spin" />
                    <Save v-else class="size-4" />
                    {{ saving ? 'Saving…' : 'Save item' }}
                </button>
            </div>
        </div>

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">
            {{ error }}
        </p>

        <p v-if="loading" class="text-muted-foreground">Loading…</p>

        <form v-else class="grid gap-6 lg:grid-cols-3" @submit.prevent="submit">
            <div class="space-y-6 lg:col-span-2">
                <FormSection title="Details">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div><label class="label">Name</label><input v-model="form.name" class="input" placeholder="Margherita Pizza" /></div>
                        <div>
                            <label class="label">
                                SKU
                                <span v-if="form.sku_auto && form.sku" class="ml-1 inline-flex items-center gap-1 text-xs font-normal text-muted-foreground">
                                    <Wand2 class="size-3" /> from the name
                                </span>
                            </label>
                            <input
                                v-model="form.sku"
                                class="input font-mono"
                                placeholder="MARGHERITA-PIZZA"
                                @input="form.sku_auto = false"
                            />
                        </div>
                        <div>
                            <label class="label">Category</label>
                            <SearchableSelect
                                v-model="form.category_id"
                                :options="categoryOptions"
                                any-label="Uncategorised"
                                placeholder="Uncategorised"
                            />
                        </div>
                        <div>
                            <label class="label">Tax</label>
                            <SearchableSelect
                                v-model="form.tax_id"
                                :options="taxOptions"
                                any-label="No tax"
                                placeholder="No tax"
                            />
                        </div>
                        <div>
                            <label class="label">
                                Price
                                <span v-if="hasVariants" class="ml-1 text-xs font-normal text-muted-foreground">set on the default variant below</span>
                            </label>
                            <div class="relative">
                                <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-muted-foreground">Rs</span>
                                <!-- Read-only while variants are on: the default
                                     row in the Variants card owns this number. -->
                                <NumberInput v-model="price" step="0.01" min="0" class="!pl-9" placeholder="0.00" :disabled="hasVariants" :title="hasVariants ? 'Edit the default variant\'s price in the Variants card' : ''" />
                            </div>
                        </div>
                    </div>
                    <div><label class="label">Description</label><textarea v-model="form.description" rows="2" class="input !h-auto"></textarea></div>
                    <!-- Shown on the till tile and the self-order menu. -->
                    <ImageUpload v-model="form.image" :url="form.image_url" folder="menu" label="Product photo" />

                    <!-- Three switches, each a different question. Active and
                         Available are kept apart on purpose: one retires the
                         item, the other only pauses it. -->
                    <div class="divide-y rounded-lg border">
                        <div class="flex items-center justify-between gap-4 px-4 py-3">
                            <div class="min-w-0 text-sm">
                                <p class="font-medium text-foreground">Active</p>
                                <p class="text-xs text-muted-foreground">
                                    On the menu at all. Switching this off retires the item without deleting its history.
                                </p>
                            </div>
                            <ToggleSwitch v-model="form.is_active" label="Active" />
                        </div>
                        <div class="flex items-center justify-between gap-4 px-4 py-3">
                            <div class="min-w-0 text-sm">
                                <p class="font-medium text-foreground">Available for sale</p>
                                <p class="text-xs text-muted-foreground">
                                    Sellable right now. Switch it off when the kitchen runs out — it comes straight back.
                                </p>
                            </div>
                            <ToggleSwitch v-model="form.is_available" label="Available for sale" />
                        </div>
                        <div class="flex items-center justify-between gap-4 px-4 py-3">
                            <div class="min-w-0 text-sm">
                                <p class="font-medium text-foreground">Allow half-and-half</p>
                                <p class="text-xs text-muted-foreground">
                                    Two versions of this item can share one portion — half one way, half the other.
                                </p>
                            </div>
                            <ToggleSwitch v-model="form.allows_half_and_half" label="Allow half-and-half" />
                        </div>
                    </div>

                    <p
                        v-if="form.is_active && !form.is_available"
                        class="rounded-lg border border-amber-300/40 bg-amber-500/10 px-3 py-2 text-xs text-amber-700"
                    >
                        Shown on the menu but greyed out at the till — this is the "86'd" state.
                    </p>
                    <p
                        v-else-if="!form.is_active"
                        class="rounded-lg border bg-muted/40 px-3 py-2 text-xs text-muted-foreground"
                    >
                        Off the menu entirely. Availability makes no difference while it is inactive.
                    </p>
                </FormSection>

                <FormSection
                    title="Variants"
                    description="Sizes, portions or versions sold under this one item — each with its own code and price"
                >
                    <div class="flex items-center justify-between gap-4 rounded-lg border px-4 py-3">
                        <div class="min-w-0 text-sm">
                            <p class="font-medium text-foreground">This item comes in variants</p>
                            <p class="text-xs text-muted-foreground">
                                The first row is the default — it starts out as the item itself, at the price above.
                            </p>
                        </div>
                        <ToggleSwitch :model-value="hasVariants" label="This item comes in variants" @update:model-value="toggleVariants" />
                    </div>

                    <p v-if="!hasVariants && parkedCount" class="rounded-lg border bg-muted/40 px-3 py-2 text-xs text-muted-foreground">
                        {{ parkedCount }} other {{ parkedCount === 1 ? 'variant is' : 'variants are' }} hidden, not removed — this item
                        keeps them, and variants switch back on when you save. Delete a row to actually remove one.
                    </p>

                    <div v-if="hasVariants" class="overflow-hidden rounded-lg border">
                        <div class="hidden grid-cols-[1fr_12rem_9rem_auto_2.25rem] items-center gap-3 border-b bg-muted/40 px-3 py-2 text-xs font-medium text-muted-foreground sm:grid">
                            <span>Variant</span>
                            <span>SKU</span>
                            <span class="text-right">Price</span>
                            <span>Default</span>
                            <span></span>
                        </div>

                        <div
                            v-for="(v, i) in form.variants"
                            :key="i"
                            class="grid grid-cols-1 items-center gap-3 border-b px-3 py-2.5 last:border-b-0 sm:grid-cols-[1fr_12rem_9rem_auto_2.25rem]"
                            :class="v.is_default ? 'bg-muted/50' : ''"
                        >
                            <div class="min-w-0">
                                <input
                                    v-model="v.name"
                                    class="input h-9"
                                    :placeholder="v.is_default ? form.name || 'Regular' : 'Large'"
                                    @input="v.name_auto = false"
                                />
                                <span v-if="v.food_cost_percent != null" class="mt-1 inline-block" :class="v.food_cost_percent > 35 ? 'badge-danger' : 'badge-outline'">
                                    Food cost {{ v.food_cost_percent }}%
                                </span>
                            </div>

                            <!-- The code that is actually scanned and rung up.
                                 Follows the names above until it is typed over. -->
                            <input
                                v-model="v.sku"
                                class="input h-9 font-mono text-xs"
                                :placeholder="v.name ? variantSku(v.name) : 'SKU'"
                                :title="v.sku_auto ? 'Following the item and variant name' : 'Set by hand'"
                                @input="v.sku_auto = false"
                            />

                            <div class="relative">
                                <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-muted-foreground">Rs</span>
                                <NumberInput v-model="v.price_rs" step="0.01" min="0" class="h-9 !pl-9" placeholder="0.00" />
                            </div>

                            <button
                                type="button"
                                class="tab !h-9 shrink-0 whitespace-nowrap"
                                :class="v.is_default ? 'tab-active' : 'border border-input'"
                                title="The variant rung up when nobody picks one"
                                @click="setDefault(i)"
                            >
                                <Star class="size-3.5" :class="v.is_default ? 'fill-current' : ''" />
                                <span class="sm:hidden">Default</span>
                            </button>

                            <!-- Recipes live on their own screen and on the
                                 item's page; editing one here meant leaving a
                                 half-saved form to do it. -->
                            <button type="button" class="btn-ghost !h-9 !w-9 !px-0 text-destructive"
                                :disabled="form.variants.length === 1"
                                title="An item always has at least one variant"
                                @click="removeVariant(i)"
                            >
                                <Trash2 class="size-4" />
                            </button>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <button type="button" class="btn-outline !h-8 !text-xs" @click="addVariant"><Plus class="size-4" /> Add variant</button>
                        <p v-if="hasVariants && !isEdit" class="text-xs text-muted-foreground">Save the item first, then add recipes to each variant.</p>
                    </div>
                </FormSection>
            </div>

            <div class="space-y-6">
                <FormSection title="Modifier groups">
                    <template #description>
                        Add-on groups offered with this item
                        <span v-if="attachedCount" class="ml-1 tab-count">{{ attachedCount }} attached</span>
                    </template>

                    <p v-if="!allGroups.length" class="rounded-lg border border-dashed px-3 py-6 text-center text-sm text-muted-foreground">
                        No modifier groups yet. Create some under Modifiers.
                    </p>

                    <div v-else-if="visibleGroups.length" class="space-y-2">
                        <div
                            v-for="g in visibleGroups"
                            :key="g.id"
                            class="rounded-lg border transition-colors"
                            :class="groupState(g.id).attached ? 'border-primary/40 bg-primary/5' : ''"
                        >
                            <div class="flex items-center justify-between gap-3 px-3 py-2.5">
                                <div class="min-w-0 text-sm">
                                    <p class="truncate font-medium text-foreground">{{ g.name }}</p>
                                    <p class="text-xs text-muted-foreground">
                                        {{ SELECTION_LABEL[g.selection_type] || g.selection_type }}
                                        · {{ g.active_modifiers_count ?? g.modifiers_count ?? 0 }} option{{ (g.active_modifiers_count ?? g.modifiers_count) === 1 ? '' : 's' }}
                                        <span v-if="g.applies_to_all" class="ml-1 badge-outline !text-[10px]">all products</span>
                                    </p>
                                    <p v-if="!g.applies_to_all && otherProducts(g).length" class="truncate text-[11px] text-muted-foreground" :title="otherProducts(g).join(', ')">
                                        Also on: {{ otherProducts(g).join(', ') }}
                                    </p>
                                    <p v-if="!isAssignedToProduct(g) && !groupState(g.id).attached" class="text-[11px] text-amber-700 dark:text-amber-400">
                                        Assign this group to {{ form.name || 'this product' }} in Modifiers first.
                                    </p>
                                </div>
                                <ToggleSwitch
                                    :model-value="groupState(g.id).attached"
                                    :label="`Attach ${g.name}`"
                                    :disabled="!groupState(g.id).attached && !canAttachGroup(g)"
                                    :title="canAttachGroup(g) ? `Attach ${g.name}` : isAssignedToProduct(g) ? 'Add at least one active option in this group first' : 'Assign this group to this product in Modifiers first'"
                                    @update:model-value="toggleGroup(g, $event)"
                                />
                            </div>

                            <div v-if="groupState(g.id).attached" class="space-y-2 border-t border-primary/20 px-3 py-2.5">
                                <div class="grid grid-cols-2 gap-2">
                                    <div>
                                        <label class="label !text-xs">Min picks</label>
                                        <NumberInput v-model="groupState(g.id).min_selections" min="0" class="!h-8" align="center" :class="groupError(g.id) ? 'border-destructive focus-visible:ring-destructive' : ''" @blur="clampCount(groupState(g.id), 'min_selections')" />
                                    </div>
                                    <div>
                                        <label class="label !text-xs">Max picks</label>
                                        <NumberInput v-model="groupState(g.id).max_selections" min="1" class="!h-8" align="center" :class="groupError(g.id) ? 'border-destructive focus-visible:ring-destructive' : ''" placeholder="No limit" @blur="clampCount(groupState(g.id), 'max_selections')" />
                                    </div>
                                </div>

                                <p v-if="groupError(g.id)" class="flex items-center gap-1.5 text-xs text-destructive">
                                    <AlertCircle class="size-3.5 shrink-0" /> {{ groupError(g.id) }}
                                </p>

                                <label class="flex cursor-pointer items-center gap-2 text-xs text-muted-foreground">
                                    <input v-model="groupState(g.id).is_required" type="checkbox" class="size-3.5 rounded border-input" />
                                    Required — the till will not add the item until a choice is made
                                </label>
                            </div>
                        </div>
                    </div>

                    <p v-else class="rounded-lg border border-dashed px-3 py-6 text-center text-sm text-muted-foreground">
                        No active add-on options are available yet. Add an active option in Modifiers first.
                    </p>
                </FormSection>

                <FormSection
                    title="Inventory link"
                    description="Selling this item takes one inventory item straight off the shelf — no recipe needed"
                >
                    <div class="flex items-center justify-between gap-4 rounded-lg border px-4 py-3">
                        <p class="text-sm font-medium text-foreground">Link an inventory item</p>
                        <ToggleSwitch v-model="linkInventory" label="Link an inventory item" />
                    </div>
                    <div v-if="linkInventory">
                        <label class="label">Inventory item</label>
                        <SearchableSelect
                            v-model="form.linked_inventory_item_id"
                            :options="inventoryOptions"
                            placeholder="Select an inventory item…"
                        />
                        <p v-if="!inventoryItems.length" class="mt-1 text-xs text-muted-foreground">
                            No inventory items yet — add them under Catalogue → Inventory items first.
                        </p>
                        <p class="mt-2 text-xs text-muted-foreground">
                            When the till sells this item, one unit of the linked inventory item leaves stock
                            for every unit sold. A recipe on a variant is ignored while a direct link is set.
                        </p>
                    </div>
                </FormSection>
            </div>
        </form>
    </div>
</template>
