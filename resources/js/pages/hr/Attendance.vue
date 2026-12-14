<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { HrApi, ATTENDANCE_STATUSES, ATTENDANCE_BADGES, minutesLabel, time12 } from '@/lib/admin';
import { useAuthStore } from '@/stores/auth';
import DataTable from '@/components/DataTable.vue';
import DatePicker from '@/components/DatePicker.vue';
import EmployeeMultiSelect from '@/components/EmployeeMultiSelect.vue';
import FilterBar from '@/components/FilterBar.vue';
import ScheduleLabel from '@/components/ScheduleLabel.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import TimePicker from '@/components/TimePicker.vue';
import {
    AlertTriangle, BarChart3, CalendarRange, CheckCircle2, ChevronLeft, ChevronRight, Eye, Loader2, LogIn,
    LogOut, Plus, Settings2, Users, X, XCircle,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * The day's attendance, laid out like inventory-pos: date bar, figures,
 * records, and the three dialogs — manual clock in, manual clock out, and add
 * attendance / leave / day off for one day or a range. Hours, lateness and
 * overtime are worked out on the server from each person's rostered shift.
 */

const router = useRouter();
const auth = useAuthStore();
const canMark = computed(() => auth.can('hr.attendance.mark'));

const pad = (n) => String(n).padStart(2, '0');
const iso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const todayIso = iso(new Date());
const nowTime = () => { const d = new Date(); return `${pad(d.getHours())}:${pad(d.getMinutes())}`; };

const date = ref(todayIso);
const rows = ref([]);
const meta = ref({ summary: {}, employees: [], branches: [] });
const loading = ref(true);
const error = autoHideRef('');

const filters = ref({ employee_id: '', status: '' });

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await HrApi.attendance({
            date: date.value,
            employee_id: filters.value.employee_id || undefined,
            status: filters.value.status || undefined,
        });
        rows.value = res.data;
        meta.value = res.meta;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load attendance.';
    } finally {
        loading.value = false;
    }
}

/* ---- Date bar ------------------------------------------------------------- */

function moveDay(delta) {
    const d = new Date(`${date.value}T00:00:00`);
    d.setDate(d.getDate() + delta);
    date.value = iso(d);
    load();
}

function goToday() {
    date.value = todayIso;
    load();
}

const dateLabel = computed(() =>
    new Date(`${date.value}T00:00:00`).toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
);

/* ---- Filters and figures ------------------------------------------------------- */

const filterFields = computed(() => {
    const fields = [
        {
            key: 'employee_id',
            type: 'select',
            label: 'Employee',
            any: 'All employees',
            options: meta.value.employees.map((e) => ({ value: e.id, label: e.name })),
        },
        {
            key: 'status',
            type: 'select',
            label: 'Status',
            any: 'All statuses',
            options: Object.entries(ATTENDANCE_STATUSES).map(([value, label]) => ({ value, label })),
        },
    ];
    return fields;
});

const s = computed(() => meta.value.summary || {});

function filterStatus(status) {
    filters.value = { ...filters.value, status: filters.value.status === status ? '' : status };
    load();
}

/* ---- Table ---------------------------------------------------------------------- */

const columns = computed(() => [
    { key: 'employee', label: 'Employee', sortable: true, value: (r) => r.employee?.name },
    ...(meta.value.branches?.length > 1 ? [{ key: 'branch', label: 'Branch', muted: true }] : []),
    { key: 'shift', label: 'Shift', value: (r) => r.shift?.name || r.schedule?.source },
    { key: 'clock_in', label: 'Clock in', sortable: true },
    { key: 'clock_out', label: 'Clock out', sortable: true },
    { key: 'work_minutes', label: 'Work hours', align: 'right', sortable: true },
    { key: 'late_minutes', label: 'Late', align: 'right', sortable: true },
    { key: 'overtime_minutes', label: 'Overtime', align: 'right', sortable: true },
    { key: 'status', label: 'Status', sortable: true },
    { key: 'row_actions', label: '', align: 'right' },
]);

