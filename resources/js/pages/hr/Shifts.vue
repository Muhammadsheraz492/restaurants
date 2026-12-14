<script setup>
import { computed, onMounted, ref } from 'vue';
import { HrApi } from '@/lib/admin';
import { useAuthStore } from '@/stores/auth';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import NumberInput from '@/components/NumberInput.vue';
import TimePicker from '@/components/TimePicker.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import { CalendarCheck, CalendarRange, CheckCircle2, Clock, Loader2, Moon, Pencil, Plus, Trash2, X } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Shift definitions — the patterns staff are rostered on in the planner.
 * Working hours are start to end, less the unpaid break; a shift that ends at
 * or before it starts runs past midnight. The code is made by the server.
 */

const auth = useAuthStore();

const shifts = ref([]);
const loading = ref(true);
const busy = ref(false);
const error = autoHideRef('');

const filters = ref({ q: '', status: '', timing: '' });

const filterFields = [
    { key: 'q', type: 'search', placeholder: 'Shift name or code…' },
    {
        key: 'status',
        type: 'select',
        label: 'Status',
        any: 'Active and inactive',
        options: [
            { value: 'active', label: 'Active' },
            { value: 'inactive', label: 'Inactive' },
        ],
    },
    {
        key: 'timing',
        type: 'select',
        label: 'Timing',
        any: 'Day and overnight',
        options: [
            { value: 'day', label: 'Same day' },
            { value: 'overnight', label: 'Overnight' },
        ],
    },
];

const filtered = computed(() => {
    const q = filters.value.q.trim().toLowerCase();
    const { status, timing } = filters.value;

    return shifts.value.filter((s) =>
        (!q || `${s.name} ${s.code || ''}`.toLowerCase().includes(q))
        && (!status || (status === 'active') === s.is_active)
        && (!timing || (timing === 'overnight') === s.crosses_midnight));
});

const kpis = computed(() => ({
    total: shifts.value.length,
    active: shifts.value.filter((s) => s.is_active).length,
    overnight: shifts.value.filter((s) => s.crosses_midnight).length,
    upcoming: shifts.value.reduce((sum, s) => sum + Number(s.upcoming_count || 0), 0),
}));

const COLORS = ['#3b82f6', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#ec4899', '#14b8a6', '#64748b'];

const columns = [
    { key: 'name', label: 'Shift', sortable: true },
    { key: 'branch', label: 'Branch', sortable: true },
    { key: 'code', label: 'Code' },
    { key: 'time', label: 'Time', value: (s) => s.starts_at },
    { key: 'break_minutes', label: 'Break', align: 'right', sortable: true },
    { key: 'paid_hours', label: 'Working hours', align: 'right', sortable: true },
    { key: 'upcoming_count', label: 'Rostered ahead', align: 'right', sortable: true },
    { key: 'is_active', label: 'Status', sortable: true },
    { key: 'row_actions', label: 'Actions', align: 'right' },
];

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        shifts.value = await HrApi.shifts();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load shifts.';
    } finally {
        loading.value = false;
    }
}

/** "13:30" → "1:30 PM" */
function time12(t) {
    if (!t) return '—';
    const [h, m] = t.split(':').map(Number);
    return `${h % 12 || 12}:${String(m).padStart(2, '0')} ${h >= 12 ? 'PM' : 'AM'}`;
}

function hours(value) {
    const n = Number(value || 0);
    return `${Number.isInteger(n) ? n : n.toFixed(2).replace(/0$/, '')}h`;
}

/* ---- Create / edit ------------------------------------------------------- */

const modal = ref(false);
const form = ref(blank());
const formError = autoHideRef('');
const fieldErrors = ref({});

function blank() {
    return { id: null, name: '', starts_at: '09:00', ends_at: '17:00', break_minutes: 60, color: COLORS[0], is_active: true };
}

// Live preview of what the shift works out to.
const preview = computed(() => {
    const { starts_at: s, ends_at: e } = form.value;
    if (!s || !e || s === e) return null;
    const toMin = (t) => t.split(':').reduce((h, m) => Number(h) * 60 + Number(m));
    let span = toMin(e) - toMin(s);
    const overnight = span <= 0;
    if (overnight) span += 24 * 60;
    const paid = Math.max(0, span - Number(form.value.break_minutes || 0)) / 60;
    return { paid: Math.round(paid * 100) / 100, overnight };
});

function openCreate() {
    form.value = blank();
    formError.value = '';
    fieldErrors.value = {};
    modal.value = true;
}

function openEdit(s) {
    form.value = {
        id: s.id,
        name: s.name,
        code: s.code,
        starts_at: s.starts_at,
        ends_at: s.ends_at,
        break_minutes: s.break_minutes,
        color: s.color,
        is_active: s.is_active,
    };
    formError.value = '';
    fieldErrors.value = {};
    modal.value = true;
}

