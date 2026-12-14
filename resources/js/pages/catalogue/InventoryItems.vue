<script setup>
import { useAuthStore } from '@/stores/auth';
import { ref, computed, watch, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { CatalogueApi } from '@/lib/catalogue';
import DataTable from '@/components/DataTable.vue';
import NumberInput from '@/components/NumberInput.vue';
import DatePicker from '@/components/DatePicker.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import {
    Plus, Pencil, Trash2, X, Loader2, Boxes, CheckCircle2, FolderX,
    CircleDollarSign, CalendarClock, Wand2, Eye,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';
const auth = useAuthStore();

/**
 * Inventory items — the raw ingredients recipes are built from and stock is
 * counted in.
 *
 * An item's base unit is what its stock is measured in; every recipe line and
 * every delivery converts into it, so it is the one field that cannot be
 * changed lightly once stock exists.
 */

const router = useRouter();

const rows = ref([]);
const kpis = ref(null);
const units = ref([]);
const categories = ref([]);
const loading = ref(true);
const error = autoHideRef('');
const busy = ref(false);

const filters = ref({ q: '', category_id: '', base_unit_id: '', is_active: '' });

const fields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Item, SKU or category…' },
    {
        key: 'category_id',
        type: 'select',
        label: 'Category',
        any: 'All categories',
        options: categories.value.map((c) => ({ value: String(c.id), label: c.name })),
    },
    {
        key: 'base_unit_id',
        type: 'select',
        label: 'Unit',
        any: 'All units',
        options: units.value.map((u) => ({ value: String(u.id), label: `${u.name} (${u.code})` })),
    },
    {
        key: 'is_active',
        type: 'select',
        label: 'Status',
        any: 'Any status',
        options: [
            { value: '1', label: 'Active' },
            { value: '0', label: 'Inactive' },
        ],
    },
]);

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const [res, unitRes, cats] = await Promise.all([
            CatalogueApi.inventoryItemIndex({
                q: filters.value.q || undefined,
                category_id: filters.value.category_id || undefined,
                base_unit_id: filters.value.base_unit_id || undefined,
                is_active: filters.value.is_active === '' ? undefined : filters.value.is_active,
            }),
            CatalogueApi.units(),
            CatalogueApi.categories(),
        ]);
        rows.value = res.data;
        kpis.value = res.meta?.kpis ?? null;
        units.value = unitRes.data;
        categories.value = cats;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load inventory items.';
    } finally {
        loading.value = false;
    }
}

const columns = [
    { key: 'name', label: 'Item', sortable: true },
    { key: 'sku', label: 'SKU', sortable: true },
    { key: 'category', label: 'Category', muted: true, sortable: true },
    { key: 'base_unit', label: 'Unit', sortable: true },
    { key: 'selling_price', label: 'Selling price', align: 'right', numeric: true, sortable: true },
    { key: 'is_active', label: 'Status' },
];

// Prices only for "Costs & margins".
const shownColumns = computed(() => columns.filter((c) => auth.can('catalogue.costs.view') || !['selling_price', 'cost_per_base_unit', 'value'].includes(c.key)));

const rupees = (paisa) => 'Rs ' + (Number(paisa) / 100).toFixed(2);

/* ---- Create / edit ------------------------------------------------------ */

const modal = ref(false);
const formError = autoHideRef('');
const form = ref(blank());

function blank() {
    return {
        id: null,
        name: '',
        sku: '',
        sku_auto: true,
        base_unit_id: '',
        category_id: '',
        track_expiry: false,
        is_active: true,
        opening_stock: null,
        opening_cost_rs: null,
        opening_selling_rs: null,
        opening_expiry_date: '',
    };
}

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

// Any unit can measure an item — it is the base every recipe line converts
// into, and units that share a base convert between themselves freely.
const unitOptions = computed(() =>
    units.value.map((u) => ({
        value: u.id,
        label: `${u.name} (${u.code})`,
        hint: u.is_base ? 'base' : `= ${u.conversion_factor} ${u.base_unit}`,
    })),
);

