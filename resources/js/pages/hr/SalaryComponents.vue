<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { HrApi, COMPONENT_TYPES } from '@/lib/admin';
import { useAuthStore } from '@/stores/auth';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import DatePicker from '@/components/DatePicker.vue';
import NumberInput from '@/components/NumberInput.vue';
import {
    ArrowLeft, Layers, Loader2, MinusCircle, Pencil, Plus, PlusCircle, Search, Trash2, UserPlus, Users,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * The catalogue of earnings and deductions.
 *
 * A component is only the name and the kind — "House Rent", "Late fine". What
 * each person actually gets is set on their own page, with their own amount
 * and dates. A bonus is an earning dated to one month.
 */

const router = useRouter();
const auth = useAuthStore();

const canManage = computed(() => auth.can('hr.salary-components.manage'));

const rows = ref([]);
const meta = ref({ totals: {}, categories: {} });
const loading = ref(true);
const busy = ref(false);
const error = autoHideRef('');
// Failures inside a dialog are shown in that dialog, not on the page behind it.
const dialogError = autoHideRef('');
const notice = autoHideRef('');

const filters = ref({ type: '' });

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await HrApi.salaryComponents({ type: filters.value.type || undefined });
        rows.value = res.data;
        meta.value = res.meta;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the components.';
    } finally {
        loading.value = false;
    }
}

const filterFields = [
    {
        key: 'type',
        type: 'select',
        label: 'Kind',
        any: 'Earnings and deductions',
        options: Object.entries(COMPONENT_TYPES).map(([value, label]) => ({ value, label })),
    },
];

const totals = computed(() => meta.value.totals || {});
const categoryOptions = computed(() =>
    Object.entries(meta.value.categories || {}).map(([value, label]) => ({ value, label })),
);

const columns = [
    { key: 'name', label: 'Component', sortable: true },
    { key: 'branch', label: 'Branch', sortable: true },
    { key: 'type', label: 'Kind', sortable: true },
    { key: 'category', label: 'Group', sortable: true },
    { key: 'assigned_count', label: 'Staff', align: 'right', sortable: true },
    { key: 'is_active', label: 'Status', sortable: true },
];

/* ---- Assign to staff ----------------------------------------------------- */
// One component onto many people at once — how an allowance or a bonus is
// actually handed out. Somebody who already has it is updated, not duplicated.

const employees = ref([]);
const assign = ref({ open: false, component: null, data: {}, chosen: new Set(), already: {}, search: '' });

async function openAssign(component) {
    dialogError.value = '';
    assign.value = {
        open: true,
        component,
        data: { calc_type: 'fixed', value_rs: '', one_off: false, valid_from: '', valid_to: '', notes: '' },
        chosen: new Set(),
        already: {},
        search: '',
    };

    if (!employees.value.length) {
        try {
            employees.value = await HrApi.employees({ active_only: 1 });
        } catch {
            employees.value = [];
        }
    }

    try {
        // Tick whoever already has it, so the dialog reads as "who gets this".
        const held = await HrApi.componentAssignees(component.id);
        assign.value.already = held;
        assign.value.chosen = new Set(Object.keys(held).map(Number));
    } catch {
        assign.value.already = {};
    }
}

const assignVisible = computed(() => {
    const q = assign.value.search.trim().toLowerCase();

    return q ? employees.value.filter((e) => (e.name || '').toLowerCase().includes(q)) : employees.value;
});

const assignAllPicked = computed(() =>
    assignVisible.value.length > 0 && assignVisible.value.every((e) => assign.value.chosen.has(e.id)),
);

function toggleAssignee(employee) {
    const next = new Set(assign.value.chosen);
    next.has(employee.id) ? next.delete(employee.id) : next.add(employee.id);
    assign.value.chosen = next;
}

function toggleAllAssignees() {
    const next = new Set(assign.value.chosen);
    const pick = !assignAllPicked.value;
    assignVisible.value.forEach((e) => (pick ? next.add(e.id) : next.delete(e.id)));
    assign.value.chosen = next;
}

