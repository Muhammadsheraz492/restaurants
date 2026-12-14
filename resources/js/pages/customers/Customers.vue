<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '@/stores/auth';
import { toast } from 'vue-sonner';
import { CustomersApi } from '@/lib/customers';
import RowActions from '@/components/RowActions.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import FilterBar from '@/components/FilterBar.vue';
import DataTable from '@/components/DataTable.vue';
import { useServerList } from '@/composables/useServerList';
import MoneyDisplay from '@/components/MoneyDisplay.vue';
import CustomerForm from '@/pages/customers/CustomerForm.vue';
import { Pencil, Trash2, Plus, Users, Wallet, CreditCard, PiggyBank, Eye, Building2 } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * The customer book.
 *
 * Two audiences read this page. The till wants a phone number; the office wants
 * to know who owes what. The KPI row answers the second question about the WHOLE
 * book while the table below it is filtered, so narrowing to "over limit" never
 * makes the receivable figure shrink with it.
 */

const router = useRouter();
const auth = useAuthStore();
const currentBranchId = computed(() => auth.currentBranch?.id ?? null);

const kpis = ref(null);
const groups = ref([]);
// The whole book is paged on the server; the KPI row still covers all of it.
const list = useServerList((params) => CustomersApi.listWithMeta({ ...filters.value, ...params }));
const loading = computed(() => list.loading);
const error = autoHideRef('');
// Failures inside a dialog are shown in that dialog, not on the page behind it.
const dialogError = autoHideRef('');

const filters = ref({ q: '', status: 'active', balance: '', customer_group: '' });

const fields = computed(() => [
    { key: 'q', type: 'search', label: 'Search', placeholder: 'Name, phone, code or email…' },
    {
        key: 'status',
        type: 'select',
        label: 'Status',
        any: 'All',
        options: [
            { value: 'active', label: 'Active' },
            { value: 'inactive', label: 'Closed' },
        ],
    },
    {
        key: 'balance',
        type: 'select',
        label: 'Balance',
        any: 'Any balance',
        options: [
            { value: 'owing', label: 'Owing us' },
            { value: 'settled', label: 'Settled' },
            { value: 'credit', label: 'In credit' },
            { value: 'over_limit', label: 'Over their limit' },
        ],
    },
    {
        key: 'customer_group',
        type: 'select',
        label: 'Group',
        any: 'All groups',
        options: groups.value.map((g) => ({ value: g, label: g })),
    },
]);

onMounted(async () => {
    // The group list is fixed for the session — the filter is not worth a
    // round trip on every search.
    try {
        groups.value = (await CustomersApi.filters()).groups || [];
    } catch {
        groups.value = [];
    }
    await load();
});

async function load() {
    error.value = '';
    try {
        const res = await list.reload();
        kpis.value = res?.meta?.kpis ?? null;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load customers.';
    }
}

/* ---- Create / edit ------------------------------------------------------ */

const form = ref({ open: false, customer: null });

function openCreate() {
    if (currentBranchId.value === null) {
        toast.error('Select a specific branch before creating a customer.');
        return;
    }

    form.value = { open: true, customer: null };
}

function openEdit(c) {
    if (currentBranchId.value === null) {
        toast.error('Select a specific branch before editing a customer.');
        return;
    }

    form.value = { open: true, customer: c };
}

async function saved() {
    form.value.open = false;
    await load();
}

/* ---- Delete ------------------------------------------------------------- */

const confirming = ref(null);
const removing = ref(false);

async function remove(c) {
    removing.value = true;
    try {
        await CustomersApi.remove(c.id);
        confirming.value = null;
        await load();
    } catch (e) {
        dialogError.value = e.response?.data?.message || 'Could not remove that customer.';
    } finally {
        removing.value = false;
    }
}

// Receivable and payable are the two directions of one running balance:
// positive is a tab they owe the restaurant, negative is their own money sitting
// with it. Splitting them into two columns keeps the sides of a statement apart
// on the page, the way the supplier book does.
const columns = [
    { key: 'name', label: 'Customer', sortKey: 'name' },
    { key: 'contact', label: 'Contact', value: (c) => c.phone || '' },
    { key: 'branch', label: 'Branches', value: (c) => displayedBranches(c).map((branch) => branch.name).join(', ') },
    { key: 'receivable', label: 'Receivable', align: 'right', numeric: true, value: (c) => (c.current_balance > 0 ? c.current_balance : 0), sortKey: 'receivable' },
    { key: 'payable', label: 'Payable', align: 'right', numeric: true, value: (c) => (c.current_balance < 0 ? -c.current_balance : 0), sortKey: 'payable' },
    { key: 'is_active', label: 'Status' },
];

function displayedBranches(customer) {
    const assigned = customer.branches?.length
        ? customer.branches
        : (customer.branch ? [customer.branch] : []);

    if (currentBranchId.value === null) return assigned;

    return assigned.filter((branch) => String(branch.id) === String(currentBranchId.value));
}
</script>

