<script setup>
import { ref, computed, onMounted } from 'vue';
import { RegisterApi, MOVEMENT_TYPES } from '@/lib/register';
import { Offline, canRunOffline } from '@/lib/offline';
import { useMoney } from '@/composables/useMoney';
import { useAuthStore } from '@/stores/auth';
import DataTable from '@/components/DataTable.vue';
import NumberInput from '@/components/NumberInput.vue';
import RiderCashHandovers from '@/components/RiderCashHandovers.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import {
    Wallet, Lock, Printer, Plus, Loader2, X, ArrowDownCircle, ArrowUpCircle, CalendarDays,
    ShieldCheck, Hourglass, UserCheck, CircleCheck, Clock3, CircleDollarSign, ArrowLeftRight,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Employee petty cash, run as a two-person handshake.
 *
 *   PENDING         a manager opened this drawer with a float; the cashier has
 *                   to count it before the till will sell
 *   OPEN            the shift is running — sales and cash movements
 *   AWAITING_CLOSE  the cashier declared a blind count; expected cash is still
 *                   hidden from them
 *   CLOSED          a manager verified the cash and locked it
 *
 * One screen serves both sides. A cashier sees their own drawer and the one
 * action that is theirs to take; anyone holding `pos.supervision.open` or
 * `pos.supervision.close` also gets the manager panel underneath.
 */

const { format, toPaisa } = useMoney();
const auth = useAuthStore();

const loading = ref(true);
const session = ref(null);
const movements = ref([]);
const sessions = ref([]);
const error = autoHideRef('');

const mayOpen = computed(() => auth.can('pos.supervision.open'));
const mayClose = computed(() => auth.can('pos.supervision.close'));
const mayDeclare = computed(() => auth.can('pos.session.declare'));
const mayMove = computed(() => auth.can('pos.session.movement'));
const isManager = computed(() => mayOpen.value || mayClose.value);

const status = computed(() => session.value?.status || null);

// --- Manager: open a drawer for a cashier -----------------------------------
const staff = ref([]);
const sourceAccounts = ref([]);

// Options for the app's own dropdown, so the petty-cash dialogs pick the way
// every other screen does.
const movementOptions = MOVEMENT_TYPES.map((t) => ({ value: t.value, label: t.label }));

const openForm = ref({ cashier_id: '', opening_float: '', source_account_id: '', terminal: '', notes: '' });
const opening = ref(false);
const openError = autoHideRef('');
const createDialog = ref(false);

// --- Cashier: verify the float ----------------------------------------------
const verifyForm = ref({ counted_float: '', notes: '' });
const verifying = ref(false);
const verifyError = autoHideRef('');
const verifyDialog = ref(false);

// --- Cash movements ---------------------------------------------------------
const moveForm = ref({ type: 'petty_cash_out', amount: '', reason: '' });
const addingMovement = ref(false);
const moveError = autoHideRef('');
const movementDialog = ref(false);

// --- Cashier: declare the blind end-of-day count ----------------------------
const declarePanel = ref(false);
const declareForm = ref({ declared_cash: '', notes: '' });
const declaring = ref(false);
const declareError = autoHideRef('');

// --- Manager: verify and close ----------------------------------------------
const closeTarget = ref(null);
// True when closing a drawer the cashier never handed in: there is no
// declaration to accept, so the manager's own count is the only figure.
const closeUndeclared = ref(false);
const closeForm = ref({ counted_cash: '', notes: '' });
const closing = ref(false);
const closeError = autoHideRef('');

// Every drawer still in play, for the manager panel.
const filters = ref({ q: '', status: '', cashier_id: '', business_date: '' });
const activeTab = ref('petty-cash');
const recent = computed(() => sessions.value.filter((item) => item.status === 'closed'));
const liveCount = computed(() => sessions.value.filter((item) => item.status !== 'closed').length);
const awaitingCount = computed(() => sessions.value.filter((item) => item.status === 'awaiting_close').length);
const pettyCashHeld = computed(() => sessions.value.filter((item) => item.status !== 'closed').reduce((total, item) => total + (item.counted_float ?? item.opening_float ?? 0), 0));
// Kept for the legacy close panel markup below; the index table is now the
// only visible manager list.
const otherDrawers = computed(() => sessions.value.filter((item) => item.status !== 'closed' && !item.is_mine));

/** Drawers other than the viewer's own — theirs is handled by the panel above. */
const filterFields = computed(() => [
    { key: 'q', type: 'search', placeholder: 'Search employee, source or session…' },
    { key: 'status', type: 'select', label: 'Status', any: 'All statuses', options: [{ value: 'pending', label: 'Draft' }, { value: 'open', label: 'Active' }, { value: 'awaiting_close', label: 'Ready to close' }, { value: 'closed', label: 'Closed' }] },
    { key: 'cashier_id', type: 'select', label: 'Employee', any: 'All employees', options: staff.value.map((user) => ({ value: String(user.id), label: user.name })) },
    { key: 'business_date', type: 'date', label: 'Business date' },
]);
const filteredSessions = computed(() => {
    const query = filters.value.q.trim().toLowerCase();
    return sessions.value.filter((item) => {
        const matchesQuery = !query || [item.id, item.cashier, item.source_account?.code, item.source_account?.name].some((value) => String(value ?? '').toLowerCase().includes(query));
        return matchesQuery && (!filters.value.status || item.status === filters.value.status) && (!filters.value.cashier_id || String(item.cashier_id) === String(filters.value.cashier_id)) && (!filters.value.business_date || item.business_date === filters.value.business_date);
    });
});
const columns = [
    { key: 'id', label: 'Petty cash', sortable: true, value: (item) => item.id },
    { key: 'cashier', label: 'Employee', sortable: true },
    { key: 'branch', label: 'Branch', sortable: true },
    { key: 'source', label: 'Accounting source', value: (item) => item.source_account?.name || 'Post at close' },
    { key: 'opening_float', label: 'Issued', numeric: true, sortable: true },
    { key: 'expected_cash', label: 'Expected', numeric: true, sortable: true },
    { key: 'live_variance', label: 'Variance', numeric: true, value: (item) => item.variance ?? (item.declared_cash !== null && item.expected_cash !== null ? item.declared_cash - item.expected_cash : null) },
    { key: 'status', label: 'Status', sortable: true },
    { key: 'business_date', label: 'Date', sortable: true },
];
const movementColumns = [
    { key: 'created_at', label: 'Date & time', sortable: true },
    { key: 'type', label: 'Type', sortable: true },
    { key: 'reason', label: 'Reason' },
    { key: 'direction', label: 'Direction', sortable: true },
    { key: 'amount', label: 'Amount', numeric: true, sortable: true },
];
const statusLabel = (value) => ({ pending: 'Draft', open: 'Active', awaiting_close: 'Ready to close', closed: 'Closed' })[value] || value;
const statusClass = (value) => ({ pending: 'badge-outline', open: 'badge-success', awaiting_close: 'badge-warning', closed: 'badge-secondary' })[value] || 'badge-outline';
const tableVariance = (item) => item.variance ?? (item.declared_cash !== null && item.expected_cash !== null ? item.declared_cash - item.expected_cash : null);
const employeeOptions = computed(() => staff.value.map((user) => ({ value: user.id, label: user.name })));
const sourceAccountOptions = computed(() => sourceAccounts.value.map((account) => ({ value: account.id, label: `${account.code} — ${account.name}` })));

