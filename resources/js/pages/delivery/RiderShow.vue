<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { setPageTitle } from '@/lib/pageMeta';
import { DeliveryApi, DELIVERY_STATUSES, formatDuration } from '@/lib/customers';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import {
    ArrowLeft, Bike, CircleDollarSign, CircleDotDashed, Loader2, Phone, Timer,
    Truck, UserRoundCheck, Wallet, XCircle,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * One rider: the runs they have done, the order behind each, how long each took
 * and how much of the restaurant's money they are carrying.
 *
 * The cards are measured over the DATE WINDOW but never over the status filter,
 * so picking "Failed" tells you how many of the same runs failed rather than
 * flattening every other card to zero. The cash figures are the exception: what
 * a rider is holding is owed today whichever dates are on screen.
 */

const route = useRoute();
const router = useRouter();
const { format } = useMoney();

const id = Number(route.params.id);
const backRoute = computed(() => route.query.from === 'board'
    ? { name: 'delivery.board' }
    : { name: 'delivery.setup' });

const rider = ref(null);
const runs = ref([]);
const kpis = ref({});
const statuses = ref([]);
const loading = ref(true);
const error = autoHideRef('');

const filters = ref({ q: '', from: '', to: '', status: '' });

const filterFields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Order, customer, phone, address or zone…' },
    { key: 'from', type: 'date', label: 'From' },
    { key: 'to', type: 'date', label: 'To' },
    {
        key: 'status',
        type: 'select',
        label: 'Status',
        any: 'All statuses',
        options: statuses.value.map((s) => ({ value: s, label: DELIVERY_STATUSES[s]?.label || s })),
    },
]);

const columns = [
    { key: 'business_date', label: 'Date', sortable: true, width: 'w-32' },
    { key: 'order_number', label: 'Order', sortable: true, value: (r) => r.order_number, width: 'w-28' },
    { key: 'customer', label: 'Customer & address', sortable: true },
    { key: 'zone', label: 'Zone', sortable: true },
    { key: 'minutes_elapsed', label: 'On road', numeric: true, sortable: true, value: (r) => r.minutes_elapsed ?? -1 },
    { key: 'order_total', label: 'Order', numeric: true, sortable: true },
    { key: 'cod_amount', label: 'Cash', numeric: true, sortable: true },
    { key: 'status', label: 'Status', sortable: true },
];

const PAYMENT_META = {
    paid: { label: 'Paid', short: 'Paid', chip: 'badge-success' },
    cod: { label: 'COD · at the door', short: 'COD', chip: 'badge-warning' },
    unpaid: { label: 'Unpaid', short: 'Unpaid', chip: 'badge-outline' },
    voided: { label: 'Voided', short: 'Voided', chip: 'badge-danger' },
};
const paymentOf = (r) => PAYMENT_META[r.payment_status] || PAYMENT_META.unpaid;
const statusOf = (r) => DELIVERY_STATUSES[r.status] || DELIVERY_STATUSES.pending;

// Lateness is shown in the clock cell, exactly as the board shows it.
const isLate = (r) => r.is_late && ['assigned', 'out'].includes(r.status);

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await DeliveryApi.rider(id, {
            ...(filters.value.from ? { from: filters.value.from } : {}),
            ...(filters.value.to ? { to: filters.value.to } : {}),
            ...(filters.value.status ? { status: filters.value.status } : {}),
        });
        rider.value = res.rider;
        runs.value = res.runs;
        kpis.value = res.kpis;
        statuses.value = res.meta?.statuses || [];
        setPageTitle(res.rider?.employee?.name || res.rider?.rider || 'Rider');
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load this rider.';
    } finally {
        loading.value = false;
    }
}

// Free text is matched here rather than on the server: the window is already
// one rider's runs, so there is nothing large enough to be worth a round trip.
const visibleRuns = computed(() => {
    const query = filters.value.q.trim().toLowerCase();
    if (!query) return runs.value;

    return runs.value.filter((run) => [run.order_number, run.customer, run.phone, run.address, run.zone]
        .some((value) => String(value ?? '').toLowerCase().includes(query)));
});

const avgMinutes = computed(() => formatDuration(kpis.value.avg_minutes));
const onTime = computed(() => (kpis.value.on_time_rate == null ? 'No zone ETA to judge' : `${kpis.value.on_time_rate}% on time`));
const deliveredShare = computed(() => {
    if (!kpis.value.runs) return 'No runs in this window';

    return `${Math.round((kpis.value.delivered / kpis.value.runs) * 100)}% of ${kpis.value.runs} run(s)`;
});
</script>

