<script setup>
import { localToday } from '@/lib/dates';
import { ref, computed, onMounted } from 'vue';
import { PurchasingApi, PAYMENT_METHODS } from '@/lib/purchasing';
import { useMoney } from '@/composables/useMoney';
import KpiCard from '@/components/KpiCard.vue';
import NumberInput from '@/components/NumberInput.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import FilterBar from '@/components/FilterBar.vue';
import DataTable from '@/components/DataTable.vue';
import MoneyDisplay from '@/components/MoneyDisplay.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import RowActions from '@/components/RowActions.vue';
import { Banknote, Wallet, Landmark, Plus, Undo2 } from 'lucide-vue-next';
import DatePicker from '@/components/DatePicker.vue';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Paying suppliers.
 *
 * Buying is always on credit, so a payment goes against the supplier's running
 * balance rather than a named invoice — pick who is being paid, type what is
 * going out. Anything paid past what is owed is held as an advance and consumed
 * by their next delivery.
 */

const rows = ref([]);
const kpis = ref(null);
const suppliers = ref([]);
const loading = ref(true);
const error = autoHideRef('');
const { toPaisa } = useMoney();

const filters = ref({ q: '', supplier_id: '', method: '', from: '', to: '' });

const fields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Payment no., reference or cheque…' },
    {
        key: 'supplier_id',
        type: 'select',
        label: 'Supplier',
        any: 'All suppliers',
        options: suppliers.value.map((s) => ({ value: s.id, label: s.name })),
    },
    {
        key: 'method',
        type: 'select',
        label: 'Method',
        any: 'Any method',
        options: Object.entries(PAYMENT_METHODS).map(([value, label]) => ({ value, label })),
    },
    { key: 'from', type: 'date', label: 'From' },
    { key: 'to', type: 'date', label: 'to' },
]);

const columns = [
    { key: 'number', label: 'Payment', sortable: true },
    { key: 'paid_at', label: 'Date', muted: true, sortable: true },
    { key: 'branch', label: 'Branch' },
    { key: 'supplier', label: 'Supplier', sortable: true },
    { key: 'method', label: 'Method' },
    { key: 'notes', label: 'Notes', muted: true },
    { key: 'amount', label: 'Amount', align: 'right', numeric: true, sortable: true },
];

onMounted(async () => {
    suppliers.value = await PurchasingApi.suppliers({ active_only: 1 });
    await load();
});

async function load() {
    loading.value = true;
    try {
        const res = await PurchasingApi.supplierPayments(filters.value);
        rows.value = res.data;
        kpis.value = res.meta?.kpis ?? null;
    } finally {
        loading.value = false;
    }
}

/* ---- Paying a supplier --------------------------------------------------- */

const form = ref({ open: false, busy: false, error: '', data: null });

/** What each supplier is owed right now, so the picker can show it. */
const supplierOptions = computed(() => suppliers.value.map((s) => ({
    value: s.id,
    label: s.name,
    hint: s.current_balance > 0
        ? `Rs ${(s.current_balance / 100).toLocaleString('en-PK')} owed`
        : (s.current_balance < 0 ? 'paid ahead' : 'settled'),
})));

const chosen = computed(() => suppliers.value.find((s) => String(s.id) === String(form.value.data?.supplier_id)));

const advanceWarning = computed(() => {
    const amount = toPaisa(form.value.data?.amount || 0);
    const owed = Math.max(0, chosen.value?.current_balance ?? 0);

    return chosen.value && amount > owed ? amount - owed : 0;
});

const needsChequeFields = computed(() => ['bank', 'cheque'].includes(form.value.data?.method));

function openForm() {
    form.value = {
        open: true,
        busy: false,
        error: '',
        data: {
            supplier_id: '',
            amount: '',
            paid_at: localToday(),
            method: 'cash',
            reference: '',
            bank_name: '',
            cheque_number: '',
            cheque_date: '',
            notes: '',
        },
    };
}

/** Fill the box with exactly what is owed — the usual thing to pay. */
function payInFull() {
    if (chosen.value?.current_balance > 0) {
        form.value.data.amount = chosen.value.current_balance / 100;
    }
}

async function save() {
    form.value.busy = true;
    form.value.error = '';
    try {
        await PurchasingApi.createSupplierPayment({
            supplier_id: form.value.data.supplier_id,
            amount: toPaisa(form.value.data.amount),
            paid_at: form.value.data.paid_at,
            method: form.value.data.method,
            reference: form.value.data.reference || null,
            bank_name: form.value.data.bank_name || null,
            cheque_number: form.value.data.cheque_number || null,
            cheque_date: form.value.data.cheque_date || null,
            notes: form.value.data.notes || null,
        });
        form.value.open = false;
        suppliers.value = await PurchasingApi.suppliers({ active_only: 1 });
        await load();
    } catch (e) {
        form.value.error =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not record that payment.';
    } finally {
        form.value.busy = false;
    }
}

