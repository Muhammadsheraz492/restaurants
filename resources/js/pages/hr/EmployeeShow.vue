<script setup>
import { localToday } from '@/lib/dates';
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
    ArrowLeft, Ban, BriefcaseBusiness, CalendarCheck, Coins, CreditCard, HandCoins, Hourglass,
    KeyRound, Layers, Loader2, MinusCircle, Pencil, Plus, PlusCircle, Receipt, Trash2, Undo2, UserRound, Wallet,
} from 'lucide-vue-next';
import {
    HrApi, PAY_TYPES, ADVANCE_KINDS, ADVANCE_STATUSES, COMPONENT_CALC_TYPES, COMMISSION_LEDGER_BASIS,
} from '@/lib/admin';
import { useMoney } from '@/composables/useMoney';
import { useAuthStore } from '@/stores/auth';
import DatePicker from '@/components/DatePicker.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import NumberInput from '@/components/NumberInput.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import EmployeeAttendancePanel from '@/components/EmployeeAttendancePanel.vue';
import DataTable from '@/components/DataTable.vue';
import { autoHideRef } from '@/lib/autoHide';

/**
 * One employee, in tabs: who they are and what they are paid, then the three
 * things that move a payslip — advances and loans, pay components, commission
 * — and their attendance.
 *
 * Each tab carries its own figures and filters, and loads only when opened:
 * most visits never leave the overview.
 */

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const { format } = useMoney();

const employee = ref(null);
const loading = ref(true);
const error = autoHideRef('');
const actionError = autoHideRef('');
const notice = autoHideRef('');
const busy = ref(false);
const tab = ref('overview');
const canSeeAdvances = computed(() => auth.can('hr.advances.view'));
const canManageAdvances = computed(() => auth.can('hr.advances.manage'));
const canSeeComponents = computed(() => auth.can('hr.salary-components.view'));
const canManageComponents = computed(() => auth.can('hr.salary-components.manage'));

const tabs = computed(() => [
    { key: 'overview', label: 'Overview', icon: UserRound },
    ...(canSeeAdvances.value ? [{ key: 'advances', label: 'Advances & loans', icon: HandCoins, count: advances.value.rows.length }] : []),
    ...(canSeeComponents.value ? [{ key: 'components', label: 'Pay components', icon: Layers, count: components.value.rows.length }] : []),
    { key: 'commission', label: 'Commission', icon: Coins, count: commissions.value.rows.length },
    { key: 'attendance', label: 'Attendance', icon: CalendarCheck, count: employee.value?.recent_attendance?.length },
]);

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';

    try {
        employee.value = await HrApi.employee(route.params.id);
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the employee.';
    } finally {
        loading.value = false;
    }
}

// A tab fetches its own data the first time it is opened.
watch(tab, (key) => {
    if (key === 'advances' && canSeeAdvances.value && !advances.value.loaded) loadAdvances();
    if (key === 'components' && canSeeComponents.value && !components.value.loaded) loadComponents();
    if (key === 'commission' && !commissions.value.loaded) loadCommissions();
});

/* ---- Advances & loans ---------------------------------------------------- */

const advances = ref({ rows: [], totals: {}, loading: false, loaded: false });
const advanceFilters = ref({ kind: '', status: '' });

const advanceFilterFields = [
    {
        key: 'kind',
        type: 'select',
        label: 'Kind',
        any: 'Advances and loans',
        options: Object.entries(ADVANCE_KINDS).map(([value, label]) => ({ value, label })),
    },
    {
        key: 'status',
        type: 'select',
        label: 'Status',
        any: 'Any status',
        options: [
            { value: 'outstanding', label: 'Outstanding' },
            { value: 'recovered', label: 'Recovered' },
            { value: 'written_off', label: 'Written off' },
        ],
    },
];

async function loadAdvances() {
    advances.value.loading = true;
    try {
        const res = await HrApi.advances({
            employee_id: route.params.id,
            kind: advanceFilters.value.kind || undefined,
            status: advanceFilters.value.status || undefined,
        });
        advances.value = { rows: res.data, totals: res.meta?.totals || {}, loading: false, loaded: true };
    } catch (e) {
        actionError.value = e.response?.data?.message || 'Could not load the advances.';
        advances.value.loading = false;
    }
}

/** What the next payslip will take back, across everything outstanding. */
const nextDeduction = computed(() =>
    advances.value.rows.reduce((sum, a) => sum + Number(a.next_deduction || 0), 0),
);

const advanceForm = ref({ open: false, data: {} });

function openAdvance(kind = 'advance') {
    actionError.value = '';
    advanceForm.value = {
        open: true,
        data: {
            kind,
            recovery_type: kind === 'loan' ? 'installment' : 'full',
            amount_rs: '',
            installments_total: 3,
            advanced_on: localToday(),
            starts_on: '',
            reason: '',
        },
    };
}

const byInstalments = computed(() => advanceForm.value.data.recovery_type === 'installment');
const instalmentSize = computed(() => {
    const amount = Number(advanceForm.value.data.amount_rs || 0) * 100;
    const count = Math.max(1, Number(advanceForm.value.data.installments_total || 1));

    return amount ? Math.ceil(amount / count) : 0;
});

