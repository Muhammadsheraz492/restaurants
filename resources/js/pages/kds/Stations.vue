<script setup>
import { useAuthStore } from '@/stores/auth';
import { ref, computed, onMounted, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { KitchenApi } from '@/lib/kitchen';
import { CatalogueApi } from '@/lib/catalogue';
import DataTable from '@/components/DataTable.vue';
import NumberInput from '@/components/NumberInput.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import {
    Plus, Pencil, Trash2, Network, Printer, Loader2, X, Check, Eye,
    Monitor, Power, UtensilsCrossed, AlertTriangle,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const auth = useAuthStore();

const route = useRoute();
const router = useRouter();

const rows = ref([]);
const kpis = ref(null);
const loading = ref(true);
const busy = ref(false);
const error = autoHideRef('');

const filters = ref({ q: '', is_active: '' });

const fields = [
    { key: 'q', type: 'search', placeholder: 'Station, code or printer…' },
    {
        key: 'is_active',
        type: 'select',
        label: 'Status',
        any: 'Any status',
        options: [
            { value: '1', label: 'Active' },
            { value: '0', label: 'Inactive' },
        ],
    },
];

onMounted(load);

async function load() {
    loading.value = true;
    try {
        const res = await KitchenApi.stationIndex({
            q: filters.value.q || undefined,
            is_active: filters.value.is_active === '' ? undefined : filters.value.is_active,
        });
        rows.value = res.data;
        kpis.value = res.meta?.kpis ?? null;

        // The station page's Edit button comes back here with ?edit=<id>.
        const wanted = route.query.edit;
        if (wanted) {
            const station = rows.value.find((s) => String(s.id) === String(wanted));
            if (station) openEdit(station);
            // Leave ?edit= in the URL while the dialog is open: the layout keys
            // the page by its full URL, so stripping it now would remount this
            // screen and throw the freshly opened dialog away. It is cleared
            // once the dialog closes (see the watcher below).
            else router.replace({ name: 'kds.stations' });
        }
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load stations.';
    } finally {
        loading.value = false;
    }
}

function openShow(s) {
    router.push({ name: 'kds.stations.show', params: { id: s.id } });
}

const columns = [
    { key: 'name', label: 'Station', sortable: true },
    { key: 'branch', label: 'Branch', muted: true, sortable: true },
    { key: 'code', label: 'Code', muted: true, sortable: true },
    { key: 'printer_target', label: 'Printer', muted: true },
    { key: 'menu_items_count', label: 'Items routed', align: 'right', numeric: true, sortable: true },
    { key: 'tickets_count', label: 'Tickets worked', align: 'right', numeric: true, sortable: true },
    { key: 'is_active', label: 'Status' },
];

/* ---- Create / edit ------------------------------------------------------ */

// Colours a kitchen screen can tell apart across a room, rather than a picker
// that invites six shades of the same blue.
const SWATCHES = ['#5B4FCF', '#0EA5E9', '#10B981', '#F59E0B', '#EF4444', '#EC4899', '#64748B', '#7C3AED'];

const modal = ref(false);
const formError = autoHideRef('');
const form = ref(blank());

function blank() {
    return {
        id: null, name: '', color: SWATCHES[0], printer_target: '',
        is_default: false, is_active: true, sort_order: 0,
    };
}

function openCreate() {
    form.value = blank();
    formError.value = '';
    fieldErrors.value = {};
    modal.value = true;
}

function openEdit(s) {
    form.value = {
        id: s.id, name: s.name, color: s.color || SWATCHES[0],
        printer_target: s.printer_target || '', is_default: s.is_default,
        is_active: s.is_active, sort_order: s.sort_order,
    };
    formError.value = '';
    fieldErrors.value = {};
    modal.value = true;
}

// Errors per field, shown under the field they belong to.
const fieldErrors = ref({});

async function save() {
    busy.value = true;
    formError.value = '';
    fieldErrors.value = {};
    const payload = {
        name: form.value.name,
        // No code is sent: the server makes one from the name on create
        // (KITCHEN, or KITCHEN-2 if taken) and keeps it on edit.
        color: form.value.color || null,
        printer_target: form.value.printer_target || null,
        is_default: form.value.is_default,
        is_active: form.value.is_active,
        sort_order: form.value.sort_order,
    };
    try {
        if (form.value.id) await KitchenApi.updateStation(form.value.id, payload);
        else await KitchenApi.createStation(payload);
        modal.value = false;
        await load();
    } catch (e) {
        const errors = e.response?.data?.errors || {};
        fieldErrors.value = Object.fromEntries(Object.entries(errors).map(([k, v]) => [k, v?.[0]]));
        // Anything not tied to the name field goes on top.
        const other = Object.entries(fieldErrors.value).find(([k]) => k !== 'name');
        formError.value = other?.[1] || (Object.keys(errors).length ? '' : e.response?.data?.message || 'Failed to save.');
    } finally {
        busy.value = false;
    }
}

/* ---- Delete ------------------------------------------------------------- */

// A station that has worked tickets cannot be deleted at all — the server
// refuses it, because the prep times in the reports hang off those tickets.
const deleting = ref(null);

async function confirmDelete() {
    busy.value = true;
    error.value = '';
    try {
        await KitchenApi.deleteStation(deleting.value.id);
        deleting.value = null;
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not delete that station.';
        deleting.value = null;
    } finally {
        busy.value = false;
    }
}

/** Taking a station off the board without losing what it has already worked. */
async function toggleActive(s) {
    busy.value = true;
    error.value = '';
    try {
        await KitchenApi.updateStation(s.id, { is_active: !s.is_active });
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not update that station.';
    } finally {
        busy.value = false;
    }
}

/* ---- Routing map -------------------------------------------------------- */

const routeModal = ref(false);
const routeStation = ref(null);
const routeBusy = ref(false);
const routeError = autoHideRef('');
const menuItems = ref([]);
const selected = ref(new Set());
const search = ref('');
const onlyChosen = ref(false);

const filteredItems = computed(() => {
    const q = search.value.trim().toLowerCase();

    return menuItems.value.filter((i) => {
        if (onlyChosen.value && !selected.value.has(i.id)) return false;

        return !q || i.name.toLowerCase().includes(q) || (i.category || '').toLowerCase().includes(q);
    });
});

// Grouped by category, because that is how a kitchen thinks about what it makes.
const groupedItems = computed(() => {
    const groups = new Map();
    for (const item of filteredItems.value) {
        const key = item.category || 'Uncategorised';
        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push(item);
    }

    return [...groups.entries()].map(([category, items]) => ({ category, items }));
});

async function openRouting(s) {
    routeStation.value = s;
    routeError.value = '';
    routeModal.value = true;
    routeBusy.value = true;
    search.value = '';
    onlyChosen.value = false;
    try {
        const [items, current] = await Promise.all([
            menuItems.value.length ? Promise.resolve(menuItems.value) : CatalogueApi.menuItems(),
            KitchenApi.stationMenuItems(s.id),
        ]);
        menuItems.value = items;
        selected.value = new Set(current.menu_item_ids);
    } catch (e) {
        routeError.value = e.response?.data?.message || 'Failed to load routing.';
    } finally {
        routeBusy.value = false;
    }
}

function toggle(id) {
    const next = new Set(selected.value);
    next.has(id) ? next.delete(id) : next.add(id);
    selected.value = next;
}

/** Everything currently on screen, in one go — the point of the search box. */
function pickAllShown() {
    const next = new Set(selected.value);
    filteredItems.value.forEach((i) => next.add(i.id));
    selected.value = next;
}

function clearAllShown() {
    const next = new Set(selected.value);
    filteredItems.value.forEach((i) => next.delete(i.id));
    selected.value = next;
}

async function saveRouting() {
    routeBusy.value = true;
    routeError.value = '';
    try {
        await KitchenApi.syncStationMenuItems(routeStation.value.id, [...selected.value]);
        routeModal.value = false;
        await load();
    } catch (e) {
        routeError.value = e.response?.data?.message || 'Failed to save routing.';
    } finally {
        routeBusy.value = false;
    }
}

// The detail page's Edit button arrives with ?edit=<id>; drop it once the
// dialog is closed so a refresh does not reopen it.
watch(() => modal.value, (isOpen) => {
    if (!isOpen && route.query.edit) router.replace({ name: 'kds.stations' });
});
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Kitchen stations</h1>
                <p class="text-sm text-muted-foreground">
                    The screens a ticket can land on — and which items land on each
                </p>
            </div>
            <button v-if="auth.can('kds.stations.create')" class="btn-primary" @click="openCreate"><Plus class="size-4" /> New station</button>
        </div>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard
                label="Stations"
                :value="kpis.total"
                tone="brand"
                :icon="Monitor"
                :sub="`${kpis.active} active`"
            />
            <KpiCard
                label="Default station"
                :value="kpis.default_station || 'None'"
                :tone="kpis.default_station ? 'success' : 'danger'"
                :emphasise="!kpis.default_station"
                :icon="Power"
                :sub="kpis.default_station ? 'catches anything unrouted' : 'unrouted items reach no screen'"
            />
            <KpiCard
                label="Items routed"
                :value="kpis.routed_items"
                tone="info"
                :icon="UtensilsCrossed"
                sub="sent to a named station"
            />
            <KpiCard
                label="Not routed"
                :value="kpis.unrouted_items"
                :tone="kpis.unrouted_items ? 'warning' : 'muted'"
                :icon="AlertTriangle"
                :sub="kpis.default_station ? 'fall back to the default' : 'and there is no default'"
            />
        </KpiGrid>

        <p
            v-if="kpis && !kpis.default_station && kpis.unrouted_items"
            class="mb-4 flex items-start gap-2 rounded-lg border border-amber-300/60 bg-amber-50 px-4 py-2.5 text-sm text-amber-800"
        >
            <AlertTriangle class="mt-0.5 size-4 shrink-0" />
            <span>
                {{ kpis.unrouted_items }} item(s) are routed to no station and there is no default one, so
                nothing tells the kitchen to make them. Mark a station as the default, or route them.
            </span>
        </p>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="stations"
            empty="No stations match these filters."
            :on-row-click="openShow"
        >
            <template #cell-name="{ row: s }">
                <div class="flex items-center gap-2">
                    <span class="size-3 shrink-0 rounded-full" :style="{ backgroundColor: s.color || '#5B4FCF' }"></span>
                    <span class="font-medium text-foreground">{{ s.name }}</span>
                    <span v-if="s.is_default" class="badge badge-outline">Default</span>
                </div>
            </template>

            <template #cell-code="{ row: s }">
                <code v-if="s.code" class="rounded bg-muted px-1.5 py-0.5 font-mono text-xs">{{ s.code }}</code>
                <span v-else class="text-muted-foreground">—</span>
            </template>

            <template #cell-branch="{ row: s }">
                <span class="text-muted-foreground">{{ s.branch || 'Shared' }}</span>
            </template>

            <template #cell-printer_target="{ row: s }">
                <span v-if="s.printer_target" class="inline-flex items-center gap-1.5">
                    <Printer class="size-3.5 text-muted-foreground" /> {{ s.printer_target }}
                </span>
                <span v-else class="text-muted-foreground">Screen only</span>
            </template>

            <template #cell-menu_items_count="{ row: s }">
                <span v-if="s.menu_items_count" class="tabular-nums">{{ s.menu_items_count }}</span>
                <span v-else-if="s.is_default" class="text-xs text-muted-foreground">catches the rest</span>
                <span v-else class="text-xs text-amber-600">nothing routed</span>
            </template>

            <template #cell-tickets_count="{ row: s }">
                <span :class="s.tickets_count ? 'tabular-nums' : 'text-muted-foreground'">{{ s.tickets_count || '—' }}</span>
            </template>

            <template #cell-is_active="{ row: s }">
                <span class="badge" :class="s.is_active ? 'badge-success' : 'badge-outline'">
                    {{ s.is_active ? 'Active' : 'Inactive' }}
                </span>
            </template>

            <template #actions="{ row: s }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openShow(s)"><Eye class="size-4" /> View station</button>
                        <button v-if="auth.can('kds.stations.route_items')" class="menu-item" @click="close(); openRouting(s)"><Network class="size-4" /> Route items</button>
                        <button v-if="auth.can('kds.stations.edit')" class="menu-item" @click="close(); openEdit(s)"><Pencil class="size-4" /> Edit</button>
                        <button v-if="auth.can('kds.stations.edit')" class="menu-item" @click="close(); toggleActive(s)">
                            <Power class="size-4" /> {{ s.is_active ? 'Deactivate' : 'Activate' }}
                        </button>
                        <div v-if="auth.can('kds.stations.delete')" class="my-1 h-px bg-border"></div>
                        <button
                            v-if="auth.can('kds.stations.delete')"
                            class="menu-item text-destructive hover:text-destructive"
                            @click="close(); deleting = s"
                        >
                            <Trash2 class="size-4" /> Delete
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>

        <!-- Create / edit station -->
        <teleport to="body">
            <div v-if="modal" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="modal = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-lg sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">{{ form.id ? 'Edit station' : 'New station' }}</h2>
                    <p class="mt-0.5 text-sm text-muted-foreground">
                        A station is one screen in the kitchen. Its colour is how the board tells them apart.
                    </p>

                    <div class="mt-4 space-y-3">
                        <div>
                            <label class="label">Name</label>
                            <input v-model="form.name" class="input" :class="fieldErrors.name ? 'border-destructive' : ''" placeholder="e.g. Hot kitchen, Bar, Grill" />
                            <p v-if="fieldErrors.name" class="mt-1 text-xs text-destructive">{{ fieldErrors.name }}</p>
                        </div>

                        <div class="grid gap-3 sm:grid-cols-2">
                            <div>
                                <label class="label">Order on the board</label>
                                <NumberInput v-model="form.sort_order" min="0" step="1" />
                            </div>
                        </div>

                        <div>
                            <label class="label">Colour</label>
                            <div class="flex flex-wrap items-center gap-2">
                                <button
                                    v-for="c in SWATCHES"
                                    :key="c"
                                    type="button"
                                    class="flex size-8 items-center justify-center rounded-full ring-offset-2 ring-offset-card transition"
                                    :class="form.color === c ? 'ring-2 ring-ring' : ''"
                                    :style="{ backgroundColor: c }"
                                    @click="form.color = c"
                                >
                                    <Check v-if="form.color === c" class="size-4 text-white" />
                                </button>
                                <input v-model="form.color" type="color" class="input !h-8 !w-14 !p-1" />
                            </div>
                        </div>

                        <div>
                            <label class="label">Printer target</label>
                            <input v-model="form.printer_target" class="input" placeholder="Optional — the station's KOT printer" />
                            <p class="mt-1 text-xs text-muted-foreground">Leave blank for a screen-only station.</p>
                        </div>

                        <div class="space-y-2 rounded-lg border p-3 text-sm">
                            <label class="flex items-start gap-2">
                                <input v-model="form.is_default" type="checkbox" class="mt-0.5" />
                                <span>
                                    <span class="font-medium text-foreground">Default station</span>
                                    <span class="block text-xs text-muted-foreground">
                                        Catches any item not routed anywhere else. Only one station can hold this.
                                    </span>
                                </span>
                            </label>
                            <label class="flex items-start gap-2">
                                <input v-model="form.is_active" type="checkbox" class="mt-0.5" />
                                <span>
                                    <span class="font-medium text-foreground">Active</span>
                                    <span class="block text-xs text-muted-foreground">An inactive station is off the board.</span>
                                </span>
                            </label>
                        </div>

                        <p v-if="formError" class="text-sm text-destructive">{{ formError }}</p>
                    </div>

                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="modal = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !form.name" @click="save">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> {{ busy ? 'Saving…' : 'Save station' }}
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Delete -->
        <teleport to="body">
            <div v-if="deleting" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="deleting = null"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Delete {{ deleting.name }}?</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        <template v-if="deleting.tickets_count">
                            This station has worked {{ deleting.tickets_count }} ticket(s), so it cannot be deleted —
                            that history is what the kitchen reports are built from. Deactivate it instead.
                        </template>
                        <template v-else>
                            Its routing map goes with it. Items routed here fall back to the default station.
                        </template>
                    </p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="deleting = null">Cancel</button>
                        <button
                            v-if="deleting.tickets_count"
                            class="btn-primary"
                            :disabled="busy"
                            @click="toggleActive(deleting); deleting = null"
                        >
                            Deactivate instead
                        </button>
                        <button v-else class="btn-destructive" :disabled="busy" @click="confirmDelete">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> Delete
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Item → station routing -->
        <teleport to="body">
            <div v-if="routeModal" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="routeModal = false"></div>
                <div class="card relative z-10 flex max-h-[calc(100svh-2rem)] sm:max-h-[85vh] w-full max-w-xl flex-col overflow-hidden">
                    <div class="flex items-start justify-between gap-4 border-b pb-4">
                        <div class="min-w-0">
                            <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground">
                                <span class="size-3 rounded-full" :style="{ backgroundColor: routeStation?.color || '#5B4FCF' }"></span>
                                Route items → {{ routeStation?.name }}
                            </h2>
                            <p class="mt-0.5 text-sm text-muted-foreground">
                                What this station makes. Anything routed nowhere — or to more than one station —
                                is fired to the default station instead, so one plate is only ever one job.
                            </p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="routeModal = false"><X class="size-4" /></button>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 py-3">
                        <input v-model="search" class="input h-9 flex-1" placeholder="Search items or categories…" />
                        <button class="btn-outline !h-9 !text-xs" :class="onlyChosen ? '!border-primary !text-primary' : ''" @click="onlyChosen = !onlyChosen">
                            {{ onlyChosen ? 'Showing chosen' : 'Show chosen only' }}
                        </button>
                        <button class="btn-outline !h-9 !text-xs" @click="pickAllShown">Select shown</button>
                        <button class="btn-ghost !h-9 !text-xs" @click="clearAllShown">Clear shown</button>
                    </div>

                    <div class="min-h-0 flex-1 overflow-y-auto rounded-lg border">
                        <p v-if="routeBusy" class="flex items-center gap-2 p-4 text-sm text-muted-foreground">
                            <Loader2 class="size-4 animate-spin" /> Loading…
                        </p>
                        <template v-else>
                            <p v-if="!groupedItems.length" class="p-8 text-center text-sm text-muted-foreground">
                                Nothing matches that.
                            </p>
                            <div v-for="group in groupedItems" :key="group.category">
                                <p class="sticky top-0 bg-muted/80 px-3 py-1.5 text-xs font-medium uppercase tracking-wide text-muted-foreground backdrop-blur">
                                    {{ group.category }}
                                </p>
                                <label
                                    v-for="it in group.items"
                                    :key="it.id"
                                    class="flex cursor-pointer items-center gap-3 border-b px-3 py-2 last:border-0 hover:bg-muted/50"
                                >
                                    <input type="checkbox" :checked="selected.has(it.id)" @change="toggle(it.id)" />
                                    <span class="text-sm">{{ it.name }}</span>
                                    <code v-if="it.sku" class="ml-auto rounded bg-muted px-1.5 py-0.5 font-mono text-[11px] text-muted-foreground">{{ it.sku }}</code>
                                </label>
                            </div>
                        </template>
                    </div>

                    <p v-if="routeError" class="mt-2 text-sm text-destructive">{{ routeError }}</p>

                    <div class="mt-4 flex items-center justify-between gap-3 border-t pt-4">
                        <span class="text-xs text-muted-foreground">{{ selected.size }} item(s) routed here</span>
                        <div class="flex gap-2">
                            <button class="btn-ghost" @click="routeModal = false">Cancel</button>
                            <button class="btn-primary" :disabled="routeBusy" @click="saveRouting">
                                <Loader2 v-if="routeBusy" class="size-4 animate-spin" /> {{ routeBusy ? 'Saving…' : 'Save routing' }}
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
