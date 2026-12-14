<script setup>
import { ref, computed, onMounted } from 'vue';
import { CatalogueApi } from '@/lib/catalogue';
import DataTable from '@/components/DataTable.vue';
import NumberInput from '@/components/NumberInput.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import {
    Plus, Pencil, Trash2, X, Loader2, Percent, CheckCircle2, Tags, ReceiptText,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Tax rates.
 *
 * A rate is either charged ON TOP of the price or already INSIDE it, and that
 * one flag decides what the customer pays — so it is stated in words on every
 * row rather than left as a column nobody reads twice.
 */
const rows = ref([]);
const kpis = ref(null);
const loading = ref(true);
const error = autoHideRef('');
const busy = ref(false);

const filters = ref({ q: '', type: '', is_active: '' });

const fields = [
    { key: 'q', type: 'search', placeholder: 'Tax name…' },
    {
        key: 'type',
        type: 'select',
        label: 'Type',
        any: 'Any type',
        options: [
            { value: 'exclusive', label: 'Added on top' },
            { value: 'inclusive', label: 'Included in the price' },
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
];

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await CatalogueApi.taxIndex({
            q: filters.value.q || undefined,
            type: filters.value.type || undefined,
            is_active: filters.value.is_active === '' ? undefined : filters.value.is_active,
        });
        rows.value = res.data;
        kpis.value = res.meta?.kpis ?? null;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load taxes.';
    } finally {
        loading.value = false;
    }
}

const columns = [
    { key: 'name', label: 'Tax', sortable: true },
    { key: 'rate', label: 'Rate', align: 'right', numeric: true, sortable: true },
    { key: 'is_inclusive', label: 'Charged', sortable: true },
    { key: 'usage_count', label: 'Used by', align: 'right', numeric: true, sortable: true },
    { key: 'is_active', label: 'Status' },
];

/* ---- Create / edit ------------------------------------------------------ */

const modal = ref(false);
const formError = autoHideRef('');
const form = ref(blank());

function blank() {
    return { id: null, name: '', rate: 0, is_inclusive: false, is_active: true };
}

/** What the flag actually means to a customer, on a round Rs 100. */
const preview = computed(() => {
    const rate = Number(form.value.rate) || 0;
    if (!rate) return 'A zero rate charges nothing — useful for exempt items.';

    if (form.value.is_inclusive) {
        const net = 100 / (1 + rate / 100);

        return `A Rs 100 price already contains Rs ${(100 - net).toFixed(2)} of tax — the customer still pays Rs 100.`;
    }

    return `A Rs 100 price becomes Rs ${(100 + rate).toFixed(2)} at the till.`;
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
        rate: row.rate,
        is_inclusive: row.is_inclusive,
        is_active: row.is_active,
    };
    formError.value = '';
    modal.value = true;
}

async function save() {
    busy.value = true;
    formError.value = '';
    try {
        if (form.value.id) await CatalogueApi.updateTax(form.value.id, form.value);
        else await CatalogueApi.createTax(form.value);
        modal.value = false;
        await load();
    } catch (e) {
        formError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not save that tax.';
    } finally {
        busy.value = false;
    }
}

const canSave = computed(() => form.value.name.trim() && Number(form.value.rate) >= 0);

/* ---- Delete ------------------------------------------------------------- */

const deleting = ref(null);
const deleteError = autoHideRef('');

// A tax charged by anything cannot be deleted — those items would silently
// stop being taxed.
const blocked = computed(() => (deleting.value?.usage_count ?? 0) > 0);