async function saveAdvance() {
    busy.value = true;
    actionError.value = '';
    const d = advanceForm.value.data;

    try {
        await HrApi.createAdvance({
            employee_id: employee.value.id,
            kind: d.kind,
            recovery_type: d.recovery_type,
            amount: Math.round(Number(d.amount_rs || 0) * 100),
            installments_total: byInstalments.value ? Number(d.installments_total) : 1,
            advanced_on: d.advanced_on,
            starts_on: d.starts_on || null,
            reason: d.reason || null,
        });
        advanceForm.value.open = false;
        notice.value = 'Recorded. Payroll will recover it from the next run.';
        await loadAdvances();
    } catch (e) {
        actionError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not record that.';
    } finally {
        busy.value = false;
    }
}

/** Money handed back in cash, outside payroll. */
const repayForm = ref({ open: false, row: null, amount_rs: '' });

function openRepay(row) {
    actionError.value = '';
    repayForm.value = { open: true, row, amount_rs: (row.outstanding / 100).toFixed(2) };
}

async function saveRepay() {
    busy.value = true;
    actionError.value = '';
    try {
        const res = await HrApi.repayAdvance(repayForm.value.row.id, {
            amount: Math.round(Number(repayForm.value.amount_rs || 0) * 100),
        });
        repayForm.value.open = false;
        notice.value = res.message;
        await loadAdvances();
    } catch (e) {
        actionError.value = e.response?.data?.message || 'Could not record that repayment.';
    } finally {
        busy.value = false;
    }
}

async function writeOffAdvance(row) {
    actionError.value = '';
    try {
        const res = await HrApi.writeOffAdvance(row.id, {});
        notice.value = res.message;
        await loadAdvances();
    } catch (e) {
        actionError.value = e.response?.data?.message || 'Could not write that off.';
    }
}

const advanceStatus = (row) => ADVANCE_STATUSES[row.status] || ADVANCE_STATUSES.outstanding;

/* ---- Pay components ------------------------------------------------------ */
// Allowances and bonuses that add to the payslip, and deductions that come off
// it. A bonus is simply an earning dated to one month.

const components = ref({ rows: [], loading: false, loaded: false });
const catalogue = ref([]);
const componentFilters = ref({ type: '' });

const componentFilterFields = [
    {
        key: 'type',
        type: 'select',
        label: 'Kind',
        any: 'Earnings and deductions',
        options: [
            { value: 'earning', label: 'Earning' },
            { value: 'deduction', label: 'Deduction' },
        ],
    },
];

async function loadComponents() {
    components.value.loading = true;
    try {
        const res = await HrApi.employeeComponents(route.params.id);
        components.value = { rows: res.data, loading: false, loaded: true };
    } catch (e) {
        actionError.value = e.response?.data?.message || 'Could not load the pay components.';
        components.value.loading = false;
    }

    try {
        catalogue.value = (await HrApi.salaryComponents({ active_only: 1 })).data;
    } catch {
        catalogue.value = [];
    }
}

const visibleComponents = computed(() => {
    const type = componentFilters.value.type;

    return type ? components.value.rows.filter((c) => c.type === type) : components.value.rows;
});

// Only the standing ones make a monthly figure; a one-off belongs to its month.
const monthlyEarnings = computed(() => componentTotal('earning'));
const monthlyDeductions = computed(() => componentTotal('deduction'));

function componentTotal(type) {
    return components.value.rows
        .filter((c) => c.is_active && c.type === type && !c.is_one_off && c.calc_type === 'fixed')
        .reduce((sum, c) => sum + Number(c.value || 0), 0);
}

const componentForm = ref({ open: false, data: {} });

function openComponent() {
    actionError.value = '';
    const today = localToday();
    componentForm.value = {
        open: true,
        data: {
            salary_component_id: '',
            calc_type: 'fixed',
            value_rs: '',
            one_off: false,
            valid_from: today,
            valid_to: '',
            notes: '',
            // Filled in when somebody is making a brand new component here.
            new_name: '',
            new_type: 'earning',
        },
    };
    creatingComponent.value = false;
}

/**
 * Making the component here rather than going to the catalogue first.
 *
 * Without this, somebody whose catalogue is empty — or who wants an allowance
 * when the only component is a deduction — has nothing to pick and no way
 * forward from this screen.
 */
const creatingComponent = ref(false);

function startNewComponent() {
    creatingComponent.value = true;
    componentForm.value.data.salary_component_id = '';
    actionError.value = '';
}

async function createComponentInline() {
    const d = componentForm.value.data;

    const created = await HrApi.createSalaryComponent({
        name: d.new_name,
        type: d.new_type,
        category: d.new_type === 'earning' ? 'allowance' : 'other',
        is_active: true,
    });

    catalogue.value = [...catalogue.value, created];
    d.salary_component_id = created.id;
    creatingComponent.value = false;

    return created.id;
}

async function saveComponent() {
    const d = componentForm.value.data;

    // Say what is missing rather than leaving a dead button.
    if (creatingComponent.value && !d.new_name) {
        actionError.value = 'Give the new component a name.';

        return;
    }
    if (!creatingComponent.value && !d.salary_component_id) {
        actionError.value = 'Pick a component, or add a new one.';

        return;
    }
    if (!Number(d.value_rs)) {
        actionError.value = 'Enter an amount.';

        return;
    }

    busy.value = true;
    actionError.value = '';

    try {
        const componentId = creatingComponent.value ? await createComponentInline() : d.salary_component_id;

        await HrApi.assignComponent(employee.value.id, {
            salary_component_id: componentId,
            calc_type: d.calc_type,
            // A percentage is a whole number; a fixed amount is money.
            value: d.calc_type === 'percentage'
                ? Math.round(Number(d.value_rs || 0))
                : Math.round(Number(d.value_rs || 0) * 100),
            // The dates are what make it a one-off rather than a standing item.
            valid_from: d.one_off ? d.valid_from : null,
            valid_to: d.one_off ? d.valid_to || d.valid_from : null,
            notes: d.notes || null,
        });
        componentForm.value.open = false;
        notice.value = 'Added — it will show on the next payslip.';
        await loadComponents();
    } catch (e) {
        actionError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not add that component.';
    } finally {
        busy.value = false;
    }
}

