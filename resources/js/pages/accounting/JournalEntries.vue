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
import RowActions from '@/components/RowActions.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import DatePicker from '@/components/DatePicker.vue';
import {
    Plus, X, Loader2, Eye, FileText, Undo2, CheckCircle2,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * The journal — every double-entry posting, newest first.
 *
 * Rows sharing a `reference` are the two (or more) sides of one balanced
 * posting, so the list groups them into a single "entry" row: entry #, date,
 * description, **type** (Sale, Purchase, Expense… — what produced the posting)
 * and status. The detail popup shows the entry's facts and its lines, and
 * offers **Reverse** for manual entries, which writes the mirror image of the
 * posting rather than editing anything: the journal is append-only.
 */
const { format } = useMoney();

const monthStart = () => {
    return localMonthStart();
};

const today = () => localToday();

const filters = ref({ q: '', type: '', status: '', from: monthStart(), to: today() });

/** Server-declared type labels; the fallbacks keep the screen honest offline. */
const entryTypes = ref({});
const statuses = ref({ posted: 'Posted', reversed: 'Reversed' });
// Only these can be hand-posted — every other type names a document.
const manualTypes = ref(['general', 'adjustment']);
// Manual postings plus owner investments/withdrawals, which have no source
// document of their own to be corrected from.
const reversibleTypes = ref(['general', 'adjustment', 'investment', 'withdrawal']);

const TYPE_PILL = {
    general: 'bg-muted text-muted-foreground',
    sales: 'bg-sky-100 text-sky-700',
    purchase: 'bg-indigo-100 text-indigo-700',
    purchase_return: 'bg-orange-100 text-orange-700',
    payment: 'bg-emerald-100 text-emerald-700',
    receipt: 'bg-teal-100 text-teal-700',
    expense: 'bg-amber-100 text-amber-700',
    payroll: 'bg-cyan-100 text-cyan-700',
    inventory: 'bg-lime-100 text-lime-700',
    adjustment: 'bg-yellow-100 text-yellow-700',
    opening: 'bg-violet-100 text-violet-700',
    closing: 'bg-slate-100 text-slate-700',
    investment: 'bg-blue-100 text-blue-700',
    withdrawal: 'bg-fuchsia-100 text-fuchsia-700',
    reversal: 'bg-rose-100 text-rose-700',
};

function typeLabel(type) {
    return entryTypes.value[type] || type || 'General';
}

const fields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Reference, description, account…' },
    {
        key: 'type',
        type: 'select',
        label: 'Type',
        any: 'All types',
        options: Object.entries(entryTypes.value).map(([value, label]) => ({ value, label })),
    },
    {
        key: 'status',
        type: 'select',
        label: 'Status',
        any: 'All statuses',
        options: Object.entries(statuses.value).map(([value, label]) => ({ value, label })),
    },
    { key: 'from', type: 'date', label: 'From' },
    { key: 'to', type: 'date', label: 'To' },
]);

/** What produced a posting, when it came from a document rather than a person. */
const SOURCE_LABEL = {
    GoodsReceipt: 'Delivery',
    PurchaseReturn: 'Return',
    SupplierPayment: 'Supplier payment',
    PayrollRun: 'Payroll',
    Expense: 'Expense',
    Supplier: 'Supplier opening balance',
    OpeningBalanceEntry: 'Opening balance worksheet',
    Order: 'Order',
};

function sourceLabel(source, entryType) {
    if (!source) return ['investment', 'withdrawal'].includes(entryType) ? 'Capital page' : 'Manual';
    return SOURCE_LABEL[source] || source;
}