// Report modal (X = live read, Z = the close report)
const report = ref(null); // { summary, kind: 'X' | 'Z' }
const loadingReport = ref(false);

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        // Nothing here depends on anything else except the movements list,
        // which needs the current session's id — so everything is requested
        // at once and the page waits for the slowest call, not the sum of them.
        //
        // The staff and source-account lists only populate the "open for"
        // picker, and only a manager who may open a drawer ever sees it.
        const wantsPicker = isManager.value && mayOpen.value && !staff.value.length;

        const [current, all, staffPayload, sources] = await Promise.all([
            RegisterApi.current(),
            RegisterApi.sessions(),
            wantsPicker ? RegisterApi.staff() : null,
            wantsPicker ? RegisterApi.sources() : null,
        ]);

        session.value = current;
        sessions.value = all;
        if (staffPayload) staff.value = staffPayload.data;
        if (sources) sourceAccounts.value = sources;

        movements.value = session.value ? await RegisterApi.movements(session.value.id) : [];
    } catch (e) {
        error.value = message(e, 'Failed to load the cash drawer.');
    } finally {
        loading.value = false;
    }
}

function message(e, fallback) {
    return (
        Object.values(e.response?.data?.errors || {})[0]?.[0] ||
        e.response?.data?.message ||
        fallback
    );
}

async function openForCashier() {
    opening.value = true;
    openError.value = '';
    try {
        await RegisterApi.open({
            cashier_id: Number(openForm.value.cashier_id),
            opening_float: toPaisa(openForm.value.opening_float || 0),
            source_account_id: openForm.value.source_account_id ? Number(openForm.value.source_account_id) : null,
            terminal: openForm.value.terminal || null,
            notes: openForm.value.notes || null,
        });
        openForm.value = { cashier_id: '', opening_float: '', source_account_id: '', terminal: '', notes: '' };
        createDialog.value = false;
        await load();
    } catch (e) {
        openError.value = message(e, 'Failed to open the drawer.');
    } finally {
        opening.value = false;
    }
}

async function verifyFloat() {
    verifying.value = true;
    verifyError.value = '';
    try {
        session.value = await RegisterApi.verify(session.value.id, {
            counted_float: toPaisa(verifyForm.value.counted_float || 0),
            notes: verifyForm.value.notes || null,
        });
        verifyForm.value = { counted_float: '', notes: '' };
        verifyDialog.value = false;
        await load();
    } catch (e) {
        verifyError.value = message(e, 'Failed to verify the float.');
    } finally {
        verifying.value = false;
    }
}

async function addMovement() {
    if (!moveForm.value.amount) return;
    addingMovement.value = true;
    moveError.value = '';
    try {
        await RegisterApi.addMovement(session.value.id, {
            type: moveForm.value.type,
            amount: toPaisa(moveForm.value.amount),
            reason: moveForm.value.reason || null,
        });
        movements.value = await RegisterApi.movements(session.value.id);
        moveForm.value = { type: moveForm.value.type, amount: '', reason: '' };
        movementDialog.value = false;
    } catch (e) {
        moveError.value = message(e, 'Failed to record the movement.');
    } finally {
        addingMovement.value = false;
    }
}

async function showXReport(id) {
    loadingReport.value = true;
    try {
        const res = await RegisterApi.xReport(id, { print: true });
        report.value = { summary: res.data, kind: 'X' };
    } catch (e) {
        error.value = message(e, 'Failed to build the X-report.');
    } finally {
        loadingReport.value = false;
    }
}

async function declareCount() {
    // req Phase 11: day close is NOT allowed offline. A count taken against a
    // drawer that has not seen the sales still queued on this device would
    // produce a variance that is pure fiction.
    if (!canRunOffline('day_close') && !navigator.onLine) {
        declareError.value =
            'You are offline. The drawer can only be closed with a connection, so the expected cash is accurate.';

        return;
    }

    const queued = await Offline.pendingCount();
    if (queued > 0) {
        declareError.value = `${queued} sale(s) are still waiting to sync. Let them upload before closing, or the variance will be wrong.`;

        return;
    }

    declaring.value = true;
    declareError.value = '';
    try {
        const res = await RegisterApi.declare(session.value.id, {
            declared_cash: toPaisa(declareForm.value.declared_cash || 0),
            notes: declareForm.value.notes || null,
        });
        session.value = res.data;
        declarePanel.value = false;
        declareForm.value = { declared_cash: '', notes: '' };
    } catch (e) {
        declareError.value = message(e, 'Failed to submit the count.');
    } finally {
        declaring.value = false;
    }
}

const busyCancel = ref(null);

/** Scrap a drawer opened for the wrong cashier before they took it up. */
async function cancelDrawer(session) {
    busyCancel.value = session.id;
    error.value = '';
    try {
        await RegisterApi.cancel(session.id);
        await load();
    } catch (e) {
        error.value = message(e, 'Could not cancel that drawer.');
    } finally {
        busyCancel.value = null;
    }
}

function startClose(target) {
    closeTarget.value = target;
    // Pre-filled with what the cashier declared; a manager who recounts can
    // overwrite it, and both numbers stay on the record.
    closeForm.value = {
        counted_cash: target.declared_cash != null ? (target.declared_cash / 100).toFixed(2) : '',
        notes: '',
    };
    closeUndeclared.value = target.status !== 'awaiting_close';
    closeError.value = '';
}

async function confirmClose() {
    closing.value = true;
    closeError.value = '';
    try {
        const res = await RegisterApi.close(closeTarget.value.id, {
            counted_cash: closeForm.value.counted_cash === ''
                ? null
                : toPaisa(closeForm.value.counted_cash),
            notes: closeForm.value.notes || null,
        });
        report.value = { summary: res.data, kind: 'Z' };
        closeTarget.value = null;
        await load();
    } catch (e) {
        closeError.value = message(e, 'Failed to close the drawer.');
    } finally {
        closing.value = false;
    }
}

const movementLabel = (t) => MOVEMENT_TYPES.find((m) => m.value === t)?.label || t;
const varianceClass = (v) => (v === 0 ? 'text-foreground' : v < 0 ? 'text-destructive' : 'text-emerald-600');

