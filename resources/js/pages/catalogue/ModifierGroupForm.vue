<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import { CatalogueApi } from '@/lib/catalogue';
import FormSection from '@/components/FormSection.vue';
import NumberInput from '@/components/NumberInput.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import { ArrowLeft, Save, Plus, Trash2, Search, Star, Loader2, Check, CircleDot, ListChecks } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const SELECTION_OPTIONS = [
    { value: 'single', label: 'Choose one', hint: 'radio' },
    { value: 'multiple', label: 'Choose many', hint: 'checkboxes' },
];

const router = useRouter();
const route = useRoute();
const id = computed(() => route.params.id || null);
const isEdit = computed(() => !!id.value);

const loading = ref(false);
const saving = ref(false);
const error = autoHideRef('');
const blankForm = () => ({
    name: '',
    selection_type: 'single',
    is_active: true,
    // Product assignment is handled from each product's Edit screen. Keep the
    // legacy field false for older API/database rows.
    applies_to_all: false,
    menu_item_ids: [],
    modifiers: [],
});
const form = ref(blankForm());

// Product picker
const products = ref([]);
const productSearch = ref('');

const visibleProducts = computed(() => {
    const q = productSearch.value.trim().toLowerCase();
    if (!q) return products.value;
    return products.value.filter(
        (p) => p.name.toLowerCase().includes(q) || (p.category || '').toLowerCase().includes(q)
    );
});

const isPicked = (pid) => form.value.menu_item_ids.includes(pid);

function toggleProduct(pid) {
    const list = [...form.value.menu_item_ids];
    const i = list.indexOf(pid);
    if (i >= 0) list.splice(i, 1);
    else list.push(pid);
    form.value.menu_item_ids = list;
}

// "Select all" acts on what the search is currently showing, so it stays useful
// for picking a whole category rather than only the entire menu.
function pickAllVisible() {
    const ids = new Set(form.value.menu_item_ids);
    visibleProducts.value.forEach((p) => ids.add(p.id));
    form.value.menu_item_ids = [...ids];
}
function clearPicked() {
    form.value.menu_item_ids = [];
}

// Loaded on mount AND whenever the id in the address changes: the router
// keeps this page alive between one group and the next, and loading only on
// mount let one group's ticked products be saved onto another.
async function load() {
    loading.value = true;
    error.value = '';
    form.value = blankForm();
    productSearch.value = '';
    try {
        const [items, group] = await Promise.all([
            CatalogueApi.menuItems(),
            isEdit.value ? CatalogueApi.modifierGroup(id.value) : Promise.resolve(null),
        ]);
        products.value = items;

        if (group) {
            form.value = {
                name: group.name,
                selection_type: group.selection_type,
                is_active: group.is_active,
                // Older groups may still have the legacy all-products flag;
                // product editing is now the only assignment path.
                applies_to_all: false,
                menu_item_ids: [...(group.menu_item_ids || [])],
                modifiers: group.modifiers.map((m) => ({
                    id: m.id,
                    name: m.name,
                    price_rs: m.price_delta / 100,
                    is_default: m.is_default,
                    is_active: m.is_active,
                })),
            };
        } else {
            addModifier();
        }
    } finally {
        loading.value = false;
    }
}

onMounted(load);
watch(id, (next, prev) => {
    if (next !== prev) load();
});

function addModifier() {
    form.value.modifiers.push({ id: null, name: '', price_rs: 0, is_default: false, is_active: true });
}
function removeModifier(i) {
    form.value.modifiers.splice(i, 1);
}

/**
 * An option only ever adds to the price, so the field refuses a minus sign
 * and snaps anything negative back to zero on blur.
 */
function clampPrice(m) {
    const n = parseFloat(m.price_rs);
    m.price_rs = Number.isFinite(n) && n > 0 ? Math.round(n * 100) / 100 : 0;
}
function blockMinus(e) {
    if (e.key === '-' || e.key === 'e' || e.key === 'E') e.preventDefault();
}

/**
 * "Choose one" means exactly that: ticking a default has to untick the others,
 * or the till is handed two answers to a single question.
 */
function setDefault(index, checked) {
    form.value.modifiers.forEach((m, i) => {
        m.is_default = checked && i === index
            ? true
            : (form.value.selection_type === 'single' ? false : m.is_default);
    });

    if (!checked) form.value.modifiers[index].is_default = false;
}

// Switching to "choose one" while several are ticked keeps only the first.
watch(
    () => form.value.selection_type,
    (type) => {
        if (type !== 'single') return;

        let seen = false;
        form.value.modifiers.forEach((m) => {
            if (m.is_default && !seen) seen = true;
            else m.is_default = false;
        });
    },
);

const activeModifiers = computed(() => form.value.modifiers.filter((m) => m.is_active && m.name.trim()));

