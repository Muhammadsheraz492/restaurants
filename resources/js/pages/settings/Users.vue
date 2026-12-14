<script setup>
import { ref, computed, onMounted } from 'vue';
import { SettingsApi } from '@/lib/settings';
import { useAuthStore } from '@/stores/auth';
import DataTable from '@/components/DataTable.vue';
import RowActions from '@/components/RowActions.vue';
import FilterBar from '@/components/FilterBar.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import PosDialog from '@/components/PosDialog.vue';
import { isStrongPassword } from '@/lib/passwordRules';
import {
    Users as UsersIcon, UserCheck, UserX, ShieldCheck, Pencil, KeyRound, Ban, RotateCcw, X,
    Shield, Check, UserPlus, UserCog, Loader2, AlertTriangle,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Staff logins.
 *
 * The other half of "give access to another user": the Roles screen decides
 * what a role may reach, this one decides who is on it. Logins are disabled
 * rather than deleted — a user is attached to voided orders, cash movements and
 * approvals, and removing the row would orphan that history.
 */

const auth = useAuthStore();
const currentBranchId = computed(() => auth.currentBranch?.id ?? null);

const rows = ref([]);
const meta = ref({ roles: [], branches: [] });
const loading = ref(true);
const busy = ref(false);
const error = autoHideRef('');
const formError = autoHideRef('');
const disableError = autoHideRef('');

// All four filters go to the server. Search used to be asked of the API while
// the status tabs sifted the rows already on the page, so the two disagreed
// about what "all" meant the moment a search was typed.
const filters = ref({ search: '', role: '', status: '' });

const fields = computed(() => [
    { key: 'search', type: 'search', placeholder: 'Name, email or phone…' },
    {
        key: 'role',
        type: 'select',
        label: 'Role',
        any: 'All roles',
        options: (meta.value.roles ?? []).map((r) => ({
            value: r.name,
            label: r.label || r.name,
            hint: r.description || undefined,
        })),
    },
    {
        key: 'status',
        type: 'select',
        label: 'Status',
        any: 'Active and disabled',
        options: [
            { value: 'active', label: 'Active' },
            { value: 'inactive', label: 'Disabled' },
        ],
    },
]);

const columns = [
    { key: 'name', label: 'Name', sortable: true },
    { key: 'roles', label: 'Roles' },
    {
        key: 'branch',
        label: 'Branches',
        value: (u) => displayedBranches(u).map((branch) => branch.name).join(', ') || (currentBranchId.value === null ? 'All branches' : ''),
        muted: true,
        sortable: true,
    },
    { key: 'is_active', label: 'Status', sortable: true },
];

// The dialog's branch picker: blank means the login is not tied to one.
const branchOptions = computed(() => (meta.value.branches ?? []).map((b) => ({ value: b.id, label: b.name })));
const selectedBranchOptions = computed(() => branchOptions.value.filter((option) => form.value.branch_ids.includes(option.value)));

const modal = ref(false);
const form = ref(blank());
const detail = ref(null);
const confirmDisable = ref(null);
const branchContextLocked = computed(() => currentBranchId.value !== null);

const detailPermissionGroups = computed(() => {
    const groups = new Map();

    for (const permission of detail.value?.permissions ?? []) {
        const parts = String(permission).split('.');
        const action = parts.pop() || permission;
        const key = parts.join('.') || 'general';

        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push({ permission, action });
    }

    return [...groups.entries()].map(([key, permissions]) => ({
        key,
        label: key === 'general'
            ? 'General access'
            : key.split('.').map((part) => part.replace(/_/g, ' ')).map((part) => part.charAt(0).toUpperCase() + part.slice(1)).join(' · '),
        permissions,
    }));
});

function permissionActionLabel(action) {
    return action
        .replace(/_/g, ' ')
        .replace(/\b\w/g, (letter) => letter.toUpperCase());
}

function displayedBranches(user) {
    const assigned = user.branches?.length
        ? user.branches
        : (user.branch ? [user.branch] : []);

    if (currentBranchId.value === null) {
        return assigned;
    }

    return assigned.filter((branch) => String(branch.id) === String(currentBranchId.value));
}

function blank() {
    return {
        id: null,
        // The member of staff this login belongs to, when it is somebody's.
        employee_id: '',
        employee: null,
        name: '',
        email: '',
        phone: '',
        password: '',
        branch_id: '',
        branch_ids: [],
        is_active: true,
        roles: [],
    };
}

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const payload = await SettingsApi.users({
            search: filters.value.search || undefined,
            role: filters.value.role || undefined,
            status: filters.value.status || undefined,
        });
        rows.value = payload.data;
        meta.value = payload.meta;
    } catch (e) {
        error.value = message(e, 'Could not load users.');
    } finally {
        loading.value = false;
    }
}

