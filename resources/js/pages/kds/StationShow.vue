<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { KitchenApi } from '@/lib/kitchen';
import DataTable from '@/components/DataTable.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import {
    ArrowLeft, Pencil, Network, Printer, Loader2, UtensilsCrossed,
    AlertTriangle, ClipboardList, Timer,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * One station in full: what routes here, and what it has worked.
 *
 * An item routed to more than one station is fired to the DEFAULT station
 * instead — one plate is one job — so those are called out rather than left
 * to look like they will be cooked here.
 */
const route = useRoute();
const router = useRouter();

const station = ref(null);
const loading = ref(true);
const error = autoHideRef('');

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        station.value = await KitchenApi.station(route.params.id);
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load that station.';
    } finally {
        loading.value = false;
    }
}

const kpis = computed(() => station.value?.kpis ?? null);

const itemColumns = [
    { key: 'name', label: 'Item', sortable: true },
    { key: 'category', label: 'Category', muted: true, sortable: true },
    { key: 'other_stations', label: 'Also routed to' },
    { key: 'is_active', label: 'Status' },
];

const ticketColumns = [
    { key: 'id', label: 'Ticket', sortable: true },
    { key: 'order_number', label: 'Order', sortable: true },
    { key: 'created_at', label: 'Fired', muted: true, sortable: true },
    { key: 'bumped_at', label: 'Bumped', muted: true, sortable: true },
    { key: 'prep_seconds', label: 'Prep time', align: 'right', numeric: true, sortable: true },
    { key: 'status', label: 'Status' },
];

function dur(sec) {
    if (sec === null || sec === undefined) return '—';
    const m = Math.floor(sec / 60);
    const s = sec % 60;

    return m ? `${m}m ${String(s).padStart(2, '0')}s` : `${s}s`;
}

// The same thresholds the board ages tickets by, so a slow one reads the same.
function durTone(sec) {
    if (sec === null || sec === undefined) return 'text-muted-foreground';
    if (sec >= 600) return 'font-semibold text-destructive';
    if (sec >= 300) return 'font-semibold text-amber-600';

    return 'font-medium text-foreground';
}

const clock = (stamp) => (stamp || '').slice(11, 16) || '—';
const day = (stamp) => (stamp || '').slice(0, 10);

const STATUS_BADGE = { bumped: 'badge-success', cancelled: 'badge-danger', preparing: 'badge-outline', new: 'badge-warning' };
const STATUS_LABEL = { bumped: 'Done', cancelled: 'Cancelled', preparing: 'Preparing', new: 'Waiting' };