const categoryOptions = computed(() => categories.value.map((c) => ({ value: c.id, label: c.name })));

const chosenUnit = computed(() => units.value.find((u) => u.id === form.value.base_unit_id) || null);

function openCreate() {
    form.value = blank();
    formError.value = '';
    modal.value = true;
}

/** The item's own page: its details, its batches and its ledger. */
function openShow(row) {
    router.push({ name: 'catalogue.inventory.show', params: { id: row.id } });
}

function openEdit(row) {
    form.value = {
        ...blank(),
        id: row.id,
        name: row.name,
        sku: row.sku || '',
        // An existing code is never rewritten by the name.
        sku_auto: false,
        base_unit_id: row.base_unit_id,
        category_id: row.category_id || '',
        track_expiry: row.track_expiry,
        is_active: row.is_active,
    };
    formError.value = '';
    modal.value = true;
}

const hasOpeningStock = computed(() => Number(form.value.opening_stock) > 0);

const openingError = computed(() => {
    if (form.value.id) return '';
    if (Number(form.value.opening_stock) < 0) return 'Opening stock must be 0 or more.';
    if (Number(form.value.opening_cost_rs) < 0) return 'The cost must be 0 or more.';
    if (Number(form.value.opening_selling_rs) < 0) return 'The selling price must be 0 or more.';
    return '';
});

const openingPreview = computed(() => {
    if (!hasOpeningStock.value || !chosenUnit.value) return '';

    const quantity = Number(form.value.opening_stock);
    const value = (Number(form.value.opening_cost_rs) || 0) * quantity;

    return `${quantity.toLocaleString(undefined, { maximumFractionDigits: 4 })} ${chosenUnit.value.code} on the shelf`
        + (value > 0 ? `, worth Rs ${value.toFixed(2)} — posted to the books as stock you already own.` : '.');
});

async function save() {
    busy.value = true;
    formError.value = '';

    const payload = {
        name: form.value.name,
        sku: form.value.sku || null,
        base_unit_id: form.value.base_unit_id,
        category_id: form.value.category_id || null,
        track_expiry: form.value.track_expiry,
        is_active: form.value.is_active,
    };

    // Opening stock only on creation, and only when there is any.
    if (!form.value.id && hasOpeningStock.value) {
        Object.assign(payload, {
            opening_stock: Number(form.value.opening_stock),
            opening_unit_cost: Math.round((parseFloat(form.value.opening_cost_rs) || 0) * 100),
            opening_selling_price: form.value.opening_selling_rs
                ? Math.round(parseFloat(form.value.opening_selling_rs) * 100)
                : null,
            opening_expiry_date: form.value.opening_expiry_date || null,
        });
    }

    try {
        if (form.value.id) await CatalogueApi.updateInventoryItem(form.value.id, payload);
        else await CatalogueApi.createInventoryItem(payload);
        modal.value = false;
        await load();
    } catch (e) {
        formError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not save that item.';
    } finally {
        busy.value = false;
    }
}

const canSave = computed(() => {
    if (!form.value.name.trim() || !form.value.base_unit_id) return false;
    if (openingError.value) return false;
    // Dated stock needs its date, or the batch can never be used FEFO.
    if (hasOpeningStock.value && form.value.track_expiry && !form.value.opening_expiry_date) return false;

    return true;
});

/* ---- Delete ------------------------------------------------------------- */

const deleting = ref(null);
const deleteError = autoHideRef('');

