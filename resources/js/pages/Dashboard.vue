<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { requiredPermission } from '@/router';
import { loadDashboard } from '@/lib/dashboardBootstrap';
import { useAuthStore } from '@/stores/auth';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import LineChart from '@/components/charts/LineChart.vue';
import DoughnutChart from '@/components/charts/DoughnutChart.vue';
import TopItemsPanel from '@/components/TopItemsPanel.vue';
import SalesByChannelPanel from '@/components/SalesByChannelPanel.vue';
import OrderStatusPanel from '@/components/OrderStatusPanel.vue';
import {
    Wallet, Receipt, TrendingUp, TrendingDown, CalendarDays, LayoutGrid, AlertTriangle, ArrowRight,
    Inbox, Scale, RefreshCw, Loader2, CheckCircle2, Boxes, ClipboardCheck, ShoppingBag,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Today's real trading figures.
 *
 * The API decides what this user is allowed to see, so anything absent from the
 * payload is simply not rendered — a cashier without `pos.history-all.view`
 * gets their own takings and no restaurant totals, and never learns that the
 * other cards exist.
 *
 * The charts take their colours from the appearance settings (lib/chartTheme),
 * so the line is whatever the restaurant's brand colour is — nothing to pick.
 */

const auth = useAuthStore();
const router = useRouter();
const { format } = useMoney();

const data = ref(null);
const loading = ref(true);
const error = autoHideRef('');

const greeting = computed(() => {
    const hour = new Date().getHours();

    if (hour < 12) return 'Good morning';
    if (hour < 17) return 'Good afternoon';

    return 'Good evening';
});

const firstName = computed(() => auth.user?.name?.trim().split(/\s+/)[0] || 'there');

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await loadDashboard();
        data.value = res.data.data;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the dashboard.';
    } finally {
        loading.value = false;
    }
}

const sales = computed(() => {
    const source = data.value?.sales || {};

    return {
        net: Number(source.net ?? 0),
        orders: Number(source.orders ?? 0),
        average: Number(source.average ?? 0),
        voided: Number(source.voided ?? 0),
        open: Number(source.open ?? 0),
        month_net: Number(source.month_net ?? 0),
        month_orders: Number(source.month_orders ?? 0),
    };
});
const monthOrdersSub = computed(() => {
    const count = sales.value.month_orders;

    return `${count.toLocaleString('en-PK')} ${count === 1 ? 'order' : 'orders'} so far`;
});
const hourly = computed(() => data.value?.hourly ?? null);
const daily = computed(() => data.value?.daily ?? null);
const mix = computed(() => data.value?.mix ?? []);
const month = computed(() => data.value?.month ?? null);
const topItems = computed(() => data.value?.top_items ?? []);
const topItemsTotalSold = computed(() => {
    const value = data.value?.top_items_total_sold;

    return value === null || value === undefined
        ? topItems.value.reduce((total, item) => total + Number(item.sold || 0), 0)
        : Number(value);
});
const ownOnly = computed(() => data.value?.scope === 'own');
// The tables card this role is shown (0-1).
const statusCards = computed(() => (data.value?.tables ? 1 : 0));

// A role with nothing to sell and nothing needing attention (a storekeeper on a
// quiet day) gets an "all clear" and its own shortcuts, not a blank page.
const allClear = computed(() => !!data.value && !data.value.sales && !statusCards.value && !data.value.attention?.length);
const SHORTCUTS = [
    { name: 'inventory.stock', label: 'Stock levels', hint: 'What is on the shelf and what it is worth', icon: Boxes },
    { name: 'inventory.counts', label: 'Stock counts', hint: 'Count the store and post the variances', icon: ClipboardCheck },
    { name: 'purchasing.orders', label: 'Purchase orders', hint: 'Order from suppliers and track deliveries', icon: ShoppingBag },
];
const shortcuts = computed(() => SHORTCUTS.filter((s) => {
    const needs = requiredPermission(router.resolve({ name: s.name }));
    return !needs || auth.canAny(needs);
}));

