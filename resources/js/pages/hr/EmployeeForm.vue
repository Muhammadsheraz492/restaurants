<script setup>
import { localToday } from '@/lib/dates';
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, Banknote, BriefcaseBusiness, Building2, Landmark, Percent, Plus, Save, Trash2, UserRound, Wallet } from 'lucide-vue-next';
import DatePicker from '@/components/DatePicker.vue';
import NumberInput from '@/components/NumberInput.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import { HrApi, PAY_TYPES, SALARY_TYPES } from '@/lib/admin';
import { useMoney } from '@/composables/useMoney';
import { useAuthStore } from '@/stores/auth';
import { toast } from 'vue-sonner';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Hire (or edit) an employee: one form, two sections, one submit.
 *
 *  A. Employee details — who they are and the job (position is a label only).
 *  B. Salary structure — pay_type (per month / day / hour) and ONE salary_type
 *     dropdown: fixed, base + commission, or commission only. Base pay and
 *     the commission rules show and hide on that value alone.
 *
 * Commission is a LIST: one person can earn per delivery AND a cut of the
 * drinks, so rules are added and removed rather than picked from one dropdown.
 *
 * Amounts are typed in rupees and sent as paisa. A commission rate is rupees
 * for a flat per-event amount, a whole-number percent for a percentage.
 */

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const editing = computed(() => Boolean(route.params.id));
const currentBranchId = computed(() => auth.currentBranch?.id ?? null);
const branchContextLocked = computed(() => currentBranchId.value !== null);
const { toPaisa, toRupees } = useMoney();

const today = () => localToday();

const blankSalary = () => ({
    pay_type: 'monthly',
    salary_type: 'fixed',
    base_amount: '',
    commission_rules: [],
    minimum_guaranteed: '',
    bank_name: '',
    account_number: '',
    account_title: '',
});

const blank = () => ({
    first_name: '',
    last_name: '',
    email: '',
    mobile: '',
    national_id: '',
    date_of_birth: '',
    gender: '',
    city: '',
    address: '',
    position: '',
    department: '',
    employee_type: 'full_time',
    joining_date: today(),
    is_active: true,
    branch_ids: [],
    salary_structure: blankSalary(),
});

const form = ref(blank());
const loading = ref(editing.value);
const saving = ref(false);
const error = autoHideRef('');
const errors = ref({});
const tab = ref('employee');

const tabs = [
    { key: 'employee', label: 'Employee details', icon: UserRound },
    { key: 'salary', label: 'Salary structure', icon: Wallet },
];

const toOptions = (map) => Object.entries(map).map(([value, label]) => ({ value, label }));

const genderOptions = [
    { value: 'male', label: 'Male' },
    { value: 'female', label: 'Female' },
    { value: 'other', label: 'Other' },
];

const positionOptions = [
    { value: 'manager', label: 'Manager' },
    { value: 'supervisor', label: 'Supervisor' },
    { value: 'chef', label: 'Chef' },
    { value: 'cook', label: 'Cook' },
    { value: 'waiter', label: 'Waiter' },
    { value: 'cashier', label: 'Cashier' },
    { value: 'rider', label: 'Rider' },
    { value: 'kitchen_staff', label: 'Kitchen staff' },
    { value: 'cleaner', label: 'Cleaner' },
    { value: 'other', label: 'Other' },
];

const employeeTypeOptions = [
    { value: 'full_time', label: 'Full time' },
    { value: 'part_time', label: 'Part time' },
    { value: 'contract', label: 'Contract' },
    { value: 'intern', label: 'Intern' },
    { value: 'probation', label: 'Probation' },
];

const payTypeOptions = toOptions(PAY_TYPES);
const salaryTypeOptions = toOptions(SALARY_TYPES);

/* ---- Commission rules ---------------------------------------------------- */
// The bases and the menu categories come from the server, so HR never needs
// catalogue permissions just to set someone's pay.
const meta = ref({ bases: {}, rate_types: {}, categories: [], branches: [] });
const basisOptions = computed(() => toOptions(meta.value.bases || {}));
const rateTypeOptions = computed(() => toOptions(meta.value.rate_types || {}));
const branchOptions = computed(() => meta.value.branches || []);
const categoryOptions = computed(() =>
    (meta.value.categories || []).map((category) => ({ value: category.id, label: category.name })),
);

