<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { HrApi, ATTENDANCE_STATUSES, ATTENDANCE_BADGES, minutesLabel, time12 } from '@/lib/admin';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import ScheduleLabel from '@/components/ScheduleLabel.vue';
import { AlertTriangle, CalendarDays, CheckCircle2, Clock, Eye, Timer, XCircle } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * One employee's attendance for a period: figures, then filters, then every
 * record. Shared by the employee page's Attendance tab and the full-page view.
 */
const props = defineProps({
    employeeId: { type: [Number, String], required: true },
    from: { type: String, default: '' },
    to: { type: String, default: '' },
    branchId: { type: [Number, String], default: '' },
});

const emit = defineEmits(['loaded']);
const router = useRouter();

const rows = ref([]);
const meta = ref({ summary: {} });
const loading = ref(true);
const error = autoHideRef('');

const filters = ref({ from: props.from, to: props.to, status: '' });

const filterFields = [
    { key: 'from', type: 'date', label: 'From' },
    { key: 'to', type: 'date', label: 'To' },
    {
        key: 'status',
        type: 'select',
        label: 'Status',
        any: 'All statuses',
        options: Object.entries(ATTENDANCE_STATUSES).map(([value, label]) => ({ value, label })),
    },
];

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const f = filters.value;
        const res = await HrApi.employeeAttendance(props.employeeId, {
            from: f.from || undefined,
            to: f.to || undefined,
            status: f.status || undefined,
            branch_id: props.branchId || undefined,
        });
        rows.value = res.data;
        meta.value = res.meta;
        emit('loaded', res.meta);
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load attendance.';
    } finally {
        loading.value = false;
    }
}

const s = computed(() => meta.value.summary || {});

const columns = [
    { key: 'business_date', label: 'Date', sortable: true },
    { key: 'branch', label: 'Branch', sortable: true },
    { key: 'shift', label: 'Shift', value: (r) => r.shift?.name || r.schedule?.source },
    { key: 'clock_in', label: 'Clock in', sortable: true },
    { key: 'clock_out', label: 'Clock out', sortable: true },
    { key: 'work_minutes', label: 'Work hours', align: 'right', sortable: true },
    { key: 'late_minutes', label: 'Late', align: 'right', sortable: true },
    { key: 'overtime_minutes', label: 'Overtime', align: 'right', sortable: true },
    { key: 'status', label: 'Status', sortable: true },
    { key: 'row_actions', label: '', align: 'right' },
];

const dayLabel = (d) => new Date(`${d}T00:00:00`).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' });

function open(row) {
    router.push({ name: 'hr.attendance.show', params: { id: row.id } });
}
</script>

<template>
    <div>
        <KpiGrid :cols="6">
            <KpiCard label="Days in period" :value="meta.days || 0" tone="info" :icon="CalendarDays" :sub="`${s.records || 0} recorded`" :loading="loading && !rows.length" />
            <KpiCard label="Present" :value="(s.present || 0) + (s.late || 0)" tone="success" :icon="CheckCircle2" :sub="`${s.rate || 0}% attendance`" :loading="loading && !rows.length" />
            <KpiCard label="Late" :value="s.late || 0" tone="warning" :icon="AlertTriangle" :sub="`${s.half_day || 0} half day`" :loading="loading && !rows.length" />
            <KpiCard label="Absent" :value="s.absent || 0" tone="danger" :icon="XCircle" :sub="`${s.leave || 0} leave · ${s.day_off || 0} off`" :loading="loading && !rows.length" />
            <KpiCard label="Work hours" :value="minutesLabel(s.work_minutes)" tone="brand" :icon="Clock" :loading="loading && !rows.length" />
            <KpiCard label="Overtime" :value="minutesLabel(s.overtime_minutes)" tone="primary" :icon="Timer" :sub="`${minutesLabel(s.late_minutes)} late`" :loading="loading && !rows.length" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="filterFields" @change="load" />

        <p v-if="error" class="mb-3 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable :columns="columns" :rows="rows" :loading="loading" item-label="records" empty="No attendance in this period." :on-row-click="open">
            <template #cell-business_date="{ row: r }"><span class="font-medium tabular-nums">{{ dayLabel(r.business_date) }}</span></template>
            <template #cell-branch="{ row: r }"><span class="text-muted-foreground">{{ r.branch || 'Shared' }}</span></template>
            <template #cell-shift="{ row: r }"><ScheduleLabel :shift="r.shift" :schedule="r.schedule" /></template>
            <template #cell-clock_in="{ row: r }"><span class="tabular-nums">{{ time12(r.clock_in) }}</span></template>
            <template #cell-clock_out="{ row: r }"><span class="tabular-nums">{{ time12(r.clock_out) }}</span><span v-if="r.clock_out_next_day" class="ml-1 text-xs text-muted-foreground">+1</span></template>
            <template #cell-work_minutes="{ row: r }"><span class="tabular-nums">{{ minutesLabel(r.work_minutes) }}</span></template>
            <template #cell-late_minutes="{ row: r }"><span class="tabular-nums" :class="r.late_minutes ? 'text-amber-700' : 'text-muted-foreground'">{{ minutesLabel(r.late_minutes) }}</span></template>
            <template #cell-overtime_minutes="{ row: r }"><span class="tabular-nums" :class="r.overtime_minutes ? 'text-sky-700' : 'text-muted-foreground'">{{ minutesLabel(r.overtime_minutes) }}</span></template>
            <template #cell-status="{ row: r }"><span :class="ATTENDANCE_BADGES[r.status] || 'badge-outline'">{{ ATTENDANCE_STATUSES[r.status] || r.status }}</span></template>
            <template #cell-row_actions="{ row: r }">
                <button class="btn-ghost !h-8 !w-8 !px-0" title="View details" aria-label="View details" @click.stop="open(r)"><Eye class="size-4" /></button>
            </template>
        </DataTable>
    </div>
</template>