const rows = ref([]); // flat journal lines
const meta = ref({});
const kpis = ref(null);
const accounts = ref([]); // loaded lazily for the post screen
const loading = ref(true);
const error = autoHideRef('');

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await AccountingApi.journal({
            from: filters.value.from || undefined,
            to: filters.value.to || undefined,
            type: filters.value.type || undefined,
            status: filters.value.status || undefined,
        });
        rows.value = res.data;
        meta.value = res.meta ?? {};
        kpis.value = res.meta?.kpis ?? null;
        entryTypes.value = res.meta?.entry_types ?? entryTypes.value;
        statuses.value = res.meta?.statuses ?? statuses.value;
        manualTypes.value = res.meta?.manual_types ?? manualTypes.value;
        reversibleTypes.value = res.meta?.reversible_types ?? reversibleTypes.value;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the journal.';
    } finally {
        loading.value = false;
    }
}

/* ---- Group the lines into balanced entries ----------------------------- */

const groups = computed(() => {
    const byReference = new Map();

    for (const e of rows.value) {
        let g = byReference.get(e.reference);
        if (!g) {
            g = {
                reference: e.reference,
                business_date: e.business_date,
                branch_id: e.branch_id || null,
                branch: e.branch || null,
                description: e.description || null,
                source: e.source_type || null,
                source_id: e.source_id || null,
                entry_type: e.entry_type || 'general',
                status: e.status || 'posted',
                reversal_of: e.reversal_of || null,
                reversed_at: e.reversed_at || null,
                debit: 0,
                credit: 0,
                lines: [],
            };
            byReference.set(e.reference, g);
        }
        g.debit += e.debit;
        g.credit += e.credit;
        g.lines.push(e);
        if (!g.description && e.description) g.description = e.description;
        if (!g.source && e.source_type) {
            g.source = e.source_type;
            g.source_id = e.source_id || null;
        }
        if (!g.branch && e.branch) {
            g.branch = e.branch;
            g.branch_id = e.branch_id || null;
        }
    }

    return [...byReference.values()];
});

const visibleGroups = computed(() => {
    const q = filters.value.q.trim().toLowerCase();
    if (!q) return groups.value;

    return groups.value.filter((g) => {
        const haystack = [
            g.reference,
            g.business_date,
            g.description,
            typeLabel(g.entry_type),
            sourceLabel(g.source, g.entry_type),
            ...g.lines.flatMap((l) => [l.account, l.account_code, l.description]),
        ].filter(Boolean).join(' ').toLowerCase();

        return haystack.includes(q);
    });
});

const columns = [
    { key: 'reference', label: 'Entry #', width: 'w-36', sortable: true },
    { key: 'business_date', label: 'Date', width: 'w-24', sortable: true },
    { key: 'branch', label: 'Branch', width: 'w-24', sortable: true },
    { key: 'description', label: 'Description', width: 'w-80' },
    { key: 'entry_type', label: 'Type', width: 'w-36', sortable: true },
    { key: 'debit', label: 'Debit', align: 'right', width: 'w-36', numeric: true, sortable: true },
    { key: 'credit', label: 'Credit', align: 'right', width: 'w-36', numeric: true, sortable: true },
    { key: 'status', label: 'Status', width: 'w-24', sortable: true },
];

/* ---- New entry (manual posting) ---------------------------------------- */

const post = ref({ open: false, business_date: '', entry_type: 'general', description: '', rows: [], busy: false, error: '' });

// The type options a person may choose — the server says which those are.
const manualTypeOptions = computed(() =>
    manualTypes.value.map((value) => ({ value, label: typeLabel(value) })),
);

async function loadAccounts() {
    if (accounts.value.length) return;
    const res = await AccountingApi.accounts();
    // Only leaf accounts can carry a posting.
    accounts.value = res.data.filter((a) => !a.is_header);
}

// Searchable options: code · name, keyed on the code the posting sends.
const accountOptions = computed(() =>
    accounts.value.map((a) => ({ value: a.code, label: `${a.code} · ${a.name}` })),
);

