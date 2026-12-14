<script setup>
import { ref, computed, onMounted } from 'vue';
import { CatalogueApi } from '@/lib/catalogue';
import DataTable from '@/components/DataTable.vue';
import NumberInput from '@/components/NumberInput.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import {
    Plus, Pencil, Trash2, X, Loader2, FolderTree, FolderOpen, CheckCircle2, FolderX,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Categories — how the menu and the store room are organised.
 *
 * One category files both menu items and ingredients, so the counts show both:
 * a category with nothing in it is one somebody meant to use and forgot.
 */
const rows = ref([]);
const kpis = ref(null);
const allCategories = ref([]);
const loading = ref(true);
const error = autoHideRef('');
const busy = ref(false);

const filters = ref({ q: '', level: '', is_active: '' });

const fields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Category or parent…' },
    {
        key: 'level',
        type: 'select',
        label: 'Level',
        any: 'All levels',
        options: [
            { value: 'top', label: 'Top level' },
            { value: 'child', label: 'Sub-categories' },
        ],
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
        const res = await CatalogueApi.categoryIndex({
            q: filters.value.q || undefined,
            level: filters.value.level || undefined,
            is_active: filters.value.is_active === '' ? undefined : filters.value.is_active,
        });
        rows.value = res.data;
        kpis.value = res.meta?.kpis ?? null;
        allCategories.value = res.meta?.parents ?? [];
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load categories.';
    } finally {
        loading.value = false;
    }
}

const columns = [
    { key: 'name', label: 'Category', sortable: true },
    { key: 'parent', label: 'Parent', muted: true, sortable: true },
    { key: 'menu_items_count', label: 'Menu items', align: 'right', numeric: true, sortable: true },
    { key: 'inventory_items_count', label: 'Ingredients', align: 'right', numeric: true, sortable: true },
    { key: 'sort_order', label: 'Sort', align: 'right', numeric: true, sortable: true },
    { key: 'is_active', label: 'Status' },
];

/* ---- Create / edit ------------------------------------------------------ */

const modal = ref(false);
const formError = autoHideRef('');
const form = ref(blank());

function blank() {
    return { id: null, name: '', parent_id: '', sort_order: 0, is_active: true };
}

/**
 * Categories go exactly TWO levels deep — a group, and the things in it — so
 * only a TOP-LEVEL category can be a parent, and never the category itself.
 */
const parentOptions = computed(() =>
    allCategories.value
        .filter((c) => c.parent_id === null && c.id !== form.value.id)
        .map((c) => ({ value: c.id, label: c.name })),
);

/** A category with sub-categories of its own is already the top of its tree. */
const isAParent = computed(() =>
    !!form.value.id && allCategories.value.some((c) => c.parent_id === form.value.id),
);

function openCreate() {
    form.value = blank();
    formError.value = '';
    modal.value = true;
}

function openEdit(row) {
    form.value = {
        id: row.id,
        name: row.name,
        parent_id: row.parent_id || '',
        sort_order: row.sort_order,
        is_active: row.is_active,
    };
    formError.value = '';
    modal.value = true;
}

async function save() {
    busy.value = true;
    formError.value = '';
    const payload = { ...form.value, parent_id: form.value.parent_id || null };

    try {
        if (form.value.id) await CatalogueApi.updateCategory(form.value.id, payload);
        else await CatalogueApi.createCategory(payload);
        modal.value = false;
        await load();
    } catch (e) {
        formError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not save that category.';
    } finally {
        busy.value = false;
    }
}

/* ---- Delete ------------------------------------------------------------- */

const deleting = ref(null);
const deleteError = autoHideRef('');

/** What is filed under a category, as countable phrases. */
function contents(c) {
    return [
        [c.children_count, 'sub-category', 'sub-categories'],
        [c.menu_items_count, 'menu item', 'menu items'],
        [c.inventory_items_count, 'ingredient', 'ingredients'],
        [c.combos_count, 'combo', 'combos'],
    ]
        .filter(([count]) => count > 0)
        .map(([count, one, many]) => `${count} ${count === 1 ? one : many}`);
}

// A category is only deleted once it is empty — everything filed under it
// would otherwise be quietly orphaned.
const blockers = computed(() => (deleting.value ? contents(deleting.value) : []));

const blocked = computed(() => blockers.value.length > 0);

function readableList(parts) {
    if (parts.length <= 1) return parts[0] || '';

    return `${parts.slice(0, -1).join(', ')} and ${parts[parts.length - 1]}`;
}

