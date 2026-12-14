<script setup>
import { localToday } from '@/lib/dates';
import { ref, computed, onMounted } from 'vue';
import { AccountingApi } from '@/lib/admin';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import NumberInput from '@/components/NumberInput.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import { PiggyBank, Banknote, TrendingUp, Loader2, ArrowDownToLine, ArrowUpFromLine } from 'lucide-vue-next';
import DatePicker from '@/components/DatePicker.vue';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Owner capital (mirrors the inventory-pos Capital screen's Investment and
 * Withdraw tabs). Putting money in credits Owner's Capital; taking it out is
 * charged to Owner's Drawings. Both are ordinary journal postings, so they
 * show up everywhere the ledger does.
 */
const { format } = useMoney();

const tab = ref('opening');
const payload = ref(null);
const loading = ref(true);
const error = autoHideRef('');
const busy = ref(false);

const form = ref({ date: '', amount_rs: 0, cash_account_code: '', note: '' });

/* ---- Opening balance worksheet ----------------------------------------- */

const opening = ref(null);
const openingError = autoHideRef('');
const openingBusy = ref(false);
const finalizeConfirm = ref(false);
// account id -> amount in Rs as typed (kept as strings so the input is free).
const amounts = ref({});

const TYPE_GROUPS = [
    { type: 'asset', label: 'Assets' },
    { type: 'liability', label: 'Liabilities' },
    { type: 'equity', label: 'Equity' },
];

onMounted(() => {
    load();
    loadOpening();
});

async function loadOpening() {
    openingError.value = '';
    try {
        opening.value = await AccountingApi.capitalOpening();
        hydrateAmounts(opening.value.accounts ?? []);
    } catch (e) {
        openingError.value = e.response?.data?.message || 'Could not load opening balances.';
    }
}

function hydrateAmounts(accounts) {
    const map = {};
    for (const a of accounts) map[a.id] = (a.amount / 100).toFixed(2);
    amounts.value = map;
}

const openingEntry = computed(() => opening.value?.entry ?? null);
const openingIsDraft = computed(() => openingEntry.value?.status === 'draft');
const openingAccounts = computed(() => opening.value?.accounts ?? []);
const openingGroups = computed(() =>
    TYPE_GROUPS.map((g) => ({ ...g, accounts: openingAccounts.value.filter((a) => a.type === g.type) })),
);
const plug = computed(() => opening.value?.plug ?? { code: '', name: 'Opening Balance Equity' });

// Totals as they will display: live while drafting (so the auto line
// previews), the posted totals once finalized (which include the plug line
// that sits on Opening Balance Equity — outside the editable grid).
const openingDisplayTotals = computed(() => {
    if (openingIsDraft.value) return openingTotals.value;

    const t = opening.value?.totals ?? { debit: 0, credit: 0, plug_amount: 0, balanced: true };
    return { debit: t.debit, credit: t.credit, plug: t.plug_amount ?? 0, hasAny: t.debit > 0 || t.credit > 0 };
});

// Live totals while drafting — the plug row previews whatever the entered
// accounts still need on the other side.
const openingTotals = computed(() => {
    let debit = 0;
    let credit = 0;
    for (const a of openingAccounts.value) {
        const paisa = Math.round((Number(amounts.value[a.id] || 0) || 0) * 100);
        if (paisa <= 0) continue;
        if (a.normal_balance === 'debit') debit += paisa;
        else credit += paisa;
    }
    return { debit, credit, plug: debit - credit, hasAny: debit > 0 || credit > 0 };
});
const negativeAccounts = computed(() =>
    openingAccounts.value.filter((a) => Number(amounts.value[a.id] || 0) < 0),
);

const finalizeBlocked = computed(() => {
    if (negativeAccounts.value.length) return 'Fix the negative amounts first.';
    if (!openingTotals.value.hasAny) return 'Enter at least one balance.';
    return '';
});

function fmtPaisa(paisa) {
    return format(Math.abs(paisa));
}

function currentOpeningLines() {
    const lines = {};

    for (const a of openingAccounts.value) {
        const paisa = Math.round((Number(amounts.value[a.id] || 0) || 0) * 100);
        if (paisa > 0 || a.amount > 0) lines[a.id] = Math.max(0, paisa);
    }

    return lines;
}