/** What a manager would find in the drawer right now, for the close dialog. */
const closeExpected = computed(() => closeTarget.value?.expected_cash ?? null);
const closeVariance = computed(() => {
    if (closeExpected.value === null || closeForm.value.counted_cash === '') return null;

    return toPaisa(closeForm.value.counted_cash) - closeExpected.value;
});

// Table columns (the shared DataTable). The loading view uses the table's own
// skeleton rows under six blank headers.
const skeletonColumns = Array.from({ length: 6 }, (_, index) => ({ key: `skeleton-${index}`, label: '' }));
const otherDrawerColumns = [
    { key: 'session', label: 'Session' },
    { key: 'cashier', label: 'Cashier' },
    { key: 'state', label: 'State' },
    { key: 'declared', label: 'Declared', numeric: true },
    { key: 'expected', label: 'Expected', numeric: true },
    { key: 'variance', label: 'Variance', numeric: true },
];
const recentColumns = [
    { key: 'session', label: 'Session' },
    { key: 'cashier', label: 'Cashier' },
    { key: 'variance', label: 'Variance', numeric: true },
];
const closedShiftColumns = [
    { key: 'session', label: 'Session' },
    { key: 'business_date', label: 'Business date' },
    { key: 'variance', label: 'Variance', numeric: true },
];
</script>

