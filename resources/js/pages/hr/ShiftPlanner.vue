<script setup>
import { computed, onMounted, ref } from 'vue';
import { HrApi } from '@/lib/admin';
import { useAuthStore } from '@/stores/auth';
import DataTable from '@/components/DataTable.vue';
import DatePicker from '@/components/DatePicker.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import {
    CalendarCheck, CalendarOff, CalendarRange, ChevronLeft, ChevronRight, CircleDashed, Copy, Loader2,
    Plus, Settings2, Users, X,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * The weekly roster: employees down the side, Monday to Sunday across. Each
 * cell is a shift, a day off, or not planned yet. Click a cell to change it.
 * The active branch comes from the top navigation; the rest filter the week
 * already loaded.
 */

const auth = useAuthStore();
const canAssign = computed(() => auth.can('hr.shifts.assign'));

const week = ref(null); // { week_start, week_end, days, employees, shifts, schedule, branches }
const weekStart = ref(null);
const loading = ref(true);
const busy = ref(false);
const error = autoHideRef('');
// Failures inside a dialog are shown in that dialog, not on the page behind it.
const dialogError = autoHideRef('');

const pad = (n) => String(n).padStart(2, '0');
const iso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const parse = (s) => new Date(`${s}T00:00:00`);
const todayIso = iso(new Date());

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        week.value = await HrApi.roster({
            week_start: weekStart.value || undefined,
        });
        weekStart.value = week.value.week_start;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the roster.';
    } finally {
        loading.value = false;
    }
}

/* ---- Week ------------------------------------------------------------------ */

function moveWeek(delta) {
    const d = parse(weekStart.value);
    d.setDate(d.getDate() + delta * 7);
    weekStart.value = iso(d);
    load();
}

function goToDate(value) {
    if (!value) return;
    weekStart.value = value; // the server snaps it to that week's Monday
    load();
}

function thisWeek() {
    weekStart.value = null;
    load();
}

const isThisWeek = computed(() => week.value?.days?.includes(todayIso));

const rangeLabel = computed(() => {
    if (!week.value) return '…';
    const opts = { day: 'numeric', month: 'short' };
    return `${parse(week.value.week_start).toLocaleDateString('en-GB', opts)} – ${parse(week.value.week_end).toLocaleDateString('en-GB', { ...opts, year: 'numeric' })}`;
});

const days = computed(() =>
    (week.value?.days || []).map((d) => {
        const date = parse(d);
        return {
            iso: d,
            name: date.toLocaleDateString('en-GB', { weekday: 'short' }),
            label: date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' }),
            isToday: d === todayIso,
            isPast: d < todayIso,
        };
    })
);

// On a phone the week does not fit, so one day is shown at a time.
const activeDay = ref(null);
const mobileDay = computed(() =>
    days.value.find((d) => d.iso === activeDay.value) || days.value.find((d) => d.isToday) || days.value[0] || null
);

/* ---- Filters ------------------------------------------------------------------ */

const filters = ref({ q: '', position: '', shift_id: '', planning: '' });

const positionLabel = (p) => (p ? p.charAt(0).toUpperCase() + p.slice(1).replace(/_/g, ' ') : '');

const filterFields = computed(() => {
    const fields = [{ key: 'q', type: 'search', placeholder: 'Employee name…' }];

    const positions = [...new Set((week.value?.employees || []).map((e) => e.position).filter(Boolean))];
    fields.push(
        {
            key: 'position',
            type: 'select',
            label: 'Position',
            any: 'Every position',
            options: positions.map((p) => ({ value: p, label: positionLabel(p) })),
        },
        {
            key: 'shift_id',
            type: 'select',
            label: 'Shift',
            any: 'Any shift',
            options: (week.value?.shifts || []).map((s) => ({ value: s.id, label: s.name })),
        },
        {
            key: 'planning',
            type: 'select',
            label: 'Planning',
            any: 'Everyone',
            options: [
                { value: 'gaps', label: 'Has days not planned' },
                { value: 'complete', label: 'Whole week planned' },
            ],
        },
    );

    return fields;
});

