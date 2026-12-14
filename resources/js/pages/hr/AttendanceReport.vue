<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { HrApi, ATTENDANCE_STATUSES, minutesLabel } from '@/lib/admin';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import { AlertTriangle, ArrowLeft, CheckCircle2, Clock, Loader2, Timer, Users, XCircle } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/** Per-employee attendance totals for a period — this month unless another is picked. */

const router = useRouter();

const rows = ref([]);
const meta = ref({ summary: {}, employees: [], branches: [] });
const loading = ref(true);
const error = autoHideRef('');

const filters = ref({ q: '', from: '', to: '', employee_id: '', status: '' });

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const f = filters.value;
        const res = await HrApi.attendanceReport({
            q: f.q || undefined,
            from: f.from || undefined,
            to: f.to || undefined,
            employee_id: f.employee_id || undefined,
            status: f.status || undefined,
        });
        rows.value = res.data;
        meta.value = res.meta;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the report.';
    } finally {
        loading.value = false;
    }
}

const filterFields = computed(() => {
    const fields = [
        { key: 'q', type: 'search', placeholder: 'Name or code…' },
        { key: 'from', type: 'date', label: 'From' },
        { key: 'to', type: 'date', label: 'To' },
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
            label: 'Had a day',
            any: 'Any status',
            options: Object.entries(ATTENDANCE_STATUSES).map(([value, label]) => ({ value, label })),
        },
    ];
    return fields;
});

const s = computed(() => meta.value.summary || {});

const periodLabel = computed(() => {
    if (!meta.value.from) return '';
    const opts = { day: 'numeric', month: 'short', year: 'numeric' };
    const f = new Date(`${meta.value.from}T00:00:00`).toLocaleDateString('en-GB', opts);
    const t = new Date(`${meta.value.to}T00:00:00`).toLocaleDateString('en-GB', opts);
    return `${f} – ${t}`;
});

const columns = [
    { key: 'name', label: 'Employee', sortable: true },
    { key: 'branch', label: 'Branch', sortable: true },
    { key: 'present', label: 'Present', align: 'right', sortable: true },
    { key: 'late', label: 'Late', align: 'right', sortable: true },
    { key: 'half_day', label: 'Half day', align: 'right', sortable: true },
    { key: 'absent', label: 'Absent', align: 'right', sortable: true },
    { key: 'leave', label: 'Leave', align: 'right', sortable: true },
    { key: 'day_off', label: 'Off', align: 'right', sortable: true },
    { key: 'work_minutes', label: 'Work hours', align: 'right', sortable: true },
    { key: 'late_minutes', label: 'Late time', align: 'right', sortable: true },
    { key: 'overtime_minutes', label: 'Overtime', align: 'right', sortable: true },
    { key: 'rate', label: 'Rate', align: 'right', sortable: true },
];

const positionLabel = (p) => (p ? p.charAt(0).toUpperCase() + p.slice(1).replace(/_/g, ' ') : '');
const initials = (name) => (name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0].toUpperCase()).join('');
const rateTone = (r) => (r >= 90 ? 'text-emerald-700' : r >= 70 ? 'text-amber-700' : 'text-destructive');

