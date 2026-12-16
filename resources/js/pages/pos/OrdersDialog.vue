<script setup>
import { localToday } from '@/lib/dates';
import { ref, computed, watch } from 'vue';
import { OrderingApi } from '@/lib/ordering';
import { printReceipt } from '@/lib/print';
import { useMoney } from '@/composables/useMoney';
import ReasonDialog from '@/components/ReasonDialog.vue';
import PosDialog from '@/components/PosDialog.vue';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import {
    Loader2, CreditCard, Pencil, Printer, Ban, ShoppingCart, ShoppingBag, UtensilsCrossed,
    Receipt, ReceiptText, TrendingUp, Timer, Bike, ChefHat, RefreshCw, LogOut,
    Wallet, CheckCircle2, Hourglass, PackageCheck,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Every order the till cares about, behind one button.
 *
 * The terminal used to carry three separate doors — an "Unpaid" dropdown, a
 * "History" link out to another screen, and no way at all to see what was on
 * the road. They are two questions, so this is two tabs:
 *
 *   Live     what is out with the kitchen or a rider and not yet paid for.
 *            Settled or edited from here, one at a time.
 *   History  what has already been rung up. Reprinted or voided.
 *
 * The live rows come from the terminal, which already polls them for the badge
 * on the button; history is this dialog's own and is only fetched when its tab
 * is opened, so opening the dialog costs nothing.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    // Open orders, already loaded by the terminal.
    rows: { type: Array, default: () => [] },
    loading: { type: Boolean, default: false },
    // The order on the screen behind this dialog, so it can be marked.
    currentId: { type: [String, Number], default: null },
    canVoid: { type: Boolean, default: false },
    canVoidOpen: { type: Boolean, default: false },
});

const emit = defineEmits(['close', 'settle', 'settle-and-free', 'pay-delivery', 'settle-delivery', 'close-table', 'hand-over', 'edit', 'refresh', 'voided']);

const { format } = useMoney();

const TYPE_LABELS = {
    dine_in: 'Dine-in',
    takeaway: 'Takeaway',
    delivery: 'Delivery',
    self_order: 'Self-order',
    aggregator: 'Aggregator',
};

/**
 * The three channels the till sells through.
 *
 * Fixed, not built from whatever happens to be in the list — "Delivery" and
 * "Dine-in" used to vanish on a quiet morning, leaving the cashier unable to
 * filter for the thing they came to find. Self-order and aggregator orders
 * still LABEL correctly if one turns up; they are just not things a cashier
 * filters by, because nobody rings them in at this screen.
 */
const TYPE_OPTIONS = [
    { value: 'dine_in', label: 'Dine-in' },
    { value: 'takeaway', label: 'Takeaway' },
    { value: 'delivery', label: 'Delivery' },
];
const typeLabel = (o) => TYPE_LABELS[o.order_type] || o.order_type;

/*
 * How a live card tells you what it is before you read it: a coloured left
 * edge and a tinted icon per channel. All three used to be the same grey card,
 * so the only way to tell a delivery from a table was to read the small print.
 */
const TYPE_STYLES = {
    dine_in: { icon: UtensilsCrossed, edge: 'border-l-violet-500', tile: 'bg-violet-500/10 text-violet-600' },
    takeaway: { icon: ShoppingBag, edge: 'border-l-sky-500', tile: 'bg-sky-500/10 text-sky-600' },
    delivery: { icon: Bike, edge: 'border-l-amber-500', tile: 'bg-amber-500/10 text-amber-600' },
};
const typeStyle = (o) => TYPE_STYLES[o.order_type]
    || { icon: ShoppingCart, edge: 'border-l-border', tile: 'bg-muted text-muted-foreground' };

/**
 * A run that a rider is carrying, or has carried and not handed over.
 *
 * Its cash comes back with them, so the till settles it through the rider
 * rather than through the payment dialog — which is what the cashier means
 * when they take money for an order that is already out of the building.
 */
const withRider = (o) => !!o.delivery?.rider_id
    && !o.delivery?.settled_at
    && ['assigned', 'out', 'delivered'].includes(o.delivery?.status);