function message(e, fallback) {
    return (
        Object.values(e.response?.data?.errors || {})[0]?.[0] ||
        e.response?.data?.message ||
        fallback
    );
}

function openCreate() {
    const fresh = blank();
    if (currentBranchId.value !== null) {
        fresh.branch_id = currentBranchId.value;
        fresh.branch_ids = [currentBranchId.value];
    }
    form.value = fresh;
    formError.value = '';
    modal.value = true;
}

/**
 * Staff without a login, plus whoever this user already is.
 *
 * The meta list only carries unlinked staff, so on an edit the person's own
 * employee would vanish from the dropdown the moment it opened.
 */
const employeeOptions = computed(() => {
    const label = (e) => (e.email ? `${e.name} · ${e.email}` : e.name);
    const free = (meta.value.employees || []).map((e) => ({ value: e.id, label: label(e) }));
    const mine = form.value.employee;

    return mine && !free.some((o) => o.value === mine.id)
        ? [{ value: mine.id, label: label(mine) }, ...free]
        : free;
});

/**
 * Picking somebody fills the login in from their record. An employee with no
 * email on file leaves it blank for you to type, and that address is written
 * back to them when the login is created.
 */
function onEmployeePicked(id) {
    const employee = (meta.value.employees || []).find((e) => e.id === id);

    // Only a NEW login is filled in from the employee. On an edit the login's
    // own name and email are the ones that matter, so they are left alone.
    if (!employee || form.value.id) return;

    form.value.name = employee.name;
    form.value.email = employee.email || '';
    form.value.phone = employee.phone || '';
    const branchId = currentBranchId.value ?? employee.branch_id;
    form.value.branch_ids = branchId ? [branchId] : [];
    form.value.branch_id = branchId || '';
}

const pickedEmployee = computed(() => {
    const picked = form.value.employee_id;

    return (meta.value.employees || []).find((e) => e.id === picked)
        || (form.value.employee?.id === picked ? form.value.employee : null);
});

function openEdit(user) {
    const assigned = user.branches || [];
    const assignedIds = user.branch_ids?.length
        ? [...user.branch_ids]
        : (user.branch_id ? [user.branch_id] : []);
    if (currentBranchId.value !== null && !assignedIds.some((id) => String(id) === String(currentBranchId.value))) {
        assignedIds.push(currentBranchId.value);
    }
    const defaultBranch = currentBranchId.value
        ?? assigned.find((branch) => branch.is_default)?.id
        ?? user.branch_id
        ?? assignedIds[0]
        ?? '';

    form.value = {
        id: user.id,
        employee_id: user.employee_id || '',
        // Kept so this user's own employee stays in the dropdown.
        employee: user.employee || null,
        name: user.name,
        email: user.email,
        phone: user.phone || '',
        password: '',
        branch_id: defaultBranch,
        branch_ids: assignedIds,
        is_active: user.is_active,
        roles: [...user.roles],
    };
    formError.value = '';
    modal.value = true;
}

// A built-in role is shown by its label ("manager" reads "Branch owner").
const roleLabel = (name) => meta.value.roles?.find((r) => r.name === name)?.label || name;

const holdsAdmin = computed(() => form.value.roles.includes('admin'));

// Only an admin can hand out the admin role or touch an admin's login — the
// server refuses anyone else, so the screen does not offer it (RBAC-008).
const assignableRoles = computed(() =>
    (meta.value.roles ?? []).filter((r) => auth.isAdmin || r.name !== 'admin'),
);
// The restaurant owner's login is fixed: nobody edits, demotes or disables it.
const canManage = (u) => !u.is_owner && (auth.isAdmin || !u.roles.includes('admin'));
// The API deliberately refuses to disable the login that is currently in use
// (including the admin and built-in Branch owner logins). Keep the action out
// of the menu instead of letting the user open a confirmation that can never
// succeed.
const canDisable = (u) =>
    auth.can('settings.users.disable')
    && canManage(u)
    && String(u.id) !== String(auth.user?.id);

/**
 * A phone number is digits and the usual separators — a leading +, spaces,
 * dashes, brackets. Anything else (an email pasted into the wrong box, say)
 * is dropped as it is typed; the API checks the same shape.
 */
