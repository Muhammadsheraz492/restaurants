<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import EmployeeAttendancePanel from '@/components/EmployeeAttendancePanel.vue';
import { ArrowLeft } from 'lucide-vue-next';

/** One employee's attendance for a period: totals and every record. */

const route = useRoute();
const router = useRouter();
const meta = ref({});

const positionLabel = (p) => (p ? p.charAt(0).toUpperCase() + p.slice(1).replace(/_/g, ' ') : '');

const periodLabel = computed(() => {
    if (!meta.value.from) return '';
    const opts = { day: 'numeric', month: 'short', year: 'numeric' };
    return `${new Date(`${meta.value.from}T00:00:00`).toLocaleDateString('en-GB', opts)} – ${new Date(`${meta.value.to}T00:00:00`).toLocaleDateString('en-GB', opts)}`;
});
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex min-w-0 items-start gap-3">
                <button class="btn-outline !h-9 !w-9 shrink-0 !px-0" aria-label="Back to the report" @click="router.push({ name: 'hr.attendance.report' })"><ArrowLeft class="size-4" /></button>
                <div class="min-w-0">
                    <h1 class="truncate text-2xl font-semibold tracking-tight">{{ meta.employee?.name || 'Employee' }} — attendance</h1>
                    <p class="text-sm text-muted-foreground">
                        <template v-if="meta.employee">{{ meta.employee.code }}<template v-if="meta.employee.position"> · {{ positionLabel(meta.employee.position) }}</template> · </template>{{ periodLabel || '…' }}
                    </p>
                </div>
            </div>
            <router-link v-if="meta.employee" :to="{ name: 'hr.employees.show', params: { id: meta.employee.id } }" class="btn-outline !h-9 justify-center">Employee profile</router-link>
        </div>

        <EmployeeAttendancePanel :employee-id="route.params.id" :from="route.query.from || ''" :to="route.query.to || ''" :branch-id="route.query.branch_id || ''" @loaded="meta = $event" />
    </div>
</template>