const positionLabel = (p) => (p ? p.charAt(0).toUpperCase() + p.slice(1).replace(/_/g, ' ') : '');
const initials = (name) => (name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0].toUpperCase()).join('');

function open(row) {
    router.push({ name: 'hr.attendance.show', params: { id: row.id } });
}

/* ---- Dialog shared bits --------------------------------------------------------- */

const busy = ref(false);
const dialogError = autoHideRef('');

function messageOf(e, fallback) {
    return Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || fallback;
}

/** Records for a given date — the clock dialogs read who is in / open from it. */
async function recordsOn(day) {
    if (day === date.value && !filters.value.employee_id && !filters.value.status) return rows.value;
    const res = await HrApi.attendance({ date: day });
    return res.data;
}

/* ---- Manual clock in ------------------------------------------------------------ */

const clockIn = ref(null); // { date, time, employee_ids, notes, flagged }

async function openClockIn() {
    dialogError.value = '';
    clockIn.value = { date: date.value, time: nowTime(), employee_ids: [], notes: '', flagged: [] };
}

watch(() => clockIn.value?.date, async (day) => {
    if (!day) return;
    const records = await recordsOn(day);
    if (clockIn.value) clockIn.value.flagged = records.filter((r) => r.clock_in).map((r) => r.employee.id);
});

async function submitClockIn() {
    busy.value = true;
    dialogError.value = '';
    try {
        await HrApi.clockIn({
            date: clockIn.value.date,
            time: clockIn.value.time,
            employee_ids: clockIn.value.employee_ids,
            notes: clockIn.value.notes || null,
        });
        date.value = clockIn.value.date;
        clockIn.value = null;
        await load();
    } catch (e) {
        dialogError.value = messageOf(e, 'Could not clock in.');
    } finally {
        busy.value = false;
    }
}

/* ---- Manual clock out ----------------------------------------------------------- */

const clockOut = ref(null); // { date, time, employee_ids, notes, open: [] }

async function openClockOut() {
    dialogError.value = '';
    clockOut.value = { date: date.value, time: nowTime(), employee_ids: [], notes: '', open: [] };
}

watch(() => clockOut.value?.date, async (day) => {
    if (!day) return;
    const records = await recordsOn(day);
    if (clockOut.value) {
        clockOut.value.open = records
            .filter((r) => r.clock_in && !r.clock_out)
            .map((r) => ({ id: r.employee.id, name: r.employee.name, code: `In at ${time12(r.clock_in)}`, shift: r.shift?.name }));
        clockOut.value.employee_ids = clockOut.value.employee_ids.filter((id) => clockOut.value.open.some((o) => o.id === id));
    }
});

async function submitClockOut() {
    busy.value = true;
    dialogError.value = '';
    try {
        await HrApi.clockOut({
            date: clockOut.value.date,
            time: clockOut.value.time,
            employee_ids: clockOut.value.employee_ids,
            notes: clockOut.value.notes || null,
        });
        date.value = clockOut.value.date;
        clockOut.value = null;
        await load();
    } catch (e) {
        dialogError.value = messageOf(e, 'Could not clock out.');
    } finally {
        busy.value = false;
    }
}

/* ---- Add attendance / leave / day off ---------------------------------------------- */

const add = ref(null);

const ADD_TYPES = [
    { value: 'attendance', label: 'Attendance' },
    { value: 'leave', label: 'Leave' },
    { value: 'day_off', label: 'Day off' },
];

function openAdd() {
    dialogError.value = '';
    add.value = {
        type: 'attendance',
        mode: 'single',
        date: date.value,
        start_date: date.value,
        end_date: date.value,
        clock_in_time: '09:00',
        clock_out_time: '17:00',
        employee_ids: [],
        notes: '',
        flagged: [],
        checking: false,
    };
}

