<script setup>
import { useAuthStore } from '@/stores/auth';
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import { useRouter } from 'vue-router';
import { TablesApi, TABLE_STATUSES } from '@/lib/tables';
import { useMoney } from '@/composables/useMoney';
import ReasonDialog from '@/components/ReasonDialog.vue';
import NumberInput from '@/components/NumberInput.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import {
    Users,
    Move,
    Save,
    Plus,
    RotateCcw,
    Loader2,
    ShoppingCart,
    LogOut,
    ArrowRightLeft,
    Merge,
    X,
    CheckCircle2,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';
const auth = useAuthStore();

const { format } = useMoney();
const router = useRouter();

const floors = ref([]);
const activeFloor = ref('');
const tables = ref([]);
const meta = ref({ free: 0, occupied: 0, branch: 'All branches' });
const loading = ref(true);
const error = autoHideRef('');
// Failures inside a dialog are shown in that dialog, not on the page behind it.
const dialogError = autoHideRef('');
const mergeError = autoHideRef('');
const notice = autoHideRef('');

const statusOf = (t) => TABLE_STATUSES[t.status] || TABLE_STATUSES.free;
const floorOptions = computed(() => floors.value.map((floor) => ({
    value: floor.id,
    label: floor.branch && floor.branch !== 'Shared' ? `${floor.name} · ${floor.branch}` : floor.name,
})));

onMounted(async () => {
    // The floor list and the plan are fetched together rather than one after
    // the other. With a single floor (the usual case) the unfiltered plan IS
    // that floor's plan, so the page is ready after one round trip; only a
    // multi-floor restaurant pays for a second, floor-scoped request.
    loading.value = true;
    try {
        const [floorList, plan] = await Promise.all([
            TablesApi.floors({ active_only: 1 }),
            TablesApi.plan({}),
        ]);
        floors.value = floorList;
        if (floors.value.length) activeFloor.value = floors.value[0].id;

        if (floors.value.length > 1) {
            await load();
            return;
        }

        tables.value = plan.data;
        meta.value = plan.meta ?? meta.value;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the floor plan.';
    } finally {
        loading.value = false;
    }
});

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await TablesApi.plan(activeFloor.value ? { floor_id: activeFloor.value } : {});
        tables.value = res.data;
        meta.value = res.meta ?? meta.value;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the floor plan.';
    } finally {
        loading.value = false;
    }
}

/* ---- Layout editing ------------------------------------------------------
 * Positions are percentages of the plan area, so a layout dragged out on one
 * screen sits in the same place on any other. Dragging is only enabled in edit
 * mode, otherwise a tap on a table is the waiter opening it.
 */
const editing = ref(false);
const dirty = ref(false);
const savingLayout = ref(false);
const plan = ref(null);
let dragging = null;

/*
 * Two tables must never sit on the same spot, or the one underneath cannot be
 * seen or tapped. A tile is about 13% of the plan wide and 19% tall, so
 * anything closer than that overlaps. The same 6 x 4 grid the server uses
 * for new tables supplies free places.
 */
const TILE_W = 13;
const TILE_H = 19;
const GRID = [6, 30, 54, 78].flatMap((y) => [4, 20, 36, 52, 68, 84].map((x) => ({ x, y })));
const overlaps = (a, b) => Math.abs(a.x - b.x) < TILE_W && Math.abs(a.y - b.y) < TILE_H;

/** The free grid place nearest to (x, y), given the tables already placed. */
function nearestFreeSpot(x, y, placed) {
    const free = GRID.filter((spot) => !placed.some((t) => overlaps(t, spot)));
    if (!free.length) return { x, y };

    return free.reduce((best, spot) =>
        Math.hypot(spot.x - x, spot.y - y) < Math.hypot(best.x - x, best.y - y) ? spot : best,
    );
}

/*
 * Where each table is DRAWN. While editing, exactly where it is (so dragging
 * follows the mouse). Otherwise a table saved on top of another — data from
 * before tables were spread out — is shown at the nearest free place, so
 * every table is visible and tappable. Nothing is saved by this.
 */
const shown = computed(() => {
    if (editing.value) return tables.value.map((t) => ({ table: t, x: t.x, y: t.y }));

    const placed = [];

    return [...tables.value]
        .sort((a, b) => a.id - b.id)
        .map((t) => {
            let at = { x: Number(t.x), y: Number(t.y) };
            if (placed.some((p) => overlaps(p, at))) at = nearestFreeSpot(at.x, at.y, placed);
            placed.push(at);

            return { table: t, x: at.x, y: at.y };
        });
});

