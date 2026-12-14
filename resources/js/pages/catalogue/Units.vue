<script setup>
import { useAuthStore } from '@/stores/auth';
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
    Plus, Pencil, Trash2, X, Loader2, Ruler, Anchor, Boxes, Layers,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const auth = useAuthStore();

/**
 * Units of measure.
 *
 * A unit is one of two things: a BASE — the smallest unit its dimension is
 * counted in — or a unit built FROM a base, which says how many of that base
 * one of it is worth. The factor lives on the unit itself, so "how big is a
 * kilogram" has exactly one answer and a kilogram can never be defined against
 * a litre.
 */
const rows = ref([]);
const kpis = ref(null);
const dimensions = ref({ weight: 'Weight', volume: 'Volume', count: 'Count' });
const baseUnits = ref([]);
const loading = ref(true);
const error = autoHideRef('');
const busy = ref(false);

const filters = ref({ q: '', dimension: '', kind: '' });

const fields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Name or code…' },
    {
        key: 'dimension',
        type: 'select',
        label: 'Dimension',
        any: 'All dimensions',
        options: Object.entries(dimensions.value).map(([value, label]) => ({ value, label })),
    },
    {
        key: 'kind',
        type: 'select',
        label: 'Kind',
        any: 'Base and derived',
        options: [
            { value: 'base', label: 'Base units' },
            { value: 'derived', label: 'Built from a base' },
        ],
    },
]);

const DIMENSION_PILL = {
    weight: 'bg-amber-100 text-amber-700',
    volume: 'bg-sky-100 text-sky-700',
    count: 'bg-violet-100 text-violet-700',
};

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await CatalogueApi.units({
            q: filters.value.q || undefined,
            dimension: filters.value.dimension || undefined,
            kind: filters.value.kind || undefined,
        });
        rows.value = res.data;
        kpis.value = res.meta?.kpis ?? null;
        dimensions.value = res.meta?.dimensions ?? dimensions.value;
        baseUnits.value = res.meta?.base_units ?? [];
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load units.';
    } finally {
        loading.value = false;
    }
}

const columns = [
    { key: 'name', label: 'Unit', sortable: true },
    { key: 'dimension', label: 'Measures', sortable: true },
    { key: 'conversion_label', label: 'Conversion' },
    { key: 'derived_units_count', label: 'Built on it', align: 'right', numeric: true, sortable: true },
    { key: 'inventory_items_count', label: 'Items', align: 'right', numeric: true, sortable: true },
    { key: 'is_active', label: 'Status' },
];

/* ---- Create / edit ------------------------------------------------------ */

const form = ref(blank());
const modal = ref(false);
const formError = autoHideRef('');

function blank() {
    return {
        id: null,
        name: '',
        code: '',
        kind: 'base',
        dimension: 'weight',
        base_unit_id: '',
        conversion_factor: 1,
        is_active: true,
    };
}

const isBase = computed(() => form.value.kind === 'base');

// Only a BASE can be built on — allowing a chain would mean two units could
// disagree about how big the same thing is.
const baseOptions = computed(() =>
    baseUnits.value
        .filter((u) => u.id !== form.value.id)
        .map((u) => ({ value: u.id, label: `${u.name} (${u.code})`, hint: dimensions.value[u.dimension] || u.dimension })),
);

const chosenBase = computed(() =>
    baseUnits.value.find((u) => String(u.id) === String(form.value.base_unit_id)) || null,
);

/** "1 kg = 1000 g", written as the person types it. */
const preview = computed(() => {
    if (isBase.value) return `${form.value.code || 'This unit'} is a base unit — everything else converts to it.`;
    if (!chosenBase.value || !form.value.conversion_factor) return 'Pick a base unit and say how many of it this is worth.';

    return `1 ${form.value.code || 'unit'} = ${form.value.conversion_factor} ${chosenBase.value.code}`;
});

function openCreate() {
    form.value = blank();
    formError.value = '';
    modal.value = true;
}

function openEdit(row) {
    form.value = {
        id: row.id,
        name: row.name,
        code: row.code,
        kind: row.is_base ? 'base' : 'derived',
        dimension: row.dimension,
        base_unit_id: row.base_unit_id || '',
        conversion_factor: row.conversion_factor,
        is_active: row.is_active,
    };
    formError.value = '';
    modal.value = true;
}

const canSave = computed(() => {
    if (!form.value.name.trim() || !form.value.code.trim()) return false;
    if (isBase.value) return true;

    return !!form.value.base_unit_id && Number(form.value.conversion_factor) > 0;
});

