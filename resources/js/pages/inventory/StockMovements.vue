<script setup>
import { useAuthStore } from '@/stores/auth';
import { localMonthStart } from '@/lib/dates';
import { ref, computed, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { InventoryApi, STOCK_MOVEMENT_TYPES, STOCK_MOVEMENT_PILLS } from '@/lib/inventory';
import { CatalogueApi } from '@/lib/catalogue';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import { useServerList } from '@/composables/useServerList';
import NumberInput from '@/components/NumberInput.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import DatePicker from '@/components/DatePicker.vue';
import {
    Plus, X, Loader2, Eye, ArrowLeftRight, ArrowDownToLine, ArrowUpFromLine, Scale,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';
const auth = useAuthStore();

/**
 * The stock ledger, as its own screen (mirrors the inventory-pos Stock
 * Movements page): every reason stock moved, in one list.
 *
 * Wastage used to be a document of its own; it is a movement TYPE now, along
 * with breakage, expiry, staff meals and comps. Stock that leaves this way is
 * a real cost, so recording one posts a journal entry too — the reference is
 * on the row. Purchases, returns, sales and count corrections appear here as
 * well but are written by their own documents and cannot be typed by hand.
 */
const { format } = useMoney();
const route = useRoute();

const qty = (n) => Number(n).toLocaleString(undefined, { maximumFractionDigits: 4 });
const signedQty = (n) => (Number(n) > 0 ? '+' : '') + qty(n);

const monthStart = () => {
    return localMonthStart();
};
const today = () => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

const filters = ref({
    q: '',
    type: '',
    direction: '',
    // Arriving from an item's "View movements" opens the ledger already
    // narrowed to that item.
    inventory_item_id: route.query.item ? String(route.query.item) : '',
    from: monthStart(),
    to: today(),
});

const kpis = ref(null);
const types = ref({ ...STOCK_MOVEMENT_TYPES });
const manualTypes = ref([]);
const items = ref([]);
const error = autoHideRef('');

// The ledger only grows, so it is paged on the server rather than cut off at
// the newest few hundred rows.
const list = useServerList((params) =>
    InventoryApi.movements({
        q: filters.value.q || undefined,
        type: filters.value.type || undefined,
        direction: filters.value.direction || undefined,
        inventory_item_id: filters.value.inventory_item_id || undefined,
        from: filters.value.from || undefined,
        to: filters.value.to || undefined,
        ...params,
    }),
);
const loading = computed(() => list.loading);

const itemOptions = computed(() =>
    items.value.map((i) => ({ value: String(i.id), label: i.name, hint: i.sku || i.base_unit || '' })),
);

const fields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Item, SKU, reason or entry #…' },
    {
        key: 'type',
        type: 'select',
        label: 'Type',
        any: 'All types',
        options: Object.entries(types.value).map(([value, label]) => ({ value, label })),
    },
    {
        key: 'direction',
        type: 'select',
        label: 'Direction',
        any: 'In and out',
        options: [
            { value: 'in', label: 'Stock in' },
            { value: 'out', label: 'Stock out' },
        ],
    },
    { key: 'inventory_item_id', type: 'select', label: 'Item', any: 'All items', options: itemOptions.value },
    { key: 'from', type: 'date', label: 'From' },
    { key: 'to', type: 'date', label: 'To' },
]);

onMounted(async () => {
    loadItems();
    await load();
});

async function loadItems() {
    try {
        items.value = await CatalogueApi.inventoryItems();
    } catch {
        items.value = [];
    }
}

async function load() {
    error.value = '';
    try {
        const res = await list.reload();
        kpis.value = res?.meta?.kpis ?? null;
        types.value = res?.meta?.types ?? types.value;
        manualTypes.value = res?.meta?.manual_types ?? [];
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the stock ledger.';
    }
}

const columns = [
    { key: 'business_date', label: 'Date', sortKey: 'business_date' },
    { key: 'item', label: 'Item', sortKey: 'item' },
    { key: 'branch', label: 'Branch', sortKey: 'branch' },
    { key: 'type', label: 'Type', align: 'center', sortKey: 'type' },
    { key: 'quantity_base', label: 'Qty', align: 'center', numeric: true, sortKey: 'quantity_base' },
    { key: 'value', label: 'Total Cost', align: 'right', numeric: true, sortKey: 'value' },
    { key: 'reason', label: 'Reason' , align: 'right' },
];

