<script setup>
import { localToday } from '@/lib/dates';
import { ref, computed, onMounted } from "vue";
import { useRoute, useRouter } from "vue-router";
import {
    PurchasingApi,
    PAYMENT_METHODS,
    SUPPLIER_EVENTS,
    SUPPLIER_EVENT_TONE,
    PO_STATUSES,
    PO_STATUS_TONE,
} from "@/lib/purchasing";
import { useMoney } from "@/composables/useMoney";
import { useAuthStore } from "@/stores/auth";
import MoneyDisplay from "@/components/MoneyDisplay.vue";
import KpiCard from "@/components/KpiCard.vue";
import KpiGrid from "@/components/KpiGrid.vue";
import FilterBar from "@/components/FilterBar.vue";
import DataTable from "@/components/DataTable.vue";
import SearchableSelect from "@/components/SearchableSelect.vue";
import SupplierForm from "@/pages/purchasing/SupplierForm.vue";
import DatePicker from '@/components/DatePicker.vue';
import NumberInput from '@/components/NumberInput.vue';
import {
    ArrowLeft,
    Pencil,
    Wallet,
    CalendarClock,
    PackageCheck,
    Banknote,
    Undo2,
    Phone,
    Mail,
    MapPin,
    Landmark,
    FileText,
    Hash,
} from "lucide-vue-next";
import { autoHideRef } from '@/lib/autoHide';

/**
 * One supplier: what we owe them, why, and the documents behind it.
 *
 * The statement is the centre of the page, and its direction is the
 * accounts-payable convention so it reconciles line-for-line against the
 * Accounts Payable control account in the journal:
 *
 *   CREDIT -> the debt goes up   (goods received)
 *   DEBIT  -> the debt comes down (a payment, a return)
 *
 * A negative balance is not a negative debt — it is money sitting with the
 * supplier, held as a prepayment asset in the books.
 */

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const { toPaisa } = useMoney();

const id = Number(route.params.id);

const supplier = ref(null);
const statement = ref({ rows: [], meta: null });
const documents = ref(null);
const loading = ref(true);
const statementLoading = ref(false);
const error = autoHideRef('');

const tab = ref("statement");
const editing = ref(false);
const canViewPayments = computed(() => auth.can("purchasing.payments.view"));
const canRecordPayment = computed(() => auth.can("purchasing.payments.record"));

const filters = ref({ from: "", to: "", event: "" });

const fields = computed(() => [
    { key: "from", type: "date", label: "From" },
    { key: "to", type: "date", label: "To" },
    {
        key: "event",
        type: "select",
        label: "Event",
        any: "All events",
        options: Object.entries(SUPPLIER_EVENTS).map(([value, label]) => ({
            value,
            label,
        })),
    },
]);

onMounted(load);

async function load() {
    loading.value = true;
    error.value = "";
    try {
        const [detail, docs] = await Promise.all([
            PurchasingApi.supplier(id),
            PurchasingApi.supplierDocuments(id),
        ]);
        supplier.value = detail;
        documents.value = docs;
        await loadStatement();
    } catch (e) {
        error.value =
            e.response?.data?.message || "Could not load this supplier.";
    } finally {
        loading.value = false;
    }
}

async function loadStatement() {
    statementLoading.value = true;
    try {
        const res = await PurchasingApi.supplierStatement(id, filters.value);
        statement.value = { rows: res.data, meta: res.meta };
    } finally {
        statementLoading.value = false;
    }
}

async function afterEdit() {
    editing.value = false;
    await load();
}

/* ---- Recording a payment ------------------------------------------------ */

const payment = ref({ open: false, busy: false, error: "", data: null });

function openPayment() {
    payment.value = {
        open: true,
        busy: false,
        error: "",
        data: {
            // Buying is on credit, so the default is simply "settle what is
            // owed" — the number the person paying almost always wants.
            amount:
                Math.max(0, supplier.value?.current_balance ?? 0) / 100 || "",
            paid_at: localToday(),
            method: "cash",
            reference: "",
            bank_name: "",
            cheque_number: "",
            cheque_date: "",
            notes: "",
        },
    };
}