async function save() {
    busy.value = true;
    formError.value = '';
    fieldErrors.value = {};
    try {
        const payload = {
            name: form.value.name,
            starts_at: form.value.starts_at,
            ends_at: form.value.ends_at,
            break_minutes: Number(form.value.break_minutes || 0),
            color: form.value.color,
            is_active: form.value.is_active,
        };
        if (form.value.id) await HrApi.updateShift(form.value.id, payload);
        else await HrApi.createShift(payload);
        modal.value = false;
        await load();
    } catch (e) {
        fieldErrors.value = e.response?.data?.errors || {};
        formError.value = Object.values(fieldErrors.value)[0]?.[0] || e.response?.data?.message || 'Could not save the shift.';
    } finally {
        busy.value = false;
    }
}

const fieldError = (key) => fieldErrors.value[key]?.[0] || '';

/* ---- Delete --------------------------------------------------------------- */

const deleting = ref(null);

async function confirmDelete() {
    busy.value = true;
    error.value = '';
    try {
        await HrApi.deleteShift(deleting.value.id);
        deleting.value = null;
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not delete the shift.';
        deleting.value = null;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Shifts</h1>
                <p class="text-sm text-muted-foreground">The working patterns staff are rostered on</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <router-link :to="{ name: 'hr.shifts.planner' }" class="btn-outline"><CalendarRange class="size-4" /> Shift planner</router-link>
                <button v-if="auth.can('hr.shifts.create')" class="btn-primary" @click="openCreate"><Plus class="size-4" /> New shift</button>
            </div>
        </div>

        <KpiGrid :cols="4">
            <KpiCard label="Shifts" :value="kpis.total" tone="brand" :icon="Clock" sub="defined" :loading="loading" />
            <KpiCard label="Active" :value="kpis.active" tone="success" :icon="CheckCircle2" sub="can be rostered" :loading="loading" />
            <KpiCard label="Overnight" :value="kpis.overnight" tone="info" :icon="Moon" sub="end the next day" :loading="loading" />
            <KpiCard label="Rostered ahead" :value="kpis.upcoming" tone="warning" :icon="CalendarCheck" sub="days from today" :loading="loading" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="filterFields" />

        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="columns"
            :rows="filtered"
            :loading="loading"
            item-label="shifts"
            :empty="shifts.length ? 'No shifts match these filters.' : 'No shifts yet — add the first one.'"
        >
            <template #cell-name="{ row: s }">
                <div class="flex items-center gap-2.5">
                    <span class="size-3 shrink-0 rounded-full" :style="{ backgroundColor: s.color }"></span>
                    <span class="font-medium text-foreground">{{ s.name }}</span>
                </div>
            </template>
            <template #cell-branch="{ row: s }"><span class="text-muted-foreground">{{ s.branch || 'Shared' }}</span></template>
            <template #cell-code="{ row: s }">
                <code v-if="s.code" class="rounded bg-muted px-1.5 py-0.5 font-mono text-xs">{{ s.code }}</code>
                <span v-else class="text-muted-foreground">—</span>
            </template>
            <template #cell-time="{ row: s }">
                <span class="tabular-nums">{{ time12(s.starts_at) }} – {{ time12(s.ends_at) }}</span>
                <span v-if="s.crosses_midnight" class="ml-1.5 inline-flex items-center gap-1 rounded-full bg-indigo-50 px-1.5 py-px text-[11px] font-medium text-indigo-700" title="Ends the next day">
                    <Moon class="size-3" /> Overnight
                </span>
            </template>
            <template #cell-break_minutes="{ row: s }">
                <span class="tabular-nums">{{ s.break_minutes ? `${s.break_minutes} min` : '—' }}</span>
            </template>
            <template #cell-paid_hours="{ row: s }">
                <span class="font-medium tabular-nums">{{ hours(s.paid_hours) }}</span>
            </template>
            <template #cell-upcoming_count="{ row: s }">
                <span class="tabular-nums" :class="s.upcoming_count ? '' : 'text-muted-foreground'">{{ s.upcoming_count || '—' }}</span>
            </template>
            <template #cell-is_active="{ row: s }">
                <span :class="s.is_active ? 'badge-success' : 'badge-outline'">{{ s.is_active ? 'Active' : 'Inactive' }}</span>
            </template>
            <template #cell-row_actions="{ row: s }">
                <div class="flex items-center justify-end gap-1">
                    <button v-if="auth.can('hr.shifts.edit')" class="btn-ghost !h-8 !w-8 !px-0" title="Edit" aria-label="Edit" @click="openEdit(s)">
                        <Pencil class="size-4" />
                    </button>
                    <button v-if="auth.can('hr.shifts.delete')" class="btn-ghost !h-8 !w-8 !px-0 text-destructive hover:text-destructive" title="Delete" aria-label="Delete" @click="deleting = s">
                        <Trash2 class="size-4" />
                    </button>
                </div>
            </template>
        </DataTable>

        <!-- Create / edit -->
        <teleport to="body">
            <div v-if="modal" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="modal = false"></div>
                <div class="card relative z-10 w-full max-w-lg sm:max-h-[calc(100svh-2rem)] sm:overflow-y-auto">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <h2 class="text-lg font-semibold text-foreground">{{ form.id ? 'Edit shift' : 'New shift' }}</h2>
                            <p class="mt-0.5 text-sm text-muted-foreground">A working pattern staff can be rostered on.</p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" aria-label="Close" @click="modal = false"><X class="size-4" /></button>
                    </div>

                    <div class="mt-5 grid gap-4 sm:grid-cols-3">
                        <div class="sm:col-span-3">
                            <label class="label">
                                Name *
                                <span v-if="form.code" class="ml-1 font-mono text-xs font-normal text-muted-foreground">{{ form.code }}</span>
                            </label>
                            <input v-model="form.name" class="input" placeholder="Morning" />
                            <p v-if="fieldError('name')" class="field-error">{{ fieldError('name') }}</p>
                            <p v-else-if="!form.id" class="field-hint">A short code is made from the name when you save.</p>
                        </div>
                        <div>
                            <label class="label">Starts *</label>
                            <TimePicker v-model="form.starts_at" :clearable="false" />
                        </div>
                        <div>
                            <label class="label">Ends *</label>
                            <TimePicker v-model="form.ends_at" :clearable="false" />
                            <p v-if="fieldError('ends_at')" class="field-error">{{ fieldError('ends_at') }}</p>
                        </div>
                        <div>
                            <label class="label">Break (min)</label>
                            <NumberInput v-model="form.break_minutes" min="0" max="480" step="1" />
                        </div>
                    </div>

                    <p v-if="preview" class="mt-3 flex items-center gap-2 rounded-lg border bg-muted/40 px-3 py-2 text-sm">
                        <Clock class="size-4 text-muted-foreground" />
                        <span><span class="font-semibold">{{ hours(preview.paid) }}</span> of paid work</span>
                        <span v-if="preview.overnight" class="inline-flex items-center gap-1 text-indigo-700"><Moon class="size-3.5" /> ends the next day</span>
                    </p>

                    <div class="mt-4">
                        <label class="label">Colour on the planner</label>
                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                v-for="c in COLORS"
                                :key="c"
                                type="button"
                                class="size-7 rounded-full ring-offset-2 ring-offset-card transition"
                                :class="form.color === c ? 'ring-2 ring-foreground' : 'hover:scale-110'"
                                :style="{ backgroundColor: c }"
                                :aria-label="c"
                                @click="form.color = c"
                            ></button>
                            <input v-model="form.color" type="color" class="h-7 w-10 cursor-pointer rounded border bg-transparent p-0.5" title="Custom colour" />
                        </div>
                    </div>

                    <div class="mt-4 flex items-center justify-between gap-3 rounded-lg border px-3 py-2.5">
                        <div>
                            <p class="text-sm font-medium text-foreground">Active</p>
                            <p class="text-xs text-muted-foreground">Only active shifts can be rostered.</p>
                        </div>
                        <ToggleSwitch v-model="form.is_active" label="Active" />
                    </div>

                    <p v-if="formError" class="mt-3 text-sm text-destructive">{{ formError }}</p>

                    <div class="mt-6 flex justify-end gap-2">
                        <button class="btn-ghost" @click="modal = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !form.name" @click="save">
                            <Loader2 v-if="busy" class="size-4 animate-spin" />
                            {{ form.id ? 'Update shift' : 'Create shift' }}
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Delete -->
        <teleport to="body">
            <div v-if="deleting" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="deleting = null"></div>
                <div class="card relative z-10 w-full max-w-md">
                    <h2 class="text-lg font-semibold text-foreground">Delete “{{ deleting.name }}”?</h2>
                    <p class="mt-2 text-sm text-muted-foreground">
                        Past attendance keeps the shift's name.
                        <template v-if="deleting.upcoming_count">
                            The <span class="font-semibold text-foreground">{{ deleting.upcoming_count }}</span> upcoming roster day(s) on it will be cleared.
                        </template>
                    </p>
                    <div class="mt-6 flex justify-end gap-2">
                        <button class="btn-ghost" @click="deleting = null">Cancel</button>
                        <button class="btn-destructive" :disabled="busy" @click="confirmDelete">{{ busy ? 'Deleting…' : 'Delete shift' }}</button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