const blankRule = () => ({
    basis: 'delivery',
    rate_type: 'per_unit',
    rate: '',
    category_id: '',
    target_amount: '',
    is_active: true,
});

const rules = computed(() => salary.value.commission_rules);

function addRule() {
    rules.value.push(blankRule());
}

function removeRule(index) {
    rules.value.splice(index, 1);
}

const isPercent = (rule) => rule.rate_type === 'percentage';
const needsCategory = (rule) => rule.basis === 'category_sales';
const needsTarget = (rule) => rule.basis === 'monthly_target';

// What a rule reads as in one line, so the list explains itself.
function ruleHint(rule) {
    const basis = meta.value.bases[rule.basis] || rule.basis;

    if (needsTarget(rule)) {
        return `Paid once a period, when their sales beat the target.`;
    }
    if (needsCategory(rule)) {
        const name = meta.value.categories.find((c) => c.id === rule.category_id)?.name;
        return `Pays on what they sell from ${name || 'the chosen category'}.`;
    }
    if (rule.basis === 'delivery') {
        return 'Paid on every delivery that reaches the customer.';
    }
    if (rule.basis === 'order') {
        return 'Paid on every order they served, once it is paid.';
    }

    return 'Paid on what they sold during a shift, at clock-out.';
}

// Everything but deliveries is worked out from the orders someone served, so
// they have to be linked to a login.
const needsUserLink = computed(() =>
    hasCommission.value && rules.value.some((r) => r.basis !== 'delivery'),
);

const SALARY_TYPE_HINTS = {
    fixed: 'A set amount every period — no commission.',
    hybrid: 'A set amount every period, plus commission on top.',
    commission: 'No base pay — paid only on the commission they earn.',
};

const salary = computed(() => form.value.salary_structure);
const hasBase = computed(() => salary.value.salary_type !== 'commission');
const hasCommission = computed(() => salary.value.salary_type !== 'fixed');

// "per month" / "per day" / "per hour"
const perPeriod = computed(() => ({ monthly: 'per month', daily: 'per day', hourly: 'per hour' })[salary.value.pay_type] || '');

onMounted(async () => {
    if (!editing.value && currentBranchId.value === null) {
        toast.warning('Select a specific branch before creating an employee.');
        await router.replace({ name: 'hr.employees' });
        return;
    }

    try {
        meta.value = await HrApi.employeeFormMeta();
    } catch {
        // The rest of the form still works; only the rule pickers go empty.
    }

    if (!editing.value && currentBranchId.value !== null) {
        form.value.branch_ids = [currentBranchId.value];
    }

    await load();
});

async function load() {
    if (!editing.value) return;

    try {
        const employee = await HrApi.employee(route.params.id);
        const s = employee.salary_structure || {};
        const rs = (paisa) => (paisa ? toRupees(paisa) : '');

        form.value = {
            ...blank(),
            first_name: employee.first_name || '',
            last_name: employee.last_name || '',
            email: employee.email || '',
            mobile: employee.mobile || '',
            national_id: employee.national_id || '',
            date_of_birth: employee.date_of_birth || '',
            gender: employee.gender || '',
            city: employee.city || '',
            address: employee.address || '',
            position: employee.position || '',
            department: employee.department || '',
            employee_type: employee.employee_type || 'full_time',
            joining_date: employee.joining_date || today(),
            is_active: employee.is_active !== false,
            branch_ids: employee.branch_ids?.length
                ? [...employee.branch_ids]
                : (employee.branch_id ? [employee.branch_id] : []),
            salary_structure: {
                ...blankSalary(),
                pay_type: s.pay_type || 'monthly',
                salary_type: s.salary_type || 'fixed',
                base_amount: rs(s.base_amount),
                commission_rules: (employee.commission_rules || []).map((r) => ({
                    basis: r.basis,
                    rate_type: r.rate_type,
                    // A percentage is a whole number; a flat amount is money.
                    rate: r.rate_type === 'percentage' ? r.rate : toRupees(r.rate),
                    category_id: r.category_id || '',
                    target_amount: r.target_amount ? toRupees(r.target_amount) : '',
                    is_active: r.is_active !== false,
                })),
                minimum_guaranteed: rs(s.minimum_guaranteed),
                bank_name: s.bank_name || '',
                account_number: s.account_number || '',
                account_title: s.account_title || '',
            },
        };
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the employee.';
    } finally {
        loading.value = false;
    }
}

