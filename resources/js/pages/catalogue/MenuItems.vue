<script setup>
import { useAuthStore } from '@/stores/auth';
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { CatalogueApi } from '@/lib/catalogue';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import {
    Plus, Pencil, Trash2, Loader2, UtensilsCrossed, CheckCircle2, EyeOff, CircleDollarSign,
    Eye, Copy,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const auth = useAuthStore();

/**
 * Menu items — what the till sells.
 *
 * Two flags decide whether a customer can buy one, and they mean different
 * things: ACTIVE is whether the item is on the menu at all, AVAILABLE is
 * whether it can be sold right now (the kitchen has run out). The list keeps
 * them apart, because "we've 86'd the fish" is not the same as retiring it.
 */
const router = useRouter();
const { format } = useMoney();

const rows = ref([]);
const kpis = ref(null);
const categories = ref([]);
const loading = ref(true);
const error = autoHideRef('');
// Failures inside a dialog are shown in that dialog, not on the page behind it.
const dialogError = autoHideRef('');
const busy = ref(false);

const filters = ref({ search: '', category_id: '', is_active: '', is_available: '' });

const fields = computed(() => [
    { key: 'search', type: 'search', placeholder: 'Item, SKU or category…' },
    {
        key: 'category_id',
        type: 'select',
        label: 'Category',
        any: 'All categories',
        options: categories.value.map((c) => ({ value: String(c.id), label: c.name })),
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
    {
        key: 'is_available',
        type: 'select',
        label: 'Availability',
        any: 'Any availability',
        options: [
            { value: '1', label: 'Available' },
            { value: '0', label: 'Sold out' },
        ],
    },
]);

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const [res, cats] = await Promise.all([
            CatalogueApi.menuItemIndex({
                search: filters.value.search || undefined,
                category_id: filters.value.category_id || undefined,
                is_active: filters.value.is_active === '' ? undefined : filters.value.is_active,
                is_available: filters.value.is_available === '' ? undefined : filters.value.is_available,
            }),
            CatalogueApi.categories(),
        ]);
        rows.value = res.data;
        kpis.value = res.meta?.kpis ?? null;
        categories.value = cats;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load menu items.';
    } finally {
        loading.value = false;
    }
}

const columns = [
    { key: 'name', label: 'Item', sortable: true },
    { key: 'sku', label: 'SKU', sortable: true },
    { key: 'category', label: 'Category', muted: true, sortable: true },
    { key: 'price_from', label: 'Price', align: 'right', numeric: true, sortable: true },
    { key: 'variants_count', label: 'Variants', align: 'right', numeric: true, sortable: true },
    { key: 'is_active', label: 'Status' },
];

function openCreate() {
    router.push({ name: 'catalogue.menu-items.create' });
}

function openShow(row) {
    router.push({ name: 'catalogue.menu-items.show', params: { id: row.id } });
}

function openEdit(row) {
    router.push({ name: 'catalogue.menu-items.edit', params: { id: row.id } });
}

/* ---- Duplicate ---------------------------------------------------------- */

const duplicating = ref(null);

async function confirmDuplicate() {
    busy.value = true;
    dialogError.value = '';
    try {
        const copy = await CatalogueApi.duplicateMenuItem(duplicating.value.id);
        duplicating.value = null;
        // Straight into the copy — that is where the edits are going anyway.
        router.push({ name: 'catalogue.menu-items.edit', params: { id: copy.id } });
    } catch (e) {
        dialogError.value = e.response?.data?.message || 'Could not duplicate that item.';
    } finally {
        busy.value = false;
    }
}

/* ---- Delete ------------------------------------------------------------- */

const deleting = ref(null);
const deleteError = autoHideRef('');

