<script setup>
import { localToday } from '@/lib/dates';
import { setPageTitle } from '@/lib/pageMeta';
import { ref, computed, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '@/stores/auth';
import { toast } from 'vue-sonner';
import {
    CustomersApi,
    DeliveryApi,
    RECEIPT_METHODS,
    CUSTOMER_EVENTS,
    CUSTOMER_EVENT_TONE,
    LOYALTY_TYPES,
} from '@/lib/customers';
import { useMoney } from '@/composables/useMoney';
import MoneyDisplay from '@/components/MoneyDisplay.vue';
import NumberInput from '@/components/NumberInput.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import FilterBar from '@/components/FilterBar.vue';
import DataTable from '@/components/DataTable.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import DatePicker from '@/components/DatePicker.vue';
import RowActions from '@/components/RowActions.vue';
import CustomerForm from '@/pages/customers/CustomerForm.vue';
import {
    ArrowLeft, Pencil, Wallet, CalendarClock, Receipt, Banknote, CreditCard,
    Phone, Mail, MapPin, FileText, Hash, Gift, Plus, Trash2, Undo2, Utensils, Building2,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * One customer: what they owe, why, and the bills behind it.
 *
 * The statement is the centre of the page, and its direction is the
 * accounts-RECEIVABLE convention so it reconciles line-for-line against the
 * Accounts Receivable control account in the journal:
 *
 *   DEBIT  -> the debt goes up   (a meal put on the tab)
 *   CREDIT -> the debt comes down (a receipt, a refund, a write-off)
 *
 * A negative balance is not a negative debt — it is the customer's own money
 * sitting with the restaurant, held as a Customer Advances liability in the
 * books and eaten by their next meal.
 */

const route = useRoute();
const router = useRouter();
const { toPaisa, format } = useMoney();
const auth = useAuthStore();
const currentBranchId = computed(() => auth.currentBranch?.id ?? null);

const id = Number(route.params.id);

const customer = ref(null);
const statement = ref({ rows: [], meta: null });
const documents = ref(null);
const loyalty = ref(null);
const zones = ref([]);
const zoneOptions = computed(() => zones.value.map((z) => ({ value: z.id, label: z.name })));
const loading = ref(true);
const statementLoading = ref(false);
const error = autoHideRef('');

const tab = ref('statement');
const editing = ref(false);

const filters = ref({ from: '', to: '', event: '' });

const fields = computed(() => [
    { key: 'from', type: 'date', label: 'From' },
    { key: 'to', type: 'date', label: 'To' },
    {
        key: 'event',
        type: 'select',
        label: 'Event',
        any: 'All events',
        options: Object.entries(CUSTOMER_EVENTS).map(([value, label]) => ({ value, label })),
    },
]);

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const [detail, docs, points, zoneList] = await Promise.all([
            CustomersApi.show(id),
            CustomersApi.documents(id),
            CustomersApi.loyalty(id).catch(() => null),
            DeliveryApi.zones({ active_only: 1 }).catch(() => []),
        ]);
        customer.value = detail;
        setPageTitle(detail.name || detail.phone || 'Customer');
        documents.value = docs;
        loyalty.value = points;
        zones.value = zoneList;
        await loadStatement();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load this customer.';
    } finally {
        loading.value = false;
    }
}

async function loadStatement() {
    statementLoading.value = true;
    try {
        const res = await CustomersApi.statement(id, filters.value);
        statement.value = { rows: res.data, meta: res.meta };
    } finally {
        statementLoading.value = false;
    }
}

async function afterEdit() {
    editing.value = false;
    await load();
}

function openEdit() {
    if (currentBranchId.value === null) {
        toast.error('Select a specific branch before editing a customer.');
        return;
    }

    editing.value = true;
}

/* ---- Taking money in ---------------------------------------------------- */

const receipt = ref({ open: false, busy: false, error: '', data: null });

function openReceipt() {
    if (currentBranchId.value === null) {
        toast.error('Select a specific branch before recording a receipt.');
        return;
    }

    receipt.value = {
        open: true,
        busy: false,
        error: '',
        data: {
            // A tab is one running balance, so there is nothing to allocate
            // against — the number wanted is almost always "settle it".
            amount: Math.max(0, customer.value?.current_balance ?? 0) / 100 || '',
            received_at: localToday(),
            method: 'cash',
            reference: '',
            bank_name: '',
            cheque_number: '',
            cheque_date: '',
            notes: '',
        },
    };
}

