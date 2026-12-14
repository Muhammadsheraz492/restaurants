<script setup>
import { useAuthStore } from '@/stores/auth';
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { PurchasingApi, PO_STATUSES, PO_STATUS_TONE } from '@/lib/purchasing';
import RowActions from '@/components/RowActions.vue';
import { askConfirm } from '@/lib/confirm';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import FilterBar from '@/components/FilterBar.vue';
import DataTable from '@/components/DataTable.vue';
import MoneyDisplay from '@/components/MoneyDisplay.vue';
import {
    Pencil, Plus, CheckCircle2, Ban, Truck, Trash2, Undo2,
    ClipboardList, Clock, PackageCheck, Wallet,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const auth = useAuthStore();

/**
 * Purchase orders — the whole buying flow on one screen.
 *
 * The tabs are the lifecycle: a draft is still being written, confirming it
 * commits the order, and deliveries move it through partially received to
 * received. Counts come from the server over the whole book, so a tab always
 * says how much work is sitting in that state rather than how much of it
 * survived the current filter.
 */

const router = useRouter();

const rows = ref([]);
const kpis = ref(null);
const counts = ref({});
const suppliers = ref([]);
const loading = ref(true);
const error = autoHideRef('');

const tab = ref('all');
const filters = ref({ q: '', supplier_id: '', from: '', to: '' });

const TABS = computed(() => [
    { key: 'all', label: 'All' },
    ...Object.entries(PO_STATUSES).map(([key, label]) => ({ key, label })),
]);

const fields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Order number, reference or supplier…' },
    {
        key: 'supplier_id',
        type: 'select',
        label: 'Supplier',
        any: 'All suppliers',
        options: suppliers.value.map((s) => ({ value: s.id, label: s.name })),
    },
    { key: 'from', type: 'date', label: 'Expected from' },
    { key: 'to', type: 'date', label: 'to' },
]);

const columns = [
    { key: 'number', label: 'Order', sortable: true },
    { key: 'supplier', label: 'Supplier', sortable: true },
    { key: 'branch', label: 'Branch', sortable: true },
    { key: 'items', label: 'Items', align: 'center' },
    { key: 'expected_at', label: 'Expected', muted: true, sortable: true },
    { key: 'status', label: 'Status' },
    { key: 'received_percent', label: 'Received', align: 'right' },
    { key: 'total', label: 'Value', align: 'right', numeric: true, sortable: true },
];

onMounted(async () => {
    suppliers.value = await PurchasingApi.suppliers({ active_only: 1 });
    await load();
});

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await PurchasingApi.purchaseOrdersWithMeta({
            ...filters.value,
            status: tab.value === 'all' ? '' : tab.value,
        });
        rows.value = res.data;
        kpis.value = res.meta?.kpis ?? null;
        counts.value = res.meta?.counts ?? {};
    } finally {
        loading.value = false;
    }
}

function selectTab(key) {
    tab.value = key;
    load();
}

/* ---- Lifecycle actions --------------------------------------------------- */

async function act(fn, po) {
    error.value = '';
    try {
        await fn(po.id);
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'That action could not be completed.';
    }
}

async function confirmOrder(po) {
    const ok = await askConfirm({
        title: `Confirm ${po.number}?`,
        message: `The order goes to ${po.supplier || 'the supplier'} as final and can be received against. Take it back to draft to change it.`,
        confirmLabel: 'Confirm order',
    });
    if (ok) act(PurchasingApi.confirmPurchaseOrder, po);
}
const revert = (po) => act(PurchasingApi.revertPurchaseOrder, po);
// Both undo work that cannot be got back, so they ask first.
async function cancel(po) {
    const answer = await askConfirm({
        title: `Cancel ${po.number}?`,
        message: po.status === 'draft'
            ? 'The draft is closed as cancelled. A cancelled order cannot be reopened.'
            : `${po.supplier || 'The supplier'} will no longer expect this order. A cancelled order cannot be reopened.`,
        confirmLabel: 'Cancel order',
        tone: 'danger',
        reason: { label: 'Reason', placeholder: 'e.g. supplier out of stock' },
    });
    if (!answer) return;
    act((id) => PurchasingApi.cancelPurchaseOrder(id, { reason: answer.reason || null }), po);
}

async function remove(po) {
    const ok = await askConfirm({
        title: `Delete draft ${po.number}?`,
        message: 'The draft and its lines are removed for good.',
        confirmLabel: 'Delete',
        tone: 'danger',
    });
    if (ok) act(PurchasingApi.deletePurchaseOrder, po);
}

function edit(po) {
    const name = po.is_editable && auth.can('purchasing.orders.edit')
        ? 'purchasing.orders.edit'
        : 'purchasing.orders.show';

    router.push({ name, params: { id: po.id } });
}

