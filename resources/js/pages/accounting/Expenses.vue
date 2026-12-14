<script setup>
import { localToday, localMonthStart } from '@/lib/dates';
import { ref, computed, onMounted } from 'vue';
import { AccountingApi } from '@/lib/admin';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import NumberInput from '@/components/NumberInput.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import DatePicker from '@/components/DatePicker.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import {
    Plus,
    X,
    Loader2,
    Wallet,
    ReceiptText,
    TrendingDown,
    Flame,
    Pencil,
    Trash2,
    BadgeCheck,
    Clock3,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Expenses — money out that is not stock or payroll.
 *
 * Mirrors the reference app's expense screen. An expense recorded as
 * CREDIT is unpaid: a draft that is not posted and has not moved any money
 * yet. It can be edited or deleted while unpaid, then settled with Pay now —
 * which picks how it is paid (optionally out of the open drawer) and posts it
 * to the ledger. Paid expenses are locked.
 */
const { format } = useMoney();

const BUCKET_DOT = {
    payroll: 'bg-rose-400',
    rent: 'bg-violet-400',
    utilities: 'bg-sky-400',
    operating: 'bg-amber-400',
    other: 'bg-slate-400',
};
const BUCKET_LABEL = { payroll: 'Payroll', rent: 'Rent', utilities: 'Utilities', operating: 'Operating', other: 'Other' };
const METHOD_LABEL = { cash: 'Cash', bank: 'Bank', cheque: 'Cheque', other: 'Other', credit: 'Credit (unpaid)' };
const METHOD_BADGE = { cash: 'badge-success', bank: 'badge-info', cheque: 'badge-outline', other: 'badge-outline', credit: 'badge-danger' };

const rows = ref([]);
const meta = ref({});
const categories = ref([]);
const buckets = ref([]);
const loading = ref(true);
const busy = ref(false);
const error = autoHideRef('');
// Failures inside a dialog are shown in that dialog, not on the page behind it.
const dialogError = autoHideRef('');

const monthStart = () => {
    return localMonthStart();
};

const filters = ref({ q: '', expense_category_id: '', payment_method: '', from: monthStart(), to: localToday() });

const fields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Payee, description, reference…' },
    {
        key: 'expense_category_id',
        type: 'select',
        label: 'Category',
        any: 'All categories',
        options: categories.value.map((c) => ({ value: c.id, label: c.name })),
    },
    {
        key: 'payment_method',
        type: 'select',
        label: 'Method',
        any: 'All methods',
        options: [
            { value: 'cash', label: 'Cash' },
            { value: 'bank', label: 'Bank' },
            { value: 'cheque', label: 'Cheque' },
            { value: 'other', label: 'Other' },
            { value: 'credit', label: 'Credit (unpaid)' },
        ],
    },
    { key: 'from', type: 'date', label: 'From' },
    { key: 'to', type: 'date', label: 'To' },
]);

const columns = [
    { key: 'number', label: 'Entry #', sortable: true },
    { key: 'business_date', label: 'Date', sortable: true },
    { key: 'branch', label: 'Branch', sortable: true },
    { key: 'category', label: 'Category', sortable: true },
    { key: 'paid_to', label: 'Paid to' },
    { key: 'payment_method', label: 'Method', sortable: true },
    { key: 'amount', label: 'Amount', align: 'right', numeric: true, sortable: true },
];

/* Options for the app's own dropdown, so every picker here reads and searches
   the same way it does on the rest of the system. */
const categoryOptions = computed(() =>
    categories.value.map((c) => ({
        value: c.id,
        label: c.name,
        hint: BUCKET_LABEL[c.bucket] || c.bucket,
    })),
);

const bucketOptions = computed(() => buckets.value.map((b) => ({ value: b, label: BUCKET_LABEL[b] || b })));

// Credit is the only choice when editing: the expense is unposted and the
// dialog is here to change its details, not its method.
const formMethodOptions = computed(() =>
    form.value.editId
        ? [{ value: 'credit', label: METHOD_LABEL.credit }]
        : ['cash', 'bank', 'cheque', 'other', 'credit'].map((m) => ({ value: m, label: METHOD_LABEL[m] })),
);

const payMethodOptions = computed(() => ['cash', 'bank', 'cheque'].map((m) => ({ value: m, label: METHOD_LABEL[m] })));