async function save() {
    busy.value = true;
    formError.value = '';

    const payload = {
        name: form.value.name,
        code: form.value.code,
        is_base: isBase.value,
        is_active: form.value.is_active,
        ...(isBase.value
            ? { dimension: form.value.dimension }
            : {
                base_unit_id: Number(form.value.base_unit_id),
                conversion_factor: Number(form.value.conversion_factor),
            }),
    };

    try {
        if (form.value.id) await CatalogueApi.updateUnit(form.value.id, payload);
        else await CatalogueApi.createUnit(payload);
        modal.value = false;
        await load();
    } catch (e) {
        formError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not save that unit.';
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
        await CatalogueApi.deleteUnit(deleting.value.id);
        deleting.value = null;
        await load();
    } catch (e) {
        deleteError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not delete that unit.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Units</h1>
                <p class="text-sm text-muted-foreground">
                    One base unit per dimension; everything else is built from it and says what it is worth
                </p>
            </div>
            <button v-if="auth.can('catalogue.units.create')" class="btn-primary" @click="openCreate"><Plus class="size-4" /> New unit</button>
        </div>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard label="Units" :value="kpis.total" tone="brand" :icon="Ruler" sub="on the books" />
            <KpiCard label="Base units" :value="kpis.base" tone="info" :icon="Anchor" sub="what everything converts to" />
            <KpiCard label="Built from a base" :value="kpis.derived" tone="success" :icon="Layers" sub="with a conversion of their own" />
            <KpiCard label="In use" :value="kpis.in_use" tone="warning" :icon="Boxes" sub="measuring an inventory item" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="units"
            empty="No units match these filters."
            :on-row-click="openEdit"
        >
            <template #cell-name="{ row: u }">
                <div class="font-medium text-foreground">
                    {{ u.name }}
                    <code class="ml-1 rounded bg-muted px-1.5 py-0.5 text-xs">{{ u.code }}</code>
                </div>
                <div class="text-xs text-muted-foreground">
                    {{ u.is_base ? 'Base unit' : `Built from ${u.base_unit}` }}
                </div>
            </template>

            <template #cell-dimension="{ row: u }">
                <span
                    class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="DIMENSION_PILL[u.dimension] || 'bg-muted text-muted-foreground'"
                >
                    {{ u.dimension_label }}
                </span>
            </template>

            <template #cell-conversion_label="{ row: u }">
                <span v-if="u.is_base" class="text-muted-foreground">—</span>
                <span v-else class="tabular-nums">{{ u.conversion_label }}</span>
            </template>

            <template #cell-derived_units_count="{ row: u }">
                <span :class="u.derived_units_count ? '' : 'text-muted-foreground'">{{ u.derived_units_count || '—' }}</span>
            </template>

            <template #cell-inventory_items_count="{ row: u }">
                <span :class="u.inventory_items_count ? '' : 'text-muted-foreground'">{{ u.inventory_items_count || '—' }}</span>
            </template>

            <template #cell-is_active="{ row: u }">
                <span class="badge" :class="u.is_active ? 'badge-success' : 'badge-outline'">
                    {{ u.is_active ? 'Active' : 'Inactive' }}
                </span>
            </template>

            <template #actions="{ row: u }">
                <RowActions>
                    <template #default="{ close }">
                        <button v-if="auth.can('catalogue.units.edit')" class="menu-item" @click="close(); openEdit(u)"><Pencil class="size-4" /> Edit</button>
                        <div class="my-1 h-px bg-border"></div>
                        <button v-if="auth.can('catalogue.units.delete')" class="menu-item text-destructive" @click="close(); deleting = u; deleteError = ''">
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
                        <div>
                            <h2 class="text-lg font-semibold text-foreground">{{ form.id ? 'Edit unit' : 'New unit' }}</h2>
                            <p class="mt-0.5 text-sm text-muted-foreground">
                                A base unit stands on its own; anything else is built from one
                            </p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="modal = false"><X class="size-4" /></button>
                    </div>

                    <p v-if="formError" class="mt-3 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">
                        {{ formError }}
                    </p>

                    <div class="mt-4 space-y-3">
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div><label class="label">Name</label><input v-model="form.name" class="input" placeholder="Kilogram" /></div>
                            <div><label class="label">Code</label><input v-model="form.code" class="input" placeholder="kg" /></div>
                        </div>

                        <div>
                            <label class="label">This unit is</label>
                            <div class="flex gap-2">
                                <button
                                    type="button"
                                    class="tab flex-1 justify-center"
                                    :class="isBase ? 'tab-active' : 'border border-input'"
                                    @click="form.kind = 'base'"
                                >
                                    A base unit
                                </button>
                                <button
                                    type="button"
                                    class="tab flex-1 justify-center"
                                    :class="!isBase ? 'tab-active' : 'border border-input'"
                                    @click="form.kind = 'derived'"
                                >
                                    Built from a base
                                </button>
                            </div>
                        </div>

                        <div v-if="isBase">
                            <label class="label">Measures</label>
                            <SearchableSelect
                                v-model="form.dimension"
                                :options="Object.entries(dimensions).map(([value, label]) => ({ value, label }))"
                                :clearable="false"
                                :search-after="99"
                            />
                            <p class="mt-1 text-xs text-muted-foreground">
                                Everything measured this way will convert to this unit.
                            </p>
                        </div>

                        <template v-else>
                            <div>
                                <label class="label">Built from</label>
                                <SearchableSelect
                                    v-model="form.base_unit_id"
                                    :options="baseOptions"
                                    :clearable="false"
                                    placeholder="Pick a base unit…"
                                />
                            </div>
                            <div>
                                <label class="label">
                                    How many {{ chosenBase?.code || 'base units' }} make one {{ form.code || 'of these' }}?
                                </label>
                                <NumberInput v-model="form.conversion_factor" step="0.000001" min="0" />
                            </div>
                        </template>

                        <p class="rounded-lg border bg-muted/40 px-3 py-2 text-sm text-muted-foreground">
                            {{ preview }}
                        </p>

                        <label class="flex items-center gap-2 text-sm">
                            <input v-model="form.is_active" type="checkbox" class="size-4 rounded border-input" />
                            Active
                        </label>
                    </div>

                    <div class="mt-6 flex flex-wrap justify-end gap-2">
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
                        A unit that measures anything, or that other units are built on, cannot be deleted —
                        deactivate it instead so old documents still read correctly.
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
