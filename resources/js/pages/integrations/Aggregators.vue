<script setup>
import { ref, computed, onMounted } from 'vue';
import { AggregatorApi } from '@/lib/integrations';
import { CatalogueApi } from '@/lib/catalogue';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import {
    Plus, Pencil, Link2, Trash2, X, Copy, Truck, Zap, Boxes, AlertTriangle,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const rows = ref([]);
const meta = ref({});
const variants = ref([]);
const variantOptions = computed(() => variants.value.map((v) => ({ value: v.id, label: v.label })));
const loading = ref(true);
const busy = ref(false);
const error = autoHideRef('');
// Failures inside a dialog are shown in that dialog, not on the page behind it.
const dialogError = autoHideRef('');
const notice = autoHideRef('');

const filters = ref({ q: '', status: '', accept: '', mapping: '' });

const fields = [
    { key: 'q', type: 'search', placeholder: 'Name or code…' },
    {
        key: 'status',
        type: 'select',
        label: 'Status',
        any: 'Active and off',
        options: [
            { value: 'active', label: 'Active' },
            { value: 'inactive', label: 'Switched off' },
        ],
    },
    {
        key: 'accept',
        type: 'select',
        label: 'On arrival',
        any: 'Any handling',
        options: [
            { value: 'auto', label: 'Fires to kitchen' },
            { value: 'manual', label: 'Held for review' },
        ],
    },
    {
        key: 'mapping',
        type: 'select',
        label: 'SKUs',
        any: 'Mapped and not',
        options: [
            { value: 'mapped', label: 'Has mapped SKUs' },
            { value: 'unmapped', label: 'Nothing mapped' },
        ],
    },
];

const kpis = computed(() => meta.value.kpis ?? null);

const columns = [
    { key: 'name', label: 'Aggregator', sortable: true },
    { key: 'mapped_skus', label: 'Mapped SKUs', align: 'right', numeric: true, sortable: true },
    { key: 'orders_count', label: 'Orders', align: 'right', numeric: true, sortable: true },
    { key: 'auto_accept', label: 'On arrival' },
    { key: 'is_active', label: 'Status' },
];

onMounted(async () => {
    const items = await CatalogueApi.menuItems();
    variants.value = items.flatMap((i) =>
        (i.variants || []).map((v) => ({ id: v.id, label: `${i.name} (${v.name})` }))
    );
    await load();
});

async function load() {
    loading.value = true;
    try {
        const payload = await AggregatorApi.list({
            q: filters.value.q || undefined,
            status: filters.value.status || undefined,
            accept: filters.value.accept || undefined,
            mapping: filters.value.mapping || undefined,
        });
        rows.value = payload.data;
        meta.value = payload.meta ?? {};
    } finally {
        loading.value = false;
    }
}

/* ---- Aggregator form ---------------------------------------------------- */
const form = ref({ open: false, id: null, data: {} });
// A freshly-issued token is shown once and never again.
const issuedToken = ref('');

// An aggregator set up by mistake can be deleted; one that has already
// sent orders is refused by the server (deactivate it instead).
const deleting = ref(null);
async function confirmDelete() {
    busy.value = true;
    error.value = '';
    try {
        await AggregatorApi.remove(deleting.value.id);
        deleting.value = null;
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not delete the aggregator.';
        deleting.value = null;
    } finally {
        busy.value = false;
    }
}

function openForm(a = null) {
    dialogError.value = '';
    issuedToken.value = '';
    form.value = {
        open: true,
        id: a?.id ?? null,
        data: a
            ? { name: a.name, is_active: a.is_active, auto_accept: a.auto_accept }
            : { name: '', is_active: true, auto_accept: true },
    };
}

async function save() {
    busy.value = true;
    dialogError.value = '';
    try {
        if (form.value.id) {
            await AggregatorApi.update(form.value.id, form.value.data);
            form.value.open = false;
        } else {
            const created = await AggregatorApi.create(form.value.data);
            issuedToken.value = created.api_token;
        }
        await load();
    } catch (e) {
        dialogError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not save the aggregator.';
    } finally {
        busy.value = false;
    }
}

function copyToken() {
    navigator.clipboard?.writeText(issuedToken.value);
    notice.value = 'Token copied.';
}

/* ---- SKU mapping -------------------------------------------------------- */
const mapping = ref({ open: false, aggregator: null, skus: [], loading: false });
const skuForm = ref({ external_sku: '', external_name: '', menu_item_variant_id: '' });

async function openMapping(a) {
    dialogError.value = '';
    mapping.value = { open: true, aggregator: a, skus: [], loading: true };
    skuForm.value = { external_sku: '', external_name: '', menu_item_variant_id: '' };
    try {
        mapping.value.skus = await AggregatorApi.skus(a.id);
    } finally {
        mapping.value.loading = false;
    }
}

async function addSku() {
    busy.value = true;
    dialogError.value = '';
    try {
        await AggregatorApi.addSku(mapping.value.aggregator.id, {
            external_sku: skuForm.value.external_sku,
            external_name: skuForm.value.external_name || null,
            menu_item_variant_id: Number(skuForm.value.menu_item_variant_id),
        });
        await openMapping(mapping.value.aggregator);
        await load();
    } catch (e) {
        dialogError.value = e.response?.data?.message || 'Could not map that SKU.';
    } finally {
        busy.value = false;
    }
}

async function removeSku(sku) {
    await AggregatorApi.removeSku(mapping.value.aggregator.id, sku.id);
    await openMapping(mapping.value.aggregator);
    await load();
}
// SKU mapping list in the aggregator dialog (shared DataTable).
const skuColumns = [
    { key: 'external_sku', label: 'Their SKU' },
    { key: 'external_name', label: 'Their name' },
    { key: 'variant', label: 'Our item' },
];

</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Aggregators</h1>
                <p class="text-sm text-muted-foreground">
                    Their orders arrive at <code class="rounded bg-muted px-1">POST /api/integrations/orders</code> and
                    take the same kitchen and stock path as a walk-in
                </p>
            </div>
            <button class="btn-primary" @click="openForm()"><Plus class="size-4" /> New aggregator</button>
        </div>

        <p v-if="notice" class="rounded-lg border border-primary/30 bg-primary/5 px-4 py-2.5 text-sm text-primary">{{ notice }}</p>
        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>
        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard label="Partners" :value="kpis.total" :icon="Truck" tone="primary" :sub="`${kpis.active} active`" />
            <KpiCard label="Orders ingested" :value="kpis.orders" :icon="Zap" tone="brand" sub="through this door" />
            <KpiCard label="Mapped SKUs" :value="kpis.mapped_skus" :icon="Boxes" tone="info" sub="matched to the menu" />
            <KpiCard
                label="Live but unmapped"
                :value="kpis.unmapped"
                :icon="AlertTriangle"
                :tone="kpis.unmapped ? 'danger' : 'muted'"
                sub="orders would arrive unpriceable"
            />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="aggregators"
            empty="No aggregators match these filters."
            :on-row-click="openForm"
        >
            <template #cell-name="{ row: a }">
                <div class="font-medium text-foreground">
                    {{ a.name }}
                    <code class="ml-1 rounded bg-muted px-1.5 py-0.5 text-xs">{{ a.code }}</code>
                </div>
            </template>

            <template #cell-mapped_skus="{ row: a }">
                <span :class="a.mapped_skus ? '' : 'font-medium text-destructive'">
                    {{ a.mapped_skus || 'none' }}
                </span>
            </template>

            <template #cell-orders_count="{ row: a }">
                <span :class="a.orders_count ? '' : 'text-muted-foreground'">{{ a.orders_count || '—' }}</span>
            </template>

            <template #cell-auto_accept="{ row: a }">
                <span class="text-muted-foreground">
                    {{ a.auto_accept ? 'Fire to kitchen' : 'Hold for review' }}
                </span>
            </template>

            <template #cell-is_active="{ row: a }">
                <span class="badge" :class="a.is_active ? 'badge-success' : 'badge-outline'">
                    {{ a.is_active ? 'Active' : 'Off' }}
                </span>
            </template>

            <template #actions="{ row: a }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openMapping(a)"><Link2 class="size-4" /> Map SKUs</button>
                        <button class="menu-item" @click="close(); openForm(a)"><Pencil class="size-4" /> Edit</button>
                        <button class="menu-item text-destructive" @click="close(); deleting = a"><Trash2 class="size-4" /> Delete</button>
                    </template>
                </RowActions>
            </template>
        </DataTable>

        <!-- Aggregator form -->
        <teleport to="body">
            <div v-if="form.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="form.open = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto">
                    <div class="flex items-start justify-between">
                        <h2 class="text-lg font-semibold text-foreground">{{ form.id ? 'Edit aggregator' : 'New aggregator' }}</h2>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="form.open = false"><X class="size-4" /></button>
                    </div>

                    <!-- The token is shown exactly once; only its hash is stored. -->
                    <div v-if="issuedToken" class="mt-4 rounded-lg border border-primary/30 bg-primary/5 p-3">
                        <p class="text-sm font-medium text-primary">Copy this token now — it is not shown again.</p>
                        <div class="mt-2 flex items-center gap-2">
                            <code class="flex-1 truncate rounded bg-background px-2 py-1 text-xs">{{ issuedToken }}</code>
                            <button class="btn-outline !h-8" @click="copyToken"><Copy class="size-4" /></button>
                        </div>
                        <p class="mt-2 text-xs text-muted-foreground">
                            Send it as <code>Authorization: Bearer &lt;token&gt;</code> to /api/integrations/orders.
                        </p>
                    </div>

                    <div v-else class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="sm:col-span-2"><label class="label">Name</label><input v-model="form.data.name" class="input" placeholder="foodpanda" /></div>
                        <label class="sm:col-span-2 flex items-center gap-2 text-sm">
                            <input v-model="form.data.auto_accept" type="checkbox" class="size-4 rounded border-input" />
                            Fire straight to the kitchen on arrival
                        </label>
                        <label class="sm:col-span-2 flex items-center gap-2 text-sm">
                            <input v-model="form.data.is_active" type="checkbox" class="size-4 rounded border-input" /> Active
                        </label>
                    </div>

                    <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="form.open = false">{{ issuedToken ? 'Done' : 'Cancel' }}</button>
                        <button v-if="!issuedToken" class="btn-primary" :disabled="busy || !form.data.name" @click="save">Save</button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- SKU mapping -->
        <teleport to="body">
            <div v-if="mapping.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="mapping.open = false"></div>
                <div class="card relative z-10 flex max-h-[calc(100svh-2rem)] sm:max-h-[85vh] w-full max-w-2xl flex-col">
                    <div class="flex items-start justify-between">
                        <div>
                            <h2 class="text-lg font-semibold text-foreground">{{ mapping.aggregator?.name }} — SKU mapping</h2>
                            <p class="mt-0.5 text-sm text-muted-foreground">
                                An order with an unmapped SKU is rejected rather than guessed at.
                            </p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="mapping.open = false"><X class="size-4" /></button>
                    </div>

                    <div class="mt-4 flex flex-wrap items-end gap-2 rounded-lg border p-3">
                        <div class="w-40"><label class="label">Their SKU</label><input v-model="skuForm.external_sku" class="input !h-8" /></div>
                        <div class="w-40"><label class="label">Their name</label><input v-model="skuForm.external_name" class="input !h-8" /></div>
                        <div class="min-w-56 flex-1">
                            <label class="label">Our item</label>
                            <SearchableSelect v-model="skuForm.menu_item_variant_id" :options="variantOptions" :clearable="false" placeholder="Select…" class="[&>button]:!h-8" />
                        </div>
                        <button class="btn-primary !h-8" :disabled="busy || !skuForm.external_sku || !skuForm.menu_item_variant_id" @click="addSku">
                            <Plus class="size-4" /> Map
                        </button>
                    </div>
                    <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>

                    <div class="mt-3 min-h-0 flex-1 overflow-y-auto">
                        <DataTable :columns="skuColumns" :rows="mapping.skus" :loading="mapping.loading" :page-size="0" max-height="" actions item-label="mappings" empty="Nothing mapped yet.">
                            <template #cell-external_sku="{ row: s }"><span class="font-medium text-foreground">{{ s.external_sku }}</span></template>
                            <template #cell-external_name="{ row: s }"><span class="text-muted-foreground">{{ s.external_name || '—' }}</span></template>
                            <template #actions="{ row: s }">
                                <button class="btn-ghost !h-8 !w-8 !px-0 text-destructive" @click="removeSku(s)"><Trash2 class="size-4" /></button>
                            </template>
                        </DataTable>
                    </div>
                </div>
            </div>
        </teleport>
        <!-- Delete an aggregator -->
        <teleport to="body">
            <div v-if="deleting" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="deleting = null"></div>
                <div class="card relative z-10 w-full max-w-sm">
                    <h2 class="text-lg font-semibold text-foreground">Delete {{ deleting.name }}?</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Its SKU mappings go with it and its API token stops working. An aggregator that has already
                        sent orders cannot be deleted — deactivate it instead.
                    </p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" :disabled="busy" @click="deleting = null">Cancel</button>
                        <button class="btn-destructive" :disabled="busy" @click="confirmDelete"><Trash2 class="size-4" /> Delete</button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