/**
 * Where the kitchen has got to with this order.
 *
 * `confirmed_at` is the fact that it was fired at all — a paper-only round
 * makes no board ticket, so keying the badge off `kitchen_status` alone left
 * every print-only kitchen looking like nothing had been sent. When there IS
 * a board ticket its state refines the wording.
 */
const KITCHEN_LABELS = {
    pending: 'In the queue',
    preparing: 'Making',
    dispatched: 'Ready',
};

function kitchen(o) {
    if (!o.confirmed_at && !o.kitchen_status) return null;

    const state = o.kitchen_status?.status;

    return {
        label: KITCHEN_LABELS[state] || 'Sent to kitchen',
        chip: state === 'dispatched' ? 'badge-success' : 'badge-warning',
    };
}


const DISPATCHED_TYPES = ['takeaway', 'dine_in', 'delivery'];
const PAY_LATER_TYPES = ['dine_in', 'delivery'];
const awaitingDispatch = (o) => {
    if (o.handed_over_at || !DISPATCHED_TYPES.includes(o.order_type)) return false;
    if (o.status === 'completed') return true;

    return o.status === 'open' && PAY_LATER_TYPES.includes(o.order_type) && !!o.confirmed_at;
};

/**
 * Where a live order stands, in words, for the pill on its card — the thing
 * that actually separates one card from the next: whether it is paid, and if
 * not, who has it.
 */
function state(o) {
    const rider = o.delivery?.rider || 'the rider';

    if (withRider(o) && o.status !== 'open') {
        return { label: `Paid · cash with ${rider}`, chip: 'bg-emerald-500/10 text-emerald-700', icon: Wallet };
    }
    if (withRider(o)) {
        return { label: `On the road · ${rider} · COD`, chip: 'bg-amber-500/10 text-amber-700', icon: Bike };
    }
    if (o.table_open && o.status !== 'open') {
        return { label: 'Paid · table still occupied', chip: 'bg-emerald-500/10 text-emerald-700', icon: CheckCircle2 };
    }
    if (o.status === 'open' && o.handed_over_at) {
        return { label: 'Unpaid · dispatched', chip: 'bg-amber-500/10 text-amber-700', icon: PackageCheck };
    }
    if (o.status !== 'open' && awaitingDispatch(o)) {
        const k = kitchen(o);
        return { label: `Paid · ${k ? k.label.toLowerCase() : 'not dispatched'}`, chip: 'bg-emerald-500/10 text-emerald-700', icon: CheckCircle2 };
    }

    const k = kitchen(o);
    if (k) {
        return { label: `Unpaid · ${k.label.toLowerCase()}`, chip: 'bg-sky-500/10 text-sky-700', icon: ChefHat };
    }

    return { label: 'Unpaid · not sent yet', chip: 'bg-muted text-muted-foreground', icon: Hourglass };
}

/**
 * The one Pay button, and what it does for the order in front of it:
 *
 *   paid already, cash with the rider   receive the rider's cash (as before)
 *   COD with a rider, still unpaid      take payment, then close the run
 *   on a table                          take payment, then free the table
 *   anything else                       take payment
 */
function pay(o) {
    if (withRider(o) && o.status !== 'open') return askTakeCash(o);
    if (withRider(o)) return emit('pay-delivery', o);
    if (o.table_open) return emit('settle-and-free', o);

    return emit('settle', o);
}

function payTitle(o) {
    if (withRider(o) && o.status !== 'open') return `Receive the cash from ${o.delivery.rider || 'the rider'}`;
    if (withRider(o)) return `Take payment and close ${o.delivery.rider || 'the rider'}'s run`;
    if (o.table_open) return `Take payment and free table ${o.table_label}`;

    return 'Take payment';
}

const tab = ref('live');

/*
 * History is fetched whenever it is SHOWN — the dialog opened on it, or the
 * tab switched to — and not before, since the cashier is usually here for the
 * live list.
 *
 * It used to load once and cache for good. Everything rung up after that
 * first look — every delivery settled, every bill paid — was missing until
 * someone thought to press Refresh, which read as "delivery orders do not
 * show in the history".
 */