function branchSelected(id) {
    return form.value.branch_ids.some((branchId) => String(branchId) === String(id));
}

function toggleBranch(id) {
    if (branchContextLocked.value && String(id) === String(currentBranchId.value)) return;

    if (branchSelected(id)) {
        form.value.branch_ids = form.value.branch_ids.filter((branchId) => String(branchId) !== String(id));
    } else {
        form.value.branch_ids = [...form.value.branch_ids, id];
    }
}

function formatMobile(value) {
    const digits = String(value || '').replace(/\D/g, '');
    let local = digits;
    if (local.startsWith('0092')) local = local.slice(4);
    else if (local.startsWith('92')) local = local.slice(2);
    else if (local.startsWith('0')) local = local.slice(1);

    local = local.slice(0, 10);
    if (!local) return '';

    return `+92-${local.slice(0, 3)}${local.length > 3 ? `-${local.slice(3)}` : ''}`;
}

function formatNationalId(value) {
    const digits = String(value || '').replace(/\D/g, '').slice(0, 13);
    if (!digits) return '';

    return `${digits.slice(0, 5)}${digits.length > 5 ? `-${digits.slice(5, 12)}` : ''}${digits.length > 12 ? `-${digits.slice(12)}` : ''}`;
}

function fieldError(key) {
    return errors.value[key]?.[0] || '';
}

function inputClass(key) {
    return ['input', fieldError(key) ? 'border-destructive focus:ring-destructive' : ''];
}

/** Which tab a field lives on, so an error can take you there. */
const tabOf = (key) => (key.startsWith('salary_structure') ? 'salary' : 'employee');
const tabHasError = (key) => Object.keys(errors.value).some((field) => tabOf(field) === key);

function payload() {
    const s = salary.value;
    const paisa = (v) => (v === '' || v === null ? 0 : toPaisa(v));

    return {
        first_name: form.value.first_name,
        last_name: form.value.last_name,
        email: form.value.email || null,
        mobile: form.value.mobile || null,
        national_id: form.value.national_id || null,
        date_of_birth: form.value.date_of_birth || null,
        gender: form.value.gender || null,
        city: form.value.city || null,
        address: form.value.address || null,
        position: form.value.position,
        department: form.value.department || null,
        employee_type: form.value.employee_type,
        joining_date: form.value.joining_date,
        is_active: form.value.is_active,
        branch_ids: form.value.branch_ids,
        salary_structure: {
            pay_type: s.pay_type,
            salary_type: s.salary_type,
            base_amount: hasBase.value ? paisa(s.base_amount) : 0,
            commission_rules: hasCommission.value
                ? s.commission_rules.map((r) => ({
                    basis: r.basis,
                    rate_type: r.rate_type,
                    rate: r.rate === '' ? 0 : (isPercent(r) ? Math.round(Number(r.rate)) : paisa(r.rate)),
                    category_id: needsCategory(r) ? r.category_id || null : null,
                    target_amount: needsTarget(r) && r.target_amount !== '' ? paisa(r.target_amount) : null,
                    is_active: r.is_active !== false,
                }))
                : [],
            minimum_guaranteed: s.salary_type === 'commission' && s.minimum_guaranteed !== '' ? paisa(s.minimum_guaranteed) : null,
            bank_name: s.bank_name || null,
            account_number: s.account_number || null,
            account_title: s.account_title || null,
        },
    };
}