async function confirmDelete() {
    busy.value = true;
    deleteError.value = '';
    try {
        await CatalogueApi.deleteInventoryItem(deleting.value.id);
        deleting.value = null;
        await load();
    } catch (e) {
        deleteError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not delete that item.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Inventory items</h1>
                <p class="text-sm text-muted-foreground">The raw ingredients recipes are built from and stock is counted in</p>
            </div>
            <button v-if="auth.can('catalogue.inventory.create')" class="btn-primary" @click="openCreate"><Plus class="size-4" /> New item</button>
        </div>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard label="Items" :value="kpis.total" tone="brand" :icon="Boxes" sub="in the catalogue" />
            <KpiCard label="Active" :value="kpis.active" tone="success" :icon="CheckCircle2" sub="available to recipes" />
            <KpiCard label="Uncategorised" :value="kpis.uncategorised" tone="warning" :icon="FolderX" sub="filed nowhere" />
            <KpiCard v-if="auth.can('catalogue.costs.view')" label="No cost set" :value="kpis.no_cost" tone="danger" :icon="CircleDollarSign" sub="make recipes look free" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="shownColumns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="items"
            empty="No inventory items match these filters."
            :on-row-click="openEdit"
        >
            <template #cell-name="{ row: r }">
                <div class="flex items-center gap-2">
                    <span class="font-medium text-foreground">{{ r.name }}</span>
                    <span
                        v-if="r.track_expiry"
                        class="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-700"
                        title="Every batch carries an expiry date"
                    >
                        <CalendarClock class="size-3" /> Dated
                    </span>
                </div>
            </template>

            <template #cell-sku="{ row: r }">
                <code v-if="r.sku" class="rounded bg-muted px-1.5 py-0.5 font-mono text-xs">{{ r.sku }}</code>
                <span v-else class="text-muted-foreground">—</span>
            </template>

            <template #cell-category="{ row: r }">
                <span :class="r.category ? '' : 'text-muted-foreground'">{{ r.category || 'Uncategorised' }}</span>
            </template>

            <template #cell-base_unit="{ row: r }">
                <code class="rounded bg-muted px-1.5 py-0.5 text-xs">{{ r.base_unit }}</code>
            </template>

            <template #cell-selling_price="{ row: r }">
                <span v-if="r.selling_price !== null && r.selling_price !== undefined" class="font-medium">
                    {{ rupees(r.selling_price) }}
                </span>
                <span v-else class="text-muted-foreground" title="No batch on this item carries a price yet">—</span>
                <span v-if="r.selling_price !== null && r.selling_price !== undefined" class="text-muted-foreground">
                    / {{ r.base_unit }}
                </span>
            </template>

            <template #cell-is_active="{ row: r }">
                <span class="badge" :class="r.is_active ? 'badge-success' : 'badge-outline'">
                    {{ r.is_active ? 'Active' : 'Inactive' }}
                </span>
            </template>

            <template #actions="{ row: r }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openShow(r)"><Eye class="size-4" /> View</button>
                        <button v-if="auth.can('catalogue.inventory.edit')" class="menu-item" @click="close(); openEdit(r)"><Pencil class="size-4" /> Edit</button>
                        <div class="my-1 h-px bg-border"></div>
                        <button v-if="auth.can('catalogue.inventory.delete')" class="menu-item text-destructive" @click="close(); deleting = r; deleteError = ''">
                            <Trash2 class="size-4" /> Delete
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>

        <!-- Create / edit -->
        <teleport to="body">
            <div v-if="modal" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="modal = false"></div>
                <div class="card relative z-10 flex sm:max-h-[90vh] w-full max-w-lg flex-col sm:overflow-y-auto">
                    <div class="flex items-start justify-between">
                        <div>
                            <h2 class="text-lg font-semibold text-foreground">{{ form.id ? 'Edit item' : 'New item' }}</h2>
                            <p class="mt-0.5 text-sm text-muted-foreground">
                                What the item IS. What it costs and when it expires belong to the stock on the shelf.
                            </p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="modal = false"><X class="size-4" /></button>
                    </div>

                    <p v-if="formError" class="mt-3 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">
                        {{ formError }}
                    </p>

                    <!-- Identity -->
                    <div class="mt-5 space-y-3">
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Item</h3>

                        <div><label class="label">Name</label><input v-model="form.name" class="input" placeholder="Flour" /></div>

                        <div class="grid gap-3 sm:grid-cols-2">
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
                                    placeholder="FLOUR"
                                    @input="form.sku_auto = false"
                                />
                            </div>
                            <div>
                                <label class="label">Measured in</label>
                                <SearchableSelect
                                    v-model="form.base_unit_id"
                                    :options="unitOptions"
                                    :clearable="false"
                                    placeholder="Choose a unit…"
                                />
                            </div>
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

                        <label class="flex items-start gap-2 rounded-lg border px-3 py-2 text-sm">
                            <input v-model="form.track_expiry" type="checkbox" class="mt-0.5 size-4 rounded border-input" />
                            <span>
                                <span class="flex items-center gap-1.5 font-medium text-foreground">
                                    <CalendarClock class="size-3.5" /> Track expiry
                                </span>
                                <span class="text-xs text-muted-foreground">
                                    Every batch carries a date, and the oldest is always used first.
                                </span>
                            </span>
                        </label>

                        <p v-if="form.id" class="rounded-lg border border-amber-300/40 bg-amber-500/10 px-3 py-2 text-xs text-amber-700">
                            Changing what this item is measured in does not re-scale the stock already on the shelf —
                            count it again afterwards.
                        </p>
                    </div>

                    <!-- Opening stock: creation only. -->
                    <div v-if="!form.id" class="mt-6 space-y-3 border-t pt-5">
                        <div>
                            <h3 class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Opening stock</h3>
                        </div>

                        <div class="grid gap-3 sm:grid-cols-3">
                            <div>
                                <label class="label">Opening Stock ({{ chosenUnit?.code || 'unit' }})</label>
                                <NumberInput v-model="form.opening_stock" min="0" step="0.0001" placeholder="0" />
                            </div>
                            <p v-if="openingError" class="text-xs text-destructive sm:col-span-3 sm:order-last">{{ openingError }}</p>
                            <div>
                                <label class="label">Cost (Rs / {{ chosenUnit?.code || 'unit' }})</label>
                                <NumberInput v-model="form.opening_cost_rs" min="0" step="0.01" placeholder="0.00" />
                            </div>
                            <div>
                                <label class="label">Sells at (Rs / {{ chosenUnit?.code || 'unit' }})</label>
                                <NumberInput v-model="form.opening_selling_rs" min="0" step="0.01" placeholder="—" />
                            </div>
                        </div>
                        <div>
                            <label class="label">
                                Expiry
                                <span class="ml-1 text-xs font-normal text-muted-foreground">
                                    {{ form.track_expiry ? '(required for a tracked item)' : '(optional)' }}
                                </span>
                            </label>
                            <DatePicker v-model="form.opening_expiry_date" placeholder="When this batch goes off" />
                            <p v-if="hasOpeningStock && form.track_expiry && !form.opening_expiry_date" class="mt-1 text-xs text-destructive">
                                This item is tracked by expiry, so its opening stock needs a date.
                            </p>
                        </div>

                        <p v-if="openingPreview" class="rounded-lg border border-emerald-300/40 bg-emerald-500/10 px-3 py-2 text-sm text-emerald-700">
                            {{ openingPreview }}
                        </p>
                    </div>

                    <div class="mt-6 flex justify-end gap-2 border-t pt-4">
                        <label class="flex items-center gap-2 text-sm">
                            <input v-model="form.is_active" type="checkbox" class="size-4 rounded border-input" />
                            Active
                        </label>
                        <button class="btn-ghost" @click="modal = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !canSave" @click="save">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> Save
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Delete -->
        <teleport to="body">
            <div v-if="deleting" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="deleting = null"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Delete {{ deleting.name }}?</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Only an item with no stock history and no recipes or documents can be deleted. Deactivating
                        keeps the record and takes it out of the pickers.
                    </p>
                    <p v-if="deleteError" class="mt-3 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">
                        {{ deleteError }}
                    </p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="deleting = null">Cancel</button>
                        <button class="btn-destructive" :disabled="busy" @click="confirmDelete">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> Delete
                        </button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
