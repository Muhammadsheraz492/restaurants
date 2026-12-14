<script setup>
import { useAuthStore } from '@/stores/auth';
import { ref, computed, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { InventoryApi, STOCK_MOVEMENT_TYPES, STOCK_MOVEMENT_PILLS } from '@/lib/inventory';
import { CatalogueApi } from '@/lib/catalogue';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import {
    ArrowLeft, Boxes, TrendingUp, Layers, CalendarClock, ArrowLeftRight, Bell, Loader2,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const auth = useAuthStore();

/**
 * One item's whole stock position.
 *
 * The BATCHES are the stock: each carries what that delivery cost, when it
 * goes off and what it sells for, and they are used up earliest-expiry-first.
 * The item's on-hand figure is a cached total of them, so both are shown — if
 * they ever disagree, something wrote to one without the other and the screen
 * says so rather than quietly picking a number.
 */
const { format } = useMoney();
const route = useRoute();

const qty = (n) => Number(n).toLocaleString(undefined, { maximumFractionDigits: 4 });
const signedQty = (n) => (Number(n) > 0 ? '+' : '') + qty(n);

const item = ref(null);
const loading = ref(true);
const error = autoHideRef('');
const tab = ref('batches');

/**
 * The same page serves the catalogue and the stock section — the content is
 * identical, and duplicating it would let the two drift apart. Only the
 * endpoint and the way back differ, so that each side keeps its own
 * permission.
 */
const fromCatalogue = computed(() => route.name === 'catalogue.inventory.show');
const backTo = computed(() => ({ name: fromCatalogue.value ? 'catalogue.inventory' : 'inventory.stock' }));

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        item.value = fromCatalogue.value
            ? await CatalogueApi.inventoryItem(route.params.id)
            : await InventoryApi.stockItem(route.params.id);
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load that item.';
    } finally {
        loading.value = false;
    }
}

const kpis = computed(() => item.value?.kpis ?? null);

const STATUS_BADGE = {
    in_stock: 'badge-success',
    low_stock: 'badge-warning',
    out_of_stock: 'badge-danger',
};
const STATUS_LABEL = { in_stock: 'In stock', low_stock: 'Low stock', out_of_stock: 'Out of stock' };

/** How urgently a batch needs using up. */
function expiryTone(batch) {
    if (batch.days_to_expiry === null) return 'text-muted-foreground';
    if (batch.is_expired) return 'font-medium text-destructive';
    if (batch.days_to_expiry <= 7) return 'font-medium text-amber-600';

    return 'text-foreground';
}

function expiryLabel(batch) {
    if (!batch.expiry_date) return 'No date';
    if (batch.is_expired) return `${batch.expiry_date} · expired`;
    if (batch.days_to_expiry === 0) return `${batch.expiry_date} · today`;

    return `${batch.expiry_date} · ${batch.days_to_expiry}d`;
}

/**
 * Both tables run through DataTable, so a long-lived item — hundreds of
 * deliveries, thousands of movements — pages instead of rendering the lot in
 * one scroll.
 */
const batchColumns = [
    { key: 'batch_number', label: 'Batch', sortable: true },
    { key: 'branch', label: 'Branch', muted: true },
    { key: 'expiry_date', label: 'Expiry', sortable: true },
    { key: 'quantity_base', label: 'Qty', align: 'right', numeric: true, sortable: true },
    { key: 'unit_cost', label: 'Unit cost', align: 'right', numeric: true },
    { key: 'selling_price', label: 'Selling price', align: 'right', numeric: true },
    { key: 'value', label: 'Value', align: 'right', numeric: true, sortable: true },
    { key: 'received_at', label: 'Received', align: 'right', muted: true, sortable: true },
];