async function saveReceipt() {
    receipt.value.busy = true;
    receipt.value.error = '';
    try {
        await CustomersApi.createReceipt({
            customer_id: id,
            amount: toPaisa(receipt.value.data.amount),
            received_at: receipt.value.data.received_at,
            method: receipt.value.data.method,
            reference: receipt.value.data.reference || null,
            bank_name: receipt.value.data.bank_name || null,
            cheque_number: receipt.value.data.cheque_number || null,
            cheque_date: receipt.value.data.cheque_date || null,
            notes: receipt.value.data.notes || null,
        });
        receipt.value.open = false;
        await load();
    } catch (e) {
        receipt.value.error =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not record that receipt.';
    } finally {
        receipt.value.busy = false;
    }
}

const needsChequeFields = computed(() => ['bank', 'cheque'].includes(receipt.value.data?.method));

/** Taking more than is owed is allowed, but it should never be a surprise. */
const depositWarning = computed(() => {
    const amount = toPaisa(receipt.value.data?.amount || 0);
    const owed = Math.max(0, customer.value?.current_balance ?? 0);

    return amount > owed ? amount - owed : 0;
});

/* ---- Undoing one -------------------------------------------------------- */

const reversing = ref({ open: false, busy: false, error: '', payment: null, reason: '' });

function openReverse(p) {
    reversing.value = { open: true, busy: false, error: '', payment: p, reason: '' };
}

async function saveReverse() {
    reversing.value.busy = true;
    reversing.value.error = '';
    try {
        await CustomersApi.reverseReceipt(reversing.value.payment.id, { reason: reversing.value.reason });
        reversing.value.open = false;
        await load();
    } catch (e) {
        reversing.value.error =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not reverse that receipt.';
    } finally {
        reversing.value.busy = false;
    }
}

const methodOptions = Object.entries(RECEIPT_METHODS).map(([value, label]) => ({ value, label }));

/* ---- Addresses ---------------------------------------------------------- */

const addressForm = ref({ open: false, busy: false, error: '', id: null, data: {} });

function openAddress(address = null) {
    addressForm.value = {
        open: true,
        busy: false,
        error: '',
        id: address?.id ?? null,
        data: address
            ? { ...address }
            : { label: 'Home', line1: '', line2: '', area: '', city: '', directions: '', delivery_zone_id: '', is_default: true },
    };
}

async function saveAddress() {
    addressForm.value.busy = true;
    addressForm.value.error = '';
    const d = addressForm.value.data;
    try {
        const payload = {
            label: d.label || null,
            line1: d.line1,
            line2: d.line2 || null,
            area: d.area || null,
            city: d.city || null,
            directions: d.directions || null,
            delivery_zone_id: d.delivery_zone_id || null,
            is_default: !!d.is_default,
        };
        if (addressForm.value.id) await CustomersApi.updateAddress(id, addressForm.value.id, payload);
        else await CustomersApi.addAddress(id, payload);

        addressForm.value.open = false;
        await load();
    } catch (e) {
        addressForm.value.error =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not save the address.';
    } finally {
        addressForm.value.busy = false;
    }
}

async function removeAddress(address) {
    await CustomersApi.deleteAddress(id, address.id);
    await load();
}

/* ---- Points ------------------------------------------------------------- */

const pointsForm = ref({ open: false, busy: false, error: '', points: 0, note: '' });

async function adjustPoints() {
    pointsForm.value.busy = true;
    pointsForm.value.error = '';
    try {
        await CustomersApi.adjustPoints(id, {
            points: Number(pointsForm.value.points),
            note: pointsForm.value.note,
        });
        pointsForm.value.open = false;
        await load();
    } catch (e) {
        pointsForm.value.error = e.response?.data?.message || 'Could not adjust points.';
    } finally {
        pointsForm.value.busy = false;
    }
}

/* ---- Tabs and table schemas --------------------------------------------- */

const TABS = computed(() => [
    { key: 'details', label: 'Details', count: null },
    { key: 'orders', label: 'Orders', count: documents.value?.orders?.length || 0 },
    { key: 'addresses', label: 'Addresses', count: customer.value?.addresses?.length || 0 },
    { key: 'points', label: 'Points', count: null },
    { key: 'receipts', label: 'Payments', count: documents.value?.payments?.length || 0 },
    { key: 'statement', label: 'Transactions', count: statement.value.rows.length },
]);

const statementColumns = [
    { key: 'date', label: 'Date', muted: true, sortable: true },
    { key: 'branch', label: 'Branch' },
    { key: 'event_label', label: 'Event' },
    { key: 'reference', label: 'Reference' },
    { key: 'debit', label: 'Debit', align: 'right', numeric: true },
    { key: 'credit', label: 'Credit', align: 'right', numeric: true },
    { key: 'running_balance', label: 'Balance', align: 'right', numeric: true },
];