const addRange = computed(() => {
    if (!add.value) return null;
    return add.value.mode === 'single'
        ? { from: add.value.date, to: add.value.date }
        : { from: add.value.start_date, to: add.value.end_date };
});

watch(addRange, async (range) => {
    if (!range?.from || !range?.to || range.to < range.from) return;
    add.value.checking = true;
    try {
        const ids = await HrApi.attendanceExisting(range);
        if (add.value) add.value.flagged = ids;
    } finally {
        if (add.value) add.value.checking = false;
    }
}, { deep: true });

const addDays = computed(() => {
    if (!add.value || add.value.mode === 'single') return 1;
    const a = new Date(`${add.value.start_date}T00:00:00`);
    const b = new Date(`${add.value.end_date}T00:00:00`);
    return Math.max(0, Math.round((b - a) / 86400000) + 1);
});

async function submitAdd() {
    busy.value = true;
    dialogError.value = '';
    const f = add.value;
    try {
        await HrApi.bulkAttendance({
            type: f.type,
            mode: f.mode,
            date: f.mode === 'single' ? f.date : null,
            start_date: f.mode === 'range' ? f.start_date : null,
            end_date: f.mode === 'range' ? f.end_date : null,
            clock_in_time: f.type === 'attendance' ? f.clock_in_time : null,
            clock_out_time: f.type === 'attendance' ? f.clock_out_time || null : null,
            employee_ids: f.employee_ids,
            notes: f.notes || null,
        });
        add.value = null;
        await load();
    } catch (e) {
        dialogError.value = messageOf(e, 'Could not add the records.');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="space-y-6">
        <!-- Header -->
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="min-w-0">
                <h1 class="text-2xl font-semibold tracking-tight">Attendance</h1>
                <p class="text-sm text-muted-foreground">Track employee attendance and working hours</p>
            </div>
            <div class="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap sm:items-center sm:justify-end">
                <button v-if="canMark" class="btn-primary !h-9 justify-center" @click="openAdd"><Plus class="size-4" /> Add attendance</button>
                <button v-if="canMark" class="btn-outline !h-9 justify-center" @click="openClockOut"><LogOut class="size-4" /> Manual clock out</button>
                <button v-if="canMark" class="btn-outline !h-9 justify-center" @click="openClockIn"><LogIn class="size-4" /> Manual clock in</button>
                <router-link :to="{ name: 'hr.attendance.report' }" class="btn-outline !h-9 justify-center"><BarChart3 class="size-4" /> Report</router-link>
                <router-link :to="{ name: 'hr.attendance.settings' }" class="btn-outline !h-9 justify-center"><Settings2 class="size-4" /> Settings</router-link>
            </div>
        </div>

        <!-- Date bar -->
        <div class="card flex flex-col gap-3 !p-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-center gap-2">
                <button class="btn-outline !h-9 !w-9 shrink-0 !px-0" aria-label="Previous day" @click="moveDay(-1)"><ChevronLeft class="size-4" /></button>
                <div class="min-w-0 flex-1 sm:w-48 sm:flex-none"><DatePicker v-model="date" :clearable="false" @change="load" /></div>
                <button class="btn-outline !h-9 !w-9 shrink-0 !px-0" aria-label="Next day" @click="moveDay(1)"><ChevronRight class="size-4" /></button>
                <button class="btn-ghost !h-9 shrink-0 px-3 text-sm" :disabled="date === todayIso" @click="goToday">Today</button>
            </div>
            <p class="text-sm text-muted-foreground">
                {{ dateLabel }}
                <Loader2 v-if="loading" class="ml-1 inline size-3.5 animate-spin" />
            </p>
        </div>

        <!-- Figures (click one to filter) -->
        <KpiGrid :cols="4">
            <KpiCard label="Total expected" :value="s.employees || 0" tone="info" :icon="Users" :sub="`${s.not_marked || 0} not marked yet`" :loading="loading && !rows.length" />
            <button type="button" class="text-left" @click="filterStatus('present')">
                <KpiCard label="Present" :value="s.present || 0" tone="success" :icon="CheckCircle2" :sub="`${s.rate || 0}% attendance`" :loading="loading && !rows.length" />
            </button>
            <button type="button" class="text-left" @click="filterStatus('late')">
                <KpiCard label="Late" :value="s.late || 0" tone="warning" :icon="AlertTriangle" :sub="`${s.half_day || 0} half day · ${s.incomplete || 0} incomplete`" :loading="loading && !rows.length" />
            </button>
            <button type="button" class="text-left" @click="filterStatus('absent')">
                <KpiCard label="Absent" :value="s.absent || 0" tone="danger" :icon="XCircle" :sub="`${s.leave || 0} on leave · ${s.day_off || 0} off`" :loading="loading && !rows.length" />
            </button>
        </KpiGrid>

        <FilterBar v-model="filters" :fields="filterFields" @change="load" />

        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <!-- Records -->
        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            item-label="records"
            empty="No attendance records for this date."
            :on-row-click="open"
        >
            <template #cell-employee="{ row: r }">
                <div class="flex items-center gap-2.5">
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary/10 text-xs font-semibold text-primary">{{ initials(r.employee?.name) }}</span>
                    <div class="min-w-0">
                        <p class="truncate font-medium text-foreground">{{ r.employee?.name }}</p>
                        <p class="truncate text-xs text-muted-foreground">{{ positionLabel(r.employee?.position) }}</p>
                    </div>
                </div>
            </template>
            <template #cell-branch="{ row: r }">{{ r.branch || '—' }}</template>
            <template #cell-shift="{ row: r }">
                <ScheduleLabel :shift="r.shift" :schedule="r.schedule" />
            </template>
            <template #cell-clock_in="{ row: r }">
                <template v-if="r.clock_in">
                    <span class="inline-flex items-center gap-1 tabular-nums"><LogIn class="size-3 text-emerald-600" /> {{ time12(r.clock_in) }}</span>
                    <span class="block text-xs capitalize text-muted-foreground">{{ r.clock_in_method }}</span>
                </template>
                <span v-else class="text-muted-foreground">—</span>
            </template>
            <template #cell-clock_out="{ row: r }">
                <template v-if="r.clock_out">
                    <span class="inline-flex items-center gap-1 tabular-nums"><LogOut class="size-3 text-destructive" /> {{ time12(r.clock_out) }}</span>
                    <span class="block text-xs text-muted-foreground"><span class="capitalize">{{ r.clock_out_method }}</span><template v-if="r.clock_out_next_day"> · next day</template></span>
                </template>
                <span v-else class="text-muted-foreground">—</span>
            </template>
            <template #cell-work_minutes="{ row: r }"><span class="tabular-nums">{{ minutesLabel(r.work_minutes) }}</span></template>
            <template #cell-late_minutes="{ row: r }"><span class="tabular-nums" :class="r.late_minutes ? 'text-amber-700' : 'text-muted-foreground'">{{ minutesLabel(r.late_minutes) }}</span></template>
            <template #cell-overtime_minutes="{ row: r }"><span class="tabular-nums" :class="r.overtime_minutes ? 'text-sky-700' : 'text-muted-foreground'">{{ minutesLabel(r.overtime_minutes) }}</span></template>
            <template #cell-status="{ row: r }"><span :class="ATTENDANCE_BADGES[r.status] || 'badge-outline'">{{ ATTENDANCE_STATUSES[r.status] || r.status }}</span></template>
            <template #cell-row_actions="{ row: r }">
                <button class="btn-ghost !h-8 !w-8 !px-0" title="View details" aria-label="View details" @click.stop="open(r)"><Eye class="size-4" /></button>
            </template>
        </DataTable>

        <!-- Manual clock in -->
        <teleport to="body">
            <div v-if="clockIn" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="clockIn = null"></div>
                <div class="relative z-10 flex max-h-[calc(100svh-2rem)] w-full max-w-lg flex-col overflow-hidden rounded-xl border bg-card shadow-xl">
                    <div class="flex items-start justify-between gap-3 border-b px-5 py-4">
                        <div>
                            <h2 class="flex items-center gap-2 text-lg font-semibold"><LogIn class="size-5 text-emerald-600" /> Manual clock in</h2>
                            <p class="text-sm text-muted-foreground">Clock in one or more employees for the chosen date.</p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" aria-label="Close" @click="clockIn = null"><X class="size-4" /></button>
                    </div>
                    <div class="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-4">
                        <div class="grid grid-cols-2 gap-3">
                            <div><label class="label">Date</label><DatePicker v-model="clockIn.date" :clearable="false" /></div>
                            <div><label class="label">Time</label><TimePicker v-model="clockIn.time" :clearable="false" /></div>
                        </div>
                        <EmployeeMultiSelect v-model="clockIn.employee_ids" :employees="meta.employees" :flagged="clockIn.flagged" flag-label="Clocked in" />
                        <div><label class="label">Notes (optional)</label><textarea v-model="clockIn.notes" rows="2" class="input !h-auto py-2" placeholder="Applied to everyone selected…"></textarea></div>
                        <p v-if="dialogError" class="text-sm text-destructive">{{ dialogError }}</p>
                    </div>
                    <div class="flex justify-end gap-2 border-t bg-muted/30 px-5 py-3">
                        <button class="btn-ghost" @click="clockIn = null">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !clockIn.employee_ids.length || !clockIn.time" @click="submitClockIn">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> Clock in<template v-if="clockIn.employee_ids.length"> ({{ clockIn.employee_ids.length }})</template>
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Manual clock out -->
        <teleport to="body">
            <div v-if="clockOut" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="clockOut = null"></div>
                <div class="relative z-10 flex max-h-[calc(100svh-2rem)] w-full max-w-lg flex-col overflow-hidden rounded-xl border bg-card shadow-xl">
                    <div class="flex items-start justify-between gap-3 border-b px-5 py-4">
                        <div>
                            <h2 class="flex items-center gap-2 text-lg font-semibold"><LogOut class="size-5 text-destructive" /> Manual clock out</h2>
                            <p class="text-sm text-muted-foreground">Close the open clock-ins for the chosen date. A time before the clock-in is the next morning.</p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" aria-label="Close" @click="clockOut = null"><X class="size-4" /></button>
                    </div>
                    <div class="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-4">
                        <div class="grid grid-cols-2 gap-3">
                            <div><label class="label">Date clocked in</label><DatePicker v-model="clockOut.date" :clearable="false" /></div>
                            <div><label class="label">Clock-out time</label><TimePicker v-model="clockOut.time" :clearable="false" /></div>
                        </div>
                        <EmployeeMultiSelect v-model="clockOut.employee_ids" :employees="clockOut.open" empty-text="No one has an open clock-in on this date" />
                        <div><label class="label">Notes (optional)</label><textarea v-model="clockOut.notes" rows="2" class="input !h-auto py-2" placeholder="Applied to everyone selected…"></textarea></div>
                        <p v-if="dialogError" class="text-sm text-destructive">{{ dialogError }}</p>
                    </div>
                    <div class="flex justify-end gap-2 border-t bg-muted/30 px-5 py-3">
                        <button class="btn-ghost" @click="clockOut = null">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !clockOut.employee_ids.length || !clockOut.time" @click="submitClockOut">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> Clock out<template v-if="clockOut.employee_ids.length"> ({{ clockOut.employee_ids.length }})</template>
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Add attendance / leave / day off -->
        <teleport to="body">
            <div v-if="add" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="add = null"></div>
                <div class="relative z-10 flex max-h-[calc(100svh-2rem)] w-full max-w-lg flex-col overflow-hidden rounded-xl border bg-card shadow-xl">
                    <div class="flex items-start justify-between gap-3 border-b px-5 py-4">
                        <div>
                            <h2 class="flex items-center gap-2 text-lg font-semibold"><Plus class="size-5 text-primary" /> Add attendance</h2>
                            <p class="text-sm text-muted-foreground">Record attendance, leave or a day off for one or more employees.</p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" aria-label="Close" @click="add = null"><X class="size-4" /></button>
                    </div>
                    <div class="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-4">
                        <div class="grid gap-3 sm:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                            <div>
                                <label class="label">Type</label>
                                <div class="inline-flex w-full rounded-md border p-0.5">
                                    <button
                                        v-for="t in ADD_TYPES"
                                        :key="t.value"
                                        type="button"
                                        class="flex-1 rounded-sm px-2 py-1.5 text-sm font-medium transition-colors"
                                        :class="add.type === t.value ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground'"
                                        @click="add.type = t.value"
                                    >{{ t.label }}</button>
                                </div>
                            </div>
                            <div>
                                <label class="label">Period</label>
                                <div class="inline-flex w-full rounded-md bg-muted p-1">
                                    <button
                                        v-for="m in [{ value: 'single', label: 'Single' }, { value: 'range', label: 'Range' }]"
                                        :key="m.value"
                                        type="button"
                                        class="flex-1 rounded-sm px-2 py-1 text-sm font-medium transition-colors"
                                        :class="add.mode === m.value ? 'bg-background shadow-sm' : 'text-muted-foreground hover:text-foreground'"
                                        @click="add.mode = m.value"
                                    >{{ m.label }}</button>
                                </div>
                            </div>
                        </div>

                        <div v-if="add.mode === 'single'"><label class="label">Date</label><DatePicker v-model="add.date" :clearable="false" /></div>
                        <div v-else class="grid grid-cols-2 gap-3">
                            <div><label class="label">Start date</label><DatePicker v-model="add.start_date" :clearable="false" /></div>
                            <div><label class="label">End date</label><DatePicker v-model="add.end_date" :clearable="false" /></div>
                            <p class="col-span-2 flex items-center gap-1.5 text-xs text-muted-foreground"><CalendarRange class="size-3.5" /> {{ addDays }} day(s)</p>
                        </div>

                        <div v-if="add.type === 'attendance'" class="grid grid-cols-2 gap-3">
                            <div><label class="label">Check in</label><TimePicker v-model="add.clock_in_time" :clearable="false" /></div>
                            <div><label class="label">Check out</label><TimePicker v-model="add.clock_out_time" placeholder="Still in" /></div>
                            <p class="col-span-2 text-xs text-muted-foreground">Late, overtime and full or half day are worked out from each person's rostered shift.</p>
                        </div>

                        <div class="relative">
                            <Loader2 v-if="add.checking" class="absolute right-0 top-0 size-3.5 animate-spin text-muted-foreground" />
                            <EmployeeMultiSelect v-model="add.employee_ids" :employees="meta.employees" :flagged="add.flagged" />
                        </div>
                        <p v-if="add.flagged.some((id) => add.employee_ids.includes(id))" class="text-xs text-amber-700">
                            Days that already have a record are skipped, not overwritten.
                        </p>

                        <div><label class="label">Notes (optional)</label><textarea v-model="add.notes" rows="2" class="input !h-auto py-2" placeholder="Applied to every record…"></textarea></div>
                        <p v-if="dialogError" class="text-sm text-destructive">{{ dialogError }}</p>
                    </div>
                    <div class="flex justify-end gap-2 border-t bg-muted/30 px-5 py-3">
                        <button class="btn-ghost" @click="add = null">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !add.employee_ids.length || (add.type === 'attendance' && !add.clock_in_time) || !addDays" @click="submitAdd">
                            <Loader2 v-if="busy" class="size-4 animate-spin" />
                            Save<template v-if="add.employee_ids.length"> ({{ add.employee_ids.length * addDays }})</template>
                        </button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
