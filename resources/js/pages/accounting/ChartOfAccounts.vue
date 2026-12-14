<script setup>
import { useAuthStore } from '@/stores/auth';
import { ref, computed, onMounted } from 'vue';
import { AccountingApi } from '@/lib/admin';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import { askConfirm } from '@/lib/confirm';
import SearchableSelect from '@/components/SearchableSelect.vue';
import { Plus, X, Loader2, Eye, BookOpen, CheckCircle2, Layers, FileText, ChevronRight, Pencil, Power, Trash2 } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * The chart of accounts.
 *
 * Headers (1000 Assets, 1100 Current Assets) group the tree and never carry a
 * posting; leaf rows are where the journal lands. Postings reference accounts
 * by `code`, so renaming an account never rewrites history. The detail popup
 * mirrors the reference app's account screen: facts on the left, balance and
 * properties on the right.
 */
const { format } = useMoney();
const auth = useAuthStore();

const TYPE_LABEL = { asset: 'Asset', liability: 'Liability', equity: 'Equity', income: 'Income', expense: 'Expense' };
const TYPE_PILL = {
    asset: 'bg-sky-100 text-sky-700',
    liability: 'bg-rose-100 text-rose-700',
    equity: 'bg-violet-100 text-violet-700',
    income: 'bg-emerald-100 text-emerald-700',
    expense: 'bg-amber-100 text-amber-700',
};

const rows = ref([]);
const types = ref([]);
const kpis = ref(null);
const branchContext = ref(null);
const loading = ref(true);
const error = autoHideRef('');

const filters = ref({ q: '', type: '' });

const typeOptions = computed(() => types.value.map((t) => ({ value: t, label: TYPE_LABEL[t] || t })));

const fields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Code or name…' },
    {
        key: 'type',
        type: 'select',
        label: 'Type',
        any: 'All types',
        options: types.value.map((t) => ({ value: t, label: TYPE_LABEL[t] || t })),
    },
]);

const columns = [
    { key: 'code', label: 'Code', sortable: true },
    { key: 'name', label: 'Account name', sortable: true },
    { key: 'type', label: 'Type', sortable: true },
    { key: 'parent', label: 'Parent', muted: true, value: (a) => a.parent?.name ?? null },
    { key: 'balance', label: 'Balance', align: 'right', numeric: true, sortable: true },
    { key: 'is_active', label: 'Status' },
];

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const params = {
            q: filters.value.q || undefined,
            type: filters.value.type || undefined,
        };
        const res = await AccountingApi.accounts(params);
        rows.value = res.data;
        types.value = res.meta?.types ?? [];
        kpis.value = res.meta?.kpis ?? null;
        branchContext.value = res.meta?.branch ?? null;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the chart of accounts.';
    } finally {
        loading.value = false;
    }
}

/* ---- Create ------------------------------------------------------------- */

const accountForm = ref({ open: false, id: null, code: '', name: '', type: '', description: '', busy: false, error: '' });

function openCreate() {
    accountForm.value = { open: true, id: null, code: '', name: '', type: '', description: '', busy: false, error: '' };
}

// Editing keeps the code and type: every posting hangs off them.
async function openEdit(a) {
    let description = a.description ?? '';
    try {
        description = (await AccountingApi.account(a.id))?.description ?? '';
    } catch (_) {
        // The list row is enough to rename it.
    }
    accountForm.value = { open: true, id: a.id, code: a.code, name: a.name, type: a.type, description, busy: false, error: '' };
}

const firstError = (e, fallback) => Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || fallback;

async function toggleActive(a) {
    error.value = '';
    try {
        await AccountingApi.updateAccount(a.id, { is_active: !a.is_active });
        await load();
    } catch (e) {
        error.value = firstError(e, 'Could not change that account.');
    }
}

async function removeAccount(a) {
    const ok = await askConfirm({
        title: `Delete ${a.code} ${a.name}?`,
        message: 'Only an account with no postings can be deleted. One that has been used stays, and can be deactivated instead.',
        confirmLabel: 'Delete',
        tone: 'danger',
    });
    if (!ok) return;
    error.value = '';
    try {
        await AccountingApi.deleteAccount(a.id);
        await load();
    } catch (e) {
        error.value = firstError(e, 'Could not delete that account.');
    }
}