const orderColumns = [
    { key: 'order_number', label: 'Bill', sortable: true },
    { key: 'created_at', label: 'Placed', muted: true, sortable: true },
    { key: 'order_type', label: 'Type' },
    { key: 'status', label: 'Status' },
    { key: 'total', label: 'Total', align: 'right', numeric: true, sortable: true },
];

const receiptColumns = [
    { key: 'number', label: 'Receipt', sortable: true },
    { key: 'received_at', label: 'Received', muted: true, sortable: true },
    { key: 'branch', label: 'Branch' },
    { key: 'method', label: 'Method' },
    { key: 'notes', label: 'Notes', muted: true },
    { key: 'amount', label: 'Amount', align: 'right', numeric: true, sortable: true },
];

const AGEING = [
    ['current', 'Not yet due'],
    ['d1_30', '1–30 days'],
    ['d31_60', '31–60 days'],
    ['d61_90', '61–90 days'],
    ['d90_plus', '90+ days'],
];

const ORDER_TYPES = {
    dine_in: 'Dine-in',
    takeaway: 'Takeaway',
    delivery: 'Delivery',
    self_order: 'Self-order',
    aggregator: 'Aggregator',
};

const ORDER_STATUS_TONE = {
    open: 'badge-warning',
    completed: 'badge-success',
    voided: 'badge-danger',
};

/** What is left on the tab before checkout starts refusing bills. */
const headroom = computed(() => {
    const c = customer.value;
    if (!c) return null;
    if (c.credit_limit === null) return { unlimited: true };
    if (!c.credit_limit) return { cashOnly: true };

    return { amount: Math.max(0, c.available_credit ?? 0), limit: c.credit_limit };
});
// Loyalty points activity (shared DataTable).
const loyaltyColumns = [
    { key: 'created_at', label: 'When' },
    { key: 'type', label: 'Type' },
    { key: 'points', label: 'Points', numeric: true },
    { key: 'balance_after', label: 'Balance', numeric: true },
    { key: 'note', label: 'Note' },
];

</script>