watch(
    [() => props.open, tab],
    ([isOpen, which]) => {
        if (!isOpen || which !== 'history') return;
        rollToToday();
        loadHistory();
    },
);

/* ---- Live ---------------------------------------------------------------- */

const liveFilters = ref({ q: '', type: '' });
const liveFields = [
    { key: 'q', type: 'search', placeholder: 'Order, table or customer…' },
    { key: 'type', type: 'select', label: 'Order type', any: 'All order types', options: TYPE_OPTIONS },
];

/**
 * What "live" means: an order still open, with something on it.
 *
 * The one on the screen behind the dialog is excluded by the terminal already.
 * "With the kitchen or a rider" is the `fired` filter rather than the default,
 * because a bill parked before it was fired is exactly the thing a cashier
 * comes looking for.
 */
const liveRows = computed(() => {
    const q = liveFilters.value.q.trim().toLowerCase();

    return props.rows.filter((o) => {
        if (liveFilters.value.type && o.order_type !== liveFilters.value.type) return false;
        if (!q) return true;

        return [o.order_number, o.table_label, o.customer_name, typeLabel(o)]
            .some((v) => String(v ?? '').toLowerCase().includes(q));
    });
});

const liveKpis = computed(() => {
    const rows = liveRows.value;
    const oldest = rows.reduce((max, o) => Math.max(max, ageMinutes(o)), 0);

    return {
        orders: rows.length,
        value: rows.reduce((n, o) => n + Number(o.total || 0), 0),
        delivery: rows.filter((o) => o.order_type === 'delivery').length,
        oldest,
    };
});

function ageMinutes(o) {
    const started = new Date(String(o.created_at || '').replace(' ', 'T'));
    if (Number.isNaN(started.getTime())) return 0;

    return Math.max(0, Math.round((Date.now() - started.getTime()) / 60000));
}

function age(o) {
    const m = ageMinutes(o);

    return m < 60 ? `${m}m` : `${Math.floor(m / 60)}h ${m % 60}m`;
}


/* ---- History ------------------------------------------------------------- */

/*
 * "Today", read fresh rather than once.
 *
 * This dialog is mounted with the terminal and a till stays open all day and
 * past midnight, so a date taken at setup went stale: the History tab kept
 * filtering on the day the page was loaded, and the picker's upper limit
 * would not even let the cashier choose the new one.
 */
const currentDay = () => localToday();
const today = ref(currentDay());
const history = ref({ rows: [], counts: {}, loading: false, error: '', loaded: false });
// Opens on today, which is what the cashier wants nine times in ten; the
// pickers are there for the tenth.
const historyFilters = ref({ from: today.value, to: today.value, q: '', status: 'completed' });

/**
 * Move the default window onto the new day if the date has turned over since
 * it was set. A range the cashier chose by hand is left exactly as they chose
 * it — only an end still sitting on the old "today" is moved forward.
 */
function rollToToday() {
    const now = currentDay();
    if (now === today.value) return;

    if (historyFilters.value.to === today.value) historyFilters.value.to = now;
    if (historyFilters.value.from === today.value) historyFilters.value.from = now;
    today.value = now;
}

const STATUS_OPTIONS = [
    { value: 'completed', label: 'Completed' },
    { value: 'voided', label: 'Voided' },
    { value: 'open', label: 'Open' },
];

// The same fields the hand-built row had, in the shared bar — which folds the
// dates and the status behind a "Filters" button on a phone.
const historyFields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Order, invoice, customer or table…' },
    { key: 'from', type: 'date', label: 'From', max: historyFilters.value.to || today.value },
    { key: 'to', type: 'date', label: 'To', min: historyFilters.value.from, max: today.value },
    { key: 'status', type: 'select', label: 'Status', any: 'All statuses', options: STATUS_OPTIONS },
]);

