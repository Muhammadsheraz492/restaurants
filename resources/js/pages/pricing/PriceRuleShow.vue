<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
    PricingApi, DISCOUNT_TYPES, RULE_SCOPES, CONDITION_TYPES, ORDER_TYPES, describeCondition,
} from '@/lib/pricing';
import { CatalogueApi } from '@/lib/catalogue';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import {
    ArrowLeft, Pencil, Loader2, Receipt, PiggyBank, Percent, CalendarClock,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * One price rule in full: what it does, when it does it, and what it has cost.
 *
 * "Given away" is the number the deal is judged by — the gap between the menu
 * price snapshotted on each line and what the guest actually paid — because a
 * rule lowers the price rather than writing a discount anywhere.
 */
const { format } = useMoney();
const route = useRoute();
const router = useRouter();

const rule = ref(null);
const loading = ref(true);
const error = autoHideRef('');
const categories = ref([]);
const menuItems = ref([]);

onMounted(async () => {
    try {
        [rule.value, categories.value, menuItems.value] = await Promise.all([
            PricingApi.rule(route.params.id),
            CatalogueApi.categories(),
            CatalogueApi.menuItems(),
        ]);
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load that rule.';
    } finally {
        loading.value = false;
    }
});

const usage = computed(() => rule.value?.usage ?? null);

const valueLabel = computed(() => {
    if (!rule.value) return '';

    return rule.value.discount_type === 'percent'
        ? `${rule.value.discount_value}%`
        : format(rule.value.discount_value);
});

const targetLabel = computed(() => {
    if (!rule.value?.target_type) return 'Everything on the menu';
    const list = rule.value.target_type === 'category' ? categories.value : menuItems.value;
    const found = list.find((o) => o.id === rule.value.target_id);

    return found ? found.name : (rule.value.target_type === 'category' ? 'A category' : 'A menu item');
});

/** What a rule gives away per rupee sold — the honest cost of the deal. */
const giveawayShare = computed(() => {
    if (!usage.value?.revenue) return null;

    return Math.round((usage.value.giveaway / (usage.value.revenue + usage.value.giveaway)) * 10000) / 100;
});

const orderColumns = [
    { key: 'order_number', label: 'Order', sortable: true },
    { key: 'order_type', label: 'Type', muted: true, sortable: true },
    { key: 'completed_at', label: 'Completed', muted: true, sortable: true },
    { key: 'quantity', label: 'Qty', align: 'right', numeric: true, sortable: true },
    { key: 'revenue', label: 'Charged', align: 'right', numeric: true, sortable: true },
    { key: 'giveaway', label: 'Given away', align: 'right', numeric: true, sortable: true },
    { key: 'status', label: 'Status' },
];

const stamp = (iso) => (iso || '').slice(0, 16).replace('T', ' ') || '—';

const STATUS_BADGE = { completed: 'badge-success', voided: 'badge-danger', open: 'badge-warning' };

function editRule() {
    router.push({ name: 'pricing.rules', query: { edit: rule.value.id } });
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
            <div class="flex min-w-0 items-center gap-3">
                <router-link class="btn-outline !w-9 !px-0" :to="{ name: 'pricing.rules' }">
                    <ArrowLeft class="size-4" />
                </router-link>
                <div class="min-w-0">
                    <h1 class="flex flex-wrap items-center gap-2 text-2xl font-semibold tracking-tight">
                        {{ rule?.name || 'Price rule' }}
                        <span v-if="rule" class="badge" :class="rule.is_active ? 'badge-success' : 'badge-outline'">
                            {{ rule.is_active ? 'Live' : 'Off' }}
                        </span>
                    </h1>
                    <p v-if="rule" class="text-sm text-muted-foreground">
                        <code v-if="rule.code" class="rounded bg-muted px-1.5 py-0.5 font-mono text-xs">{{ rule.code }}</code>
                        <span v-if="rule.code"> · </span>{{ rule.description || RULE_SCOPES[rule.scope] }}
                    </p>
                </div>
            </div>

            <button v-if="rule" class="btn-primary" @click="editRule"><Pencil class="size-4" /> Edit</button>
        </div>

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <div v-if="loading" class="flex items-center gap-2 py-10 text-sm text-muted-foreground">
            <Loader2 class="size-4 animate-spin" /> Loading this rule…
        </div>

        <template v-else-if="rule">
            <KpiGrid :cols="4">
                <KpiCard
                    label="Orders"
                    :value="usage.orders"
                    tone="brand"
                    :icon="Receipt"
                    :sub="`${usage.lines} line(s), ${usage.quantity} sold`"
                />
                <KpiCard
                    label="Given away"
                    :value="usage.giveaway"
                    money
                    :tone="usage.giveaway ? 'warning' : 'muted'"
                    emphasise
                    :icon="PiggyBank"
                    sub="menu price less what was charged"
                />
                <KpiCard
                    label="Charged"
                    :value="usage.revenue"
                    money
                    tone="success"
                    :icon="Percent"
                    :sub="giveawayShare === null ? 'nothing sold on it yet' : `${giveawayShare}% of full price given up`"
                />
                <KpiCard
                    label="Last used"
                    :value="usage.last_used_at ? stamp(usage.last_used_at) : 'Never'"
                    tone="info"
                    :icon="CalendarClock"
                    sub="on a completed sale"
                />
            </KpiGrid>

            <div class="grid gap-6 lg:grid-cols-3">
                <div class="lg:col-span-2">
                    <div class="mb-3">
                        <h2 class="font-semibold text-foreground">Orders that got this rule</h2>
                        <p class="text-sm text-muted-foreground">The last 20 bills it priced</p>
                    </div>

                    <DataTable
                        :columns="orderColumns"
                        :rows="rule.recent_orders"
                        row-key="order_id"
                        item-label="orders"
                        empty="No sale has been priced by this rule yet."
                    >
                        <template #cell-order_number="{ row: o }">
                            <span class="font-medium text-foreground">#{{ o.order_number }}</span>
                            <span class="block text-xs text-muted-foreground">{{ o.lines }} line(s)</span>
                        </template>

                        <template #cell-order_type="{ row: o }">{{ ORDER_TYPES[o.order_type] || o.order_type || '—' }}</template>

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
                        <h2 class="text-sm font-semibold uppercase tracking-wide text-muted-foreground">What it does</h2>
                        <dl class="mt-4 space-y-3 text-sm">
                            <div class="flex items-center justify-between gap-2">
                                <dt class="text-muted-foreground">Discount</dt>
                                <dd class="font-semibold">{{ valueLabel }}</dd>
                            </div>
                            <div class="flex items-center justify-between gap-2">
                                <dt class="text-muted-foreground">Kind</dt>
                                <dd>{{ DISCOUNT_TYPES[rule.discount_type] }}</dd>
                            </div>
                            <div class="flex items-center justify-between gap-2">
                                <dt class="text-muted-foreground">Applies to</dt>
                                <dd>{{ RULE_SCOPES[rule.scope] }}</dd>
                            </div>
                            <div v-if="rule.scope === 'item'" class="flex items-center justify-between gap-2">
                                <dt class="text-muted-foreground">Limited to</dt>
                                <dd class="text-right">{{ targetLabel }}</dd>
                            </div>
                            <div class="flex items-center justify-between gap-2">
                                <dt class="text-muted-foreground">Priority</dt>
                                <dd>{{ rule.priority }} <span class="text-xs text-muted-foreground">(lower wins first)</span></dd>
                            </div>
                            <div class="flex items-center justify-between gap-2">
                                <dt class="text-muted-foreground">Stacking</dt>
                                <dd>{{ rule.stackable ? 'Can stack' : 'Final word' }}</dd>
                            </div>
                        </dl>
                    </div>

                    <div class="card p-5">
                        <h2 class="text-sm font-semibold uppercase tracking-wide text-muted-foreground">When it applies</h2>
                        <p v-if="!rule.conditions.length" class="mt-3 text-sm text-muted-foreground">
                            No conditions — it is always on while it is live.
                        </p>
                        <ul v-else class="mt-3 space-y-2 text-sm">
                            <li v-for="c in rule.conditions" :key="c.id" class="rounded-md border px-3 py-2">
                                <div class="text-xs font-medium text-muted-foreground">{{ CONDITION_TYPES[c.type] }}</div>
                                <div class="mt-0.5">{{ describeCondition(c) }}</div>
                            </li>
                        </ul>
                        <p v-if="rule.conditions.length > 1" class="mt-2 text-xs text-muted-foreground">
                            All of them must hold at once.
                        </p>
                    </div>
                </div>
            </div>
        </template>
    </div>
</template>