async function saveOpening() {
    if (!opening.value) return;
    if (negativeAccounts.value.length) {
        openingError.value = `Opening amounts cannot be negative: ${negativeAccounts.value.map((a) => a.code).join(', ')}.`;
        return;
    }
    openingBusy.value = true;
    openingError.value = '';
    try {
        await AccountingApi.saveOpening({ entry_id: openingEntry.value.id, lines: currentOpeningLines() });
        await loadOpening();
    } catch (e) {
        openingError.value = e.response?.data?.message || 'Could not save the opening balances.';
    } finally {
        openingBusy.value = false;
    }
}

async function submitFinalize() {
    if (!opening.value) return;
    openingBusy.value = true;
    openingError.value = '';
    try {
        // Match the reference flow: Finalize is one action. Any values still
        // on screen are saved silently before the server posts and locks them.
        await AccountingApi.saveOpening({ entry_id: openingEntry.value.id, lines: currentOpeningLines() });
        await AccountingApi.finalizeOpening({ entry_id: openingEntry.value.id });
        finalizeConfirm.value = false;
        await loadOpening();
    } catch (e) {
        openingError.value = e.response?.data?.message || 'Could not finalize the opening balance.';
        finalizeConfirm.value = false;
    } finally {
        openingBusy.value = false;
    }
}

const investmentsColumns = [
    { key: 'reference', label: 'Entry #', sortable: true },
    { key: 'business_date', label: 'Date', sortable: true },
    { key: 'branch', label: 'Branch', sortable: true },
    { key: 'description', label: 'Note' },
    { key: 'amount', label: 'Amount', align: 'right', numeric: true, sortable: true },
];

async function load() {
    loading.value = true;
    error.value = '';
    try {
        payload.value = await AccountingApi.capital();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load capital.';
    } finally {
        loading.value = false;
    }
}

const cashOptions = computed(() =>
    (payload.value?.cash_accounts ?? []).map((a) => ({
        value: a.code,
        label: `${a.code} · ${a.name} (${format(a.balance)})`,
    })),
);

const totals = computed(() => payload.value?.totals ?? { invested: 0, withdrawn: 0 });
const net = computed(() => totals.value.invested - totals.value.withdrawn);

function resetForm() {
    form.value = {
        date: localToday(),
        amount_rs: 0,
        cash_account_code: cashOptions.value[0]?.value ?? '',
        note: '',
    };
}

function switchTab(next) {
    tab.value = next;
    resetForm();
    error.value = '';
}

async function save() {
    if (!form.value.cash_account_code || Number(form.value.amount_rs) <= 0) return;
    busy.value = true;
    error.value = '';
    const body = {
        cash_account_code: form.value.cash_account_code,
        business_date: form.value.date,
        amount: Math.round(Number(form.value.amount_rs || 0) * 100),
        note: form.value.note || null,
    };
    try {
        if (tab.value === 'investment') {
            await AccountingApi.investCapital(body);
        } else {
            await AccountingApi.withdrawCapital(body);
        }
        resetForm();
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not save that movement.';
    } finally {
        busy.value = false;
    }
}
const openingColumns = [
    { key: 'code', label: 'Code', width: 'w-20' },
    { key: 'name', label: 'Account' },
    { key: 'amount', label: 'Amount (Rs)', align: 'right' },
];
const openingRows = computed(() => openingGroups.value.flatMap((group) => [
    { groupKey: `group-${group.type}`, label: group.label },
    ...group.accounts,
]));