function startDrag(table, event) {
    if (!editing.value) return;
    event.preventDefault();
    dragging = { id: table.id };
    window.addEventListener('mousemove', onDrag);
    window.addEventListener('mouseup', endDrag);
}

function onDrag(event) {
    if (!dragging || !plan.value) return;
    const rect = plan.value.getBoundingClientRect();
    const table = tables.value.find((t) => t.id === dragging.id);
    if (!table) return;

    // Clamp so a table can never be dragged off the plan.
    table.x = Math.min(96, Math.max(0, ((event.clientX - rect.left) / rect.width) * 100));
    table.y = Math.min(92, Math.max(0, ((event.clientY - rect.top) / rect.height) * 100));
    dirty.value = true;
}

function endDrag() {
    const dropped = dragging && tables.value.find((t) => t.id === dragging.id);
    if (dropped) {
        const others = tables.value.filter((t) => t.id !== dropped.id);
        if (others.some((t) => overlaps(t, dropped))) {
            Object.assign(dropped, nearestFreeSpot(dropped.x, dropped.y, others));
        }
    }
    dragging = null;
    window.removeEventListener('mousemove', onDrag);
    window.removeEventListener('mouseup', endDrag);
}

onBeforeUnmount(endDrag);

/* ---- Keeping the plan honest ---------------------------------------------
 * Bills are paid at the till, not here, so the plan has to look again on
 * its own: every 15s while the tab is visible, and the moment it comes back
 * into view. Never mid-edit — a refresh would throw away dragged positions.
 */
let refreshTimer = null;

async function refreshQuietly() {
    if (document.hidden || editing.value || dirty.value || loading.value) return;
    try {
        const res = await TablesApi.plan(activeFloor.value ? { floor_id: activeFloor.value } : {});
        tables.value = res.data;
        meta.value = res.meta ?? meta.value;
        // The open panel follows the table it is showing.
        if (selected.value) selected.value = tables.value.find((t) => t.id === selected.value.id) ?? null;
    } catch (_) {
        // Keep what is on screen; the next tick tries again.
    }
}

function onVisible() {
    if (!document.hidden) refreshQuietly();
}

onMounted(() => {
    refreshTimer = setInterval(refreshQuietly, 15000);
    document.addEventListener('visibilitychange', onVisible);
});
onBeforeUnmount(() => {
    clearInterval(refreshTimer);
    document.removeEventListener('visibilitychange', onVisible);
});

async function saveLayout() {
    savingLayout.value = true;
    try {
        await TablesApi.savePositions(
            tables.value.map((t) => ({ id: t.id, x: Math.round(t.x * 100) / 100, y: Math.round(t.y * 100) / 100 }))
        );
        dirty.value = false;
        editing.value = false;
        notice.value = 'Layout saved.';
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not save the layout.';
    } finally {
        savingLayout.value = false;
    }
}

/* ---- Table actions ------------------------------------------------------ */
const selected = ref(null);
const busy = ref(false);

function openTable(table) {
    if (editing.value) return;
    selected.value = table;
    dialogError.value = '';
    notice.value = '';
}

const seatForm = ref({ covers: 2, notes: '' });

async function seat() {
    busy.value = true;
    dialogError.value = '';
    try {
        await TablesApi.seat({
            dining_table_id: selected.value.id,
            covers: Number(seatForm.value.covers) || 1,
            notes: seatForm.value.notes || null,
        });
        seatForm.value = { covers: 2, notes: '' };
        selected.value = null;
        await load();
    } catch (e) {
        dialogError.value = e.response?.data?.message || 'Could not seat that table.';
    } finally {
        busy.value = false;
    }
}

/** Take the order for this table at the till. */
function takeOrder(table) {
    router.push({ name: 'pos.register', query: { table_session: table.session.id } });
}

async function closeVisit(table) {
    busy.value = true;
    dialogError.value = '';
    try {
        await TablesApi.closeSession(table.session.id);
        selected.value = null;
        await load();
    } catch (e) {
        dialogError.value = e.response?.data?.message || 'Could not close that table.';
    } finally {
        busy.value = false;
    }
}

/* ---- Merge -------------------------------------------------------------- */
const mergeDialog = ref({ open: false, from: null, into: '' });

const mergeTargets = computed(() =>
    tables.value.filter((t) => t.session && t.id !== mergeDialog.value.from?.id)
);

function askMerge(table) {
    mergeError.value = '';
    mergeDialog.value = { open: true, from: table, into: '' };
}