<template>
    <div class="space-y-6">
        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <div v-if="loading && !rider" class="flex items-center gap-2 text-sm text-muted-foreground">
            <Loader2 class="size-4 animate-spin" /> Loading rider…
        </div>

        <template v-else-if="rider">
            <!-- Who -->
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="flex min-w-0 items-center gap-3">
                    <button class="btn-outline !w-9 shrink-0 !px-0 text-muted-foreground" @click="router.push(backRoute)">
                        <ArrowLeft class="size-4" />
                    </button>
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h1 class="text-2xl font-semibold tracking-tight">{{ rider.employee?.name || rider.rider }}</h1>
                            <span :class="rider.is_active ? 'badge-success' : 'badge-outline'">{{ rider.is_active ? 'On duty' : 'Off duty' }}</span>
                            <span v-if="rider.orders_out" class="badge-warning">{{ rider.orders_out }} on the road</span>
                        </div>
                        <p class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-muted-foreground">
                            <span class="inline-flex items-center gap-1.5"><Bike class="size-3.5" /> {{ rider.vehicle_label }}</span>
                            <span v-if="rider.phone" class="inline-flex items-center gap-1.5"><Phone class="size-3.5" /> {{ rider.phone }}</span>
                            <span v-if="rider.employee?.position">{{ rider.employee.position }}</span>
                            <span v-if="rider.branch">{{ rider.branch }}</span>
                            <span v-if="rider.since">Riding since {{ rider.since }}</span>
                        </p>
                    </div>
                </div>

                <div class="flex shrink-0 flex-wrap gap-2">
                    <button class="btn-outline !h-9" :disabled="loading" @click="load">
                        <Loader2 v-if="loading" class="size-4 animate-spin" /> Refresh
                    </button>
                    <button class="btn-outline !h-9" @click="router.push({ name: 'delivery.board', query: { rider: rider.rider_id } })">
                        <Truck class="size-4" /> Delivery board
                    </button>
                </div>
            </div>

            <KpiGrid cols="6">
                <KpiCard label="Runs" :value="kpis.runs || 0" sub="In this window" :icon="Truck" :loading="loading" />
                <KpiCard label="Delivered" :value="kpis.delivered || 0" :sub="deliveredShare" :icon="UserRoundCheck" tone="success" :loading="loading" />
                <KpiCard label="On the road" :value="kpis.on_road || 0" sub="With this rider now" :icon="CircleDotDashed" tone="brand" :loading="loading" />
                <KpiCard label="Cancelled" :value="kpis.failed || 0" sub="Run and order cancelled" :icon="XCircle" :tone="kpis.failed ? 'danger' : 'muted'" :loading="loading" />
                <KpiCard label="Avg delivery" :value="avgMinutes" :sub="onTime" :icon="Timer" tone="info" :loading="loading" />
                <KpiCard label="Cash with rider" :value="kpis.cash_with_rider || 0" money sub="Not yet in the drawer" :icon="CircleDollarSign" tone="warning" emphasise :loading="loading" />
            </KpiGrid>

            <!-- Runs -->
            <section class="space-y-3">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h2 class="font-semibold text-foreground">Deliveries</h2>
                        <p class="text-sm text-muted-foreground">{{ visibleRuns.length }} run(s) and the order behind each</p>
                    </div>
                    <span v-if="rider.cash_collected" class="inline-flex items-center gap-1.5 text-sm text-amber-600">
                        <Wallet class="size-4" /> {{ format(rider.cash_collected) }} with this rider
                    </span>
                </div>

                <FilterBar v-model="filters" :fields="filterFields" @change="load" />

                <DataTable
                    :columns="columns"
                    :rows="visibleRuns"
                    :loading="loading"
                    empty="No deliveries match these filters."
                    item-label="runs"
                >
                    <template #cell-business_date="{ row }">
                        <span class="font-medium text-foreground">{{ row.business_date || '—' }}</span>
                        <span v-if="row.dispatched_at" class="block text-xs text-muted-foreground">Out {{ row.dispatched_at.slice(11, 16) }}</span>
                    </template>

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

                    <template #cell-zone="{ row }">
                        <span v-if="row.zone">{{ row.zone }}</span>
                        <span v-else class="text-muted-foreground">No zone</span>
                        <span v-if="row.eta_minutes" class="block text-xs text-muted-foreground">{{ formatDuration(row.eta_minutes) }} target</span>
                    </template>

                    <template #cell-minutes_elapsed="{ row }">
                        <span v-if="row.minutes_elapsed === null" class="text-muted-foreground">—</span>
                        <span v-else class="font-medium" :class="isLate(row) ? 'text-destructive' : ''">
                            {{ formatDuration(row.minutes_elapsed) }}
                            <span v-if="isLate(row)" class="block text-xs font-normal">{{ formatDuration(row.minutes_elapsed - row.eta_minutes) }} over</span>
                        </span>
                    </template>

                    <template #cell-order_total="{ row }">{{ format(row.order_total) }}</template>

                    <template #cell-cod_amount="{ row }">
                        <span :class="row.cod_amount ? 'font-medium' : 'text-muted-foreground'">{{ format(row.cod_amount) }}</span>
                        <span v-if="row.settled_at" class="block text-xs text-emerald-600">Settled</span>
                    </template>

                    <template #cell-status="{ row }">
                        <span :class="statusOf(row).chip">{{ statusOf(row).label }}</span>
                        <span v-if="row.failure_reason" class="block max-w-40 truncate text-xs text-destructive" :title="row.failure_reason">{{ row.failure_reason }}</span>
                    </template>
                </DataTable>
            </section>
        </template>
    </div>
</template>