async function saveAssign() {
    const d = assign.value.data;

    if (!assign.value.chosen.size) {
        dialogError.value = 'Pick at least one person.';

        return;
    }
    if (!Number(d.value_rs)) {
        dialogError.value = 'Enter an amount.';

        return;
    }

    busy.value = true;
    dialogError.value = '';

    try {
        const res = await HrApi.assignComponentToMany(assign.value.component.id, {
            employee_ids: [...assign.value.chosen],
            calc_type: d.calc_type,
            value: d.calc_type === 'percentage' ? Math.round(Number(d.value_rs)) : Math.round(Number(d.value_rs) * 100),
            valid_from: d.one_off ? d.valid_from || null : null,
            valid_to: d.one_off ? d.valid_to || d.valid_from || null : null,
            notes: d.notes || null,
        });
        assign.value.open = false;
        notice.value = res.message;
        await load();
    } catch (e) {
        dialogError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not assign that component.';
    } finally {
        busy.value = false;
    }
}

/* ---- Add / edit --------------------------------------------------------- */
const form = ref({ open: false, id: null, data: {} });

function openForm(row = null) {
    dialogError.value = '';
    form.value = {
        open: true,
        id: row?.id || null,
        data: {
            name: row?.name || '',
            type: row?.type || 'earning',
            category: row?.category || 'allowance',
            description: row?.description || '',
            is_active: row ? row.is_active : true,
        },
    };
}

async function save() {
    busy.value = true;
    dialogError.value = '';
    try {
        const d = form.value.data;
        const payload = {
            name: d.name,
            type: d.type,
            category: d.category,
            description: d.description || null,
            is_active: d.is_active,
        };

        if (form.value.id) {
            await HrApi.updateSalaryComponent(form.value.id, payload);
            notice.value = 'Component saved.';
        } else {
            await HrApi.createSalaryComponent(payload);
            notice.value = 'Component added. Assign it to staff from their page.';
        }

        form.value.open = false;
        await load();
    } catch (e) {
        dialogError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not save that component.';
    } finally {
        busy.value = false;
    }
}

async function remove(row) {
    error.value = '';
    try {
        const res = await HrApi.deleteSalaryComponent(row.id);
        notice.value = res.message;
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not delete that component.';
    }
}
// Staff picker in the assign dialog (shared DataTable).
const assigneeColumns = [
    { key: 'select', label: '', width: 'w-10' },
    { key: 'name', label: 'Employee' },
    { key: 'has_it', label: 'Has it now', align: 'right' },
];