function openPost() {
    loadAccounts().catch(() => {});
    post.value = {
        open: true,
        business_date: today(),
        entry_type: 'general',
        description: '',
        rows: [
            { account_code: '', debit_rs: 0, credit_rs: 0, description: '' },
            { account_code: '', debit_rs: 0, credit_rs: 0, description: '' },
        ],
        busy: false,
        error: '',
    };
}

function addRow() {
    post.value.rows.push({ account_code: '', debit_rs: 0, credit_rs: 0, description: '' });
}

function removeRow(i) {
    if (post.value.rows.length > 1) post.value.rows.splice(i, 1);
}

// A posting must balance before it is worth sending.
function totals() {
    const debit = post.value.rows.reduce((s, r) => s + Math.round(Number(r.debit_rs || 0) * 100), 0);
    const credit = post.value.rows.reduce((s, r) => s + Math.round(Number(r.credit_rs || 0) * 100), 0);

    return { debit, credit, balanced: debit === credit && debit > 0 };
}

// An account on both sides moves nothing; the server refuses it too.
function bothSides() {
    const debited = new Set(post.value.rows.filter((r) => r.account_code && Number(r.debit_rs) > 0).map((r) => r.account_code));
    return post.value.rows.find((r) => r.account_code && Number(r.credit_rs) > 0 && debited.has(r.account_code))?.account_code || '';
}

async function savePost() {
    post.value.busy = true;
    post.value.error = '';
    try {
        await AccountingApi.postJournal({
            business_date: post.value.business_date,
            entry_type: post.value.entry_type,
            description: post.value.description || null,
            rows: post.value.rows
                .filter((r) => r.account_code)
                .map((r) => ({
                    account_code: r.account_code,
                    debit: Math.round(Number(r.debit_rs || 0) * 100),
                    credit: Math.round(Number(r.credit_rs || 0) * 100),
                    description: r.description || null,
                })),
        });
        post.value.open = false;
        await load();
    } catch (e) {
        post.value.error = Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || 'Could not post that entry.';
    } finally {
        post.value.busy = false;
    }
}

/* ---- Entry detail popup ------------------------------------------------ */

const viewing = ref(null);
const detailLines = ref([]);
const detailMeta = ref({});
const detailLoading = ref(false);
const detailError = autoHideRef('');

async function openShow(g) {
    viewing.value = {
        reference: g.reference,
        business_date: g.business_date,
        source: g.source,
        source_id: g.source_id,
        branch_id: g.branch_id,
        branch: g.branch,
        description: g.description,
        entry_type: g.entry_type,
        status: g.status,
        reversal_of: g.reversal_of,
        reversed_at: g.reversed_at,
    };
    detailLines.value = [];
    detailMeta.value = {};
    detailLoading.value = true;
    detailError.value = '';
    try {
        const res = await AccountingApi.journal({ reference: g.reference });
        detailLines.value = res.data;
        detailMeta.value = res.meta ?? {};
        // The list is a snapshot; the entry itself is the truth about status.
        if (res.data.length) {
            viewing.value.status = res.data[0].status;
            viewing.value.reversed_at = res.data[0].reversed_at;
            viewing.value.entry_type = res.data[0].entry_type;
        }
    } catch (e) {
        detailError.value = e.response?.data?.message || 'Could not load that entry.';
    } finally {
        detailLoading.value = false;
    }
}

function closeShow() {
    viewing.value = null;
    detailLines.value = [];
    detailMeta.value = {};
}

const detailDebit = computed(() => detailLines.value.reduce((s, e) => s + e.debit, 0));
const detailCredit = computed(() => detailLines.value.reduce((s, e) => s + e.credit, 0));

/* ---- Reverse an entry --------------------------------------------------- */

/**
 * Reversing writes a NEW posting with the sides swapped and marks this one
 * reversed — nothing is edited or deleted, because the journal is append-only.
 * Only manual General/Adjustment entries can be reversed from this screen;
 * source documents own their system postings.
 */
