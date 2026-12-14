<script setup>
import { computed, ref, onMounted } from 'vue';
import { TablesApi, TABLE_STATUSES } from '@/lib/tables';
import RowActions from '@/components/RowActions.vue';
import { askConfirm } from '@/lib/confirm';
import NumberInput from '@/components/NumberInput.vue';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import { Plus, Pencil, Trash2, ArrowLeft, Building2, TableProperties, Users, Armchair } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const floors = ref([]);
const tables = ref([]);
const loading = ref(true);
const error = autoHideRef('');
// Failures inside a dialog are shown in that dialog, not on the page behind it.
const dialogError = autoHideRef('');
const tab = ref('floors');
const filters = ref({ q: '', active: '' });
const filterFields = [{ key: 'q', type: 'search', placeholder: 'Search floors or tables…' }, { key: 'active', type: 'select', label: 'Status', any: 'All statuses', options: [{ value: '1', label: 'Active' }, { value: '0', label: 'Inactive' }] }];
const floorColumns = [{ key: 'name', label: 'Floor', sortable: true }, { key: 'branch', label: 'Branch', sortable: true }, { key: 'tables_count', label: 'Tables', numeric: true }, { key: 'sort_order', label: 'Order', numeric: true }, { key: 'is_active', label: 'Status' }];
const tableColumns = [{ key: 'number', label: 'Table', sortable: true }, { key: 'floor', label: 'Floor', sortable: true }, { key: 'branch', label: 'Branch', sortable: true }, { key: 'seats', label: 'Seats', numeric: true }, { key: 'shape', label: 'Shape' }, { key: 'status', label: 'Status' }];

const statusOf = (t) => TABLE_STATUSES[t.status] || TABLE_STATUSES.free;
const matches = (row, keys) => !filters.value.q || keys.some((key) => String(row[key] ?? '').toLowerCase().includes(filters.value.q.toLowerCase()));
const active = (row) => !filters.value.active || String(Number(row.is_active)) === filters.value.active;
const shownFloors = computed(() => floors.value.filter((row) => active(row) && matches(row, ['name', 'branch'])));
const shownTables = computed(() => tables.value.filter((row) => active(row) && matches(row, ['number', 'floor', 'branch', 'shape'])));
const floorOptions = computed(() => floors.value.filter((floor) => floor.is_active).map((floor) => ({
    value: floor.id,
    label: floor.branch && floor.branch !== 'Shared' ? `${floor.name} · ${floor.branch}` : floor.name,
})));

onMounted(load);
async function load() {
    loading.value = true;
    try {
        [floors.value, tables.value] = await Promise.all([TablesApi.floors(), TablesApi.tables()]);
    } finally {
        loading.value = false;
    }
}

/* ---- Floors ------------------------------------------------------------- */
const floorForm = ref({ open: false, id: null, name: '', sort_order: 0, is_active: true });
const busy = ref(false);

function openFloor(f = null) {
    floorForm.value = f
        ? { open: true, id: f.id, name: f.name, sort_order: f.sort_order, is_active: f.is_active }
        : { open: true, id: null, name: '', sort_order: floors.value.length, is_active: true };
    dialogError.value = '';
}

async function saveFloor() {
    busy.value = true;
    dialogError.value = '';
    const { id, ...payload } = floorForm.value;
    delete payload.open;
    try {
        if (id) await TablesApi.updateFloor(id, payload);
        else await TablesApi.createFloor(payload);
        floorForm.value.open = false;
        await load();
    } catch (e) {
        dialogError.value = Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || 'Could not save the floor.';
    } finally {
        busy.value = false;
    }
}

async function removeFloor(f) {
    const ok = await askConfirm({ title: `Delete ${f.name}?`, message: 'The floor is removed for good.', confirmLabel: 'Delete', tone: 'danger' });
    if (!ok) return;
    error.value = '';
    try {
        await TablesApi.deleteFloor(f.id);
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not delete that floor.';
    }
}

/* ---- Tables ------------------------------------------------------------- */
const blankTable = () => ({ floor_id: floors.value[0]?.id ?? '', number: '', seats: 4, shape: 'square', is_active: true });
const tableForm = ref({ open: false, id: null, data: blankTable() });

function openTable(t = null) {
    tableForm.value = t
        ? { open: true, id: t.id, data: { floor_id: t.floor_id, number: t.number, seats: t.seats, shape: t.shape, is_active: t.is_active } }
        : { open: true, id: null, data: blankTable() };
    dialogError.value = '';
}

async function saveTable() {
    busy.value = true;
    dialogError.value = '';
    try {
        if (tableForm.value.id) await TablesApi.updateTable(tableForm.value.id, tableForm.value.data);
        else await TablesApi.createTable(tableForm.value.data);
        tableForm.value.open = false;
        await load();
    } catch (e) {
        dialogError.value = Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || 'Could not save the table.';
    } finally {
        busy.value = false;
    }
}