async function doMerge() {
    busy.value = true;
    mergeError.value = '';
    try {
        const target = tables.value.find((t) => t.id === Number(mergeDialog.value.into));
        await TablesApi.merge(mergeDialog.value.from.session.id, { into_session_id: target.session.id });
        mergeDialog.value.open = false;
        selected.value = null;
        await load();
    } catch (e) {
        mergeError.value = e.response?.data?.message || 'Could not merge those tables.';
    } finally {
        busy.value = false;
    }
}

/* ---- Transfers (approval-gated) ----------------------------------------- */
const transfer = ref({ open: false, kind: null, sessionId: null, targetId: '' });
const approval = ref({ open: false, action: '', busy: false, error: '' });

const freeTables = computed(() => tables.value.filter((t) => !t.session));

const mergeOptions = computed(() =>
    mergeTargets.value.map((t) => ({ value: t.id, label: `Table ${t.number}`, hint: `${t.session.covers} covers` })),
);
const freeTableOptions = computed(() =>
    freeTables.value.map((t) => ({ value: t.id, label: `Table ${t.number}`, hint: `seats ${t.seats}` })),
);

function askTransferTable(table) {
    transfer.value = { open: true, kind: 'table', sessionId: table.session.id, targetId: '' };
}

function beginApproval() {
    transfer.value.open = false;
    approval.value = {
        open: true,
        action: transfer.value.kind === 'table' ? 'Transfer table' : 'Transfer waiter',
        busy: false,
        error: '',
    };
}

async function onConfirm({ reason }) {
    approval.value.busy = true;
    approval.value.error = '';
    try {
        if (transfer.value.kind === 'table') {
            await TablesApi.transferTable(transfer.value.sessionId, {
                dining_table_id: Number(transfer.value.targetId),
                reason,
            });
        }
        approval.value.open = false;
        selected.value = null;
        await load();
    } catch (e) {
        approval.value.error =
            e.response?.data?.errors?.reason?.[0] || e.response?.data?.message || 'Transfer failed.';
    } finally {
        approval.value.busy = false;
    }
}
</script>

