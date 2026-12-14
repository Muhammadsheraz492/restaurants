<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { Building2, Eye, Pencil, Power, UserCheck, Users, UserX, Wallet } from 'lucide-vue-next';
import FilterBar from '@/components/FilterBar.vue';
import DataTable from '@/components/DataTable.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import { HrApi, PAY_TYPES } from '@/lib/admin';
import { useMoney } from '@/composables/useMoney';
import { useAuthStore } from '@/stores/auth';
import { askConfirm } from '@/lib/confirm';
import { toast } from 'vue-sonner';
import { autoHideRef } from '@/lib/autoHide';

const router = useRouter();
const auth = useAuthStore();
const currentBranchId = computed(() => auth.currentBranch?.id ?? null);
const { format } = useMoney();

const rows = ref([]);
const filters = ref({ q: '', status: '' });
const loading = ref(true);
const busy = ref(false);
const error = autoHideRef('');

const filterFields = [
    { key: 'q', type: 'search', placeholder: 'Search employees...' },
    {
        key: 'status',
        type: 'select',
        label: 'Status',
        any: 'All statuses',
        options: [
            { value: 'active', label: 'Active' },
            { value: 'left', label: 'Left' },
        ],
    },
];

const employeeTypeLabels = {
    full_time: 'Full time',
    part_time: 'Part time',
    contract: 'Contract',
    intern: 'Intern',
    probation: 'Probation',
};

function displayedBranches(employee) {
    const assigned = employee.branches?.length
        ? employee.branches
        : (employee.branch ? [employee.branch] : []);

    if (currentBranchId.value === null) {
        return assigned;
    }

    return assigned.filter((branch) => String(branch.id) === String(currentBranchId.value));
}

const columns = [
    { key: 'name', label: 'Employee', sortable: true },
    { key: 'branch', label: 'Branches', sortable: true, value: (row) => displayedBranches(row).map((branch) => branch.name).join(', ') },
    { key: 'position', label: 'Position', sortable: true, value: (row) => row.position_label || row.position || '' },
    { key: 'employee_type', label: 'Type', sortable: true, value: (row) => employeeTypeLabels[row.employee_type] || row.employee_type || '' },
    { key: 'base_amount', label: 'Base salary', numeric: true, sortable: true },
    { key: 'joining_date', label: 'Joining date', sortable: true, value: (row) => row.joining_date || '' },
    { key: 'is_active', label: 'Status', sortable: true, value: (row) => row.is_active ? 'Active' : 'Left' },
];

const filteredRows = computed(() => {
    const query = String(filters.value.q || '').trim().toLowerCase();
    const status = filters.value.status;

    return rows.value.filter((employee) => {
        const matchesQuery = !query || [
            employee.name,
            employee.code,
            employee.email,
            employee.mobile,
            employee.position,
            employee.department,
        ].some((value) => String(value || '').toLowerCase().includes(query));
        const matchesStatus = !status || (status === 'active' ? employee.is_active : !employee.is_active);

        return matchesQuery && matchesStatus;
    });
});

const stats = computed(() => ({
    total: rows.value.length,
    active: rows.value.filter((employee) => employee.is_active).length,
    left: rows.value.filter((employee) => !employee.is_active).length,
    salaried: rows.value.filter((employee) => Number(employee.base_amount || 0) > 0).length,
}));

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';

    try {
        // Load the complete tenant list once; search and status filtering stay
        // instant and the KPI totals do not change while typing a search.
        rows.value = await HrApi.employees();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load employees.';
    } finally {
        loading.value = false;
    }
}

function openCreate() {
    if (currentBranchId.value === null) {
        toast.error('Select a specific branch before creating an employee.');
        return;
    }

    router.push({ name: 'hr.employees.create' });
}

function openEmployee(employee) {
    router.push({ name: 'hr.employees.show', params: { id: employee.id } });
}

function editEmployee(employee) {
    router.push({ name: 'hr.employees.edit', params: { id: employee.id } });
}

async function toggleStatus(employee) {
    if (employee.is_active) {
        const ok = await askConfirm({
            title: `Deactivate ${employee.name}?`,
            message: 'They are marked as left: they drop off rosters, attendance and new payroll runs, and a linked rider is deactivated. You can activate them again later.',
            confirmLabel: 'Deactivate',
            tone: 'danger',
        });
        if (!ok) return;
    }
    busy.value = true;
    error.value = '';

    try {
        if (employee.is_active) {
            await HrApi.retireEmployee(employee.id);
        } else {
            await HrApi.activateEmployee(employee.id);
        }
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || `Could not ${employee.is_active ? 'deactivate' : 'activate'} the employee.`;
    } finally {
        busy.value = false;
    }
}

