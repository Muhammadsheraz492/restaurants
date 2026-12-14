<script setup>
import { useAuthStore } from '@/stores/auth';
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { PurchasingApi, RETURN_REASONS, RETURN_REASON_TONE, RETURN_STATUSES, RETURN_STATUS_TONE } from '@/lib/purchasing';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import FilterBar from '@/components/FilterBar.vue';
import DataTable from '@/components/DataTable.vue';
import MoneyDisplay from '@/components/MoneyDisplay.vue';
import RowActions from '@/components/RowActions.vue';
import { askConfirm } from '@/lib/confirm';
import { Plus, ScrollText, Undo2, PackageX, Receipt, Pencil, CheckCircle2, Trash2, Clock } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const auth = useAuthStore();

/**
 * Goods sent back to suppliers.
 *
 * The mirror of the deliveries list — but a return belongs to the SUPPLIER:
 * draft it against a supplier, then confirm to reverse the stock (at each
 * delivery's own cost) and bring their balance down. Drafts are still being
 * written; confirmed returns are history. Stock lost for our own reasons is
 * wastage, and lives on a different screen entirely.
 */

const router = useRouter();

const rows = ref([]);
const kpis = ref(null);
const suppliers = ref([]);
const loading = ref(true);
const error = autoHideRef('');
const note = ref('');
const detail = ref({ open: false, record: null, loading: false, busy: false });

const filters = ref({ q: '', supplier_id: '', reason: '', status: '', from: '', to: '' });

const fields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Return number or supplier…' },
    {
        key: 'supplier_id',
        type: 'select',
        label: 'Supplier',
        any: 'All suppliers',
        options: suppliers.value.map((s) => ({ value: s.id, label: s.name })),
    },
    {
        key: 'reason',
        type: 'select',
        label: 'Reason',
        any: 'Any reason',
        options: Object.entries(RETURN_REASONS).map(([value, label]) => ({ value, label })),
    },
    {
        key: 'status',
        type: 'select',
        label: 'Status',
        any: 'Any status',
        options: Object.entries(RETURN_STATUSES).map(([value, label]) => ({ value, label })),
    },
    { key: 'from', type: 'date', label: 'From' },
    { key: 'to', type: 'date', label: 'to' },
]);

const columns = [
    { key: 'number', label: 'Return', sortable: true },
    { key: 'supplier', label: 'Supplier', sortable: true },
    { key: 'branch', label: 'Branch', sortable: true },
    { key: 'items', label: 'Items', align: 'center' },
    { key: 'returned_at', label: 'Returned', muted: true, sortable: true },
    { key: 'reason', label: 'Reason' },
    { key: 'status', label: 'Status' },
    { key: 'total', label: 'Value', align: 'right', numeric: true, sortable: true },
];

const rs = (paisa) => 'Rs ' + (Number(paisa) / 100).toFixed(2);
const qty = (n) => Number(n).toLocaleString(undefined, { maximumFractionDigits: 4 });

onMounted(async () => {
    suppliers.value = await PurchasingApi.suppliers({ active_only: 1 });
    await load();
});

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await PurchasingApi.purchaseReturnsWithMeta(filters.value);
        rows.value = res.data;
        kpis.value = res.meta?.kpis ?? null;
    } finally {
        loading.value = false;
    }
}

async function openDetail(row) {
    detail.value = { open: true, record: null, loading: true, busy: false };
    try {
        detail.value.record = await PurchasingApi.purchaseReturn(row.id);
    } finally {
        detail.value.loading = false;
    }
}

function closeDetail() {
    if (detail.value.busy) return;
    detail.value.open = false;
}

function edit(row) {
    router.push({ name: 'purchasing.returns.create', query: { id: row.id } });
}

async function act(fn, row, message) {
    error.value = '';
    note.value = '';
    try {
        await fn(row.id);
        note.value = message;
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'That action could not be completed.';
    }
}