const movementColumns = [
    { key: 'business_date', label: 'Date', muted: true, sortable: true },
    { key: 'branch', label: 'Branch', muted: true, sortable: true },
    { key: 'type', label: 'Type', align: 'center', sortable: true },
    { key: 'quantity_base', label: 'Qty', align: 'center', numeric: true, sortable: true },
    { key: 'value', label: 'Total Cost', align: 'center', numeric: true, sortable: true },
    { key: 'reason', label: 'Reason', align: 'right' },
    { key: 'created_by', label: 'User', align: 'right' },
];
const seesCost = computed(() => auth.can('catalogue.costs.view'));
const shownBatchColumns = computed(() => batchColumns.filter((c) => seesCost.value || !['price', 'food_cost', 'food_cost_percent', 'margin', 'cost_per_base_unit', 'value', 'unit_cost', 'selling_price'].includes(c.key)));
const shownMovementColumns = computed(() => movementColumns.filter((c) => seesCost.value || !['price', 'food_cost', 'food_cost_percent', 'margin', 'cost_per_base_unit', 'value', 'unit_cost', 'selling_price'].includes(c.key)));

// The cached total and the batches must agree; a gap is a bug worth surfacing.
const drift = computed(() => {
    if (!kpis.value) return 0;

    return Math.round((kpis.value.batch_quantity - kpis.value.on_hand_base) * 10000) / 10000;
});
</script>