function onPhoneInput(event) {
    const cleaned = event.target.value
        .replace(/[^\d+\s\-()]/g, '')
        .replace(/(?!^)\+/g, '')
        .slice(0, 20);

    form.value.phone = cleaned;
    if (event.target.value !== cleaned) event.target.value = cleaned;
}

function toggleRole(name) {
    const at = form.value.roles.indexOf(name);
    if (at === -1) form.value.roles.push(name);
    else form.value.roles.splice(at, 1);
}

function toggleBranch(id) {
    if (branchContextLocked.value && String(id) === String(currentBranchId.value)) return;

    const selected = form.value.branch_ids.includes(id);

    if (selected) {
        form.value.branch_ids = form.value.branch_ids.filter((branchId) => branchId !== id);
        if (String(form.value.branch_id) === String(id)) {
            form.value.branch_id = form.value.branch_ids[0] || '';
        }
    } else {
        form.value.branch_ids = [...form.value.branch_ids, id];
        if (!form.value.branch_id) form.value.branch_id = id;
    }
}

async function save() {
    busy.value = true;
    formError.value = '';
    try {
        const payload = {
            employee_id: form.value.employee_id || null,
            name: form.value.name,
            email: form.value.email,
            phone: form.value.phone || null,
            branch_id: form.value.branch_id || null,
            branch_ids: form.value.branch_ids,
            is_active: form.value.is_active,
            roles: form.value.roles,
        };

        // Blank means "leave it alone" on an edit; both are required on create.
        if (form.value.password) payload.password = form.value.password;

        if (form.value.id) await SettingsApi.updateUser(form.value.id, payload);
        else await SettingsApi.createUser(payload);

        modal.value = false;
        await load();
    } catch (e) {
        formError.value = message(e, 'Could not save the user.');
    } finally {
        busy.value = false;
    }
}

async function showDetail(user) {
    error.value = '';
    try {
        detail.value = await SettingsApi.user(user.id);
    } catch (e) {
        error.value = message(e, 'Could not load that user.');
    }
}

async function disable() {
    busy.value = true;
    disableError.value = '';
    try {
        await SettingsApi.disableUser(confirmDisable.value.id);
        confirmDisable.value = null;
        await load();
    } catch (e) {
        disableError.value = message(e, 'Could not disable that login.');
    } finally {
        busy.value = false;
    }
}