async function confirmReturn(row) {
    const ok = await askConfirm({
        title: `Confirm ${row.number}?`,
        message: `Stock leaves the shelf and ${row.supplier}'s balance comes down by ${rs(row.total)}.`,
        confirmLabel: 'Confirm return',
    });
    if (!ok) return;

    error.value = '';
    note.value = '';
    PurchasingApi.confirmPurchaseReturn(row.id)
        .then(({ data, capped }) => {
            if (capped?.length) {
                note.value =
                    `${data.number} confirmed — some quantities were reduced because the stock had already moved (` +
                    capped.map((c) => `${c.name}: ${qty(c.from)} → ${qty(c.to)} ${c.unit}`).join('; ') +
                    ').';
            } else {
                note.value = `${data.number} confirmed — stock and the supplier's balance updated.`;
            }
            return load();
        })
        .catch((e) => {
            error.value = e.response?.data?.message || 'That return could not be confirmed.';
        });
}

async function deleteDraft(row) {
    const ok = await askConfirm({
        title: `Delete draft ${row.number}?`,
        message: 'Nothing has moved, but the number stays used.',
        confirmLabel: 'Delete',
        tone: 'danger',
    });
    if (!ok) return;
    act(PurchasingApi.deletePurchaseReturn, row, `${row.number} deleted.`);
}

async function confirmFromModal() {
    if (!detail.value.record) return;
    const record = detail.value.record;
    closeDetail();
    confirmReturn(record);
}
// Lines of a supplier return in the detail dialog (shared DataTable).
const lineColumns = [
    { key: 'item', label: 'Item' },
    { key: 'quantity', label: 'Returned', numeric: true },
    { key: 'unit_price', label: 'Price / unit', numeric: true },
    { key: 'tax_amount', label: 'Tax', numeric: true },
    { key: 'gross_total', label: 'Line total', numeric: true },
];