function openEmployee(row) {
    router.push({
        name: 'hr.attendance.employee',
        params: { id: row.id },
        query: { from: meta.value.from, to: meta.value.to, branch_id: row.branch_id || undefined },
    });
}
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex min-w-0 items-start gap-3">
                <button class="btn-outline !h-9 !w-9 shrink-0 !px-0" aria-label="Back to attendance" @click="router.push({ name: 'hr.attendance' })"><ArrowLeft class="size-4" /></button>
                <div class="min-w-0">
                    <h1 class="text-2xl font-semibold tracking-tight">Attendance report</h1>
                    <p class="text-sm text-muted-foreground">
                        Per-employee totals for {{ periodLabel || '…' }}<template v-if="meta.days"> · {{ meta.days }} days</template>
                        <Loader2 v-if="loading" class="ml-1 inline size-3.5 animate-spin" />
                    </p>
                </div>
            </div>
        </div>

        <KpiGrid :cols="6">
            <KpiCard label="Employees" :value="s.employees || 0" tone="info" :icon="Users" :loading="loading && !rows.length" />
            <KpiCard label="Present days" :value="(s.present || 0) + (s.late || 0)" tone="success" :icon="CheckCircle2" :sub="`${s.rate || 0}% attendance`" :loading="loading && !rows.length" />
            <KpiCard label="Late" :value="s.late || 0" tone="warning" :icon="AlertTriangle" :sub="`${s.half_day || 0} half day`" :loading="loading && !rows.length" />
            <KpiCard label="Absent" :value="s.absent || 0" tone="danger" :icon="XCircle" :sub="`${s.leave || 0} leave · ${s.day_off || 0} off`" :loading="loading && !rows.length" />
            <KpiCard label="Work hours" :value="minutesLabel(s.work_minutes)" tone="brand" :icon="Clock" :loading="loading && !rows.length" />
            <KpiCard label="Overtime" :value="minutesLabel(s.overtime_minutes)" tone="primary" :icon="Timer" :sub="`${minutesLabel(s.late_minutes)} late`" :loading="loading && !rows.length" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="filterFields" @change="load" />

        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable :columns="columns" :rows="rows" :loading="loading" item-label="employees" empty="No employees match these filters." :on-row-click="openEmployee" row-key="row_key">
            <template #cell-name="{ row: r }">
                <div class="flex items-center gap-2.5">
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary/10 text-xs font-semibold text-primary">{{ initials(r.name) }}</span>
                    <div class="min-w-0">
                        <p class="truncate font-medium text-foreground hover:underline">{{ r.name }}</p>
                        <p class="truncate text-xs text-muted-foreground">{{ r.code }}<template v-if="r.position"> · {{ positionLabel(r.position) }}</template></p>
                    </div>
                </div>
            </template>
            <template #cell-branch="{ row: r }"><span class="text-muted-foreground">{{ r.branch || 'Shared' }}</span></template>
            <template #cell-present="{ row: r }"><span class="tabular-nums">{{ r.present }}</span></template>
            <template #cell-late="{ row: r }"><span class="tabular-nums" :class="r.late ? 'text-amber-700' : 'text-muted-foreground'">{{ r.late }}</span></template>
            <template #cell-half_day="{ row: r }"><span class="tabular-nums" :class="r.half_day ? '' : 'text-muted-foreground'">{{ r.half_day }}</span></template>
            <template #cell-absent="{ row: r }"><span class="tabular-nums" :class="r.absent ? 'text-destructive' : 'text-muted-foreground'">{{ r.absent }}</span></template>
            <template #cell-leave="{ row: r }"><span class="tabular-nums" :class="r.leave ? '' : 'text-muted-foreground'">{{ r.leave }}</span></template>
            <template #cell-day_off="{ row: r }"><span class="tabular-nums" :class="r.day_off ? '' : 'text-muted-foreground'">{{ r.day_off }}</span></template>
            <template #cell-work_minutes="{ row: r }"><span class="tabular-nums">{{ minutesLabel(r.work_minutes) }}</span></template>
            <template #cell-late_minutes="{ row: r }"><span class="tabular-nums" :class="r.late_minutes ? 'text-amber-700' : 'text-muted-foreground'">{{ minutesLabel(r.late_minutes) }}</span></template>
            <template #cell-overtime_minutes="{ row: r }"><span class="tabular-nums" :class="r.overtime_minutes ? 'text-sky-700' : 'text-muted-foreground'">{{ minutesLabel(r.overtime_minutes) }}</span></template>
            <template #cell-rate="{ row: r }"><span class="font-semibold tabular-nums" :class="r.records ? rateTone(r.rate) : 'text-muted-foreground'">{{ r.records ? `${r.rate}%` : '—' }}</span></template>
        </DataTable>
    </div>
</template>
