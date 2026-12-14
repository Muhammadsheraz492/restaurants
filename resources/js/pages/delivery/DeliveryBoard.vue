<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import { useRoute } from 'vue-router';
import { DeliveryApi, DELIVERY_STATUSES, formatDuration } from '@/lib/customers';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import { useServerList } from '@/composables/useServerList';
import SearchableSelect from '@/components/SearchableSelect.vue';
import NumberInput from '@/components/NumberInput.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import { Bike, Send, XCircle, Wallet, Loader2, ListTodo, Timer, TriangleAlert, UserRoundCheck, CircleDotDashed, CircleDollarSign, MapPin } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const { format, toPaisa } = useMoney();

const meta = ref({ out: 0, late: 0, cod_outstanding: 0, kpis: {} });
const riders = ref([]);
const zones = ref([]);
const error = autoHideRef('');
const notice = autoHideRef('');
const route = useRoute();
const filters = ref({ q: '', status: '', rider_id: route.query.rider || '', open_only: true });

// Runs are paged and searched on the server; the board opens on open runs, so
// a live shift still fits on the first page.
const list = useServerList(
    (params) =>
        DeliveryApi.runs({
            ...(filters.value.q.trim() ? { q: filters.value.q.trim() } : {}),
            ...(filters.value.status ? { status: filters.value.status } : {}),
            ...(filters.value.rider_id ? { rider_id: filters.value.rider_id } : {}),
            ...(filters.value.open_only ? { open_only: 1 } : {}),
            ...params,
        }),
    { perPage: 50 },
);
const quiet = ref(false);
const loading = computed(() => list.loading && !quiet.value);

const filterFields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Order, customer, phone or rider…' },
    { key: 'status', type: 'select', label: 'Status', any: 'All statuses', options: (meta.value.statuses || []).map((s) => ({ value: s, label: statusOf({ status: s }).label })) },
    { key: 'rider_id', type: 'select', label: 'Rider', any: 'All riders', options: riders.value.map((r) => ({ value: r.rider_id, label: r.rider })) },
    { key: 'open_only', type: 'toggle', label: 'Open runs only' },
]);

const columns = [
    { key: 'order_number', label: 'Order', sortKey: 'order_number', value: (r) => r.order_number, width: 'w-28' },
    { key: 'branch', label: 'Branch', sortKey: 'branch' },
    { key: 'customer', label: 'Customer & address', sortKey: 'customer' },
    { key: 'zone', label: 'Zone', sortKey: 'zone' },
    { key: 'rider', label: 'Rider', sortKey: 'rider' },
    // Sorts on the live clock, so the longest-running job is one click away.
    { key: 'minutes_elapsed', label: 'On road', numeric: true, sortable: true, value: (r) => r.minutes_elapsed ?? -1 },
    { key: 'cod_amount', label: 'Amount', numeric: true, sortKey: 'cod_amount' },
    { key: 'status', label: 'Status', sortKey: 'status' },
];

const statusOf = (r) => DELIVERY_STATUSES[r.status] || DELIVERY_STATUSES.pending;

// A late run is called out in the clock cell itself rather than by tinting the
// whole row — the colour fights the status chips at a glance.
const isLate = (r) => r.is_late && ['assigned', 'out'].includes(r.status);

// How the bill stands, next to how the run stands. The short form rides along
// with the order number in the table, where there is no room for the long one.
const PAYMENT_META = {
    paid: { label: 'Paid', short: 'Paid', chip: 'badge-success' },
    cod: { label: 'COD · at the door', short: 'COD', chip: 'badge-warning' },
    unpaid: { label: 'Unpaid', short: 'Unpaid', chip: 'badge-outline' },
    voided: { label: 'Voided', short: 'Voided', chip: 'badge-danger' },
};
const paymentOf = (r) => PAYMENT_META[r.payment_status] || PAYMENT_META.unpaid;

function showError(message) {
    error.value = message;
}

function showSuccess(message) {
    notice.value = message;
}

