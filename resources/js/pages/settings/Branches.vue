<script setup>
import { ref, computed, onMounted } from 'vue';
import { SettingsApi } from '@/lib/settings';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import { askConfirm } from '@/lib/confirm';
import PasswordInput from '@/components/PasswordInput.vue';
import PasswordStrength from '@/components/PasswordStrength.vue';
import { isStrongPassword } from '@/lib/passwordRules';
import {
    Building2, Plus, Pencil, Power, Loader2, Store, CheckCircle2, Users, ReceiptText, Trash2,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/* The outlets a restaurant trades from. Every order, register session, stock
 * movement and staff login is stamped with a branch, but until now one could
 * only be created by the platform provisioner — so an owner opening a second
 * location was stuck. Deliberately follows the Users screen: stat cards, one
 * table, and a slide-in form rather than a separate page.
 */

const rows = ref([]);
const meta = ref({});
const loading = ref(true);
const error = autoHideRef('');
const notice = autoHideRef('');
const saving = ref(false);

const filters = ref({ q: '', status: '', usage: '' });

const fields = [
    { key: 'q', type: 'search', placeholder: 'Name, code, address or phone…' },
    {
        key: 'status',
        type: 'select',
        label: 'Status',
        any: 'Open and closed',
        options: [
            { value: 'open', label: 'Open' },
            { value: 'closed', label: 'Closed' },
        ],
    },
    {
        key: 'usage',
        type: 'select',
        label: 'Trading',
        any: 'Any',
        options: [
            { value: 'trading', label: 'Has taken orders' },
            { value: 'unused', label: 'Never traded' },
        ],
    },
];

const columns = [
    { key: 'name', label: 'Branch', sortable: true },
    { key: 'address', label: 'Address' },
    { key: 'phone', label: 'Phone' },
    { key: 'orders_count', label: 'Orders', align: 'right', numeric: true, sortable: true },
    { key: 'users_count', label: 'Staff', align: 'right', numeric: true, sortable: true },
    { key: 'is_active', label: 'Status' },
];

const blank = () => ({
    id: null,
    name: '',
    address: '',
    phone: '',
    is_active: true,
    manager_name: '',
    manager_email: '',
    manager_password: '',
});
const form = ref(blank());
const formOpen = ref(false);
const formError = autoHideRef('');

const confirm = ref({ open: false, branch: null, busy: false });

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const payload = await SettingsApi.branches({
            q: filters.value.q || undefined,
            status: filters.value.status || undefined,
            usage: filters.value.usage || undefined,
        });
        rows.value = payload.data;
        meta.value = payload.meta ?? {};
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load branches.';
    } finally {
        loading.value = false;
    }
}

const kpis = computed(() => meta.value.kpis ?? null);

function openCreate() {
    form.value = blank();
    formError.value = '';
    formOpen.value = true;
}
function openEdit(branch) {
    form.value = { ...branch };
    formError.value = '';
    formOpen.value = true;
}

async function save() {
    saving.value = true;
    formError.value = '';
    const payload = {
        name: form.value.name,
        address: form.value.address || null,
        phone: form.value.phone || null,
        is_active: form.value.is_active,
        manager_name: form.value.manager_name || null,
        manager_email: form.value.manager_email || null,
        manager_password: form.value.manager_password || null,
    };
    try {
        if (form.value.id) await SettingsApi.updateBranch(form.value.id, payload);
        else await SettingsApi.createBranch(payload);
        formOpen.value = false;
        notice.value = form.value.id ? 'Branch updated.' : 'Branch added.';
        await load();
    } catch (e) {
        formError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not save that branch.';
    } finally {
        saving.value = false;
    }
}

async function askDelete(branch) {
    const ok = await askConfirm({
        title: `Delete ${branch.name}?`,
        message: 'A branch that has never been used is removed for good. One with orders or staff stays closed, so its history is kept.',
        confirmLabel: 'Delete branch',
        tone: 'danger',
    });
    if (!ok) return;
    error.value = '';
    try {
        const res = await SettingsApi.closeBranch(branch.id);
        notice.value = res?.message || 'Branch deleted.';
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not delete that branch.';
    }
}

function askClose(branch) {
    notice.value = '';
    confirm.value = { open: true, branch, busy: false };
}

