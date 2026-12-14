<script setup>
import { localToday } from '@/lib/dates';
import { ref, computed, onMounted } from 'vue';
import { FiscalApi, FISCAL_STATUSES } from '@/lib/integrations';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import {
    ShieldCheck, RefreshCw, Loader2, AlertTriangle, FileText, CheckCircle2, Clock, XCircle,
    Pencil, X,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const { format } = useMoney();

const profile = ref(null);
const providers = ref({});
const environments = ref([]);
const invoices = ref([]);
const invoiceMeta = ref({});
const recon = ref({ data: [], meta: {} });
const tab = ref('log');
const loading = ref(true);
const busy = ref(false);
const error = autoHideRef('');
const notice = autoHideRef('');

const today = localToday();

// The date window drives BOTH tabs and the KPIs; status and search only narrow
// the log underneath them.
const filters = ref({ from: today, to: today, status: '', q: '' });

const fields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Order or fiscal number…' },
    { key: 'from', type: 'date', label: 'From', max: filters.value.to },
    { key: 'to', type: 'date', label: 'To', min: filters.value.from },
    {
        key: 'status',
        type: 'select',
        label: 'Status',
        any: 'Every status',
        options: Object.entries(FISCAL_STATUSES).map(([value, meta]) => ({
            value,
            label: meta.label,
        })),
    },
]);

const kpis = computed(() => invoiceMeta.value.kpis ?? null);

const statusOf = (r) => FISCAL_STATUSES[r.status] || FISCAL_STATUSES.pending;

const logColumns = [
    { key: 'order_number', label: 'Order', sortable: true },
    { key: 'business_date', label: 'Date', sortable: true },
    { key: 'fiscal_number', label: 'Fiscal number' },
    { key: 'total', label: 'Total', align: 'right', numeric: true, sortable: true },
    { key: 'attempts', label: 'Attempts', align: 'right', numeric: true },
    { key: 'status', label: 'Status', sortable: true },
];

const reconColumns = [
    { key: 'day', label: 'Day', sortable: true },
    { key: 'invoices', label: 'Invoices', align: 'right', numeric: true },
    { key: 'submitted', label: 'Filed', align: 'right', numeric: true },
    { key: 'pending', label: 'Pending', align: 'right', numeric: true },
    { key: 'failed', label: 'Failed', align: 'right', numeric: true },
    { key: 'sales_total', label: 'Sales', align: 'right', numeric: true },
    { key: 'unreported_total', label: 'Not filed', align: 'right', numeric: true, sortable: true },
];

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const window = { from: filters.value.from, to: filters.value.to };
        const [p, inv, rec] = await Promise.all([
            FiscalApi.profile(),
            FiscalApi.invoices({
                ...window,
                status: filters.value.status || undefined,
                q: filters.value.q || undefined,
            }),
            // Reconciliation answers "what does the authority have for these
            // days?", so it takes the window and never the log's own filters.
            FiscalApi.reconciliation(window),
        ]);
        profile.value = p.data ?? blankProfile();
        providers.value = p.meta?.providers ?? {};
        environments.value = p.meta?.environments ?? [];
        invoices.value = inv.data;
        invoiceMeta.value = inv.meta ?? {};
        recon.value = rec;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load fiscal data.';
    } finally {
        loading.value = false;
    }
}

const blankProfile = () => ({
    provider: 'none',
    is_enabled: false,
    environment: 'sandbox',
    pos_id: '',
    endpoint: '',
    has_credentials: false,
});

/* ---- Registration ------------------------------------------------------- */

// Edited on a copy in a dialog rather than live on the card: half-typed
// credentials for a tax authority should not sit on screen looking saved, and
// Cancel has to actually put it back.
const regModal = ref(false);
const regForm = ref({});
const regError = autoHideRef('');

const providerOptions = computed(() =>
    Object.entries(providers.value).map(([value, label]) => ({ value, label })),
);
const environmentOptions = computed(() =>
    environments.value.map((value) => ({
        value,
        label: value === 'production' ? 'Production' : 'Sandbox',
        hint: value === 'production' ? 'files for real' : 'safe to test against',
    })),
);
const providerLabel = computed(
    () => providers.value[profile.value?.provider] || profile.value?.provider || '—',
);

function openRegistration() {
    regForm.value = { ...(profile.value ?? blankProfile()) };
    regError.value = '';
    regModal.value = true;
}

async function saveProfile() {
    busy.value = true;
    regError.value = '';
    notice.value = '';
    try {
        const res = await FiscalApi.saveProfile({
            provider: regForm.value.provider,
            is_enabled: !!regForm.value.is_enabled,
            environment: regForm.value.environment,
            pos_id: regForm.value.pos_id || null,
            endpoint: regForm.value.endpoint || null,
        });
        profile.value = res.data;
        regModal.value = false;
        notice.value = 'Fiscal settings saved.';
    } catch (e) {
        regError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not save the settings.';
    } finally {
        busy.value = false;
    }
}