<template>
    <div class="space-y-6">
        <div class=" flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="mt-1 text-2xl font-bold tracking-tight sm:text-3xl">Customers</h1>
                <p class="text-sm text-muted-foreground">
                    Phone is the key at the till; back here the same record is an account with a limit and a statement
                </p>
            </div>
            <button class="btn-primary" @click="openCreate">
                <Plus class="size-4" /> New customer
            </button>
        </div>

        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">
            {{ error }}
        </p>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard
                label="Customers on file"
                :value="kpis.customers"
                tone="primary"
                :icon="Users"
                :sub="`${kpis.active} active`"
            />
            <KpiCard
                label="On credit"
                :value="kpis.on_credit"
                tone="info"
                :icon="CreditCard"
                :sub="kpis.over_limit ? `${kpis.over_limit} over their limit` : 'none over limit'"
            />
            <KpiCard
                label="Total receivable"
                :value="kpis.receivable"
                money
                emphasise
                :tone="kpis.receivable > 0 ? 'danger' : 'muted'"
                :icon="Wallet"
                sub="owed to the restaurant"
            />
            <KpiCard
                label="Deposits held"
                :value="kpis.deposits"
                money
                emphasise
                :tone="kpis.deposits > 0 ? 'success' : 'muted'"
                :icon="PiggyBank"
                sub="paid ahead, owed back in meals"
            />
        </KpiGrid>
        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <DataTable
            :columns="columns"
            :rows="list.rows"
            :loading="loading"
            :server="list.state"
            @change="list.change"
            actions
            item-label="customers"
            empty="No customers match. Clear the filters, or add the first one."
            :on-row-click="(c) => router.push({ name: 'customers.show', params: { id: c.id } })"
        >
            <template #cell-name="{ row: c }">
                <div class="font-medium text-foreground">{{ c.name || 'Walk-in' }}</div>
                <div class="text-xs text-muted-foreground">{{ c.code || '—' }}</div>
            </template>

            <template #cell-contact="{ row: c }">
                <div class="text-foreground">{{ c.phone || '—' }}</div>
                <div class="text-xs text-muted-foreground">{{ c.email || '' }}</div>
            </template>

            <template #cell-branch="{ row: c }">
                <span v-if="displayedBranches(c).length" class="flex flex-wrap gap-1">
                    <span v-for="branch in displayedBranches(c)" :key="branch.id" class="badge-outline">
                        <Building2 class="mr-1 inline size-3" />{{ branch.name }}
                    </span>
                </span>
                <span v-else class="text-muted-foreground">-</span>
            </template>

            <template #cell-receivable="{ row: c }">
                <span
                    v-if="c.current_balance > 0"
                    class="font-medium tabular-nums"
                    :class="c.over_limit ? 'text-destructive' : 'text-foreground'"
                >
                    <MoneyDisplay :amount="c.current_balance" />
                </span>
                <span v-else class="text-muted-foreground">—</span>
                <div v-if="c.over_limit" class="text-xs text-destructive">over limit</div>
            </template>

            <template #cell-payable="{ row: c }">
                <span v-if="c.current_balance < 0" class="font-medium tabular-nums text-emerald-600">
                    <MoneyDisplay :amount="-c.current_balance" />
                </span>
                <span v-else class="text-muted-foreground">—</span>
            </template>

            <template #cell-is_active="{ row: c }">
                <span class="badge" :class="c.is_active ? 'badge-success' : 'badge-outline'">
                    {{ c.is_active ? 'Active' : 'Closed' }}
                </span>
            </template>

            <template #actions="{ row: c }">
                <RowActions>
                    <template #default="{ close }">
                        <router-link class="menu-item" :to="{ name: 'customers.show', params: { id: c.id } }" @click="close()">
                            <Eye class="size-4" /> Open
                        </router-link>
                        <button class="menu-item" @click="close(); openEdit(c)"><Pencil class="size-4" /> Edit</button>
                        <button class="menu-item text-destructive" @click="close(); dialogError = ''; confirming = c">
                            <Trash2 class="size-4" /> Delete
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>

        <CustomerForm
            v-if="form.open"
            :customer="form.customer"
            :groups="groups"
            @saved="saved"
            @close="form.open = false"
        />

        <!-- Delete ------------------------------------------------------------>
        <teleport to="body">
            <div v-if="confirming" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="confirming = null"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">
                        Delete {{ confirming.name || confirming.phone }}?
                    </h2>
                    <p class="mt-2 text-sm text-muted-foreground">
                        A customer with orders, receipts or a balance cannot be deleted — the statement behind them
                        has to stay. They will be closed instead, which keeps the history and stops the till charging
                        anything new to the account.
                    </p>
                    <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="confirming = null">Cancel</button>
                        <button class="btn-destructive" :disabled="removing" @click="remove(confirming)">
                            {{ removing ? 'Working…' : 'Delete' }}
                        </button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