async function confirmDelete() {
    busy.value = true;
    deleteError.value = '';
    try {
        await CatalogueApi.deleteMenuItem(deleting.value.id);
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
                <h1 class="text-2xl font-semibold tracking-tight">Menu items</h1>
                <p class="text-sm text-muted-foreground">What the till sells — variants, modifiers and recipes</p>
            </div>
            <button v-if="auth.can('catalogue.menu-items.create')" class="btn-primary" @click="openCreate"><Plus class="size-4" /> New item</button>
        </div>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard label="Items" :value="kpis.total" tone="brand" :icon="UtensilsCrossed" sub="on the menu" />
            <KpiCard label="Active" :value="kpis.active" tone="success" :icon="CheckCircle2" sub="on the menu board" />
            <KpiCard label="Sold out" :value="kpis.unavailable" tone="warning" :icon="EyeOff" sub="active but off the till" />
            <KpiCard label="Unpriced" :value="kpis.unpriced" tone="danger" :icon="CircleDollarSign" sub="given away at every sale" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="items"
            empty="No menu items match these filters."
            :on-row-click="openShow"
        >
            <template #cell-name="{ row: r }">
                <div class="flex items-center gap-2">
                    <img v-if="r.image_url" :src="r.image_url" alt="" class="size-9 shrink-0 rounded-md object-cover" />
                    <div
                        v-else
                        class="flex size-9 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground"
                    >
                        <UtensilsCrossed class="size-4" />
                    </div>
                    <span class="font-medium text-foreground">{{ r.name }}</span>
                </div>
            </template>

            <template #cell-sku="{ row: r }">
                <code v-if="r.sku" class="rounded bg-muted px-1.5 py-0.5 font-mono text-xs">{{ r.sku }}</code>
                <span v-else class="text-muted-foreground">—</span>
            </template>

            <template #cell-category="{ row: r }">
                <span :class="r.category ? '' : 'text-muted-foreground'">{{ r.category || 'Uncategorised' }}</span>
            </template>

            <template #cell-price_from="{ row: r }">
                <span v-if="r.price_from" class="font-medium">{{ format(r.price_from) }}</span>
                <span v-else class="font-medium text-destructive" title="This item sells for nothing">{{ format(0) }}</span>
                <div v-if="r.variants_count > 1" class="text-xs text-muted-foreground">from</div>
            </template>

            <template #cell-is_active="{ row: r }">
                <div class="flex flex-wrap items-center gap-1">
                    <span class="badge" :class="r.is_active ? 'badge-success' : 'badge-outline'">
                        {{ r.is_active ? 'Active' : 'Inactive' }}
                    </span>
                    <!-- Only worth saying when the item is otherwise on sale. -->
                    <span v-if="r.is_active && !r.is_available" class="badge badge-warning">Sold out</span>
                </div>
            </template>

            <template #actions="{ row: r }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openShow(r)"><Eye class="size-4" /> View</button>
                        <button v-if="auth.can('catalogue.menu-items.edit')" class="menu-item" @click="close(); openEdit(r)"><Pencil class="size-4" /> Edit</button>
                        <button v-if="auth.can('catalogue.menu-items.create')" class="menu-item" @click="close(); dialogError = ''; duplicating = r"><Copy class="size-4" /> Duplicate</button>
                        <div v-if="auth.can('catalogue.menu-items.delete')" class="my-1 h-px bg-border"></div>
                        <button v-if="auth.can('catalogue.menu-items.delete')" class="menu-item text-destructive" @click="close(); deleting = r; deleteError = ''">
                            <Trash2 class="size-4" /> Delete
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>

        <!-- Duplicate -->
        <teleport to="body">
            <div v-if="duplicating" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="duplicating = null"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Duplicate {{ duplicating.name }}?</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        The copy takes its variants, their recipes and its modifier groups, with fresh codes. It
                        arrives <strong>inactive</strong> so a half-edited copy never reaches the till, and the
                        photo is not copied.
                    </p>
                    <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="duplicating = null">Cancel</button>
                        <button class="btn-primary" :disabled="busy" @click="confirmDuplicate">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> Duplicate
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
                        Its variants and their recipes go with it. Past sales keep what they were rung up as.
                        To take it off the till without losing the record, switch it to inactive instead.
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