<template>
    <div class="w-full">
        <p v-if="error" class="mb-4 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">
            {{ error }}
        </p>
        <p v-if="loading" class="text-muted-foreground">Loading…</p>

        <template v-else-if="customer">
            <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
                <div class="flex min-w-0 items-center gap-3">
                    <button
                        class="btn-outline !w-9 shrink-0 !px-0 text-muted-foreground"
                        @click="router.push({ name: 'customers.index' })"
                    >
                        <ArrowLeft class="size-4" />
                    </button>

                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h1 class="text-2xl font-semibold tracking-tight">{{ customer.name || 'Walk-in' }}</h1>
                            <span class="badge" :class="customer.is_active ? 'badge-success' : 'badge-outline'">
                                {{ customer.is_active ? 'Active' : 'Closed' }}
                            </span>
                            <span v-if="customer.over_limit" class="badge-danger">Over limit</span>
                            <span v-else-if="customer.current_balance < 0" class="badge-success">In credit</span>
                            <span v-if="customer.is_repeat" class="badge-outline">Repeat</span>
                        </div>
                        <p class="mt-1 text-sm text-muted-foreground">
                            {{ customer.code || '—' }}
                            <template v-if="customer.phone"> · {{ customer.phone }}</template>
                            <template v-if="customer.customer_group"> · {{ customer.customer_group }}</template>
                            <template v-if="customer.tax_number"> · NTN {{ customer.tax_number }}</template>
                        </p>
                        <div v-if="customer.branches?.length" class="mt-2 flex flex-wrap gap-1">
                            <span v-for="branch in customer.branches" :key="branch.id" class="badge-outline">
                                <Building2 class="mr-1 inline size-3" />{{ branch.name }}
                            </span>
                        </div>
                    </div>
                </div>

                <div class="flex shrink-0 gap-2">
                    <button class="btn-outline" @click="openEdit">
                        <Pencil class="size-4" /> Edit
                    </button>
                    <button class="btn-primary" @click="openReceipt()">
                        <Banknote class="size-4" /> Record receipt
                    </button>
                </div>
            </div>

            <!-- Headline figures --------------------------------------------->
            <KpiGrid :cols="4">
                <KpiCard
                    :label="customer.kpis.balance < 0 ? 'Deposit held' : 'Balance owed'"
                    :value="Math.abs(customer.kpis.balance)"
                    money
                    emphasise
                    :tone="customer.kpis.balance > 0 ? 'danger' : 'success'"
                    :icon="Wallet"
                    :sub="customer.due_date
                        ? `Due ${customer.due_date}`
                        : customer.kpis.balance > 0
                          ? 'Outstanding, no due date set'
                          : customer.kpis.balance < 0
                            ? 'Held on their account'
                            : 'Nothing outstanding'"
                />
                <KpiCard
                    label="Credit headroom"
                    :value="headroom.unlimited ? '∞' : (headroom.cashOnly ? '—' : headroom.amount)"
                    :money="!headroom.unlimited && !headroom.cashOnly"
                    :tone="headroom.cashOnly ? 'muted' : (headroom.unlimited ? 'info' : (headroom.amount ? 'info' : 'warning'))"
                    :icon="CreditCard"
                    :sub="headroom.unlimited ? 'no ceiling set' : (headroom.cashOnly ? 'cash only — no tab' : `of ${format(headroom.limit)} limit`)"
                />
                <KpiCard
                    label="Total spend"
                    :value="customer.kpis.spend"
                    money
                    tone="primary"
                    :icon="Utensils"
                    :sub="`${customer.kpis.orders} order${customer.kpis.orders === 1 ? '' : 's'}`"
                />
                <KpiCard
                    label="Received"
                    :value="customer.kpis.received_total"
                    money
                    tone="success"
                    :icon="Receipt"
                    :sub="customer.kpis.last_receipt_at ? `Last receipt ${customer.kpis.last_receipt_at}` : 'Nothing received yet'"
                />
            </KpiGrid>

            <!-- Tabs ---------------------------------------------------------->
            <div class="mb-4 flex flex-wrap gap-1 border-b pb-2">
                <button
                    v-for="t in TABS"
                    :key="t.key"
                    class="tab"
                    :class="tab === t.key ? 'tab-active' : ''"
                    @click="tab = t.key"
                >
                    {{ t.label }}
                    <span v-if="t.count !== null" class="tab-count">{{ t.count }}</span>
                </button>
            </div>

            <!-- Statement ------------------------------------------------------>
            <div v-show="tab === 'statement'">
                <FilterBar v-model="filters" :fields="fields" @change="loadStatement" />

                <DataTable
                    :columns="statementColumns"
                    :rows="statement.rows"
                    :loading="statementLoading"
                    item-label="entries"
                    :page-size="15"
                    empty="Nothing on this customer's statement yet."
                >
                    <template #cell-branch="{ row }">
                        <span class="text-muted-foreground">{{ row.branch || '—' }}</span>
                    </template>
                    <template #cell-event_label="{ row }">
                        <span class="badge" :class="CUSTOMER_EVENT_TONE[row.event] || ''">{{ row.event_label }}</span>
                    </template>

                    <template #cell-reference="{ row }">
                        <div class="font-medium text-foreground">{{ row.reference || '—' }}</div>
                        <div v-if="row.note" class="text-xs text-muted-foreground">{{ row.note }}</div>
                    </template>

                    <template #cell-debit="{ row }">
                        <MoneyDisplay v-if="row.debit" :amount="row.debit" class="text-amber-600" />
                        <span v-else class="text-muted-foreground">—</span>
                    </template>

                    <template #cell-credit="{ row }">
                        <MoneyDisplay v-if="row.credit" :amount="row.credit" class="text-emerald-600" />
                        <span v-else class="text-muted-foreground">—</span>
                    </template>

                    <template #cell-running_balance="{ row }">
                        <span class="font-medium"><MoneyDisplay :amount="row.running_balance" /></span>
                    </template>

                    <template #footer>
                        <tr v-if="statement.meta">
                            <td colspan="4">Closing balance</td>
                            <td class="text-right tabular-nums"><MoneyDisplay :amount="statement.meta.debit" /></td>
                            <td class="text-right tabular-nums"><MoneyDisplay :amount="statement.meta.credit" /></td>
                            <td class="text-right tabular-nums"><MoneyDisplay :amount="statement.meta.closing" /></td>
                        </tr>
                    </template>
                </DataTable>

                <p v-if="statement.meta" class="mt-2 text-xs text-muted-foreground">
                    Opened at <MoneyDisplay :amount="statement.meta.opening" /> for this window.
                    A charge raises the balance, a receipt brings it down; below zero is the customer's own money
                    held on deposit.
                </p>
            </div>

            <!-- Details ------------------------------------------------------->
            <div v-show="tab === 'details'" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                <div class="card">
                    <h3 class="flex items-center gap-2 text-sm font-semibold text-foreground">
                        <Phone class="size-4 text-muted-foreground" /> Contact
                    </h3>
                    <dl class="mt-3 space-y-3 text-sm">
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-muted-foreground">Phone</dt>
                            <dd class="text-foreground">{{ customer.phone }}</dd>
                        </div>
                        <div v-if="customer.email">
                            <dt class="flex items-center gap-1 text-xs uppercase tracking-wide text-muted-foreground">
                                <Mail class="size-3" /> Email
                            </dt>
                            <dd class="break-all text-foreground">{{ customer.email }}</dd>
                        </div>
                        <div v-if="customer.customer_group">
                            <dt class="text-xs uppercase tracking-wide text-muted-foreground">Group</dt>
                            <dd class="text-foreground">{{ customer.customer_group }}</dd>
                        </div>
                        <div v-if="customer.addresses.length">
                            <dt class="flex items-center gap-1 text-xs uppercase tracking-wide text-muted-foreground">
                                <MapPin class="size-3" /> Default address
                            </dt>
                            <dd class="text-foreground">
                                {{ (customer.addresses.find((a) => a.is_default) || customer.addresses[0]).one_line }}
                            </dd>
                        </div>
                    </dl>
                </div>

                <div class="card">
                    <h3 class="flex items-center gap-2 text-sm font-semibold text-foreground">
                        <CreditCard class="size-4 text-muted-foreground" /> Credit terms
                    </h3>
                    <dl class="mt-3 space-y-3 text-sm">
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-muted-foreground">Credit limit</dt>
                            <dd class="text-foreground">
                                <template v-if="customer.credit_limit === null">Unlimited</template>
                                <template v-else-if="!customer.credit_limit">Cash only — cannot run a tab</template>
                                <MoneyDisplay v-else :amount="customer.credit_limit" />
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-muted-foreground">Payment terms</dt>
                            <dd class="text-foreground">
                                {{ customer.payment_terms_days ? `${customer.payment_terms_days} days` : 'Due immediately' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-muted-foreground">Available now</dt>
                            <dd :class="customer.over_limit ? 'font-medium text-destructive' : 'text-foreground'">
                                <template v-if="headroom.unlimited">No ceiling</template>
                                <template v-else-if="headroom.cashOnly">Nothing — cash only</template>
                                <MoneyDisplay v-else :amount="headroom.amount" />
                            </dd>
                        </div>
                        <p v-if="customer.over_limit" class="text-xs text-destructive">
                            The tab is past the limit. Checkout will refuse anything more on account until a receipt
                            brings it back down.
                        </p>
                    </dl>
                </div>

                <div class="card">
                    <h3 class="flex items-center gap-2 text-sm font-semibold text-foreground">
                        <CalendarClock class="size-4 text-muted-foreground" /> Ageing
                    </h3>
                    <p class="mt-1 text-xs text-muted-foreground">What is owed, by how long it has been outstanding.</p>
                    <dl class="mt-3 space-y-2 text-sm">
                        <div v-for="[key, label] in AGEING" :key="key" class="flex items-center justify-between gap-2">
                            <dt class="text-muted-foreground">{{ label }}</dt>
                            <dd
                                class="tabular-nums"
                                :class="key !== 'current' && customer.ageing[key] ? 'font-medium text-destructive' : 'text-foreground'"
                            >
                                <MoneyDisplay :amount="customer.ageing[key]" />
                            </dd>
                        </div>
                        <div class="flex items-center justify-between gap-2 border-t pt-2 font-semibold">
                            <dt>Total outstanding</dt>
                            <dd class="tabular-nums"><MoneyDisplay :amount="customer.ageing.total" /></dd>
                        </div>
                    </dl>
                </div>

                <div class="card">
                    <h3 class="flex items-center gap-2 text-sm font-semibold text-foreground">
                        <Hash class="size-4 text-muted-foreground" /> Reference
                    </h3>
                    <dl class="mt-3 space-y-3 text-sm">
                        <div v-if="customer.tax_number">
                            <dt class="text-xs uppercase tracking-wide text-muted-foreground">NTN / tax number</dt>
                            <dd class="font-mono text-foreground">{{ customer.tax_number }}</dd>
                        </div>
                        <div v-if="customer.opening_balance">
                            <dt class="text-xs uppercase tracking-wide text-muted-foreground">Opening balance</dt>
                            <dd class="text-foreground">
                                <MoneyDisplay :amount="customer.opening_balance" />
                                <span class="text-xs text-muted-foreground">
                                    as at {{ customer.opening_balance_date || 'creation' }}
                                </span>
                            </dd>
                        </div>
                        <div v-if="customer.first_order_at">
                            <dt class="text-xs uppercase tracking-wide text-muted-foreground">First order</dt>
                            <dd class="text-foreground">{{ customer.first_order_at.slice(0, 10) }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs uppercase tracking-wide text-muted-foreground">On file since</dt>
                            <dd class="text-foreground">{{ customer.created_at }}</dd>
                        </div>
                    </dl>
                </div>

                <div class="card md:col-span-2">
                    <h3 class="flex items-center gap-2 text-sm font-semibold text-foreground">
                        <FileText class="size-4 text-muted-foreground" /> Notes
                    </h3>
                    <p v-if="customer.notes" class="mt-2 whitespace-pre-line text-sm text-foreground">{{ customer.notes }}</p>
                    <p v-else class="mt-2 text-sm text-muted-foreground">No notes.</p>
                </div>
            </div>

            <!-- Orders --------------------------------------------------------->
            <div v-show="tab === 'orders'">
                <DataTable
                    :columns="orderColumns"
                    :rows="documents.orders"
                    item-label="orders"
                    :page-size="10"
                    empty="No orders yet."
                >
                    <template #cell-order_number="{ row: o }">
                        <span class="font-medium text-foreground">{{ o.order_number }}</span>
                    </template>
                    <template #cell-created_at="{ row: o }">{{ o.created_at?.slice(0, 16) || '—' }}</template>
                    <template #cell-order_type="{ row: o }">
                        <span class="text-muted-foreground">{{ ORDER_TYPES[o.order_type] || o.order_type }}</span>
                    </template>
                    <template #cell-status="{ row: o }">
                        <span class="badge" :class="ORDER_STATUS_TONE[o.status] || 'badge-outline'">{{ o.status }}</span>
                    </template>
                    <template #cell-total="{ row: o }"><MoneyDisplay :amount="o.total" /></template>
                </DataTable>
            </div>

            <!-- Receipts ------------------------------------------------------->
            <div v-show="tab === 'receipts'">
                <DataTable
                    :columns="receiptColumns"
                    :rows="documents.payments"
                    actions
                    item-label="receipts"
                    :page-size="10"
                    empty="Nothing received yet."
                >
                    <template #cell-number="{ row: p }">
                        <span class="font-medium text-foreground">{{ p.number }}</span>
                        <span v-if="p.reversed_at" class="ml-2 badge-danger">Reversed</span>
                    </template>
                    <template #cell-branch="{ row: p }">
                        <span class="text-muted-foreground">{{ p.branch || '—' }}</span>
                    </template>
                    <template #cell-method="{ row: p }">
                        <span class="text-muted-foreground">{{ RECEIPT_METHODS[p.method] || p.method }}</span>
                        <div v-if="p.reference || p.cheque_number" class="text-xs text-muted-foreground">
                            {{ p.cheque_number ? `Cheque ${p.cheque_number}` : p.reference }}
                            <template v-if="p.bank_name"> · {{ p.bank_name }}</template>
                        </div>
                    </template>
                    <template #cell-amount="{ row: p }"><MoneyDisplay :amount="p.amount" /></template>
                    <template #actions="{ row: p }">
                        <RowActions v-if="!p.reversed_at">
                            <template #default="{ close }">
                                <button class="menu-item text-destructive" @click="close(); openReverse(p)">
                                    <Undo2 class="size-4" /> Reverse
                                </button>
                            </template>
                        </RowActions>
                        <span v-else class="text-xs text-muted-foreground">Reversed</span>
                    </template>
                </DataTable>
                <p class="mt-2 text-xs text-muted-foreground">
                    Reversing keeps the receipt as history and puts the debt back with a fresh statement line — for a
                    bounced cheque, or one keyed against the wrong customer.
                </p>
            </div>

            <!-- Addresses ------------------------------------------------------>
            <div v-show="tab === 'addresses'" class="space-y-3">
                <button class="btn-outline !h-8" @click="openAddress()">
                    <Plus class="size-4" /> Add address
                </button>

                <p v-if="!customer.addresses.length" class="text-sm text-muted-foreground">
                    No addresses on file. Delivery needs one; dine-in never does.
                </p>

                <div v-else class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                    <div v-for="a in customer.addresses" :key="a.id" class="card">
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="flex items-center gap-2">
                                    <span class="text-sm font-medium text-foreground">{{ a.label || 'Address' }}</span>
                                    <span v-if="a.is_default" class="badge-success">Default</span>
                                </div>
                                <p class="mt-1 text-sm text-muted-foreground">{{ a.one_line }}</p>
                                <p v-if="a.directions" class="mt-1 text-xs text-muted-foreground">{{ a.directions }}</p>
                                <p class="mt-2 text-xs text-muted-foreground">
                                    Zone: {{ a.zone || 'none' }}
                                    <template v-if="a.delivery_fee"> · fee {{ format(a.delivery_fee) }}</template>
                                </p>
                            </div>
                            <div class="flex shrink-0 gap-1">
                                <button class="btn-ghost !h-7 !w-7 !px-0" @click="openAddress(a)">
                                    <Pencil class="size-3.5" />
                                </button>
                                <button class="btn-ghost !h-7 !w-7 !px-0 text-destructive" @click="removeAddress(a)">
                                    <Trash2 class="size-3.5" />
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Points --------------------------------------------------------->
            <div v-show="tab === 'points'" class="space-y-4">
                <KpiGrid :cols="3">
                    <KpiCard
                        label="Points balance"
                        :value="customer.loyalty.points"
                        tone="brand"
                        :icon="Gift"
                        :sub="`worth ${format(customer.loyalty.value)}`"
                    />
                    <KpiCard label="Lifetime points" :value="customer.loyalty.lifetime_points" tone="muted" />
                    <KpiCard
                        label="Minimum to redeem"
                        :value="customer.loyalty.min_redeem_points"
                        tone="muted"
                        :sub="`1 point = ${format(customer.loyalty.point_value_paisa)}`"
                    />
                </KpiGrid>

                <button class="btn-outline !h-8" @click="pointsForm = { open: true, busy: false, error: '', points: 0, note: '' }">
                    <Plus class="size-4" /> Adjust points
                </button>

                <DataTable :columns="loyaltyColumns" :rows="loyalty?.data?.transactions || []" :page-size="0" max-height="" item-label="points entries" empty="No points activity.">
                    <template #cell-created_at="{ row: t }"><span class="text-muted-foreground">{{ t.created_at?.slice(0, 16) }}</span></template>
                    <template #cell-type="{ row: t }">{{ LOYALTY_TYPES[t.type] || t.type }}</template>
                    <template #cell-points="{ row: t }">
                        <span :class="t.points < 0 ? 'text-destructive' : 'text-foreground'">{{ t.points > 0 ? '+' : '' }}{{ t.points }}</span>
                    </template>
                    <template #cell-note="{ row: t }"><span class="text-muted-foreground">{{ t.note || '—' }}</span></template>
                </DataTable>
            </div>

            <CustomerForm
                v-if="editing"
                :customer="customer"
                :groups="customer.customer_group ? [customer.customer_group] : []"
                @saved="afterEdit"
                @close="editing = false"
            />

            <!-- Record a receipt ------------------------------------------->
            <teleport to="body">
                <div v-if="receipt.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                    <div class="fixed inset-0 bg-black/50" @click="receipt.open = false"></div>
                    <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-lg sm:overflow-y-auto">
                        <h2 class="text-lg font-semibold text-foreground">
                            Receive from {{ customer.name || customer.phone }}
                        </h2>
                        <p class="mt-1 text-sm text-muted-foreground">
                            <template v-if="customer.current_balance > 0">
                                Balance owed <MoneyDisplay :amount="customer.current_balance" />
                            </template>
                            <template v-else-if="customer.current_balance < 0">
                                Already holding <MoneyDisplay :amount="-customer.current_balance" /> on deposit
                            </template>
                            <template v-else>The tab is settled.</template>
                        </p>

                        <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <label class="label">Amount (Rs)</label>
                                <NumberInput v-model="receipt.data.amount" step="0.01" min="0" />
                            </div>
                            <div>
                                <label class="label">Received on</label>
                                <DatePicker v-model="receipt.data.received_at" />
                            </div>
                            <div>
                                <label class="label">Method</label>
                                <SearchableSelect v-model="receipt.data.method" :options="methodOptions" :clearable="false" />
                            </div>
                            <div>
                                <label class="label">Reference</label>
                                <input v-model="receipt.data.reference" class="input" placeholder="Transaction ID" />
                            </div>

                            <template v-if="needsChequeFields">
                                <div>
                                    <label class="label">Bank</label>
                                    <input v-model="receipt.data.bank_name" class="input" />
                                </div>
                                <div>
                                    <label class="label">Cheque number</label>
                                    <input v-model="receipt.data.cheque_number" class="input" />
                                </div>
                            </template>

                            <div class="sm:col-span-2">
                                <label class="label">Notes</label>
                                <input v-model="receipt.data.notes" class="input" />
                            </div>
                        </div>

                        <p v-if="depositWarning" class="mt-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                            That is <MoneyDisplay :amount="depositWarning" /> more than is owed. The extra will be held
                            as a deposit and eaten by their next meal.
                        </p>
                        <p v-if="receipt.error" class="mt-3 text-sm text-destructive">{{ receipt.error }}</p>

                        <div class="mt-6 flex flex-wrap justify-end gap-2">
                            <button class="btn-ghost" @click="receipt.open = false">Cancel</button>
                            <button class="btn-primary" :disabled="receipt.busy || !receipt.data.amount" @click="saveReceipt">
                                {{ receipt.busy ? 'Saving…' : 'Record receipt' }}
                            </button>
                        </div>
                    </div>
                </div>
            </teleport>

            <!-- Reverse a receipt ------------------------------------------->
            <teleport to="body">
                <div v-if="reversing.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                    <div class="fixed inset-0 bg-black/50" @click="reversing.open = false"></div>
                    <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto">
                        <h2 class="text-lg font-semibold text-foreground">Reverse {{ reversing.payment.number }}?</h2>
                        <p class="mt-2 text-sm text-muted-foreground">
                            <MoneyDisplay :amount="reversing.payment.amount" /> goes back onto the tab and a reversing
                            entry is posted to the books. The receipt itself stays on file.
                        </p>
                        <div class="mt-4">
                            <label class="label">Reason</label>
                            <input v-model="reversing.reason" class="input" placeholder="Cheque bounced" />
                        </div>
                        <p v-if="reversing.error" class="mt-3 text-sm text-destructive">{{ reversing.error }}</p>
                        <div class="mt-6 flex flex-wrap justify-end gap-2">
                            <button class="btn-ghost" @click="reversing.open = false">Cancel</button>
                            <button class="btn-destructive" :disabled="reversing.busy || !reversing.reason" @click="saveReverse">
                                {{ reversing.busy ? 'Working…' : 'Reverse receipt' }}
                            </button>
                        </div>
                    </div>
                </div>
            </teleport>

            <!-- Address ------------------------------------------------------>
            <teleport to="body">
                <div v-if="addressForm.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                    <div class="fixed inset-0 bg-black/50" @click="addressForm.open = false"></div>
                    <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-lg sm:overflow-y-auto">
                        <h2 class="text-lg font-semibold text-foreground">
                            {{ addressForm.id ? 'Edit address' : 'New address' }}
                        </h2>
                        <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <label class="label">Label</label>
                                <input v-model="addressForm.data.label" class="input" placeholder="Home, Office" />
                            </div>
                            <div>
                                <label class="label">Delivery zone</label>
                                <SearchableSelect v-model="addressForm.data.delivery_zone_id" :options="zoneOptions" any-label="None" placeholder="None" />
                            </div>
                            <div class="sm:col-span-2">
                                <label class="label">Address line 1</label>
                                <input v-model="addressForm.data.line1" class="input" />
                            </div>
                            <div class="sm:col-span-2">
                                <label class="label">Address line 2</label>
                                <input v-model="addressForm.data.line2" class="input" />
                            </div>
                            <div>
                                <label class="label">Area</label>
                                <input v-model="addressForm.data.area" class="input" />
                            </div>
                            <div>
                                <label class="label">City</label>
                                <input v-model="addressForm.data.city" class="input" />
                            </div>
                            <div class="sm:col-span-2">
                                <label class="label">Directions for the rider</label>
                                <input v-model="addressForm.data.directions" class="input" placeholder="Green gate, second floor" />
                            </div>
                            <label class="sm:col-span-2 flex items-center gap-2 text-sm text-foreground">
                                <input v-model="addressForm.data.is_default" type="checkbox" class="size-4 rounded border-input" />
                                Default address
                            </label>
                        </div>
                        <p v-if="addressForm.error" class="mt-3 text-sm text-destructive">{{ addressForm.error }}</p>
                        <div class="mt-6 flex flex-wrap justify-end gap-2">
                            <button class="btn-ghost" @click="addressForm.open = false">Cancel</button>
                            <button class="btn-primary" :disabled="addressForm.busy || !addressForm.data.line1" @click="saveAddress">
                                {{ addressForm.busy ? 'Saving…' : 'Save address' }}
                            </button>
                        </div>
                    </div>
                </div>
            </teleport>

            <!-- Adjust points ------------------------------------------------>
            <teleport to="body">
                <div v-if="pointsForm.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                    <div class="fixed inset-0 bg-black/50" @click="pointsForm.open = false"></div>
                    <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto">
                        <h2 class="text-lg font-semibold text-foreground">Adjust points</h2>
                        <p class="mt-1 text-sm text-muted-foreground">Use a negative number to take points away.</p>
                        <div class="mt-4 space-y-3">
                            <div>
                                <label class="label">Points</label>
                                <NumberInput v-model="pointsForm.points" step="1" />
                            </div>
                            <div>
                                <label class="label">Reason</label>
                                <input v-model="pointsForm.note" class="input" placeholder="Goodwill gesture" />
                            </div>
                        </div>
                        <p v-if="pointsForm.error" class="mt-3 text-sm text-destructive">{{ pointsForm.error }}</p>
                        <div class="mt-6 flex flex-wrap justify-end gap-2">
                            <button class="btn-ghost" @click="pointsForm.open = false">Cancel</button>
                            <button
                                class="btn-primary"
                                :disabled="pointsForm.busy || !pointsForm.points || !pointsForm.note"
                                @click="adjustPoints"
                            >
                                Apply
                            </button>
                        </div>
                    </div>
                </div>
            </teleport>
        </template>
    </div>
</template>