</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Purchase returns</h1>
                <p class="text-sm text-muted-foreground">
                    Goods sent back to a supplier — draft it, then confirm to take the stock back at the
                    cost it came in at and credit their balance
                </p>
            </div>
            <router-link v-if="auth.can('purchasing.returns.create')" class="btn-primary" :to="{ name: 'purchasing.returns.create' }">
                <Plus class="size-4" /> Return goods
            </router-link>
        </div>

        <p v-if="error" class="mb-4 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">
            {{ error }}
        </p>
        <p v-if="note" class="mb-4 rounded-md border border-emerald-600/20 bg-emerald-600/10 px-3 py-2 text-sm text-emerald-700">
            {{ note }}
        </p>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard label="Returns" :value="kpis.returns" :icon="PackageX" sub="matching these filters" />
            <KpiCard
                label="Awaiting confirm"
                :value="kpis.draft_value"
                money
                :icon="Clock"
                tone="warning"
                emphasise
                :sub="`${kpis.drafts} draft${kpis.drafts === 1 ? '' : 's'}`"
            />
            <KpiCard
                label="Credited back"
                :value="kpis.returned_value"
                money
                :icon="Undo2"
                tone="success"
                emphasise
                sub="off supplier balances"
            />
            <KpiCard label="Sales tax reversed" :value="kpis.tax_reversed" money :icon="Receipt" tone="info" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="returns"
            empty="Nothing has gone back to a supplier yet."
            :on-row-click="openDetail"
        >
            <template #cell-number="{ row: r }">
                <span class="font-medium text-foreground">{{ r.number }}</span>
            </template>
            <template #cell-supplier="{ row: r }">
                <router-link
                    v-if="r.supplier_id"
                    :to="{ name: 'purchasing.suppliers.show', params: { id: r.supplier_id } }"
                    class="text-foreground hover:text-primary hover:underline"
                >
                    {{ r.supplier }}
                </router-link>
                <span v-else>{{ r.supplier }}</span>
            </template>
            <template #cell-branch="{ row: r }">
                <span class="text-sm text-foreground">{{ r.branch || '—' }}</span>
            </template>
            <template #cell-reason="{ row: r }">
                <span class="badge" :class="RETURN_REASON_TONE[r.reason] || ''">{{ r.reason_label }}</span>
            </template>
            <template #cell-status="{ row: r }">
                <span class="badge" :class="RETURN_STATUS_TONE[r.status] || ''">{{ RETURN_STATUSES[r.status] || r.status }}</span>
            </template>
            <template #cell-total="{ row: r }">
                <MoneyDisplay :amount="r.total" />
                <div v-if="r.tax_total" class="text-xs text-muted-foreground">
                    incl. <MoneyDisplay :amount="r.tax_total" /> tax
                </div>
            </template>
            <template #actions="{ row: r }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openDetail(r)">
                            <ScrollText class="size-4" /> View lines
                        </button>
                        <button v-if="r.status === 'draft' && auth.can('purchasing.returns.create')" class="menu-item" @click="close(); edit(r)">
                            <Pencil class="size-4" /> Edit draft
                        </button>
                        <button v-if="r.status === 'draft' && auth.can('purchasing.returns.confirm')" class="menu-item" @click="close(); confirmReturn(r)">
                            <CheckCircle2 class="size-4" /> Confirm return
                        </button>
                        <button v-if="r.status === 'draft' && auth.can('purchasing.returns.create')" class="menu-item" @click="close(); deleteDraft(r)">
                            <Trash2 class="size-4" /> Delete draft
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>

        <teleport to="body">
            <div v-if="detail.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="closeDetail()"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-3xl sm:overflow-y-auto">
                    <div class="flex items-center justify-between">
                        <h2 class="text-lg font-semibold text-foreground">
                            Return {{ detail.record?.number }}
                            <span class="text-sm font-normal text-muted-foreground">
                                — {{ detail.record?.supplier }}
                            </span>
                            <span
                                v-if="detail.record"
                                class="badge ml-2"
                                :class="RETURN_STATUS_TONE[detail.record.status] || ''"
                            >
                                {{ RETURN_STATUSES[detail.record.status] || detail.record.status }}
                            </span>
                        </h2>
                        <button class="btn-ghost" @click="closeDetail()">Close</button>
                    </div>

                    <p v-if="detail.loading" class="mt-4 text-muted-foreground">Loading…</p>
                    <div v-else class="mt-4">
                        <dl class="mb-3 grid grid-cols-2 gap-x-6 gap-y-1 text-sm sm:grid-cols-4">
                            <div>
                                <dt class="text-xs text-muted-foreground">Branch</dt>
                                <dd class="text-foreground">{{ detail.record?.branch || '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-muted-foreground">Returned</dt>
                                <dd class="text-foreground">{{ detail.record?.returned_at }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-muted-foreground">Reason</dt>
                                <dd class="text-foreground">{{ detail.record?.reason_label }}</dd>
                            </div>
                            <div class="col-span-2">
                                <dt class="text-xs text-muted-foreground">Notes</dt>
                                <dd class="text-foreground">{{ detail.record?.notes || '—' }}</dd>
                            </div>
                        </dl>

                        <DataTable :columns="lineColumns" :rows="detail.record?.lines || []" :page-size="0" max-height="" item-label="lines">
                            <template #cell-item="{ row: l }">
                                <div class="font-medium text-foreground">{{ l.item }}</div>
                                <div v-if="l.delivery" class="text-xs text-muted-foreground">from {{ l.delivery }}</div>
                            </template>
                            <template #cell-quantity="{ row: l }">{{ qty(l.quantity) }} {{ l.unit }}</template>
                            <template #cell-unit_price="{ row: l }">{{ rs(l.unit_price) }}</template>
                            <template #cell-tax_amount="{ row: l }">
                                <span class="text-muted-foreground">{{ rs(l.tax_amount) }}<span v-if="l.tax_rate"> ({{ l.tax_rate }}%)</span></span>
                            </template>
                            <template #cell-gross_total="{ row: l }">{{ rs(l.gross_total) }}</template>
                            <template #footer>
                                <tr>
                                    <td colspan="4" class="text-right">Credited back</td>
                                    <td class="text-right tabular-nums">{{ rs(detail.record?.total || 0) }}</td>
                                </tr>
                            </template>
                        </DataTable>

                        <div v-if="detail.record?.status === 'draft'" class="mt-4 flex justify-end gap-2 border-t pt-4">
                            <button class="btn-ghost" @click="closeDetail(); edit(detail.record)">
                                <Pencil class="size-4" /> Edit
                            </button>
                            <button class="btn-primary" @click="confirmFromModal()">
                                <CheckCircle2 class="size-4" /> Confirm return
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