async function reverse(payment) {
    error.value = '';
    try {
        await PurchasingApi.reverseSupplierPayment(payment.id, {});
        suppliers.value = await PurchasingApi.suppliers({ active_only: 1 });
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not reverse that payment.';
    }
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Supplier payments</h1>
                <p class="text-sm text-muted-foreground">
                    Money out, against a supplier's running balance — anything paid past what is owed
                    is held as an advance against their next delivery
                </p>
            </div>
            <button class="btn-primary" @click="openForm"><Plus class="size-4" /> Pay a supplier</button>
        </div>

        <p v-if="error" class="mb-4 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">
            {{ error }}
        </p>

        <KpiGrid v-if="kpis" :cols="3">
            <KpiCard label="Paid out" :value="kpis.total" money :icon="Banknote" :sub="`${kpis.count} payment${kpis.count === 1 ? '' : 's'}`" />
            <KpiCard label="By cash" :value="kpis.cash" money :icon="Wallet" tone="warning" />
            <KpiCard label="By bank or cheque" :value="kpis.bank" money :icon="Landmark" tone="info" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="payments"
            empty="No payments match these filters."
        >
            <template #cell-number="{ row: p }">
                <span class="font-medium text-foreground">{{ p.number }}</span>
                <span v-if="p.reversed_at" class="ml-2 badge-danger">Reversed</span>
            </template>
            <template #cell-supplier="{ row: p }">
                <router-link
                    :to="{ name: 'purchasing.suppliers.show', params: { id: p.supplier_id } }"
                    class="text-foreground hover:text-primary hover:underline"
                >
                    {{ p.supplier }}
                </router-link>
            </template>
            <template #cell-branch="{ row: p }">
                <span class="text-muted-foreground">{{ p.branch || '—' }}</span>
            </template>
            <template #cell-method="{ row: p }">
                <span class="badge-outline">{{ PAYMENT_METHODS[p.method] || p.method }}</span>
                <div v-if="p.reference || p.cheque_number" class="mt-0.5 text-xs text-muted-foreground">
                    {{ p.cheque_number ? `Cheque ${p.cheque_number}` : p.reference }}
                </div>
            </template>
            <template #cell-amount="{ row: p }"><MoneyDisplay :amount="p.amount" /></template>
            <template #actions="{ row: p }">
                <RowActions v-if="!p.reversed_at">
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); reverse(p)">
                            <Undo2 class="size-4" /> Reverse payment
                        </button>
                    </template>
                </RowActions>
                <span v-else class="text-xs text-muted-foreground">Reversed</span>
            </template>
        </DataTable>

        <teleport to="body">
            <div v-if="form.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="form.open = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-lg sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Pay a supplier</h2>

                    <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <label class="label">Supplier</label>
                            <SearchableSelect
                                v-model="form.data.supplier_id"
                                :options="supplierOptions"
                                :clearable="false"
                                placeholder="Who is being paid…"
                            />
                            <p v-if="chosen" class="mt-1 text-xs text-muted-foreground">
                                <template v-if="chosen.current_balance > 0">
                                    Owed <MoneyDisplay :amount="chosen.current_balance" /> —
                                    <button class="text-primary hover:underline" @click="payInFull">pay in full</button>
                                </template>
                                <template v-else-if="chosen.current_balance < 0">
                                    Already paid ahead by <MoneyDisplay :amount="-chosen.current_balance" />
                                </template>
                                <template v-else>Nothing outstanding.</template>
                            </p>
                        </div>
                        <div>
                            <label class="label">Amount (Rs)</label>
                            <NumberInput v-model="form.data.amount" step="0.01" min="0" />
                        </div>
                        <div>
                            <label class="label">Paid on</label>
                            <DatePicker v-model="form.data.paid_at" />
                        </div>
                        <div>
                            <label class="label">Method</label>
                            <SearchableSelect
                                v-model="form.data.method"
                                :options="Object.entries(PAYMENT_METHODS).map(([value, label]) => ({ value, label }))"
                                :clearable="false"
                            />
                        </div>
                        <div>
                            <label class="label">Reference</label>
                            <input v-model="form.data.reference" class="input" placeholder="Transaction ID" />
                        </div>

                        <template v-if="needsChequeFields">
                            <div>
                                <label class="label">Bank</label>
                                <input v-model="form.data.bank_name" class="input" />
                            </div>
                            <div>
                                <label class="label">Cheque number</label>
                                <input v-model="form.data.cheque_number" class="input" />
                            </div>
                        </template>

                        <div class="sm:col-span-2">
                            <label class="label">Notes</label>
                            <input v-model="form.data.notes" class="input" />
                        </div>
                    </div>

                    <p v-if="advanceWarning" class="mt-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                        That is <MoneyDisplay :amount="advanceWarning" /> more than is owed. The extra will
                        be held as an advance and applied to their next delivery.
                    </p>
                    <p v-if="form.error" class="mt-3 text-sm text-destructive">{{ form.error }}</p>

                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="form.open = false">Cancel</button>
                        <button
                            class="btn-primary"
                            :disabled="form.busy || !form.data.supplier_id || !form.data.amount"
                            @click="save"
                        >
                            {{ form.busy ? 'Saving…' : 'Record payment' }}
                        </button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