async function doClose() {
    confirm.value.busy = true;
    const branch = confirm.value.branch;
    try {
        if (branch.is_active) {
            const res = await SettingsApi.closeBranch(branch.id);
            notice.value = res?.message || 'Branch closed.';
        } else {
            await SettingsApi.reopenBranch(branch.id);
            notice.value = `${branch.name} re-opened.`;
        }
        confirm.value.open = false;
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not do that.';
        confirm.value.open = false;
    } finally {
        confirm.value.busy = false;
    }
}

const confirmText = computed(() => {
    const b = confirm.value.branch;
    if (!b) return '';
    if (!b.is_active) return `Re-open ${b.name}? It will be selectable again for staff and new orders.`;
    return b.orders_count > 0
        ? `${b.name} has ${b.orders_count} order(s) against it, so it will be closed rather than deleted — its history stays intact.`
        : `${b.name} has never been used and will be deleted permanently.`;
});
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="flex items-center gap-2 text-2xl font-semibold tracking-tight">
                    <Building2 class="size-6 text-primary" /> Branches
                </h1>
                <p class="text-sm text-muted-foreground">The outlets this restaurant trades from</p>
            </div>
            <button class="btn-primary" @click="openCreate"><Plus class="size-4" /> Add branch</button>
        </div>

        <p v-if="notice" class="rounded-lg border border-primary/30 bg-primary/5 px-4 py-3 text-sm text-primary">{{ notice }}</p>
        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive">{{ error }}</p>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard label="Branches" :value="kpis.total" :icon="Store" tone="primary" sub="on the books" />
            <KpiCard label="Open" :value="kpis.open" :icon="CheckCircle2" tone="success" :sub="`${kpis.closed} closed`" />
            <KpiCard label="Staff assigned" :value="kpis.staff" :icon="Users" tone="brand" sub="active logins" />
            <KpiCard
                label="Orders taken"
                :value="kpis.orders"
                :icon="ReceiptText"
                tone="info"
                :sub="kpis.never_traded ? `${kpis.never_traded} outlet(s) never traded` : 'across every outlet'"
            />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="branches"
            empty="No branches match these filters."
            :on-row-click="openEdit"
        >
            <template #cell-name="{ row: b }">
                <div class="font-medium text-foreground">
                    {{ b.name }}
                    <code v-if="b.code" class="ml-1 rounded bg-muted px-1.5 py-0.5 text-xs">{{ b.code }}</code>
                </div>
            </template>

            <template #cell-address="{ row: b }">
                <span class="block max-w-64 truncate text-muted-foreground" :title="b.address">
                    {{ b.address || '—' }}
                </span>
            </template>

            <template #cell-phone="{ row: b }">
                <span class="text-muted-foreground">{{ b.phone || '—' }}</span>
            </template>

            <template #cell-orders_count="{ row: b }">
                <span :class="b.orders_count ? '' : 'text-muted-foreground'">{{ b.orders_count || '—' }}</span>
            </template>

            <template #cell-users_count="{ row: b }">
                <span :class="b.users_count ? '' : 'text-muted-foreground'">{{ b.users_count || '—' }}</span>
            </template>

            <template #cell-is_active="{ row: b }">
                <span class="badge" :class="b.is_active ? 'badge-success' : 'badge-outline'">
                    {{ b.is_active ? 'Open' : 'Closed' }}
                </span>
            </template>

            <template #actions="{ row: b }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openEdit(b)">
                            <Pencil class="size-4" /> Edit
                        </button>
                        <div class="my-1 h-px bg-border"></div>
                        <div v-if="b.is_main" class="menu-item cursor-default text-muted-foreground">
                            <Building2 class="size-4" /> Main branch cannot be closed
                        </div>
                        <button
                            v-else
                            class="menu-item"
                            :class="b.is_active ? 'text-destructive' : 'text-emerald-600'"
                            @click="close(); askClose(b)"
                        >
                            <Power class="size-4" />
                            {{ b.is_active ? 'Close branch' : 'Re-open branch' }}
                        </button>
                        <button v-if="!b.is_main && !b.is_active" class="menu-item text-destructive" @click="close(); askDelete(b)">
                            <Trash2 class="size-4" /> Delete branch
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>

        <!-- Form -->
        <teleport to="body">
            <div v-if="formOpen" class="fixed inset-0 z-[100] flex items-start justify-center overflow-y-auto bg-slate-950/50 p-4 sm:items-center" @click.self="formOpen = false">
                <div class="relative z-10 flex max-h-[calc(100svh-2rem)] w-full max-w-2xl flex-col overflow-hidden rounded-xl border bg-card shadow-lg">
                    <div class="shrink-0 border-b px-6 py-4">
                        <h2 class="text-lg font-semibold text-foreground">{{ form.id ? 'Edit branch' : 'Add branch' }}</h2>
                    </div>
                    <div class="min-h-0 space-y-4 overflow-y-auto px-6 py-5">
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div>
                                <label class="label">Name</label>
                                <input v-model="form.name" class="input" placeholder="Main Branch" />
                            </div>
                            <div>
                                <label class="label">Phone</label>
                                <input v-model="form.phone" class="input" placeholder="042-1234567" />
                            </div>
                            <div class="sm:col-span-2">
                                <label class="label">Address</label>
                                <input v-model="form.address" class="input" placeholder="12 Main Boulevard, Lahore" />
                                <p class="mt-1 text-xs text-muted-foreground">Printed at the top of this branch's receipts.</p>
                            </div>
                        </div>
                        <div v-if="!form.id" class="space-y-3 rounded-lg border bg-muted/20 p-4">
                            <div>
                                <p class="text-sm font-medium text-foreground">Branch manager</p>
                                <p class="text-xs text-muted-foreground">Optional login with the default manager role.</p>
                            </div>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div class="sm:col-span-2">
                                    <label class="label">Name</label>
                                    <input v-model="form.manager_name" class="input" placeholder="Branch Manager" />
                                </div>
                                <div>
                                    <label class="label">Email</label>
                                    <input v-model="form.manager_email" type="email" class="input" placeholder="manager@business.com" />
                                </div>
                                <div>
                                    <label class="label">Password</label>
                                    <PasswordInput
                                        v-model="form.manager_password"
                                        id="manager_password"
                                        :strength="!!form.manager_password"
                                        :strength-panel="false"
                                        autocomplete="new-password"
                                        placeholder="Choose a strong password"
                                    />
                                </div>
                                <div v-if="form.manager_password" class="sm:col-span-2">
                                    <PasswordStrength :password="form.manager_password" />
                                </div>
                            </div>
                        </div>
                        <label class="flex items-center gap-2 text-sm">
                            <input v-model="form.is_active" type="checkbox" class="size-4" :disabled="form.is_main" />
                            Open for business
                        </label>
                        <p v-if="formError" class="text-sm text-destructive">{{ formError }}</p>
                    </div>
                    <div class="flex shrink-0 justify-end gap-2 border-t px-6 py-4">
                        <button class="btn-outline" @click="formOpen = false">Cancel</button>
                        <button class="btn-primary" :disabled="saving || !form.name || (!!form.manager_password && !isStrongPassword(form.manager_password))" @click="save">
                            <Loader2 v-if="saving" class="size-4 animate-spin" /> Save
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Close / re-open confirmation. An in-app modal, never window.confirm. -->
        <teleport to="body">
        <div v-if="confirm.open" class="fixed inset-0 z-[100] flex items-start justify-center overflow-y-auto p-4 sm:items-center">
            <div class="fixed inset-0 bg-black/50" @click="confirm.open = false"></div>
            <div class="relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto rounded-xl border bg-card p-5 shadow-lg">
                <h2 class="text-lg font-semibold text-foreground">
                    {{ confirm.branch?.is_active ? 'Close this branch?' : 'Re-open this branch?' }}
                </h2>
                <p class="mt-2 text-sm text-muted-foreground">{{ confirmText }}</p>
                <div class="mt-5 flex flex-wrap justify-end gap-2">
                    <button class="btn-ghost" @click="confirm.open = false">Cancel</button>
                    <button
                        :class="confirm.branch?.is_active ? 'btn-destructive' : 'btn-primary'"
                        :disabled="confirm.busy"
                        @click="doClose">
                        <Loader2 v-if="confirm.busy" class="size-4 animate-spin" />
                        {{ confirm.branch?.is_active ? 'Close branch' : 'Re-open' }}
                    </button>
                </div>
            </div>
        </div>
        </teleport>
    </div>
</template>