async function removeTable(t) {
    const ok = await askConfirm({ title: `Delete table ${t.number}?`, message: 'The table is removed from the floor for good.', confirmLabel: 'Delete', tone: 'danger' });
    if (!ok) return;
    error.value = '';
    try {
        await TablesApi.deleteTable(t.id);
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not delete that table.';
    }
}
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <router-link class="btn-outline" :to="{ name: 'tables.plan' }"><ArrowLeft class="size-4" /></router-link>
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Floors &amp; tables</h1>
                    <p class="text-sm text-muted-foreground">Add the room, then drag the layout on the floor plan</p>
                </div>
            </div>
            <div class="flex gap-2">
                <button class="btn-outline" @click="openFloor()"><Plus class="size-4" /> New floor</button>
                <button class="btn-primary" :disabled="!floors.length" @click="openTable()"><Plus class="size-4" /> New table</button>
            </div>
        </div>

        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>
        <p v-if="loading" class="text-muted-foreground">Loading…</p>

        <KpiGrid>
            <KpiCard label="Active floors" :value="floors.filter(f => f.is_active).length" sub="Visible on the plan" :icon="Building2" :loading="loading" />
            <KpiCard label="Tables in service" :value="tables.filter(t => t.is_active).length" sub="Ready for guests" :icon="TableProperties" :loading="loading" tone="success" />
            <KpiCard label="Occupied now" :value="tables.filter(t => t.is_active && t.status !== 'free').length" sub="Current live visits" :icon="Users" :loading="loading" tone="warning" />
            <KpiCard label="Total seats" :value="tables.filter(t => t.is_active).reduce((n, t) => n + t.seats, 0)" sub="Across active tables" :icon="Armchair" :loading="loading" />
        </KpiGrid>
        <div class="flex border-b"><button class="tab" :class="tab === 'floors' ? 'tab-active' : ''" @click="tab = 'floors'">Floors <span class="tab-count">{{ floors.length }}</span></button><button class="tab" :class="tab === 'tables' ? 'tab-active' : ''" @click="tab = 'tables'">Tables <span class="tab-count">{{ tables.length }}</span></button></div>
        <FilterBar v-model="filters" :fields="filterFields" @change="() => {}" />
        <DataTable v-if="tab === 'floors'" :columns="floorColumns" :rows="shownFloors" :loading="loading" actions item-label="floors"><template #cell-name="{ row }"><span class="font-medium">{{ row.name }}</span></template><template #cell-branch="{ row }"><span class="text-muted-foreground">{{ row.branch || 'Shared' }}</span></template><template #cell-is_active="{ row }"><span :class="row.is_active ? 'badge-success' : 'badge-outline'">{{ row.is_active ? 'Active' : 'Hidden' }}</span></template><template #actions="{ row }"><RowActions><template #default="{ close }"><button class="menu-item" @click="close(); openFloor(row)"><Pencil class="size-4" /> Edit</button><button class="menu-item" @click="close(); removeFloor(row)"><Trash2 class="size-4" /> Delete</button></template></RowActions></template></DataTable>
        <DataTable v-else :columns="tableColumns" :rows="shownTables" :loading="loading" actions item-label="tables"><template #cell-number="{ row }"><span class="font-medium">{{ row.number }}</span></template><template #cell-branch="{ row }"><span class="text-muted-foreground">{{ row.branch || 'Shared' }}</span></template><template #cell-status="{ row }"><span class="badge" :class="!row.is_active ? 'badge-outline' : statusOf(row).chip">{{ row.is_active ? statusOf(row).label : 'Inactive' }}</span></template><template #actions="{ row }"><RowActions><template #default="{ close }"><button class="menu-item" @click="close(); openTable(row)"><Pencil class="size-4" /> Edit</button><button class="menu-item" @click="close(); removeTable(row)"><Trash2 class="size-4" /> Delete</button></template></RowActions></template></DataTable>

        <!-- Floor form -->
        <teleport to="body">
            <div v-if="floorForm.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="floorForm.open = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">{{ floorForm.id ? 'Edit floor' : 'New floor' }}</h2>
                    <div class="mt-4 space-y-3">
                        <div><label class="label">Name</label><input v-model="floorForm.name" class="input" placeholder="Ground floor" /></div>
                        <div><label class="label">Sort order</label><NumberInput v-model="floorForm.sort_order" min="0" step="1" /></div>
                        <label class="flex items-center gap-2 text-sm"><input v-model="floorForm.is_active" type="checkbox" class="size-4 rounded border-input" /> Active</label>
                    </div>
                    <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="floorForm.open = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !floorForm.name" @click="saveFloor">Save</button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Table form -->
        <teleport to="body">
            <div v-if="tableForm.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="tableForm.open = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">{{ tableForm.id ? 'Edit table' : 'New table' }}</h2>
                    <div class="mt-4 space-y-3">
                        <div>
                            <label class="label">Floor</label>
                            <SearchableSelect v-model="tableForm.data.floor_id" :options="floorOptions" :clearable="false" />
                        </div>
                        <div><label class="label">Table number</label><input v-model="tableForm.data.number" class="input" placeholder="T7" /></div>
                        <div><label class="label">Seats</label><NumberInput v-model="tableForm.data.seats" min="1" max="99" step="1" /></div>
                        <div>
                            <label class="label">Shape</label>
                            <SearchableSelect v-model="tableForm.data.shape" :options="[{ value: 'square', label: 'Square' }, { value: 'round', label: 'Round' }]" :clearable="false" />
                        </div>
                        <label class="flex items-center gap-2 text-sm"><input v-model="tableForm.data.is_active" type="checkbox" class="size-4 rounded border-input" /> In service</label>
                    </div>
                    <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="tableForm.open = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !tableForm.data.number" @click="saveTable">Save</button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