/* ---- Today's takings: change against yesterday ------------------------- */

const todayTrend = computed(() => {
    const pct = hourly.value?.change_percent;
    if (pct === null || pct === undefined) return null;

    return {
        direction: pct > 0 ? 'up' : pct < 0 ? 'down' : 'flat',
        label: `${Math.abs(pct)}% vs yesterday`,
    };
});

/* ---- Charts ------------------------------------------------------------- */

const dailyLabels = computed(() => (daily.value?.points ?? []).map((p) => p.label));
const dailySeries = computed(() => [
    { label: 'Sales', data: (daily.value?.points ?? []).map((p) => p.net) },
]);
const hasDaily = computed(() => (daily.value?.points ?? []).some((p) => p.net > 0));

const ORDER_TYPES = {
    dine_in: 'Dine-in',
    takeaway: 'Takeaway',
    delivery: 'Delivery',
    self_order: 'Self-order',
    aggregator: 'Aggregator',
};

const mixLabels = computed(() => mix.value.map((m) => ORDER_TYPES[m.type] || m.type));
const mixTotal = computed(() => mix.value.reduce((s, item) => s + Number(item.net || 0), 0));

const hasMonth = computed(() => month.value && (month.value.revenue > 0 || month.value.expenses > 0));
const monthValues = computed(() => (month.value ? [month.value.revenue, month.value.expenses] : []));
const marginPct = computed(() =>
    month.value?.revenue > 0 ? Math.round((month.value.profit / month.value.revenue) * 100) : null,
);

/* ---- Recent sales ------------------------------------------------------- */

// A cashier seeing only their own sales does not need a column repeating their
// own name on every row.
const recentColumns = computed(() => [
    { key: 'order_number', label: 'Order', sortable: true },
    { key: 'branch', label: 'Branch', hidden: ownOnly.value },
    { key: 'order_type', label: 'Type' },
    { key: 'cashier', label: 'Cashier', hidden: ownOnly.value },
    { key: 'status', label: 'Status' },
    { key: 'total', label: 'Total', numeric: true, sortable: true },
]);

function openSale(row) {
    router.push({ name: 'pos.sales.show', params: { id: row.id } });
}

const ORDER_STATUS = {
    completed: 'badge-success',
    voided: 'badge-danger',
    open: 'badge-warning',
};
</script>