</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex min-w-0 items-start gap-3">
                <button class="btn-outline !h-9 !w-9 shrink-0 !px-0" aria-label="Back to payroll" @click="router.push({ name: 'hr.payroll' })">
                    <ArrowLeft class="size-4" />
                </button>
                <div class="min-w-0">
                    <h1 class="text-2xl font-semibold tracking-tight">Salary components</h1>
                    <p class="text-sm text-muted-foreground">
                        The earnings and deductions a payslip can carry
                        <Loader2 v-if="loading" class="ml-1 inline size-3.5 animate-spin" />
                    </p>
                </div>
            </div>
            <button v-if="canManage" class="btn-primary !h-9" @click="openForm()"><Plus class="size-4" /> New component</button>
        </div>

        <KpiGrid :cols="4">
            <KpiCard label="Components" :value="totals.components || 0" tone="info" :icon="Layers" :loading="loading && !rows.length" />
            <KpiCard label="Earnings" :value="totals.earnings || 0" tone="success" :icon="PlusCircle" sub="Add to gross pay" :loading="loading && !rows.length" />
            <KpiCard label="Deductions" :value="totals.deductions || 0" tone="danger" :icon="MinusCircle" sub="Come off the payslip" :loading="loading && !rows.length" />
            <KpiCard label="Assignments" :value="totals.assigned || 0" tone="brand" :icon="Users" sub="Across all staff" :loading="loading && !rows.length" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="filterFields" @change="load" />

        <p v-if="notice" class="rounded-lg border border-primary/30 bg-primary/5 px-4 py-2.5 text-sm text-primary">{{ notice }}</p>
        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            :actions="canManage"
            item-label="components"
            empty="No components yet. Add one, then assign it to staff."
            :on-row-click="canManage ? openForm : null"
        >
            <template #cell-name="{ row: r }">
                <div class="min-w-0">
                    <p class="truncate font-medium text-foreground">
                        {{ r.name }}
                        <span v-if="r.is_system" class="badge-outline ml-1">System</span>
                    </p>
                    <p class="truncate text-xs text-muted-foreground">{{ r.description || r.code }}</p>
                </div>
            </template>
            <template #cell-branch="{ row: r }"><span class="text-muted-foreground">{{ r.branch || 'Shared' }}</span></template>
            <template #cell-type="{ row: r }">
                <span :class="r.type === 'earning' ? 'badge-success' : 'badge-danger'">{{ r.type_label }}</span>
            </template>
            <template #cell-category="{ row: r }"><span class="badge-outline">{{ r.category_label }}</span></template>
            <template #cell-assigned_count="{ row: r }">
                <button
                    v-if="canManage"
                    class="tabular-nums text-primary hover:underline"
                    type="button"
                    @click.stop="openAssign(r)"
                >
                    {{ r.assigned_count }}
                </button>
                <span v-else class="tabular-nums">{{ r.assigned_count }}</span>
            </template>
            <template #cell-is_active="{ row: r }">
                <span :class="r.is_active ? 'badge-success' : 'badge-outline'">{{ r.is_active ? 'Active' : 'Off' }}</span>
            </template>
            <template #actions="{ row: r }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openAssign(r)"><UserPlus class="size-4" /> Assign to staff</button>
                        <button class="menu-item" @click="close(); openForm(r)"><Pencil class="size-4" /> Edit</button>
                        <button v-if="!r.is_system" class="menu-item text-destructive" @click="close(); remove(r)">
                            <Trash2 class="size-4" /> Delete
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>

        <p class="text-xs text-muted-foreground">
            Earnings are paid in full whatever the attendance says — only base pay is cut by absence. A percentage component is worked
            out on the base pay that payslip earned.
        </p>

        <!-- Assign one component to many people -->
        <teleport to="body">
            <div v-if="assign.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="assign.open = false"></div>
                <div class="card relative z-10 flex max-h-[calc(100svh-2rem)] w-full max-w-2xl flex-col sm:max-h-[85vh]">
                    <div>
                        <h2 class="text-lg font-semibold text-foreground">Assign {{ assign.component?.name }}</h2>
                        <p class="mt-1 text-sm text-muted-foreground">
                            Everyone ticked gets this {{ assign.component?.type === 'earning' ? 'earning' : 'deduction' }} at the same
                            amount. Anyone who already has it is updated.
                        </p>
                    </div>

                    <div class="mt-4 grid gap-3 sm:grid-cols-3">
                        <div>
                            <label class="label">Worked out as *</label>
                            <SearchableSelect
                                v-model="assign.data.calc_type"
                                :options="Object.entries(meta.calc_types || {}).map(([value, label]) => ({ value, label }))"
                                :clearable="false"
                            />
                        </div>
                        <div>
                            <label class="label">{{ assign.data.calc_type === 'percentage' ? 'Percent (%)' : 'Amount (Rs)' }} *</label>
                            <NumberInput v-model="assign.data.value_rs" min="0" step="1" />
                        </div>
                        <div class="flex items-end">
                            <label class="flex cursor-pointer items-center gap-2 pb-2 text-sm">
                                <input v-model="assign.data.one_off" type="checkbox" class="size-4 rounded border-input accent-primary" />
                                One month only
                            </label>
                        </div>
                    </div>

                    <div v-if="assign.data.one_off" class="mt-3 grid gap-3 sm:grid-cols-2">
                        <div><label class="label">From</label><DatePicker v-model="assign.data.valid_from" /></div>
                        <div><label class="label">To</label><DatePicker v-model="assign.data.valid_to" /></div>
                    </div>

                    <div class="mt-4 flex items-center justify-between gap-3">
                        <p class="text-sm text-muted-foreground">{{ assign.chosen.size }} selected</p>
                        <div class="relative w-full max-w-56">
                            <Search class="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                            <input v-model="assign.search" class="input !h-9 !pl-8" placeholder="Search staff…" />
                        </div>
                    </div>

                    <div class="mt-2 min-h-0 flex-1 overflow-auto">
                        <DataTable
                            :columns="assigneeColumns"
                            :rows="assignVisible"
                            :page-size="0"
                            max-height=""
                            :on-row-click="toggleAssignee"
                            item-label="staff"
                            empty="No staff match that search."
                        >
                            <template #head-select>
                                <input
                                    type="checkbox"
                                    class="size-4 accent-primary"
                                    :checked="assignAllPicked"
                                    aria-label="Select all"
                                    @change="toggleAllAssignees"
                                />
                            </template>
                            <template #cell-select="{ row: e }">
                                <input
                                    type="checkbox"
                                    class="size-4 accent-primary"
                                    :checked="assign.chosen.has(e.id)"
                                    :aria-label="`Assign to ${e.name}`"
                                    @click.stop
                                    @change="toggleAssignee(e)"
                                />
                            </template>
                            <template #cell-name="{ row: e }"><span class="font-medium text-foreground">{{ e.name }}</span></template>
                            <template #cell-has_it="{ row: e }"><span class="text-sm text-muted-foreground">{{ assign.already[e.id] ? 'Yes' : '—' }}</span></template>
                        </DataTable>
                    </div>


                    <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>
                    <div class="mt-4 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" type="button" @click="assign.open = false">Cancel</button>
                        <button class="btn-primary" type="button" :disabled="busy" @click="saveAssign">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> Assign to {{ assign.chosen.size }}
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Add / edit -->
        <teleport to="body">
            <div v-if="form.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="form.open = false"></div>
                <div class="card relative z-10 w-full max-w-md sm:max-h-[calc(100svh-2rem)] sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">{{ form.id ? 'Edit component' : 'New component' }}</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        The name and the kind only. Amounts are set per person on their own page.
                    </p>

                    <div class="mt-4 space-y-3">
                        <div>
                            <label class="label">Name *</label>
                            <input v-model="form.data.name" class="input" placeholder="e.g. House Rent" />
                        </div>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div>
                                <label class="label">Kind *</label>
                                <SearchableSelect
                                    v-model="form.data.type"
                                    :options="Object.entries(COMPONENT_TYPES).map(([value, label]) => ({ value, label }))"
                                    :clearable="false"
                                />
                                <p class="field-hint">
                                    {{ form.data.type === 'earning' ? 'Adds to gross pay.' : 'Comes off the payslip.' }}
                                </p>
                            </div>
                            <div>
                                <label class="label">Group *</label>
                                <SearchableSelect v-model="form.data.category" :options="categoryOptions" :clearable="false" />
                            </div>
                        </div>
                        <div>
                            <label class="label">Description</label>
                            <input v-model="form.data.description" class="input" placeholder="Optional" />
                        </div>
                        <div class="flex items-center justify-between rounded-lg border px-3 py-2.5">
                            <div>
                                <p class="text-sm font-medium text-foreground">Active</p>
                                <p class="text-xs text-muted-foreground">An inactive component is skipped by every payslip.</p>
                            </div>
                            <ToggleSwitch v-model="form.data.is_active" label="Active" />
                        </div>
                    </div>


                    <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="form.open = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !form.data.name" @click="save">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> {{ form.id ? 'Save' : 'Add' }}
                        </button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