const entry = (employee, date) => week.value?.schedule?.[employee.row_key || employee.id]?.[date] || null;
const unplanned = (e) => (week.value?.days || []).filter((d) => !entry(e, d)).length;

const employees = computed(() => {
    const { q, position, shift_id: shiftId, planning } = filters.value;
    const term = q.trim().toLowerCase();

    return (week.value?.employees || []).filter((e) =>
        (!term || e.name.toLowerCase().includes(term))
        && (!position || e.position === position)
        && (!shiftId || week.value.days.some((d) => String(entry(e, d)?.shift_id) === String(shiftId)))
        && (!planning || (planning === 'gaps' ? unplanned(e) > 0 : unplanned(e) === 0)));
});

/* ---- Figures --------------------------------------------------------------------- */

// Counted over the employees on screen, so the figures follow the filters.
const stats = computed(() => {
    let onShift = 0;
    let off = 0;
    let hours = 0;
    const perDay = {};

    for (const e of employees.value) {
        for (const d of week.value.days) {
            const x = entry(e, d);
            if (x?.shift_id) {
                onShift++;
                hours += Number(x.shift?.paid_hours || 0);
                perDay[d] = (perDay[d] || 0) + 1;
            } else if (x?.is_day_off) {
                off++;
            }
        }
    }

    const slots = employees.value.length * 7;
    const open = slots - onShift - off;

    return {
        onShift,
        off,
        open,
        hours: Math.round(hours * 10) / 10,
        coverage: slots ? Math.round(((slots - open) / slots) * 100) : 0,
        perDay,
    };
});

/* ---- Display helpers -------------------------------------------------------------- */

/** "13:30" → "1:30 PM" */
function time12(t) {
    if (!t) return '';
    const [h, m] = t.split(':').map(Number);
    return `${h % 12 || 12}:${pad(m)} ${h >= 12 ? 'PM' : 'AM'}`;
}

const initials = (name) => name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0].toUpperCase()).join('');

/* ---- Assign a day -------------------------------------------------------------------- */

const cell = ref(null); // { employee, date, dayLabel, choice, notes, existing }

function openCell(employee, day) {
    if (!canAssign.value) return;
    dialogError.value = '';
    const x = entry(employee, day.iso);
    cell.value = {
        employee,
        date: day.iso,
        dayLabel: `${day.name} ${day.label}`,
        choice: x ? (x.shift_id ?? 'off') : week.value.shifts[0]?.id ?? 'off',
        notes: x?.notes || '',
        existing: Boolean(x),
    };
}

async function saveCell() {
    busy.value = true;
    dialogError.value = '';
    try {
        await HrApi.assignShift({
            employee_id: cell.value.employee.id,
            business_date: cell.value.date,
            shift_id: cell.value.choice === 'off' ? null : cell.value.choice,
            notes: cell.value.notes || null,
        });
        cell.value = null;
        await load();
    } catch (e) {
        dialogError.value = Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || 'Could not save that day.';
    } finally {
        busy.value = false;
    }
}

async function clearCell() {
    busy.value = true;
    try {
        await HrApi.clearRosterDay({ employee_id: cell.value.employee.id, business_date: cell.value.date });
        cell.value = null;
        await load();
    } finally {
        busy.value = false;
    }
}

/* ---- Copy last week -------------------------------------------------------------------- */

const confirmCopy = ref(false);

async function copyLastWeek() {
    busy.value = true;
    error.value = '';
    try {
        const d = parse(week.value.week_start);
        d.setDate(d.getDate() - 7);
        await HrApi.copyRosterWeek({
            source_week: iso(d),
            target_week: week.value.week_start,
        });
        confirmCopy.value = false;
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not copy last week.';
        confirmCopy.value = false;
    } finally {
        busy.value = false;
    }
}