onMounted(() => {
    load();
    refreshTimer = setInterval(refreshQuietly, 15000);
    document.addEventListener('visibilitychange', onVisible);
});
onBeforeUnmount(() => {
    clearInterval(refreshTimer);
    document.removeEventListener('visibilitychange', onVisible);
});
let refreshTimer = null;

async function refreshQuietly() {
    const dialogOpen = assignDialog.value.open || zoneDialog.value.open || failDialog.value.open || settlementDialog.value.open;
    if (document.hidden || dialogOpen || busy.value || list.loading) return;
    quiet.value = true;
    try {
        const res = await list.load();
        meta.value = res?.meta ?? meta.value;
    } catch (_) {
    } finally {
        quiet.value = false;
    }
}

function onVisible() {
    if (!document.hidden) refreshQuietly();
}

async function load() {
    error.value = '';
    try {
        const [res, riderRows, zoneRows] = await Promise.all([
            list.reload(),
            DeliveryApi.riders({ active_only: 1 }),
            DeliveryApi.zones({ active_only: 1 }),
        ]);
        meta.value = res?.meta ?? meta.value;
        riders.value = riderRows;
        zones.value = zoneRows;
    } catch (e) {
        showError(e.response?.data?.message || 'Could not load the delivery board.');
    }
}

/* ---- Run actions -------------------------------------------------------- */
const busy = ref(false);

async function act(fn, ...args) {
    busy.value = true;
    error.value = '';
    try {
        await fn(...args);
        await load();
        return true;
    } catch (e) {
        showError(e.response?.data?.message || 'That action could not be completed.');
        return false;
    } finally {
        busy.value = false;
    }
}

const assignDialog = ref({ open: false, run: null, riderId: '' });
const zoneDialog = ref({ open: false, run: null, zoneId: '' });
const failDialog = ref({ open: false, run: null, reason: '' });

function openAssign(run) {
    assignDialog.value = { open: true, run, riderId: run.rider_id ?? '' };
}

async function confirmAssign() {
    if (await act(DeliveryApi.assign, assignDialog.value.run.id, { rider_id: Number(assignDialog.value.riderId) })) {
        assignDialog.value.open = false;
    }
}

const zoneOptions = computed(() =>
    zones.value.map((zone) => ({ value: zone.id, label: zone.name, hint: zone.eta_minutes ? formatDuration(zone.eta_minutes) : '' })),
);

function openZone(run) {
    zoneDialog.value = { open: true, run, zoneId: run.zone_id ?? '' };
}

async function confirmZone() {
    if (!zoneDialog.value.zoneId) return;

    if (await act(DeliveryApi.updateRunZone, zoneDialog.value.run.id, {
        delivery_zone_id: Number(zoneDialog.value.zoneId),
    })) {
        zoneDialog.value.open = false;
    }
}

async function confirmFail() {
    if (await act(DeliveryApi.fail, failDialog.value.run.id, { reason: failDialog.value.reason })) {
        showSuccess(`Delivery and order #${failDialog.value.run.order_number} cancelled.`);
        failDialog.value.open = false;
    }
}

/* ---- Rider settlement --------------------------------------------------- */
const riderOptions = computed(() =>
    riders.value.map((r) => ({ value: r.rider_id, label: r.rider, hint: `${r.orders_out} out` })),
);

const settlementDialog = ref({
    open: false,
    riderId: '',
    rider: null,
    orders: [],
    selectedIds: [],
    receivedRs: '',
    loading: false,
    error: '',
});

const selectedSettlementOrders = computed(() =>
    settlementDialog.value.orders.filter((order) => settlementDialog.value.selectedIds.includes(order.id)),
);
const selectedSettlementTotal = computed(() =>
    selectedSettlementOrders.value.reduce((total, order) => total + Number(order.amount || 0), 0),
);
const selectedSettlementTotalRs = computed(() => selectedSettlementTotal.value / 100);
const settlementReceived = computed(() => toPaisa(settlementDialog.value.receivedRs));
const settlementValid = computed(() =>
    selectedSettlementOrders.value.length > 0
    && settlementReceived.value === selectedSettlementTotal.value,
);