const seesCost = computed(() => auth.can('catalogue.costs.view'));
const shownColumns = computed(() => columns.filter((c) => seesCost.value || !['price', 'food_cost', 'food_cost_percent', 'margin', 'cost_per_base_unit', 'value', 'unit_cost', 'selling_price'].includes(c.key)));

function typeLabel(type) {
    return types.value[type] || STOCK_MOVEMENT_TYPES[type] || type;
}

/* ---- Record a movement -------------------------------------------------- */

/**
 * Several movements can be recorded in one go: one row per item. The date is
 * shared; the type, direction, quantity and reason are per row. The quantity is
 * always a positive number in the item's BASE unit — the type decides which way
 * stock goes.
 */
let rowKey = 0;
const blankRow = (inventory_item_id = '') => ({
    key: ++rowKey,
    inventory_item_id,
    type: manualTypes.value[0]?.value || 'wastage',
    direction: 'out',
    quantity: null,
    reason: '',
    error: '',
    done: false,
});

const form = ref({ open: false, business_date: '', rows: [], busy: false, error: '' });

const itemById = (id) => items.value.find((i) => String(i.id) === String(id)) || null;
const typeOf = (row) => manualTypes.value.find((t) => t.value === row.type) || null;
const directionChoiceOf = (row) => typeOf(row)?.direction === 'either';
const directionOf = (row) => (directionChoiceOf(row) ? row.direction : typeOf(row)?.direction || 'out');

const typeOptions = computed(() =>
    manualTypes.value.map((t) => ({
        value: t.value,
        label: t.label,
        hint: t.direction === 'either' ? 'in or out' : t.direction,
    })),
);

const directionOptions = [
    { value: 'out', label: 'Stock out' },
    { value: 'in', label: 'Stock in' },
];

/**
 * What this row leaves on the shelf. Rows for the SAME item count in order, so
 * two wastage rows for one item cannot together write off more than is there.
 */
function projectedFor(index) {
    const row = form.value.rows[index];
    const item = itemById(row.inventory_item_id);
    if (!item) return null;

    let onHand = Number(item.on_hand_base ?? 0);
    for (let i = 0; i <= index; i++) {
        const r = form.value.rows[i];
        if (r.done || String(r.inventory_item_id) !== String(row.inventory_item_id)) continue;
        const amount = Number(r.quantity) || 0;
        onHand += directionOf(r) === 'out' ? -amount : amount;
    }

    return onHand;
}
const beyondOnHandAt = (i) => directionOf(form.value.rows[i]) === 'out' && (projectedFor(i) ?? 0) < 0;

function openForm() {
    form.value = {
        open: true,
        business_date: today(),
        rows: [blankRow(filters.value.inventory_item_id || '')],
        busy: false,
        error: '',
    };
}
const addRow = () => form.value.rows.push(blankRow());
const removeRow = (i) => {
    form.value.rows.splice(i, 1);
    if (!form.value.rows.length) form.value.rows.push(blankRow());
};

const rowReady = (row, i) =>
    row.inventory_item_id && Number(row.quantity) > 0 && !beyondOnHandAt(i);
const pending = computed(() => form.value.rows.filter((r) => !r.done));
const canSave = computed(
    () => pending.value.length > 0 && form.value.rows.every((r, i) => r.done || rowReady(r, i)),
);

// One request per row, in order. A row that is refused stays on screen with
// its own message; the ones that went through are recorded and drop away.
async function save() {
    form.value.busy = true;
    form.value.error = '';
    let saved = 0;
    for (const row of form.value.rows) {
        if (row.done) continue;
        row.error = '';
        try {
            await InventoryApi.recordMovement({
                inventory_item_id: Number(row.inventory_item_id),
                type: row.type,
                quantity: Number(row.quantity),
                direction: directionChoiceOf(row) ? row.direction : undefined,
                business_date: form.value.business_date || undefined,
                reason: row.reason.trim() || undefined,
            });
            row.done = true;
            saved++;
        } catch (e) {
            row.error =
                Object.values(e.response?.data?.errors || {})[0]?.[0] ||
                e.response?.data?.message ||
                'Could not record that movement.';
        }
    }
    form.value.busy = false;

    if (saved) await Promise.all([load(), loadItems()]);
    if (form.value.rows.every((r) => r.done)) {
        form.value.open = false;
    } else {
        form.value.rows = form.value.rows.filter((r) => !r.done);
        form.value.error = saved
            ? `${saved} recorded. Fix the rest and record again.`
            : 'Nothing was recorded — check the rows marked below.';
    }
}