async function saveAccount() {
    if (!accountForm.value.code || !accountForm.value.name || !accountForm.value.type) return;
    accountForm.value.busy = true;
    accountForm.value.error = '';
    try {
        if (accountForm.value.id) {
            await AccountingApi.updateAccount(accountForm.value.id, {
                name: accountForm.value.name,
                description: accountForm.value.description || null,
            });
        } else {
            await AccountingApi.createAccount({
                code: accountForm.value.code,
                name: accountForm.value.name,
                type: accountForm.value.type,
                description: accountForm.value.description || null,
                is_active: true,
            });
        }
        accountForm.value.open = false;
        await load();
    } catch (e) {
        accountForm.value.error = firstError(e, 'Could not save the account.');
    } finally {
        accountForm.value.busy = false;
    }
}

/* ---- Detail popup ------------------------------------------------------- */

const viewing = ref(null); // the account currently on screen
const detail = ref(null);
const detailLoading = ref(false);
const detailError = autoHideRef('');

async function openShow(a) {
    viewing.value = { id: a.id, code: a.code, name: a.name, type: a.type, is_header: a.is_header };
    detail.value = null;
    detailLoading.value = true;
    detailError.value = '';
    try {
        detail.value = await AccountingApi.account(a.id);
    } catch (e) {
        detailError.value = e.response?.data?.message || 'Could not load this account.';
    } finally {
        detailLoading.value = false;
    }
}

function openParent() {
    if (detail.value?.parent) openShow(detail.value.parent);
}