async function retry(row) {
    busy.value = true;
    error.value = '';
    try {
        await FiscalApi.retry(row.id);
        notice.value = `Invoice for order #${row.order_number} re-queued.`;
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not re-queue that invoice.';
    } finally {
        busy.value = false;
    }
}

// Anything the authority has not accepted is money it cannot see.
const unreported = computed(() => recon.value.data.reduce((sum, r) => sum + Number(r.unreported_total || 0), 0));
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Fiscal invoicing</h1>
                <p class="text-sm text-muted-foreground">
                    Submissions run on the queue — a sale always completes and prints, even when the authority is down
                </p>
            </div>
        </div>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard label="Invoices" :value="kpis.total" :icon="FileText" tone="primary" sub="in this date range" />
            <KpiCard label="Filed" :value="kpis.submitted" :icon="CheckCircle2" tone="success" sub="accepted by the authority" />
            <KpiCard label="Waiting" :value="kpis.pending" :icon="Clock" :tone="kpis.pending ? 'warning' : 'muted'" sub="queued for submission" />
            <KpiCard label="Failed" :value="kpis.failed" :icon="XCircle" :tone="kpis.failed ? 'danger' : 'muted'" :sub="`${kpis.skipped} not registered`" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load">
            <template #actions>
                <button class="btn-outline !h-9" :disabled="loading" @click="load">
                    <Loader2 v-if="loading" class="size-4 animate-spin" /><RefreshCw v-else class="size-4" />
                    Refresh
                </button>
            </template>
        </FilterBar>

        <p v-if="notice" class="rounded-lg border border-primary/30 bg-primary/5 px-4 py-2.5 text-sm text-primary">{{ notice }}</p>
        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <!-- Registration — read here, changed in the dialog. -->
        <div v-if="profile" class="card">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="flex items-center gap-2">
                    <ShieldCheck class="size-5" :class="profile.is_enabled ? 'text-emerald-600' : 'text-muted-foreground'" />
                    <div>
                        <h2 class="font-semibold text-foreground">Registration</h2>
                        <p class="text-sm text-muted-foreground">
                            {{ profile.is_enabled ? (profile.is_live ? 'Live — invoices are being filed' : 'Enabled in sandbox') : 'Not enabled — receipts print with an empty fiscal block' }}
                        </p>
                    </div>
                </div>
                <button class="btn-outline !h-9" @click="openRegistration">
                    <Pencil class="size-4" /> {{ profile.id ? 'Edit registration' : 'Set up' }}
                </button>
            </div>

            <dl class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <dt class="text-xs font-medium text-muted-foreground">Provider</dt>
                    <dd class="text-sm font-medium text-foreground">{{ providerLabel }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium text-muted-foreground">Environment</dt>
                    <dd>
                        <span class="badge" :class="profile.environment === 'production' ? 'badge-success' : 'badge-outline'">
                            {{ profile.environment === 'production' ? 'Production' : 'Sandbox' }}
                        </span>
                    </dd>
                </div>
                <div>
                    <dt class="text-xs font-medium text-muted-foreground">POS registration id</dt>
                    <dd class="truncate text-sm text-foreground" :title="profile.pos_id">
                        {{ profile.pos_id || '—' }}
                    </dd>
                </div>
                <div>
                    <dt class="text-xs font-medium text-muted-foreground">Endpoint</dt>
                    <dd class="truncate text-sm text-foreground" :title="profile.endpoint">
                        {{ profile.endpoint || '—' }}
                    </dd>
                </div>
            </dl>

            <p v-if="profile.provider === 'fbr'" class="mt-3 flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                <AlertTriangle class="mt-0.5 size-4 shrink-0" />
                <span>
                    The FBR driver still needs the current API spec before it can send anything. Everything around it —
                    the queue, retries, the receipt block and this reconciliation — is finished and working.
                </span>
            </p>
        </div>

        <!-- Registration dialog -->
        <teleport to="body">
            <div v-if="regModal" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="regModal = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-lg sm:overflow-y-auto">
                    <div class="flex items-start justify-between">
                        <div>
                            <h2 class="text-lg font-semibold text-foreground">Fiscal registration</h2>
                            <p class="mt-0.5 text-sm text-muted-foreground">
                                Who the invoices are filed with, and where they are sent
                            </p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="regModal = false"><X class="size-4" /></button>
                    </div>

                    <p v-if="regError" class="mt-3 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">
                        {{ regError }}
                    </p>

                    <div class="mt-4 space-y-3">
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div>
                                <label class="label">Provider</label>
                                <SearchableSelect
                                    v-model="regForm.provider"
                                    :options="providerOptions"
                                    :clearable="false"
                                    :search-after="99"
                                />
                            </div>
                            <div>
                                <label class="label">Environment</label>
                                <SearchableSelect
                                    v-model="regForm.environment"
                                    :options="environmentOptions"
                                    :clearable="false"
                                    :search-after="99"
                                />
                            </div>
                        </div>

                        <div>
                            <label class="label">POS registration id</label>
                            <input v-model="regForm.pos_id" class="input" placeholder="Issued by the authority" />
                        </div>
                        <div>
                            <label class="label">Endpoint</label>
                            <input v-model="regForm.endpoint" class="input" placeholder="https://…" />
                        </div>

                        <label class="flex items-start gap-2 rounded-lg border bg-muted/40 px-3 py-2.5 text-sm">
                            <input v-model="regForm.is_enabled" type="checkbox" class="mt-0.5 size-4 rounded border-input" />
                            <span>
                                File invoices with the authority
                                <span class="block text-xs text-muted-foreground">
                                    Off, sales still complete and print — the receipt's fiscal block is left empty.
                                </span>
                            </span>
                        </label>

                        <p
                            v-if="regForm.environment === 'production' && regForm.is_enabled"
                            class="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-sm text-amber-800"
                        >
                            <AlertTriangle class="mt-0.5 size-4 shrink-0" />
                            Every completed sale will be filed for real from the moment this is saved.
                        </p>
                    </div>

                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="regModal = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy" @click="saveProfile">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> Save
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Log & reconciliation — each tab is a paginated table. -->
        <div>
            <div class="mb-3 flex flex-wrap items-center gap-1 border-b">
                <button class="tab" :class="tab === 'log' ? 'tab-active' : ''" @click="tab = 'log'">
                    Submission log
                    <span v-if="invoiceMeta.failed" class="tab-count">{{ invoiceMeta.failed }} failed</span>
                </button>
                <button class="tab" :class="tab === 'recon' ? 'tab-active' : ''" @click="tab = 'recon'">Daily reconciliation</button>
                <span v-if="unreported" class="ml-auto text-sm text-destructive">
                    {{ format(unreported) }} not filed
                </span>
            </div>

            <DataTable
                v-if="tab === 'log'"
                :columns="logColumns"
                :rows="invoices"
                :loading="loading"
                actions
                item-label="invoices"
                empty="No invoices in this range."
            >
                <template #cell-order_number="{ row: r }">
                    <span class="font-medium text-foreground">#{{ r.order_number }}</span>
                </template>
                <template #cell-business_date="{ row: r }">
                    <span class="text-muted-foreground">{{ r.business_date }}</span>
                </template>
                <template #cell-fiscal_number="{ row: r }">
                    <span class="text-muted-foreground">{{ r.fiscal_number || '—' }}</span>
                    <div v-if="r.last_error" class="max-w-64 truncate text-xs text-destructive" :title="r.last_error">{{ r.last_error }}</div>
                </template>
                <template #cell-total="{ row: r }">
                    <span class="tabular-nums">{{ format(r.total) }}</span>
                </template>
                <template #cell-attempts="{ row: r }">
                    <span class="tabular-nums text-muted-foreground">{{ r.attempts }}</span>
                </template>
                <template #cell-status="{ row: r }">
                    <span :class="statusOf(r).chip">{{ statusOf(r).label }}</span>
                </template>
                <template #actions="{ row: r }">
                    <button v-if="r.status !== 'submitted'" class="btn-outline !h-8" :disabled="busy" @click="retry(r)">
                        <RefreshCw class="size-4" /> Retry
                    </button>
                </template>
            </DataTable>

            <DataTable
                v-else
                :columns="reconColumns"
                :rows="recon.data"
                :loading="loading"
                row-key="day"
                item-label="days"
                empty="Nothing to reconcile in this range."
            >
                <template #cell-day="{ row: r }">
                    <span class="font-medium text-foreground">{{ r.day }}</span>
                </template>
                <template #cell-submitted="{ row: r }">
                    <span class="tabular-nums text-emerald-600">{{ r.submitted }}</span>
                </template>
                <template #cell-failed="{ row: r }">
                    <span class="tabular-nums" :class="r.failed ? 'text-destructive' : ''">{{ r.failed }}</span>
                </template>
                <template #cell-sales_total="{ row: r }">
                    <span class="tabular-nums">{{ format(r.sales_total) }}</span>
                </template>
                <template #cell-unreported_total="{ row: r }">
                    <span class="font-medium tabular-nums" :class="r.unreported_total ? 'text-destructive' : 'text-muted-foreground'">
                        {{ format(r.unreported_total) }}
                    </span>
                </template>
            </DataTable>
        </div>
    </div>
</template>
