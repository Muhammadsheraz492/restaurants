<script setup>
import { useAuthStore } from '@/stores/auth';
import { ref, computed, onMounted } from 'vue';
import { PurchasingApi } from '@/lib/purchasing';
import RowActions from '@/components/RowActions.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import FilterBar from '@/components/FilterBar.vue';
import DataTable from '@/components/DataTable.vue';
import MoneyDisplay from '@/components/MoneyDisplay.vue';
import { Plus, ScrollText, PackageCheck, Wallet, FileWarning, Undo2 } from 'lucide-vue-next';
import { useRouter } from 'vue-router';

const auth = useAuthStore();

const router = useRouter();
const rows = ref([]);
const kpis = ref(null);
const suppliers = ref([]);
const loading = ref(true);
const detail = ref({ open: false, receipt: null, loading: false });

const filters = ref({ q: '', supplier_id: '', overdue_only: false, from: '', to: '' });

const fields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Receipt number, supplier ref…' },
    {
        key: 'supplier_id',
        type: 'select',
        label: 'Supplier',
        any: 'All suppliers',
        options: suppliers.value.map((s) => ({ value: s.id, label: s.name })),
    },
    { key: 'from', type: 'date', label: 'From' },
    { key: 'to', type: 'date', label: 'to' },
]);

const columns = [
    { key: 'number', label: 'Delivery', sortable: true },
    { key: 'supplier', label: 'Supplier', sortable: true },
    { key: 'branch', label: 'Branch', sortable: true },
    { key: 'items', label: 'Items', align: 'center' },
    { key: 'purchase_order', label: 'Against order', muted: true },
    { key: 'received_at', label: 'Received', muted: true, sortable: true },
    { key: 'reference', label: 'Their ref', muted: true },
    { key: 'total', label: 'Value', align: 'right', numeric: true, sortable: true },
    { key: 'due_date', label: 'Due', sortable: true },
];

const rs = (paisa) => 'Rs ' + (Number(paisa) / 100).toFixed(2);
const qty = (n) => Number(n).toLocaleString(undefined, { maximumFractionDigits: 4 });

onMounted(async () => {
    suppliers.value = await PurchasingApi.suppliers({ active_only: 1 });
    await load();
});

async function load() {
    loading.value = true;
    try {
        const res = await PurchasingApi.goodsReceiptsWithMeta(filters.value);
        rows.value = res.data;
        kpis.value = res.meta?.kpis ?? null;
    } finally {
        loading.value = false;
    }
}

async function openDetail(row) {
    detail.value = { open: true, receipt: null, loading: true };
    try {
        detail.value.receipt = await PurchasingApi.goodsReceipt(row.id);
    } finally {
        detail.value.loading = false;
    }
}

// Lines of a goods receipt in the detail dialog (shared DataTable).
const lineColumns = [
    { key: 'item', label: 'Item' },
    { key: 'quantity', label: 'Received', numeric: true },
    { key: 'quantity_base', label: 'In base units', numeric: true },
    { key: 'unit_price', label: 'Price / unit', numeric: true },
    { key: 'unit_cost_base', label: 'Cost / base unit', numeric: true },
    { key: 'line_total', label: 'Line total', numeric: true },
];

</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Deliveries</h1>
                <p class="text-sm text-muted-foreground">
                    Receiving moves stock, rolls the weighted-average cost forward, and raises what the
                    supplier is owed
                </p>
            </div>
            <router-link v-if="auth.can('purchasing.receipts.receive')" class="btn-primary" :to="{ name: 'purchasing.receipts.create' }"><Plus class="size-4" /> Receive a delivery</router-link>
        </div>

        <KpiGrid v-if="kpis" :cols="3">
            <KpiCard label="Deliveries" :value="kpis.receipts" :icon="PackageCheck" sub="matching these filters" />
            <KpiCard label="Received value" :value="kpis.received_value" money :icon="Wallet" sub="posted to inventory" />
            <KpiCard
                label="Reclaimable sales tax"
                :value="kpis.tax_reclaimable"
                money
                :icon="FileWarning"
                tone="info"
                sub="posted to Input Sales Tax"
            />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="deliveries"
            empty="No deliveries match these filters."
            :on-row-click="openDetail"
        >
            <template #cell-number="{ row: r }">
                <span class="font-medium text-foreground">{{ r.number }}</span>
            </template>
            <template #cell-branch="{ row: r }">
                <span class="text-sm text-foreground">{{ r.branch || '—' }}</span>
            </template>
            <template #cell-total="{ row: r }">
                <MoneyDisplay :amount="r.total" />
                <div v-if="r.tax_total" class="text-xs text-muted-foreground">
                    incl. <MoneyDisplay :amount="r.tax_total" /> tax
                </div>
            </template>
            <template #cell-due_date="{ row: r }">
                <span :class="r.days_overdue ? 'text-destructive' : 'text-muted-foreground'">
                    {{ r.due_date || '—' }}
                </span>
                <div v-if="r.days_overdue" class="text-xs text-destructive">{{ r.days_overdue }}d late</div>
            </template>
            <template #actions="{ row: r }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openDetail(r)">
                            <ScrollText class="size-4" /> View lines
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>

        <teleport to="body">
            <div v-if="detail.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="detail.open = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-3xl sm:overflow-y-auto">
                    <div class="flex items-start justify-between gap-3">
                        <h2 class="min-w-0 text-lg font-semibold text-foreground">
                            Receipt {{ detail.receipt?.number }}
                            <span class="text-sm font-normal text-muted-foreground">— {{ detail.receipt?.supplier }}</span>
                        </h2>
                        <button class="btn-ghost" @click="detail.open = false">Close</button>
                    </div>
                    <p v-if="detail.loading" class="mt-4 text-muted-foreground">Loading…</p>
                    <div v-else class="mt-4">
                        <p class="mb-3 text-sm text-muted-foreground">
                            Branch: <span class="font-medium text-foreground">{{ detail.receipt?.branch || '—' }}</span>
                        </p>
                        <DataTable :columns="lineColumns" :rows="detail.receipt?.lines || []" :page-size="0" max-height="" item-label="lines">
                            <template #cell-item="{ row: l }"><span class="font-medium text-foreground">{{ l.item }}</span></template>
                            <template #cell-quantity="{ row: l }">{{ qty(l.quantity) }} {{ l.unit }}</template>
                            <template #cell-quantity_base="{ row: l }"><span class="text-muted-foreground">{{ qty(l.quantity_base) }} {{ l.base_unit }}</span></template>
                            <template #cell-unit_price="{ row: l }">{{ rs(l.unit_price) }}</template>
                            <template #cell-unit_cost_base="{ row: l }"><span class="text-muted-foreground">Rs {{ (Number(l.unit_cost_base) / 100).toFixed(4) }}</span></template>
                            <template #cell-line_total="{ row: l }">{{ rs(l.line_total) }}</template>
                        </DataTable>

                        <p v-if="detail.receipt?.lines?.length && !detail.receipt.lines.some((l) => !l.fully_returned)"
                            class="mt-3 text-sm text-muted-foreground">
                            Everything on this delivery has already gone back to the supplier.
                        </p>

                        <div class="mt-4 flex justify-end gap-2 border-t pt-4">
                            <button
                                v-if="auth.can('purchasing.returns.create') && detail.receipt?.lines?.some((l) => !l.fully_returned)"
                                class="btn-primary"
                                @click="detail.open = false;
                                    router.push({ name: 'purchasing.returns.create', query: { supplier_id: detail.receipt.supplier_id } })"
                            >
                                <Undo2 class="size-4" /> Return goods
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