<template>
    <div class="min-w-0 w-full max-w-full space-y-6">
        <div class="dashboard-greeting-row flex flex-wrap items-center justify-between gap-4 px-1 pb-1">
            <div class="dashboard-greeting-copy min-w-0">
                <p class="dashboard-greeting-kicker"><span class="dashboard-greeting-dot" aria-hidden="true"></span> Daily overview</p>
                <h1 class="dashboard-greeting-title">
                    {{ greeting }}, {{ firstName }} <span aria-hidden="true">👋</span>
                </h1>
                <p class="dashboard-greeting-subtitle">Here’s a quick look at today’s performance.</p>
            </div>
            <button class="btn-outline !h-9" :disabled="loading" @click="load">
                <Loader2 v-if="loading" class="size-4 animate-spin" /><RefreshCw v-else class="size-4" />
                Refresh
            </button>
        </div>

        <p v-if="error" class="mb-4 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">
            {{ error }}
        </p>

        <!-- The first paint keeps the shape of the page so nothing jumps. -->
        <template v-if="loading && !data">
            <KpiGrid :cols="4">
                <KpiCard v-for="n in 4" :key="n" label="…" loading />
            </KpiGrid>
            <div class="card grid h-72 place-items-center text-sm text-muted-foreground">Loading…</div>
        </template>

        <template v-else-if="data">
            <!-- Anything that needs a decision today, above the numbers. -->
            <div v-if="data.attention?.length" class="mb-6 space-y-2">
                <router-link
                    v-for="item in data.attention"
                    :key="item.key"
                    :to="{ name: item.route }"
                    class="flex items-center justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 transition-colors hover:bg-amber-100"
                >
                    <span class="flex items-center gap-2">
                        <AlertTriangle class="size-4 shrink-0" />
                        <span><strong>{{ item.count }}</strong> {{ item.label }}</span>
                    </span>
                    <ArrowRight class="size-4 shrink-0" />
                </router-link>
            </div>

            <div v-if="allClear" class="card mb-6">
                <div class="flex items-start gap-3">
                    <span class="grid size-10 shrink-0 place-items-center rounded-full bg-emerald-100 text-emerald-700">
                        <CheckCircle2 class="size-5" />
                    </span>
                    <div>
                        <h2 class="text-lg font-semibold tracking-tight text-foreground">All clear</h2>
                        <p class="text-sm text-muted-foreground">Nothing is low, out of stock or waiting on you right now.</p>
                    </div>
                </div>
                <div v-if="shortcuts.length" class="mt-4 grid gap-2 sm:grid-cols-3">
                    <router-link
                        v-for="s in shortcuts"
                        :key="s.name"
                        :to="{ name: s.name }"
                        class="flex items-center gap-3 rounded-lg border px-3 py-3 transition-colors hover:bg-muted/50"
                    >
                        <component :is="s.icon" class="size-4 shrink-0 text-primary" />
                        <span class="min-w-0">
                            <span class="block text-sm font-medium text-foreground">{{ s.label }}</span>
                            <span class="block text-xs text-muted-foreground">{{ s.hint }}</span>
                        </span>
                    </router-link>
                </div>
            </div>

            <!-- Today, the month, and how today breaks down. Only for roles
                 that sell or oversee sales — for anyone else these read zero. -->
            <KpiGrid v-if="data.sales" :cols="4">
                <KpiCard
                    :label="ownOnly ? 'Your sales today' : 'Sales today'"
                    :value="sales.net"
                    money
                    tone="success"
                    :icon="TrendingUp"
                    :trend="todayTrend"
                    :sub="todayTrend ? '' : 'nothing to compare yet'"
                />
                <KpiCard
                    :label="ownOnly ? 'Your sales this month' : 'Sales this month'"
                    :value="sales.month_net"
                    money
                    tone="info"
                    :icon="CalendarDays"
                    :sub="monthOrdersSub"
                />
                <KpiCard
                    label="Orders today"
                    :value="sales.orders"
                    :icon="Receipt"
                    tone="primary"
                    :sub="sales.open ? `${sales.open} still open` : sales.voided ? `${sales.voided} voided` : 'none open'"
                />
                <KpiCard label="Average order" :value="sales.average" money tone="brand" :icon="Wallet" sub="per completed order today" />
            </KpiGrid>

            <!-- Where things stand right now, for a role with no sales view:
                 the status cards take the row instead of sitting in an empty
                 column beside a chart that is not there. -->
            <div v-if="!data.sales && statusCards" class="mb-6 grid min-w-0 gap-4 sm:grid-cols-3">
                <KpiCard v-if="data.tables" label="Tables occupied" :value="`${data.tables.occupied} / ${data.tables.total}`" :icon="LayoutGrid" tone="brand" :sub="`${data.tables.total - data.tables.occupied} free right now`" :to="{ name: 'tables.plan' }" />
            </div>

            <!-- Sales overview: the last two weeks, day by day; beside it,
                 where things stand right now (only if there is something). -->
            <div v-if="data.sales" class="mb-6 grid min-w-0 gap-4 lg:grid-cols-[minmax(0,1.65fr)_minmax(320px,0.85fr)]">
                <div class="dashboard-chart-card card flex min-w-0 flex-col">
                    <div class="mb-4 flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <h2 class="text-lg font-semibold tracking-tight text-foreground">Total revenue</h2>
                            <p class="text-sm text-muted-foreground">Sales overview</p>
                        </div>
                    </div>

                    <LineChart
                        v-if="hasDaily"
                        :labels="dailyLabels"
                        :datasets="dailySeries"
                        :format="format"
                        :tick-format="short"
                        :height="220"
                    />
                    <div v-else class="flex h-[220px] flex-col items-center justify-center gap-2 text-center">
                        <Inbox class="size-9 text-muted-foreground/40" />
                        <p class="text-sm font-medium">No sales in this period</p>
                        <p class="text-xs text-muted-foreground">New sales will chart here automatically.</p>
                    </div>

                    <div class="mt-4 flex items-center justify-between border-t pt-4">
                        <div>
                            <p class="text-sm font-medium text-muted-foreground">Total revenue</p>
                            <p class="text-xl font-bold tabular-nums sm:text-2xl">{{ format(daily?.net ?? 0) }}</p>
                        </div>
                        <div class="text-right">
                            <p class="text-sm font-medium text-muted-foreground">Orders</p>
                            <p class="text-xl font-bold tabular-nums sm:text-2xl">{{ (daily?.orders ?? 0).toLocaleString('en-PK') }}</p>
                        </div>
                    </div>
                </div>

                <div class="dashboard-business-card card min-w-0">
                    <div class="mb-4 flex items-start justify-between gap-2">
                        <div>
                            <h2 class="text-lg font-semibold tracking-tight text-foreground">Business data</h2>
                            <p class="text-sm text-muted-foreground">Today's performance</p>
                        </div>
                        <span class="dashboard-period">Today</span>
                    </div>
                    <div class="grid gap-5">
                        <KpiCard
                            label="Total revenue"
                            :value="sales.net"
                            money
                            :icon="TrendingUp"
                            color="#f97316"
                        />
                        <KpiCard
                            label="Average order"
                            :value="sales.average"
                            money
                            :icon="Wallet"
                            color="#14b8a6"
                        />
                        <KpiCard
                            label="Total orders"
                            :value="sales.orders"
                            :icon="Receipt"
                            color="#3b82f6"
                        />
                        <KpiCard
                            v-if="data.tables"
                            label="Available tables"
                            :value="`${data.tables.total - data.tables.occupied} / ${data.tables.total}`"
                            :icon="LayoutGrid"
                            color="#8b5cf6"
                            :to="{ name: 'tables.plan' }"
                        />
                        <KpiCard
                            v-else
                            label="This month"
                            :value="sales.month_net"
                            money
                            :icon="CalendarDays"
                            color="#7c3aed"
                        />
                    </div>
                </div>
            </div>

            <!-- The reference layout keeps activity and products together in the
                 lower half of the first screen. -->
            <div v-if="data.sales" class="mb-6 grid min-w-0 items-stretch gap-4 lg:grid-cols-2">
                <div v-if="false" class="dashboard-list-card card min-w-0">
                    <div class="mb-4 flex items-start justify-between gap-3">
                        <div>
                            <h2 class="text-lg font-semibold tracking-tight text-foreground">Recent activity</h2>
                            <p class="text-sm text-muted-foreground">Latest orders from today</p>
                        </div>
                        <router-link :to="{ name: 'pos.history' }" class="dashboard-circle-action" aria-label="Open sales history">
                            <ArrowRight class="size-4" />
                        </router-link>
                    </div>

                    <div v-if="data.recent_orders?.length" class="divide-y divide-border/70">
                        <button
                            v-for="(o, i) in data.recent_orders.slice(0, 5)"
                            :key="o.id"
                            type="button"
                            class="dashboard-activity-row flex w-full items-center gap-3 py-2.5 text-left first:pt-0 last:pb-0"
                            @click="openSale(o)"
                        >
                            <span class="dashboard-activity-icon" :class="`dashboard-activity-icon-${i % 4}`">
                                <Receipt class="size-4" />
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-sm font-medium text-foreground">Order #{{ o.order_number }}</span>
                                <span class="mt-1 block truncate text-xs text-muted-foreground">
                                    {{ ORDER_TYPES[o.order_type] || o.order_type }} · {{ (o.created_at || '').slice(11, 16) }}
                                </span>
                            </span>
                            <span class="flex shrink-0 items-center gap-2 whitespace-nowrap text-right">
                                <span class="block text-sm font-semibold tabular-nums text-foreground">{{ format(o.total) }}</span>
                                <span class="badge" :class="ORDER_STATUS[o.status] || 'badge-outline'">{{ o.status }}</span>
                            </span>
                        </button>
                    </div>
                    <div v-else class="grid min-h-56 place-items-center text-center text-sm text-muted-foreground">
                        No activity yet today.
                    </div>
                </div>

                <OrderStatusPanel :sales="sales" />
                <TopItemsPanel :items="topItems" :total-sold="topItemsTotalSold" :loading="loading" />
            </div>

            <!-- The next insight row replaces the hourly comparison with the
                 two decisions managers use most: order mix and margin. -->
            <div v-if="data.sales" class="mb-6 grid min-w-0 gap-4" :class="month ? 'lg:grid-cols-2' : ''">
                <SalesByChannelPanel :mix="mix" :labels="mixLabels" :total="mixTotal" :format="format" />
                <!--
                    <div class="mb-4">
                        <h2 class="flex items-center gap-2 font-semibold text-foreground"><PieChart class="size-4 text-muted-foreground" /> Sales by channel</h2>
                        <p class="text-sm text-muted-foreground">Where today's orders came from</p>
                    </div>

                    <div v-if="mixTotal > 0" class="flex flex-col items-center gap-6 sm:flex-row">
                        <DoughnutChart :labels="mixLabels" :values="mixValues" :format="format" :size="170" @colors="mixColors = $event">
                            <span class="text-[11px] uppercase tracking-wide text-muted-foreground">Total</span>
                            <span class="text-base font-bold tabular-nums">{{ short(mixTotal) }}</span>
                        </DoughnutChart>
                        <ul class="flex w-full min-w-0 flex-1 flex-col gap-2 text-sm">
                            <li v-for="(m, i) in mix" :key="m.type" class="flex items-center justify-between gap-3 rounded-lg bg-muted/40 px-3 py-2">
                                <span class="flex min-w-0 items-center gap-2 text-muted-foreground">
                                    <span class="size-2.5 shrink-0 rounded-full" :style="{ background: mixColors[i] }"></span>
                                    <span class="truncate">{{ ORDER_TYPES[m.type] || m.type }}</span>
                                    <span class="shrink-0 text-xs">· {{ m.orders }}</span>
                                </span>
                                <span class="shrink-0 font-semibold tabular-nums text-foreground">
                                    {{ format(m.net) }}
                                    <span class="ml-1 text-xs font-normal text-muted-foreground">{{ Math.round((m.net / mixTotal) * 100) }}%</span>
                                </span>
                            </li>
                        </ul>
                    </div>
                    <div v-else class="flex h-[170px] flex-col items-center justify-center gap-2 text-center">
                        <Inbox class="size-9 text-muted-foreground/40" />
                        <p class="text-sm font-medium">No completed orders yet today</p>
                    </div>
                </div>

                -->
                <div v-if="month" class="card min-w-0 !p-3 sm:!p-4">
                    <div class="mb-4">
                        <h2 class="flex items-center gap-2 font-semibold text-foreground"><Scale class="size-4 text-muted-foreground" /> Revenue vs expenses</h2>
                        <p class="text-sm text-muted-foreground">This month so far — paid expenses only</p>
                    </div>

                    <div v-if="hasMonth" class="flex min-w-0 flex-col items-center gap-4 sm:flex-row">
                        <DoughnutChart
                            :labels="['Revenue', 'Expenses']"
                            :values="monthValues"
                            :colors="['success', 'danger']"
                            :format="format"
                            :size="140"
                        >
                            <span class="text-[11px] uppercase tracking-wide text-muted-foreground">Margin</span>
                            <span class="text-base font-bold tabular-nums" :class="month.profit < 0 ? 'text-destructive' : 'text-emerald-600'">
                                {{ marginPct === null ? '—' : `${marginPct}%` }}
                            </span>
                        </DoughnutChart>
                        <div class="flex w-full min-w-0 flex-1 flex-col gap-1.5 text-sm">
                            <div class="rounded-lg bg-emerald-500/10 px-2.5 py-2">
                                <span class="flex items-center gap-2 text-xs text-muted-foreground"><span class="size-2 shrink-0 rounded-full bg-emerald-500"></span> Revenue</span>
                                <span class="mt-0.5 block whitespace-nowrap text-sm font-bold tabular-nums text-emerald-600">{{ format(month.revenue) }}</span>
                            </div>
                            <div class="rounded-lg bg-destructive/10 px-2.5 py-2">
                                <span class="flex items-center gap-2 text-xs text-muted-foreground"><span class="size-2 shrink-0 rounded-full bg-destructive"></span> Expenses</span>
                                <span class="mt-0.5 block whitespace-nowrap text-sm font-bold tabular-nums text-destructive">{{ format(month.expenses) }}</span>
                            </div>
                            <div class="rounded-lg px-2.5 py-2" :class="month.profit >= 0 ? 'bg-emerald-500/10' : 'bg-destructive/10'">
                                <span class="flex items-center gap-2 text-xs text-muted-foreground">
                                    <component :is="month.profit >= 0 ? TrendingUp : TrendingDown" class="size-3" :class="month.profit >= 0 ? 'text-emerald-600' : 'text-destructive'" />
                                    {{ month.profit >= 0 ? 'Profit' : 'Loss' }}
                                </span>
                                <span class="mt-0.5 block whitespace-nowrap text-sm font-bold tabular-nums" :class="month.profit >= 0 ? 'text-emerald-600' : 'text-destructive'">{{ format(Math.abs(month.profit)) }}</span>
                            </div>
                        </div>
                    </div>
                    <div v-else class="flex h-[170px] flex-col items-center justify-center gap-2 text-center">
                        <Inbox class="size-9 text-muted-foreground/40" />
                        <p class="text-sm font-medium">Nothing recorded this month yet</p>
                    </div>
                </div>
            </div>

            <!-- Recent sales -->
            <div v-if="data.recent_orders" class="mt-6">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="text-base font-semibold text-foreground">
                        {{ ownOnly ? 'Your recent sales' : 'Recent sales' }}
                    </h2>
                    <router-link :to="{ name: 'pos.history' }" class="shrink-0 whitespace-nowrap text-sm text-primary hover:underline">
                        See all
                    </router-link>
                </div>
                <DataTable
                    :columns="recentColumns"
                    :rows="data.recent_orders"
                    :loading="loading"
                    :page-size="10"
                    :page-sizes="[10, 25, 50]"
                    item-label="sales"
                    empty="Nothing rung up yet today."
                    :on-row-click="openSale"
                >
                    <template #cell-order_number="{ row: o }">
                        <span class="font-medium text-foreground">#{{ o.order_number }}</span>
                        <div class="text-xs text-muted-foreground">{{ (o.created_at || '').slice(11, 16) }}</div>
                    </template>

                    <template #cell-branch="{ row: o }">
                        <span class="text-muted-foreground">{{ o.branch || 'Shared' }}</span>
                    </template>

                    <template #cell-order_type="{ row: o }">
                        <span class="text-muted-foreground">{{ ORDER_TYPES[o.order_type] || o.order_type }}</span>
                    </template>

                    <template #cell-cashier="{ row: o }">
                        <span class="text-muted-foreground">{{ o.cashier || '—' }}</span>
                    </template>

                    <template #cell-status="{ row: o }">
                        <span class="badge" :class="ORDER_STATUS[o.status] || 'badge-outline'">{{ o.status }}</span>
                    </template>

                    <template #cell-total="{ row: o }">
                        <span class="font-medium">{{ format(o.total) }}</span>
                    </template>
                </DataTable>
            </div>
        </template>
    </div>
</template>