async function confirmDelete() {
    busy.value = true;
    deleteError.value = '';
    try {
        await CatalogueApi.deleteTax(deleting.value.id);
        deleting.value = null;
        await load();
    } catch (e) {
        deleteError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not delete that tax.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Taxes</h1>
                <p class="text-sm text-muted-foreground">
                    The rates charged on what you sell — added on top of a price, or already inside it
                </p>
            </div>
            <button class="btn-primary" @click="openCreate"><Plus class="size-4" /> New tax</button>
        </div>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard label="Taxes" :value="kpis.total" tone="brand" :icon="Percent" sub="on the books" />
            <KpiCard label="Active" :value="kpis.active" tone="success" :icon="CheckCircle2" sub="available to items" />
            <KpiCard label="In use" :value="kpis.in_use" tone="info" :icon="Tags" sub="charged by something" />
            <KpiCard label="Inclusive" :value="kpis.inclusive" tone="warning" :icon="ReceiptText" sub="already inside the price" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="taxes"
            empty="No taxes match these filters."
            :on-row-click="openEdit"
        >
            <template #cell-name="{ row: t }">
                <div class="font-medium text-foreground">{{ t.name }}</div>
            </template>

            <template #cell-rate="{ row: t }">
                <span class="font-medium">{{ t.rate }}%</span>
            </template>

            <template #cell-is_inclusive="{ row: t }">
                <span
                    class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="t.is_inclusive ? 'bg-amber-100 text-amber-700' : 'bg-sky-100 text-sky-700'"
                >
                    {{ t.is_inclusive ? 'Included in the price' : 'Added on top' }}
                </span>
            </template>

            <template #cell-usage_count="{ row: t }">
                <span v-if="t.usage_count" :title="`${t.menu_items_count} menu item(s), ${t.combos_count} combo(s)`">
                    {{ t.usage_count }}
                </span>
                <span v-else class="text-muted-foreground">—</span>
            </template>

            <template #cell-is_active="{ row: t }">
                <span class="badge" :class="t.is_active ? 'badge-success' : 'badge-outline'">
                    {{ t.is_active ? 'Active' : 'Inactive' }}
                </span>
            </template>

            <template #actions="{ row: t }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openEdit(t)"><Pencil class="size-4" /> Edit</button>
                        <div class="my-1 h-px bg-border"></div>
                        <button
                            class="menu-item"
                            :class="t.usage_count ? 'text-muted-foreground' : 'text-destructive'"
                            :title="t.usage_count ? 'In use — move those items to another rate first' : ''"
                            @click="close(); deleting = t; deleteError = ''"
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
                        <h2 class="text-lg font-semibold text-foreground">{{ form.id ? 'Edit tax' : 'New tax' }}</h2>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="modal = false"><X class="size-4" /></button>
                    </div>

                    <p v-if="formError" class="mt-3 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">
                        {{ formError }}
                    </p>

                    <div class="mt-4 space-y-3">
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div><label class="label">Name</label><input v-model="form.name" class="input" placeholder="GST" /></div>
                            <div>
                                <label class="label">Rate (%)</label>
                                <NumberInput v-model="form.rate" min="0" max="100" step="0.01" />
                            </div>
                        </div>

                        <div>
                            <label class="label">How it is charged</label>
                            <div class="flex gap-2">
                                <button
                                    type="button"
                                    class="tab flex-1 justify-center"
                                    :class="!form.is_inclusive ? 'tab-active' : 'border border-input'"
                                    @click="form.is_inclusive = false"
                                >
                                    Added on top
                                </button>
                                <button
                                    type="button"
                                    class="tab flex-1 justify-center"
                                    :class="form.is_inclusive ? 'tab-active' : 'border border-input'"
                                    @click="form.is_inclusive = true"
                                >
                                    Inside the price
                                </button>
                            </div>
                        </div>

                        <p class="rounded-lg border bg-muted/40 px-3 py-2 text-sm text-muted-foreground">
                            {{ preview }}
                        </p>

                        <p v-if="form.id" class="rounded-lg border border-amber-300/40 bg-amber-500/10 px-3 py-2 text-xs text-amber-700">
                            Changing a rate changes what every item using it charges from the next sale on. Past
                            sales keep the tax they were rung up with.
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
                    <h2 class="text-lg font-semibold text-foreground">
                        {{ blocked ? `${deleting.name} is in use` : `Delete ${deleting.name}?` }}
                    </h2>

                    <p v-if="blocked" class="mt-1 text-sm text-muted-foreground">
                        {{ deleting.usage_count }} item{{ deleting.usage_count === 1 ? '' : 's' }} still charge{{ deleting.usage_count === 1 ? 's' : '' }}
                        it. Move {{ deleting.usage_count === 1 ? 'it' : 'them' }} to another rate, or deactivate this
                        one — deleting it would leave {{ deleting.usage_count === 1 ? 'it' : 'them' }} untaxed at the till.
                    </p>
                    <p v-else class="mt-1 text-sm text-muted-foreground">
                        Nothing charges this tax, so nothing else changes.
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
