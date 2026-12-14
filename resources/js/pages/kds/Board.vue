<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import { ensureEcho } from '@/echo';
import { KitchenApi } from '@/lib/kitchen';
import SearchableSelect from '@/components/SearchableSelect.vue';
import { RefreshCw, Play, CheckCheck, Undo2, ChefHat, Maximize2, Minimize2, Timer,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const loading = ref(true);
const error = autoHideRef('');
const busyId = ref(null);

const tenantId = ref(null);
const businessDate = ref('');
const branchName = ref('');
const stations = ref([]);
const thresholds = ref({ warn_seconds: 300, urgent_seconds: 600 });

// Tickets are held in a map keyed by id so a websocket update simply replaces the
// matching entry. The board renders only open tickets; bumped ones stay in the map
// (hidden) so a recall can bring them straight back.
const ticketsById = ref({});

// A shared ticking clock drives the ageing colours without a timer per card.
const now = ref(Date.now());
let clock = null;
const channels = ref([]);

// The header badge reflects the REAL socket, read straight from the Reverb
// (Pusher) client — not merely whether we asked to subscribe. Pusher connection
// states: initialized | connecting | connected | unavailable | failed | disconnected.
const wsState = ref('initializing');
let socketConn = null;
const wsLive = computed(() => wsState.value === 'connected');
const wsConnecting = computed(() =>
    ['initializing', 'initialized', 'connecting'].includes(wsState.value)
);
const wsLabel = computed(() => (wsLive.value ? 'Live' : wsConnecting.value ? 'Connecting…' : 'Offline'));

const openTickets = computed(() =>
    Object.values(ticketsById.value)
        .filter((t) => t.status === 'new' || t.status === 'preparing')
        .sort((a, b) => new Date(a.created_at) - new Date(b.created_at))
);
const bumpedTickets = computed(() =>
    Object.values(ticketsById.value)
        .filter((t) => t.status === 'bumped')
        .sort((a, b) => new Date(b.bumped_at) - new Date(a.bumped_at))
);

function ticketsFor(stationId, list) {
    return list.filter((t) => t.station_id === stationId);
}
function openCount(stationId) {
    return ticketsFor(stationId, openTickets.value).length;
}
function waitingCount(stationId) {
    return ticketsFor(stationId, openTickets.value).filter((t) => t.status === 'new').length;
}

/** The age of the oldest thing still open here — the number that decides focus. */
function oldestFor(stationId) {
    const list = ticketsFor(stationId, openTickets.value);

    return list.length ? elapsed(list[0]) : null;
}

// One station per screen is how a real kitchen runs, so the board can be
// narrowed to one column and left that way.
const only = ref('');
const visibleStations = computed(() =>
    only.value ? stations.value.filter((s) => String(s.id) === String(only.value)) : stations.value,
);
const stationOptions = computed(() =>
    stations.value.map((s) => ({
        value: String(s.id),
        label: s.branch ? `${s.name} · ${s.branch}` : s.name,
        hint: `${openCount(s.id)} open`,
    })),
);

const totalOpen = computed(() => openTickets.value.length);
const totalPreparing = computed(() => openTickets.value.filter((t) => t.status === 'preparing').length);
// The oldest ticket anywhere: if this is red, something is being forgotten.
const oldestOpen = computed(() => (openTickets.value.length ? elapsed(openTickets.value[0]) : null));

/* ---- Fullscreen ---------------------------------------------------------- */

// A board on the kitchen wall wants the whole screen, not a browser around it.
const fullscreen = ref(false);

function toggleFullscreen() {
    const doc = document.documentElement;
    if (!document.fullscreenElement) doc.requestFullscreen?.().catch(() => {});
    else document.exitFullscreen?.().catch(() => {});
}

// Escape leaves full screen without going through the button, so the icon is
// read off the browser rather than off what we last asked for.
function onFullscreenChange() {
    fullscreen.value = !!document.fullscreenElement;
}

onMounted(async () => {
    bindSocket();
    document.addEventListener('fullscreenchange', onFullscreenChange);
    await bootstrap();
    clock = setInterval(() => { now.value = Date.now(); }, 1000);
});
onBeforeUnmount(() => {
    if (clock) clearInterval(clock);
    document.removeEventListener('fullscreenchange', onFullscreenChange);
    unbindSocket();
    unsubscribe();
});

async function bootstrap() {
    loading.value = true;
    error.value = '';
    try {
        const board = await KitchenApi.board();
        tenantId.value = board.tenant_id;
        businessDate.value = board.business_date;
        branchName.value = board.branch || (board.branch_id === null ? 'All branches' : '');
        stations.value = board.stations;
        thresholds.value = board.thresholds;
        const map = {};
        for (const t of board.tickets) map[t.id] = t;
        ticketsById.value = map;
        resubscribe();
    } catch (e) {
        error.value = e.response?.data?.message || 'Failed to load the kitchen board.';
    } finally {
        loading.value = false;
    }
}

function upsert(ticket) {
    if (!ticket) return;
    ticketsById.value = { ...ticketsById.value, [ticket.id]: ticket };
}

// --- Live updates over Reverb (token-authorized private channels) ---
function resubscribe() {
    unsubscribe();
    ensureEcho();
    if (!window.Echo || !tenantId.value) return;
    for (const s of stations.value) {
        const name = `tenant.${tenantId.value}.station.${s.id}`;
        window.Echo.private(name)
            .listen('.ticket.created', (e) => upsert(e.ticket))
            .listen('.ticket.updated', (e) => upsert(e.ticket));
        channels.value.push(name);
    }
}
function unsubscribe() {
    if (window.Echo) {
        for (const name of channels.value) window.Echo.leave(name);
    }
    channels.value = [];
}

// Mirror the live Reverb socket state onto the header badge. If Echo never
// initialized (missing build-time VITE_REVERB_* vars), report Offline outright.
function onSocketState(states) { wsState.value = states.current; }
function bindSocket() {
    ensureEcho();
    const pusher = window.Echo?.connector?.pusher;
    if (!pusher?.connection) { wsState.value = 'unavailable'; return; }
    socketConn = pusher.connection;
    wsState.value = socketConn.state;
    socketConn.bind('state_change', onSocketState);
}
function unbindSocket() {
    if (socketConn) { socketConn.unbind('state_change', onSocketState); socketConn = null; }
}

async function act(ticket, action) {
    busyId.value = ticket.id;
    try {
        upsert(await KitchenApi[action](ticket.id));
    } catch (e) {
        error.value = e.response?.data?.message || 'Action failed.';
    } finally {
        busyId.value = null;
    }
}

// --- Ageing ---
function elapsed(ticket) {
    return Math.max(0, Math.floor((now.value - new Date(ticket.created_at).getTime()) / 1000));
}
/** How late a number of seconds is, against the board's own thresholds. */
function tierOf(seconds) {
    if (seconds >= thresholds.value.urgent_seconds) return 'urgent';
    if (seconds >= thresholds.value.warn_seconds) return 'warn';
    return 'fresh';
}
function tier(ticket) {
    return tierOf(elapsed(ticket));
}
function mmss(sec) {
    const m = Math.floor(sec / 60);
    const s = sec % 60;
    return `${m}:${String(s).padStart(2, '0')}`;
}

const cardTone = {
    fresh: 'border-border',
    warn: 'border-amber-400 ring-1 ring-amber-300/60',
    urgent: 'border-red-500 ring-2 ring-red-400/60',
};
const chipTone = {
    fresh: 'bg-muted text-muted-foreground',
    warn: 'bg-amber-100 text-amber-800',
    urgent: 'bg-red-100 text-red-700 animate-pulse',
};
// The left stripe: how late a ticket is, readable from across the kitchen.
const stripeTone = {
    fresh: 'bg-emerald-400',
    warn: 'bg-amber-400',
    urgent: 'bg-red-500',
};
const chipText = {
    fresh: 'text-foreground',
    warn: 'text-amber-600',
    urgent: 'text-destructive',
};

const ORDER_TYPES = { dine_in: 'Dine-in', takeaway: 'Takeaway', delivery: 'Delivery', self_order: 'Self-order' };
const orderTypeLabel = (t) => ORDER_TYPES[t] || t || '—';
const halfLabel = (halves) => (halves || []).map((h) => `½ ${h.name}`).join(' / ');
</script>

<template>
    <div class="flex h-[calc(100vh-8rem)] flex-col">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
            <div class="min-w-0">
                <h1 class="flex items-center gap-2 text-2xl font-semibold tracking-tight">
                    <ChefHat class="size-6 text-primary" /> Kitchen display
                </h1>
                <p class="text-sm text-muted-foreground">
                    <span v-if="branchName">{{ branchName }} <span class="mx-1">·</span></span>
                    Business day {{ businessDate || '—' }}
                    <span class="mx-1">·</span>
                    <span class="inline-flex items-center gap-1">
                        <span class="size-2 rounded-full" :class="wsLive ? 'bg-emerald-500' : wsConnecting ? 'bg-amber-400 animate-pulse' : 'bg-red-500'"></span>
                        {{ wsLabel }}
                    </span>
                </p>
            </div>

            <!-- The state of the pass in one line. Cards would only push the
                 tickets themselves further down the screen. -->
            <div class="flex flex-wrap items-center gap-2">
                <div v-if="!loading && stations.length" class="mr-1 flex items-center gap-3 rounded-lg border bg-card px-3 py-1.5 text-sm">
                    <span><span class="font-semibold tabular-nums">{{ totalOpen }}</span> <span class="text-muted-foreground">open</span></span>
                    <span class="h-4 w-px bg-border"></span>
                    <span><span class="font-semibold tabular-nums">{{ totalPreparing }}</span> <span class="text-muted-foreground">preparing</span></span>
                    <span class="h-4 w-px bg-border"></span>
                    <span class="inline-flex items-center gap-1.5">
                        <Timer class="size-3.5 text-muted-foreground" />
                        <span class="font-semibold tabular-nums" :class="oldestOpen === null ? 'text-muted-foreground' : chipText[tierOf(oldestOpen)]">
                            {{ oldestOpen === null ? '—' : mmss(oldestOpen) }}
                        </span>
                        <span class="text-muted-foreground">oldest</span>
                    </span>
                </div>

                <SearchableSelect
                    v-if="stations.length > 1"
                    v-model="only"
                    class="w-44"
                    :options="stationOptions"
                    any-label="All stations"
                    placeholder="All stations"
                />

                <button class="btn-outline !h-9 !w-9 !px-0" :title="fullscreen ? 'Leave full screen' : 'Full screen'" @click="toggleFullscreen">
                    <Minimize2 v-if="fullscreen" class="size-4" />
                    <Maximize2 v-else class="size-4" />
                </button>

                <button class="btn-outline !h-9" :disabled="loading" @click="bootstrap">
                    <RefreshCw class="size-4" :class="loading ? 'animate-spin' : ''" /> Refresh
                </button>
            </div>
        </div>

        <p v-if="error" class="mb-2 rounded-lg bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ error }}</p>
        <p v-if="loading" class="text-muted-foreground">Loading board…</p>
        <div v-else-if="!stations.length" class="rounded-xl border border-dashed p-10 text-center">
            <ChefHat class="mx-auto size-8 text-muted-foreground" />
            <p class="mt-3 font-medium text-foreground">No stations yet</p>
            <p class="mt-1 text-sm text-muted-foreground">
                A ticket has to land somewhere. Create a station and route menu items to it.
            </p>
            <router-link class="btn-primary mt-4" :to="{ name: 'kds.stations' }">Set up stations</router-link>
        </div>

        <template v-else>
        <!-- On a phone one station fills the screen; a swipe moves a whole
             column at a time, and the hint says there are more. -->
        <p v-if="!only && visibleStations.length > 1" class="mb-2 text-xs text-muted-foreground sm:hidden">
            {{ visibleStations.length }} stations — swipe sideways for the next one.
        </p>
        <div class="flex min-h-0 flex-1 snap-x snap-mandatory gap-4 overflow-x-auto pb-2 sm:snap-none">
            <section
                v-for="s in visibleStations" :key="s.id"
                class="flex shrink-0 snap-start flex-col overflow-hidden rounded-xl border bg-muted/30 shadow-sm"
                :class="only ? 'w-full' : 'w-[85vw] sm:w-80'">
                <!-- Station header: its colour is the band across the top, so a
                     column is identifiable from the far side of the kitchen. -->
                <div class="h-1.5 w-full" :style="{ backgroundColor: s.color || '#5B4FCF' }"></div>
                <div class="flex items-center justify-between gap-2 border-b bg-card px-3 py-2">
                    <div class="min-w-0">
                        <div class="truncate font-semibold">{{ s.name }}</div>
                        <div class="text-xs text-muted-foreground">
                            <template v-if="openCount(s.id)">
                                {{ waitingCount(s.id) }} waiting · {{ openCount(s.id) - waitingCount(s.id) }} preparing
                            </template>
                            <template v-else>All clear</template>
                        </div>
                    </div>
                    <span
                        v-if="oldestFor(s.id) !== null"
                        class="rounded-md px-2 py-1 text-sm font-semibold tabular-nums"
                        :class="chipTone[tierOf(oldestFor(s.id))]"
                    >
                        {{ mmss(oldestFor(s.id)) }}
                    </span>
                </div>

                <!-- Open tickets. Narrowed to one station, the column has the
                     whole width, so the cards tile instead of stretching. -->
                <div
                    class="flex-1 overflow-y-auto p-3"
                    :class="only ? 'grid content-start gap-3 sm:grid-cols-2 xl:grid-cols-3' : 'space-y-3'"
                >
                    <p v-if="!openCount(s.id)" class="py-8 text-center text-sm text-muted-foreground" :class="only ? 'col-span-full' : ''">
                        No open tickets.
                    </p>

                    <article
                        v-for="t in ticketsFor(s.id, openTickets)" :key="t.id"
                        class="relative overflow-hidden rounded-xl border-2 bg-card p-3 pl-4 shadow-sm" :class="cardTone[tier(t)]">
                        <span class="absolute inset-y-0 left-0 w-1.5" :class="stripeTone[tier(t)]"></span>
                        <header class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="flex items-center gap-2">
                                    <span class="text-lg font-bold leading-none">#{{ t.order_number ?? '—' }}</span>
                                    <span v-if="t.round > 1" class="badge !bg-primary/10 !text-primary">R{{ t.round }}</span>
                                    <span v-if="t.status === 'preparing'" class="badge badge-success">On</span>
                                </div>
                                <div class="mt-1 truncate text-xs text-muted-foreground">
                                    {{ orderTypeLabel(t.order_type) }}<template v-if="t.table_label"> · Table {{ t.table_label }}</template>
                                </div>
                            </div>
                            <span class="rounded-md px-2 py-1 text-base font-bold tabular-nums" :class="chipTone[tier(t)]">{{ mmss(elapsed(t)) }}</span>
                        </header>

                        <ul class="mt-2.5 space-y-2">
                            <li v-for="it in t.items" :key="it.id" class="border-t pt-2 first:border-0 first:pt-0"
                                :class="it.status === 'voided' ? 'opacity-60' : ''"
                            >
                                <div class="flex items-start gap-2">
                                    <span class="mt-px inline-flex h-5 min-w-5 items-center justify-center rounded bg-primary/10 px-1 text-xs font-bold text-primary tabular-nums">
                                        {{ it.quantity }}
                                    </span>
                                    <div class="min-w-0 flex-1" :class="it.status === 'voided' ? 'line-through' : ''">
                                        <div class="text-sm font-semibold leading-tight">
                                            {{ it.name }}
                                            <!-- Voided at the till after it was sent: shown, not hidden, so the
                                                 station sees it was taken off rather than wondering where it went. -->
                                            <span
                                                v-if="it.status === 'voided'"
                                                class="ml-1 inline-block rounded bg-destructive/10 px-1.5 py-0.5 text-[10px] font-bold uppercase tracking-wide text-destructive no-underline"
                                            >Voided</span>
                                        </div>
                                        <div v-if="it.is_half_and_half" class="mt-1 inline-block rounded bg-primary/10 px-1.5 py-0.5 text-xs font-semibold text-primary">
                                            {{ halfLabel(it.halves) }}
                                        </div>
                                        <div v-for="(m, mi) in it.modifiers" :key="mi" class="text-xs font-medium text-foreground/80">
                                            + <template v-if="m.quantity > 1">{{ m.quantity }}× </template>{{ m.name }}
                                        </div>
                                        <div v-if="it.notes" class="text-xs italic text-amber-700">“{{ it.notes }}”</div>
                                    </div>
                                </div>
                            </li>
                        </ul>

                        <p v-if="t.notes" class="mt-2 rounded bg-amber-50 px-2 py-1 text-xs text-amber-800">{{ t.notes }}</p>

                        <footer class="mt-3 flex gap-2">
                            <button
                                v-if="t.status === 'new'"
                                class="btn-outline !h-9 flex-1" :disabled="busyId === t.id"
                                @click="act(t, 'start')">
                                <Play class="size-4" /> Start
                            </button>
                            <span v-else class="flex flex-1 items-center justify-center rounded-lg bg-emerald-50 text-sm font-medium text-emerald-700">Preparing</span>
                            <button
                                class="btn-primary !h-9 flex-1" :disabled="busyId === t.id"
                                @click="act(t, 'bump')">
                                <CheckCheck class="size-4" /> Bump
                            </button>
                        </footer>
                    </article>
                </div>

                <!-- Recently bumped (recall) -->
                <div v-if="ticketsFor(s.id, bumpedTickets).length" class="border-t p-2">
                    <p class="mb-1 px-1 text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Recently bumped</p>
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="t in ticketsFor(s.id, bumpedTickets).slice(0, 6)" :key="t.id"
                            class="btn-ghost !h-7 gap-1 rounded-lg border !px-2 !text-xs" :disabled="busyId === t.id"
                            @click="act(t, 'recall')">
                            <Undo2 class="size-3.5" /> #{{ t.order_number ?? '—' }}
                        </button>
                    </div>
                </div>
            </section>
        </div>
        </template>
    </div>
</template>