onMounted(async () => {
    const cats = await AccountingApi.categories();
    categories.value = cats.data;
    buckets.value = cats.meta?.buckets ?? [];
    await load();
});

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const params = {
            q: filters.value.q || undefined,
            expense_category_id: filters.value.expense_category_id || undefined,
            payment_method: filters.value.payment_method || undefined,
            from: filters.value.from || undefined,
            to: filters.value.to || undefined,
        };
        const res = await AccountingApi.expenses(params);
        rows.value = res.data;
        meta.value = res.meta ?? {};
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load expenses.';
    } finally {
        loading.value = false;
    }
}

/* ---- Record / edit expense --------------------------------------------- */

const form = ref({ open: false, editId: null, data: {} });

function blankData() {
    return {
        expense_category_id: categories.value[0]?.id ?? '',
        business_date: localToday(),
        amount_rs: 0,
        paid_to: '',
        payment_method: 'cash',
        reference: '',
        description: '',
        from_drawer: false,
    };
}

function openForm() {
    dialogError.value = '';
    form.value = { open: true, editId: null, data: blankData() };
}

/** Only unpaid (credit) expenses are editable — paid ones are locked. */
function openEdit(expense) {
    dialogError.value = '';
    form.value = {
        open: true,
        editId: expense.id,
        data: {
            expense_category_id: expense.category_id ?? '',
            business_date: expense.business_date,
            amount_rs: expense.amount / 100,
            paid_to: expense.paid_to ?? '',
            payment_method: 'credit',
            reference: expense.reference ?? '',
            description: expense.description ?? '',
            from_drawer: false,
        },
    };
}

async function save() {
    busy.value = true;
    dialogError.value = '';
    const d = form.value.data;
    const payload = {
        expense_category_id: d.expense_category_id || null,
        business_date: d.business_date,
        amount: Math.round(Number(d.amount_rs || 0) * 100),
        paid_to: d.paid_to || null,
        payment_method: d.payment_method,
        reference: d.reference || null,
        description: d.description || null,
        from_drawer: !!d.from_drawer,
    };
    try {
        if (form.value.editId) {
            await AccountingApi.updateExpense(form.value.editId, {
                expense_category_id: payload.expense_category_id,
                business_date: payload.business_date,
                amount: payload.amount,
                paid_to: payload.paid_to,
                reference: payload.reference,
                description: payload.description,
            });
        } else {
            await AccountingApi.createExpense(payload);
        }
        form.value.open = false;
        await load();
    } catch (e) {
        dialogError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not save the expense.';
    } finally {
        busy.value = false;
    }
}

/* ---- Pay an unpaid (credit) expense ------------------------------------ */

const pay = ref({ open: false, target: null, data: {} });

function openPay(expense) {
    dialogError.value = '';
    pay.value = { open: true, target: expense, key: newPaymentKey(), data: { payment_method: 'cash', from_drawer: false } };
}