function backToList() {
    router.push({ name: 'kds.stations' });
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
            <div class="flex min-w-0 items-center gap-3">
                <button class="btn-outline !w-9 !px-0" @click="backToList"><ArrowLeft class="size-4" /></button>
                <div class="min-w-0">
                    <h1 class="flex flex-wrap items-center gap-2 text-2xl font-semibold tracking-tight">
                        <span
                            v-if="station"
                            class="size-3.5 shrink-0 rounded-full"
                            :style="{ backgroundColor: station.color || '#5B4FCF' }"
                        ></span>
                        {{ station?.name || 'Station' }}
                        <span v-if="station?.is_default" class="badge badge-outline">Default</span>
                        <span v-if="station && !station.is_active" class="badge badge-warning">Inactive</span>
                        <span v-if="station?.branch" class="badge badge-outline">{{ station.branch }}</span>
                    </h1>
                    <p v-if="station" class="text-sm text-muted-foreground">
                        <code v-if="station.code" class="rounded bg-muted px-1.5 py-0.5 font-mono text-xs">{{ station.code }}</code>
                        <span v-if="station.code"> · </span>
                        <span v-if="station.printer_target" class="inline-flex items-center gap-1">
                            <Printer class="size-3.5" /> {{ station.printer_target }}
                        </span>
                        <span v-else>Screen only</span>
                    </p>
                </div>
            </div>

            <div v-if="station" class="flex shrink-0 items-center gap-2">
                <router-link class="btn-outline" :to="{ name: 'kds.board' }">Open the board</router-link>
                <router-link class="btn-primary" :to="{ name: 'kds.stations', query: { edit: station.id } }">
                    <Pencil class="size-4" /> Edit
                </router-link>
            </div>
        </div>

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <div v-if="loading" class="flex items-center gap-2 py-10 text-sm text-muted-foreground">
            <Loader2 class="size-4 animate-spin" /> Loading this station…
        </div>

        <template v-else-if="station">
            <KpiGrid :cols="4">
                <KpiCard
                    label="Items routed here"
                    :value="kpis.items_routed"
                    tone="brand"
                    :icon="UtensilsCrossed"
                    :sub="station.is_default ? 'plus anything routed nowhere' : 'sent to this screen'"
                />
                <KpiCard
                    label="Open now"
                    :value="kpis.open_now"
                    :tone="kpis.open_now ? 'warning' : 'muted'"
                    :icon="ClipboardList"
                    sub="waiting or being prepared"
                />
                <KpiCard
                    label="Tickets worked"
                    :value="kpis.tickets_total"
                    tone="info"
                    :icon="Network"
                    sub="since this station opened"
                />
                <KpiCard
                    label="Recent average"
                    :value="dur(kpis.recent_avg_seconds)"
                    tone="success"
                    :icon="Timer"
                    sub="over the last 20 tickets"
                />
            </KpiGrid>

            <p
                v-if="kpis.ambiguous_items"
                class="mb-4 flex items-start gap-2 rounded-lg border border-amber-300/60 bg-amber-50 px-4 py-2.5 text-sm text-amber-800"
            >
                <AlertTriangle class="mt-0.5 size-4 shrink-0" />
                <span>
                    {{ kpis.ambiguous_items }} item(s) here are also routed to another station. One plate is one
                    job, so those fire to the <strong>default</strong> station instead of appearing on two screens.
                </span>
            </p>

            <div class="grid gap-6 lg:grid-cols-2">
                <div>
                    <div class="mb-3">
                        <h2 class="font-semibold text-foreground">What this station makes</h2>
                        <p class="text-sm text-muted-foreground">The menu items routed to this screen</p>
                    </div>

                    <DataTable
                        :columns="itemColumns"
                        :rows="station.menu_items"
                        item-label="items"
                        :empty="station.is_default
                            ? 'Nothing is routed here by name — as the default station it still catches everything else.'
                            : 'Nothing is routed here, so this screen stays empty during service.'"
                    >
                        <template #cell-name="{ row: i }">
                            <div class="font-medium text-foreground">{{ i.name }}</div>
                            <code v-if="i.sku" class="rounded bg-muted px-1.5 py-0.5 font-mono text-xs text-muted-foreground">{{ i.sku }}</code>
                        </template>

                        <template #cell-category="{ row: i }">
                            <span :class="i.category ? '' : 'text-muted-foreground'">{{ i.category || 'Uncategorised' }}</span>
                        </template>

                        <template #cell-other_stations="{ row: i }">
                            <span v-if="!i.other_stations.length" class="text-muted-foreground">—</span>
                            <span v-else class="badge badge-warning">{{ i.other_stations.join(', ') }}</span>
                        </template>

                        <template #cell-is_active="{ row: i }">
                            <span class="badge" :class="i.is_active ? 'badge-success' : 'badge-outline'">
                                {{ i.is_active ? 'Active' : 'Inactive' }}
                            </span>
                        </template>
                    </DataTable>
                </div>

                <div>
                    <div class="mb-3">
                        <h2 class="font-semibold text-foreground">Recent tickets</h2>
                        <p class="text-sm text-muted-foreground">The last 20 this station was sent</p>
                    </div>

                    <DataTable
                        :columns="ticketColumns"
                        :rows="station.recent_tickets"
                        item-label="tickets"
                        empty="This station has not worked a ticket yet."
                    >
                        <template #cell-id="{ row: t }">
                            <span class="font-medium text-foreground">#{{ t.id }}</span>
                            <span v-if="t.round > 1" class="badge ml-1 !bg-primary/10 !text-primary">R{{ t.round }}</span>
                        </template>

                        <template #cell-order_number="{ row: t }">
                            #{{ t.order_number ?? '—' }}
                            <span v-if="t.table_label" class="text-muted-foreground"> · {{ t.table_label }}</span>
                        </template>

                        <template #cell-created_at="{ row: t }">
                            {{ clock(t.created_at) }}
                            <span class="block text-xs text-muted-foreground">{{ day(t.created_at) }}</span>
                        </template>

                        <template #cell-bumped_at="{ row: t }">{{ clock(t.bumped_at) }}</template>

                        <template #cell-prep_seconds="{ row: t }">
                            <span :class="durTone(t.prep_seconds)">{{ dur(t.prep_seconds) }}</span>
                        </template>

                        <template #cell-status="{ row: t }">
                            <span :class="STATUS_BADGE[t.status] || 'badge-outline'">{{ STATUS_LABEL[t.status] || t.status }}</span>
                        </template>
                    </DataTable>
                </div>
            </div>
        </template>
    </div>
</template>