async function loadHistory() {
    history.value.loading = true;
    history.value.error = '';
    try {
        const res = await OrderingApi.orderList({
            ...(historyFilters.value.from ? { from: historyFilters.value.from } : {}),
            ...(historyFilters.value.to ? { to: historyFilters.value.to } : {}),
            ...(historyFilters.value.q ? { q: historyFilters.value.q } : {}),
        });
        history.value.rows = res.data;
        history.value.counts = res.meta?.counts || {};
        history.value.loaded = true;
    } catch (e) {
        history.value.error = e.response?.data?.message || 'Could not load the order history.';
    } finally {
        history.value.loading = false;
    }
}

// The status tabs filter what was already fetched — the counts come from the
// same request, so switching between them costs no round trip.
const historyRows = computed(() => (historyFilters.value.status
    ? history.value.rows.filter((o) => o.status === historyFilters.value.status)
    : history.value.rows));

const historyKpis = computed(() => {
    const done = history.value.rows.filter((o) => o.status === 'completed');

    return {
        orders: history.value.counts.all || history.value.rows.length,
        completed: done.length,
        takings: done.reduce((n, o) => n + Number(o.total || 0), 0),
        voided: history.value.counts.voided || 0,
    };
});

/* ---- Reprint and void ---------------------------------------------------- */

const ask = ref({ open: false, action: '', kind: null, order: null, busy: false, error: '' });
const notice = autoHideRef('');

function askReprint(o) {
    ask.value = { open: true, action: `Reprint receipt #${o.order_number}`, kind: 'reprint', order: o, busy: false, error: '' };
}

function askVoid(o) {
    ask.value = { open: true, action: `Void order #${o.order_number}`, kind: 'void', order: o, busy: false, error: '' };
}

/*
 * Taking a rider's cash moves real money into the drawer and closes the run,
 * so it asks first — and says how much and from whom, because that is what the
 * cashier is about to count out on the counter.
 */
const takeCash = ref({ open: false, order: null });

function askTakeCash(o) {
    takeCash.value = { open: true, order: o };
}

function confirmTakeCash() {
    const order = takeCash.value.order;
    takeCash.value = { open: false, order: null };
    emit('settle-delivery', order);
}


async function confirmAsk({ reason }) {
    const { kind, order } = ask.value;
    ask.value.busy = true;
    ask.value.error = '';
    try {
        if (kind === 'reprint') {
            const res = await OrderingApi.reprint(order.id, { reason });
            notice.value = `Reprint approved for order #${order.order_number}.`;
            if (res?.receipt) printReceipt(res.receipt, { title: `Reprint #${order.order_number}` });
        } else {
            await OrderingApi.voidOrder(order.id, { reason });
            notice.value = `Order #${order.order_number} voided.`;
            emit('voided', order);
            emit('refresh');
        }
        ask.value.open = false;
        await loadHistory();
    } catch (e) {
        ask.value.error = e.response?.data?.message || 'That could not be completed.';
    } finally {
        ask.value.busy = false;
    }
}

const liveColumns = [
    { key: 'order', label: 'Order' },
    { key: 'branch', label: 'Branch' },
    { key: 'for', label: 'For' },
    { key: 'status', label: 'Status' },
    { key: 'waiting', label: 'Waiting', align: 'right' },
    { key: 'total', label: 'Total', numeric: true },
];

const historyColumns = [
    { key: 'order', label: 'Order' },
    { key: 'branch', label: 'Branch' },
    { key: 'when', label: 'When' },
    { key: 'who', label: 'Who' },
    { key: 'total', label: 'Total', numeric: true },
    { key: 'status', label: 'Status' },
];
</script>