async function savePayment() {
    payment.value.busy = true;
    payment.value.error = "";
    try {
        await PurchasingApi.createSupplierPayment({
            supplier_id: id,

            amount: toPaisa(payment.value.data.amount),
            paid_at: payment.value.data.paid_at,
            method: payment.value.data.method,
            reference: payment.value.data.reference || null,
            bank_name: payment.value.data.bank_name || null,
            cheque_number: payment.value.data.cheque_number || null,
            cheque_date: payment.value.data.cheque_date || null,
            notes: payment.value.data.notes || null,
        });
        payment.value.open = false;
        await load();
    } catch (e) {
        payment.value.error =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            "Could not record that payment.";
    } finally {
        payment.value.busy = false;
    }
}

const needsChequeFields = computed(() =>
    ["bank", "cheque"].includes(payment.value.data?.method),
);

/** Paying more than is owed is allowed, but it should never be a surprise. */
const advanceWarning = computed(() => {
    const amount = toPaisa(payment.value.data?.amount || 0);
    const owed = Math.max(0, supplier.value?.current_balance ?? 0);

    return amount > owed ? amount - owed : 0;
});

const methodOptions = Object.entries(PAYMENT_METHODS).map(([value, label]) => ({
    value,
    label,
}));

const TABS = computed(() => [
    { key: "details", label: "Details", count: null },
    {
        key: "orders",
        label: "Orders",
        count: documents.value?.purchase_orders?.length || 0,
    },
    {
        key: "receipts",
        label: "Deliveries",
        count: documents.value?.goods_receipts?.length || 0,
    },
    ...(canViewPayments.value ? [{
        key: "payments",
        label: "Payments",
        count: documents.value?.payments?.length || 0,
    }] : []),
    {
        key: "statement",
        label: "Transactions",
        count: statement.value.rows.length,
    },
]);

/* ---- Table schemas ------------------------------------------------------ */

const statementColumns = [
    { key: "date", label: "Date", muted: true, sortable: true },
    { key: "branch", label: "Branch" },
    { key: "event_label", label: "Event" },
    { key: "reference", label: "Reference" },
    { key: "debit", label: "Debit", align: "right", numeric: true },
    { key: "credit", label: "Credit", align: "right", numeric: true },
    { key: "running_balance", label: "Balance", align: "right", numeric: true },
];

const receiptColumns = [
    { key: "number", label: "Receipt", sortable: true },
    { key: "received_at", label: "Received", muted: true, sortable: true },
    { key: "reference", label: "Their ref", muted: true },
    {
        key: "total",
        label: "Value",
        align: "right",
        numeric: true,
        sortable: true,
    },
    { key: "due_date", label: "Due" },
];

const orderColumns = [
    { key: "number", label: "Order", sortable: true },
    { key: "expected_at", label: "Expected", muted: true, sortable: true },
    {
        key: "total",
        label: "Value",
        align: "right",
        numeric: true,
        sortable: true,
    },
    { key: "status", label: "Status" },
];

const paymentColumns = [
    { key: "number", label: "Payment", sortable: true },
    { key: "paid_at", label: "Date", muted: true, sortable: true },
    { key: "branch", label: "Branch" },
    { key: "method", label: "Method" },
    { key: "notes", label: "Notes", muted: true },
    {
        key: "amount",
        label: "Amount",
        align: "right",
        numeric: true,
        sortable: true,
    },
];

const AGEING = [
    ["current", "Not yet due"],
    ["d1_30", "1–30 days"],
    ["d31_60", "31–60 days"],
    ["d61_90", "61–90 days"],
    ["d90_plus", "90+ days"],
];
</script>