function closeShow() {
    viewing.value = null;
    detail.value = null;
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Chart of accounts</h1>
                <p class="text-sm text-muted-foreground">
                    One global chart for the tenant; balances below use {{ branchContext?.name || 'the active branch' }}
                </p>
            </div>
            <button class="btn-primary" @click="openCreate"><Plus class="size-4" /> Add account</button>
        </div>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard
                label="Accounts"
                :value="kpis.total"
                tone="primary"
                :icon="BookOpen"
                :sub="`${kpis.headers} header groups`"
            />
            <KpiCard
                label="Active"
                :value="kpis.active"
                tone="success"
                :icon="CheckCircle2"
                :sub="`${Math.max(0, kpis.total - kpis.active)} inactive`"
            />
            <KpiCard
                label="Header groups"
                :value="kpis.headers"
                tone="info"
                :icon="Layers"
                sub="hold the balance of their lines"
            />
            <KpiCard
                label="In use"
                :value="kpis.in_use"
                tone="muted"
                :icon="FileText"
                sub="accounts the journal has posted to"
            />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="accounts"
            empty="No accounts match these filters."
            :on-row-click="openShow"
        >
            <template #cell-code="{ row: a }">
                <code class="rounded bg-muted px-2 py-1 text-xs">{{ a.code }}</code>
            </template>

            <template #cell-name="{ row: a }">
                <div :style="{ paddingLeft: `${Math.min(Math.max((a.level - 1), 0), 3) * 1.4}rem` }">
                    <span class="text-sm" :class="a.is_header ? 'font-semibold text-foreground' : ''">
                        {{ a.name }}
                    </span>
                    <span v-if="a.is_header" class="badge badge-outline ml-2 text-xs">Header</span>
                </div>
            </template>

            <template #cell-type="{ row: a }">
                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium" :class="TYPE_PILL[a.type] || 'bg-muted text-muted-foreground'">
                    {{ TYPE_LABEL[a.type] || a.type }}
                </span>
            </template>

            <template #cell-balance="{ row: a }">
                <span class="tabular-nums" :class="a.balance < 0 ? 'text-destructive' : ''">{{ format(a.balance || 0) }}</span>
            </template>

            <template #cell-is_active="{ row: a }">
                <span class="badge" :class="a.is_active ? 'badge-success' : 'badge-outline'">
                    {{ a.is_active ? 'Active' : 'Inactive' }}
                </span>
            </template>

            <template #actions="{ row: a }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openShow(a)">
                            <Eye class="size-4" /> View
                        </button>
                        <template v-if="!a.is_header && auth.can('accounting.ledger.manage_accounts')">
                            <button class="menu-item" @click="close(); openEdit(a)">
                                <Pencil class="size-4" /> Edit
                            </button>
                            <button v-if="!a.is_system" class="menu-item" @click="close(); toggleActive(a)">
                                <Power class="size-4" /> {{ a.is_active ? 'Deactivate' : 'Activate' }}
                            </button>
                            <button v-if="!a.is_system" class="menu-item text-destructive" @click="close(); removeAccount(a)">
                                <Trash2 class="size-4" /> Delete
                            </button>
                        </template>
                    </template>
                </RowActions>
            </template>
        </DataTable>

        <!-- New account -->
        <teleport to="body">
            <div v-if="accountForm.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="accountForm.open = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto">
                    <div class="flex items-start justify-between">
                        <div>
                            <h2 class="text-lg font-semibold text-foreground">{{ accountForm.id ? 'Edit account' : 'New account' }}</h2>
                            <p class="mt-0.5 text-sm text-muted-foreground">Leaf accounts are what postings land on</p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="accountForm.open = false"><X class="size-4" /></button>
                    </div>

                    <p v-if="accountForm.error" class="mt-3 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">{{ accountForm.error }}</p>

                    <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label class="label">Code *</label>
                            <input v-model="accountForm.code" class="input" placeholder="e.g. 7550" inputmode="numeric" maxlength="4" :disabled="!!accountForm.id" />
                            <p v-if="!accountForm.id" class="mt-1 text-xs text-muted-foreground">4 digits: 1xxx assets, 2xxx liabilities, 3xxx equity, 4xxx income, 5xxx–8xxx expenses.</p>
                        </div>
                        <div>
                            <label class="label">Type *</label>
                            <SearchableSelect v-model="accountForm.type" :options="typeOptions" :clearable="false" placeholder="Select…" :disabled="!!accountForm.id" />
                        </div>
                        <div class="sm:col-span-2">
                            <label class="label">Name *</label>
                            <input v-model="accountForm.name" class="input" placeholder="Kitchen supplies" />
                        </div>
                        <div class="sm:col-span-2">
                            <label class="label">Description</label>
                            <input v-model="accountForm.description" class="input" placeholder="Optional" />
                        </div>
                    </div>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="accountForm.open = false">Cancel</button>
                        <button
                            class="btn-primary"
                            :disabled="accountForm.busy || !accountForm.code || !accountForm.name || !accountForm.type"
                            @click="saveAccount"
                        >
                            <Loader2 v-if="accountForm.busy" class="size-4 animate-spin" /> Save
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Account detail (mirrors the reference app's account screen) -->
        <teleport to="body">
            <div v-if="viewing" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="closeShow"></div>
                <div class="card relative z-10 flex sm:max-h-[90vh] w-full max-w-4xl flex-col sm:overflow-y-auto">
                    <!-- Header -->
                    <div class="flex items-start justify-between gap-4 border-b pb-4">
                        <div class="flex min-w-0 items-center gap-3">
                            <code class="rounded bg-muted px-2 py-1 text-xs">{{ viewing.code }}</code>
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h2 class="truncate text-xl font-semibold text-foreground">{{ viewing.name }}</h2>
                                    <span class="badge" :class="detail?.is_active ? 'badge-success' : 'badge-outline'">
                                        {{ detail?.is_active ? 'Active' : 'Inactive' }}
                                    </span>
                                    <span v-if="detail?.is_header" class="badge badge-outline">Header</span>
                                    <span v-if="detail?.is_system" class="badge badge-outline">System</span>
                                </div>
                                <p class="mt-1 text-sm text-muted-foreground">Code {{ viewing.code }}</p>
                            </div>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="closeShow"><X class="size-4" /></button>
                    </div>

                    <p v-if="detailError" class="mt-3 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">{{ detailError }}</p>

                    <div v-if="detailLoading" class="flex items-center gap-2 py-10 text-sm text-muted-foreground">
                        <Loader2 class="size-4 animate-spin" /> Loading this account…
                    </div>

                    <div v-else-if="detail" class="mt-5 grid gap-5 lg:grid-cols-3">
                        <!-- Facts -->
                        <div class="space-y-5 lg:col-span-2">
                            <div class="card p-5">
                                <h3 class="text-sm font-semibold uppercase tracking-wide text-muted-foreground">Account details</h3>
                                <dl class="mt-4 grid gap-x-6 gap-y-4 sm:grid-cols-2">
                                    <div>
                                        <dt class="text-xs font-medium text-muted-foreground">Code</dt>
                                        <dd class="mt-1"><code class="rounded bg-muted px-2 py-1 text-sm">{{ detail.code }}</code></dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs font-medium text-muted-foreground">Name</dt>
                                        <dd class="mt-1 font-medium">{{ detail.name }}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs font-medium text-muted-foreground">Type</dt>
                                        <dd class="mt-1">
                                            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium" :class="TYPE_PILL[detail.type] || 'bg-muted text-muted-foreground'">
                                                {{ TYPE_LABEL[detail.type] || detail.type }}
                                            </span>
                                        </dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs font-medium text-muted-foreground">Normal balance</dt>
                                        <dd class="mt-1 capitalize">{{ detail.normal_balance }}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs font-medium text-muted-foreground">Parent account</dt>
                                        <dd class="mt-1">
                                            <button v-if="detail.parent" type="button" class="inline-flex items-center gap-1 font-medium text-primary hover:underline" @click="openParent">
                                                {{ detail.parent.code }} · {{ detail.parent.name }}
                                                <ChevronRight class="size-3.5" />
                                            </button>
                                            <span v-else class="text-muted-foreground">None (root)</span>
                                        </dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs font-medium text-muted-foreground">Level</dt>
                                        <dd class="mt-1">{{ detail.level }}</dd>
                                    </div>
                                    <div class="sm:col-span-2">
                                        <dt class="text-xs font-medium text-muted-foreground">Description</dt>
                                        <dd class="mt-1 text-muted-foreground">{{ detail.description || 'No description' }}</dd>
                                    </div>
                                </dl>
                            </div>

                            <div v-if="detail.is_header" class="card p-5">
                                <div class="flex items-center justify-between">
                                    <div>
                                        <h3 class="text-sm font-semibold uppercase tracking-wide text-muted-foreground">Child accounts</h3>
                                        <p class="mt-0.5 text-xs text-muted-foreground">Accounts under this header</p>
                                    </div>
                                    <span class="text-xs text-muted-foreground">{{ detail.children.length }} lines</span>
                                </div>
                                <div class="mt-3 max-h-[20rem] space-y-1 overflow-y-auto">
                                    <p v-if="!detail.children.length" class="py-4 text-center text-sm text-muted-foreground">Nothing under this group yet.</p>
                                    <button
                                        v-for="c in detail.children"
                                        :key="c.id"
                                        type="button"
                                        class="flex w-full items-center gap-2 rounded-lg px-2 py-1.5 text-left transition-colors hover:bg-muted/60"
                                        @click="openShow(c)"
                                    >
                                        <code class="rounded bg-muted px-1.5 py-0.5 text-xs">{{ c.code }}</code>
                                        <span class="min-w-0 flex-1 truncate text-sm" :class="c.is_header ? 'font-semibold' : ''">{{ c.name }}</span>
                                        <ChevronRight class="size-4 shrink-0 text-muted-foreground" />
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Balance + properties -->
                        <div class="space-y-5">
                            <div class="card p-5">
                                <h3 class="text-sm font-semibold uppercase tracking-wide text-muted-foreground">Balance</h3>
                                <p class="mt-3 text-3xl font-bold tabular-nums" :class="detail.balance < 0 ? 'text-destructive' : 'text-foreground'">
                                    {{ format(detail.balance) }}
                                </p>
                                <p class="mt-1 text-sm text-muted-foreground">Current balance in {{ detail.branch?.name || 'the active branch' }}</p>
                            </div>

                            <div class="card p-5">
                                <h3 class="text-sm font-semibold uppercase tracking-wide text-muted-foreground">Properties</h3>
                                <dl class="mt-4 space-y-3 text-sm">
                                    <div class="flex items-center justify-between gap-2">
                                        <dt class="text-muted-foreground">Header account</dt>
                                        <dd><span class="badge" :class="detail.is_header ? 'badge-success' : 'badge-outline'">{{ detail.is_header ? 'Yes' : 'No' }}</span></dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-2">
                                        <dt class="text-muted-foreground">Cash account</dt>
                                        <dd><span class="badge" :class="detail.is_cash ? 'badge-success' : 'badge-outline'">{{ detail.is_cash ? 'Yes' : 'No' }}</span></dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-2">
                                        <dt class="text-muted-foreground">Bank account</dt>
                                        <dd><span class="badge" :class="detail.is_bank_account ? 'badge-success' : 'badge-outline'">{{ detail.is_bank_account ? 'Yes' : 'No' }}</span></dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-2">
                                        <dt class="text-muted-foreground">System account</dt>
                                        <dd><span class="badge" :class="detail.is_system ? 'badge-success' : 'badge-outline'">{{ detail.is_system ? 'Yes' : 'No' }}</span></dd>
                                    </div>
                                </dl>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