function date(value) {
    return value ? String(value).slice(0, 10) : '—';
}
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Staff</h1>
                <p class="text-sm text-muted-foreground">Manage employees, branches, roles and salary information.</p>
            </div>
            <button v-if="auth.can('hr.employees.create')" class="btn-primary" type="button" @click="openCreate">
                <Users class="size-4" /> Add employee
            </button>
        </div>

        <KpiGrid :cols="4">
            <KpiCard label="Total employees" :value="stats.total" :icon="Users" sub="All staff records" tone="muted" :loading="loading" />
            <KpiCard label="Active" :value="stats.active" :icon="UserCheck" sub="Currently working" tone="success" :loading="loading" />
            <KpiCard label="Left" :value="stats.left" :icon="UserX" sub="Inactive staff records" tone="danger" :loading="loading" />
            <KpiCard label="Salary profiles" :value="stats.salaried" :icon="Wallet" sub="Employees with salary" tone="info" :loading="loading" />
        </KpiGrid>

        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <section class="min-w-0 overflow-hidden rounded-xl border bg-card shadow-sm">
            <div class="border-b p-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="text-base font-semibold">Employees</h2>
                        <p class="mt-1 text-sm text-muted-foreground">Search and manage your staff directory.</p>
                    </div>
                    <div class="inline-flex items-center gap-1.5 text-xs text-muted-foreground">
                        <Building2 class="size-3.5" /> {{ filteredRows.length }} shown
                    </div>
                </div>
                <div class="mt-4">
                    <FilterBar v-model="filters" :fields="filterFields" :collapsible="true" class="!mb-0" />
                </div>
            </div>

            <DataTable
                :columns="columns"
                :rows="filteredRows"
                :loading="loading"
                max-height="max-h-[32rem]"
                :page-size="25"
                :page-sizes="[25, 50, 100]"
                item-label="employees"
                empty="No employees match these filters."
                actions
                :on-row-click="openEmployee"
            >
                <template #cell-name="{ row }">
                    <button class="text-left font-medium text-foreground hover:text-primary" type="button" @click.stop="openEmployee(row)">
                        {{ row.name || 'Unnamed employee' }}
                    </button>
                    <div v-if="row.mobile" class="mt-0.5 text-xs text-muted-foreground">{{ row.mobile }}</div>
                </template>
                <template #cell-branch="{ row }">
                    <span v-if="displayedBranches(row).length" class="flex flex-wrap gap-1">
                        <span v-for="branch in displayedBranches(row)" :key="branch.id" class="badge-outline">{{ branch.name }}</span>
                    </span>
                    <span v-else class="text-muted-foreground">—</span>
                </template>
                <template #cell-position="{ row }">
                    <span>{{ row.position_label || row.position || '—' }}</span>
                    <span v-if="row.department" class="block text-xs text-muted-foreground">{{ row.department }}</span>
                </template>
                <template #cell-employee_type="{ row }">
                    <span class="badge-outline">{{ employeeTypeLabels[row.employee_type] || row.employee_type || '—' }}</span>
                </template>
                <template #cell-base_amount="{ row }">
                    <span v-if="row.salary_type === 'commission'" class="text-muted-foreground">Commission only</span>
                    <span v-else-if="row.base_amount" class="tabular-nums">{{ format(row.base_amount) }}</span>
                    <span v-else class="text-muted-foreground">—</span>
                    <span v-if="row.pay_type" class="block text-xs text-muted-foreground">
                        {{ PAY_TYPES[row.pay_type] }}<template v-if="row.salary_type === 'hybrid'"> + commission</template>
                    </span>
                </template>
                <template #cell-joining_date="{ row }">{{ date(row.joining_date) }}</template>
                <template #cell-is_active="{ row }">
                    <span :class="row.is_active ? 'badge-success' : 'badge-outline'">{{ row.is_active ? 'Active' : 'Left' }}</span>
                </template>
                <template #actions="{ row }">
                    <RowActions>
                        <template #default="{ close }">
                            <button class="menu-item" type="button" @click="close(); openEmployee(row)">
                                <Eye class="size-4" /> View profile
                            </button>
                            <button v-if="auth.can('hr.employees.edit')" class="menu-item" type="button" @click="close(); editEmployee(row)">
                                <Pencil class="size-4" /> Edit
                            </button>
                            <button v-if="auth.can(row.is_active ? 'hr.employees.delete' : 'hr.employees.edit')" class="menu-item" type="button" :disabled="busy" @click="close(); toggleStatus(row)">
                                <Power class="size-4" /> {{ row.is_active ? 'Deactivate' : 'Activate' }}
                            </button>
                        </template>
                    </RowActions>
                </template>
            </DataTable>
        </section>
    </div>
</template>