<template>
    <div class="w-full">
        <p
            v-if="error"
            class="mb-4 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive"
        >
            {{ error }}
        </p>
        <p v-if="loading" class="text-muted-foreground">Loading…</p>

        <template v-else-if="supplier">
            <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
                <div class="flex min-w-0 items-center gap-3">
                    <button
                        class="btn-outline !w-9 shrink-0 !px-0 text-muted-foreground"
                        @click="router.push({ name: 'purchasing.suppliers' })"
                    >
                        <ArrowLeft class="size-4" />
                    </button>

                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h1 class="text-2xl font-semibold tracking-tight">
                                {{ supplier.name }}
                            </h1>
                            <span
                                class="badge"
                                :class="
                                    supplier.is_active
                                        ? 'badge-success'
                                        : 'badge-outline'
                                "
                            >
                                {{ supplier.is_active ? "Active" : "Inactive" }}
                            </span>
                            <span
                                v-if="supplier.current_balance < 0"
                                class="badge-success"
                            >
                                Paid ahead
                            </span>
                        </div>
                        <p class="mt-1 text-sm text-muted-foreground">
                            {{ supplier.code }}
                            <template v-if="supplier.tax_number">
                                · NTN {{ supplier.tax_number }}
                            </template>
                            <template v-if="supplier.city">
                                · {{ supplier.city }}
                            </template>
                        </p>
                    </div>
                </div>

                <div class="flex shrink-0 gap-2">
                    <button class="btn-outline" @click="editing = true">
                        <Pencil class="size-4" /> Edit
                    </button>
                    <button v-if="canRecordPayment" class="btn-primary" @click="openPayment()">
                        <Banknote class="size-4" /> Record payment
                    </button>
                </div>
            </div>

            <!-- Headline figures --------------------------------------------->
            <KpiGrid :cols="4">
                <KpiCard
                    :label="
                        supplier.kpis.balance < 0
                            ? 'Paid in advance'
                            : 'Balance owed'
                    "
                    :value="Math.abs(supplier.kpis.balance)"
                    money
                    emphasise
                    :tone="supplier.kpis.balance > 0 ? 'danger' : 'success'"
                    :icon="Wallet"
                    :sub="`${supplier.kpis.deliveries} deliver${supplier.kpis.deliveries === 1 ? 'y' : 'ies'} received`"
                />
                <KpiCard
                    label="Receivable"
                    :value="supplier.kpis.receivable"
                    money
                    emphasise
                    :tone="supplier.kpis.receivable > 0 ? 'success' : 'muted'"
                    :icon="Undo2"
                    :sub="
                        supplier.kpis.receivable > 0
                            ? 'advance held by the supplier'
                            : 'nothing held'
                    "
                />
                <KpiCard
                    label="Purchased"
                    :value="supplier.kpis.purchased_total"
                    money
                    tone="primary"
                    :icon="PackageCheck"
                    :sub="
                        supplier.kpis.last_receipt_at
                            ? `Last delivery ${supplier.kpis.last_receipt_at}`
                            : 'No deliveries yet'
                    "
                />
                <KpiCard
                    label="Paid"
                    :value="supplier.kpis.paid_total"
                    money
                    tone="success"
                    :icon="Banknote"
                    :sub="`${supplier.kpis.open_orders} open order${supplier.kpis.open_orders === 1 ? '' : 's'}`"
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
                    <span v-if="t.count !== null" class="tab-count">{{
                        t.count
                    }}</span>
                </button>
            </div>

            <!-- Statement ------------------------------------------------------>
            <div v-show="tab === 'statement'">
                <FilterBar
                    v-model="filters"
                    :fields="fields"
                   
                    @change="loadStatement"
                />

                <DataTable
                    :columns="statementColumns"
                    :rows="statement.rows"
                    :loading="statementLoading"
                    item-label="entries"
                    :page-size="15"
                    empty="Nothing on this supplier's statement yet."
                >
                    <template #cell-branch="{ row }">
                        <span class="text-muted-foreground">{{ row.branch || "—" }}</span>
                    </template>
                    <template #cell-event_label="{ row }">
                        <span
                            class="badge"
                            :class="SUPPLIER_EVENT_TONE[row.event] || ''"
                            >{{ row.event_label }}</span
                        >
                    </template>

                    <template #cell-reference="{ row }">
                        <div class="font-medium text-foreground">
                            {{ row.reference || "—" }}
                        </div>
                        <div
                            v-if="row.note"
                            class="text-xs text-muted-foreground"
                        >
                            {{ row.note }}
                        </div>
                    </template>

                    <template #cell-debit="{ row }">
                        <MoneyDisplay
                            v-if="row.debit"
                            :amount="row.debit"
                            class="text-emerald-600"
                        />
                        <span v-else class="text-muted-foreground">—</span>
                    </template>

                    <template #cell-credit="{ row }">
                        <MoneyDisplay
                            v-if="row.credit"
                            :amount="row.credit"
                            class="text-amber-600"
                        />
                        <span v-else class="text-muted-foreground">—</span>
                    </template>

                    <template #cell-running_balance="{ row }">
                        <span class="font-medium"
                            ><MoneyDisplay :amount="row.running_balance"
                        /></span>
                    </template>

                    <template #footer>
                        <tr v-if="statement.meta">
                            <td colspan="4">Closing balance</td>
                            <td class="text-right tabular-nums">
                                <MoneyDisplay :amount="statement.meta.debit" />
                            </td>
                            <td class="text-right tabular-nums">
                                <MoneyDisplay :amount="statement.meta.credit" />
                            </td>
                            <td class="text-right tabular-nums">
                                <MoneyDisplay
                                    :amount="statement.meta.closing"
                                />
                            </td>
                        </tr>
                    </template>
                </DataTable>
            </div>

            <!-- Details ------------------------------------------------------->
            <div
                v-show="tab === 'details'"
                class="grid gap-4 md:grid-cols-2 xl:grid-cols-3"
            >
                <div class="card">
                    <h3
                        class="flex items-center gap-2 text-sm font-semibold text-foreground"
                    >
                        <Phone class="size-4 text-muted-foreground" /> Contact
                    </h3>
                    <dl class="mt-3 space-y-3 text-sm">
                        <div v-if="supplier.contact_name">
                            <dt
                                class="text-xs uppercase tracking-wide text-muted-foreground"
                            >
                                Contact person
                            </dt>
                            <dd class="text-foreground">
                                {{ supplier.contact_name }}
                            </dd>
                        </div>
                        <div v-if="supplier.phone || supplier.mobile">
                            <dt
                                class="text-xs uppercase tracking-wide text-muted-foreground"
                            >
                                Phone
                            </dt>
                            <dd class="text-foreground">
                                {{
                                    [supplier.phone, supplier.mobile]
                                        .filter(Boolean)
                                        .join(" · ")
                                }}
                            </dd>
                        </div>
                        <div v-if="supplier.email">
                            <dt
                                class="flex items-center gap-1 text-xs uppercase tracking-wide text-muted-foreground"
                            >
                                <Mail class="size-3" /> Email
                            </dt>
                            <dd class="break-all text-foreground">
                                {{ supplier.email }}
                            </dd>
                        </div>
                        <div v-if="supplier.website">
                            <dt
                                class="text-xs uppercase tracking-wide text-muted-foreground"
                            >
                                Website
                            </dt>
                            <dd class="break-all text-foreground">
                                {{ supplier.website }}
                            </dd>
                        </div>
                        <div v-if="supplier.full_address">
                            <dt
                                class="flex items-center gap-1 text-xs uppercase tracking-wide text-muted-foreground"
                            >
                                <MapPin class="size-3" /> Address
                            </dt>
                            <dd class="text-foreground">
                                {{ supplier.full_address }}
                            </dd>
                        </div>
                        <p
                            v-if="
                                !supplier.contact_name &&
                                !supplier.phone &&
                                !supplier.email &&
                                !supplier.full_address
                            "
                            class="text-muted-foreground"
                        >
                            No contact details on file.
                        </p>
                    </dl>
                </div>

                <div class="card">
                    <h3
                        class="flex items-center gap-2 text-sm font-semibold text-foreground"
                    >
                        <Landmark class="size-4 text-muted-foreground" /> Bank
                        details
                    </h3>
                    <dl
                        v-if="
                            supplier.bank_name || supplier.bank_account_number
                        "
                        class="mt-3 space-y-3 text-sm"
                    >
                        <div>
                            <dt
                                class="text-xs uppercase tracking-wide text-muted-foreground"
                            >
                                Bank
                            </dt>
                            <dd class="text-foreground">
                                {{
                                    [supplier.bank_name, supplier.bank_branch]
                                        .filter(Boolean)
                                        .join(" — ")
                                }}
                            </dd>
                        </div>
                        <div v-if="supplier.bank_account_title">
                            <dt
                                class="text-xs uppercase tracking-wide text-muted-foreground"
                            >
                                Account title
                            </dt>
                            <dd class="text-foreground">
                                {{ supplier.bank_account_title }}
                            </dd>
                        </div>
                        <div v-if="supplier.bank_account_number">
                            <dt
                                class="text-xs uppercase tracking-wide text-muted-foreground"
                            >
                                Account number
                            </dt>
                            <dd class="font-mono text-foreground">
                                {{ supplier.bank_account_number }}
                            </dd>
                        </div>
                        <div v-if="supplier.bank_iban">
                            <dt
                                class="text-xs uppercase tracking-wide text-muted-foreground"
                            >
                                IBAN
                            </dt>
                            <dd
                                class="break-all font-mono text-xs text-foreground"
                            >
                                {{ supplier.bank_iban }}
                            </dd>
                        </div>
                    </dl>
                    <p v-else class="mt-3 text-sm text-muted-foreground">
                        None recorded. Add them so nobody has to hunt for the
                        account number at payment time.
                    </p>
                </div>

                <div class="card">
                    <h3
                        class="flex items-center gap-2 text-sm font-semibold text-foreground"
                    >
                        <CalendarClock class="size-4 text-muted-foreground" />
                        Ageing
                    </h3>
                    <p class="mt-1 text-xs text-muted-foreground">
                        What is owed, by how long it has been outstanding.
                    </p>
                    <dl class="mt-3 space-y-2 text-sm">
                        <div
                            v-for="[key, label] in AGEING"
                            :key="key"
                            class="flex items-center justify-between gap-2"
                        >
                            <dt class="text-muted-foreground">{{ label }}</dt>
                            <dd
                                class="tabular-nums"
                                :class="
                                    key !== 'current' && supplier.ageing[key]
                                        ? 'font-medium text-destructive'
                                        : 'text-foreground'
                                "
                            >
                                <MoneyDisplay :amount="supplier.ageing[key]" />
                            </dd>
                        </div>
                        <div
                            class="flex items-center justify-between gap-2 border-t pt-2 font-semibold"
                        >
                            <dt>Total outstanding</dt>
                            <dd class="tabular-nums">
                                <MoneyDisplay :amount="supplier.ageing.total" />
                            </dd>
                        </div>
                    </dl>
                </div>

                <div class="card">
                    <h3
                        class="flex items-center gap-2 text-sm font-semibold text-foreground"
                    >
                        <Hash class="size-4 text-muted-foreground" /> Reference
                    </h3>
                    <dl class="mt-3 space-y-3 text-sm">
                        <div v-if="supplier.tax_number">
                            <dt
                                class="text-xs uppercase tracking-wide text-muted-foreground"
                            >
                                NTN / tax number
                            </dt>
                            <dd class="font-mono text-foreground">
                                {{ supplier.tax_number }}
                            </dd>
                        </div>
                        <div v-if="supplier.opening_balance">
                            <dt
                                class="text-xs uppercase tracking-wide text-muted-foreground"
                            >
                                Opening balance
                            </dt>
                            <dd class="text-foreground">
                                <MoneyDisplay
                                    :amount="supplier.opening_balance"
                                />
                                <span class="text-xs text-muted-foreground">
                                    as at
                                    {{
                                        supplier.opening_balance_date ||
                                        "creation"
                                    }}
                                </span>
                            </dd>
                        </div>
                        <div>
                            <dt
                                class="text-xs uppercase tracking-wide text-muted-foreground"
                            >
                                On file since
                            </dt>
                            <dd class="text-foreground">
                                {{ supplier.created_at }}
                            </dd>
                        </div>
                    </dl>
                </div>

                <div class="card md:col-span-2">
                    <h3
                        class="flex items-center gap-2 text-sm font-semibold text-foreground"
                    >
                        <FileText class="size-4 text-muted-foreground" /> Notes
                    </h3>
                    <p
                        v-if="supplier.notes"
                        class="mt-2 whitespace-pre-line text-sm text-foreground"
                    >
                        {{ supplier.notes }}
                    </p>
                    <p v-else class="mt-2 text-sm text-muted-foreground">
                        No notes.
                    </p>
                </div>
            </div>

            <!-- Deliveries ----------------------------------------------------->
            <div v-show="tab === 'receipts'">
                <DataTable
                    :columns="receiptColumns"
                    :rows="documents.goods_receipts"
                    item-label="deliveries"
                    :page-size="10"
                    empty="No deliveries yet."
                >
                    <template #cell-number="{ row: g }">
                        <span class="font-medium text-foreground">{{
                            g.number
                        }}</span>
                    </template>
                    <template #cell-total="{ row: g }">
                        <MoneyDisplay :amount="g.total" />
                        <div
                            v-if="g.tax_total"
                            class="text-xs text-muted-foreground"
                        >
                            incl. <MoneyDisplay :amount="g.tax_total" /> tax
                        </div>
                    </template>
                    <template #cell-due_date="{ row: g }">
                        <span
                            :class="
                                g.days_overdue
                                    ? 'text-destructive'
                                    : 'text-muted-foreground'
                            "
                        >
                            {{ g.due_date || "—" }}
                        </span>
                        <div
                            v-if="g.days_overdue"
                            class="text-xs text-destructive"
                        >
                            {{ g.days_overdue }}d late
                        </div>
                    </template>
                </DataTable>
            </div>

            <!-- Orders --------------------------------------------------------->
            <div v-show="tab === 'orders'">
                <DataTable
                    :columns="orderColumns"
                    :rows="documents.purchase_orders"
                    item-label="orders"
                    :page-size="10"
                    empty="No orders yet."
                >
                    <template #cell-number="{ row: po }">
                        <span class="font-medium text-foreground">{{
                            po.number
                        }}</span>
                    </template>
                    <template #cell-total="{ row: po }"
                        ><MoneyDisplay :amount="po.total"
                    /></template>
                    <template #cell-status="{ row: po }">
                        <span
                            class="badge"
                            :class="PO_STATUS_TONE[po.status] || ''"
                        >
                            {{
                                po.status_label ||
                                PO_STATUSES[po.status] ||
                                po.status
                            }}
                        </span>
                        <div
                            v-if="
                                po.received_percent > 0 &&
                                po.received_percent < 100
                            "
                            class="text-xs text-muted-foreground"
                        >
                            {{ po.received_percent }}% received
                        </div>
                    </template>
                </DataTable>
            </div>

            <!-- Payments ------------------------------------------------------->
            <div v-show="tab === 'payments'">
                <DataTable
                    :columns="paymentColumns"
                    :rows="documents.payments"
                    item-label="payments"
                    :page-size="10"
                    empty="Nothing paid yet."
                >
                    <template #cell-number="{ row: p }">
                        <span class="font-medium text-foreground">{{
                            p.number
                        }}</span>
                    </template>
                    <template #cell-branch="{ row: p }">
                        <span class="text-muted-foreground">{{ p.branch || "—" }}</span>
                    </template>
                    <template #cell-method="{ row: p }">
                        <span class="text-muted-foreground">{{
                            PAYMENT_METHODS[p.method] || p.method
                        }}</span>
                        <div
                            v-if="p.reference"
                            class="text-xs text-muted-foreground"
                        >
                            {{ p.reference }}
                        </div>
                    </template>
                    <template #cell-amount="{ row: p }"
                        ><MoneyDisplay :amount="p.amount"
                    /></template>
                </DataTable>
            </div>

            <SupplierForm
                v-if="editing"
                :supplier="supplier"
                @saved="afterEdit"
                @close="editing = false"
            />

            <!-- Record a payment ------------------------------------------->
            <teleport to="body">
                <div
                    v-if="payment.open"
                    class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center"
                >
                    <div
                        class="fixed inset-0 bg-black/50"
                        @click="payment.open = false"
                    ></div>
                    <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-lg sm:overflow-y-auto">
                        <h2 class="text-lg font-semibold text-foreground">
                            Pay {{ supplier.name }}
                        </h2>
                        <p class="mt-1 text-sm text-muted-foreground">
                            <template v-if="supplier.current_balance >= 0">
                                Balance owed
                                <MoneyDisplay
                                    :amount="supplier.current_balance"
                                />
                            </template>
                            <template v-else>
                                Already paid ahead by
                                <MoneyDisplay
                                    :amount="-supplier.current_balance"
                                />
                            </template>
                        </p>

                        <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <label class="label">Amount (Rs)</label>
                                <NumberInput v-model="payment.data.amount" step="0.1" min="0" />
                            </div>
                            <div>
                                <label class="label">Paid on</label>
                                <DatePicker v-model="payment.data.paid_at" />
                            </div>
                            <div>
                                <label class="label">Method</label>
                                <SearchableSelect
                                    v-model="payment.data.method"
                                    :options="methodOptions"
                                    :clearable="false"
                                />
                            </div>
                            <div>
                                <label class="label">Reference</label>
                                <input
                                    v-model="payment.data.reference"
                                    class="input"
                                    placeholder="Transaction ID"
                                />
                            </div>

                            <template v-if="needsChequeFields">
                                <div>
                                    <label class="label">Bank</label>
                                    <input
                                        v-model="payment.data.bank_name"
                                        class="input"
                                    />
                                </div>
                                <div>
                                    <label class="label">Cheque number</label>
                                    <input
                                        v-model="payment.data.cheque_number"
                                        class="input"
                                    />
                                </div>
                            </template>

                            <div class="sm:col-span-2">
                                <label class="label">Notes</label>
                                <input
                                    v-model="payment.data.notes"
                                    class="input"
                                />
                            </div>
                        </div>

                        <p
                            v-if="advanceWarning"
                            class="mt-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800"
                        >
                            That is
                            <MoneyDisplay :amount="advanceWarning" /> more than
                            is owed. The extra will be held as an advance to
                            this supplier and applied to their next delivery.
                        </p>
                        <p
                            v-if="payment.error"
                            class="mt-3 text-sm text-destructive"
                        >
                            {{ payment.error }}
                        </p>

                        <div class="mt-6 flex flex-wrap justify-end gap-2">
                            <button
                                class="btn-ghost"
                                @click="payment.open = false"
                            >
                                Cancel
                            </button>
                            <button
                                class="btn-primary"
                                :disabled="payment.busy || !payment.data.amount"
                                @click="savePayment"
                            >
                                {{
                                    payment.busy ? "Saving…" : "Record payment"
                                }}
                            </button>
                        </div>
                    </div>
                </div>
            </teleport>
        </template>
    </div>
</template>