</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Capital</h1>
                <p v-if="payload?.branch" class="text-xs font-medium text-primary">Branch context: {{ payload.branch.name }}</p>
                <p class="text-sm text-muted-foreground">
                    Money the owner has put into the restaurant — or taken back out
                </p>
            </div>
        </div>

        <KpiGrid v-if="payload" :cols="3">
            <KpiCard label="Total Invested" :value="totals.invested" money tone="success" :icon="PiggyBank" sub="put in by the owner" />
            <KpiCard label="Total Withdrawn" :value="totals.withdrawn" money tone="warning" :icon="Banknote" sub="taken back by the owner" />
            <KpiCard
                label="Net Contributed"
                :value="net"
                money
                emphasise
                :tone="net >= 0 ? 'success' : 'danger'"
                :icon="TrendingUp"
                :sub="net >= 0 ? 'owner funds still in the business' : 'owner has drawn more than they put in'"
            />
        </KpiGrid>

        <!-- On a phone the three tabs share the row, smaller; from sm they sit at their natural size. -->
        <div class="mb-4 flex items-center gap-1 border-b">
            <button class="tab flex-1 justify-center !px-2 !text-xs sm:flex-none sm:!px-3 sm:!text-sm" :class="tab === 'opening' ? 'tab-active' : ''" @click="switchTab('opening')">
                Opening balance
            </button>
            <button class="tab flex-1 justify-center !px-2 !text-xs sm:flex-none sm:!px-3 sm:!text-sm" :class="tab === 'investment' ? 'tab-active' : ''" @click="switchTab('investment')">
                Investment
            </button>
            <button class="tab flex-1 justify-center !px-2 !text-xs sm:flex-none sm:!px-3 sm:!text-sm" :class="tab === 'withdraw' ? 'tab-active' : ''" @click="switchTab('withdraw')">
                Withdraw
            </button>
        </div>

        <p v-if="error && tab !== 'opening'" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <!-- Opening balance: what the books started with ----------------- -->
        <div v-if="tab === 'opening'" class="space-y-5">
            <p v-if="openingError" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ openingError }}</p>

            <div v-if="opening" class="card p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground">Opening balance</h2>
                        <p class="mt-1 max-w-xl text-sm text-muted-foreground">
                            What the business had on the day the books went live. Enter each balance-sheet
                            account's amount; whatever the accounts do not cover is auto-balanced to
                            <span class="font-medium text-foreground">{{ plug.code }} · {{ plug.name }}</span> when you finalize.
                        </p>
                    </div>
                    <div class="flex w-full flex-wrap items-center justify-between gap-2 sm:w-auto sm:justify-start">
                        <span v-if="openingIsDraft" class="badge badge-warning">Draft</span>
                        <span v-else class="badge badge-success">Finalized · {{ openingEntry.reference }}</span>
                        <button v-if="openingIsDraft" class="btn-ghost" @click="loadOpening">Discard changes</button>
                    </div>
                </div>

                <div v-if="openingIsDraft" class="mt-4 flex flex-wrap gap-2 text-xs text-muted-foreground">
                    <span class="rounded-md border bg-muted/40 px-2 py-1">Debits <b class="tabular-nums text-foreground">{{ fmtPaisa(openingTotals.debit) }}</b></span>
                    <span class="rounded-md border bg-muted/40 px-2 py-1">Credits <b class="tabular-nums text-foreground">{{ fmtPaisa(openingTotals.credit) }}</b></span>
                    <span
                        v-if="openingTotals.plug !== 0"
                        class="rounded-md border border-amber-300/40 bg-amber-500/10 px-2 py-1 text-amber-700"
                    >
                        Auto line: <b class="tabular-nums">{{ fmtPaisa(openingTotals.plug) }}</b> on {{ openingTotals.plug > 0 ? 'the credit side' : 'the debit side' }}
                    </span>
                    <span v-else-if="openingTotals.hasAny" class="rounded-md border bg-emerald-500/10 px-2 py-1 text-emerald-700">Balanced — no auto line needed</span>
                    <span v-else class="rounded-md border bg-muted/40 px-2 py-1">Enter balances above to see how they balance</span>
                </div>
                <p v-else class="mt-2 text-sm text-muted-foreground">
                    Posted on {{ openingEntry.posted_at ? new Date(openingEntry.posted_at).toLocaleDateString() : openingEntry.business_date }}
                    — journal {{ openingEntry.reference }}. The worksheet is locked; a mistake after this is corrected with a fresh journal entry.
                </p>

                <!-- Full-width buttons on a phone; a row from sm. -->
                <div v-if="openingIsDraft" class="mt-5 grid gap-2 sm:flex sm:flex-wrap sm:justify-end">
                    <button class="btn-outline" :disabled="openingBusy || negativeAccounts.length > 0" @click="saveOpening">Save changes</button>
                    <button class="btn-primary" :disabled="openingBusy || !!finalizeBlocked" :title="finalizeBlocked" @click="finalizeConfirm = true">
                        <Loader2 v-if="openingBusy" class="size-4 animate-spin" /> Finalize opening balance
                    </button>
                </div>
                <p v-if="openingIsDraft && finalizeBlocked && openingTotals.hasAny" class="mt-2 text-right text-xs text-muted-foreground">
                    {{ finalizeBlocked }} Finalizing saves the values currently shown and cannot be undone.
                </p>
            </div>

            <!-- The worksheet is its own table card: nesting it inside a
                 padded card cost a phone two gutters' worth of width. The
                 height cap only applies from sm; on a phone the page scrolls. -->
            <DataTable
                v-if="opening"
                :columns="openingColumns"
                :rows="openingRows"
                :row-key="(row) => row.groupKey || row.id"
                :full-row="(row) => !!row.groupKey"
                :row-type="(row) => (row.groupKey ? 'group' : undefined)"
                :row-class="(row) => (row.groupKey ? 'bg-muted/50' : '')"
                :page-size="0"
                max-height="sm:max-h-[36rem]"
                item-label="accounts"
            >
                <template #full-row="{ row }">
                    <span class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">{{ row.label }}</span>
                </template>
                <template #cell-code="{ row: a }"><span class="font-mono text-xs text-muted-foreground">{{ a.code }}</span></template>
                <template #cell-name="{ row: a }">
                    <div class="font-medium text-foreground">{{ a.name }}</div>
                    <div v-if="!openingIsDraft && a.amount === 0" class="text-xs text-muted-foreground">—</div>
                </template>
                <template #cell-amount="{ row: a }">
                    <NumberInput
                        v-if="openingIsDraft"
                        v-model="amounts[a.id]"
                        step="1"
                        min="0"
                        align="left"
                        class="!h-8 ml-auto w-36"
                        :class="[a.amount > 0 ? 'font-medium' : '', Number(amounts[a.id] || 0) < 0 ? 'border-destructive text-destructive' : '']"
                    />
                    <span v-else>{{ a.amount ? fmtPaisa(a.amount) : '0' }}</span>
                </template>
                <template #footer>
                    <tr v-if="openingIsDraft && openingTotals.plug !== 0">
                        <td colspan="2" class="text-sm font-medium text-amber-700">
                            Auto line — {{ plug.code }} {{ plug.name }}
                        </td>
                        <td class="text-right text-sm font-semibold tabular-nums text-amber-700">
                            {{ fmtPaisa(openingTotals.plug) }} {{ openingTotals.plug > 0 ? 'Cr' : 'Dr' }}
                        </td>
                    </tr>
                    <tr class="font-semibold">
                        <td colspan="2" class="text-right text-muted-foreground">Totals</td>
                        <td class="text-right tabular-nums">
                            <!-- Two lines on a phone, one from sm. -->
                            <span class="block sm:inline">{{ fmtPaisa(openingDisplayTotals.debit) }} Dr</span>
                            <span class="hidden sm:inline"> · </span>
                            <span class="block sm:inline">{{ fmtPaisa(openingDisplayTotals.credit) }} Cr</span>
                        </td>
                    </tr>
                </template>
            </DataTable>

        <div v-else-if="!openingError" class="flex items-center gap-2 py-12 text-sm text-muted-foreground">
                <Loader2 class="size-4 animate-spin" /> Loading opening balances…
            </div>
        </div>

        <template v-else>
            <div v-if="payload" class="grid items-start gap-5 lg:grid-cols-3">
            <!-- Record panel -->
            <div class="card p-5 lg:col-span-1">
                <h2 class="flex items-center gap-2 font-semibold text-foreground">
                    <component :is="tab === 'investment' ? ArrowDownToLine : ArrowUpFromLine" class="size-4 text-primary" />
                    {{ tab === 'investment' ? 'New Investment' : 'New Withdrawal' }}
                </h2>

                <div class="mt-4 space-y-3">
                    <div>
                        <label class="label">Date</label>
                        <DatePicker v-model="form.date" />
                    </div>
                    <div>
                        <label class="label">Amount (Rs) *</label>
                        <NumberInput v-model="form.amount_rs" step="0.1" min="0.01 "align="left" />
                    </div>
                    <div>
                        <label class="label">{{ tab === 'investment' ? 'Deposit into (cash/bank) *' : 'Withdraw from (cash/bank) *' }}</label>
                        <SearchableSelect
                            v-model="form.cash_account_code"
                            :options="cashOptions"
                            placeholder="Search account…"
                            :clearable="false"
                        />
                    </div>
                    <div class="rounded-lg border bg-muted/40 px-3 py-2 text-xs text-muted-foreground">
                        <template v-if="tab === 'investment'">
                            Credited to <span class="font-medium text-foreground">{{ payload.capital_account.code }} · {{ payload.capital_account.name }}</span>
                        </template>
                        <template v-else>
                            Charged to <span class="font-medium text-foreground">{{ payload.drawings_account.code }} · {{ payload.drawings_account.name }}</span>
                        </template>
                    </div>
                    <div>
                        <label class="label">Note (optional)</label>
                        <input v-model="form.note" class="input" :placeholder="tab === 'investment' ? 'e.g. Owner cash injection' : 'e.g. Owner personal expense'" />
                    </div>
                </div>

                <button
                    class="btn-primary mt-5 w-full"
                    :disabled="busy || !form.cash_account_code || Number(form.amount_rs) <= 0"
                    @click="save"
                >
                    <Loader2 v-if="busy" class="size-4 animate-spin" />
                    {{ busy ? 'Saving…' : tab === 'investment' ? 'Record Investment' : 'Record Withdrawal' }}
                </button>
            </div>

            <!-- History -->
            <div class="space-y-5 lg:col-span-2">
                <div class="card p-5">
                    <h2 class="flex items-center gap-2 font-semibold text-foreground">
                        <component :is="tab === 'investment' ? TrendingUp : Banknote" class="size-4 text-success" />
                        {{ tab === 'investment' ? 'Investment History' : 'Withdrawal History' }}
                    </h2>
                    <div class="mt-3">
                        <DataTable
                            v-if="tab === 'investment'"
                            :columns="investmentsColumns"
                            :rows="payload.investments"
                            :loading="loading"
                            :page-size="10"
                            item-label="investments"
                            empty="No investments yet — record the owner's first cash injection."
                        >
                            <template #cell-reference="{ row: r }">
                                <code class="rounded bg-muted px-1.5 py-0.5 text-xs">{{ r.reference }}</code>
                            </template>
                            <template #cell-description="{ row: r }">
                                <span class="text-muted-foreground">{{ r.description || '—' }}</span>
                            </template>
                            <template #cell-branch="{ row: r }">
                                <span class="text-sm">{{ r.branch || 'Shared / legacy' }}</span>
                            </template>
                            <template #cell-amount="{ row: r }">
                                <span class="font-medium tabular-nums text-emerald-600">+{{ format(r.amount) }}</span>
                            </template>
                        </DataTable>
                        <DataTable
                            v-else
                            :columns="investmentsColumns"
                            :rows="payload.withdrawals"
                            :loading="loading"
                            :page-size="10"
                            item-label="withdrawals"
                            empty="No withdrawals yet."
                        >
                            <template #cell-branch="{ row: r }">
                                <span class="text-sm">{{ r.branch || 'Shared / legacy' }}</span>
                            </template>
                            <template #cell-reference="{ row: r }">
                                <code class="rounded bg-muted px-1.5 py-0.5 text-xs">{{ r.reference }}</code>
                            </template>
                            <template #cell-description="{ row: r }">
                                <span class="text-muted-foreground">{{ r.description || '—' }}</span>
                            </template>
                            <template #cell-amount="{ row: r }">
                                <span class="font-medium tabular-nums text-destructive">−{{ format(r.amount) }}</span>
                            </template>
                        </DataTable>
                    </div>
                </div>
            </div>
            </div>

            <div v-else-if="loading" class="flex items-center gap-2 py-12 text-sm text-muted-foreground">
                <Loader2 class="size-4 animate-spin" /> Loading capital…
            </div>
        </template>

        <!-- Finalize confirm -->
        <teleport to="body">
            <div v-if="finalizeConfirm" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="finalizeConfirm = false"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Finalize opening balance?</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        This saves the values currently on screen, posts one balanced journal entry
                        (auto-balanced to {{ plug.code }} · {{ plug.name }}) and locks the worksheet permanently.
                        A mistake afterwards needs a fresh journal entry.
                    </p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="finalizeConfirm = false">Cancel</button>
                        <button class="btn-primary" :disabled="openingBusy" @click="submitFinalize">
                            <Loader2 v-if="openingBusy" class="size-4 animate-spin" /> Finalize &amp; post
                        </button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
