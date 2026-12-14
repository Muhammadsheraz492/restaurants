<script setup>
import { useAuthStore } from '@/stores/auth';
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { CatalogueApi } from '@/lib/catalogue';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import {
    Plus, Pencil, Trash2, Loader2, SlidersHorizontal, CheckCircle2, ListPlus, Unlink,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const auth = useAuthStore();

/**
 * Modifier groups — the options a customer is offered on a menu item.
 *
 * A group that is attached to nothing shows up nowhere at the till, so the
 * list says which groups those are rather than leaving them to be discovered
 * during service.
 */
const router = useRouter();

const rows = ref([]);
const kpis = ref(null);
const selectionTypes = ref({ single: 'Choose one', multiple: 'Choose many' });
const loading = ref(true);
const error = autoHideRef('');
const busy = ref(false);

const filters = ref({ q: '', selection_type: '', applies_to: '', is_active: '' });

const fields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Group or option name…' },
    {
        key: 'selection_type',
        type: 'select',
        label: 'Selection',
        any: 'Any selection',
        options: Object.entries(selectionTypes.value).map(([value, label]) => ({ value, label })),
    },
    {
        key: 'applies_to',
        type: 'select',
        label: 'Applies to',
        any: 'Anything',
        options: [
            { value: 'all', label: 'All products' },
            { value: 'some', label: 'Chosen products' },
            { value: 'none', label: 'Nothing yet' },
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
        const res = await CatalogueApi.modifierGroupIndex({
            q: filters.value.q || undefined,
            selection_type: filters.value.selection_type || undefined,
            applies_to: filters.value.applies_to || undefined,
            is_active: filters.value.is_active === '' ? undefined : filters.value.is_active,
        });
        rows.value = res.data;
        kpis.value = res.meta?.kpis ?? null;
        selectionTypes.value = res.meta?.selection_types ?? selectionTypes.value;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load modifier groups.';
    } finally {
        loading.value = false;
    }
}

const columns = [
    { key: 'name', label: 'Group', sortable: true },
    { key: 'selection_type', label: 'Selection', sortable: true },
    { key: 'modifiers', label: 'Options' },
    { key: 'applies_to', label: 'Applies to' },
    { key: 'is_active', label: 'Status' },
];

const rupees = (paisa) => 'Rs ' + (Number(paisa) / 100).toFixed(2);

function openCreate() {
    router.push({ name: 'catalogue.modifier-groups.create' });
}

function openEdit(row) {
    router.push({ name: 'catalogue.modifier-groups.edit', params: { id: row.id } });
}

/* ---- Delete ------------------------------------------------------------- */

const deleting = ref(null);
const deleteError = autoHideRef('');

/** What disappears from the till if this group goes. */
const deleteImpact = computed(() => {
    const g = deleting.value;
    if (!g) return '';

    const options = `${g.modifiers_count} option${g.modifiers_count === 1 ? '' : 's'}`;

    if (g.applies_to_all) return `${options}, currently offered on every product.`;
    if (g.menu_items_count) {
        return `${options}, currently offered on ${g.menu_items_count} product${g.menu_items_count === 1 ? '' : 's'}.`;
    }

    return `${options}. It is not attached to anything, so nothing at the till changes.`;
});

async function confirmDelete() {
    busy.value = true;
    deleteError.value = '';
    try {
        await CatalogueApi.deleteModifierGroup(deleting.value.id);
        deleting.value = null;
        await load();
    } catch (e) {
        deleteError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not delete that group.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Modifiers</h1>
                <p class="text-sm text-muted-foreground">The options a customer is offered on a menu item</p>
            </div>
            <button v-if="auth.can('catalogue.modifier-groups.create')" class="btn-primary" @click="openCreate"><Plus class="size-4" /> New group</button>
        </div>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard label="Groups" :value="kpis.total" tone="brand" :icon="SlidersHorizontal" sub="on the menu" />
            <KpiCard label="Active" :value="kpis.active" tone="success" :icon="CheckCircle2" sub="offered at the till" />
            <KpiCard label="Options" :value="kpis.options" tone="info" :icon="ListPlus" sub="across every group" />
            <KpiCard label="Attached to nothing" :value="kpis.unassigned" tone="warning" :icon="Unlink" sub="they show up nowhere" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="groups"
            empty="No modifier groups match these filters."
            :on-row-click="openEdit"
        >
            <template #cell-name="{ row: g }">
                <div class="font-medium text-foreground">{{ g.name }}</div>
                <div v-if="g.modifiers_count !== g.active_modifiers_count" class="text-xs text-muted-foreground">
                    {{ g.modifiers_count - g.active_modifiers_count }} option(s) switched off
                </div>
            </template>

            <template #cell-selection_type="{ row: g }">
                <span
                    class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="g.selection_type === 'single' ? 'bg-sky-100 text-sky-700' : 'bg-violet-100 text-violet-700'"
                >
                    {{ selectionTypes[g.selection_type] || g.selection_type }}
                </span>
            </template>

            <template #cell-modifiers="{ row: g }">
                <div v-if="g.modifiers.length" class="flex flex-wrap items-center gap-1">
                    <span
                        v-for="m in g.modifiers.slice(0, 4)"
                        :key="m.id"
                        class="badge"
                        :class="m.is_active ? '' : 'opacity-50 line-through'"
                        :title="m.price_delta ? rupees(m.price_delta) : 'No price change'"
                    >
                        {{ m.name }}<template v-if="m.price_delta"> · {{ rupees(m.price_delta) }}</template>
                    </span>
                    <span v-if="g.modifiers.length > 4" class="text-xs text-muted-foreground">
                        +{{ g.modifiers.length - 4 }} more
                    </span>
                </div>
                <span v-else class="text-xs text-destructive">No options yet</span>
            </template>

            <template #cell-applies_to="{ row: g }">
                <span v-if="g.applies_to_all" class="badge badge-success">All products</span>
                <span
                    v-else-if="g.menu_items_count"
                    class="badge badge-outline"
                    :title="g.menu_items.map((i) => i.name).join(', ')"
                >
                    {{ g.menu_items_count }} product{{ g.menu_items_count === 1 ? '' : 's' }}
                </span>
                <span v-else class="badge badge-warning">Nothing yet</span>
            </template>

            <template #cell-is_active="{ row: g }">
                <span class="badge" :class="g.is_active ? 'badge-success' : 'badge-outline'">
                    {{ g.is_active ? 'Active' : 'Inactive' }}
                </span>
            </template>

            <template #actions="{ row: g }">
                <RowActions>
                    <template #default="{ close }">
                        <button v-if="auth.can('catalogue.modifier-groups.edit')" class="menu-item" @click="close(); openEdit(g)"><Pencil class="size-4" /> Edit</button>
                        <div v-if="auth.can('catalogue.modifier-groups.delete')" class="my-1 h-px bg-border"></div>
                        <button v-if="auth.can('catalogue.modifier-groups.delete')" class="menu-item text-destructive" @click="close(); deleting = g; deleteError = ''">
                            <Trash2 class="size-4" /> Delete
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>

        <!-- Delete -->
        <teleport to="body">
            <div v-if="deleting" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="deleting = null"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Delete {{ deleting.name }}?</h2>
                    <p class="mt-1 text-sm text-muted-foreground">{{ deleteImpact }}</p>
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
