<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { PurchasingApi } from '@/lib/purchasing';
import RowActions from '@/components/RowActions.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import FilterBar from '@/components/FilterBar.vue';
import DataTable from '@/components/DataTable.vue';
import MoneyDisplay from '@/components/MoneyDisplay.vue';
import SupplierForm from '@/pages/purchasing/SupplierForm.vue';
import {
    Pencil, Trash2, Plus, Truck, Wallet, Banknote, Building2, Eye,
} from 'lucide-vue-next';

/**
 * Who we buy from, and what we owe each of them.
 *
 * `current_balance` is the live payable — raised when goods are RECEIVED, not
 * when the invoice turns up — so this list answers "who is waiting for money"
 * without anyone having to open the bills page and add it up. A negative
 * balance is money WE hold (paid ahead), shown as receivable.
 */

const router = useRouter();

const rows = ref([]);
const kpis = ref(null);
const cities = ref([]);
const loading = ref(true);

const filters = ref({ q: '', status: 'active', balance: '', city: '', sort: 'name' });

const columns = [
    { key: 'name', label: 'Supplier', sortable: true },
    { key: 'contact_name', label: 'Contact' },
    { key: 'city', label: 'City', muted: true, sortable: true },
    { key: 'payable', label: 'Payable', align: 'right', numeric: true, value: (s) => (s.current_balance > 0 ? s.current_balance : 0) },
    { key: 'receivable', label: 'Receivable', align: 'right', numeric: true, value: (s) => (s.current_balance < 0 ? -s.current_balance : 0) },
    { key: 'is_active', label: 'Status' },
];

const fields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Name, code, phone, NTN…' },
    {
        key: 'status',
        type: 'select',
        label: 'Status',
        any: 'Active & inactive',
        options: [
            { value: 'active', label: 'Active' },
            { value: 'inactive', label: 'Inactive' },
        ],
    },
    {
        key: 'balance',
        type: 'select',
        label: 'Balance',
        any: 'Any balance',
        options: [
            { value: 'owing', label: 'We owe them' },
            { value: 'settled', label: 'Settled' },
            { value: 'credit', label: 'In credit' },
        ],
    },
    {
        key: 'city',
        type: 'select',
        label: 'City',
        any: 'All cities',
        options: cities.value.map((c) => ({ value: c, label: c })),
    },
    {
        key: 'sort',
        type: 'select',
        label: 'Sort',
        any: 'By name',
        options: [
            { value: 'balance', label: 'Highest balance' },
            { value: 'recent', label: 'Recently added' },
            { value: 'code', label: 'By code' },
        ],
    },
]);

onMounted(async () => {
    // The city list is fixed for the session — fetch it once alongside the
    // first page load rather than on every filter change.
    cities.value = (await PurchasingApi.supplierFilters()).cities || [];
    await load();
});

async function load() {
    loading.value = true;
    try {
        const res = await PurchasingApi.suppliersWithMeta(filters.value);
        rows.value = res.data;
        kpis.value = res.meta?.kpis ?? null;
    } finally {
        loading.value = false;
    }
}

/* ---- Create / edit ------------------------------------------------------ */

const form = ref({ open: false, supplier: null });

function openCreate() {
    form.value = { open: true, supplier: null };
}

function openEdit(s) {
    form.value = { open: true, supplier: s };
}

async function saved() {
    form.value.open = false;
    await load();
}

const confirming = ref(null);

async function remove(s) {
    // Suppliers with purchasing history are deactivated server-side instead.
    await PurchasingApi.deleteSupplier(s.id);
    confirming.value = null;
    await load();
}

</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Suppliers</h1>
                <p class="text-sm text-muted-foreground">
                    What we owe — raised when goods are received, brought down by a payment or a return
                </p>
            </div>
            <button class="btn-primary" @click="openCreate"><Plus class="size-4" /> New supplier</button>
        </div>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard
                label="Suppliers on file"
                :value="kpis.total"
                tone="primary"
                :icon="Building2"
                :sub="`${kpis.total} suppliers`"
            />
            <KpiCard
                label="Active"
                :value="kpis.active"
                tone="success"
                :icon="Truck"
                :sub="`${Math.max(0, kpis.total - kpis.active)} inactive`"
            />
            <KpiCard
                label="Total payable"
                :value="kpis.payable"
                money
                emphasise
                tone="danger"
                :icon="Wallet"
                sub="what we owe suppliers"
            />
            <KpiCard
                label="Total receivable"
                :value="kpis.receivable"
                money
                emphasise
                tone="success"
                :icon="Banknote"
                sub="advances we hold"
            />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="suppliers"
            empty="No suppliers match these filters."
            :on-row-click="(s) => router.push({ name: 'purchasing.suppliers.show', params: { id: s.id } })"
        >
            <template #cell-name="{ row: s }">
                <div class="font-medium text-foreground">{{ s.name }}</div>
                <div class="text-xs text-muted-foreground">{{ s.code || '—' }}</div>
            </template>

            <template #cell-contact_name="{ row: s }">
                <div class="text-muted-foreground">{{ s.contact_name || '—' }}</div>
                <div class="text-xs text-muted-foreground">{{ s.phone || s.mobile || '' }}</div>
            </template>

            <template #cell-payable="{ row: s }">
                <span v-if="s.current_balance > 0" class="font-medium tabular-nums text-destructive">
                    <MoneyDisplay :amount="s.current_balance" />
                </span>
                <span v-else class="text-muted-foreground">—</span>
            </template>

            <template #cell-receivable="{ row: s }">
                <span v-if="s.current_balance < 0" class="font-medium tabular-nums text-emerald-600">
                    <MoneyDisplay :amount="-s.current_balance" />
                </span>
                <span v-else class="text-muted-foreground">—</span>
            </template>

            <template #cell-is_active="{ row: s }">
                <span class="badge" :class="s.is_active ? 'badge-success' : 'badge-outline'">
                    {{ s.is_active ? 'Active' : 'Inactive' }}
                </span>
            </template>

            <template #actions="{ row: s }">
                <RowActions>
                    <template #default="{ close }">
                        <router-link
                            class="menu-item"
                            :to="{ name: 'purchasing.suppliers.show', params: { id: s.id } }"
                            @click="close()"
                        >
                            <Eye class="size-4" /> Open
                        </router-link>
                        <button class="menu-item" @click="close(); openEdit(s)">
                            <Pencil class="size-4" /> Edit
                        </button>
                        <button class="menu-item" @click="close(); confirming = s">
                            <Trash2 class="size-4" /> Delete
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>

        <SupplierForm
            v-if="form.open"
            :supplier="form.supplier"
            @saved="saved"
            @close="form.open = false"
        />

        <!-- Deleting a supplier with history silently deactivates them, so say
             so before the click rather than after. -->
        <teleport to="body">
            <div v-if="confirming" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="confirming = null"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Delete {{ confirming.name }}?</h2>
                    <p class="mt-2 text-sm text-muted-foreground">
                        A supplier with orders, deliveries or bills against them cannot be removed —
                        they will be marked inactive instead, so the history stays intact.
                    </p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="confirming = null">Cancel</button>
                        <button class="btn-destructive" @click="remove(confirming)">Delete</button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