async function enable(user) {
    busy.value = true;
    error.value = '';
    try {
        await SettingsApi.enableUser(user.id);
        await load();
    } catch (e) {
        error.value = message(e, 'Could not enable that login.');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Users</h1>
                <p class="text-sm text-muted-foreground">
                    Staff logins and the roles that decide what each one can reach.
                </p>
            </div>
            <button
                v-if="auth.can('settings.users.create')"
                class="btn-primary disabled:cursor-not-allowed disabled:opacity-50"
                :disabled="currentBranchId === null"
                :title="currentBranchId === null ? 'Select a branch before creating a user.' : 'New user'"
                @click="openCreate"
            >
                New user
            </button>
        </div>

        <KpiGrid :cols="4">
            <KpiCard label="Staff logins" :value="meta.total || 0" :icon="UsersIcon" />
            <KpiCard label="Active" :value="meta.active || 0" :icon="UserCheck" tone="success" />
            <KpiCard label="Disabled" :value="meta.inactive || 0" :icon="UserX" tone="muted" />
            <KpiCard label="Admins" :value="meta.admins || 0" :icon="ShieldCheck" sub="full access" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">
            {{ error }}
        </p>

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="logins"
            empty="No users here."
        >
            <template #cell-name="{ row: u }">
                <p class="font-medium text-foreground">
                    {{ u.name }}
                    <span v-if="u.is_owner" class="badge ml-1 bg-primary/10 text-primary">Owner</span>
                </p>
                <p class="text-xs text-muted-foreground">{{ u.email }}</p>
            </template>
            <template #cell-roles="{ row: u }">
                <div class="flex flex-wrap gap-1">
                    <span v-if="!u.roles.length" class="text-xs text-muted-foreground">No role</span>
                    <span
                        v-for="r in u.roles"
                        :key="r"
                        class="badge"
                        :class="r === 'admin' ? 'bg-primary/10 text-primary' : ''"
                    >{{ roleLabel(r) }}</span>
                </div>
            </template>
            <template #cell-is_active="{ row: u }">
                <span :class="u.is_active ? 'badge-success' : 'badge-danger'">
                    {{ u.is_active ? 'Active' : 'Disabled' }}
                </span>
            </template>
            <template #actions="{ row: u }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); showDetail(u)">
                            <KeyRound class="size-4" /> What can they reach?
                        </button>
                        <button
                            v-if="auth.can('settings.users.edit') && canManage(u)"
                            class="menu-item"
                            @click="close(); openEdit(u)"
                        >
                            <Pencil class="size-4" /> Edit
                        </button>
                        <template v-if="canDisable(u)">
                            <div class="my-1 h-px bg-border"></div>
                            <button
                                v-if="u.is_active"
                                class="menu-item text-destructive hover:text-destructive"
                                @click="close(); disableError = ''; confirmDisable = u"
                            >
                                <Ban class="size-4" /> Disable login
                            </button>
                            <button v-else class="menu-item" @click="close(); enable(u)">
                                <RotateCcw class="size-4" /> Enable login
                            </button>
                        </template>
                    </template>
                </RowActions>
            </template>
        </DataTable>

        <!-- Create / edit — laid out like the inventory-pos user form: the login
             on the left, the roles as cards on the right. Wide enough that
             every role is in view at once, so nobody scrolls to find one. -->
        <teleport to="body">
            <div v-if="modal" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="modal = false"></div>
                <div class="relative z-10 flex w-full max-w-5xl flex-col overflow-hidden rounded-xl border bg-card shadow-xl sm:max-h-[calc(100svh-2rem)]">
                    <!-- Header -->
                    <div class="flex items-start gap-3 border-b px-5 py-4">
                        <div class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
                            <UserCog v-if="form.id" class="size-5" />
                            <UserPlus v-else class="size-5" />
                        </div>
                        <div class="min-w-0 flex-1">
                            <h2 class="text-lg font-semibold text-foreground">
                                {{ form.id ? 'Edit user' : 'New user' }}
                            </h2>
                            <p class="text-sm text-muted-foreground">
                                {{ form.id ? 'Update the login and the roles it holds.' : 'Give someone a login and choose what they can reach.' }}
                            </p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" aria-label="Close" @click="modal = false"><X class="size-4" /></button>
                    </div>

                    <!-- Body -->
                    <div class="grid flex-1 sm:overflow-y-auto lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]">
                        <!-- Login details -->
                        <section class="space-y-3 p-5 lg:border-r">
                            <h3 class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Login</h3>

                            <!-- Making the login for a member of staff links
                                 the two records, which is what lets them earn
                                 commission on orders and shifts. -->
                            <div>
                                <label class="label">{{ form.id ? 'Employee' : 'For which employee' }}</label>
                                <SearchableSelect
                                    v-model="form.employee_id"
                                    :options="employeeOptions"
                                    placeholder="Nobody — a plain login"
                                    any-label="Nobody — a plain login"
                                    @update:model-value="onEmployeePicked"
                                />
                                <p v-if="pickedEmployee && !pickedEmployee.email" class="field-hint">
                                    {{ pickedEmployee.name }} has no email on file — the one you type below is saved to their record too.
                                </p>
                                <p v-else-if="pickedEmployee" class="field-hint">
                                    Linked on save, so orders and shifts they ring up are credited to them.
                                </p>
                                <p v-else-if="form.id" class="field-hint">
                                    Not linked to anybody. Only staff without a login of their own are listed.
                                </p>
                                <p v-else class="field-hint">Only staff without a login are listed.</p>
                            </div>

                            <div>
                                <label class="label">Name <span class="text-destructive">*</span></label>
                                <input v-model="form.name" class="input" placeholder="Ayesha Khan" />
                            </div>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div>
                                    <label class="label">Email <span class="text-destructive">*</span></label>
                                    <input v-model="form.email" type="email" class="input" placeholder="ayesha@restaurant.pk" />
                                </div>
                                <div>
                                    <label class="label">Phone</label>
                                    <input
                                        :value="form.phone"
                                        type="tel"
                                        inputmode="tel"
                                        autocomplete="tel"
                                        maxlength="20"
                                        class="input"
                                        placeholder="0300-1234567"
                                        @input="onPhoneInput"
                                    />
                                </div>
                            </div>
                            <div>
                                <label class="label">
                                    {{ form.id ? 'New password' : 'Password' }}
                                    <span v-if="!form.id" class="text-destructive">*</span>
                                </label>
                                <PasswordInput
                                    v-model="form.password"
                                    :strength="!form.id || !!form.password"
                                    autocomplete="new-password"
                                    :placeholder="form.id ? 'Leave blank to keep the current one' : 'Choose a strong password'"
                                />
                            </div>
                            <div>
                                <label class="label">Branch access</label>
                                <div class="space-y-1 rounded-lg border p-2">
                                    <label
                                        v-for="branch in meta.branches"
                                        :key="branch.id"
                                        class="flex cursor-pointer items-center gap-2 rounded-md px-2 py-1.5 text-sm transition-colors hover:bg-muted/60"
                                    >
                                        <input
                                            type="checkbox"
                                            class="size-4 rounded border-input accent-primary"
                                            :checked="form.branch_ids.includes(branch.id)"
                                            :disabled="branchContextLocked && String(branch.id) === String(currentBranchId)"
                                            @change="toggleBranch(branch.id)"
                                        />
                                        <span
                                            class="min-w-0 flex-1 truncate text-foreground"
                                            :class="branchContextLocked && String(branch.id) === String(currentBranchId) ? 'opacity-60' : ''"
                                        >{{ branch.name }}</span>
                                        <span v-if="String(form.branch_id) === String(branch.id)" class="text-xs text-primary">Default</span>
                                    </label>
                                    <p v-if="!meta.branches?.length" class="px-2 py-2 text-xs text-muted-foreground">
                                        No active branches available.
                                    </p>
                                </div>
                                <p v-if="branchContextLocked" class="field-hint">
                                    {{ branchOptions.find((branch) => String(branch.value) === String(currentBranchId))?.label || 'Current branch' }} is selected from the top navigation and cannot be removed here.
                                </p>
                                <p v-else class="field-hint">A user can work in more than one assigned branch.</p>
                                <div v-if="form.branch_ids.length" class="mt-2">
                                    <label class="label">Default branch</label>
                                    <SearchableSelect
                                        v-model="form.branch_id"
                                        :options="selectedBranchOptions"
                                        :clearable="false"
                                        :disabled="branchContextLocked"
                                        placeholder="Choose a default branch"
                                    />
                                </div>
                            </div>
                            <div class="flex items-center justify-between gap-3 rounded-lg border px-3 py-2.5">
                                <div>
                                    <p class="text-sm font-medium text-foreground">Active</p>
                                    <p class="text-xs text-muted-foreground">A disabled login cannot sign in.</p>
                                </div>
                                <ToggleSwitch v-model="form.is_active" label="This login is active" />
                            </div>
                        </section>

                        <!-- Roles: pick as many as the job needs -->
                        <section class="space-y-3 border-t p-5 lg:border-t-0">
                            <div class="flex items-end justify-between gap-3">
                                <div>
                                    <h3 class="flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                        <Shield class="size-3.5" /> Roles
                                    </h3>
                                    <p class="mt-0.5 text-xs text-muted-foreground">
                                        Pick one or more — the login reaches everything any of them opens.
                                    </p>
                                </div>
                                <span class="shrink-0 text-xs font-medium" :class="form.roles.length ? 'text-primary' : 'text-muted-foreground'">
                                    {{ form.roles.length }} selected
                                </span>
                            </div>

                            <p v-if="!assignableRoles.length" class="rounded-lg border border-dashed px-3 py-6 text-center text-sm text-muted-foreground">
                                No roles yet — create one under Roles &amp; permissions first.
                            </p>
                            <div v-else class="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
                                <button
                                    v-for="r in assignableRoles"
                                    :key="r.id"
                                    type="button"
                                    class="flex items-start gap-2.5 rounded-lg border p-3 text-left transition-colors"
                                    :class="form.roles.includes(r.name) ? 'border-primary bg-primary/5' : 'hover:bg-muted/50'"
                                    :aria-pressed="form.roles.includes(r.name)"
                                    @click="toggleRole(r.name)"
                                >
                                    <span
                                        class="mt-0.5 flex size-4 shrink-0 items-center justify-center rounded border transition-colors"
                                        :class="form.roles.includes(r.name) ? 'border-primary bg-primary text-primary-foreground' : 'border-muted-foreground/40'"
                                    >
                                        <Check v-if="form.roles.includes(r.name)" class="size-3" />
                                    </span>
                                    <span class="min-w-0">
                                        <span class="block text-sm font-medium text-foreground">{{ r.label || r.name }}</span>
                                        <span class="line-clamp-2 text-xs text-muted-foreground">{{ r.description || 'No description' }}</span>
                                    </span>
                                </button>
                            </div>

                            <p v-if="holdsAdmin" class="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-700">
                                <AlertTriangle class="mt-0.5 size-3.5 shrink-0" />
                                The admin role hands over the whole system, including logins and roles.
                            </p>
                        </section>
                    </div>

                    <!-- Footer -->
                    <div class="flex flex-wrap items-center justify-end gap-2 border-t bg-muted/30 px-5 py-3">
                        <p v-if="formError" class="mr-auto text-sm text-destructive">{{ formError }}</p>
                        <button class="btn-ghost" @click="modal = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy || ((!form.id || form.password) && !isStrongPassword(form.password))" @click="save">
                            <Loader2 v-if="busy" class="size-4 animate-spin" />
                            {{ busy ? 'Saving…' : form.id ? 'Update user' : 'Create user' }}
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Effective permissions -->
        <PosDialog
            :open="!!detail"
            title="Access overview"
            :subtitle="detail ? `${detail.name} · ${detail.permissions?.length || 0} permissions` : ''"
            :icon="KeyRound"
            size="lg"
            body-class="px-5 py-4"
            @close="detail = null"
        >
            <div v-if="detail" class="space-y-5">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <p class="text-sm font-medium text-foreground">Roles assigned</p>
                        <div class="mt-2 flex flex-wrap gap-1.5">
                            <span v-for="r in detail.roles" :key="r" class="badge bg-primary/10 text-primary">
                                {{ roleLabel(r) }}
                            </span>
                            <span v-if="!detail.roles?.length" class="text-sm text-muted-foreground">No roles assigned</span>
                        </div>
                    </div>
                    <div class="rounded-xl border bg-muted/35 px-4 py-3 text-right">
                        <p class="text-[11px] font-semibold uppercase tracking-[0.12em] text-muted-foreground">Effective access</p>
                        <p class="mt-1 text-2xl font-semibold tabular-nums text-foreground">{{ detail.permissions?.length || 0 }}</p>
                        <p class="text-xs text-muted-foreground">permissions</p>
                    </div>
                </div>

                <div v-if="detail.roles.includes('admin')" class="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-700">
                    <ShieldCheck class="mt-0.5 size-4 shrink-0" />
                    <p>This user is an admin, so they can reach every screen regardless of the list below.</p>
                </div>

                <div v-if="!detail.permissions?.length" class="rounded-xl border border-dashed px-4 py-8 text-center">
                    <Shield class="mx-auto size-7 text-muted-foreground/60" />
                    <p class="mt-2 text-sm font-medium text-foreground">No permissions assigned</p>
                    <p class="mt-1 text-sm text-muted-foreground">This login can sign in but cannot open any protected screen.</p>
                </div>
                <div v-else class="grid gap-3 sm:grid-cols-2">
                    <section
                        v-for="group in detailPermissionGroups"
                        :key="group.key"
                        class="rounded-xl border bg-muted/20 p-3.5"
                    >
                        <div class="flex items-center justify-between gap-3">
                            <h3 class="min-w-0 truncate text-sm font-semibold text-foreground">{{ group.label }}</h3>
                            <span class="shrink-0 text-xs tabular-nums text-muted-foreground">{{ group.permissions.length }}</span>
                        </div>
                        <div class="mt-3 flex flex-wrap gap-1.5">
                            <span
                                v-for="item in group.permissions"
                                :key="item.permission"
                                class="inline-flex items-center gap-1 rounded-md border border-primary/15 bg-primary/5 px-2 py-1 text-xs font-medium text-foreground"
                                :title="item.permission"
                            >
                                <Check class="size-3 text-primary" />
                                {{ permissionActionLabel(item.action) }}
                            </span>
                        </div>
                    </section>
                </div>
            </div>

            <template #footer>
                <div class="flex justify-end">
                    <button class="btn-primary" @click="detail = null">Done</button>
                </div>
            </template>
        </PosDialog>

        <!-- Disable confirmation -->
        <teleport to="body">
            <div v-if="confirmDisable" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="confirmDisable = null"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Disable {{ confirmDisable.name }}?</h2>
                    <p class="mt-2 text-sm text-muted-foreground">
                        They will be signed out and cannot sign in again until you enable the login.
                        Their past sales, voids and approvals stay on record.
                    </p>
                    <p v-if="disableError" class="mt-3 text-sm text-destructive">{{ disableError }}</p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="confirmDisable = null">Cancel</button>
                        <button class="btn-destructive" :disabled="busy" @click="disable">
                            {{ busy ? 'Disabling…' : 'Disable login' }}
                        </button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
