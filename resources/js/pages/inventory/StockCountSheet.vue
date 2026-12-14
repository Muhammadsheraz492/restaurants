<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { InventoryApi } from '@/lib/inventory';
import { useMoney } from '@/composables/useMoney';
import FormSection from '@/components/FormSection.vue';
import NumberInput from '@/components/NumberInput.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import DataTable from '@/components/DataTable.vue';
import {
    ArrowLeft, Save, CheckCircle2, Loader2, ListChecks, ClipboardList,
    TrendingDown, TrendingUp,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * One count sheet: the theoretical quantities frozen when the count opened,
 * what was actually counted, and the difference.
 *
 * Posting writes a correction movement per non-zero variance AND one journal
 * entry covering the lot — missing stock is a loss, found stock a windfall.
 */
const { format } = useMoney();
const route = useRoute();
const router = useRouter();

const rsSigned = (paisa) => (Number(paisa) < 0 ? '−' : '+') + format(Math.abs(Number(paisa)));
const qty = (n) => Number(n).toLocaleString(undefined, { maximumFractionDigits: 4 });

const count = ref(null);
const lines = ref([]);
const loading = ref(true);
const busy = ref(false);
const error = autoHideRef('');
const notice = autoHideRef('');

const filters = ref({ q: '', variance_only: false });

const fields = [
    { key: 'q', type: 'search', placeholder: 'Item or SKU…' },
    { key: 'variance_only', type: 'toggle', label: 'Variances only' },
];

onMounted(load);

async function load() {
    loading.value = true;
    try {
        const data = await InventoryApi.stockCount(route.params.id);
        count.value = data;
        lines.value = data.lines.map((l) => ({ ...l, counted_input: l.counted_base }));
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load that count sheet.';
    } finally {
        loading.value = false;
    }
}

/** What posting measures the count against: on hand now, not the frozen figure. */
const basis = (line) => Number(line.on_hand_base ?? line.theoretical_base);
/** Stock moved (a sale, a wastage) since the sheet was frozen. */
const moved = (line) => Math.abs(basis(line) - Number(line.theoretical_base)) >= 0.0001;
const movedLines = computed(() => lines.value.filter((l) => variance(l) !== null && moved(l)).length);

/** Live variance as the counter types: exactly what posting will book. */
function variance(line) {
    if (line.counted_input === null || line.counted_input === '') return null;
    return Number(line.counted_input) - basis(line);
}
function surplusLineValue(costing, qty, cost) {
    const held = costing.loose_quantity;
    if (held === null || held === undefined) return qty * cost;

    const total = Number(held) + qty;
    if (Number(held) > 0 && total > 0) return Math.round(qty * cost);

    return Math.round(total * cost) - Number(costing.loose_value || 0);
}

function varianceValue(line) {
    const v = variance(line);
    if (v === null) return null;
    if (!line.costing) return Math.round(v * Number(line.unit_cost));
    if (v >= 0) return Math.round(surplusLineValue(line.costing, v, Number(line.unit_cost)));

    let remaining = -v;
    let value = 0;
    for (const layer of line.costing.layers) {
        if (remaining <= 0) break;
        const take = Math.min(remaining, Number(layer.quantity_base));
        value += take * Number(layer.unit_cost);
        remaining -= take;
    }
    value += Math.max(0, remaining) * Number(line.costing.shortfall_cost);

    return Math.round(-value);
}

const visibleLines = computed(() => {
    const q = filters.value.q.trim().toLowerCase();

    return lines.value.filter((l) => {
        if (filters.value.variance_only && !varianceValue(l)) return false;
        if (!q) return true;

        return `${l.item || ''} ${l.sku || ''}`.toLowerCase().includes(q);
    });
});

const countedLines = computed(() => lines.value.filter((l) => variance(l) !== null).length);
const totalVarianceValue = computed(() =>
    lines.value.reduce((sum, l) => sum + (varianceValue(l) ?? 0), 0),
);
// Shortfalls and surpluses are different stories, so they are never netted
// into one figure on screen — that is what hides a theft behind a delivery
// booked twice.
const shortfallValue = computed(() =>
    lines.value.reduce((sum, l) => sum + Math.min(0, varianceValue(l) ?? 0), 0),
);
const surplusValue = computed(() =>
    lines.value.reduce((sum, l) => sum + Math.max(0, varianceValue(l) ?? 0), 0),
);
function payload() {
    return {
        lines: lines.value.map((l) => ({
            id: l.id,
            counted_base: l.counted_input === '' || l.counted_input === null ? null : Number(l.counted_input),
            note: l.note || null,
        })),
    };
}

async function save() {
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        await InventoryApi.saveStockCount(route.params.id, payload());
        notice.value = 'Counted quantities saved.';
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Failed to save the count.';
    } finally {
        busy.value = false;
    }
}