function receive(po) {
    router.push({ name: 'purchasing.receipts.create', query: { purchase_order_id: po.id } });
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Purchase orders</h1>
                <p class="text-sm text-muted-foreground">
                    Draft it, confirm it, then receive against it — stock and the supplier's balance
                    only move when goods actually arrive
                </p>
            </div>
            <router-link v-if="auth.can('purchasing.orders.create')" class="btn-primary" :to="{ name: 'purchasing.orders.create' }">
                <Plus class="size-4" /> New order
            </router-link>
        </div>

        <p v-if="error" class="mb-4 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">
            {{ error }}
        </p>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard label="Orders" :value="kpis.orders" :icon="ClipboardList" sub="in this tab" />
            <KpiCard label="Current value" :value="kpis.value" money :icon="Wallet" sub="latest received costs" />
            <KpiCard label="Still open" :value="kpis.open" :icon="Clock" tone="warning" emphasise sub="not fully received" />
            <KpiCard label="Awaiting delivery" :value="kpis.awaiting" money :icon="PackageCheck" tone="info" />
        </KpiGrid>

        <!-- The lifecycle, as tabs. -->
        <div class="mb-4 flex flex-wrap gap-1 border-b pb-2">
            <button
                v-for="t in TABS"
                :key="t.key"
                class="tab"
                :class="tab === t.key ? 'tab-active' : ''"
                @click="selectTab(t.key)"
            >
                {{ t.label }}
                <span class="tab-count">{{ counts[t.key] ?? 0 }}</span>
            </button>
        </div>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="orders"
            empty="No purchase orders match these filters."
            :on-row-click="edit"
        >
            <template #cell-number="{ row: po }">
                <div class="font-medium text-foreground">{{ po.number }}</div>
                <div v-if="po.reference" class="text-xs text-muted-foreground">{{ po.reference }}</div>
            </template>

            <template #cell-branch="{ row: po }">
                <span class="text-sm text-foreground">{{ po.branch || '—' }}</span>
            </template>

            <template #cell-status="{ row: po }">
                <span class="badge" :class="PO_STATUS_TONE[po.status] || ''">{{ po.status_label }}</span>
            </template>

            <!-- A bar rather than a number: at a glance you want to know which
                 orders are still part-delivered, not the exact percentage. -->
            <template #cell-received_percent="{ row: po }">
                <div v-if="po.status !== 'draft' && po.status !== 'cancelled'" class="flex items-center flex-wrap justify-end gap-2">
                    <div class="h-1.5 w-16 overflow-hidden rounded-full bg-muted">
                        <div
                            class="h-full rounded-full"
                            :class="po.received_percent >= 100 ? 'bg-emerald-500' : 'bg-amber-500'"
                            :style="{ width: `${po.received_percent}%` }"
                        ></div>
                    </div>
                    <span class="w-9 text-xs tabular-nums text-muted-foreground">{{ po.received_percent }}%</span>
                </div>
                <span v-else class="text-muted-foreground">—</span>
            </template>

            <template #cell-total="{ row: po }">
                <MoneyDisplay :amount="po.current_total ?? po.total" />
                <div v-if="po.current_total !== po.total" class="text-xs text-muted-foreground">
                    ordered <MoneyDisplay :amount="po.total" />
                </div>
                <div v-if="po.current_tax_total" class="text-xs text-muted-foreground">
                    incl. <MoneyDisplay :amount="po.current_tax_total" /> tax
                </div>
            </template>

            <template #actions="{ row: po }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); edit(po)">
                            <Pencil class="size-4" /> {{ po.is_editable && auth.can('purchasing.orders.edit') ? 'Edit' : 'View' }}
                        </button>
                        <button v-if="po.can_confirm && auth.can('purchasing.orders.confirm')" class="menu-item" @click="close(); confirmOrder(po)">
                            <CheckCircle2 class="size-4" /> Confirm order
                        </button>
                        <button v-if="po.status === 'confirmed' && auth.can('purchasing.orders.confirm')" class="menu-item" @click="close(); revert(po)">
                            <Undo2 class="size-4" /> Back to draft
                        </button>
                        <button v-if="po.can_receive && auth.can('purchasing.receipts.receive')" class="menu-item" @click="close(); receive(po)">
                            <Truck class="size-4" /> Receive delivery
                        </button>
                        <button v-if="po.can_cancel && auth.can('purchasing.orders.cancel')" class="menu-item" @click="close(); cancel(po)">
                            <Ban class="size-4" /> Cancel
                        </button>
                        <button v-if="po.can_delete && auth.can('purchasing.orders.cancel')" class="menu-item" @click="close(); remove(po)">
                            <Trash2 class="size-4" /> Delete
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>
    </div>
</template>