const reverse = ref({ open: false, target: null, business_date: '', description: '', busy: false, error: '' });

// Where each kind of posting is corrected (ACC-010).
const SOURCE_ROUTES = {
    Order: (id) => (id ? { name: 'pos.sales.show', params: { id } } : { name: 'pos.history' }),
    Invoice: () => ({ name: 'pos.history' }),
    GoodsReceipt: () => ({ name: 'purchasing.receipts' }),
    PurchaseReturn: () => ({ name: 'purchasing.returns' }),
    SupplierPayment: () => ({ name: 'purchasing.payments' }),
    Supplier: (id) => (id ? { name: 'purchasing.suppliers.show', params: { id } } : null),
    OpeningBalanceEntry: () => ({ name: 'accounting.capital' }),
    PayrollRun: (id) => (id ? { name: 'hr.payroll.run', params: { id } } : { name: 'hr.payroll' }),
    Expense: () => ({ name: 'accounting.expenses' }),
    StockMovement: () => ({ name: 'inventory.movements' }),
    Wastage: () => ({ name: 'inventory.movements' }),
    StockCount: () => ({ name: 'inventory.counts' }),
    Advance: () => ({ name: 'hr.advances' }),
    CustomerPayment: () => ({ name: 'customers.index' }),
    RegisterSession: () => ({ name: 'pos.session' }),
    CashMovement: () => ({ name: 'pos.session' }),
};

function sourceLink(g) {
    return g?.source ? SOURCE_ROUTES[g.source]?.(g.source_id) ?? null : null;
}

function canReverse(g) {
    return g.status !== 'reversed'
        && reversibleTypes.value.includes(g.entry_type)
        && !g.source;
}

function openReverse(g) {
    reverse.value = {
        open: true,
        target: g,
        business_date: today(),
        description: `Reversal of ${g.reference}`,
        busy: false,
        error: '',
    };
}

async function submitReverse() {
    reverse.value.busy = true;
    reverse.value.error = '';
    try {
        await AccountingApi.reverseJournal(reverse.value.target.reference, {
            business_date: reverse.value.business_date || undefined,
            description: reverse.value.description || undefined,
        });
        reverse.value.open = false;
        closeShow();
        await load();
    } catch (e) {
        reverse.value.error = e.response?.data?.message || 'Could not reverse that entry.';
    } finally {
        reverse.value.busy = false;
    }
}
// Journal entry lines: the post form and the entry detail (shared DataTable).
const postColumns = [
    { key: 'account_code', label: 'Account', width: 'w-64', cellClass: 'align-top' },
    { key: 'description', label: 'Description', cellClass: 'align-top' },
    { key: 'debit_rs', label: 'Debit (Rs)', align: 'left', width: 'w-32', cellClass: 'align-top' },
    { key: 'credit_rs', label: 'Credit (Rs)', align: 'left', width: 'w-32', cellClass: 'align-top' },
];
const detailColumns = [
    { key: 'account', label: 'Account' },
    { key: 'description', label: 'Description' },
    { key: 'debit', label: 'Debit', numeric: true },
    { key: 'credit', label: 'Credit', numeric: true },
];