async function removeComponent(row) {
    actionError.value = '';
    try {
        await HrApi.removeAssignment(row.id);
        await loadComponents();
    } catch (e) {
        actionError.value = e.response?.data?.message || 'Could not remove that component.';
    }
}

/** "5,000.00" or "10% of base pay" */
const componentValue = (row) =>
    row.calc_type === 'percentage' ? `${row.value}% of base pay` : money(row.value);

/* ---- Commission ---------------------------------------------------------- */

const commissions = ref({ rows: [], totals: {}, loading: false, loaded: false });
const commissionFilters = ref({ basis: '', status: '' });

const commissionFilterFields = [
    {
        key: 'basis',
        type: 'select',
        label: 'Earned on',
        any: 'Anything',
        options: Object.entries(COMMISSION_LEDGER_BASIS).map(([value, label]) => ({ value, label })),
    },
    {
        key: 'status',
        type: 'select',
        label: 'Status',
        any: 'Any status',
        options: [
            { value: 'pending', label: 'Pending' },
            { value: 'paid', label: 'Paid' },
        ],
    },
];

async function loadCommissions() {
    commissions.value.loading = true;
    try {
        const res = await HrApi.commissions({
            employee_id: route.params.id,
            from: '2000-01-01',
            basis: commissionFilters.value.basis || undefined,
            status: commissionFilters.value.status || undefined,
        });
        commissions.value = { rows: res.data, totals: res.meta?.totals || {}, loading: false, loaded: true };
    } catch (e) {
        actionError.value = e.response?.data?.message || 'Could not load the commission ledger.';
        commissions.value.loading = false;
    }
}

/* ---- The login this person sells under ----------------------------------- */
// Everything except a delivery is credited through the order's waiter or
// cashier, so this is what lets somebody earn on orders, shifts and targets.

const userForm = ref({ open: false, user_id: '', users: [], loading: false });

async function openUserLink() {
    actionError.value = '';
    userForm.value = { open: true, user_id: employee.value.user_id || '', users: [], loading: true };

    try {
        userForm.value.users = await HrApi.assignableUsers(route.params.id);
    } catch (e) {
        actionError.value = e.response?.data?.message || 'Could not load the logins.';
    } finally {
        userForm.value.loading = false;
    }
}

async function saveUserLink() {
    busy.value = true;
    actionError.value = '';
    try {
        const res = await HrApi.assignUser(employee.value.id, { user_id: userForm.value.user_id || null });
        employee.value = res.data;
        notice.value = res.message;
        userForm.value.open = false;
    } catch (e) {
        actionError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not link that login.';
    } finally {
        busy.value = false;
    }
}

/* ---- Overview ------------------------------------------------------------ */

function date(value) {
    if (!value) return '—';

    return String(value).slice(0, 10);
}