<template>
    <div>
        <!-- Back + title as one group so the action wraps under it on a phone
             instead of squeezing the title into a sliver between them. -->
        <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
            <div class="flex min-w-0 items-center gap-3">
            <router-link class="btn-outline !w-9 shrink-0 !px-0" :to="backTo"><ArrowLeft class="size-4" /></router-link>
            <div class="min-w-0">
                <h1 class="flex flex-wrap items-center gap-2 text-2xl font-semibold tracking-tight">
                    {{ item?.name || 'Item' }}
                    <span v-if="item" class="badge" :class="STATUS_BADGE[item.stock_status] || 'badge-outline'">
                        {{ STATUS_LABEL[item.stock_status] || item.stock_status }}
                    </span>
                    <span v-if="item && !item.is_active" class="badge badge-outline">Inactive</span>
                </h1>
                <p class="text-sm text-muted-foreground">
                    <template v-if="item">
                        {{ item.sku || 'No SKU' }} · {{ item.category || 'Uncategorised' }} · measured in {{ item.base_unit }}
                        · {{ item.branch || 'All branches' }}
                    </template>
                </p>
            </div>
            </div>
            <router-link
                v-if="item"
                class="btn-outline"
                :to="{ name: 'inventory.movements', query: { item: item.id } }"
            >
                <ArrowLeftRight class="size-4" /> Record a movement
            </router-link>
        </div>

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <div v-if="loading" class="flex items-center gap-2 py-10 text-sm text-muted-foreground">
            <Loader2 class="size-4 animate-spin" /> Loading this item…
        </div>

        <template v-else-if="item">
            <KpiGrid :cols="4">
                <KpiCard
                    label="On hand"
                    :value="`${qty(kpis.on_hand_base)} ${item.base_unit}`"
                    tone="brand"
                    :icon="Boxes"
                    :sub="item.reorder_level_base > 0 ? `reorder at ${qty(item.reorder_level_base)} ${item.base_unit}` : 'no reorder level set'"
                />
                <KpiCard v-if="seesCost" label="Stock value" :value="kpis.value" money tone="success" :icon="TrendingUp" sub="at batch cost" />
                <KpiCard label="Batches" :value="kpis.batches" tone="info" :icon="Layers" sub="layers with stock left" />
                <KpiCard
                    label="Next expiry"
                    :value="kpis.next_expiry || '—'"
                    :tone="kpis.days_to_expiry !== null && kpis.days_to_expiry <= 7 ? 'warning' : 'muted'"
                    :icon="CalendarClock"
                    :sub="kpis.days_to_expiry === null ? 'nothing dated' : kpis.days_to_expiry < 0 ? 'already past' : `in ${kpis.days_to_expiry} day(s)`"
                />
            </KpiGrid>

            <p v-if="drift !== 0" class="mb-4 rounded-lg border border-amber-300/40 bg-amber-500/10 px-4 py-2.5 text-sm text-amber-700">
                The batches add up to {{ qty(kpis.batch_quantity) }} {{ item.base_unit }} but on-hand says
                {{ qty(kpis.on_hand_base) }} — a difference of {{ signedQty(drift) }}. Something changed one without
                the other; a stock count will put it right.
            </p>

            <div class="mb-4 flex flex-wrap items-center gap-2">
                <button class="tab" :class="tab === 'batches' ? 'tab-active' : 'border border-input'" @click="tab = 'batches'">
                    Batches <span class="tab-count">{{ item.batches.length }}</span>
                </button>
                <button class="tab" :class="tab === 'movements' ? 'tab-active' : 'border border-input'" @click="tab = 'movements'">
                    Movements <span class="tab-count">{{ item.movements.length }}</span>
                </button>
                <button class="tab" :class="tab === 'details' ? 'tab-active' : 'border border-input'" @click="tab = 'details'">
                    Details
                </button>
            </div>

            <!-- Batches: what is actually on the shelf -->
            <div v-show="tab === 'batches'">
                <div class="mb-3">
                    <h2 class="font-semibold text-foreground">Stock on the shelf</h2>
                    <p class="text-sm text-muted-foreground">
                        Every batch, in the order it will be used — earliest expiry first, then oldest delivery
                    </p>
                </div>

                <DataTable
                    :columns="shownBatchColumns"
                    :rows="item.batches"
                    item-label="batches"
                    empty="No stock batches yet — a delivery creates one."
                >
                    <template #cell-batch_number="{ row: b }">
                        <code v-if="b.batch_number" class="rounded bg-muted px-1.5 py-0.5 text-xs">{{ b.batch_number }}</code>
                        <span v-else class="text-muted-foreground">Loose stock</span>
                        <span v-if="Number(b.quantity_base) <= 0" class="ml-1 text-xs text-muted-foreground">· used up</span>
                    </template>

                    <template #cell-branch="{ row: b }">
                        <span class="text-muted-foreground">{{ b.branch || 'Shared' }}</span>
                    </template>

                    <template #cell-expiry_date="{ row: b }">
                        <span :class="expiryTone(b)">{{ expiryLabel(b) }}</span>
                    </template>

                    <template #cell-quantity_base="{ row: b }">
                        <span :class="Number(b.quantity_base) < 0 ? 'text-destructive' : ''">{{ qty(b.quantity_base) }}</span>
                        <span class="text-muted-foreground"> {{ item.base_unit }}</span>
                    </template>

                    <template #cell-unit_cost="{ row: b }">
                        <span class="text-muted-foreground">Rs {{ (Number(b.unit_cost) / 100).toFixed(4) }}</span>
                    </template>

                    <template #cell-selling_price="{ row: b }">
                        <span class="text-muted-foreground">{{ b.selling_price === null ? '—' : format(b.selling_price) }}</span>
                    </template>

                    <template #cell-value="{ row: b }">
                        <span class="font-medium">{{ format(b.value) }}</span>
                    </template>

                    <!-- Totals are for EVERY batch, not just the page in view. -->
                    <template #footer="{ rows: all }">
                        <tr>
                            <td colspan="3" class="text-right text-muted-foreground">Total</td>
                            <td class="text-right tabular-nums">{{ qty(kpis.batch_quantity) }} {{ item.base_unit }}</td>
                            <td colspan="2"></td>
                            <td class="text-right tabular-nums">{{ format(all.reduce((s, b) => s + b.value, 0)) }}</td>
                            <td></td>
                        </tr>
                    </template>
                </DataTable>
            </div>

            <!-- Movements: how it got there -->
            <div v-show="tab === 'movements'">
                <div class="mb-3">
                    <h2 class="font-semibold text-foreground">Movements</h2>
                    <p class="text-sm text-muted-foreground">Every change to this item's stock, newest first</p>
                </div>

                <DataTable
                    :columns="shownMovementColumns"
                    :rows="item.movements"
                    item-label="movements"
                    empty="No movements yet."
                >
                    <template #cell-branch="{ row: m }">
                        <span class="text-muted-foreground">{{ m.branch || 'Shared' }}</span>
                    </template>

                    <template #cell-type="{ row: m }">
                        <span
                            class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium"
                            :class="STOCK_MOVEMENT_PILLS[m.type] || 'bg-muted text-muted-foreground'"
                        >
                            {{ m.type_label || STOCK_MOVEMENT_TYPES[m.type] || m.type }}
                        </span>
                    </template>

                    <template #cell-quantity_base="{ row: m }">
                        <span :class="m.direction === 'out' ? 'text-destructive' : 'text-emerald-600'">
                            {{ signedQty(m.quantity_base) }}
                        </span>
                        <span class="text-muted-foreground"> {{ item.base_unit }}</span>
                    </template>

                    <template #cell-value="{ row: m }">{{ format(Math.abs(m.value)) }}</template>

                    <template #cell-reason="{ row: m }">
                        <div class="max-w-64 truncate text-muted-foreground" :title="m.reason || ''">{{ m.reason || '—' }}</div>
                    </template>

                    <template #cell-created_by="{ row: m }">
                        <span class="text-muted-foreground">{{ m.created_by || 'System' }}</span>
                    </template>
                </DataTable>
            </div>

            <!-- Details -->
            <div v-show="tab === 'details'" class="card p-5">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-muted-foreground">Item details</h2>
                <dl class="mt-4 grid gap-x-6 gap-y-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div>
                        <dt class="text-xs font-medium text-muted-foreground">Name</dt>
                        <dd class="mt-1 font-medium">{{ item.name }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs font-medium text-muted-foreground">SKU</dt>
                        <dd class="mt-1">{{ item.sku || '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs font-medium text-muted-foreground">Category</dt>
                        <dd class="mt-1">{{ item.category || 'Uncategorised' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs font-medium text-muted-foreground">Branch</dt>
                        <dd class="mt-1">{{ item.branch || 'All branches' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs font-medium text-muted-foreground">Measured in</dt>
                        <dd class="mt-1">{{ item.base_unit }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs font-medium text-muted-foreground">Selling price</dt>
                        <dd class="mt-1 tabular-nums">
                            <template v-if="item.selling_price !== null && item.selling_price !== undefined">
                                {{ format(item.selling_price) }} / {{ item.base_unit }}
                            </template>
                            <span v-else class="text-muted-foreground">Not set on any batch</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs font-medium text-muted-foreground">Expiry</dt>
                        <dd class="mt-1">
                            <span v-if="item.track_expiry" class="inline-flex items-center gap-1 text-amber-700">
                                <CalendarClock class="size-3.5" /> Tracked per batch
                            </span>
                            <span v-else class="text-muted-foreground">Not tracked</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs font-medium text-muted-foreground">Average cost (value ÷ on hand)</dt>
                        <dd class="mt-1 tabular-nums">Rs {{ (Number(item.cost_per_base_unit) / 100).toFixed(4) }} / {{ item.base_unit }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs font-medium text-muted-foreground">Reorder level</dt>
                        <dd class="mt-1 flex items-center gap-1 tabular-nums">
                            <Bell class="size-3.5 text-muted-foreground" />
                            <span v-if="item.reorder_level_base > 0">{{ qty(item.reorder_level_base) }} {{ item.base_unit }}</span>
                            <span v-else class="text-muted-foreground">Not set</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs font-medium text-muted-foreground">Expired stock held</dt>
                        <dd class="mt-1 tabular-nums" :class="kpis.expired_value > 0 ? 'text-destructive' : ''">
                            {{ format(kpis.expired_value) }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs font-medium text-muted-foreground">Status</dt>
                        <dd class="mt-1">
                            <span class="badge" :class="STATUS_BADGE[item.stock_status] || 'badge-outline'">
                                {{ STATUS_LABEL[item.stock_status] || item.stock_status }}
                            </span>
                        </dd>
                    </div>
                </dl>
            </div>
        </template>
    </div>
</template>