<template>
    <div class="mx-auto">
        <div class="mb-4 flex items-center gap-2">
            <Wallet class="size-6 text-primary" />
            <h1 class="text-xl font-semibold">Petty cash</h1>
        </div>

        <p v-if="error" class="mb-3 rounded-lg bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ error }}</p>

        <!-- Loading skeleton: KPI placeholders plus an empty table shell, so
             the page keeps its real shape instead of flashing bare text. -->
        <div v-if="loading" class="space-y-5">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div class="space-y-2">
                    <div class="h-6 w-64 animate-pulse rounded bg-muted"></div>
                    <div class="h-4 w-80 animate-pulse rounded bg-muted"></div>
                </div>
                <div class="h-9 w-36 animate-pulse rounded-lg bg-muted"></div>
            </div>
            <KpiGrid :cols="4">
                <KpiCard v-for="n in 4" :key="n" label="&nbsp;" loading />
            </KpiGrid>
            <DataTable :columns="skeletonColumns" :rows="[]" loading :page-size="0" />
        </div>

        <template v-if="!loading">
            <!-- Legacy session detail is intentionally kept out of the index. -->
            <div v-if="false">

            <!-- Nothing assigned -->
            <div v-if="!session" class="mb-4 rounded-xl border bg-card p-5 shadow-sm">
                <div class="flex items-start gap-3">
                    <Hourglass class="mt-0.5 size-5 shrink-0 text-muted-foreground" />
                    <div>
                        <h2 class="font-medium">No petty-cash session assigned</h2>
                        <p class="mt-1 text-sm text-muted-foreground">
                            A manager assigns your petty cash with its starting cash. Until they do, the till
                            cannot take an order.
                        </p>
                    </div>
                </div>
            </div>

            <!-- Pending: the cashier counts the float -->
            <div v-else-if="status === 'pending'" class="mb-4 rounded-xl border bg-card p-5 shadow-sm">
                <div class="mb-3 flex items-center gap-2">
                    <span class="badge-warning">Waiting on you</span>
                    <span class="font-medium">Session #{{ session.id }}</span>
                </div>
                <p class="mb-4 text-sm text-muted-foreground">
                    <span class="font-medium text-foreground">{{ session.opened_by || 'A manager' }}</span>
                    put <span class="font-medium text-foreground">{{ format(session.opening_float) }}</span>
                    in this drawer. Count it and enter what is actually there — if the two do not match, the
                    difference is recorded and you can still start selling.
                </p>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="label">Cash you counted (Rs)</label>
                        <NumberInput v-model="verifyForm.counted_float" min="0" step="0.01" placeholder="0.00" />
                    </div>
                    <div>
                        <label class="label">Notes <span class="text-muted-foreground">(optional)</span></label>
                        <input v-model="verifyForm.notes" class="input" placeholder="" />
                    </div>
                    <div class="sm:col-span-2">
                        <p v-if="verifyError" class="mb-2 text-xs text-destructive">{{ verifyError }}</p>
                        <button
                            class="btn-primary w-full sm:w-auto"
                            :disabled="verifying || verifyForm.counted_float === ''"
                            @click="verifyFloat"
                        >
                            <Loader2 v-if="verifying" class="size-4 animate-spin" />
                            <UserCheck v-else class="size-4" />
                            Confirm float and start shift
                        </button>
                    </div>
                </div>
            </div>

            <!-- Awaiting close: the cashier has declared -->
            <div v-else-if="status === 'awaiting_close'" class="mb-4 rounded-xl border bg-card p-5 shadow-sm">
                <div class="mb-3 flex items-center gap-2">
                    <span class="badge-warning">Waiting on a manager</span>
                    <span class="font-medium">Session #{{ session.id }}</span>
                </div>
                <p class="text-sm text-muted-foreground">
                    You declared <span class="font-medium text-foreground">{{ format(session.declared_cash) }}</span>
                    at {{ session.declared_at }}. A manager will verify the cash and close the drawer.
                    You cannot take further orders on this session.
                </p>
            </div>

            <!-- Open: the shift is running -->
            <div v-else-if="status === 'open'" class="mb-4 space-y-4">
                <div class="rounded-xl border bg-card p-5 shadow-sm">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <div class="flex items-center gap-2">
                                <span class="badge-success">Open</span>
                                <span class="font-medium">Session #{{ session.id }}</span>
                            </div>
                            <dl class="mt-3 grid grid-cols-2 gap-x-8 gap-y-1 text-sm sm:grid-cols-3">
                                <div><dt class="text-muted-foreground">Cashier</dt><dd>{{ session.cashier || '—' }}</dd></div>
                                <div><dt class="text-muted-foreground">Opened by</dt><dd>{{ session.opened_by || '—' }}</dd></div>
                                <div><dt class="text-muted-foreground">Terminal</dt><dd>{{ session.terminal || '—' }}</dd></div>
                                <div><dt class="text-muted-foreground">Business date</dt><dd>{{ session.business_date }}</dd></div>
                                <div><dt class="text-muted-foreground">Source</dt><dd>{{ session.source_account ? `${session.source_account.code} — ${session.source_account.name}` : 'Post at close' }}</dd></div>
                                <div><dt class="text-muted-foreground">Float set</dt><dd>{{ format(session.opening_float) }}</dd></div>
                                <div>
                                    <dt class="text-muted-foreground">Float counted</dt>
                                    <dd>
                                        {{ format(session.counted_float ?? session.opening_float) }}
                                        <span
                                            v-if="session.float_variance"
                                            class="ml-1 text-xs"
                                            :class="varianceClass(session.float_variance)"
                                        >({{ session.float_variance > 0 ? '+' : '' }}{{ format(session.float_variance) }})</span>
                                    </dd>
                                </div>
                            </dl>
                        </div>
                        <div class="flex gap-2">
                            <button v-if="mayClose" class="btn-outline" :disabled="loadingReport" @click="showXReport(session.id)">
                                <Loader2 v-if="loadingReport" class="size-4 animate-spin" /><Printer v-else class="size-4" />
                                X-report
                            </button>
                            <button v-if="mayMove" class="btn-outline" @click="movementDialog = true">
                                <ArrowLeftRight class="size-4" /> Cash movement
                            </button>
                            <button v-if="mayDeclare" class="btn-primary" @click="declarePanel = true">
                                <Lock class="size-4" /> Close my shift
                            </button>
                        </div>
                    </div>
                </div>

                <div class="grid gap-4 md:grid-cols-2">
                    <!-- Add a cash movement -->
                    <div v-if="false" class="rounded-xl border bg-card p-5 shadow-sm">
                        <h2 class="mb-3 font-medium">Record cash movement</h2>
                        <div class="space-y-3">
                            <div>
                                <label class="label">Type</label>
                                <SearchableSelect v-model="moveForm.type" :options="movementOptions" :clearable="false" />
                            </div>
                            <div>
                                <label class="label">Amount (Rs)</label>
                                <NumberInput v-model="moveForm.amount" min="0" step="0.01" placeholder="0.00" />
                            </div>
                            <div>
                                <label class="label">Reason <span class="text-muted-foreground">(optional)</span></label>
                                <input v-model="moveForm.reason" class="input" placeholder="" />
                            </div>
                            <p v-if="moveError" class="text-xs text-destructive">{{ moveError }}</p>
                            <button class="btn-outline w-full" :disabled="addingMovement || !moveForm.amount" @click="addMovement">
                                <Loader2 v-if="addingMovement" class="size-4 animate-spin" /><Plus v-else class="size-4" />
                                Add movement
                            </button>
                        </div>
                    </div>

                    <!-- Ledger -->
                    <div class="rounded-xl border bg-card p-5 shadow-sm" :class="mayMove ? '' : 'md:col-span-2'">
                        <h2 class="mb-3 font-medium">Cash movements</h2>
                        <p v-if="!movements.length" class="text-sm text-muted-foreground">No movements recorded.</p>
                        <ul v-else class="divide-y">
                            <li v-for="m in movements" :key="m.id" class="flex items-center justify-between gap-2 py-2">
                                <div class="flex items-center gap-2">
                                    <ArrowDownCircle v-if="m.direction === 'in'" class="size-4 text-emerald-600" />
                                    <ArrowUpCircle v-else class="size-4 text-destructive" />
                                    <div>
                                        <div class="text-sm font-medium">{{ movementLabel(m.type) }}</div>
                                        <div class="text-xs text-muted-foreground">{{ m.reason || m.created_at }}</div>
                                    </div>
                                </div>
                                <span class="text-sm font-medium" :class="m.direction === 'in' ? 'text-emerald-600' : 'text-destructive'">
                                    {{ m.direction === 'in' ? '+' : '−' }}{{ format(m.amount) }}
                                </span>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>

            </div>

            <!-- ============ Petty-cash index ============ -->
            <div class="space-y-5">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h2 class="text-lg font-semibold tracking-tight">Petty-cash assignments</h2>
                        <p class="text-sm text-muted-foreground">Review every employee assignment, reconcile it, and close it from one place.</p>
                    </div>
                    <button v-if="mayOpen" class="btn-primary" @click="createDialog = true">
                        <Plus class="size-4" /> New petty cash
                    </button>
                </div>

                <KpiGrid :cols="4">
                    <KpiCard label="All assignments" :value="sessions.length" tone="primary" :icon="Wallet" sub="shown in this register" :loading="loading" />
                    <KpiCard label="Active" :value="liveCount" tone="success" :icon="CircleCheck" sub="draft, active and handed in" :loading="loading" />
                    <KpiCard label="Ready to close" :value="awaitingCount" :tone="awaitingCount ? 'warning' : 'muted'" :icon="Clock3" sub="employee count submitted" :loading="loading" />
                    <KpiCard label="Cash assigned" :value="pettyCashHeld" money tone="info" :icon="CircleDollarSign" sub="across live assignments" :loading="loading" />
                </KpiGrid>

                <FilterBar v-if="activeTab === 'petty-cash'" v-model="filters" :fields="filterFields" />

                <div class="border-b">
                    <button class="tab" :class="activeTab === 'petty-cash' ? 'tab-active' : ''" @click="activeTab = 'petty-cash'">Petty cash</button>
                    <button class="tab" :class="activeTab === 'movements' ? 'tab-active' : ''" @click="activeTab = 'movements'">Cash movements <span v-if="movements.length" class="tab-count">{{ movements.length }}</span></button>
                </div>

                <DataTable
                    v-if="activeTab === 'petty-cash'"
                    :columns="columns"
                    :rows="filteredSessions"
                    :loading="loading"
                    actions
                    item-label="petty-cash assignments"
                    empty="No petty-cash assignments match these filters."
                >
                    <template #cell-id="{ row: item }">
                        <div class="font-medium">#{{ item.id }}</div>
                        <div class="text-xs text-muted-foreground">{{ item.terminal || 'No terminal' }}</div>
                    </template>
                    <template #cell-cashier="{ row: item }">
                        <div class="font-medium">{{ item.cashier || '—' }}</div>
                        <div v-if="item.is_mine" class="text-xs text-muted-foreground">Your assignment</div>
                    </template>
                    <template #cell-source="{ row: item }">
                        <span v-if="item.source_account">{{ item.source_account.code }} — {{ item.source_account.name }}</span>
                        <span v-else class="text-muted-foreground">Post at close</span>
                    </template>
                    <template #cell-opening_float="{ row: item }">{{ format(item.opening_float) }}</template>
                    <template #cell-expected_cash="{ row: item }">{{ item.expected_cash !== null ? format(item.expected_cash) : '—' }}</template>
                    <template #cell-live_variance="{ row: item }">
                        <span v-if="tableVariance(item) !== null" class="font-medium" :class="varianceClass(tableVariance(item))">
                            {{ tableVariance(item) > 0 ? '+' : '' }}{{ format(tableVariance(item)) }}
                        </span>
                        <span v-else class="text-muted-foreground">—</span>
                    </template>
                    <template #cell-status="{ row: item }"><span class="badge" :class="statusClass(item.status)">{{ statusLabel(item.status) }}</span></template>
                    <template #actions="{ row: item }">
                        <div class="flex justify-end gap-1.5">
                        <button v-if="item.is_mine && item.status === 'pending'" class="btn-primary !h-7 !px-2 text-xs" @click="verifyDialog = true">Verify</button>
                        <button v-else-if="item.is_mine && item.status === 'open' && mayDeclare" class="btn-primary !h-7 !px-2 text-xs" @click="declarePanel = true">Declare</button>
                        <button v-if="mayClose" class="btn-outline !h-7 !w-7 !px-0" :disabled="loadingReport" title="Open report" @click="showXReport(item.id)">
                            <Loader2 v-if="loadingReport" class="size-3.5 animate-spin" /><Printer v-else class="size-3.5" />
                        </button>
                        <button v-if="mayClose && item.status !== 'closed' && item.status !== 'pending'" class="btn-primary !h-7 !px-2 text-xs" @click="startClose(item)">Close</button>
                        <button v-else-if="mayOpen && item.status === 'pending'" class="btn-outline !h-7 !px-2 text-xs text-destructive" :disabled="busyCancel === item.id" @click="cancelDrawer(item)">
                            {{ busyCancel === item.id ? 'Cancelling…' : 'Cancel draft' }}
                        </button>
                        <span v-else class="text-xs text-muted-foreground">—</span>
                        </div>
                    </template>
                </DataTable>

                <div v-else class="space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div><h3 class="font-semibold">Cash movements</h3><p class="text-sm text-muted-foreground">Movements for your current petty-cash assignment.</p></div>
                        <button v-if="session?.status === 'open' && mayMove" class="btn-primary" @click="movementDialog = true"><Plus class="size-4" /> Record movement</button>
                    </div>
                    <DataTable :columns="movementColumns" :rows="movements" item-label="cash movements" empty="No cash movements have been recorded for your current assignment.">
                        <template #cell-type="{ row: movement }">{{ movementLabel(movement.type) }}</template>
                        <template #cell-direction="{ row: movement }"><span class="badge" :class="movement.direction === 'in' ? 'badge-success' : 'badge-outline'">{{ movement.direction === 'in' ? 'Cash in' : 'Cash out' }}</span></template>
                        <template #cell-amount="{ row: movement }"><span :class="movement.direction === 'in' ? 'text-emerald-600' : 'text-destructive'">{{ movement.direction === 'in' ? '+' : '−' }}{{ format(movement.amount) }}</span></template>
                    </DataTable>
                </div>

                <!-- Drawers waiting to be verified and closed -->
                <div v-if="false" class="rounded-xl border bg-card p-5 shadow-sm">
                        <h2 class="mb-1 flex items-center gap-2 font-medium">
                        <ShieldCheck class="size-5 text-primary" /> Active petty cash
                    </h2>
                    <p class="mb-3 text-sm text-muted-foreground">
                        Every assignment still in play. One that has been handed in shows the employee's
                        count; one that has not can still be closed — you count it yourself.
                    </p>
                    <p v-if="!otherDrawers.length" class="text-sm text-muted-foreground">No active petty-cash assignments.</p>
                    <DataTable v-else :columns="otherDrawerColumns" :rows="otherDrawers" :page-size="0" max-height="" actions item-label="assignments">
                        <template #cell-session="{ row: s }">
                            #{{ s.id }}
                            <div class="text-xs text-muted-foreground">{{ s.business_date }}</div>
                        </template>
                        <template #cell-cashier="{ row: s }">{{ s.cashier || '—' }}</template>
                        <template #cell-state="{ row: s }">
                            <span v-if="s.status === 'awaiting_close'" class="badge-warning">Handed in</span>
                            <span v-else-if="s.status === 'pending'" class="badge-outline">Not started</span>
                            <span v-else class="badge-success">Selling</span>
                        </template>
                        <template #cell-declared="{ row: s }">{{ s.declared_cash !== null ? format(s.declared_cash) : '—' }}</template>
                        <template #cell-expected="{ row: s }">{{ s.expected_cash !== null ? format(s.expected_cash) : '—' }}</template>
                        <template #cell-variance="{ row: s }">
                            <span
                                class="font-medium"
                                :class="s.expected_cash !== null && s.declared_cash !== null ? varianceClass(s.declared_cash - s.expected_cash) : ''"
                            >{{ s.expected_cash !== null && s.declared_cash !== null ? format(s.declared_cash - s.expected_cash) : '—' }}</span>
                        </template>
                        <template #actions="{ row: s }">
                            <button
                                v-if="s.status !== 'pending'"
                                class="btn-primary !h-8"
                                @click="startClose(s)"
                            >
                                {{ s.status === 'awaiting_close' ? 'Verify & close' : 'Count & close' }}
                            </button>
                            <button
                                v-else
                                class="btn-outline !h-8 text-destructive"
                                :disabled="busyCancel === s.id"
                                @click="cancelDrawer(s)"
                            >
                                {{ busyCancel === s.id ? 'Cancelling…' : 'Cancel' }}
                            </button>
                        </template>
                    </DataTable>
                </div>

                <div class="grid gap-4 md:grid-cols-2">
                    <!-- Open a drawer for a cashier -->
                    <div v-if="false" id="new-petty-cash" class="rounded-xl border bg-card p-5 shadow-sm">
                        <h2 class="mb-1 font-medium">Assign petty cash</h2>
                        <p class="mb-4 text-sm text-muted-foreground">
                            Assign the amount to an employee. A Cash/Bank source posts the advance at verification;
                            no source keeps it unposted until close. They confirm the amount before the till can sell.
                        </p>
                        <div class="space-y-3">
                            <div>
                                <label class="label">Cashier</label>
                                <SearchableSelect v-model="openForm.cashier_id" :options="employeeOptions" :clearable="false" placeholder="Choose a cashier…" />
                            </div>
                            <div>
                                <label class="label">Opening float (Rs)</label>
                                <NumberInput v-model="openForm.opening_float" min="0" step="0.01" placeholder="0.00" />
                            </div>
                            <div>
                                <label class="label">Accounting source <span class="text-muted-foreground">(optional)</span></label>
                                <SearchableSelect
                                    v-model="openForm.source_account_id"
                                    :options="sourceAccountOptions"
                                    any-label="No source — post at close"
                                    placeholder="No source — post at close"
                                />
                            </div>
                            <div>
                                <label class="label">Terminal <span class="text-muted-foreground">(optional)</span></label>
                                <input v-model="openForm.terminal" class="input" placeholder="e.g. Front counter" />
                            </div>
                            <div>
                                <label class="label">Notes <span class="text-muted-foreground">(optional)</span></label>
                                <input v-model="openForm.notes" class="input" placeholder="" />
                            </div>
                            <p v-if="openError" class="text-xs text-destructive">{{ openError }}</p>
                            <button
                                class="btn-primary w-full"
                                :disabled="opening || !openForm.cashier_id || openForm.opening_float === ''"
                                @click="openForCashier"
                            >
                                <Loader2 v-if="opening" class="size-4 animate-spin" /><Wallet v-else class="size-4" />
                                Create petty cash
                            </button>
                        </div>
                    </div>

                    <!-- Recently closed -->
                    <div v-if="false" class="rounded-xl border bg-card p-5 shadow-sm" :class="mayOpen ? '' : 'md:col-span-2'">
                        <h2 class="mb-3 font-medium">Recently closed</h2>
                        <p v-if="!recent.length" class="text-sm text-muted-foreground">No closed sessions yet.</p>
                        <DataTable v-else :columns="recentColumns" :rows="recent" :page-size="0" max-height="" item-label="sessions">
                            <template #cell-session="{ row: s }">
                                #{{ s.id }}
                                <div class="text-xs text-muted-foreground">{{ s.business_date }}</div>
                            </template>
                            <template #cell-cashier="{ row: s }">{{ s.cashier || '—' }}</template>
                            <template #cell-variance="{ row: s }">
                                <span class="font-medium" :class="varianceClass(s.variance || 0)">{{ format(s.variance || 0) }}</span>
                            </template>
                        </DataTable>
                    </div>
                </div>
            </div>

            <!-- A cashier still gets their own closed history. -->
            <div v-if="false" class="rounded-xl border bg-card p-5 shadow-sm">
                <h2 class="mb-3 font-medium">Your closed shifts</h2>
                <DataTable :columns="closedShiftColumns" :rows="recent" :page-size="0" max-height="" item-label="shifts" empty="No closed shifts yet.">
                    <template #cell-session="{ row: s }">#{{ s.id }}</template>
                    <template #cell-variance="{ row: s }">
                        <span class="font-medium" :class="varianceClass(s.variance || 0)">{{ format(s.variance || 0) }}</span>
                    </template>
                </DataTable>
            </div>
        </template>

        <!-- ============ Cashier: verify assigned petty cash ============ -->
        <Teleport to="body">
            <div v-if="verifyDialog" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4 sm:items-center" @click.self="verifyDialog = false">
                <div class="relative sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto rounded-xl border bg-card p-5 shadow-lg">
                    <div class="mb-4 flex items-center justify-between"><div><h2 class="flex items-center gap-2 font-semibold"><UserCheck class="size-5 text-primary" /> Verify petty cash</h2><p class="mt-1 text-sm text-muted-foreground">Count the cash received before starting sales.</p></div><button class="btn-ghost !h-8 !w-8 !px-0" @click="verifyDialog = false"><X class="size-4" /></button></div>
                    <div class="space-y-3"><div><label class="label">Cash counted (Rs)</label><NumberInput v-model="verifyForm.counted_float" min="0" step="0.01" placeholder="0.00" autofocus /></div><div><label class="label">Notes <span class="text-muted-foreground">(optional)</span></label><input v-model="verifyForm.notes" class="input" /></div><p v-if="verifyError" class="text-xs text-destructive">{{ verifyError }}</p><div class="flex flex-wrap justify-end gap-2"><button class="btn-outline" @click="verifyDialog = false">Cancel</button><button class="btn-primary" :disabled="verifying || verifyForm.counted_float === ''" @click="verifyFloat"><Loader2 v-if="verifying" class="size-4 animate-spin" /><UserCheck v-else class="size-4" /> Verify &amp; start</button></div></div>
                </div>
            </div>
        </Teleport>

        <!-- ============ Manager: create petty cash ============ -->
        <Teleport to="body">
            <div v-if="createDialog" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4 sm:items-center" @click.self="createDialog = false">
                <div class="sm:max-h-[90vh] w-full max-w-4xl sm:overflow-y-auto rounded-xl border bg-card p-6 shadow-lg">
                    <div class="mb-1 flex items-center justify-between">
                        <div>
                            <h2 class="flex items-center gap-2 font-semibold"><Wallet class="size-5 text-primary" /> Create petty cash</h2>
                            <p class="mt-1 text-sm text-muted-foreground">Assign cash to an employee and choose how it is funded.</p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="createDialog = false"><X class="size-4" /></button>
                    </div>
                    <div class="mt-6 grid gap-5 md:grid-cols-2">
                        <div>
                            <label class="label">Employee</label>
                            <SearchableSelect v-model="openForm.cashier_id" :options="employeeOptions" placeholder="Choose an employee" any-label="Choose an employee" />
                        </div>
                        <div>
                            <label class="label">Amount (Rs)</label>
                            <NumberInput v-model="openForm.opening_float" min="0" step="0.01" placeholder="0.00" />
                        </div>
                        <div>
                            <label class="label">Accounting source <span class="text-muted-foreground">(optional)</span></label>
                            <SearchableSelect v-model="openForm.source_account_id" :options="sourceAccountOptions" placeholder="No source — post at close" any-label="No source — post at close" />
                        </div>
                        <div>
                            <label class="label">Terminal <span class="text-muted-foreground">(optional)</span></label>
                            <input v-model="openForm.terminal" class="input" placeholder="e.g. Front counter" />
                        </div>
                        <div class="md:col-span-2">
                            <label class="label">Notes <span class="text-muted-foreground">(optional)</span></label>
                            <textarea v-model="openForm.notes" class="input min-h-24 py-2" placeholder="Add a reason or handover note…"></textarea>
                        </div>
                    </div>
                    <p v-if="openError" class="mt-3 text-xs text-destructive">{{ openError }}</p>
                    <div class="mt-6 flex flex-col gap-3 border-t pt-5 sm:flex-row sm:items-center sm:justify-between"><p class="text-xs text-muted-foreground">A selected source posts on verification. Without one, it posts at close.</p><div class="flex flex-wrap justify-end gap-2"><button class="btn-outline" @click="createDialog = false">Cancel</button><button class="btn-primary" :disabled="opening || !openForm.cashier_id || openForm.opening_float === ''" @click="openForCashier"><Loader2 v-if="opening" class="size-4 animate-spin" /><Plus v-else class="size-4" /> Create petty cash</button></div></div>
                </div>
            </div>
        </Teleport>

        <!-- ============ Cashier: cash movement ============ -->
        <Teleport to="body">
            <div v-if="movementDialog" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4 sm:items-center" @click.self="movementDialog = false">
                <div class="relative sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto rounded-xl border bg-card p-5 shadow-lg">
                    <div class="mb-4 flex items-center justify-between"><div><h2 class="flex items-center gap-2 font-semibold"><ArrowLeftRight class="size-5 text-primary" /> Cash movement</h2><p class="mt-1 text-sm text-muted-foreground">Record an adjustment against your active petty cash.</p></div><button class="btn-ghost !h-8 !w-8 !px-0" @click="movementDialog = false"><X class="size-4" /></button></div>
                    <div class="space-y-3">
                        <div><label class="label">Type</label><SearchableSelect v-model="moveForm.type" :options="movementOptions" :clearable="false" /></div>
                        <div><label class="label">Amount (Rs)</label><NumberInput v-model="moveForm.amount" min="0" step="0.01" placeholder="0.00" /></div>
                        <div><label class="label">Reason <span class="text-muted-foreground">(optional)</span></label><input v-model="moveForm.reason" class="input" /></div>
                        <p v-if="moveError" class="text-xs text-destructive">{{ moveError }}</p>
                        <div class="flex flex-wrap justify-end gap-2"><button class="btn-outline" @click="movementDialog = false">Cancel</button><button class="btn-primary" :disabled="addingMovement || !moveForm.amount" @click="addMovement"><Loader2 v-if="addingMovement" class="size-4 animate-spin" /><Plus v-else class="size-4" /> Save movement</button></div>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- ============ Cashier: declare the blind count ============ -->
        <Teleport to="body">
            <div
                v-if="declarePanel"
                class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4 sm:items-center"
                @click.self="declarePanel = false"
            >
                <div class="relative sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto rounded-xl border bg-card p-5 shadow-lg">
                    <div class="mb-3 flex items-center justify-between">
                        <h2 class="flex items-center gap-2 font-medium">
                            <Lock class="size-5 text-primary" /> Close my shift
                        </h2>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="declarePanel = false"><X class="size-4" /></button>
                    </div>
                    <p class="mb-4 text-sm text-muted-foreground">
                        Count everything in the drawer and enter the total. You will not be shown what it
                        should be — a manager checks that and closes the drawer.
                    </p>
                    <RiderCashHandovers :handovers="session?.handovers" class="mb-4" />
                    <div class="space-y-3">
                        <div>
                            <label class="label">Cash counted (Rs)</label>
                            <NumberInput v-model="declareForm.declared_cash" min="0" step="0.01" placeholder="0.00" autofocus />
                        </div>
                        <div>
                            <label class="label">Notes <span class="text-muted-foreground">(optional)</span></label>
                            <input v-model="declareForm.notes" class="input" placeholder="" />
                        </div>
                        <p v-if="declareError" class="text-xs text-destructive">{{ declareError }}</p>
                        <div class="flex gap-2">
                            <button class="btn-outline flex-1" @click="declarePanel = false">Cancel</button>
                            <button
                                class="btn-primary flex-1"
                                :disabled="declaring || declareForm.declared_cash === ''"
                                @click="declareCount"
                            >
                                <Loader2 v-if="declaring" class="size-4 animate-spin" /><Lock v-else class="size-4" />
                                Submit count
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- ============ Manager: verify and close ============ -->
        <Teleport to="body">
            <div
                v-if="closeTarget"
                class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4 sm:items-center"
                @click.self="closeTarget = null"
            >
                <div class="relative sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto rounded-xl border bg-card p-5 shadow-lg">
                    <div class="mb-3 flex items-center justify-between">
                        <h2 class="flex items-center gap-2 font-medium">
                            <ShieldCheck class="size-5 text-primary" /> Verify &amp; close
                        </h2>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="closeTarget = null"><X class="size-4" /></button>
                    </div>

                    <p
                        v-if="closeUndeclared"
                        class="mb-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-700"
                    >
                        This cashier has not handed their drawer in, so there is no count to check
                        against. Count it yourself — the close is recorded as having had no cashier
                        declaration.
                    </p>
                    <RiderCashHandovers :handovers="closeTarget.handovers" class="mb-4" />

                    <dl class="mb-4 space-y-1 rounded-lg bg-muted/50 p-3 text-sm">
                        <div class="flex justify-between"><dt class="text-muted-foreground">Cashier</dt><dd>{{ closeTarget.cashier || '—' }}</dd></div>
                        <!-- Same lines as the Z: counted float + sales + in - out = expected. -->
                        <div class="flex justify-between">
                            <dt class="text-muted-foreground">Opening float (counted)</dt>
                            <dd>{{ format(closeTarget.counted_float ?? closeTarget.opening_float ?? 0) }}</dd>
                        </div>
                        <div v-if="closeTarget.counted_float !== null && closeTarget.counted_float !== closeTarget.opening_float" class="flex justify-between text-xs">
                            <dt class="text-muted-foreground">Float issued</dt><dd class="text-muted-foreground">{{ format(closeTarget.opening_float || 0) }}</dd>
                        </div>
                        <div class="flex justify-between"><dt class="text-muted-foreground">Cash sales</dt><dd>{{ closeTarget.cash_sales !== null ? format(closeTarget.cash_sales) : '—' }}</dd></div>
                        <div class="flex justify-between"><dt class="text-muted-foreground">Cash in</dt><dd>{{ closeTarget.cash_in !== null ? format(closeTarget.cash_in) : '—' }}</dd></div>
                        <div class="flex justify-between"><dt class="text-muted-foreground">Cash out</dt><dd>{{ closeTarget.cash_out !== null ? '−' + format(closeTarget.cash_out) : '—' }}</dd></div>
                        <div class="flex justify-between border-t pt-1">
                            <dt class="text-muted-foreground">Expected in drawer</dt>
                            <dd class="font-medium">{{ closeExpected !== null ? format(closeExpected) : '—' }}</dd>
                        </div>
                        <div v-if="!closeUndeclared" class="flex justify-between">
                            <dt class="text-muted-foreground">Received from cashier</dt>
                            <dd class="font-medium">{{ format(closeTarget.declared_cash || 0) }}</dd>
                        </div>
                        <div v-if="closeVariance !== null" class="flex justify-between border-t pt-1">
                            <dt class="text-muted-foreground">Variance</dt>
                            <dd class="font-semibold" :class="varianceClass(closeVariance)">{{ format(closeVariance) }}</dd>
                        </div>
                        <div v-if="closeVariance !== null && closeVariance < 0" class="flex justify-between text-destructive">
                            <dt>Cash short</dt><dd class="font-semibold">{{ format(Math.abs(closeVariance)) }}</dd>
                        </div>
                        <div v-else-if="closeVariance !== null && closeVariance > 0" class="flex justify-between text-emerald-600">
                            <dt>Cash over</dt><dd class="font-semibold">{{ format(closeVariance) }}</dd>
                        </div>
                    </dl>

                    <div class="space-y-3">
                        <div>
                            <label class="label">Cash you accept (Rs)</label>
                            <NumberInput v-model="closeForm.counted_cash" min="0" step="0.01" />
                    <p class="mt-1 text-xs text-muted-foreground">
                                {{
                                    closeUndeclared
                                        ? 'Required — there is no declared figure to fall back on.'
                                        : 'Pre-filled with the cashier count. Change it only if you recounted; both figures stay on the record.'
                                }}
                            </p>
                        </div>
                        <div>
                            <label class="label">Notes <span class="text-muted-foreground">(optional)</span></label>
                            <input v-model="closeForm.notes" class="input" placeholder="" />
                        </div>
                        <p v-if="closeError" class="text-xs text-destructive">{{ closeError }}</p>
                        <div class="flex gap-2">
                            <button class="btn-outline flex-1" @click="closeTarget = null">Cancel</button>
                            <button
                                class="btn-primary flex-1"
                                :disabled="closing || (closeUndeclared && closeForm.counted_cash === '')"
                                @click="confirmClose"
                            >
                                <Loader2 v-if="closing" class="size-4 animate-spin" /><Lock v-else class="size-4" />
                                Close &amp; print Z
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- ============ Report modal (X / Z) ============ -->
        <Teleport to="body">
            <div v-if="report" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4 sm:items-center" @click.self="report = null">
                <div class="sm:max-h-[90vh] w-full max-w-sm sm:overflow-y-auto rounded-xl border bg-card p-5 shadow-lg">
                    <div class="mb-3 flex items-center justify-between">
                        <h2 class="font-medium">{{ report.kind === 'Z' ? 'Z-Report (session close)' : 'X-Report' }}</h2>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="report = null"><X class="size-4" /></button>
                    </div>

                    <div class="space-y-1 text-center">
                        <p class="font-semibold">{{ report.summary.session.branch || 'Register' }}</p>
                        <p class="text-xs text-muted-foreground">
                            Session #{{ report.summary.session.id }} · {{ report.summary.session.cashier || '—' }}
                        </p>
                        <p class="flex items-center justify-center gap-1 text-xs text-muted-foreground">
                            <CalendarDays class="size-3" /> {{ report.summary.session.business_date }}
                        </p>
                    </div>

                    <!-- Tenders -->
                    <div class="mt-4">
                        <p class="mb-1 border-b pb-1 text-xs font-semibold uppercase text-muted-foreground">Sales by tender</p>
                        <div v-if="!report.summary.tenders.length" class="py-1 text-sm text-muted-foreground">No sales.</div>
                        <div v-for="t in report.summary.tenders" :key="t.payment_method_id" class="flex justify-between py-0.5 text-sm">
                            <span>{{ t.method }} ({{ t.count }})</span><span>{{ format(t.amount) }}</span>
                        </div>
                    </div>

                    <!-- Orders -->
                    <div class="mt-4">
                        <p class="mb-1 border-b pb-1 text-xs font-semibold uppercase text-muted-foreground">Orders</p>
                        <div class="flex justify-between py-0.5 text-sm"><span>Completed</span><span>{{ report.summary.orders.count }}</span></div>
                        <div class="flex justify-between py-0.5 text-sm"><span>Voided</span><span>{{ report.summary.orders.voided }}</span></div>
                        <!-- In the order the figures add up: gross − discounts = net,
                             then what the guest paid on top of it = total. -->
                        <div class="flex justify-between py-0.5 text-sm"><span>Gross sales</span><span>{{ format(report.summary.orders.gross) }}</span></div>
                        <div class="flex justify-between py-0.5 text-sm"><span>Discounts</span><span>−{{ format(report.summary.orders.discount) }}</span></div>
                        <div class="flex justify-between py-0.5 text-sm"><span>Net sales</span><span>{{ format(report.summary.orders.net) }}</span></div>
                        <div class="flex justify-between py-0.5 text-sm"><span>Tax added</span><span>{{ format(report.summary.orders.tax_added) }}</span></div>
                        <div v-if="report.summary.orders.delivery_fees" class="flex justify-between py-0.5 text-sm"><span>Delivery fees</span><span>{{ format(report.summary.orders.delivery_fees) }}</span></div>
                        <div v-if="report.summary.orders.rounding" class="flex justify-between py-0.5 text-sm"><span>Rounding</span><span>{{ format(report.summary.orders.rounding) }}</span></div>
                        <div class="flex justify-between border-t py-1 text-sm font-semibold"><span>Total collected</span><span>{{ format(report.summary.orders.total) }}</span></div>
                        <div v-if="report.summary.orders.tax_included" class="flex justify-between py-0.5 text-xs text-muted-foreground"><span>Tax included in prices</span><span>{{ format(report.summary.orders.tax_included) }}</span></div>
                    </div>

                    <RiderCashHandovers :handovers="report.summary.handovers" class="mt-4" />


                    <!-- Cash reconciliation -->
                    <div class="mt-4">
                        <p class="mb-1 border-b pb-1 text-xs font-semibold uppercase text-muted-foreground">Cash reconciliation</p>
                        <div v-if="report.summary.cash.float_variance" class="flex justify-between py-0.5 text-xs text-muted-foreground"><span>Float issued</span><span>{{ format(report.summary.cash.issued_float) }}</span></div>
                        <div class="flex justify-between py-0.5 text-sm"><span>{{ report.summary.cash.float_variance ? 'Opening float (counted)' : 'Opening float' }}</span><span>{{ format(report.summary.cash.opening_float) }}</span></div>
                        <div class="flex justify-between py-0.5 text-sm"><span>Cash sales</span><span>{{ format(report.summary.cash.cash_sales) }}</span></div>
                        <div class="flex justify-between py-0.5 text-sm"><span>Cash in</span><span>{{ format(report.summary.cash.cash_in) }}</span></div>
                        <div class="flex justify-between py-0.5 text-sm"><span>Cash out</span><span>−{{ format(report.summary.cash.cash_out) }}</span></div>
                        <div class="flex justify-between border-t py-1 text-sm font-semibold"><span>Expected in drawer</span><span>{{ format(report.summary.cash.expected) }}</span></div>
                        <template v-if="report.summary.cash.counted !== null">
                            <div class="flex justify-between py-0.5 text-sm"><span>Counted</span><span>{{ format(report.summary.cash.counted) }}</span></div>
                            <div class="flex justify-between py-0.5 text-sm font-semibold" :class="varianceClass(report.summary.cash.variance)">
                                <span>Variance</span><span>{{ format(report.summary.cash.variance) }}</span>
                            </div>
                        </template>
                    </div>

                    <button class="btn-primary mt-5 w-full" @click="report = null">Done</button>
                </div>
            </div>
        </Teleport>
    </div>
</template>