</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Journal entries</h1>
                <p v-if="meta.branch" class="text-xs font-medium text-primary">Branch context: {{ meta.branch.name }}</p>
                <p class="text-sm text-muted-foreground">
                    Every posting is live the moment it is saved — a mistake is undone with Reverse, never an edit
                </p>
            </div>
            <button class="btn-primary" @click="openPost"><Plus class="size-4" /> New entry</button>
        </div>

        <KpiGrid v-if="kpis" :cols="3">
            <KpiCard
                label="Total Entries"
                :value="kpis.total_entries"
                tone="info"
                :icon="FileText"
                sub="in the selected range"
            />
            <KpiCard
                label="Posted"
                :value="kpis.posted"
                tone="success"
                :icon="CheckCircle2"
                sub="live in the ledger"
            />
            <KpiCard
                label="Reversed"
                :value="kpis.reversed"
                tone="warning"
                :icon="Undo2"
                sub="undone by a mirror entry"
            />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="columns"
            :rows="visibleGroups"
            :loading="loading"
            actions
            item-label="entries"
            empty="No journal entries in this range."
            :on-row-click="openShow"
        >
            <template #cell-reference="{ row: g }">
                <code class="whitespace-nowrap rounded bg-muted px-1.5 py-0.5 text-xs">{{ g.reference }}</code>
            </template>

            <template #cell-description="{ row: g }">
                <div class="truncate">{{ g.description || '—' }}</div>
                <div class="text-xs text-muted-foreground">
                    {{ sourceLabel(g.source, g.entry_type) }} · {{ g.lines.length }} lines
                </div>
            </template>

            <template #cell-branch="{ row: g }">
                <span class="text-sm">{{ g.branch || 'Shared / legacy' }}</span>
            </template>

            <template #cell-entry_type="{ row: g }">
                <span
                    class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="TYPE_PILL[g.entry_type] || 'bg-muted text-muted-foreground'"
                >
                    {{ typeLabel(g.entry_type) }}
                </span>
            </template>

            <template #cell-debit="{ row: g }">
                <span class="whitespace-nowrap tabular-nums">{{ g.debit ? format(g.debit) : '—' }}</span>
            </template>

            <template #cell-credit="{ row: g }">
                <span class="whitespace-nowrap tabular-nums">{{ g.credit ? format(g.credit) : '—' }}</span>
            </template>

            <template #cell-status="{ row: g }">
                <span class="badge whitespace-nowrap" :class="g.status === 'reversed' ? 'badge-danger' : 'badge-success'">
                    {{ statuses[g.status] || 'Posted' }}
                </span>
            </template>

            <template #actions="{ row: g }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openShow(g)">
                            <Eye class="size-4" /> View
                        </button>
                        <button
                            v-if="canReverse(g)"
                            class="menu-item text-destructive"
                            @click="close(); openReverse(g)"
                        >
                            <Undo2 class="size-4" /> Reverse
                        </button>
                    </template>
                </RowActions>
            </template>

            <template #footer="{ rows }">
                <tr>
                    <td colspan="5" class="text-right text-muted-foreground">Totals</td>
                    <td class="whitespace-nowrap text-right tabular-nums">{{ format(rows.reduce((s, g) => s + g.debit, 0)) }}</td>
                    <td class="whitespace-nowrap text-right tabular-nums">{{ format(rows.reduce((s, g) => s + g.credit, 0)) }}</td>
                    <td colspan="2" class="text-right">
                        <span class="badge" :class="meta.balanced ? 'badge-success' : 'badge-outline text-destructive'">
                            {{ meta.balanced ? 'Balanced' : 'Out of balance' }}
                        </span>
                    </td>
                </tr>
            </template>
        </DataTable>

        <!-- New journal entry -->
        <teleport to="body">
            <div v-if="post.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="post.open = false"></div>
                <div class="card relative z-10 flex max-h-[calc(100svh-2rem)] sm:max-h-[85vh] w-full max-w-3xl flex-col">
                    <div class="flex items-start justify-between">
                        <div>
                            <h2 class="text-lg font-semibold text-foreground">Journal entry</h2>
                            <p class="mt-0.5 text-sm text-muted-foreground">Debits must equal credits — it is posted immediately.</p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="post.open = false"><X class="size-4" /></button>
                    </div>

                    <p v-if="post.error" class="mt-3 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">{{ post.error }}</p>

                    <div class="mt-4 grid gap-3 sm:grid-cols-3">
                        <div>
                            <label class="label">Business date</label>
                            <DatePicker v-model="post.business_date" :max="today()" />
                        </div>
                        <div>
                            <label class="label">Entry type</label>
                            <SearchableSelect
                                v-model="post.entry_type"
                                :options="manualTypeOptions"
                                :clearable="false"
                                :search-after="99"
                            />
                        </div>
                        <div>
                            <label class="label">Description</label>
                            <input v-model="post.description" class="input !h-9" placeholder="What this entry is for" />
                        </div>
                    </div>

                    <div class="mt-4 min-h-0 flex-1 overflow-y-auto">
                        <DataTable :columns="postColumns" :rows="post.rows" :page-size="0" max-height="" actions item-label="lines">
                            <template #cell-account_code="{ row: r }">
                                <SearchableSelect
                                    v-model="r.account_code"
                                    :options="accountOptions"
                                    placeholder="Search account…"
                                    :clearable="false"
                                />
                            </template>
                            <template #cell-description="{ row: r }"><input v-model="r.description" class="input !h-8" /></template>
                            <template #cell-debit_rs="{ row: r }"><NumberInput v-model="r.debit_rs" step="0.1" min="0" class="!h-8" align="left" /></template>
                            <template #cell-credit_rs="{ row: r }"><NumberInput v-model="r.credit_rs" step="0.1" min="0" class="!h-8" align="left" /></template>
                            <template #actions="{ row: r }">
                                <button class="btn-ghost !h-7 !w-7 !px-0" title="Remove line" @click="removeRow(post.rows.indexOf(r))"><X class="size-3.5" /></button>
                            </template>
                        </DataTable>
                        <button class="btn-outline !h-8 m-2" @click="addRow"><Plus class="size-4" /> Add row</button>
                    </div>

                    <div class="mt-4 flex flex-col gap-3 border-t pt-4 sm:flex-row sm:items-center sm:justify-between">
                        <span class="text-sm" :class="totals().balanced && !bothSides() ? 'text-emerald-600' : 'text-destructive'">
                            Debits {{ format(totals().debit) }} · Credits {{ format(totals().credit) }}
                            <template v-if="bothSides()">· account {{ bothSides() }} is on both sides — use two different accounts</template>
                            <template v-else>{{ totals().balanced ? '· balanced' : '· must balance' }}</template>
                        </span>
                        <div class="flex flex-wrap justify-end gap-2">
                            <button class="btn-ghost" @click="post.open = false">Cancel</button>
                            <button
                                class="btn-primary"
                                :disabled="post.busy || !totals().balanced || !!bothSides()"
                                :title="bothSides() ? `Account ${bothSides()} is on both sides` : (!totals().balanced ? 'Debits and credits must be equal' : '')"
                                @click="savePost"
                            >
                                <Loader2 v-if="post.busy" class="size-4 animate-spin" /> Post
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Entry detail: facts, then lines, then the reversal trail. -->
        <teleport to="body">
            <div v-if="viewing" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="closeShow"></div>
                <div class="card relative z-10 flex sm:max-h-[90vh] w-full max-w-4xl flex-col sm:overflow-y-auto">
                    <div class="flex items-start justify-between gap-4 border-b pb-4">
                        <div class="flex min-w-0 flex-wrap items-center gap-3">
                            <code class="rounded bg-muted px-2 py-1 text-xs">{{ viewing.reference }}</code>
                            <span
                                class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium"
                                :class="TYPE_PILL[viewing.entry_type] || 'bg-muted text-muted-foreground'"
                            >
                                {{ typeLabel(viewing.entry_type) }}
                            </span>
                            <span class="badge text-xs" :class="viewing.status === 'reversed' ? 'badge-danger' : 'badge-success'">
                                {{ statuses[viewing.status] || 'Posted' }}
                            </span>
                        </div>
                        <div class="flex shrink-0 items-center gap-2">
                            <button
                                v-if="canReverse(viewing)"
                                class="btn-outline !h-8 text-destructive"
                                @click="openReverse(viewing)"
                            >
                                <Undo2 class="size-4" /> Reverse
                            </button>
                            <button class="btn-ghost !h-8 !w-8 !px-0" @click="closeShow"><X class="size-4" /></button>
                        </div>
                    </div>

                    <p v-if="detailError" class="mt-3 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">{{ detailError }}</p>

                    <div v-if="detailLoading" class="flex items-center gap-2 py-10 text-sm text-muted-foreground">
                        <Loader2 class="size-4 animate-spin" /> Loading this entry…
                    </div>

                    <div v-else class="mt-5 grid gap-5 lg:grid-cols-3">
                        <!-- Entry facts + lines -->
                        <div class="space-y-5 lg:col-span-2">
                            <div class="card p-5">
                                <h3 class="text-sm font-semibold uppercase tracking-wide text-muted-foreground">Entry details</h3>
                                <dl class="mt-4 grid gap-x-6 gap-y-4 sm:grid-cols-2">
                                    <div>
                                        <dt class="text-xs font-medium text-muted-foreground">Entry number</dt>
                                        <dd class="mt-1"><code class="rounded bg-muted px-2 py-1 text-sm">{{ viewing.reference }}</code></dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs font-medium text-muted-foreground">Date</dt>
                                        <dd class="mt-1 font-medium">{{ viewing.business_date }}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs font-medium text-muted-foreground">Branch</dt>
                                        <dd class="mt-1 font-medium">{{ viewing.branch || 'Shared / legacy' }}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs font-medium text-muted-foreground">Type</dt>
                                        <dd class="mt-1">{{ typeLabel(viewing.entry_type) }}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs font-medium text-muted-foreground">Source</dt>
                                        <dd class="mt-1">{{ sourceLabel(viewing.source, viewing.entry_type) }}</dd>
                                    </div>
                                    <div v-if="viewing.status !== 'reversed' && !canReverse(viewing)" class="sm:col-span-2 rounded-lg border bg-muted/40 px-3 py-2 text-sm text-muted-foreground">
                                        Posted automatically. To correct it, change or cancel the {{ sourceLabel(viewing.source, viewing.entry_type).toLowerCase() }} it came from.
                                        <router-link v-if="sourceLink(viewing)" :to="sourceLink(viewing)" class="font-medium text-primary hover:underline">Open it</router-link>
                                    </div>
                                    <div>
                                        <dt class="text-xs font-medium text-muted-foreground">Lines</dt>
                                        <dd class="mt-1">{{ detailLines.length }}</dd>
                                    </div>
                                    <div v-if="viewing.reversed_at">
                                        <dt class="text-xs font-medium text-muted-foreground">Reversed at</dt>
                                        <dd class="mt-1 text-destructive">{{ viewing.reversed_at }}</dd>
                                    </div>
                                    <div class="sm:col-span-2">
                                        <dt class="text-xs font-medium text-muted-foreground">Description</dt>
                                        <dd class="mt-1 text-muted-foreground">{{ viewing.description || '—' }}</dd>
                                    </div>
                                </dl>
                            </div>

                            <div class="card p-5">
                                <div class="flex items-center justify-between">
                                    <div>
                                        <h3 class="text-sm font-semibold uppercase tracking-wide text-muted-foreground">Journal lines</h3>
                                        <p class="mt-0.5 text-xs text-muted-foreground">Debit and credit entries</p>
                                    </div>
                                    <span class="badge" :class="detailMeta.balanced ? 'badge-success' : 'badge-outline text-destructive'">
                                        {{ detailMeta.balanced ? 'Balanced' : 'Out of balance' }}
                                    </span>
                                </div>
                                <DataTable class="mt-3" :columns="detailColumns" :rows="detailLines" :page-size="0" max-height="max-h-[24rem]" item-label="lines">
                                    <template #cell-account="{ row: e }"><span class="font-medium text-foreground">{{ e.account_code }} · {{ e.account }}</span></template>
                                    <template #cell-description="{ row: e }"><span class="text-muted-foreground">{{ e.description || '—' }}</span></template>
                                    <template #cell-debit="{ row: e }">{{ e.debit ? format(e.debit) : '—' }}</template>
                                    <template #cell-credit="{ row: e }">{{ e.credit ? format(e.credit) : '—' }}</template>
                                    <template #footer>
                                        <tr class="font-bold">
                                            <td colspan="2" class="text-right">Totals</td>
                                            <td class="text-right tabular-nums">{{ format(detailDebit) }}</td>
                                            <td class="text-right tabular-nums">{{ format(detailCredit) }}</td>
                                        </tr>
                                    </template>
                                </DataTable>
                            </div>
                        </div>

                        <!-- Summary -->
                        <div class="space-y-5">
                            <div class="card p-5">
                                <h3 class="text-sm font-semibold uppercase tracking-wide text-muted-foreground">Summary</h3>
                                <dl class="mt-4 space-y-3 text-sm">
                                    <div class="flex items-center justify-between gap-2">
                                        <dt class="text-muted-foreground">Status</dt>
                                        <dd>
                                            <span class="badge" :class="viewing.status === 'reversed' ? 'badge-danger' : 'badge-success'">
                                                {{ statuses[viewing.status] || 'Posted' }}
                                            </span>
                                        </dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-2">
                                        <dt class="text-muted-foreground">Total debit</dt>
                                        <dd class="font-medium tabular-nums">{{ format(detailDebit) }}</dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-2">
                                        <dt class="text-muted-foreground">Total credit</dt>
                                        <dd class="font-medium tabular-nums">{{ format(detailCredit) }}</dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-2">
                                        <dt class="text-muted-foreground">Lines</dt>
                                        <dd class="font-medium">{{ detailLines.length }}</dd>
                                    </div>
                                </dl>
                            </div>

                            <!-- The reversal trail: which entry undid this one,
                                 or which one this entry undoes. -->
                            <div v-if="viewing.reversal_of || viewing.status === 'reversed'" class="card p-5">
                                <h3 class="text-sm font-semibold uppercase tracking-wide text-muted-foreground">Reversal</h3>
                                <p v-if="viewing.reversal_of" class="mt-3 text-sm text-muted-foreground">
                                    This entry reverses
                                    <code class="rounded bg-muted px-1.5 py-0.5 text-xs">{{ viewing.reversal_of }}</code>
                                </p>
                                <p v-if="viewing.status === 'reversed'" class="mt-3 text-sm text-muted-foreground">
                                    Undone by a mirror posting — the figures below still stand as they were posted,
                                    and the reversal cancels them out in the statements.
                                </p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Reverse confirmation -->
        <teleport to="body">
            <div v-if="reverse.open" class="fixed inset-0 z-[60] flex items-center justify-center p-4">
                <div class="fixed inset-0 bg-black/50" @click="reverse.open = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Reverse {{ reverse.target?.reference }}?</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        This posts a new entry with the debits and credits swapped. The original stays in the
                        journal exactly as it was — nothing is edited or deleted.
                    </p>

                    <p v-if="reverse.error" class="mt-3 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">{{ reverse.error }}</p>

                    <div class="mt-4 space-y-3">
                        <div>
                            <label class="label">Reversal date</label>
                            <DatePicker v-model="reverse.business_date" :max="today()" />
                        </div>
                        <div>
                            <label class="label">Reason</label>
                            <input v-model="reverse.description" class="input" placeholder="Why this entry is being undone" />
                        </div>
                    </div>

                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="reverse.open = false">Cancel</button>
                        <button class="btn-destructive" :disabled="reverse.busy" @click="submitReverse">
                            <Loader2 v-if="reverse.busy" class="size-4 animate-spin" /> {{ reverse.busy ? 'Reversing…' : 'Reverse entry' }}
                        </button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