/** Save first, then post — so nothing typed is lost on the way to the ledger. */
const posting = ref(false);

async function post() {
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        await InventoryApi.saveStockCount(route.params.id, payload());
        await InventoryApi.postStockCount(route.params.id);
        posting.value = false;
        router.push({ name: 'inventory.counts' });
    } catch (e) {
        posting.value = false;
        error.value = e.response?.data?.message || 'Failed to post the count.';
    } finally {
        busy.value = false;
    }
}
// The count sheet (shared DataTable).
const lineColumns = [
    { key: 'item', label: 'Item' },
    { key: 'on_hand', label: 'On hand', numeric: true },
    { key: 'counted', label: 'Counted', align: 'right', width: 'w-32' },
    { key: 'variance', label: 'Variance', numeric: true },
    { key: 'value', label: 'Value', numeric: true },
    { key: 'note', label: 'Note', cellClass: 'min-w-40' },
];

</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-center gap-3">
            <router-link class="btn-outline" :to="{ name: 'inventory.counts' }"><ArrowLeft class="size-4" /></router-link>
            <div class="min-w-0 flex-1">
                <h1 class="flex flex-wrap items-center gap-2 text-2xl font-semibold tracking-tight">
                    Stock count {{ count?.number }}
                    <span v-if="count" class="badge" :class="count.is_open ? 'badge-warning' : count.status === 'posted' ? 'badge-success' : 'badge-outline'">
                        {{ count.is_open ? 'Open' : count.status === 'posted' ? 'Posted' : 'Cancelled' }}
                    </span>
                    <code v-if="count?.journal_reference" class="rounded bg-muted px-2 py-1 text-xs font-normal">
                        {{ count.journal_reference }}
                    </code>
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{ count?.branch || 'Shared' }} · theoretical quantities were frozen when this count was opened on {{ count?.business_date }}
                </p>
            </div>
        </div>

        <p v-if="loading" class="text-muted-foreground">Loading…</p>

        <template v-else-if="count">
            <KpiGrid :cols="4">
                <KpiCard label="Lines on sheet" :value="lines.length" tone="brand" :icon="ClipboardList" sub="items to walk" />
                <KpiCard
                    label="Counted"
                    :value="countedLines"
                    tone="info"
                    :icon="ListChecks"
                    :sub="`${lines.length - countedLines} still to count`"
                />
                <KpiCard label="Short" :value="shortfallValue" money tone="danger" :icon="TrendingDown" sub="value the count could not find" />
                <KpiCard label="Over" :value="surplusValue" money tone="success" :icon="TrendingUp" sub="value the count found extra" />
            </KpiGrid>

            <div class="grid gap-6 lg:grid-cols-3">
                <div class="lg:col-span-2">
                    <FormSection title="Count sheet" description="Leave a line blank if it was not counted — that is not the same as counting zero">
                        <FilterBar v-model="filters" :fields="fields" />

                        <DataTable :columns="lineColumns" :rows="visibleLines" :page-size="0" max-height="max-h-[60vh]" item-label="lines" empty="No lines match this filter.">
                            <template #cell-item="{ row: line }">
                                <span class="font-medium text-foreground">{{ line.item }}</span>
                                <span class="text-muted-foreground">{{ line.sku ? ' · ' + line.sku : '' }}</span>
                            </template>
                            <template #cell-on_hand="{ row: line }">
                                <span class="text-muted-foreground">{{ qty(basis(line)) }} {{ line.base_unit }}</span>
                                <div
                                    v-if="count.is_open && moved(line)"
                                    class="text-xs text-amber-600"
                                    :title="`Stock moved since the count started: it was ${qty(line.theoretical_base)} ${line.base_unit}.`"
                                >moved · was {{ qty(line.theoretical_base) }}</div>
                            </template>
                            <template #cell-counted="{ row: line }">
                                <NumberInput v-model="line.counted_input" step="0.0001" :disabled="!count.is_open" placeholder="—" align="left" />
                            </template>
                            <template #cell-variance="{ row: line }">
                                <span :class="variance(line) === null ? 'text-muted-foreground' : variance(line) < 0 ? 'font-medium text-destructive' : 'text-foreground'">
                                    <template v-if="variance(line) === null">—</template>
                                    <template v-else>{{ variance(line) > 0 ? '+' : '' }}{{ qty(variance(line)) }}</template>
                                </span>
                            </template>
                            <template #cell-value="{ row: line }">
                                <span :class="(varianceValue(line) ?? 0) < 0 ? 'text-destructive' : 'text-muted-foreground'">
                                    <template v-if="varianceValue(line) === null">—</template>
                                    <template v-else>{{ rsSigned(varianceValue(line)) }}</template>
                                </span>
                            </template>
                            <template #cell-note="{ row: line }">
                                <input v-model="line.note" class="input" :disabled="!count.is_open" placeholder="Optional" />
                            </template>
                        </DataTable>
                    </FormSection>
                </div>

                <div class="space-y-6">
                    <FormSection title="Summary">
                        <div class="flex items-center justify-between text-sm">
                            <span class="text-muted-foreground">Lines on sheet</span>
                            <span class="tabular-nums">{{ lines.length }}</span>
                        </div>
                        <div class="flex items-center justify-between text-sm">
                            <span class="text-muted-foreground">Counted</span>
                            <span class="tabular-nums">{{ countedLines }}</span>
                        </div>
                        <div class="flex items-center justify-between text-sm">
                            <span class="text-muted-foreground">Short</span>
                            <span class="tabular-nums text-destructive">{{ rsSigned(shortfallValue) }}</span>
                        </div>
                        <div class="flex items-center justify-between text-sm">
                            <span class="text-muted-foreground">Over</span>
                            <span class="tabular-nums text-emerald-600">{{ rsSigned(surplusValue) }}</span>
                        </div>
                        <div class="flex items-center justify-between border-t pt-3 text-base font-semibold">
                            <span>Net variance</span>
                            <span class="tabular-nums" :class="totalVarianceValue < 0 ? 'text-destructive' : ''">{{ rsSigned(totalVarianceValue) }}</span>
                        </div>

                        <p v-if="count.is_open" class="text-sm text-muted-foreground">
                            Posting writes a correction for every non-zero variance, locks this count, and books the
                            difference — short to Inventory Adjustment Loss, over to Inventory Adjustment Gain.
                        </p>
                        <p v-else class="text-sm text-muted-foreground">
                            This count is closed and read-only. A later correction is a fresh count or a stock movement.
                        </p>

                        <p v-if="notice" class="text-sm text-primary">{{ notice }}</p>
                        <p v-if="error" class="text-sm text-destructive">{{ error }}</p>

                        <div v-if="count.is_open" class="space-y-2 border-t pt-4">
                            <button class="btn-outline w-full justify-center" :disabled="busy" @click="save">
                                <Save class="size-4" /> Save progress
                            </button>
                            <button class="btn-primary w-full justify-center" :disabled="busy || !countedLines" @click="posting = true">
                                <CheckCircle2 class="size-4" /> Post count
                            </button>
                        </div>
                    </FormSection>
                </div>
            </div>
        </template>

        <!-- Post confirmation: this moves stock and writes to the books. -->
        <teleport to="body">
            <div v-if="posting" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="posting = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Post count {{ count?.number }}?</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{ countedLines }} counted line{{ countedLines === 1 ? '' : 's' }}, net variance
                        <span class="font-medium" :class="totalVarianceValue < 0 ? 'text-destructive' : ''">{{ rsSigned(totalVarianceValue) }}</span>.
                        On-hand is corrected and one journal entry records the loss and the gain. A posted count cannot
                        be edited.
                    </p>
                    <p v-if="movedLines" class="mt-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-700">
                        {{ movedLines }} item{{ movedLines === 1 ? '' : 's' }} moved since the count started. The variance
                        above is against stock on hand now, which is what gets posted.
                    </p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="posting = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy" @click="post">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> Post count
                        </button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