<template>
    <PosDialog
        :open="open"
        title="Orders"
        :icon="ReceiptText"
        size="full"
        fill
        :scroll="false"
        body-class=""
        @close="emit('close')"
    >
        <template #subtitle>
            {{ tab === 'live' ? 'What is with the kitchen or a rider, and not yet paid' : 'What has already been rung up' }}
        </template>
        <template #actions>
            <button
                type="button"
                class="btn-ghost !h-9 !px-3 !text-xs"
                :disabled="loading || history.loading"
                @click="tab === 'live' ? emit('refresh') : loadHistory()"
            >
                <RefreshCw class="size-4" :class="(loading || history.loading) ? 'animate-spin' : ''" />
                <span class="hidden sm:inline">Refresh</span>
            </button>
        </template>

                <!-- The same tab bar every other screen uses. -->
                <div class="flex shrink-0 flex-wrap items-center gap-1 border-b px-4 py-2">
                    <button class="tab" :class="tab === 'live' ? 'tab-active' : ''" @click="tab = 'live'">
                        <ShoppingCart class="size-4" /> Live
                        <span class="tab-count">{{ rows.length }}</span>
                    </button>
                    <button class="tab" :class="tab === 'history' ? 'tab-active' : ''" @click="tab = 'history'">
                        <Receipt class="size-4" /> History
                        <span v-if="history.loaded" class="tab-count">{{ history.counts.all ?? history.rows.length }}</span>
                    </button>
                </div>

                <p v-if="notice" class="mx-4 mt-3 rounded-lg border border-primary/30 bg-primary/5 px-3 py-2 text-sm text-primary">{{ notice }}</p>

                <!-- ================= Live ================= -->
                <div v-if="tab === 'live'" class="flex min-h-0 flex-1 flex-col">
                    <div class="border-b px-4 pt-3">
                        <KpiGrid>
                            <KpiCard label="Live orders" :value="liveKpis.orders" sub="Not yet closed" :icon="ShoppingCart" :loading="loading" />
                            <KpiCard label="On the road" :value="liveKpis.delivery" sub="Also on the delivery board" :icon="Bike" tone="brand" :loading="loading" />
                            <KpiCard label="Value" :value="liveKpis.value" money sub="Still to be taken" :icon="TrendingUp" tone="warning" emphasise :loading="loading" />
                            <KpiCard label="Waiting longest" :value="liveKpis.oldest ? `${liveKpis.oldest} min` : '—'" sub="Since the order was started" :icon="Timer" :tone="liveKpis.oldest > 45 ? 'danger' : 'muted'" :loading="loading" />
                        </KpiGrid>

                        <FilterBar v-model="liveFilters" :fields="liveFields" :persist="false" />
                    </div>

                    <div class="min-h-0 flex-1 overflow-y-auto p-3">
                        <p v-if="loading && !rows.length" class="py-12 text-center text-sm text-muted-foreground">
                            <Loader2 class="mx-auto mb-2 size-5 animate-spin" /> Loading orders…
                        </p>
                        <p v-else-if="!liveRows.length" class="py-12 text-center text-sm text-muted-foreground">
                            Nothing live. Every order has been settled.
                        </p>

                        <!-- One row per order, the same table shape as History.
                             The coloured icon says WHAT it is — dine-in,
                             takeaway, delivery — and the status pill says WHERE
                             it stands, in words. The order on the screen behind
                             the dialog is tinted. -->
                        <DataTable
                            v-else
                            :columns="liveColumns"
                            :rows="liveRows"
                            :page-size="0"
                            max-height=""
                            actions
                            table-class="min-w-[44rem]"
                            :row-class="(o) => (String(o.id) === String(currentId) ? 'tbl-row-current' : '')"
                            item-label="orders"
                        >
                            <template #cell-order="{ row: o }">
                                            <div class="flex items-center gap-2.5">
                                                <span class="grid size-8 shrink-0 place-items-center rounded-lg" :class="typeStyle(o).tile">
                                                    <component :is="typeStyle(o).icon" class="size-4" />
                                                </span>
                                                <div class="min-w-0">
                                                    <p class="font-semibold text-foreground">#{{ o.order_number }}</p>
                                                    <p class="text-xs text-muted-foreground">
                                                        {{ typeLabel(o) }}<template v-if="String(o.id) === String(currentId)"> · on screen</template>
                                                    </p>
                                                </div>
                                            </div>
                                        </template>
                            <template #cell-branch="{ row: o }"><span class="text-muted-foreground">{{ o.branch || 'Shared' }}</span></template>
                            <template #cell-for="{ row: o }">
                                            <p class="max-w-[12rem] truncate text-foreground">
                                                {{ o.table_label ? `Table ${o.table_label}` : (o.customer_name || 'Walk-in') }}
                                            </p>
                                            <p class="text-xs text-muted-foreground">{{ o.items_count }} item{{ o.items_count === 1 ? '' : 's' }}</p>
                                        </template>
                            <template #cell-status="{ row: o }">
                                            <span class="inline-flex max-w-[15rem] items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold" :class="state(o).chip">
                                                <component :is="state(o).icon" class="size-3 shrink-0" />
                                                <span class="truncate">{{ state(o).label }}</span>
                                            </span>
                                        </template>
                            <template #cell-waiting="{ row: o }"><span class="text-xs tabular-nums text-muted-foreground">{{ age(o) }}</span></template>
                            <template #cell-total="{ row: o }"><span class="font-bold">{{ format(o.total) }}</span></template>
                            <template #actions="{ row: o }">
                                            <div class="flex justify-end gap-1.5">
                                                <!-- Paid but not dispatched yet: dispatch it. -->
                                                <button
                                                    v-if="awaitingDispatch(o)"
                                                    class="btn-primary !h-8 !text-xs"
                                                    title="The order has been handed over — remove it from the live list"
                                                    @click="emit('hand-over', o)"
                                                >
                                                    <PackageCheck class="size-3.5" /> Dispatch
                                                </button>
                                                <!-- Paid, table still occupied: free it. -->
                                                <button
                                                    v-if="o.table_open && o.status !== 'open'"
                                                    class="btn-outline !h-8 !text-xs"
                                                    :title="`Free table ${o.table_label} — the bill is settled`"
                                                    @click="emit('close-table', o)"
                                                >
                                                    <LogOut class="size-3.5" /> Free table
                                                </button>
                                                <template v-if="o.status === 'open' || withRider(o)">
                                                    <!-- One Pay button, whatever the order is. What
                                                         it does depends on where the order stands —
                                                         see pay() in the script. -->
                                                    <button
                                                        class="btn-primary !h-8 !text-xs"
                                                        :title="payTitle(o)"
                                                        @click="pay(o)"
                                                    >
                                                        <component :is="withRider(o) ? Bike : CreditCard" class="size-3.5" /> Pay
                                                    </button>
                                                    <button
                                                        v-if="o.status === 'open'"
                                                        class="btn-outline !h-8 !text-xs"
                                                        @click="emit('edit', o)"
                                                    >
                                                        <Pencil class="size-3.5" /> Edit
                                                    </button>
                                                    <button
                                                        v-if="canVoidOpen && o.status === 'open'"
                                                        class="btn-ghost !h-8 !w-8 !px-0 text-destructive"
                                                        :title="`Void order #${o.order_number} — its kitchen tickets are pulled`"
                                                        @click="askVoid(o)"
                                                    ><Ban class="size-4" /></button>
                                                </template>
                                            </div>
                            </template>
                        </DataTable>
                    </div>
                </div>

                <!-- ================= History ================= -->
                <div v-else class="flex min-h-0 flex-1 flex-col">
                    <div class="border-b px-4 pt-3">
                        <KpiGrid>
                            <KpiCard label="Orders" :value="historyKpis.orders" sub="In this window" :icon="ShoppingCart" :loading="history.loading" />
                            <KpiCard label="Completed" :value="historyKpis.completed" sub="Paid and closed" :icon="Receipt" tone="success" :loading="history.loading" />
                            <KpiCard label="Takings" :value="historyKpis.takings" money sub="Completed orders only" :icon="TrendingUp" tone="brand" emphasise :loading="history.loading" />
                            <KpiCard label="Voided" :value="historyKpis.voided" sub="Reversed after the sale" :icon="Ban" :tone="historyKpis.voided ? 'danger' : 'muted'" :loading="history.loading" />
                        </KpiGrid>

                        <!-- The shared filter bar: on a phone the dates and the
                             status fold behind a "Filters" button, like every
                             other list in the app. -->
                        <FilterBar v-model="historyFilters" :fields="historyFields" :persist="false" @change="loadHistory" />
                    </div>

                    <div class="min-h-0 flex-1 overflow-y-auto p-3">
                        <p v-if="history.error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2.5 text-sm text-destructive">
                            {{ history.error }}
                        </p>
                        <p v-else-if="history.loading" class="py-12 text-center text-sm text-muted-foreground">
                            <Loader2 class="mx-auto mb-2 size-5 animate-spin" /> Loading history…
                        </p>
                        <p v-else-if="!historyRows.length" class="py-12 text-center text-sm text-muted-foreground">
                            No orders match these filters.
                        </p>

                        <DataTable
                            v-else
                            :columns="historyColumns"
                            :rows="historyRows"
                            :page-size="0"
                            max-height=""
                            actions
                            item-label="orders"
                        >
                            <template #cell-order="{ row: o }">
                                <span class="font-semibold">#{{ o.order_number }}</span>
                                <span v-if="o.invoice_number" class="block text-xs text-muted-foreground">{{ o.invoice_number }}</span>
                            </template>
                            <template #cell-branch="{ row: o }"><span class="text-muted-foreground">{{ o.branch || 'Shared' }}</span></template>
                            <template #cell-when="{ row: o }"><span class="text-muted-foreground">{{ (o.completed_at || o.created_at || '').slice(0, 16) }}</span></template>
                            <template #cell-who="{ row: o }">
                                <span>{{ o.customer_name || (o.table_label ? `Table ${o.table_label}` : 'Walk-in') }}</span>
                                <span class="block text-xs text-muted-foreground">{{ typeLabel(o) }} · {{ o.cashier || '—' }}</span>
                            </template>
                            <template #cell-total="{ row: o }"><span class="font-medium">{{ format(o.total) }}</span></template>
                            <template #cell-status="{ row: o }">
                                <span :class="{ completed: 'badge-success', voided: 'badge-danger', open: 'badge-warning' }[o.status] || 'badge-outline'">
                                    {{ o.status }}
                                </span>
                                <span v-if="o.void_reason" class="block max-w-40 truncate text-xs text-destructive" :title="o.void_reason">
                                    {{ o.void_reason }}
                                </span>
                            </template>
                            <template #actions="{ row: o }">
                                <div class="flex justify-end gap-1">
                                    <button
                                        v-if="o.status === 'completed'"
                                        class="btn-outline !h-8 !text-xs"
                                        @click="askReprint(o)"
                                    ><Printer class="size-4" /> Reprint</button>
                                    <button
                                        v-if="canVoid && o.status === 'completed'"
                                        class="btn-ghost !h-8 !w-8 !px-0 text-destructive"
                                        title="Void this sale"
                                        @click="askVoid(o)"
                                    ><Ban class="size-4" /></button>
                                </div>
                            </template>
                        </DataTable>
                    </div>
                </div>
    </PosDialog>

    <!-- Taking a rider's cash: money into the drawer, run closed. -->
    <PosDialog
        :open="takeCash.open"
        title="Pay"
        :icon="Bike"
        size="sm"
        @close="takeCash.open = false"
    >
        <template #subtitle>
            #{{ takeCash.order?.order_number }} from {{ takeCash.order?.delivery?.rider || 'the rider' }}
        </template>

        <div class="rounded-xl border bg-muted/40 px-4 py-4 text-center">
            <span class="block text-xs font-medium uppercase tracking-wide text-muted-foreground">To receive</span>
            <span class="mt-1 block text-3xl font-bold tabular-nums text-foreground">{{ format(takeCash.order?.total || 0) }}</span>
        </div>
        <p class="mt-3 text-center text-xs text-muted-foreground">
            Closes the run and puts the cash into your open drawer.
        </p>

        <template #footer>
            <div class="flex gap-2">
                <button class="btn-ghost flex-1" @click="takeCash.open = false">Cancel</button>
                <button class="btn-primary flex-1" @click="confirmTakeCash">
                    <Bike class="size-4" /> Pay
                </button>
            </div>
        </template>
    </PosDialog>

    <ReasonDialog
        :open="ask.open"
        :action="ask.action"
        :busy="ask.busy"
        :error="ask.error"
        @confirm="confirmAsk"
        @cancel="ask.open = false"
        @update:open="ask.open = $event"
    />
</template>