function normalizeReceivedAmount() {
    if (settlementDialog.value.receivedRs === '' || !selectedSettlementOrders.value.length) return;

    const value = Number(settlementDialog.value.receivedRs);
    if (!Number.isFinite(value) || value !== selectedSettlementTotalRs.value) {
        settlementDialog.value.receivedRs = selectedSettlementTotalRs.value;
    }
}

function openSettlement(rider = null) {
    settlementDialog.value = {
        open: true,
        riderId: rider?.rider_id ?? '',
        rider,
        orders: [],
        selectedIds: [],
        receivedRs: '',
        loading: false,
        error: '',
    };

    if (rider) loadSettlementOrders(rider.rider_id);
}

async function loadSettlementOrders(riderId) {
    settlementDialog.value.riderId = riderId ?? '';
    settlementDialog.value.rider = riders.value.find((r) => String(r.rider_id) === String(riderId)) || null;
    settlementDialog.value.orders = [];
    settlementDialog.value.selectedIds = [];
    settlementDialog.value.receivedRs = '';
    settlementDialog.value.error = '';

    if (!riderId) return;

    settlementDialog.value.loading = true;
    try {
        const orders = await DeliveryApi.settlementOrders(riderId);
        // A rider can be changed while the request is in flight.
        if (String(settlementDialog.value.riderId) !== String(riderId)) return;
        settlementDialog.value.orders = orders || [];
        settlementDialog.value.selectedIds = settlementDialog.value.orders.map((order) => order.id);
    } catch (e) {
        const message = e.response?.data?.message || 'Could not load the rider deliveries.';
        settlementDialog.value.error = message;
    } finally {
        settlementDialog.value.loading = false;
    }
}

async function confirmSettlement() {
    if (!settlementValid.value || busy.value) return;

    busy.value = true;
    error.value = '';
    settlementDialog.value.error = '';
    try {
        const res = await DeliveryApi.settleRider(settlementDialog.value.riderId, {
            delivery_ids: settlementDialog.value.selectedIds,
            received_amount: settlementReceived.value,
        });
        showSuccess(`${res.deliveries_settled} ${res.deliveries_settled === 1 ? 'order' : 'orders'} marked delivered and ${format(res.received_amount ?? res.amount)} received from ${settlementDialog.value.rider?.rider || 'the rider'}.`);
        settlementDialog.value.open = false;
        await load();
    } catch (e) {
        const message = e.response?.data?.message || 'Could not verify that rider cash.';
        settlementDialog.value.error = message;
    } finally {
        busy.value = false;
    }
}

const visibleRuns = computed(() => list.rows);