// The week grid is the shared DataTable: a sticky employee column, then one
// column per day keyed by its ISO date (slots #head-<iso> / #cell-<iso>).
// Today's column is tinted and past days fade, as on the mobile list.
const gridColumns = computed(() => [
    { key: 'employee', label: 'Employee', width: 'w-48 lg:w-60', headerClass: 'sticky left-0 z-10 border-r !bg-muted', cellClass: 'sticky left-0 z-10 border-r !bg-card !px-3 !py-2' },
    ...days.value.map((d) => ({
        key: d.iso,
        label: `${d.name} ${d.label}`,
        align: 'center',
        headerClass: `!px-1 !py-2 ${d.isToday ? '!bg-primary/10' : ''}`,
        cellClass: `!p-1 ${d.isToday ? '!bg-primary/5' : ''} ${d.isPast ? 'opacity-70' : ''}`,
    })),
]);
</script>

<template>
    <div class="space-y-6">
        <!-- Header -->
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="min-w-0">
                <h1 class="text-2xl font-semibold tracking-tight">Shift planner</h1>
                <p class="text-sm text-muted-foreground">Who works which shift, week by week</p>
            </div>
            <div class="grid grid-cols-2 gap-2 sm:flex sm:items-center">
                <router-link :to="{ name: 'hr.shifts' }" class="btn-outline !h-9 justify-center"><Settings2 class="size-4" /> Manage shifts</router-link>
                <button v-if="canAssign" class="btn-primary !h-9 justify-center" :disabled="!week || busy" @click="confirmCopy = true"><Copy class="size-4" /> Copy last week</button>
            </div>
        </div>

        <KpiGrid :cols="4">
            <KpiCard label="Staff" :value="employees.length" tone="brand" :icon="Users" sub="on this roster" :loading="loading && !week" />
            <KpiCard label="On shift" :value="stats.onShift" tone="success" :icon="CalendarCheck" :sub="`${stats.hours} hours this week`" :loading="loading && !week" />
            <KpiCard label="Days off" :value="stats.off" tone="info" :icon="CalendarOff" sub="given this week" :loading="loading && !week" />
            <KpiCard label="Not planned" :value="stats.open" :tone="stats.open ? 'warning' : 'muted'" :icon="CircleDashed" :sub="`${stats.coverage}% of the week planned`" :loading="loading && !week" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="filterFields" />

        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <div class="overflow-hidden rounded-xl border bg-card shadow-sm">
            <!-- Week toolbar -->
            <div class="flex flex-col gap-3 border-b p-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex items-center gap-2">
                    <button class="btn-outline !h-9 !w-9 shrink-0 !px-0" aria-label="Previous week" :disabled="loading" @click="moveWeek(-1)"><ChevronLeft class="size-4" /></button>
                    <div class="min-w-0 flex-1 text-center sm:w-48 sm:flex-none">
                        <p class="truncate text-sm font-semibold tabular-nums">{{ rangeLabel }}</p>
                        <p class="flex items-center justify-center gap-1 text-[11px] text-muted-foreground">
                            <Loader2 v-if="loading && week" class="size-3 animate-spin" />
                            {{ isThisWeek ? 'This week' : 'Week' }}
                        </p>
                    </div>
                    <button class="btn-outline !h-9 !w-9 shrink-0 !px-0" aria-label="Next week" :disabled="loading" @click="moveWeek(1)"><ChevronRight class="size-4" /></button>
                    <button class="btn-ghost !h-9 shrink-0 px-3 text-sm" :disabled="isThisWeek" @click="thisWeek">Today</button>
                </div>

                <div class="flex items-center gap-3">
                    <div v-if="week?.shifts?.length" class="hidden flex-wrap items-center gap-x-3 gap-y-1 text-xs xl:flex">
                        <span v-for="s in week.shifts" :key="s.id" class="inline-flex items-center gap-1.5">
                            <span class="size-2.5 rounded-sm" :style="{ backgroundColor: s.color }"></span>{{ s.name }}
                        </span>
                        <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-muted-foreground/30"></span>Day off</span>
                    </div>
                    <div class="w-full sm:w-44"><DatePicker :model-value="weekStart" placeholder="Jump to a date" :clearable="false" @update:model-value="goToDate" /></div>
                </div>
            </div>

            <p v-if="week && !week.shifts.length" class="border-b bg-amber-50 px-4 py-2 text-sm text-amber-800">
                No active shifts yet — <router-link :to="{ name: 'hr.shifts' }" class="font-medium underline">add one</router-link> to start planning.
            </p>

            <div v-if="loading && !week" class="flex h-32 items-center justify-center text-muted-foreground"><Loader2 class="size-5 animate-spin" /></div>
            <p v-else-if="!employees.length" class="flex h-32 items-center justify-center px-4 text-center text-sm text-muted-foreground">
                {{ week?.employees?.length ? 'No one matches these filters.' : 'No active staff to plan.' }}
            </p>

            <template v-else>
                <!-- Phone: one day at a time -->
                <div class="md:hidden">
                    <div class="flex gap-1.5 overflow-x-auto border-b p-2">
                        <button
                            v-for="d in days"
                            :key="d.iso"
                            type="button"
                            class="flex min-w-[3.25rem] shrink-0 flex-col items-center rounded-lg border px-2 py-1.5 transition-colors"
                            :class="mobileDay?.iso === d.iso ? 'border-primary bg-primary text-primary-foreground' : d.isToday ? 'border-primary/40 text-primary' : 'hover:bg-muted'"
                            @click="activeDay = d.iso"
                        >
                            <span class="text-[10px] font-medium uppercase">{{ d.name }}</span>
                            <span class="text-sm font-semibold">{{ d.label.split(' ')[0] }}</span>
                            <span class="text-[10px] tabular-nums opacity-80">{{ stats.perDay[d.iso] || 0 }} on</span>
                        </button>
                    </div>
                    <ul class="divide-y">
                        <li v-for="e in employees" :key="e.row_key || e.id" class="flex items-center gap-3 px-3 py-2.5">
                            <span class="flex size-9 shrink-0 items-center justify-center rounded-full bg-primary/10 text-xs font-semibold text-primary">{{ initials(e.name) }}</span>
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-medium text-foreground">{{ e.name }}</p>
                                <p class="truncate text-xs text-muted-foreground">{{ positionLabel(e.position) }}</p>
                            </div>
                            <button
                                type="button"
                                class="flex h-12 w-32 shrink-0 flex-col items-center justify-center rounded-md px-1.5 text-center transition"
                                :class="[
                                        canAssign ? 'cursor-pointer hover:brightness-95' : 'cursor-default',
                                        !entry(e, mobileDay.iso) ? 'border border-dashed border-border/70 hover:border-primary/40 hover:bg-primary/5' : '',
                                    ]"
                                    :style="entry(e, mobileDay.iso)?.shift ? {
                                        backgroundColor: entry(e, mobileDay.iso).shift.color + '1f',
                                        borderLeft: `3px solid ${entry(e, mobileDay.iso).shift.color}`,
                                    } : null"
                                @click="openCell(e, mobileDay)"
                            >
                                <template v-if="entry(e, mobileDay.iso)?.shift">
                                    <span class="w-full truncate text-xs font-semibold text-foreground">{{ entry(e, mobileDay.iso).shift.name }}</span>
                                    <span class="w-full truncate text-[10px] text-muted-foreground">{{ time12(entry(e, mobileDay.iso).shift.starts_at) }} – {{ time12(entry(e, mobileDay.iso).shift.ends_at) }}</span>
                                </template>
                                <span v-else-if="entry(e, mobileDay.iso)?.is_day_off" class="flex h-full w-full items-center justify-center rounded-md bg-muted text-xs font-medium text-muted-foreground">Day off</span>
                                <span v-else class="inline-flex items-center gap-1 text-xs text-muted-foreground"><Plus v-if="canAssign" class="size-3.5" /> Not planned</span>
                            </button>
                        </li>
                    </ul>
                </div>

                <!-- Tablet and up: the whole week -->
                <div class="hidden md:block">
                    <DataTable
                        :columns="gridColumns"
                        :rows="employees"
                        :row-key="(e) => e.row_key || e.id"
                        :page-size="0"
                        max-height=""
                        table-class="min-w-[860px] table-fixed"
                        item-label="employees"
                    >
                        <template v-for="d in days" :key="`head-${d.iso}`" #[`head-${d.iso}`]>
                            <div :class="d.isToday ? 'text-primary' : ''">{{ d.name }}</div>
                            <div class="text-sm font-semibold" :class="d.isToday ? 'text-primary' : d.isPast ? 'text-muted-foreground' : 'text-foreground'">{{ d.label }}</div>
                        </template>

                        <template #cell-employee="{ row: e }">
                            <div class="flex items-center gap-2.5">
                                <span class="hidden size-8 shrink-0 items-center justify-center rounded-full bg-primary/10 text-xs font-semibold text-primary lg:flex">{{ initials(e.name) }}</span>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate font-medium text-foreground">{{ e.name }}</p>
                                    <p class="truncate text-xs text-muted-foreground">{{ positionLabel(e.position) }}<template v-if="e.branch"> · {{ e.branch }}</template></p>
                                </div>
                                <span v-if="unplanned(e)" class="shrink-0 rounded-full bg-amber-100 px-1.5 text-[11px] font-medium tabular-nums text-amber-700" :title="`${unplanned(e)} day(s) not planned`">{{ unplanned(e) }}</span>
                            </div>
                        </template>

                        <template v-for="d in days" :key="`cell-${d.iso}`" #[`cell-${d.iso}`]="{ row: e }">
                            <button
                                type="button"
                                class="group flex h-14 w-full flex-col items-center justify-center rounded-md px-1.5 text-center transition"
                                :class="[
                                    canAssign ? 'cursor-pointer hover:brightness-95' : 'cursor-default',
                                    !entry(e, d.iso) ? 'border border-dashed border-border/70 hover:border-primary/40 hover:bg-primary/5' : '',
                                ]"
                                :style="entry(e, d.iso)?.shift ? {
                                    backgroundColor: entry(e, d.iso).shift.color + '1f',
                                    borderLeft: `3px solid ${entry(e, d.iso).shift.color}`,
                                } : null"
                                :title="entry(e, d.iso)?.notes || ''"
                                @click="openCell(e, d)"
                            >
                                <template v-if="entry(e, d.iso)?.shift">
                                    <span class="w-full truncate text-xs font-semibold text-foreground">{{ entry(e, d.iso).shift.name }}</span>
                                    <span class="w-full truncate text-[10px] text-muted-foreground">{{ time12(entry(e, d.iso).shift.starts_at) }} – {{ time12(entry(e, d.iso).shift.ends_at) }}</span>
                                </template>
                                <span v-else-if="entry(e, d.iso)?.is_day_off" class="flex h-full w-full items-center justify-center rounded-md bg-muted text-xs font-medium text-muted-foreground">Day off</span>
                                <Plus v-else-if="canAssign" class="size-4 text-muted-foreground/40 transition group-hover:text-primary" />
                            </button>
                        </template>

                        <template #footer>
                            <tr class="text-xs">
                                <td class="sticky left-0 z-10 border-r !bg-muted !px-3 !py-2 font-semibold text-muted-foreground">On shift</td>
                                <td v-for="d in days" :key="d.iso" class="!px-1 !py-2 text-center">
                                    <span class="font-semibold tabular-nums">{{ stats.perDay[d.iso] || 0 }}</span>
                                    <span class="text-muted-foreground"> / {{ employees.length }}</span>
                                </td>
                            </tr>
                        </template>
                    </DataTable>
                </div>
            </template>
        </div>

        <!-- Assign a day -->
        <teleport to="body">
            <div v-if="cell" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="cell = null"></div>
                <div class="card relative z-10 w-full max-w-md sm:max-h-[calc(100svh-2rem)] sm:overflow-y-auto">
                    <div class="flex items-start justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-primary/10 text-sm font-semibold text-primary">{{ initials(cell.employee.name) }}</span>
                            <div>
                                <h2 class="text-base font-semibold text-foreground">{{ cell.employee.name }}</h2>
                                <p class="flex items-center gap-1.5 text-sm text-muted-foreground"><CalendarRange class="size-3.5" /> {{ cell.dayLabel }}</p>
                            </div>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" aria-label="Close" @click="cell = null"><X class="size-4" /></button>
                    </div>

                    <p class="mt-5 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Works</p>
                    <div class="mt-2 space-y-2" role="radiogroup" aria-label="Shift">
                        <button
                            v-for="s in week.shifts"
                            :key="s.id"
                            type="button"
                            role="radio"
                            :aria-checked="cell.choice === s.id"
                            class="flex w-full items-center gap-3 rounded-lg border px-3 py-2.5 text-left transition-colors"
                            :class="cell.choice === s.id ? 'border-primary bg-primary/5 ring-1 ring-primary/30' : 'hover:bg-muted/50'"
                            @click="cell.choice = s.id"
                        >
                            <span class="size-3 shrink-0 rounded-full" :style="{ backgroundColor: s.color }"></span>
                            <span class="flex-1 font-medium text-foreground">{{ s.name }}</span>
                            <span class="text-xs tabular-nums text-muted-foreground">{{ time12(s.starts_at) }} – {{ time12(s.ends_at) }}</span>
                        </button>
                        <button
                            type="button"
                            role="radio"
                            :aria-checked="cell.choice === 'off'"
                            class="flex w-full items-center gap-3 rounded-lg border px-3 py-2.5 text-left transition-colors"
                            :class="cell.choice === 'off' ? 'border-primary bg-primary/5 ring-1 ring-primary/30' : 'hover:bg-muted/50'"
                            @click="cell.choice = 'off'"
                        >
                            <span class="size-3 shrink-0 rounded-full bg-muted-foreground/30"></span>
                            <span class="flex-1 font-medium text-foreground">Day off</span>
                        </button>
                    </div>

                    <div class="mt-4">
                        <label class="label">Note</label>
                        <input v-model="cell.notes" class="input" maxlength="255" placeholder="Optional — e.g. covering for Ali" />
                    </div>

                    <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>
                    <div class="mt-6 flex flex-wrap items-center justify-end gap-2">
                        <button v-if="cell.existing" class="btn-ghost mr-auto text-destructive hover:text-destructive" :disabled="busy" @click="clearCell">Clear day</button>
                        <button class="btn-ghost" @click="cell = null">Cancel</button>
                        <button class="btn-primary" :disabled="busy" @click="saveCell">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> Save
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Copy last week -->
        <teleport to="body">
            <div v-if="confirmCopy" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="confirmCopy = false"></div>
                <div class="card relative z-10 w-full max-w-md">
                    <h2 class="text-lg font-semibold text-foreground">Copy last week?</h2>
                    <p class="mt-2 text-sm text-muted-foreground">
                        Last week's shifts and days off are repeated on {{ rangeLabel }}.
                        Days already planned this week are overwritten where last week had them.
                    </p>
                    <div class="mt-6 flex justify-end gap-2">
                        <button class="btn-ghost" @click="confirmCopy = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy" @click="copyLastWeek">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> Copy week
                        </button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