function newPaymentKey() {
    return globalThis.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

async function submitPay() {
    if (!pay.value.target) return;
    busy.value = true;
    dialogError.value = '';
    try {
        await AccountingApi.payExpense(pay.value.target.id, {
            payment_method: pay.value.data.payment_method,
            from_drawer: !!pay.value.data.from_drawer,
        }, { toast: false, headers: { 'Idempotency-Key': pay.value.key } });
        pay.value.open = false;
        await load();
    } catch (e) {
        dialogError.value = e.response?.data?.message || 'Could not pay the expense.';
    } finally {
        busy.value = false;
    }
}

/* ---- Delete an unpaid (credit) expense --------------------------------- */

const deleting = ref(null);

async function confirmDelete() {
    if (!deleting.value) return;
    busy.value = true;
    dialogError.value = '';
    try {
        await AccountingApi.deleteExpense(deleting.value.id);
        deleting.value = null;
        await load();
    } catch (e) {
        dialogError.value = e.response?.data?.message || 'Could not delete the expense.';
    } finally {
        busy.value = false;
    }
}

/* ---- Categories --------------------------------------------------------- */

const categoryForm = ref({ open: false, data: {} });

function openCategory() {
    dialogError.value = '';
    categoryForm.value = { open: true, data: { name: '', bucket: 'operating', is_active: true } };
}

async function saveCategory() {
    busy.value = true;
    dialogError.value = '';
    try {
        await AccountingApi.createCategory(categoryForm.value.data);
        categoryForm.value.open = false;
        const cats = await AccountingApi.categories();
        categories.value = cats.data;
    } catch (e) {
        dialogError.value = e.response?.data?.message || 'Could not save the category.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Expenses</h1>
                <p v-if="meta.branch" class="text-xs font-medium text-primary">Branch context: {{ meta.branch.name }}</p>
                <p class="text-sm text-muted-foreground">
                    Money out that is not stock or payroll — credit expenses stay unpaid until you settle them
                </p>
            </div>
            <div class="flex gap-2">
                <button class="btn-outline" @click="openCategory"><Plus class="size-4" /> Category</button>
                <button class="btn-primary" @click="openForm"><Plus class="size-4" /> New expense</button>
            </div>
        </div>

        <KpiGrid v-if="meta.total !== undefined" :cols="4">
            <KpiCard label="Total spent" :value="meta.total" money tone="danger" :icon="Wallet" :sub="`${meta.count} expenses in range`" />
            <KpiCard label="Entries" :value="meta.count" tone="info" :icon="ReceiptText" sub="in the selected range" />
            <KpiCard label="Average" :value="meta.average" money tone="warning" :icon="TrendingDown" sub="per expense" />
            <KpiCard label="Largest" :value="meta.largest" money tone="primary" :icon="Flame" sub="single biggest expense" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="expenses"
            empty="No expenses match these filters — try widening the date range."
        >
            <template #cell-number="{ row: e }">
                <div class="font-medium text-foreground">{{ e.number }}</div>
                <div v-if="e.reference" class="text-xs text-muted-foreground">{{ e.reference }}</div>
            </template>

            <template #cell-branch="{ row: e }">
                <span class="text-sm">{{ e.branch || 'Shared / legacy' }}</span>
            </template>

            <template #cell-category="{ row: e }">
                <div class="flex items-center gap-2">
                    <span class="size-2 shrink-0 rounded-full" :class="BUCKET_DOT[e.bucket] || BUCKET_DOT.other"></span>
                    <span>{{ e.category || 'Uncategorised' }}</span>
                </div>
            </template>

            <template #cell-paid_to="{ row: e }">
                <div>{{ e.paid_to || '—' }}</div>
                <div class="max-w-64 truncate text-xs text-muted-foreground" :title="e.description || ''">
                    {{ e.description || '' }}
                </div>
            </template>

            <template #cell-payment_method="{ row: e }">
                <span class="badge" :class="METHOD_BADGE[e.payment_method] || 'badge-outline'">
                    {{ METHOD_LABEL[e.payment_method] || e.payment_method }}
                </span>
                <span v-if="e.from_drawer" class="ml-1 text-xs text-muted-foreground">from drawer</span>
                <button v-if="e.status === 'unpaid'" class="ml-1.5 inline-flex items-center gap-0.5 align-middle text-xs font-medium text-accent hover:underline" @click="openPay(e)">
                    <BadgeCheck class="size-3" /> Pay now
                </button>
            </template>

            <template #cell-amount="{ row: e }">
                <span class="font-semibold tabular-nums">{{ format(e.amount) }}</span>
            </template>

            <!-- Unpaid = editable draft; paid = locked forever. -->
            <template #actions="{ row: e }">
                <div v-if="e.status === 'unpaid'" class="flex justify-end gap-1">
                    <button class="btn-ghost !h-7 !w-7 !px-0" title="Edit expense" @click="openEdit(e)">
                        <Pencil class="size-3.5" />
                    </button>
                    <button class="btn-ghost !h-7 !w-7 !px-0 text-destructive hover:text-destructive" title="Delete expense" @click="deleting = e">
                        <Trash2 class="size-3.5" />
                    </button>
                </div>
                <span v-else class="inline-flex items-center gap-1 text-xs text-muted-foreground">
                    <Clock3 class="size-3" /> Locked
                </span>
            </template>

            <template #footer="{ rows }">
                <tr>
                    <td colspan="7" class="text-right text-muted-foreground">
                        {{ rows.length }} expense{{ rows.length === 1 ? '' : 's' }}
                    </td>
                    <td class="text-right font-semibold tabular-nums">{{ format(rows.reduce((s, e) => s + e.amount, 0)) }}</td>
                </tr>
            </template>
        </DataTable>

        <!-- Record / edit expense -->
        <teleport to="body">
            <div v-if="form.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="form.open = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto">
                    <div class="flex items-start justify-between">
                        <div>
                            <h2 class="text-lg font-semibold text-foreground">{{ form.editId ? 'Edit unpaid expense' : 'New expense' }}</h2>
                            <p v-if="!form.editId" class="mt-0.5 text-sm text-muted-foreground">
                                Paid expenses post to the ledger immediately — credit ones stay unpaid until you settle them
                            </p>
                            <p v-else class="mt-0.5 text-sm text-muted-foreground">
                                This credit expense has not been posted yet, so you can change it freely
                            </p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="form.open = false"><X class="size-4" /></button>
                    </div>
                    <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <label class="label">Category</label>
                            <SearchableSelect
                                v-model="form.data.expense_category_id"
                                :options="categoryOptions"
                                any-label="Uncategorised"
                                placeholder="Uncategorised"
                            />
                        </div>
                        <div><label class="label">Date</label><DatePicker v-model="form.data.business_date" /></div>
                        <div><label class="label">Amount (Rs)</label><NumberInput v-model="form.data.amount_rs" step="0.01" min="0" /></div>
                        <div><label class="label">Paid to</label><input v-model="form.data.paid_to" class="input" /></div>
                        <div>
                            <label class="label">Payment</label>
                            <SearchableSelect
                                v-model="form.data.payment_method"
                                :options="formMethodOptions"
                                :clearable="false"
                                :disabled="!!form.editId"
                            />
                            <p v-if="form.editId" class="mt-1 text-xs text-muted-foreground">Settle this expense with Pay now — it posts to the ledger then</p>
                        </div>
                        <div class="sm:col-span-2"><label class="label">Reference</label><input v-model="form.data.reference" class="input" placeholder="Optional — receipt or bill number" /></div>
                        <div class="sm:col-span-2"><label class="label">Description</label><input v-model="form.data.description" class="input" /></div>
                        <label v-if="form.data.payment_method === 'cash' && !form.editId" class="sm:col-span-2 flex items-center gap-2 text-sm">
                            <input v-model="form.data.from_drawer" type="checkbox" class="size-4 rounded border-input" />
                            Take it out of the open cash drawer
                        </label>
                        <p v-if="form.data.payment_method === 'credit'" class="sm:col-span-2 rounded-lg border border-amber-300/40 bg-amber-500/10 px-3 py-2 text-xs text-amber-700">
                            Recorded as an unpaid credit expense — no money moves and nothing is posted until you click Pay now.
                        </p>
                    </div>
                    <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="form.open = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !form.data.amount_rs" @click="save">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> {{ busy ? 'Saving…' : form.editId ? 'Save changes' : 'Save expense' }}
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Pay an unpaid expense -->
        <teleport to="body">
            <div v-if="pay.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="pay.open = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Pay expense {{ pay.target?.number }}</h2>
                    <p class="mt-0.5 text-sm text-muted-foreground">
                        {{ pay.target?.paid_to || pay.target?.category || 'Expense' }} · {{ format(pay.target?.amount || 0) }} — posts to the ledger now
                    </p>
                    <div class="mt-4 space-y-3">
                        <div>
                            <label class="label">Pay with</label>
                            <SearchableSelect
                                v-model="pay.data.payment_method"
                                :options="payMethodOptions"
                                :clearable="false"
                            />
                        </div>
                        <label v-if="pay.data.payment_method === 'cash'" class="flex items-center gap-2 text-sm">
                            <input v-model="pay.data.from_drawer" type="checkbox" class="size-4 rounded border-input" />
                            Take it out of the open cash drawer
                        </label>
                    </div>
                    <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="pay.open = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy" @click="submitPay">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> {{ busy ? 'Paying…' : 'Pay now' }}
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Delete an unpaid expense -->
        <teleport to="body">
            <div v-if="deleting" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="deleting = null"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Delete unpaid expense?</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{ deleting.number }} · {{ format(deleting.amount) }} ({{ deleting.paid_to || deleting.category || 'Uncategorised' }}).
                        It was never posted, so there is nothing to reverse.
                    </p>
                    <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="deleting = null">Cancel</button>
                        <button class="btn-destructive" :disabled="busy" @click="confirmDelete">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> Delete
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Category -->
        <teleport to="body">
            <div v-if="categoryForm.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="categoryForm.open = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">New expense category</h2>
                    <div class="mt-4 space-y-3">
                        <div><label class="label">Name</label><input v-model="categoryForm.data.name" class="input" placeholder="Electricity" /></div>
                        <div>
                            <label class="label">P&amp;L bucket</label>
                            <SearchableSelect
                                v-model="categoryForm.data.bucket"
                                :options="bucketOptions"
                                :clearable="false"
                            />
                        </div>
                    </div>
                    <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="categoryForm.open = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !categoryForm.data.name" @click="saveCategory">Save</button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
