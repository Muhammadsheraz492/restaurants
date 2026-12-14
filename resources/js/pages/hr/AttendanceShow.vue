<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { HrApi, ATTENDANCE_STATUSES, ATTENDANCE_BADGES, minutesLabel, time12 } from '@/lib/admin';
import { useAuthStore } from '@/stores/auth';
import DatePicker from '@/components/DatePicker.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import TimePicker from '@/components/TimePicker.vue';
import {
    ArrowLeft, BarChart3, CalendarClock, Clock, History, Loader2, LogIn, LogOut, Pencil, StickyNote, Trash2,
    UserRound,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/** One attendance record: what was clocked, how it was measured, and a correction form. */

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const canEdit = computed(() => auth.can('hr.attendance.edit'));

const record = ref(null);
const loading = ref(true);
const error = autoHideRef('');
const editing = ref(false);
const busy = ref(false);
const form = ref({});
const confirmDelete = ref(false);

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        record.value = await HrApi.attendanceRecord(route.params.id);
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the record.';
    } finally {
        loading.value = false;
    }
}

const statusOptions = [
    { value: 'auto', label: 'Automatic — from the clock times' },
    ...Object.entries(ATTENDANCE_STATUSES).map(([value, label]) => ({ value, label })),
];

function startEdit() {
    const r = record.value;
    form.value = {
        business_date: r.business_date,
        status: 'auto',
        clock_in_time: r.clock_in || '',
        clock_out_time: r.clock_out || '',
        notes: r.notes || '',
    };
    error.value = '';
    editing.value = true;
}

async function save() {
    busy.value = true;
    error.value = '';
    try {
        record.value = await HrApi.updateAttendance(record.value.id, {
            ...form.value,
            clock_in_time: form.value.clock_in_time || null,
            clock_out_time: form.value.clock_in_time ? form.value.clock_out_time || null : null,
            notes: form.value.notes || null,
        });
        editing.value = false;
    } catch (e) {
        error.value = Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || 'Could not save the record.';
    } finally {
        busy.value = false;
    }
}

async function remove() {
    busy.value = true;
    try {
        await HrApi.deleteAttendance(record.value.id);
        router.replace({ name: 'hr.attendance' });
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not remove the record.';
        confirmDelete.value = false;
    } finally {
        busy.value = false;
    }
}

const dateLabel = computed(() =>
    record.value
        ? new Date(`${record.value.business_date}T00:00:00`).toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
        : ''
);

const positionLabel = (p) => (p ? p.charAt(0).toUpperCase() + p.slice(1).replace(/_/g, ' ') : '—');
const methodLabel = (m) => (m ? m.charAt(0).toUpperCase() + m.slice(1) : '—');

const metrics = computed(() => {
    const r = record.value;
    if (!r) return [];
    return [
        { label: 'Work hours', value: minutesLabel(r.work_minutes), tone: 'text-foreground' },
        { label: 'Break', value: minutesLabel(r.break_minutes), tone: 'text-foreground' },
        { label: 'Late', value: minutesLabel(r.late_minutes), tone: r.late_minutes ? 'text-amber-700' : 'text-muted-foreground' },
        { label: 'Early leave', value: minutesLabel(r.early_leave_minutes), tone: r.early_leave_minutes ? 'text-amber-700' : 'text-muted-foreground' },
        { label: 'Overtime', value: minutesLabel(r.overtime_minutes), tone: r.overtime_minutes ? 'text-sky-700' : 'text-muted-foreground' },
    ];
});
</script>