function title(value) {
    if (!value) return '—';

    return String(value).replace(/[_-]+/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
}

function money(value) {
    return format(value);
}

const salary = computed(() => employee.value?.salary_structure || null);

const personalRows = computed(() => {
    const e = employee.value;

    return [
        ['First name', e.first_name],
        ['Last name', e.last_name],
        ['Email', e.email],
        ['Mobile', e.mobile],
        ['CNIC', e.national_id],
        ['Date of birth', e.date_of_birth && date(e.date_of_birth)],
        ['Gender', e.gender && title(e.gender)],
        ['City', e.city],
        ['Address', e.address],
    ];
});

const employmentRows = computed(() => {
    const e = employee.value;

    return [
        ['Employee code', e.code],
        ['Position', e.position && title(e.position)],
        ['Department', e.department],
        ['Employee type', e.employee_type && title(e.employee_type)],
        ['Branches', e.branches?.map((branch) => branch.name).join(', ') || e.branch?.name],
        ['Joining date', e.joining_date && date(e.joining_date)],
    ];
});

const salaryRows = computed(() => {
    const sal = salary.value;
    if (!sal) return [];

    return [
        ['Salary type', sal.salary_type_label],
        ['Pay type', PAY_TYPES[sal.pay_type] || title(sal.pay_type)],
        ['Base pay', sal.salary_type === 'commission' ? 'None' : money(sal.base_amount)],
        sal.salary_type === 'commission' && ['Minimum guaranteed', sal.minimum_guaranteed ? money(sal.minimum_guaranteed) : null],
        ['Effective from', date(sal.effective_from)],
        ['Bank name', sal.bank_name],
        ['Account number', sal.account_number],
        ['Account title', sal.account_title],
    ].filter(Boolean);
});

/** The rules this person earns commission on — several can apply at once. */
const commissionRules = computed(() => employee.value?.commission_rules || []);

const ruleRate = (r) => (r.rate_type === 'percentage' ? `${r.rate}% of the value` : `${money(r.rate)} each`);

function ruleTarget(r) {
    if (r.basis === 'category_sales') return r.category || 'No category chosen';
    if (r.basis === 'monthly_target') return `Target ${money(r.target_amount)}`;

    return null;
}

function edit() {
    router.push({ name: 'hr.employees.edit', params: { id: employee.value.id } });
}

function back() {
    router.push({ name: 'hr.employees' });
}
// Advances, pay components and commissions tabs (shared DataTable).
const advanceColumns = [
    { key: 'reference', label: 'Reference' },
    { key: 'kind', label: 'Kind' },
    { key: 'amount', label: 'Amount', numeric: true },
    { key: 'recovered_amount', label: 'Recovered', numeric: true },
    { key: 'outstanding', label: 'Outstanding', numeric: true },
    { key: 'recovery', label: 'Recovery' },
    { key: 'status', label: 'Status' },
];
const componentColumns = [
    { key: 'name', label: 'Component' },
    { key: 'branch', label: 'Branch' },
    { key: 'type', label: 'Kind' },
    { key: 'amount', label: 'Amount', numeric: true },
    { key: 'applies', label: 'Applies' },
];
const commissionColumns = [
    { key: 'period_date', label: 'Date' },
    { key: 'basis_label', label: 'Earned on' },
    { key: 'basis_amount', label: 'Value', numeric: true },
    { key: 'amount', label: 'Amount', numeric: true },
    { key: 'status', label: 'Status' },
];

</script>

<template>
    <div class="space-y-4 sm:space-y-6">
        <div v-if="loading" class="text-sm text-muted-foreground">Loading employee…</div>
        <p v-else-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive">{{ error }}</p>

        <template v-else-if="employee">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div class="flex min-w-0 items-start gap-3">
                    <button class="btn-outline shrink-0 !h-9 !w-9 !px-0" type="button" aria-label="Back to employees" @click="back">
                        <ArrowLeft class="size-4" />
                    </button>
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h1 class="break-words text-xl font-semibold tracking-tight sm:text-2xl">{{ employee.name }}</h1>
                            <span :class="employee.is_active ? 'badge-success' : 'badge-danger'">{{ employee.is_active ? 'Active' : 'Left' }}</span>
                        </div>
                        <p class="mt-1 text-sm text-muted-foreground">
                            {{ employee.position ? title(employee.position) : 'Employee' }} · {{ employee.branches?.map((branch) => branch.name).join(', ') || employee.branch?.name || 'No branch' }}
                        </p>
                    </div>
                </div>
                <button class="btn-primary w-full sm:w-auto" type="button" @click="edit"><Pencil class="size-4" /> Edit employee</button>
            </div>

            <div class="-mx-4 overflow-x-auto border-b border-border px-4 sm:mx-0 sm:px-0">
                <div class="flex min-w-max flex-nowrap gap-1 pb-1">
                    <button
                        v-for="item in tabs"
                        :key="item.key"
                        class="tab inline-flex shrink-0 items-center gap-2"
                        :class="tab === item.key ? 'tab-active' : ''"
                        type="button"
                        @click="tab = item.key"
                    >
                        <component :is="item.icon" class="size-4" />
                        {{ item.label }}
                        <span v-if="item.count" class="rounded-full bg-muted px-1.5 text-xs tabular-nums text-muted-foreground">{{ item.count }}</span>
                    </button>
                </div>
            </div>

            <p v-if="notice" class="rounded-lg border border-primary/30 bg-primary/5 px-4 py-2.5 text-sm text-primary">{{ notice }}</p>
            <p v-if="actionError" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive">{{ actionError }}</p>

            <!-- Overview -->
            <div v-if="tab === 'overview'" class="grid gap-4 lg:grid-cols-2">
                <section class="card !p-0 lg:self-start">
                    <h2 class="flex items-center gap-2 border-b px-4 py-3 text-base font-semibold"><UserRound class="size-4 text-muted-foreground" /> Personal information</h2>
                    <dl class="divide-y">
                        <div v-for="[label, value] in personalRows" :key="label" class="flex gap-4 px-4 py-2.5">
                            <dt class="w-36 shrink-0 text-sm text-muted-foreground">{{ label }}</dt>
                            <dd class="min-w-0 flex-1 whitespace-pre-wrap break-words text-sm font-medium text-foreground">{{ value || '—' }}</dd>
                        </div>
                    </dl>
                </section>

                <div class="space-y-4">
                    <section class="card !p-0">
                        <h2 class="flex items-center gap-2 border-b px-4 py-3 text-base font-semibold"><BriefcaseBusiness class="size-4 text-muted-foreground" /> Employment</h2>
                        <dl class="divide-y">
                            <div v-for="[label, value] in employmentRows" :key="label" class="flex gap-4 px-4 py-2.5">
                                <dt class="w-36 shrink-0 text-sm text-muted-foreground">{{ label }}</dt>
                                <dd class="min-w-0 flex-1 break-words text-sm font-medium text-foreground">{{ value || '—' }}</dd>
                            </div>
                        </dl>
                    </section>

                    <section class="card !p-0">
                        <h2 class="flex items-center justify-between gap-2 border-b px-4 py-3 text-base font-semibold">
                            <span class="flex items-center gap-2"><KeyRound class="size-4 text-muted-foreground" /> Login</span>
                            <button class="btn-outline !h-7 text-xs" type="button" @click="openUserLink">
                                {{ employee.user ? 'Change' : 'Assign' }}
                            </button>
                        </h2>
                        <div class="px-4 py-3">
                            <template v-if="employee.user">
                                <p class="text-sm font-medium text-foreground">{{ employee.user.name }}</p>
                                <p class="text-xs text-muted-foreground">{{ employee.user.email }}</p>
                            </template>
                            <p v-else class="text-sm text-muted-foreground">
                                No login. They can earn on deliveries, but not on orders, shift sales or a monthly target — those are
                                credited through the order's waiter or cashier.
                            </p>
                        </div>
                    </section>

                    <section class="card !p-0">
                        <h2 class="flex items-center gap-2 border-b px-4 py-3 text-base font-semibold"><Wallet class="size-4 text-muted-foreground" /> Salary structure</h2>
                        <p v-if="!salary" class="px-4 py-4 text-sm text-muted-foreground">No salary structure on file.</p>
                        <dl v-else class="divide-y">
                            <div v-for="[label, value] in salaryRows" :key="label" class="flex gap-4 px-4 py-2.5">
                                <dt class="w-36 shrink-0 text-sm text-muted-foreground">{{ label }}</dt>
                                <dd class="min-w-0 flex-1 break-words text-sm font-medium text-foreground">{{ value || '—' }}</dd>
                            </div>
                        </dl>
                    </section>

                    <section v-if="salary && salary.salary_type !== 'fixed'" class="card !p-0">
                        <h2 class="flex items-center gap-2 border-b px-4 py-3 text-base font-semibold">
                            <Coins class="size-4 text-muted-foreground" /> Commission rules
                        </h2>
                        <p v-if="!commissionRules.length" class="px-4 py-4 text-sm text-muted-foreground">
                            No rules — this person earns no commission until one is added.
                        </p>
                        <ul v-else class="divide-y">
                            <li v-for="r in commissionRules" :key="r.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2.5">
                                <span class="badge-outline">{{ r.basis_label }}</span>
                                <span class="text-sm font-medium text-foreground">{{ ruleRate(r) }}</span>
                                <span v-if="ruleTarget(r)" class="text-sm text-muted-foreground">· {{ ruleTarget(r) }}</span>
                                <span v-if="!r.is_active" class="badge-warning ml-auto">Paused</span>
                            </li>
                        </ul>
                    </section>
                </div>
            </div>

            <!-- Advances & loans -->
            <div v-else-if="tab === 'advances'" class="space-y-4">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div class="min-w-0">
                        <h2 class="text-lg font-semibold">Advances &amp; loans</h2>
                        <p class="mt-1 text-sm text-muted-foreground">
                            An advance comes out of the next payslip in one go; a loan is spread over instalments.
                        </p>
                    </div>
                    <div v-if="canManageAdvances" class="flex flex-wrap gap-2">
                        <button class="btn-outline !h-9" type="button" @click="openAdvance('advance')"><Plus class="size-4" /> New advance</button>
                        <button class="btn-outline !h-9" type="button" @click="openAdvance('loan')"><CreditCard class="size-4" /> New loan</button>
                    </div>
                </div>

                <KpiGrid :cols="4">
                    <KpiCard label="Outstanding" :value="advances.totals.outstanding || 0" money tone="warning" :icon="CreditCard" :loading="advances.loading" />
                    <KpiCard label="Next payslip takes" :value="nextDeduction" money tone="brand" :icon="Hourglass" sub="Across everything owed" :loading="advances.loading" />
                    <KpiCard label="Issued" :value="advances.totals.issued || 0" money tone="info" :icon="HandCoins" :loading="advances.loading" />
                    <KpiCard label="Recovered" :value="advances.totals.recovered || 0" money tone="success" :icon="Wallet" :loading="advances.loading" />
                </KpiGrid>

                <FilterBar v-model="advanceFilters" :fields="advanceFilterFields" persist="adv" @change="loadAdvances" />

                <DataTable
                    :columns="advanceColumns"
                    :rows="advances.rows"
                    :loading="advances.loading"
                    actions
                    table-class="min-w-[860px]"
                    item-label="advances"
                    empty="Nothing advanced yet."
                >
                    <template #cell-reference="{ row: a }">
                        <p class="font-medium text-foreground">{{ a.reference }}</p>
                        <p class="text-xs text-muted-foreground">
                            {{ date(a.advanced_on) }}<template v-if="a.reason"> · {{ a.reason }}</template>
                        </p>
                    </template>
                    <template #cell-kind="{ row: a }"><span class="badge-outline">{{ a.kind_label }}</span></template>
                    <template #cell-amount="{ row: a }">{{ money(a.amount) }}</template>
                    <template #cell-recovered_amount="{ row: a }"><span class="text-emerald-700">{{ money(a.recovered_amount) }}</span></template>
                    <template #cell-outstanding="{ row: a }"><span class="font-semibold">{{ money(a.outstanding) }}</span></template>
                    <template #cell-recovery="{ row: a }">
                        <span class="text-sm text-muted-foreground">
                            <template v-if="a.recovery_type === 'installment'">
                                {{ money(a.installment_amount) }} × {{ a.installments_left }} left
                            </template>
                            <template v-else>All at once</template>
                            <span v-if="!a.has_started" class="text-amber-700"> · from {{ date(a.starts_on) }}</span>
                        </span>
                    </template>
                    <template #cell-status="{ row: a }"><span :class="advanceStatus(a).chip">{{ advanceStatus(a).label }}</span></template>
                    <template #actions="{ row: a }">
                        <div class="flex justify-end gap-1">
                            <button
                                v-if="canManageAdvances && a.outstanding > 0"
                                class="btn-outline !h-8"
                                type="button"
                                @click="openRepay(a)"
                            >
                                <Undo2 class="size-3.5" /> Pay back
                            </button>
                            <button
                                v-if="canManageAdvances && a.outstanding > 0"
                                class="btn-ghost !h-8 !w-8 !px-0 text-destructive"
                                type="button"
                                :aria-label="`Write off ${a.reference}`"
                                title="Write off"
                                @click="writeOffAdvance(a)"
                            >
                                <Ban class="size-4" />
                            </button>
                        </div>
                    </template>
                </DataTable>
            </div>

            <!-- Pay components -->
            <div v-else-if="tab === 'components'" class="space-y-4">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div class="min-w-0">
                        <h2 class="text-lg font-semibold">Pay components</h2>
                        <p class="mt-1 text-sm text-muted-foreground">
                            Allowances and bonuses that add to the payslip, and the deductions that come off it.
                            Earnings are paid in full — only base pay is cut by absence.
                        </p>
                    </div>
                    <button v-if="canManageComponents" class="btn-outline !h-9" type="button" @click="openComponent"><Plus class="size-4" /> Add component</button>
                </div>

                <KpiGrid :cols="3">
                    <KpiCard label="Earnings every run" :value="monthlyEarnings" money tone="success" :icon="PlusCircle" sub="Standing, fixed amounts" :loading="components.loading" />
                    <KpiCard label="Deductions every run" :value="monthlyDeductions" money tone="danger" :icon="MinusCircle" sub="Standing, fixed amounts" :loading="components.loading" />
                    <KpiCard label="On the payslip" :value="components.rows.filter((c) => c.is_active).length" tone="info" :icon="Layers" sub="Active components" :loading="components.loading" />
                </KpiGrid>

                <FilterBar v-model="componentFilters" :fields="componentFilterFields" persist="comp" />

                <DataTable
                    :columns="componentColumns"
                    :rows="visibleComponents"
                    :loading="components.loading"
                    actions
                    table-class="min-w-[720px]"
                    item-label="components"
                    empty="Nothing on top of base pay yet."
                >
                    <template #cell-name="{ row: c }">
                        <p class="font-medium text-foreground">{{ c.name }}</p>
                        <p v-if="c.notes" class="text-xs text-muted-foreground">{{ c.notes }}</p>
                    </template>
                    <template #cell-branch="{ row: c }"><span class="text-sm text-muted-foreground">{{ c.branch || 'Shared' }}</span></template>
                    <template #cell-type="{ row: c }"><span :class="c.type === 'earning' ? 'badge-success' : 'badge-danger'">{{ c.type_label }}</span></template>
                    <template #cell-amount="{ row: c }">
                        <span class="font-medium" :class="c.type === 'earning' ? '' : 'text-destructive'">{{ componentValue(c) }}</span>
                    </template>
                    <template #cell-applies="{ row: c }">
                        <span class="text-sm text-muted-foreground">
                            <template v-if="c.is_one_off">{{ date(c.valid_from) }} – {{ date(c.valid_to) }}</template>
                            <template v-else>Every run</template>
                        </span>
                        <span v-if="!c.is_active" class="badge-outline ml-1">Off</span>
                    </template>
                    <template #actions="{ row: c }">
                        <button
                            v-if="canManageComponents"
                            class="btn-ghost !h-7 !w-7 !px-0 text-destructive"
                            type="button"
                            :aria-label="`Remove ${c.name}`"
                            @click="removeComponent(c)"
                        >
                            <Trash2 class="size-4" />
                        </button>
                    </template>
                </DataTable>

                <p v-if="(employee.deductions || []).length" class="rounded-lg border bg-muted/30 px-3 py-2.5 text-xs text-muted-foreground">
                    This employee still has {{ employee.deductions.length }} deduction(s) on the old screen. Run
                    <span class="font-mono text-foreground">php artisan payroll:migrate-deductions</span> to bring them in here.
                </p>
            </div>

            <!-- Commission -->
            <div v-else-if="tab === 'commission'" class="space-y-4">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div class="min-w-0">
                        <h2 class="text-lg font-semibold">Commission</h2>
                        <p class="mt-1 text-sm text-muted-foreground">
                            Recorded automatically as deliveries, orders and shifts happen.
                        </p>
                    </div>
                    <router-link :to="{ name: 'hr.commissions.employee', params: { id: employee.id } }" class="btn-outline !h-9 justify-center">
                        Open the ledger
                    </router-link>
                </div>

                <KpiGrid :cols="4">
                    <KpiCard label="Entries" :value="commissions.totals.entries || 0" tone="info" :icon="Receipt" :loading="commissions.loading" />
                    <KpiCard label="Earned" :value="commissions.totals.total || 0" money tone="brand" :icon="Coins" :loading="commissions.loading" />
                    <KpiCard label="Pending" :value="commissions.totals.pending || 0" money tone="warning" :icon="Hourglass" sub="Next run picks it up" :loading="commissions.loading" />
                    <KpiCard label="Paid" :value="commissions.totals.paid || 0" money tone="success" :icon="Wallet" :loading="commissions.loading" />
                </KpiGrid>

                <FilterBar v-model="commissionFilters" :fields="commissionFilterFields" persist="comm" @change="loadCommissions" />

                <DataTable
                    :columns="commissionColumns"
                    :rows="commissions.rows"
                    :loading="commissions.loading"
                    table-class="min-w-[720px]"
                    item-label="commissions"
                    empty="Nothing earned yet."
                >
                    <template #cell-period_date="{ row: c }">{{ date(c.period_date) }}</template>
                    <template #cell-basis_label="{ row: c }">
                        {{ c.basis_label }}
                        <span v-if="c.reference || c.notes" class="text-xs text-muted-foreground">· {{ c.reference || c.notes }}</span>
                    </template>
                    <template #cell-basis_amount="{ row: c }"><span class="text-muted-foreground">{{ c.basis_amount ? money(c.basis_amount) : '—' }}</span></template>
                    <template #cell-amount="{ row: c }"><span class="font-medium">{{ money(c.amount) }}</span></template>
                    <template #cell-status="{ row: c }"><span :class="c.status === 'paid' ? 'badge-success' : 'badge-warning'">{{ title(c.status) }}</span></template>
                </DataTable>
            </div>

            <!-- Attendance -->
            <section v-else>
                <div class="mb-4 flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <h2 class="text-lg font-semibold">Attendance</h2>
                        <p class="mt-1 text-sm text-muted-foreground">This month unless another period is picked.</p>
                    </div>
                    <router-link :to="{ name: 'hr.attendance.employee', params: { id: employee.id } }" class="btn-outline !h-9 justify-center">Open full page</router-link>
                </div>
                <EmployeeAttendancePanel :employee-id="employee.id" />
            </section>

            <!-- Link a login -->
            <teleport to="body">
                <div v-if="userForm.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                    <div class="fixed inset-0 bg-black/50" @click="userForm.open = false"></div>
                    <div class="card relative z-10 w-full max-w-md">
                        <h2 class="text-lg font-semibold text-foreground">Login for {{ employee.name }}</h2>
                        <p class="mt-1 text-sm text-muted-foreground">
                            Pick the account they sign in with. Orders, shift sales and monthly targets are credited through it.
                        </p>

                        <div class="mt-4">
                            <label class="label">User account</label>
                            <SearchableSelect
                                v-model="userForm.user_id"
                                :options="userForm.users.map((u) => ({ value: u.id, label: `${u.name} · ${u.email}` }))"
                                placeholder="Not linked"
                                any-label="Not linked"
                            />
                            <p v-if="userForm.loading" class="field-hint">Loading logins…</p>
                            <p v-else-if="!userForm.users.length" class="field-hint">
                                Every login is already taken. Make a new one under Settings → Users, where you can create it for this
                                employee directly.
                            </p>
                            <p v-else class="field-hint">Only logins not already linked to somebody else are listed.</p>
                        </div>

                        <p v-if="actionError" class="mt-3 text-sm text-destructive">{{ actionError }}</p>

                        <div class="mt-6 flex justify-end gap-2">
                            <button class="btn-ghost" type="button" @click="userForm.open = false">Cancel</button>
                            <button class="btn-primary" type="button" :disabled="busy" @click="saveUserLink">Save</button>
                        </div>
                    </div>
                </div>
            </teleport>

            <!-- New advance or loan -->
            <teleport to="body">
                <div v-if="advanceForm.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                    <div class="fixed inset-0 bg-black/50" @click="advanceForm.open = false"></div>
                    <div class="card relative z-10 w-full max-w-md sm:max-h-[calc(100svh-2rem)] sm:overflow-y-auto">
                        <h2 class="text-lg font-semibold text-foreground">
                            New {{ advanceForm.data.kind === 'loan' ? 'loan' : 'advance' }}
                        </h2>
                        <p class="mt-1 text-sm text-muted-foreground">Payroll recovers it automatically from the next run onwards.</p>

                        <div class="mt-4 space-y-3">
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div>
                                    <label class="label">Amount (Rs) *</label>
                                    <NumberInput v-model="advanceForm.data.amount_rs" min="0" step="1" />
                                </div>
                                <div>
                                    <label class="label">Take it back *</label>
                                    <SearchableSelect
                                        v-model="advanceForm.data.recovery_type"
                                        :options="[
                                            { value: 'full', label: 'All at once' },
                                            { value: 'installment', label: 'By instalments' },
                                        ]"
                                        :clearable="false"
                                    />
                                </div>
                            </div>
                            <div v-if="byInstalments">
                                <label class="label">Number of instalments *</label>
                                <NumberInput v-model="advanceForm.data.installments_total" min="1" max="60" step="1" />
                                <p class="field-hint">About {{ money(instalmentSize) }} per payslip.</p>
                            </div>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div><label class="label">Given on *</label><DatePicker v-model="advanceForm.data.advanced_on" :clearable="false" /></div>
                                <div>
                                    <label class="label">Start recovering</label>
                                    <DatePicker v-model="advanceForm.data.starts_on" />
                                    <p class="field-hint">Empty means the next run.</p>
                                </div>
                            </div>
                            <div><label class="label">Reason</label><input v-model="advanceForm.data.reason" class="input" placeholder="Optional" /></div>
                        </div>

                        <p v-if="actionError" class="mt-3 text-sm text-destructive">{{ actionError }}</p>

                        <div class="mt-6 flex justify-end gap-2">
                            <button class="btn-ghost" type="button" @click="advanceForm.open = false">Cancel</button>
                            <button class="btn-primary" type="button" :disabled="busy || !advanceForm.data.amount_rs" @click="saveAdvance">Record</button>
                        </div>
                    </div>
                </div>
            </teleport>

            <!-- Pay an advance back in cash -->
            <teleport to="body">
                <div v-if="repayForm.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                    <div class="fixed inset-0 bg-black/50" @click="repayForm.open = false"></div>
                    <div class="card relative z-10 w-full max-w-sm">
                        <h2 class="text-lg font-semibold text-foreground">Pay back {{ repayForm.row?.reference }}</h2>
                        <p class="mt-1 text-sm text-muted-foreground">
                            Money handed back outside payroll. Outstanding: {{ money(repayForm.row?.outstanding || 0) }}.
                        </p>
                        <div class="mt-4">
                            <label class="label">Amount (Rs) *</label>
                            <NumberInput v-model="repayForm.amount_rs" min="0" step="1" />
                        </div>
                        <p v-if="actionError" class="mt-3 text-sm text-destructive">{{ actionError }}</p>
                        <div class="mt-6 flex justify-end gap-2">
                            <button class="btn-ghost" type="button" @click="repayForm.open = false">Cancel</button>
                            <button class="btn-primary" type="button" :disabled="busy || !repayForm.amount_rs" @click="saveRepay">Record</button>
                        </div>
                    </div>
                </div>
            </teleport>

            <!-- Add a pay component -->
            <teleport to="body">
                <div v-if="componentForm.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                    <div class="fixed inset-0 bg-black/50" @click="componentForm.open = false"></div>
                    <div class="card relative z-10 w-full max-w-md sm:max-h-[calc(100svh-2rem)] sm:overflow-y-auto">
                        <h2 class="text-lg font-semibold text-foreground">Add a pay component</h2>
                        <p class="mt-1 text-sm text-muted-foreground">Pick one from the catalogue and give this person their own amount.</p>

                        <div class="mt-4 space-y-3">
                            <div v-if="!creatingComponent">
                                <div class="flex items-center justify-between gap-2">
                                    <label class="label !mb-0">Component *</label>
                                    <button class="text-xs font-medium text-primary hover:underline" type="button" @click="startNewComponent">
                                        + New component
                                    </button>
                                </div>
                                <SearchableSelect
                                    v-model="componentForm.data.salary_component_id"
                                    :options="catalogue.map((c) => ({ value: c.id, label: `${c.name} · ${c.type_label}` }))"
                                    placeholder="Pick a component"
                                    :clearable="false"
                                    class="mt-1.5"
                                />
                                <p v-if="!catalogue.length" class="field-hint">
                                    Nothing in the catalogue yet — use "New component" to make one.
                                </p>
                            </div>

                            <div v-else class="rounded-lg border border-dashed p-3">
                                <div class="flex items-center justify-between gap-2">
                                    <p class="text-sm font-medium text-foreground">New component</p>
                                    <button class="text-xs font-medium text-muted-foreground hover:underline" type="button" @click="creatingComponent = false">
                                        Pick an existing one
                                    </button>
                                </div>
                                <div class="mt-2 grid gap-3 sm:grid-cols-2">
                                    <div>
                                        <label class="label">Name *</label>
                                        <input v-model="componentForm.data.new_name" class="input" placeholder="e.g. House Rent" />
                                    </div>
                                    <div>
                                        <label class="label">Kind *</label>
                                        <SearchableSelect
                                            v-model="componentForm.data.new_type"
                                            :options="[
                                                { value: 'earning', label: 'Earning — adds to pay' },
                                                { value: 'deduction', label: 'Deduction — comes off pay' },
                                            ]"
                                            :clearable="false"
                                        />
                                    </div>
                                </div>
                            </div>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div>
                                    <label class="label">Worked out as *</label>
                                    <SearchableSelect
                                        v-model="componentForm.data.calc_type"
                                        :options="Object.entries(COMPONENT_CALC_TYPES).map(([value, label]) => ({ value, label }))"
                                        :clearable="false"
                                    />
                                </div>
                                <div>
                                    <label class="label">{{ componentForm.data.calc_type === 'percentage' ? 'Percent (%)' : 'Amount (Rs)' }} *</label>
                                    <NumberInput v-model="componentForm.data.value_rs" min="0" step="1" />
                                </div>
                            </div>

                            <div class="flex items-center justify-between rounded-lg border px-3 py-2.5">
                                <div>
                                    <p class="text-sm font-medium text-foreground">One month only</p>
                                    <p class="text-xs text-muted-foreground">A bonus or a fine. Off means every run.</p>
                                </div>
                                <ToggleSwitch v-model="componentForm.data.one_off" label="One month only" />
                            </div>

                            <div v-if="componentForm.data.one_off" class="grid gap-3 sm:grid-cols-2">
                                <div><label class="label">From *</label><DatePicker v-model="componentForm.data.valid_from" :clearable="false" /></div>
                                <div><label class="label">To</label><DatePicker v-model="componentForm.data.valid_to" /></div>
                            </div>

                            <div><label class="label">Note</label><input v-model="componentForm.data.notes" class="input" placeholder="Optional" /></div>
                        </div>

                        <p v-if="actionError" class="mt-3 text-sm text-destructive">{{ actionError }}</p>

                        <div class="mt-6 flex justify-end gap-2">
                            <button class="btn-ghost" type="button" @click="componentForm.open = false">Cancel</button>
                            <button class="btn-primary" type="button" :disabled="busy" @click="saveComponent">
                                <Loader2 v-if="busy" class="size-4 animate-spin" /> Add
                            </button>
                        </div>
                    </div>
                </div>
            </teleport>
        </template>
    </div>
</template>