async function submit() {
    saving.value = true;
    error.value = '';
    errors.value = {};

    try {
        const employee = editing.value
            ? await HrApi.updateEmployee(route.params.id, payload())
            : await HrApi.createEmployee(payload());

        await router.replace({ name: 'hr.employees.show', params: { id: employee.id } });
    } catch (e) {
        errors.value = e.response?.data?.errors || {};
        const first = Object.keys(errors.value)[0];
        if (first) tab.value = tabOf(first);
        error.value = (first && errors.value[first][0]) || e.response?.data?.message || 'Could not save the employee.';
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div class="space-y-4 sm:space-y-6">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex min-w-0 items-start gap-3">
                <button class="btn-outline shrink-0 !h-9 !w-9 !px-0" type="button" aria-label="Back to employees" @click="router.push({ name: 'hr.employees' })">
                    <ArrowLeft class="size-4" />
                </button>
                <div class="min-w-0">
                    <h1 class="break-words text-xl font-semibold tracking-tight sm:text-2xl">{{ editing ? 'Edit employee' : 'New employee' }}</h1>
                    <p class="text-sm text-muted-foreground">
                        {{ editing ? 'Update the employee and their current salary structure.' : 'Add the employee and the salary structure they start on.' }}
                    </p>
                </div>
            </div>
            <div class="hidden w-full gap-2 sm:flex sm:w-auto">
                <button class="btn-ghost flex-1 sm:flex-none" type="button" @click="router.push({ name: 'hr.employees' })">Cancel</button>
                <button class="btn-primary flex-1 sm:flex-none" type="button" :disabled="saving || loading || currentBranchId === null" @click="submit">
                    <Save class="size-4" /> {{ saving ? 'Saving…' : editing ? 'Update employee' : 'Save employee' }}
                </button>
            </div>
        </div>

        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>
        <p v-if="loading" class="text-sm text-muted-foreground">Loading employee…</p>

        <template v-else>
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
                        <component :is="item.icon" class="size-4" /> {{ item.label }}
                        <span v-if="tabHasError(item.key)" class="size-2 rounded-full bg-destructive" aria-label="Has errors"></span>
                    </button>
                </div>
            </div>

            <!-- A. Employee details -->
            <div v-show="tab === 'employee'" class="grid gap-4 xl:grid-cols-2">
                <section class="card space-y-5 !p-3 sm:!p-4">
                    <div>
                        <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground"><UserRound class="size-4 text-muted-foreground" /> Personal information</h2>
                        <p class="mt-1 text-sm text-muted-foreground">Contact and identity details.</p>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div><label class="label">First name *</label><input v-model="form.first_name" :class="inputClass('first_name')" placeholder="First name" /><p v-if="fieldError('first_name')" class="field-error">{{ fieldError('first_name') }}</p></div>
                        <div><label class="label">Last name *</label><input v-model="form.last_name" :class="inputClass('last_name')" placeholder="Last name" /><p v-if="fieldError('last_name')" class="field-error">{{ fieldError('last_name') }}</p></div>
                        <div><label class="label">Email</label><input v-model="form.email" type="email" :class="inputClass('email')" placeholder="employee@example.com" /><p v-if="fieldError('email')" class="field-error">{{ fieldError('email') }}</p></div>
                        <div><label class="label">Mobile</label><input :value="form.mobile" :class="inputClass('mobile')" placeholder="+92-3XX-XXXXXXX" inputmode="tel" @input="form.mobile = formatMobile($event.target.value)" /><p v-if="fieldError('mobile')" class="field-error">{{ fieldError('mobile') }}</p><p v-else class="field-hint">Format: +92-3XX-XXXXXXX</p></div>
                        <div><label class="label">National ID Card (CNIC)</label><input :value="form.national_id" :class="inputClass('national_id')" placeholder="XXXXX-XXXXXXX-X" inputmode="numeric" @input="form.national_id = formatNationalId($event.target.value)" /><p v-if="fieldError('national_id')" class="field-error">{{ fieldError('national_id') }}</p><p v-else class="field-hint">Format: XXXXX-XXXXXXX-X</p></div>
                        <div><label class="label">Date of birth</label><DatePicker v-model="form.date_of_birth" placeholder="Select date" /><p v-if="fieldError('date_of_birth')" class="field-error">{{ fieldError('date_of_birth') }}</p></div>
                        <div><label class="label">Gender</label><SearchableSelect v-model="form.gender" :options="genderOptions" placeholder="Select gender" any-label="Not specified" /><p v-if="fieldError('gender')" class="field-error">{{ fieldError('gender') }}</p></div>
                        <div><label class="label">City</label><input v-model="form.city" :class="inputClass('city')" placeholder="City" /><p v-if="fieldError('city')" class="field-error">{{ fieldError('city') }}</p></div>
                        <div class="sm:col-span-2"><label class="label">Address</label><textarea v-model="form.address" :class="[inputClass('address'), 'min-h-20 resize-y']" placeholder="Full address" /><p v-if="fieldError('address')" class="field-error">{{ fieldError('address') }}</p></div>
                    </div>
                </section>

                <section class="card space-y-5 !p-3 sm:!p-4 xl:self-start">
                    <div>
                        <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground"><BriefcaseBusiness class="size-4 text-muted-foreground" /> Job</h2>
                        <p class="mt-1 text-sm text-muted-foreground">Position is a label — it does not decide how they are paid.</p>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div><label class="label">Position *</label><SearchableSelect v-model="form.position" :options="positionOptions" placeholder="Select position" :clearable="false" /><p v-if="fieldError('position')" class="field-error">{{ fieldError('position') }}</p></div>
                        <div><label class="label">Employee type *</label><SearchableSelect v-model="form.employee_type" :options="employeeTypeOptions" placeholder="Select type" :clearable="false" /><p v-if="fieldError('employee_type')" class="field-error">{{ fieldError('employee_type') }}</p></div>
                        <div><label class="label">Department</label><input v-model="form.department" :class="inputClass('department')" placeholder="e.g. Kitchen" /><p v-if="fieldError('department')" class="field-error">{{ fieldError('department') }}</p></div>
                        <div><label class="label">Joining date *</label><DatePicker v-model="form.joining_date" placeholder="Select joining date" :clearable="false" /><p v-if="fieldError('joining_date')" class="field-error">{{ fieldError('joining_date') }}</p><p v-else-if="!editing" class="field-hint">The salary structure starts on this date.</p></div>
                    </div>
                    <div class="space-y-2 sm:col-span-2">
                        <label class="label">Branch access *</label>
                        <div class="space-y-1 rounded-lg border p-2">
                            <label
                                v-for="branch in branchOptions"
                                :key="branch.id"
                                class="flex cursor-pointer items-center gap-2 rounded-md px-2 py-1.5 text-sm transition-colors hover:bg-muted/60"
                            >
                                <input
                                    type="checkbox"
                                    class="size-4 rounded border-input accent-primary"
                                    :checked="branchSelected(branch.id)"
                                    :disabled="branchContextLocked && String(branch.id) === String(currentBranchId)"
                                    @change="toggleBranch(branch.id)"
                                />
                                <Building2 class="size-4 shrink-0 text-muted-foreground" />
                                <span class="min-w-0 flex-1 truncate text-foreground" :class="branchContextLocked && String(branch.id) === String(currentBranchId) ? 'opacity-60' : ''">{{ branch.name }}</span>
                                <span v-if="branchContextLocked && String(branch.id) === String(currentBranchId)" class="text-xs text-muted-foreground">Current</span>
                            </label>
                            <p v-if="!branchOptions.length" class="px-2 py-2 text-xs text-muted-foreground">No active branches available.</p>
                        </div>
                        <p v-if="fieldError('branch_ids')" class="field-error">{{ fieldError('branch_ids') }}</p>
                        <p v-else-if="branchContextLocked" class="field-hint">The branch selected in the top navigation is assigned automatically and cannot be removed.</p>
                        <p v-else class="field-hint">Select a branch in the top navigation before saving. An employee may work at multiple branches.</p>
                    </div>

                    <label v-if="editing" class="flex items-center gap-2 text-sm text-foreground">
                        <input v-model="form.is_active" type="checkbox" class="size-4 rounded border-input" /> Active employee
                    </label>
                </section>
            </div>

            <!-- B. Salary structure -->
            <div v-show="tab === 'salary'" class="grid gap-4 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                <section class="card space-y-5 !p-3 sm:!p-4">
                    <div>
                        <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground"><Wallet class="size-4 text-muted-foreground" /> Salary structure</h2>
                        <p class="mt-1 text-sm text-muted-foreground">How they are paid. Any position can be on any salary type.</p>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="label">Pay type *</label>
                            <SearchableSelect v-model="salary.pay_type" :options="payTypeOptions" :clearable="false" />
                            <p v-if="fieldError('salary_structure.pay_type')" class="field-error">{{ fieldError('salary_structure.pay_type') }}</p>
                            <p v-else class="field-hint">The payroll cycle, and what base pay is counted per.</p>
                        </div>
                        <div>
                            <label class="label">Salary type *</label>
                            <SearchableSelect v-model="salary.salary_type" :options="salaryTypeOptions" :clearable="false" />
                            <p v-if="fieldError('salary_structure.salary_type')" class="field-error">{{ fieldError('salary_structure.salary_type') }}</p>
                            <p v-else class="field-hint">{{ SALARY_TYPE_HINTS[salary.salary_type] }}</p>
                        </div>
                    </div>

                    <!-- Base pay: fixed and base + commission -->
                    <div v-if="hasBase" class="space-y-3 border-t pt-4">
                        <h3 class="flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-muted-foreground"><Banknote class="size-3.5" /> Base pay</h3>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <div>
                                <label class="label">Amount {{ perPeriod }} (Rs) *</label>
                                <NumberInput v-model="salary.base_amount" min="0" step="0.01" :class="inputClass('salary_structure.base_amount')" placeholder="0.00" />
                                <p v-if="fieldError('salary_structure.base_amount')" class="field-error">{{ fieldError('salary_structure.base_amount') }}</p>
                            </div>
                        </div>
                    </div>

                    <!-- Commission: base + commission, and commission only.
                         A list, because one person can earn on several things. -->
                    <div v-if="hasCommission" class="space-y-3 border-t pt-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                <Percent class="size-3.5" /> Commission rules
                            </h3>
                            <button class="btn-outline !h-8" type="button" @click="addRule"><Plus class="size-4" /> Add rule</button>
                        </div>

                        <p v-if="fieldError('salary_structure.commission_rules')" class="field-error">{{ fieldError('salary_structure.commission_rules') }}</p>

                        <p v-if="!rules.length" class="rounded-lg border border-dashed px-3 py-6 text-center text-sm text-muted-foreground">
                            No rules yet — this person would earn nothing. Add at least one.
                        </p>

                        <div v-for="(rule, i) in rules" :key="i" class="rounded-lg border border-border bg-muted/20 p-3">
                            <div class="mb-2 flex items-center justify-between gap-2">
                                <p class="text-xs font-medium text-muted-foreground">Rule {{ i + 1 }}</p>
                                <button class="btn-ghost !h-7 !w-7 !px-0 text-destructive" type="button" :aria-label="`Remove rule ${i + 1}`" @click="removeRule(i)">
                                    <Trash2 class="size-4" />
                                </button>
                            </div>

                            <div class="grid gap-3 sm:grid-cols-2">
                                <div>
                                    <label class="label">Earned on *</label>
                                    <SearchableSelect v-model="rule.basis" :options="basisOptions" :clearable="false" />
                                    <p v-if="fieldError(`salary_structure.commission_rules.${i}.basis`)" class="field-error">{{ fieldError(`salary_structure.commission_rules.${i}.basis`) }}</p>
                                    <p v-else class="field-hint">{{ ruleHint(rule) }}</p>
                                </div>

                                <div>
                                    <label class="label">Worked out as *</label>
                                    <SearchableSelect v-model="rule.rate_type" :options="rateTypeOptions" :clearable="false" />
                                </div>

                                <div v-if="needsCategory(rule)">
                                    <label class="label">Menu category *</label>
                                    <SearchableSelect v-model="rule.category_id" :options="categoryOptions" placeholder="Pick a category" :clearable="false" />
                                    <p v-if="fieldError(`salary_structure.commission_rules.${i}.category_id`)" class="field-error">{{ fieldError(`salary_structure.commission_rules.${i}.category_id`) }}</p>
                                </div>

                                <div v-if="needsTarget(rule)">
                                    <label class="label">Sales target (Rs) *</label>
                                    <NumberInput v-model="rule.target_amount" min="0" step="0.01" placeholder="e.g. 300000" />
                                    <p v-if="fieldError(`salary_structure.commission_rules.${i}.target_amount`)" class="field-error">{{ fieldError(`salary_structure.commission_rules.${i}.target_amount`) }}</p>
                                    <p v-else class="field-hint">Nothing is paid until their sales pass this.</p>
                                </div>

                                <div>
                                    <label class="label">{{ isPercent(rule) ? 'Rate (%)' : 'Amount each (Rs)' }} *</label>
                                    <NumberInput
                                        v-model="rule.rate"
                                        min="0"
                                        :max="isPercent(rule) ? 100 : undefined"
                                        :step="isPercent(rule) ? 1 : 0.01"
                                        :placeholder="isPercent(rule) ? 'e.g. 5' : '0.00'"
                                    />
                                    <p v-if="fieldError(`salary_structure.commission_rules.${i}.rate`)" class="field-error">{{ fieldError(`salary_structure.commission_rules.${i}.rate`) }}</p>
                                    <p v-else class="field-hint">{{ isPercent(rule) ? 'A whole-number percent of the value.' : 'A flat amount every time.' }}</p>
                                </div>
                            </div>
                        </div>

                        <p v-if="needsUserLink" class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                            Everything except deliveries is worked out from the orders this person served, so they must be linked to a
                            user account on the Job tab — otherwise these rules can never earn anything.
                        </p>

                        <div v-if="salary.salary_type === 'commission'" class="grid gap-4 border-t pt-3 sm:grid-cols-2">
                            <div>
                                <label class="label">Minimum guaranteed {{ perPeriod }} (Rs)</label>
                                <NumberInput v-model="salary.minimum_guaranteed" min="0" step="0.01" :class="inputClass('salary_structure.minimum_guaranteed')" placeholder="Optional" />
                                <p v-if="fieldError('salary_structure.minimum_guaranteed')" class="field-error">{{ fieldError('salary_structure.minimum_guaranteed') }}</p>
                                <p v-else class="field-hint">Pay never falls below this.</p>
                            </div>
                        </div>
                    </div>
                </section>

                <section class="card space-y-5 !p-3 sm:!p-4 xl:self-start">
                    <div>
                        <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground"><Landmark class="size-4 text-muted-foreground" /> Bank details</h2>
                        <p class="mt-1 text-sm text-muted-foreground">Where the salary is paid. Optional.</p>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-1">
                        <div><label class="label">Bank name</label><input v-model="salary.bank_name" :class="inputClass('salary_structure.bank_name')" placeholder="e.g. HBL" /><p v-if="fieldError('salary_structure.bank_name')" class="field-error">{{ fieldError('salary_structure.bank_name') }}</p></div>
                        <div><label class="label">Account number</label><input v-model="salary.account_number" :class="inputClass('salary_structure.account_number')" placeholder="Account number" /><p v-if="fieldError('salary_structure.account_number')" class="field-error">{{ fieldError('salary_structure.account_number') }}</p></div>
                        <div class="sm:col-span-2 xl:col-span-1"><label class="label">Account title</label><input v-model="salary.account_title" :class="inputClass('salary_structure.account_title')" placeholder="Account holder name" /><p v-if="fieldError('salary_structure.account_title')" class="field-error">{{ fieldError('salary_structure.account_title') }}</p></div>
                    </div>
                </section>
            </div>

            <div class="flex flex-col gap-2 sm:hidden">
                <button class="btn-primary w-full" type="button" :disabled="saving || currentBranchId === null" @click="submit"><Save class="size-4" /> {{ saving ? 'Saving…' : editing ? 'Update employee' : 'Save employee' }}</button>
                <button class="btn-ghost w-full" type="button" @click="router.push({ name: 'hr.employees' })">Cancel</button>
            </div>
        </template>
    </div>
</template>
