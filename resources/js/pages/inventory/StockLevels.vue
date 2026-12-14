<script setup>
import { useAuthStore } from '@/stores/auth';
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { InventoryApi } from '@/lib/inventory';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import NumberInput from '@/components/NumberInput.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import {
    Eye, ScrollText, Boxes, TrendingUp, AlertTriangle, PackageX,
    Loader2, Bell, ArrowLeftRight, CalendarClock,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const auth = useAuthStore();

/**
 * Stock levels — what is on the shelf, what it is worth, and what is running
 * out or about to go off (mirrors the inventory-pos Stock Levels screen).
 *
 * The row opens the item's own page, which is where its batches and its ledger
 * live; correcting a quantity is a stock MOVEMENT, recorded on the movements
 * screen, so this list only reads.
 */
const { format } = useMoney();
const router = useRouter();

const qty = (n) => Number(n).toLocaleString(undefined, { maximumFractionDigits: 4 });

const rows = ref([]);
const kpis = ref(null);
const statuses = ref({ in_stock: 'In stock', low_stock: 'Low stock', out_of_stock: 'Out of stock' });
const loading = ref(true);
const error = autoHideRef('');

const filters = ref({ q: '', status: '' });

const fields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Item, SKU or category…' },
    {
        key: 'status',
        type: 'select',
        label: 'Status',
        any: 'All stock',
        options: Object.entries(statuses.value).map(([value, label]) => ({ value, label })),
    },
]);

const STATUS_BADGE = {
    in_stock: 'badge-success',
    low_stock: 'badge-warning',
    out_of_stock: 'badge-danger',
};

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await InventoryApi.stockOnHand({
            q: filters.value.q || undefined,
            status: filters.value.status || undefined,
        });
        rows.value = res.data;
        kpis.value = res.meta?.kpis ?? null;
        statuses.value = res.meta?.statuses ?? statuses.value;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load stock levels.';
    } finally {
        loading.value = false;
    }
}

const columns = [
    { key: 'name', label: 'Item', sortable: true },
    { key: 'category', label: 'Category', muted: true },
    { key: 'branch', label: 'Branch', muted: true, sortable: true },
    { key: 'on_hand_base', label: 'On hand', align: 'right', numeric: true, sortable: true },
    { key: 'next_expiry', label: 'Expiry' },
    { key: 'cost_per_base_unit', label: 'Avg Cost', align: 'right', numeric: true },
    { key: 'value', label: 'Total Cost', align: 'right', numeric: true, sortable: true },
    { key: 'stock_status', label: 'Status', align: 'right', sortable: true },
];
const seesCost = computed(() => auth.can('catalogue.costs.view'));
const shownColumns = computed(() => columns.filter((c) => seesCost.value || !['price', 'food_cost', 'food_cost_percent', 'margin', 'cost_per_base_unit', 'value', 'unit_cost', 'selling_price'].includes(c.key)));

function openItem(row) {
    router.push({ name: 'inventory.stock.show', params: { id: row.id } });
}

function openMovements(row) {
    router.push({ name: 'inventory.movements', query: { item: row.id } });
}

/** How urgently the soonest batch needs using up. */
function expiryTone(row) {
    if (row.days_to_expiry === null || row.days_to_expiry === undefined) return 'text-muted-foreground';
    if (row.days_to_expiry < 0) return 'font-medium text-destructive';
    if (row.days_to_expiry <= 7) return 'font-medium text-amber-600';

    return 'text-foreground';
}

/* ---- Reorder level ------------------------------------------------------ */

const busy = ref(false);
const reorder = ref({ open: false, item: null, amount: 0, error: '' });

function openReorder(item) {
    reorder.value = { open: true, item, amount: Number(item.reorder_level_base) || 0, error: '' };
}

