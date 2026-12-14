<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { PricingApi } from '@/lib/pricing';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import {
    ArrowLeft, Pencil, Loader2, Receipt, ShoppingBag, PiggyBank, Banknote,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * One combo in full: what it is, what it costs, and where it has been sold.
 *
 * A combo is stored as one order line PER chosen component, so "given away"
 * here is the gap between the components' menu prices and what the guest paid
 * for the fixed price — the honest value of the deal to whoever buys it.
 */
const { format } = useMoney();
const route = useRoute();
const router = useRouter();

const combo = ref(null);
const loading = ref(true);
const error = autoHideRef('');

onMounted(async () => {
    try {
        combo.value = await PricingApi.combo(route.params.id);
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load that combo.';
    } finally {
        loading.value = false;
    }
});

const usage = computed(() => combo.value?.usage ?? null);

/** What the components would cost bought separately — the saving's anchor. */
const alaCarte = computed(() => {
    if (!combo.value) return 0;
    return (combo.value.slots || []).reduce((sum, s) => {
        const cheapest = (s.options || []).reduce(
            (min, o) => Math.min(min, o.price + o.price_delta),
            Infinity
        );
        return sum + (Number.isFinite(cheapest) ? cheapest * (s.min_choices || 1) : 0);
    }, 0);
});

/** The average saving per deal sold. */
const averageSaved = computed(() => {
    if (!usage.value?.sold) return null;

    return Math.round(usage.value.giveaway / usage.value.sold);
});

const orderColumns = [
    { key: 'order_number', label: 'Order', sortable: true },
    { key: 'order_type', label: 'Type', muted: true, sortable: true },
    { key: 'completed_at', label: 'Completed', muted: true, sortable: true },
    { key: 'quantity', label: 'Components', align: 'right', numeric: true, sortable: true },
    { key: 'revenue', label: 'Charged', align: 'right', numeric: true, sortable: true },
    { key: 'giveaway', label: 'Given away', align: 'right', numeric: true, sortable: true },
    { key: 'status', label: 'Status' },
];

const stamp = (iso) => (iso || '').slice(0, 16).replace('T', ' ') || '—';

const STATUS_BADGE = { completed: 'badge-success', voided: 'badge-danger', open: 'badge-warning' };

function editCombo() {
    router.push({ name: 'pricing.combos', query: { edit: combo.value.id } });
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
            <div class="flex min-w-0 items-center gap-3">
                <router-link class="btn-outline !w-9 !px-0" :to="{ name: 'pricing.combos' }">
                    <ArrowLeft class="size-4" />
                </router-link>
                <div class="min-w-0">
                    <h1 class="flex flex-wrap items-center gap-2 text-2xl font-semibold tracking-tight">
                        {{ combo?.name || 'Combo' }}
                        <span v-if="combo" class="badge" :class="combo.is_active ? 'badge-success' : 'badge-outline'">
                            {{ combo.is_active ? 'Live' : 'Off' }}
                        </span>
                    </h1>
                    <p v-if="combo" class="text-sm text-muted-foreground">
                        <code v-if="combo.code" class="rounded bg-muted px-1.5 py-0.5 font-mono text-xs">{{ combo.code }}</code>
                        <span v-if="combo.code"> · </span>
                        {{ combo.description || (combo.category ? `${combo.category} deal` : 'A combo deal') }}
                    </p>
                </div>
            </div>

            <button v-if="combo" class="btn-primary" @click="editCombo"><Pencil class="size-4" /> Edit</button>
        </div>

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <div v-if="loading" class="flex items-center gap-2 py-10 text-sm text-muted-foreground">
            <Loader2 class="size-4 animate-spin" /> Loading this combo…
        </div>

        <template v-else-if="combo">
            <KpiGrid :cols="4">
                <KpiCard
                    label="Orders"
                    :value="usage.orders"
                    tone="brand"
                    :icon="Receipt"
                    :sub="`${usage.quantity} component(s) across them`"
                />
                <KpiCard
                    label="Deals sold"
                    :value="usage.sold"
                    tone="info"
                    :icon="ShoppingBag"
                    :sub="usage.last_used_at ? `last ${stamp(usage.last_used_at)}` : 'never sold'"
                />
                <KpiCard
                    label="Charged"
                    :value="usage.revenue"
                    money
                    tone="success"
                    :icon="Banknote"
                    sub="from sales of this combo"
                />
                <KpiCard
                    label="Given away"
                    :value="usage.giveaway"
                    money
                    :tone="usage.giveaway ? 'warning' : 'muted'"
                    emphasise
                    :icon="PiggyBank"
                    :sub="averageSaved === null ? 'nothing sold yet' : `${format(averageSaved)} saved per deal`"
                />
            </KpiGrid>

            <div class="grid gap-6 lg:grid-cols-3">
                <div class="lg:col-span-2">
                    <div class="mb-3">
                        <h2 class="font-semibold text-foreground">Orders with this combo</h2>
                        <p class="text-sm text-muted-foreground">The last 20 bills that carried it</p>
                    </div>

                    <DataTable
                        :columns="orderColumns"
                        :rows="combo.recent_orders"
                        row-key="order_id"
                        item-label="orders"
                        empty="No sale has included this combo yet."
                    >
                        <template #cell-order_number="{ row: o }">
                            <span class="font-medium text-foreground">#{{ o.order_number }}</span>
                            <span v-for="c in o.components" :key="c" class="block text-xs text-muted-foreground">
                                {{ c }}
                            </span>
                        </template>

                        <template #cell-order_type="{ row: o }">{{ o.order_type || '—' }}</template>

                        <template #cell-completed_at="{ row: o }">{{ stamp(o.completed_at) }}</template>

                        <template #cell-revenue="{ row: o }">{{ format(o.revenue) }}</template>

                        <template #cell-giveaway="{ row: o }">
                            <span :class="o.giveaway ? 'font-medium text-amber-600' : 'text-muted-foreground'">
                                {{ o.giveaway ? format(o.giveaway) : '—' }}
                            </span>
                        </template>

                        <template #cell-status="{ row: o }">
                            <span :class="STATUS_BADGE[o.status] || 'badge-outline'">{{ o.status }}</span>
                        </template>
                    </DataTable>
                </div>

                <div class="space-y-6">
                    <div class="card p-5">
                        <h2 class="text-sm font-semibold uppercase tracking-wide text-muted-foreground">What it costs</h2>
                        <dl class="mt-4 space-y-3 text-sm">
                            <div class="flex items-center justify-between gap-2">
                                <dt class="text-muted-foreground">Combo price</dt>
                                <dd class="font-semibold">{{ format(combo.price) }}</dd>
                            </div>
                            <div class="flex items-center justify-between gap-2">
                                <dt class="text-muted-foreground">À la carte</dt>
                                <dd>{{ format(alaCarte) }}</dd>
                            </div>
                            <div class="flex items-center justify-between gap-2">
                                <dt class="text-muted-foreground">Guest saves</dt>
                                <dd class="font-medium text-amber-600">{{ format(Math.max(0, alaCarte - combo.price)) }}</dd>
                            </div>
                            <div class="flex items-center justify-between gap-2">
                                <dt class="text-muted-foreground">Category</dt>
                                <dd>{{ combo.category || '—' }}</dd>
                            </div>
                            <div class="flex items-center justify-between gap-2">
                                <dt class="text-muted-foreground">Status</dt>
                                <dd>{{ combo.is_active ? 'Live' : 'Off' }}</dd>
                            </div>
                        </dl>
                    </div>

                    <div class="card p-5">
                        <h2 class="text-sm font-semibold uppercase tracking-wide text-muted-foreground">Slots</h2>
                        <p v-if="!combo.slots.length" class="mt-3 text-sm text-muted-foreground">
                            No slots — this combo cannot be sold yet.
                        </p>
                        <ul class="mt-3 space-y-3 text-sm">
                            <li v-for="s in combo.slots" :key="s.id" class="rounded-md border px-3 py-2">
                                <div class="flex items-baseline justify-between gap-2">
                                    <span class="font-medium text-foreground">
                                        {{ s.name }}<span v-if="(s.quantity ?? 1) > 1"> ×{{ s.quantity }}</span>
                                    </span>
                                    <span class="text-xs text-muted-foreground">
                                        choose
                                        {{ s.min_choices === s.max_choices ? s.min_choices : `${s.min_choices}–${s.max_choices}` }}
                                    </span>
                                </div>
                                <ul class="mt-2 space-y-1">
                                    <li v-for="o in s.options" :key="o.id" class="flex items-center justify-between gap-2">
                                        <span>{{ o.name }}</span>
                                        <span class="text-xs">
                                            <template v-if="o.price_delta">
                                                <span class="font-medium text-brand">+{{ format(o.price_delta) }}</span>
                                                <span class="text-muted-foreground"> · {{ format(o.price) }}</span>
                                            </template>
                                            <span v-else class="text-muted-foreground">{{ format(o.price) }}</span>
                                        </span>
                                    </li>
                                </ul>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </template>
    </div>
</template>