const pickedCount = computed(() => form.value.menu_item_ids.length);
const blocker = computed(() => {
    if (!form.value.name.trim()) return 'Give the group a name.';
    if (!form.value.modifiers.length) return 'Add at least one option before saving the group.';
    if (form.value.modifiers.some((m) => !m.name.trim())) return 'Every option needs a name.';
    return '';
});

async function submit() {
    if (blocker.value) {
        error.value = blocker.value;
        return;
    }

    saving.value = true;
    error.value = '';
    const payload = {
        name: form.value.name,
        selection_type: form.value.selection_type,
        is_active: form.value.is_active,
        // Keep the legacy field disabled. The product Edit screen is the only
        // place where a group is assigned now.
        applies_to_all: false,
        menu_item_ids: form.value.menu_item_ids,
        modifiers: form.value.modifiers.map((m, i) => ({
            id: m.id || undefined,
            name: m.name.trim(),
            price_delta: Math.max(0, Math.round((parseFloat(m.price_rs) || 0) * 100)),
            is_default: m.is_default,
            is_active: m.is_active,
            sort_order: i,
        })),
    };
    try {
        if (isEdit.value) await CatalogueApi.updateModifierGroup(id.value, payload);
        else await CatalogueApi.createModifierGroup(payload);
        router.push({ name: 'catalogue.modifier-groups' });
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
             options and the product list to find them. -->
        <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
            <div class="flex min-w-0 items-center gap-3">
                <button class="btn-ghost !h-9 !w-9 !px-0" @click="router.push({ name: 'catalogue.modifier-groups' })">
                    <ArrowLeft class="size-4" />
                </button>
                <div class="min-w-0">
                    <h1 class="truncate text-2xl font-semibold tracking-tight">
                        {{ isEdit ? form.name || 'Edit modifier group' : 'New modifier group' }}
                    </h1>
                    <p class="text-sm text-muted-foreground">Options customers can choose for a menu item</p>
                </div>
            </div>

            <div class="flex shrink-0 items-center gap-2">
                <button type="button" class="btn-ghost" @click="router.push({ name: 'catalogue.modifier-groups' })">Cancel</button>
                <button type="button" class="btn-primary" :disabled="saving || !!blocker" :title="blocker" @click="submit">
                    <Loader2 v-if="saving" class="size-4 animate-spin" />
                    <Save v-else class="size-4" />
                    {{ saving ? 'Saving…' : 'Save group' }}
                </button>
            </div>
        </div>

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">
            {{ error }}
        </p>

        <p v-if="loading" class="text-muted-foreground">Loading…</p>

        <form v-else class="grid gap-6 lg:grid-cols-3" @submit.prevent="submit">
            <div class="space-y-6 lg:col-span-2">
                <FormSection title="Group">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="label">Name</label>
                            <input v-model="form.name" class="input" placeholder="Add-ons" />
                        </div>
                        <div>
                            <label class="label">Selection</label>
                            <SearchableSelect
                                v-model="form.selection_type"
                                :options="SELECTION_OPTIONS"
                                :clearable="false"
                                :search-after="99"
                            />
                            <p class="mt-1 flex items-center gap-1.5 text-xs text-muted-foreground">
                                <CircleDot v-if="form.selection_type === 'single'" class="size-3.5" />
                                <ListChecks v-else class="size-3.5" />
                                {{
                                    form.selection_type === 'single'
                                        ? 'The customer picks one of these options.'
                                        : 'The customer can pick any number of these options.'
                                }}
                            </p>
                        </div>
                    </div>

                    <!-- Active lives with the rest of the group's settings — it
                         is one switch, not a whole card's worth. -->
                    <div class="flex items-center justify-between gap-4 rounded-lg border px-4 py-3">
                        <div class="min-w-0 text-sm">
                            <p class="font-medium text-foreground">Active</p>
                            <p class="text-xs text-muted-foreground">
                                Switching this off hides the whole group at the till without unpicking it from
                                the products that use it.
                            </p>
                        </div>
                        <ToggleSwitch v-model="form.is_active" label="Active" />
                    </div>
                </FormSection>

                <FormSection
                    title="Options"
                    description="Each option and what it adds to the price. A price of zero simply offers the choice."
                >
                    <div v-if="form.modifiers.length" class="overflow-hidden rounded-lg border">
                        <!-- Column headings, hidden when rows wrap on narrow screens. -->
                        <div class="hidden grid-cols-[1fr_9rem_auto_auto_2.25rem] items-center gap-3 border-b bg-muted/40 px-3 py-2 text-xs font-medium text-muted-foreground sm:grid">
                            <span>Option</span>
                            <span class="text-right">Extra price</span>
                            <span>Default</span>
                            <span>Active</span>
                            <span></span>
                        </div>

                        <div
                            v-for="(m, i) in form.modifiers"
                            :key="i"
                            class="grid grid-cols-1 items-center gap-3 border-b px-3 py-2.5 last:border-b-0 sm:grid-cols-[1fr_9rem_auto_auto_2.25rem]"
                            :class="m.is_active ? '' : 'bg-muted/40'"
                        >
                            <input
                                v-model="m.name"
                                class="input h-9"
                                placeholder="Extra cheese"
                                :class="m.is_active ? '' : 'line-through opacity-60'"
                            />

                            <div class="relative">
                                <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-muted-foreground">Rs</span>
                                <NumberInput v-model="m.price_rs" min="0" step="0.01" class="h-9 !pl-9" placeholder="0.00" @keydown="blockMinus" @blur="clampPrice(m)" />
                            </div>

                            <button
                                type="button"
                                class="tab !h-9 shrink-0 whitespace-nowrap"
                                :class="m.is_default ? 'tab-active' : 'border border-input'"
                                :title="form.selection_type === 'single' ? 'Pre-selected — only one option can be' : 'Pre-selected'"
                                @click="setDefault(i, !m.is_default)"
                            >
                                <Star class="size-3.5" :class="m.is_default ? 'fill-current' : ''" />
                                <span class="sm:hidden">Default</span>
                            </button>

                            <div class="flex items-center gap-2">
                                <ToggleSwitch v-model="m.is_active" label="Active" />
                                <span class="text-xs text-muted-foreground sm:hidden">Active</span>
                            </div>

                            <button type="button" class="btn-ghost !h-9 !w-9 shrink-0 !px-0 text-destructive" title="Remove option" @click="removeModifier(i)">
                                <Trash2 class="size-4" />
                            </button>
                        </div>
                    </div>

                    <p v-else class="rounded-lg border border-dashed border-destructive/40 px-3 py-8 text-center text-sm text-destructive">
                        A group needs at least one option — one with none is never shown at the till.
                    </p>

                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <button type="button" class="btn-outline !h-8 !text-xs" @click="addModifier">
                            <Plus class="size-4" /> Add option
                        </button>
                        <p v-if="activeModifiers.length" class="text-xs text-muted-foreground">
                            The customer sees {{ activeModifiers.length }} option{{ activeModifiers.length === 1 ? '' : 's' }} and
                            {{ form.selection_type === 'single' ? 'picks one' : 'may pick any number' }}.
                        </p>
                    </div>
                </FormSection>
            </div>

            <div class="space-y-6">
                <FormSection title="Applies to" description="The products this group shows up on at the till">
                    <div class="mb-3 rounded-lg border bg-muted/40 px-4 py-3 text-xs text-muted-foreground">
                        Choose the products that offer this group. You can also manage this from each product's Edit screen.
                    </div>

                    <div class="space-y-2">
                        <div class="relative">
                            <Search class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                            <input v-model="productSearch" class="input !pl-9" placeholder="Search products…" />
                        </div>

                        <div class="flex items-center justify-between gap-2 text-xs">
                            <span class="text-muted-foreground">
                                <span class="font-medium text-foreground">{{ pickedCount }}</span>
                                product{{ pickedCount === 1 ? '' : 's' }} selected
                            </span>
                            <span class="flex items-center gap-1">
                                <button type="button" class="btn-ghost !h-7 !px-2 !text-xs" @click="pickAllVisible">Select shown</button>
                                <button type="button" class="btn-ghost !h-7 !px-2 !text-xs" :disabled="!pickedCount" @click="clearPicked">Clear</button>
                            </span>
                        </div>

                        <div class="max-h-[28rem] space-y-0.5 overflow-y-auto rounded-lg border p-1.5">
                            <p v-if="!visibleProducts.length" class="py-6 text-center text-sm text-muted-foreground">No products match.</p>
                            <button
                                v-for="p in visibleProducts" :key="p.id"
                                type="button"
                                class="flex w-full items-center gap-2.5 rounded-md px-2 py-1.5 text-left text-sm transition-colors hover:bg-muted"
                                :class="isPicked(p.id) ? 'bg-primary/5' : ''"
                                @click="toggleProduct(p.id)"
                            >
                                <span
                                    class="flex size-4 shrink-0 items-center justify-center rounded border transition-colors"
                                    :class="isPicked(p.id) ? 'border-primary bg-primary text-primary-foreground' : 'border-input'"
                                >
                                    <Check v-if="isPicked(p.id)" class="size-3" />
                                </span>
                                <span class="min-w-0 flex-1 truncate">{{ p.name }}</span>
                                <span v-if="p.category" class="badge-outline shrink-0 !text-[10px]">{{ p.category }}</span>
                            </button>
                        </div>
                    </div>

                </FormSection>
            </div>
        </form>
    </div>
</template>