const kpis = computed(() => meta.value.kpis || {});
const avgMinutes = computed(() => formatDuration(kpis.value.avg_minutes));
const backlog = computed(() => kpis.value.unassigned || 0);
// Counted by the server over every matching run, not just this page.
const lateRuns = computed(() => meta.value.late || 0);
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Delivery board</h1>
                <p class="text-sm text-muted-foreground">
                    Assign a rider, send the order out, then settle the cash into the drawer
                    <template v-if="meta.branch"> · {{ meta.branch }}</template>
                    <template v-if="meta.business_date"> · business day {{ meta.business_date }}</template>
                </p>
            </div>
            <div class="flex flex-wrap justify-end gap-2">
                <button class="btn-primary !h-9" :disabled="busy" @click="openSettlement()"><Wallet class="size-4" /> Receive rider cash</button>
                <button class="btn-outline !h-9" :disabled="loading" @click="load">
                    <Loader2 v-if="loading" class="size-4 animate-spin" /> Refresh
                </button>
            </div>
        </div>

        <p v-if="notice" class="rounded-lg border border-primary/30 bg-primary/5 px-4 py-2.5 text-sm text-primary">{{ notice }}</p>
        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <KpiGrid>
            <KpiCard
                label="Total assigned"
                :value="kpis.assigned || 0"
                :sub="backlog ? `${backlog} still without a rider` : `${kpis.riders_out || 0} rider(s) out · ${kpis.delivered || 0} delivered`"
                :icon="CircleDotDashed"
                :tone="backlog ? 'warning' : 'brand'"
                :loading="loading"
            />
            <KpiCard
                label="Total COD"
                :value="kpis.cod_total || 0"
                money
                :sub="`${kpis.cod_runs || 0} run(s) collected at the door`"
                :icon="ListTodo"
                tone="info"
                :loading="loading"
            />
            <KpiCard
                label="Total paid"
                :value="kpis.paid_total || 0"
                money
                :sub="`${kpis.paid_runs || 0} run(s) settled before leaving`"
                :icon="UserRoundCheck"
                tone="success"
                :loading="loading"
            />
            <KpiCard
                label="Outstanding"
                :value="kpis.outstanding || 0"
                money
                :sub="kpis.awaiting_settlement ? `${kpis.awaiting_settlement} run(s) back, not handed over` : 'With riders, not yet in the drawer'"
                :icon="CircleDollarSign"
                tone="warning"
                emphasise
                :loading="loading"
            />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="filterFields" @change="load" />

        <!-- Runs -->
        <section class="space-y-3">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h2 class="font-semibold text-foreground">Runs</h2>
                    <p class="text-sm text-muted-foreground">{{ list.state.total }} matching run(s) · {{ meta.out }} with a rider</p>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-xs">
                    <span v-if="lateRuns" class="inline-flex items-center gap-1.5 rounded-full border border-destructive/30 bg-destructive/5 px-2.5 py-1 font-medium text-destructive">
                        <TriangleAlert class="size-3.5" /> {{ lateRuns }} past its zone time
                    </span>
                    <span class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-muted-foreground">
                        <Timer class="size-3.5" /> {{ avgMinutes }} average door to door
                    </span>
                </div>
            </div>

            <DataTable
                :columns="columns"
                :rows="visibleRuns"
                :loading="loading"
                :server="list.state"
                @change="list.change"
                empty="No delivery runs match these filters."
                actions
                item-label="runs"
            >
                <!-- Order number carries the bill's standing with it, so the
                     two things a dispatcher checks together sit together. -->
                <template #cell-order_number="{ row }">
                    <span class="font-semibold text-foreground">#{{ row.order_number }}</span>
                    <span :class="[paymentOf(row).chip, 'mt-1 block w-fit !text-[10px]']">{{ paymentOf(row).short }}</span>
                </template>

                <template #cell-customer="{ row }">
                    <span class="font-medium text-foreground">{{ row.customer || 'Walk-in' }}</span>
                    <span v-if="row.phone" class="block text-xs text-muted-foreground">{{ row.phone }}</span>
                    <span class="block max-w-72 truncate text-xs text-muted-foreground" :title="[row.address, row.directions].filter(Boolean).join(' — ')">
                        {{ row.address || 'No address on the order' }}
                    </span>
                </template>

                <template #cell-branch="{ row }">
                    <span class="text-muted-foreground">{{ row.branch || 'Shared' }}</span>
                </template>

                <template #cell-zone="{ row }">
                    <span v-if="row.zone">{{ row.zone }}</span>
                    <span v-else class="text-muted-foreground">No zone</span>
                    <span v-if="row.eta_minutes" class="block text-xs text-muted-foreground">{{ formatDuration(row.eta_minutes) }} target</span>
                </template>

                <template #cell-rider="{ row }">
                    <router-link
                        v-if="row.rider_id"
                        :to="{ name: 'delivery.rider', params: { id: row.rider_id }, query: { from: 'board' } }"
                        class="font-medium text-foreground hover:text-primary hover:underline"
                    >{{ row.rider }}</router-link>
                    <span v-else class="badge-outline !text-[10px]">Needs a rider</span>
                </template>

                <template #cell-minutes_elapsed="{ row }">
                    <span v-if="row.minutes_elapsed === null" class="text-muted-foreground">—</span>
                    <span v-else class="font-medium" :class="isLate(row) ? 'text-destructive' : ''">
                        {{ formatDuration(row.minutes_elapsed) }}
                        <span v-if="isLate(row)" class="block text-xs font-normal">{{ formatDuration(row.minutes_elapsed - row.eta_minutes) }} over</span>
                    </span>
                </template>

                <template #cell-cod_amount="{ row }">
                    <span :class="row.cod_amount ? 'font-medium' : 'text-muted-foreground'">{{ format(row.cod_amount || row.order_total) }}</span>
                    <span v-if="!row.cod_amount" class="block text-xs text-emerald-600">Nothing to collect</span>
                </template>

                <template #cell-status="{ row }">
                    <span :class="statusOf(row).chip">{{ statusOf(row).label }}</span>
                    <span v-if="row.failure_reason" class="block max-w-40 truncate text-xs text-destructive" :title="row.failure_reason">{{ row.failure_reason }}</span>
                </template>

                <!-- The one action that moves the run forward is solid; the
                     rest are quiet, and cancelling is tucked behind an icon. -->
                <template #actions="{ row }">
                    <div class="flex justify-end gap-1">
                        <button
                            v-if="row.status === 'assigned'"
                            class="btn-primary !h-8 !text-xs"
                            :disabled="busy"
                            title="Send this run out"
                            @click="act(DeliveryApi.dispatch, row.id)"
                        ><Send class="size-4" /> Send</button>
                        <button
                            v-if="['pending', 'assigned', 'out'].includes(row.status)"
                            :class="row.rider_id ? 'btn-outline' : 'btn-primary'"
                            class="!h-8 !text-xs"
                            @click="openAssign(row)"
                        ><Bike class="size-4" /> {{ row.rider_id ? 'Change' : 'Assign' }}</button>
                        <button
                            v-if="row.payment_status !== 'paid' && ['pending', 'assigned', 'out'].includes(row.status)"
                            class="btn-outline !h-8 !w-8 !px-0"
                            title="Change delivery zone"
                            @click="openZone(row)"
                        ><MapPin class="size-4" /></button>
                        <button
                            v-if="['assigned', 'out'].includes(row.status)"
                            class="btn-ghost !h-8 !w-8 !px-0 text-destructive"
                            title="Cancel delivery and order"
                            @click="failDialog = { open: true, run: row, reason: '' }"
                        ><XCircle class="size-4" /></button>
                    </div>
                </template>
            </DataTable>
        </section>


        <!-- Assign -->
        <teleport to="body">
            <div v-if="assignDialog.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="assignDialog.open = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Assign a rider</h2>
                    <p class="mt-1 text-sm text-muted-foreground">Order #{{ assignDialog.run?.order_number }}</p>
                    <div class="mt-4">
                        <label class="label">Rider</label>
                        <SearchableSelect v-model="assignDialog.riderId" :options="riderOptions" :clearable="false" placeholder="Select a rider…" />
                    </div>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="assignDialog.open = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !assignDialog.riderId" @click="confirmAssign">Assign</button>
                    </div>
                </div>
            </div>
        </teleport>


        <!-- Change zone (separate from rider assignment) -->
        <teleport to="body">
            <div v-if="zoneDialog.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="zoneDialog.open = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Change delivery zone</h2>
                    <p class="mt-1 text-sm text-muted-foreground">Order #{{ zoneDialog.run?.order_number }} · COD order</p>
                    <div class="mt-4">
                        <label class="label">Zone</label>
                        <SearchableSelect v-model="zoneDialog.zoneId" :options="zoneOptions" :clearable="false" placeholder="Select a zone…" />
                    </div>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="zoneDialog.open = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !zoneDialog.zoneId" @click="confirmZone"><MapPin class="size-4" /> Save zone</button>
                    </div>
                </div>
            </div>
        </teleport>


        <!-- Rider cash verification -->
        <teleport to="body">
            <div v-if="settlementDialog.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="!busy && (settlementDialog.open = false)"></div>
                <div class="card relative z-10 w-full max-w-lg sm:max-h-[calc(100svh-2rem)] sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Receive rider cash</h2>
                    <p class="mt-1 text-sm text-muted-foreground">Select the delivered orders included in this handover, then verify the amount received.</p>

                    <div class="mt-4">
                        <label class="label">Rider</label>
                        <SearchableSelect
                            v-model="settlementDialog.riderId"
                            :options="riderOptions"
                            :clearable="false"
                            placeholder="Select a rider…"
                            @change="loadSettlementOrders"
                        />
                    </div>

                    <div v-if="settlementDialog.loading" class="mt-4 rounded-lg border bg-muted/20 px-4 py-6 text-center text-sm text-muted-foreground">
                        Loading delivered orders…
                    </div>
                    <div v-else-if="settlementDialog.riderId && !settlementDialog.orders.length" class="mt-4 rounded-lg border bg-muted/20 px-4 py-6 text-center text-sm text-muted-foreground">
                        No unsettled delivered orders for this rider.
                    </div>
                    <div v-else-if="settlementDialog.orders.length" class="mt-4 overflow-hidden rounded-lg border">
                        <div class="flex items-center justify-between border-b bg-muted/30 px-3 py-2 text-xs font-medium uppercase tracking-wide text-muted-foreground">
                            <span>Rider orders</span><span>{{ settlementDialog.orders.length }} available</span>
                        </div>
                        <div class="max-h-64 divide-y overflow-y-auto">
                            <label v-for="order in settlementDialog.orders" :key="order.id" class="flex cursor-pointer items-center gap-3 px-3 py-3 hover:bg-muted/20">
                                <input v-model="settlementDialog.selectedIds" type="checkbox" :value="order.id" class="size-4 rounded border-input text-primary focus:ring-primary" @change="normalizeReceivedAmount" />
                                <span class="min-w-0 flex-1">
                                    <span class="block font-medium text-foreground">Order #{{ order.order_number }}</span>
                                    <span class="block truncate text-xs text-muted-foreground">{{ order.customer || 'Walk-in customer' }} · {{ statusOf(order).label }}{{ order.payment_status === 'paid' ? ' · Paid' : '' }}</span>
                                </span>
                                <span class="shrink-0 font-medium tabular-nums">{{ format(order.amount) }}</span>
                            </label>
                        </div>
                    </div>

                    <div class="mt-4 grid grid-cols-2 gap-3 rounded-lg bg-muted/30 px-3 py-3 text-sm">
                        <div><span class="block text-muted-foreground">Selected orders</span><span class="font-semibold">{{ selectedSettlementOrders.length }}</span></div>
                        <div class="text-right"><span class="block text-muted-foreground">Selected total</span><span class="font-semibold tabular-nums">{{ format(selectedSettlementTotal) }}</span></div>
                    </div>

                    <div class="mt-4">
                        <label class="label">Amount received (Rs)</label>
                        <NumberInput v-model="settlementDialog.receivedRs" class="w-full" placeholder="0.00" :min="selectedSettlementTotalRs" :max="selectedSettlementTotalRs" :disabled="!selectedSettlementOrders.length" @change="normalizeReceivedAmount" />
                        <p class="mt-1 text-xs text-muted-foreground">Cash on delivery orders are paid with the cash the rider hands in and completed — do not take their payment again at the till. Prepaid orders are only marked delivered.</p>
                    </div>
                    <p v-if="settlementDialog.error" class="mt-3 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">{{ settlementDialog.error }}</p>

                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" :disabled="busy" @click="settlementDialog.open = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !settlementValid" @click="confirmSettlement"><Wallet class="size-4" /> Verify and mark delivered</button>
                    </div>
                </div>
            </div>
        </teleport>


        <!-- Failed -->
        <teleport to="body">
            <div v-if="failDialog.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="failDialog.open = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Cancel delivery</h2>
                    <p class="mt-1 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">This will also cancel order #{{ failDialog.run?.order_number }} and remove it from the open order list.</p>
                    <div class="mt-4">
                        <label class="label">What happened?</label>
                        <input v-model="failDialog.reason" class="input" placeholder="Customer not reachable" />
                    </div>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="failDialog.open = false">Cancel</button>
                        <button class="btn-destructive" :disabled="busy || !failDialog.reason" @click="confirmFail"><XCircle class="size-4" /> Cancel delivery and order</button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
