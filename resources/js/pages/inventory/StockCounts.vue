<script setup>
import { localToday, localMonthStart } from '@/lib/dates';
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { InventoryApi } from '@/lib/inventory';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import DatePicker from '@/components/DatePicker.vue';
import {
    Plus, ClipboardList, Ban, Loader2, X, ClipboardCheck, FolderOpen, Scale,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Stock counts: freeze what the books believe, count what is really there,
 * post the difference.
 *
 * Posting a count writes the corrections AND one journal entry for them —
 * stock that cannot be found is a loss and stock that turns up is a windfall,
 * and neither belongs only on the shelf.
 */
const { format } = useMoney();
const router = useRouter();

const today = () => localToday();
const monthStart = () => {
    return localMonthStart();
};

const rows = ref([]);
const kpis = ref(null);
const statuses = ref({ open: 'Open', posted: 'Posted', cancelled: 'Cancelled' });
const loading = ref(true);
const error = autoHideRef('');
// Failures inside a dialog are shown in that dialog, not on the page behind it.
const dialogError = autoHideRef('');

const filters = ref({ status: '', from: monthStart(), to: today() });

const fields = computed(() => [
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

const STATUS_BADGE = { open: 'badge-warning', posted: 'badge-success', cancelled: 'badge-outline' };

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await InventoryApi.stockCounts({
            status: filters.value.status || undefined,
            from: filters.value.from || undefined,
            to: filters.value.to || undefined,
        });
        rows.value = res.data;
        kpis.value = res.meta?.kpis ?? null;
        statuses.value = res.meta?.statuses ?? statuses.value;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load stock counts.';
    } finally {
        loading.value = false;
    }
}

const columns = [
    { key: 'number', label: 'Count #', sortable: true },
    { key: 'branch', label: 'Branch', muted: true, sortable: true },
    { key: 'business_date', label: 'Business date', sortable: true },
    { key: 'status', label: 'Status', sortable: true },
    { key: 'created_by', label: 'Opened by', muted: true },
    { key: 'posted_at', label: 'Posted' },
    { key: 'notes', label: 'Notes', muted: true },
];

function openSheet(row) {
    router.push({ name: 'inventory.counts.sheet', params: { id: row.id } });
}

/* ---- Open a new count --------------------------------------------------- */

const form = ref({ open: false, business_date: today(), notes: '', busy: false, error: '' });

function openForm() {
    form.value = { open: true, business_date: today(), notes: '', busy: false, error: '' };
}

/**
 * Opening the count is what freezes the theoretical on-hand of every active
 * item, so the sheet is a point-in-time snapshot from this moment on.
 */
async function start() {
    form.value.busy = true;
    form.value.error = '';
    try {
        const count = await InventoryApi.openStockCount({
            business_date: form.value.business_date || null,
            notes: form.value.notes || null,
        });
        form.value.open = false;
        router.push({ name: 'inventory.counts.sheet', params: { id: count.id } });
    } catch (e) {
        form.value.error =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Failed to open the stock count.';
    } finally {
        form.value.busy = false;
    }
}

const cancelling = ref(null);
const busy = ref(false);

async function confirmCancel() {
    busy.value = true;
    try {
        await InventoryApi.cancelStockCount(cancelling.value.id);
        cancelling.value = null;
        await load();
    } catch (e) {
        dialogError.value = e.response?.data?.message || 'Could not cancel that count.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Stock counts</h1>
                <p class="text-sm text-muted-foreground">
                    Freeze theoretical stock, count it, then post the variances — the difference reaches the books too
                </p>
            </div>
            <button class="btn-primary" @click="openForm"><Plus class="size-4" /> Start a count</button>
        </div>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard label="Counts" :value="kpis.total" tone="brand" :icon="ClipboardList" sub="in the selected range" />
            <KpiCard label="Open" :value="kpis.open" tone="warning" :icon="FolderOpen" sub="still being counted" />
            <KpiCard label="Posted" :value="kpis.posted" tone="success" :icon="ClipboardCheck" sub="corrections applied" />
            <KpiCard
                label="Variance"
                :value="kpis.variance_value"
                money
                emphasise
                :tone="kpis.variance_value < 0 ? 'danger' : 'success'"
                :icon="Scale"
                sub="what counting found, net"
            />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="counts"
            empty="No stock counts in this range."
            :on-row-click="openSheet"
        >
            <template #cell-number="{ row: c }">
                <div class="font-medium text-foreground">{{ c.number }}</div>
                <code v-if="c.journal_reference" class="rounded bg-muted px-1.5 py-0.5 text-xs text-muted-foreground">
                    {{ c.journal_reference }}
                </code>
            </template>

            <template #cell-status="{ row: c }">
                <span class="badge" :class="STATUS_BADGE[c.status] || 'badge-outline'">
                    {{ statuses[c.status] || c.status }}
                </span>
            </template>

            <template #cell-branch="{ row: c }">
                <span class="text-muted-foreground">{{ c.branch || 'Shared' }}</span>
            </template>

            <template #cell-posted_at="{ row: c }">
                <span class="text-muted-foreground">{{ c.posted_at ? c.posted_at.slice(0, 10) : '—' }}</span>
                <div v-if="c.posted_by" class="text-xs text-muted-foreground">by {{ c.posted_by }}</div>
            </template>

            <template #actions="{ row: c }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openSheet(c)">
                            <ClipboardList class="size-4" /> {{ c.status === 'open' ? 'Open count sheet' : 'View sheet' }}
                        </button>
                        <button v-if="c.status === 'open'" class="menu-item text-destructive" @click="close(); dialogError = ''; cancelling = c">
                            <Ban class="size-4" /> Cancel count
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>

        <!-- Start a count -->
        <teleport to="body">
            <div v-if="form.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="form.open = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto">
                    <div class="flex items-start justify-between">
                        <div>
                            <h2 class="text-lg font-semibold text-foreground">Start a stock count</h2>
                            <p class="mt-0.5 text-sm text-muted-foreground">
                                Every active item joins the sheet with its theoretical quantity frozen now
                            </p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="form.open = false"><X class="size-4" /></button>
                    </div>
                    <div class="mt-4 space-y-3">
                        <div>
                            <label class="label">Business date</label>
                            <DatePicker v-model="form.business_date" />
                        </div>
                        <div>
                            <label class="label">Notes</label>
                            <input v-model="form.notes" class="input" placeholder="Month-end count" />
                        </div>
                        <p v-if="form.error" class="text-sm text-destructive">{{ form.error }}</p>
                    </div>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="form.open = false">Cancel</button>
                        <button class="btn-primary" :disabled="form.busy" @click="start">
                            <Loader2 v-if="form.busy" class="size-4 animate-spin" /> Open count sheet
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Cancel a count -->
        <teleport to="body">
            <div v-if="cancelling" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="cancelling = null"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Cancel count {{ cancelling.number }}?</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Nothing was posted, so no stock moves and the books are untouched. The sheet stays on record as
                        cancelled.
                    </p>
                    <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="cancelling = null">Keep it open</button>
                        <button class="btn-destructive" :disabled="busy" @click="confirmCancel">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> Cancel count
                        </button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