/* ---- Movement detail ---------------------------------------------------- */

const viewing = ref(null);
const detailLoading = ref(false);

async function openShow(row) {
    viewing.value = row;
    detailLoading.value = true;
    try {
        viewing.value = await InventoryApi.movement(row.id);
    } catch {
        // Keep the list row on screen — it already holds most of the facts.
    } finally {
        detailLoading.value = false;
    }
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Stock movements</h1>
                <p class="text-sm text-muted-foreground">
                    Every reason stock moved — deliveries, sales, wastage, corrections
                </p>
            </div>
            <button class="btn-primary" @click="openForm"><Plus class="size-4" /> Record movement</button>
        </div>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard label="Movements" :value="kpis.entries" tone="brand" :icon="ArrowLeftRight" sub="in the selected range" />
            <KpiCard v-if="seesCost" label="Stock in" :value="kpis.in_value" money tone="success" :icon="ArrowDownToLine" sub="value that arrived" />
            <KpiCard v-if="seesCost" label="Stock out" :value="kpis.out_value" money tone="danger" :icon="ArrowUpFromLine" sub="value that left" />
            <KpiCard
                v-if="seesCost"
                label="Net change"
                :value="kpis.net_value"
                money
                emphasise
                :tone="kpis.net_value < 0 ? 'warning' : 'info'"
                :icon="Scale"
                sub="what the shelf gained or lost"
            />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="shownColumns"
            :rows="list.rows"
            :loading="loading"
            :server="list.state"
            @change="list.change"
            actions
            item-label="movements"
            empty="No stock movements in this range."
            :on-row-click="openShow"
        >
            <template #cell-item="{ row: m }">
                <div class="font-medium text-foreground">{{ m.item || '—' }}</div>
                <div v-if="m.sku" class="text-xs text-muted-foreground">{{ m.sku }}</div>
            </template>

            <template #cell-branch="{ row: m }">
                <span class="text-sm text-foreground">{{ m.branch || '—' }}</span>
            </template>

            <template #cell-type="{ row: m }">
                <span
                    class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="STOCK_MOVEMENT_PILLS[m.type] || 'bg-muted text-muted-foreground'"
                >
                    {{ typeLabel(m.type) }}
                </span>
            </template>

            <template #cell-quantity_base="{ row: m }">
                <span class="tabular-nums" :class="m.direction === 'out' ? 'text-destructive' : 'text-emerald-600'">
                    {{ signedQty(m.quantity_base) }}
                </span>
                <span class="text-muted-foreground"> {{ m.base_unit }}</span>
            </template>

            <template #cell-value="{ row: m }">
                <span class="tabular-nums">{{ format(Math.abs(m.value)) }}</span>
            </template>

            <template #cell-reason="{ row: m }">
                <div class="max-w-64 truncate" :title="m.reason || ''">{{ m.reason || '—' }}</div>
            </template>

            <template #cell-journal_reference="{ row: m }">
                <code v-if="m.journal_reference" class="rounded bg-muted px-1.5 py-0.5 text-xs">{{ m.journal_reference }}</code>
                <span v-else class="text-xs text-muted-foreground">—</span>
            </template>

            <template #actions="{ row: m }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openShow(m)"><Eye class="size-4" /> View</button>
                    </template>
                </RowActions>
            </template>

            <template #footer="{ rows: shown }">
                <tr>
                    <td colspan="4" class="text-right text-muted-foreground">
                        {{ shown.length }} movement{{ shown.length === 1 ? '' : 's' }} shown
                    </td>
                    <td class="text-right font-semibold tabular-nums">
                        {{ format(shown.reduce((s, m) => s + Math.abs(m.value), 0)) }}
                    </td>
                    <td colspan="3"></td>
                </tr>
            </template>
        </DataTable>

        <!-- Record a movement -->
        <teleport to="body">
            <div v-if="form.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="form.open = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-5xl sm:overflow-y-auto">
                    <div class="flex items-start justify-between">
                        <div>
                            <h2 class="text-lg font-semibold text-foreground">Record stock movements</h2>
                            <p class="mt-0.5 text-sm text-muted-foreground">
                                Add a row for each item — wastage, breakage, a staff meal, a correction. They move stock now and post their cost.
                            </p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="form.open = false"><X class="size-4" /></button>
                    </div>

                    <p v-if="form.error" class="mt-3 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">{{ form.error }}</p>

                    <div class="mt-4 max-w-xs">
                        <label class="label">Business date (all rows)</label>
                        <!-- Stock can only have moved on a day that has already come. -->
                        <DatePicker v-model="form.business_date" :max="today()" />
                    </div>

                    <div class="mt-4 space-y-2">
                        <div class="hidden grid-cols-[minmax(0,2.2fr)_minmax(0,1.3fr)_minmax(0,1.1fr)_minmax(0,1fr)_minmax(0,1.8fr)_2rem] gap-2 px-1 text-xs font-medium text-muted-foreground lg:grid">
                            <span>Item</span><span>Type</span><span>Direction</span><span>Qty</span><span>Reason (optional)</span><span></span>
                        </div>

                        <div v-for="(row, i) in form.rows" :key="row.key" class="rounded-lg border bg-muted/20 p-2"
                            :class="row.error ? 'border-destructive/50' : ''">
                            <div class="grid gap-2 lg:grid-cols-[minmax(0,2.2fr)_minmax(0,1.3fr)_minmax(0,1.1fr)_minmax(0,1fr)_minmax(0,1.8fr)_2rem] lg:items-start">
                                <SearchableSelect
                                    v-model="row.inventory_item_id"
                                    :options="itemOptions"
                                    :search-after="0"
                                    :clearable="false"
                                    placeholder="Search for an item…"
                                />
                                <SearchableSelect v-model="row.type" :options="typeOptions" :clearable="false" placeholder="Type" />
                                <SearchableSelect
                                    v-if="directionChoiceOf(row)"
                                    v-model="row.direction"
                                    :options="directionOptions"
                                    :clearable="false"
                                    :search-after="99"
                                />
                                <input v-else class="input bg-muted" :value="directionOf(row) === 'out' ? 'Stock out' : 'Stock in'" disabled />
                                <div class="flex items-center gap-1">
                                    <NumberInput v-model="row.quantity" step="0.0001" min="0" placeholder="0" />
                                    <span class="w-8 shrink-0 text-xs text-muted-foreground">{{ itemById(row.inventory_item_id)?.base_unit || '' }}</span>
                                </div>
                                <input v-model="row.reason" class="input" placeholder="Optional" />
                                <button class="btn-ghost !h-9 !w-8 !px-0 text-destructive" title="Remove this row" @click="removeRow(i)"><X class="size-4" /></button>
                            </div>

                            <p v-if="itemById(row.inventory_item_id)" class="mt-1 px-1 text-xs text-muted-foreground">
                                On hand
                                <span class="tabular-nums text-foreground">{{ qty(itemById(row.inventory_item_id).on_hand_base ?? 0) }} {{ itemById(row.inventory_item_id).base_unit }}</span>
                                → after this
                                <span class="font-medium tabular-nums" :class="(projectedFor(i) ?? 0) < 0 ? 'text-destructive' : 'text-foreground'">
                                    {{ qty(projectedFor(i) ?? 0) }} {{ itemById(row.inventory_item_id).base_unit }}
                                </span>
                            </p>
                            <p v-if="beyondOnHandAt(i)" class="mt-1 px-1 text-xs text-destructive">
                                That is more than is on hand. Record what actually left the shelf, or count the item first.
                            </p>
                            <p v-if="row.error" class="mt-1 px-1 text-xs font-medium text-destructive">{{ row.error }}</p>
                        </div>
                    </div>

                    <button class="btn-outline mt-3 !h-8" @click="addRow"><Plus class="size-4" /> Add another item</button>

                    <p v-if="form.rows.some((r) => typeOf(r)?.account_code)" class="mt-3 rounded-lg border border-amber-300/40 bg-amber-500/10 px-3 py-2 text-xs text-amber-700">
                        Some of these cost the business real money, so they post to the ledger against Inventory as well as
                        moving the shelf.
                    </p>

                    <div class="mt-6 flex flex-wrap items-center justify-end gap-2">
                        <span class="mr-auto text-sm text-muted-foreground">{{ pending.length }} {{ pending.length === 1 ? 'movement' : 'movements' }}</span>
                        <button class="btn-ghost" @click="form.open = false">Cancel</button>
                        <button class="btn-primary" :disabled="form.busy || !canSave" @click="save">
                            <Loader2 v-if="form.busy" class="size-4 animate-spin" />
                            Record {{ pending.length > 1 ? `${pending.length} movements` : 'movement' }}
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Movement detail -->
        <teleport to="body">
            <div v-if="viewing" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="viewing = null"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-2xl sm:overflow-y-auto">
                    <div class="flex items-start justify-between gap-4 border-b pb-4">
                        <div class="flex flex-wrap items-center gap-3">
                            <span
                                class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium"
                                :class="STOCK_MOVEMENT_PILLS[viewing.type] || 'bg-muted text-muted-foreground'"
                            >
                                {{ typeLabel(viewing.type) }}
                            </span>
                            <h2 class="text-lg font-semibold text-foreground">{{ viewing.item }}</h2>
                            <Loader2 v-if="detailLoading" class="size-4 animate-spin text-muted-foreground" />
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="viewing = null"><X class="size-4" /></button>
                    </div>

                    <dl class="mt-5 grid gap-x-6 gap-y-4 sm:grid-cols-3">
                        <div>
                            <dt class="text-xs font-medium text-muted-foreground">Date</dt>
                            <dd class="mt-1 font-medium">{{ viewing.business_date || '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-muted-foreground">Qty</dt>
                            <dd class="mt-1 font-medium tabular-nums" :class="viewing.direction === 'out' ? 'text-destructive' : 'text-emerald-600'">
                                {{ signedQty(viewing.quantity_base) }} {{ viewing.base_unit }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-muted-foreground">Value</dt>
                            <dd class="mt-1 font-medium tabular-nums">{{ format(Math.abs(viewing.value)) }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-muted-foreground">Unit cost</dt>
                            <dd class="mt-1 tabular-nums">Rs {{ (Number(viewing.unit_cost) / 100).toFixed(4) }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-muted-foreground">Branch</dt>
                            <dd class="mt-1">{{ viewing.branch || '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-muted-foreground">Recorded by</dt>
                            <dd class="mt-1">{{ viewing.created_by || 'System' }}</dd>
                        </div>
                        <div v-if="viewing.source_type">
                            <dt class="text-xs font-medium text-muted-foreground">Document</dt>
                            <dd class="mt-1">{{ viewing.source_type }} #{{ viewing.source_id }}</dd>
                        </div>
                        <div v-if="viewing.on_hand_base !== undefined">
                            <dt class="text-xs font-medium text-muted-foreground">On hand now</dt>
                            <dd class="mt-1 tabular-nums">{{ qty(viewing.on_hand_base) }} {{ viewing.base_unit }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-muted-foreground">Journal entry</dt>
                            <dd class="mt-1">
                                <code v-if="viewing.journal_reference" class="rounded bg-muted px-2 py-1 text-xs">{{ viewing.journal_reference }}</code>
                                <span v-else class="text-sm text-muted-foreground">Not posted — this type moves stock only</span>
                            </dd>
                        </div>
                        <div class="sm:col-span-3">
                            <dt class="text-xs font-medium text-muted-foreground">Reason</dt>
                            <dd class="mt-1 text-muted-foreground">{{ viewing.reason || '—' }}</dd>
                        </div>
                    </dl>

                    <div class="mt-6 flex justify-end">
                        <button class="btn-ghost" @click="viewing = null">Close</button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