async function confirmDelete() {
    busy.value = true;
    deleteError.value = '';
    try {
        await CatalogueApi.deleteCategory(deleting.value.id);
        deleting.value = null;
        await load();
    } catch (e) {
        deleteError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not delete that category.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Categories</h1>
                <p class="text-sm text-muted-foreground">How the menu and the store room are organised</p>
            </div>
            <button class="btn-primary" @click="openCreate"><Plus class="size-4" /> New category</button>
        </div>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard label="Categories" :value="kpis.total" tone="brand" :icon="FolderTree" sub="across the catalogue" />
            <KpiCard label="Active" :value="kpis.active" tone="success" :icon="CheckCircle2" sub="in use on screens" />
            <KpiCard label="Top level" :value="kpis.top_level" tone="info" :icon="FolderOpen" sub="with no parent above" />
            <KpiCard label="Empty" :value="kpis.empty" tone="warning" :icon="FolderX" sub="nothing filed under them" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="categories"
            empty="No categories match these filters."
            :on-row-click="openEdit"
        >
            <template #cell-name="{ row: c }">
                <div class="font-medium text-foreground">{{ c.name }}</div>
                <div v-if="c.children_count" class="text-xs text-muted-foreground">
                    {{ c.children_count }} sub-categor{{ c.children_count === 1 ? 'y' : 'ies' }}
                    <template v-if="c.combos_count"> · {{ c.combos_count }} combo{{ c.combos_count === 1 ? '' : 's' }}</template>
                </div>
                <div v-else-if="c.combos_count" class="text-xs text-muted-foreground">
                    {{ c.combos_count }} combo{{ c.combos_count === 1 ? '' : 's' }}
                </div>
            </template>

            <template #cell-parent="{ row: c }">
                <span :class="c.parent ? '' : 'text-muted-foreground'">{{ c.parent || 'Top level' }}</span>
            </template>

            <template #cell-menu_items_count="{ row: c }">
                <span :class="c.menu_items_count ? '' : 'text-muted-foreground'">{{ c.menu_items_count || '—' }}</span>
            </template>

            <template #cell-inventory_items_count="{ row: c }">
                <span :class="c.inventory_items_count ? '' : 'text-muted-foreground'">{{ c.inventory_items_count || '—' }}</span>
            </template>

            <template #cell-is_active="{ row: c }">
                <span class="badge" :class="c.is_active ? 'badge-success' : 'badge-outline'">
                    {{ c.is_active ? 'Active' : 'Inactive' }}
                </span>
            </template>

            <template #actions="{ row: c }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openEdit(c)"><Pencil class="size-4" /> Edit</button>
                        <div class="my-1 h-px bg-border"></div>
                        <button
                            class="menu-item"
                            :class="c.contents_count ? 'text-muted-foreground' : 'text-destructive'"
                            :title="c.contents_count ? 'Not empty — move what is filed here first' : ''"
                            @click="close(); deleting = c; deleteError = ''"
                        >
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
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto">
                    <div class="flex items-start justify-between">
                        <h2 class="text-lg font-semibold text-foreground">{{ form.id ? 'Edit category' : 'New category' }}</h2>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="modal = false"><X class="size-4" /></button>
                    </div>

                    <p v-if="formError" class="mt-3 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">
                        {{ formError }}
                    </p>

                    <div class="mt-4 space-y-3">
                        <div><label class="label">Name</label><input v-model="form.name" class="input" placeholder="Starters" /></div>
                        <div>
                            <label class="label">Parent</label>
                            <SearchableSelect
                                v-model="form.parent_id"
                                :options="parentOptions"
                                :disabled="isAParent"
                                any-label="None (top level)"
                                placeholder="None (top level)"
                            />
                            <p class="mt-1 text-xs text-muted-foreground">
                                <template v-if="isAParent">
                                    This category has sub-categories of its own, so it stays at the top level.
                                </template>
                                <template v-else>
                                    Only top-level categories can be a parent — categories go two levels deep.
                                </template>
                            </p>
                        </div>
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <label class="label">Sort order</label>
                                <NumberInput v-model="form.sort_order" min="0" step="1" />
                            </div>
                            <label class="flex items-center gap-2 self-end pb-2 text-sm">
                                <input v-model="form.is_active" type="checkbox" class="size-4 rounded border-input" />
                                Active
                            </label>
                        </div>
                    </div>

                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="modal = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !form.name.trim()" @click="save">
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
                    <h2 class="text-lg font-semibold text-foreground">
                        {{ blocked ? `${deleting.name} is not empty` : `Delete ${deleting.name}?` }}
                    </h2>

                    <p v-if="blocked" class="mt-1 text-sm text-muted-foreground">
                        It still holds {{ readableList(blockers) }}. Move or delete
                        {{ blockers.length === 1 ? 'that' : 'those' }} first — deleting the category would leave
                        {{ blockers.length === 1 ? 'it' : 'them' }} filed nowhere.
                    </p>
                    <p v-else class="mt-1 text-sm text-muted-foreground">
                        Nothing is filed here, so nothing else changes.
                    </p>

                    <p v-if="deleteError" class="mt-3 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">
                        {{ deleteError }}
                    </p>

                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="deleting = null">{{ blocked ? 'Close' : 'Cancel' }}</button>
                        <button v-if="!blocked" class="btn-destructive" :disabled="busy" @click="confirmDelete">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> Delete
                        </button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