<template>
    <div class="space-y-6">
        <div v-if="loading" class="flex items-center gap-2 text-sm text-muted-foreground"><Loader2 class="size-4 animate-spin" /> Loading…</div>

        <template v-else-if="record">
            <!-- Header -->
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex min-w-0 items-start gap-3">
                    <button class="btn-outline !h-9 !w-9 shrink-0 !px-0" aria-label="Back to attendance" @click="router.push({ name: 'hr.attendance' })"><ArrowLeft class="size-4" /></button>
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h1 class="truncate text-2xl font-semibold tracking-tight">{{ record.employee?.name }}</h1>
                            <span :class="ATTENDANCE_BADGES[record.status] || 'badge-outline'">{{ ATTENDANCE_STATUSES[record.status] }}</span>
                        </div>
                        <p class="text-sm text-muted-foreground">{{ dateLabel }}</p>
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-2 sm:flex sm:items-center">
                    <template v-if="!editing">
                        <router-link v-if="record.employee" :to="{ name: 'hr.attendance.employee', params: { id: record.employee.id } }" class="btn-outline !h-9 justify-center"><BarChart3 class="size-4" /> Their attendance</router-link>
                        <button v-if="canEdit" class="btn-primary !h-9 justify-center" @click="startEdit"><Pencil class="size-4" /> Edit</button>
                    </template>
                    <template v-else>
                        <button class="btn-outline !h-9 justify-center" @click="editing = false">Cancel</button>
                        <button class="btn-primary !h-9 justify-center" :disabled="busy" @click="save"><Loader2 v-if="busy" class="size-4 animate-spin" /> Save changes</button>
                    </template>
                </div>
            </div>

            <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

            <div class="grid gap-4 lg:grid-cols-3">
                <div class="space-y-4 lg:col-span-2">
                    <!-- Edit form -->
                    <section v-if="editing" class="card space-y-4 !p-4">
                        <h2 class="flex items-center gap-2 text-base font-semibold"><Pencil class="size-4 text-muted-foreground" /> Correct this record</h2>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <div><label class="label">Date</label><DatePicker v-model="form.business_date" :clearable="false" /></div>
                            <div><label class="label">Status</label><SearchableSelect v-model="form.status" :options="statusOptions" :clearable="false" /></div>
                            <div><label class="label">Clock in</label><TimePicker v-model="form.clock_in_time" placeholder="Not clocked in" /></div>
                            <div><label class="label">Clock out</label><TimePicker v-model="form.clock_out_time" placeholder="Not clocked out" :disabled="!form.clock_in_time" /></div>
                            <div class="sm:col-span-2"><label class="label">Notes</label><textarea v-model="form.notes" rows="3" class="input !h-auto py-2"></textarea></div>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            A clock-out earlier than the clock-in is taken as the next morning. With the status on Automatic,
                            late, overtime and full or half day are worked out again from the rostered shift.
                        </p>
                    </section>

                    <!-- Clock in / out -->
                    <section class="card !p-0">
                        <h2 class="flex items-center gap-2 border-b px-4 py-3 text-base font-semibold"><Clock class="size-4 text-muted-foreground" /> Clock in &amp; out</h2>
                        <div class="grid divide-y sm:grid-cols-2 sm:divide-x sm:divide-y-0">
                            <div class="px-4 py-3">
                                <p class="flex items-center gap-1.5 text-xs font-medium uppercase tracking-wide text-muted-foreground"><LogIn class="size-3.5 text-emerald-600" /> Clock in</p>
                                <p class="mt-1 text-xl font-semibold tabular-nums">{{ time12(record.clock_in) }}</p>
                                <p class="text-xs text-muted-foreground">Method: {{ methodLabel(record.clock_in_method) }}</p>
                            </div>
                            <div class="px-4 py-3">
                                <p class="flex items-center gap-1.5 text-xs font-medium uppercase tracking-wide text-muted-foreground"><LogOut class="size-3.5 text-destructive" /> Clock out</p>
                                <p class="mt-1 text-xl font-semibold tabular-nums">
                                    {{ time12(record.clock_out) }}
                                    <span v-if="record.clock_out_next_day" class="text-xs font-normal text-muted-foreground">next day</span>
                                </p>
                                <p class="text-xs text-muted-foreground">Method: {{ methodLabel(record.clock_out_method) }}</p>
                            </div>
                        </div>
                    </section>

                    <!-- Metrics -->
                    <section class="card !p-0">
                        <h2 class="flex items-center gap-2 border-b px-4 py-3 text-base font-semibold"><CalendarClock class="size-4 text-muted-foreground" /> Time worked</h2>
                        <div class="grid grid-cols-2 gap-px bg-border sm:grid-cols-5">
                            <div v-for="m in metrics" :key="m.label" class="bg-card px-4 py-3">
                                <p class="text-xs text-muted-foreground">{{ m.label }}</p>
                                <p class="mt-1 text-lg font-semibold tabular-nums" :class="m.tone">{{ m.value }}</p>
                            </div>
                        </div>
                    </section>

                    <!-- Notes -->
                    <section v-if="!editing" class="card !p-0">
                        <h2 class="flex items-center gap-2 border-b px-4 py-3 text-base font-semibold"><StickyNote class="size-4 text-muted-foreground" /> Notes</h2>
                        <p class="whitespace-pre-wrap px-4 py-3 text-sm" :class="record.notes ? '' : 'text-muted-foreground'">{{ record.notes || 'No notes.' }}</p>
                    </section>
                </div>

                <div class="space-y-4">
                    <!-- Shift -->
                    <section class="card !p-0">
                        <h2 class="flex items-center gap-2 border-b px-4 py-3 text-base font-semibold"><CalendarClock class="size-4 text-muted-foreground" /> Shift</h2>
                        <div class="px-4 py-3 text-sm">
                            <template v-if="record.shift">
                                <p class="flex items-center gap-2 font-medium"><span class="size-2.5 rounded-full" :style="{ backgroundColor: record.shift.color }"></span>{{ record.shift.name }}</p>
                                <p class="mt-1 text-muted-foreground">{{ time12(record.shift.starts_at) }} – {{ time12(record.shift.ends_at) }} · {{ record.shift.paid_hours }}h paid</p>
                                <p class="mt-2 text-xs text-muted-foreground">Late, early leave, overtime and full or half day are measured against this shift.</p>
                            </template>
                            <p v-else-if="record.schedule?.source === 'off'" class="text-muted-foreground">Rostered day off — any time worked counts as overtime.</p>
                            <template v-else-if="record.schedule?.source === 'business'">
                                <p class="font-medium">Business hours</p>
                                <p class="mt-1 text-muted-foreground">{{ time12(record.schedule.starts_at) }} – {{ time12(record.schedule.ends_at) }} · {{ record.schedule.hours }}h</p>
                                <p class="mt-2 text-xs text-muted-foreground">No shift rostered, so the day is measured against the attendance settings.</p>
                            </template>
                        </div>
                    </section>

                    <!-- Employee -->
                    <section class="card !p-0">
                        <h2 class="flex items-center gap-2 border-b px-4 py-3 text-base font-semibold"><UserRound class="size-4 text-muted-foreground" /> Employee</h2>
                        <dl class="divide-y text-sm">
                            <div class="flex justify-between gap-3 px-4 py-2.5"><dt class="text-muted-foreground">Name</dt><dd class="font-medium">{{ record.employee?.name }}</dd></div>
                            <div class="flex justify-between gap-3 px-4 py-2.5"><dt class="text-muted-foreground">Code</dt><dd class="font-mono text-xs">{{ record.employee?.code || '—' }}</dd></div>
                            <div class="flex justify-between gap-3 px-4 py-2.5"><dt class="text-muted-foreground">Position</dt><dd>{{ positionLabel(record.employee?.position) }}</dd></div>
                            <div v-if="record.branch" class="flex justify-between gap-3 px-4 py-2.5"><dt class="text-muted-foreground">Branch</dt><dd>{{ record.branch }}</dd></div>
                        </dl>
                    </section>

                    <!-- History -->
                    <section class="card !p-0">
                        <h2 class="flex items-center gap-2 border-b px-4 py-3 text-base font-semibold"><History class="size-4 text-muted-foreground" /> Record</h2>
                        <dl class="divide-y text-sm">
                            <div class="flex justify-between gap-3 px-4 py-2.5"><dt class="text-muted-foreground">Entered</dt><dd>{{ record.is_manual_entry ? 'By hand' : 'Clocked' }}</dd></div>
                            <div class="flex justify-between gap-3 px-4 py-2.5"><dt class="text-muted-foreground">Created</dt><dd class="tabular-nums">{{ record.created_at || '—' }}</dd></div>
                            <div v-if="record.edited_at" class="flex justify-between gap-3 px-4 py-2.5"><dt class="text-muted-foreground">Last corrected</dt><dd class="text-right tabular-nums">{{ record.edited_at }}<span v-if="record.edited_by" class="block text-xs text-muted-foreground">by {{ record.edited_by }}</span></dd></div>
                        </dl>
                        <div v-if="canEdit && !editing" class="border-t px-4 py-3">
                            <button class="btn-ghost !h-8 w-full justify-center text-destructive hover:text-destructive" @click="confirmDelete = true"><Trash2 class="size-4" /> Remove record</button>
                        </div>
                    </section>
                </div>
            </div>
        </template>

        <p v-else-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <teleport to="body">
            <div v-if="confirmDelete" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="confirmDelete = false"></div>
                <div class="card relative z-10 w-full max-w-md">
                    <h2 class="text-lg font-semibold">Remove this record?</h2>
                    <p class="mt-2 text-sm text-muted-foreground">{{ record?.employee?.name }}'s attendance for {{ dateLabel }} is deleted. Payroll runs made after this will not count the day.</p>
                    <div class="mt-6 flex justify-end gap-2">
                        <button class="btn-ghost" @click="confirmDelete = false">Cancel</button>
                        <button class="btn-destructive" :disabled="busy" @click="remove">{{ busy ? 'Removing…' : 'Remove' }}</button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