<template>
    <div class="space-y-4">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Floor plan</h1>
                <p class="text-sm text-muted-foreground">
                    {{ meta.branch || 'All branches' }} · Seat guests, take the order, then settle and free the table
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <SearchableSelect v-model="activeFloor" class="w-44" :options="floorOptions" :clearable="false" @update:model-value="load" />
                <button v-if="!editing && auth.can('tables.manage.arrange')" class="btn-outline !h-9" @click="editing = true">
                    <Move class="size-4" /> Edit layout
                </button>
                <template v-else-if="editing">
                    <button class="btn-primary !h-9" :disabled="savingLayout || !dirty" @click="saveLayout">
                        <Loader2 v-if="savingLayout" class="size-4 animate-spin" /><Save v-else class="size-4" />
                        Save layout
                    </button>
                    <button class="btn-ghost !h-9" @click="editing = false; dirty = false; load()">
                        <RotateCcw class="size-4" /> Cancel
                    </button>
                </template>
                <router-link v-if="auth.can('tables.manage.view')" class="btn-outline !h-9" :to="{ name: 'tables.manage' }">
                    <Plus class="size-4" /> Tables
                </router-link>
            </div>
        </div>

        <p v-if="notice" class="rounded-lg border border-primary/30 bg-primary/5 px-4 py-2.5 text-sm text-primary">{{ notice }}</p>
        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <KpiGrid :cols="3">
            <KpiCard label="Free tables" :value="meta.free" sub="Ready to seat" :icon="Users" tone="success" :loading="loading" />
            <KpiCard label="Occupied" :value="meta.occupied" sub="Guests currently seated" :icon="ShoppingCart" tone="warning" :loading="loading" />
            <KpiCard label="This floor" :value="tables.length" sub="Tables in the layout" :icon="Move" tone="primary" :loading="loading" />
        </KpiGrid>

        <!-- Status legend -->
        <div class="flex flex-wrap items-center gap-x-5 gap-y-2 rounded-xl border bg-card px-4 py-3 text-sm shadow-sm">
            <span v-for="(s, key) in TABLE_STATUSES" :key="key" class="flex items-center gap-1.5">
                <span class="size-2.5 rounded-full" :class="s.dot"></span>
                <span class="text-muted-foreground">{{ s.label }}</span>
            </span>
            <span class="ml-auto text-muted-foreground">
                {{ meta.free }} free · {{ meta.occupied }} occupied
            </span>
        </div>

        <div v-if="loading" class="relative h-[36rem] w-full overflow-hidden rounded-2xl border bg-[radial-gradient(circle_at_1px_1px,hsl(var(--border))_1px,transparent_0)] bg-[size:24px_24px] bg-muted/40 shadow-[0_12px_32px_-18px_rgba(15,23,42,.45)]">
            <div class="absolute inset-x-0 top-0 flex items-center justify-between border-b bg-card/90 px-5 py-3 backdrop-blur">
                <div class="space-y-1.5">
                    <div class="h-4 w-32 animate-pulse rounded bg-muted"></div>
                    <div class="h-3 w-56 animate-pulse rounded bg-muted"></div>
                </div>
                <div class="h-6 w-20 animate-pulse rounded-full bg-muted"></div>
            </div>
            <div class="grid grid-cols-2 gap-6 p-16 sm:grid-cols-3">
                <div v-for="n in 6" :key="n" class="h-24 animate-pulse rounded-xl bg-muted"></div>
            </div>
        </div>

        <!-- The plan. Tables are absolutely positioned by percentage. -->
        <!-- On a phone the plan keeps its desktop proportions and scrolls
             sideways: squeezing it to the screen made the fixed-size tiles
             overlap each other. -->
        <div v-else class="overflow-x-auto rounded-2xl">
        <div
            class="relative h-[36rem] w-full min-w-[48rem] overflow-hidden rounded-2xl border bg-[radial-gradient(circle_at_1px_1px,hsl(var(--border))_1px,transparent_0)] bg-[size:24px_24px] bg-muted/40 shadow-[0_12px_32px_-18px_rgba(15,23,42,.45)]"
            :class="editing ? 'cursor-move ring-2 ring-primary/30' : ''"
        >
            <div class="absolute inset-x-0 top-0 flex items-center justify-between border-b bg-card/90 px-5 py-3 backdrop-blur">
                <div>
                    <p class="text-sm font-semibold text-foreground">{{ floors.find((floor) => floor.id === activeFloor)?.name || 'Floor layout' }}</p>
                    <p class="text-xs text-muted-foreground">{{ editing ? 'Drag tables into place, then save the layout.' : 'Select a table to seat guests or manage its visit.' }}</p>
                </div>
                <span class="rounded-full border bg-muted px-3 py-1 text-xs font-medium text-muted-foreground">{{ tables.length }} tables</span>
            </div>
            <p v-if="!tables.length" class="absolute inset-0 flex items-center justify-center text-muted-foreground">
                No tables on this floor yet.
            </p>

            <!-- Tables are placed in the area BELOW the header strip, so a
                 table near the top never covers the floor name. -->
            <div ref="plan" class="absolute inset-x-0 bottom-0 top-16">
            <button
                v-for="{ table: t, x, y } in shown"
                :key="t.id"
                class="absolute flex w-24 flex-col items-center justify-center gap-0.5 border-2 bg-card p-2 text-center shadow-md transition duration-200 hover:-translate-y-0.5 hover:shadow-lg"
                :class="[
                    t.shape === 'round' ? 'rounded-full h-24' : 'rounded-xl h-20',
                    statusOf(t).chip,
                    selected?.id === t.id ? 'ring-2 ring-primary ring-offset-2' : '',
                ]"
                :style="{ left: x + '%', top: y + '%' }"
                @mousedown="startDrag(t, $event)"
                @click="openTable(t)"
            >
                <span class="text-sm font-semibold">{{ t.number }}</span>
                <span class="flex items-center gap-1 text-[11px] opacity-80">
                    <Users class="size-3" /> {{ t.session ? t.session.covers : t.seats }}
                </span>
                <span v-if="t.session?.paid_up" class="flex items-center gap-0.5 text-[11px] font-semibold">
                    <CheckCircle2 class="size-3" /> Paid
                </span>
                <span v-else-if="t.session" class="text-[11px] font-medium">{{ t.session.minutes }}m</span>
            </button>
            </div>
        </div>
        </div>

        <!-- Selected table -->
        <teleport to="body">
            <div v-if="selected" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="selected = null"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto">
                    <div class="flex items-start justify-between">
                        <div>
                            <h2 class="text-lg font-semibold text-foreground">Table {{ selected.number }}</h2>
                            <p class="mt-0.5 text-sm text-muted-foreground">
                                {{ selected.branch || 'Shared' }} · {{ selected.floor }} · seats {{ selected.seats }} ·
                                <span :class="statusOf(selected).chip" class="badge">{{ statusOf(selected).label }}</span>
                            </p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="selected = null"><X class="size-4" /></button>
                    </div>

                    <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>

                    <!-- Free: seat guests -->
                    <div v-if="!selected.session" class="mt-4 space-y-3">
                        <div>
                            <label class="label">Covers (people)</label>
                            <NumberInput v-model="seatForm.covers" min="1" max="99" step="1" />
                        </div>
                        <div>
                            <label class="label">Notes</label>
                            <input v-model="seatForm.notes" class="input" placeholder="Window seat, birthday…" />
                        </div>
                        <button class="btn-primary w-full justify-center" :disabled="busy" @click="seat">
                            <Users class="size-4" /> {{ busy ? 'Seating…' : 'Seat guests' }}
                        </button>
                    </div>

                    <!-- Occupied: the rest of the waiter flow -->
                    <div v-else class="mt-4 space-y-3">
                        <div class="rounded-lg border bg-muted/40 p-3 text-sm">
                            <div class="flex justify-between"><span class="text-muted-foreground">Waiter</span><span>{{ selected.session.waiter || '—' }}</span></div>
                            <div class="flex justify-between"><span class="text-muted-foreground">Covers</span><span>{{ selected.session.covers }}</span></div>
                            <div class="flex justify-between"><span class="text-muted-foreground">Seated for</span><span>{{ selected.session.minutes }} min</span></div>
                            <div class="flex justify-between"><span class="text-muted-foreground">Orders</span><span>{{ selected.session.orders }} ({{ selected.session.open_orders }} open)</span></div>
                            <div class="flex justify-between font-medium"><span>Running total</span><span>{{ format(selected.session.total) }}</span></div>
                            <div v-if="selected.session.paid > 0" class="flex justify-between text-emerald-700"><span>Paid</span><span>{{ format(selected.session.paid) }}</span></div>
                            <div v-if="selected.session.due > 0" class="flex justify-between font-semibold text-destructive"><span>Balance due</span><span>{{ format(selected.session.due) }}</span></div>
                        </div>

                        <!-- Everything settled: closing is the next step, so it
                             takes the primary spot. -->
                        <div
                            v-if="selected.session.paid_up"
                            class="flex items-center gap-2 rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-2 text-sm font-medium text-emerald-800"
                        >
                            <CheckCircle2 class="size-4 shrink-0" />
                            Bill paid at the till — close the table when the guests leave.
                        </div>

                        <button
                            :class="selected.session.paid_up ? 'btn-outline' : 'btn-primary'"
                            class="w-full justify-center"
                            @click="takeOrder(selected)"
                        >
                            <ShoppingCart class="size-4" /> {{ selected.session.paid_up ? 'Add another order' : 'Take / continue order' }}
                        </button>

                        <div class="grid grid-cols-2 gap-2">
                            <button class="btn-outline !text-xs" @click="askTransferTable(selected)">
                                <ArrowRightLeft class="size-4" /> Move table
                            </button>
                            <button class="btn-outline !text-xs" @click="askMerge(selected)">
                                <Merge class="size-4" /> Merge
                            </button>
                        </div>

                        <button :class="selected.session.paid_up ? 'btn-primary' : 'btn-destructive'" class="w-full justify-center" :disabled="busy" @click="closeVisit(selected)">
                            <LogOut class="size-4" /> {{ busy ? 'Closing…' : 'Close table' }}
                        </button>
                        <p class="text-center text-xs text-muted-foreground">
                            Closing needs every order settled or voided.
                        </p>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Merge -->
        <teleport to="body">
            <div v-if="mergeDialog.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="mergeDialog.open = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Merge table {{ mergeDialog.from?.number }}</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Its orders move onto the table you pick, and {{ mergeDialog.from?.number }} is freed.
                    </p>
                    <div class="mt-4">
                        <label class="label">Merge into</label>
                        <SearchableSelect v-model="mergeDialog.into" :options="mergeOptions" :clearable="false" placeholder="Select a table…" />
                    </div>
                    <p v-if="mergeError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ mergeError }}</p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="mergeDialog.open = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !mergeDialog.into" @click="doMerge">Merge</button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Transfer target, then the reason -->
        <teleport to="body">
            <div v-if="transfer.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="transfer.open = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Move to another table</h2>
                    <p class="mt-1 text-sm text-muted-foreground">Next you give a reason for the move — it is recorded against your name.</p>
                    <div class="mt-4">
                        <label class="label">New table</label>
                        <SearchableSelect v-model="transfer.targetId" :options="freeTableOptions" :clearable="false" placeholder="Select a free table…" />
                    </div>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="transfer.open = false">Cancel</button>
                        <button class="btn-primary" :disabled="!transfer.targetId" @click="beginApproval">Continue</button>
                    </div>
                </div>
            </div>
        </teleport>

        <ReasonDialog
            :open="approval.open"
            :action="approval.action"
            :busy="approval.busy"
            :error="approval.error"
            @confirm="onConfirm"
            @cancel="approval.open = false"
            @update:open="approval.open = $event"
        />
    </div>
</template>