async function saveReorder() {
    busy.value = true;
    reorder.value.error = '';
    try {
        await InventoryApi.setReorderLevel(reorder.value.item.id, {
            reorder_level_base: parseFloat(reorder.value.amount) || 0,
        });
        reorder.value.open = false;
        await load();
    } catch (e) {
        reorder.value.error = e.response?.data?.message || 'Could not save the reorder level.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Stock levels</h1>
                <p class="text-sm text-muted-foreground">
                    Live quantities, valuation, and what is running out or about to go off
                </p>
            </div>
            <router-link class="btn-outline" :to="{ name: 'inventory.movements' }">
                <ArrowLeftRight class="size-4" /> View movements
            </router-link>
        </div>

        <KpiGrid v-if="kpis" :cols="5">
            <KpiCard label="Items" :value="kpis.items" tone="brand" :icon="Boxes" sub="tracked in inventory" />
            <KpiCard v-if="seesCost" label="Stock value" :value="kpis.total_value" money tone="success" :icon="TrendingUp" sub="on hand right now" />
            <KpiCard label="Low stock" :value="kpis.low_stock" tone="warning" :icon="AlertTriangle" sub="at or below reorder level" />
            <KpiCard label="Out of stock" :value="kpis.out_of_stock" tone="danger" :icon="PackageX" sub="nothing on the shelf" />
            <KpiCard
                label="Expiring"
                :value="kpis.expiring_soon"
                :tone="kpis.expired > 0 ? 'danger' : 'warning'"
                :icon="CalendarClock"
                :sub="kpis.expired > 0 ? `${kpis.expired} already past date` : 'within seven days'"
            />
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
            :on-row-click="openItem"
        >
            <template #cell-name="{ row: r }">
                <div class="font-medium text-foreground">
                    {{ r.name }}
                    <span v-if="!r.is_active" class="badge badge-outline ml-1">Inactive</span>
                </div>
                <div class="text-xs text-muted-foreground">
                    <template v-if="r.sku">{{ r.sku }} · </template>
                    {{ r.batches }} batch{{ r.batches === 1 ? '' : 'es' }}
                </div>
            </template>

            <template #cell-on_hand_base="{ row: r }">
                <span class="tabular-nums" :class="Number(r.on_hand_base) <= 0 ? 'font-medium text-destructive' : ''">
                    {{ qty(r.on_hand_base) }}
                </span>
                <span class="text-muted-foreground"> {{ r.base_unit }}</span>
            </template>

            <template #cell-branch="{ row: r }">
                <span class="text-muted-foreground">{{ r.branch || '—' }}</span>
            </template>

            <template #cell-next_expiry="{ row: r }">
                <span v-if="r.next_expiry" :class="expiryTone(r)">
                    {{ r.next_expiry }}
                    <span class="text-xs">
                        ({{ r.days_to_expiry < 0 ? 'expired' : r.days_to_expiry + 'd' }})
                    </span>
                </span>
                <span v-else class="text-muted-foreground">—</span>
            </template>

            <template #cell-cost_per_base_unit="{ row: r }">
                <span class="tabular-nums text-muted-foreground">Rs {{ (Number(r.cost_per_base_unit) / 100).toFixed(4) }}</span>
            </template>

            <template #cell-value="{ row: r }">
                <span class="font-medium tabular-nums">{{ format(r.value) }}</span>
            </template>

            <template #cell-stock_status="{ row: r }">
                <span class="badge" :class="STATUS_BADGE[r.stock_status] || 'badge-outline'">
                    {{ statuses[r.stock_status] || r.stock_status }}
                </span>
            </template>

            <template #actions="{ row: r }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openItem(r)">
                            <Eye class="size-4" /> View stock
                        </button>
                        <button class="menu-item" @click="close(); openMovements(r)">
                            <ScrollText class="size-4" /> View movements
                        </button>
                        <!-- <button class="menu-item" @click="close(); openReorder(r)">
                            <Bell class="size-4" /> Reorder level
                        </button> -->
                    </template>
                </RowActions>
            </template>

            <template #footer="{ rows: shown }">
                <tr>
                    <td :colspan="seesCost ? 6 : 5" class="text-right text-muted-foreground">
                        {{ shown.length }} item{{ shown.length === 1 ? '' : 's' }} shown
                    </td>
                    <td v-if="seesCost" class="text-right font-semibold tabular-nums">
                        {{ format(shown.reduce((s, r) => s + r.value, 0)) }}
                    </td>
                    <td></td>
                </tr>
            </template>
        </DataTable>

        <!-- Reorder level -->
        <teleport to="body">
            <div v-if="reorder.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="reorder.open = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Reorder level — {{ reorder.item?.name }}</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        The screen flags this item as low once on-hand reaches this quantity. Zero turns the warning off.
                    </p>
                    <div class="mt-4 space-y-3">
                        <div>
                            <label class="label">Reorder at ({{ reorder.item?.base_unit }})</label>
                            <NumberInput v-model="reorder.amount" step="0.0001" min="0" />
                        </div>
                        <p v-if="reorder.error" class="text-sm text-destructive">{{ reorder.error }}</p>
                    </div>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="reorder.open = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy" @click="saveReorder">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> Save
                        </button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
