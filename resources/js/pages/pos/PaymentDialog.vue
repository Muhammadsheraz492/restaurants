<script setup>
import { ref, computed, watch, nextTick, onBeforeUnmount } from 'vue';
import { useMoney } from '@/composables/useMoney';
import { CustomersApi } from '@/lib/customers';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import NumberInput from '@/components/NumberInput.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import { X, Plus, Banknote, Wallet, CreditCard, Smartphone, Bike, UserRound, Loader2, Search, Printer } from 'lucide-vue-next';
import PosDialog from '@/components/PosDialog.vue';

const props = defineProps({
    open: { type: Boolean, default: false },
    total: { type: Number, default: 0 }, // paisa
    methods: { type: Array, default: () => [] },
    customer: { type: Object, default: null },
    // Name of the rider a delivery is leaving with. When set, the cash line is
    // "cash on delivery": tendered on the `cod` method, which never opens the
    // drawer — the rider brings it back and settles it from the board.
    codRider: { type: String, default: '' },
    // Whether the receipt is printed once paid. Remembered by the parent.
    printReceipt: { type: Boolean, default: true },
    busy: { type: Boolean, default: false },
    error: { type: String, default: '' },
});
const emit = defineEmits(['pay', 'close', 'attach-customer', 'remove-customer', 'update:printReceipt']);

const { format, toPaisa, toRupees } = useMoney();

const printOn = computed({
    get: () => props.printReceipt,
    set: (v) => emit('update:printReceipt', v),
});

// ------------------------------------------------------------------
// Form state — the two visible rows are the single source of truth
// ------------------------------------------------------------------
const cashRs = ref('');

// E-payment section is hidden until the cashier clicks Add.
const showEpay = ref(false);
const epayMethodId = ref(null);
const epayRs = ref('');
const reference = ref('');

const creditOn = ref(false);

const cashInputRef = ref(null);
const epayInputRef = ref(null);

const cashMethod = computed(() => props.methods.find((m) => m.code === 'cash') || null);
const codMethod = computed(() => props.methods.find((m) => m.code === 'cod') || null);
const accountMethod = computed(() => props.methods.find((m) => m.code === 'account') || null);

// A delivery with a rider tenders its cash at the door: the cash line books
// on the cod method instead of the drawer.
const isCod = computed(() => !!props.codRider && !!codMethod.value);
const tenderMethod = computed(() => (isCod.value ? codMethod.value : cashMethod.value));

// Everything that is neither cash nor a promise: card, wallet, whatever the
// tenant has set up.
const nonCashMethods = computed(() => props.methods.filter((m) => !['cash', 'cod', 'account'].includes(m.code)));
const epayOptions = computed(() => nonCashMethods.value.map((m) => ({ value: m.id, label: m.name })));
const epayMethod = computed(() => nonCashMethods.value.find((m) => m.id === epayMethodId.value) || null);

const ICONS = { card: CreditCard, wallet: Wallet };
const epayIcon = computed(() => ICONS[epayMethod.value?.code] || Smartphone);

// ------------------------------------------------------------------
// Customer search — for putting part of the bill on credit
// ------------------------------------------------------------------
const customerSearch = ref('');
const searchResults = ref([]);
const searching = ref(false);
const searchError = ref(false);
let searchTimer = null;
let searchSeq = 0;

function cancelPendingSearch() {
    clearTimeout(searchTimer);
    searchTimer = null;
    searchSeq++;
    searching.value = false;
}

watch(customerSearch, (q) => {
    cancelPendingSearch();
    searchError.value = false;
    const query = q.trim();
    if (query.length < 2) {
        searchResults.value = [];
        return;
    }
    searching.value = true;
    searchTimer = setTimeout(() => runCustomerSearch(query), 300);
});

async function runCustomerSearch(query) {
    const seq = ++searchSeq;
    try {
        const rows = await CustomersApi.list({ q: query, active_only: 1 });
        if (seq !== searchSeq) return;
        searchResults.value = rows.slice(0, 8);
    } catch (_) {
        if (seq !== searchSeq) return;
        searchError.value = true;
        searchResults.value = [];
    } finally {
        if (seq === searchSeq) searching.value = false;
    }
}

function selectCustomer(c) {
    cancelPendingSearch();
    customerSearch.value = '';
    searchResults.value = [];
    emit('attach-customer', c);
}

function balanceOf(c) {
    const b = Number(c.current_balance) || 0;
    if (b > 0) return { text: `Owes ${format(b)}`, cls: 'text-destructive' };
    if (b < 0) return { text: `${format(-b)} credit`, cls: 'text-emerald-600' };
    return { text: 'Settled', cls: 'text-muted-foreground' };
}

// ------------------------------------------------------------------
// Money math (paisa, based only on the inputs)
// ------------------------------------------------------------------
/** A typed rupee amount as paisa, never negative, never NaN. */
function paisa(v) {
    return Math.max(0, toPaisa(v));
}

// E-payment applies first (no change can be given on it); cash covers
// whatever is left, and a note that overshoots comes back as change.
const epayApplied = computed(() => Math.min(paisa(epayRs.value), props.total));
const cashApplied = computed(() => Math.min(paisa(cashRs.value), props.total - epayApplied.value));
const epayOverage = computed(() => paisa(epayRs.value) - epayApplied.value);
const maxEpay = computed(() => Math.max(0, props.total - Math.min(paisa(cashRs.value), props.total)));

const beforeCredit = computed(() => props.total - epayApplied.value - cashApplied.value);
const creditAmount = computed(() => (creditOn.value && props.customer ? beforeCredit.value : 0));
const remaining = computed(() => beforeCredit.value - creditAmount.value);
const change = computed(() => Math.max(0, paisa(cashRs.value) - cashApplied.value));

const customerLabel = computed(() => props.customer?.name || props.customer?.phone || 'this customer');
const canCredit = computed(() => !!props.customer && !!accountMethod.value);
const isComplete = computed(() => props.total > 0 && remaining.value === 0);
const creditHeadroom = computed(() => {
    const c = props.customer;
    if (!c) return 0;
    if (c.credit_limit === null || c.credit_limit === undefined) return null;
    if (c.available_credit !== null && c.available_credit !== undefined) {
        return Math.max(0, Number(c.available_credit) || 0);
    }
    return Math.max(0, Number(c.credit_limit) - (Number(c.current_balance) || 0));
});

const creditFits = computed(() => creditHeadroom.value === null || beforeCredit.value <= creditHeadroom.value);
const creditShortfall = computed(() =>
    creditHeadroom.value === null ? 0 : Math.max(0, beforeCredit.value - creditHeadroom.value),
);
const creditOverLimit = computed(() => creditOn.value && beforeCredit.value > 0 && !creditFits.value);

// How the account's ceiling reads on the card: unlimited, cash only, or the
// figure itself. Shown beside the balance so the cashier can do the arithmetic
// before reaching for the credit toggle.
const creditLimitInfo = computed(() => {
    const c = props.customer;
    if (!c) return null;
    if (c.credit_limit === null || c.credit_limit === undefined) {
        return { text: 'Unlimited', cls: 'text-emerald-600' };
    }
    if (Number(c.credit_limit) === 0) {
        return { text: 'Cash only', cls: 'text-destructive' };
    }
    return { text: format(Number(c.credit_limit)), cls: '' };
});

const canComplete = computed(() => isComplete.value && !props.busy && !creditOverLimit.value);

// ------------------------------------------------------------------
// Actions
// ------------------------------------------------------------------
function selectOnFocus(e) {
    e.target?.select();
}

// Add: reveals the e-payment card, offers what is still due, and moves
// focus to its amount so a card sale is two keystrokes.
function openEpay() {
    showEpay.value = true;
    if (!epayMethodId.value) epayMethodId.value = nonCashMethods.value[0]?.id ?? null;
    if (!epayRs.value && maxEpay.value > 0) epayRs.value = String(toRupees(maxEpay.value));
    nextTick(() => {
        epayInputRef.value?.focus();
        epayInputRef.value?.select();
    });
}

// X on the e-payment card: hides it and clears its values.
function closeEpay() {
    showEpay.value = false;
    epayRs.value = '';
    reference.value = '';
    nextTick(() => {
        cashInputRef.value?.focus();
        cashInputRef.value?.select();
    });
}

// The exact figure still owed to cash, then the next round notes above it —
// 30 due offers Exact, 50, 100, 500; 1,400 due offers Exact, 1,500, 2,000, 5,000.
const quickTenders = computed(() => {
    const due = Math.max(0, props.total - epayApplied.value);
    const chips = [{ label: `Exact ${format(due)}`, paisa: due }];
    const dueRs = toRupees(due);
    const seen = new Set([due]);
    for (const note of [50, 100, 500, 1000, 5000]) {
        const rs = Math.ceil(dueRs / note) * note;
        const p = toPaisa(rs);
        if (rs > dueRs && !seen.has(p) && chips.length < 4) {
            seen.add(p);
            chips.push({ label: rs.toLocaleString(), paisa: p });
        }
    }
    return chips;
});

function tender(p) {
    cashRs.value = String(toRupees(p));
    nextTick(() => cashInputRef.value?.focus());
}

function reset() {
    cashRs.value = '';
    showEpay.value = false;
    epayMethodId.value = nonCashMethods.value[0]?.id ?? null;
    epayRs.value = '';
    reference.value = '';
    creditOn.value = false;
    cancelPendingSearch();
    customerSearch.value = '';
    searchResults.value = [];
    searchError.value = false;
}

function submit() {
    if (!canComplete.value) return;

    const payments = [];

    // Money first: the e-payment, then cash.
    if (epayApplied.value > 0 && epayMethod.value) {
        payments.push({
            payment_method_id: epayMethod.value.id,
            amount: epayApplied.value,
            ...(reference.value ? { reference: reference.value } : {}),
        });
    }
    if (cashApplied.value > 0 && tenderMethod.value) {
        payments.push({
            payment_method_id: tenderMethod.value.id,
            amount: cashApplied.value,
            tendered: paisa(cashRs.value),
            change: change.value,
        });
    }
    // Then the promise: whatever is left goes on the attached customer's tab.
    if (creditAmount.value > 0 && accountMethod.value) {
        payments.push({
            payment_method_id: accountMethod.value.id,
            amount: creditAmount.value,
        });
    }

    emit('pay', payments);
}

// ------------------------------------------------------------------
// Keyboard: Enter completes the order once everything is covered
// ------------------------------------------------------------------
function onKeydown(e) {
    if (!props.open) return;
    // Esc is handled by PosDialog, which only lets the dialog on top answer it.
    if (e.key === 'Enter' && !e.shiftKey && canComplete.value) {
        e.preventDefault();
        submit();
    }
}

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen) {
            reset();
            window.addEventListener('keydown', onKeydown);
            nextTick(() => {
                cashInputRef.value?.focus();
                cashInputRef.value?.select();
            });
        } else {
            window.removeEventListener('keydown', onKeydown);
            cancelPendingSearch();
        }
    },
    { immediate: true },
);

// The e-payment can never exceed what cash leaves uncovered.
watch([epayRs, cashRs], () => {
    if (epayRs.value !== '' && paisa(epayRs.value) > maxEpay.value) {
        epayRs.value = maxEpay.value ? String(toRupees(maxEpay.value)) : '';
    }
});

// If the cashier changes the attached customer while paying, a credit that
// was switched on must not follow the old customer to the new one.
watch(
    () => props.customer,
    (c) => {
        if (!c) creditOn.value = false;
    },
);

onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeydown);
    cancelPendingSearch();
});


// A proper field, not a bare number: bordered, the "Rs" sitting inside it,
// and a ring on focus so the cashier can see where the keystrokes go.
const amountPrefixClass = 'pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm font-medium text-muted-foreground';
const amountInputClass =
    'h-11 w-36 rounded-lg border border-input bg-background pl-9 pr-3 text-right text-lg font-semibold tabular-nums shadow-sm transition-colors placeholder:text-muted-foreground/40 focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20 [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none';
</script>

<template>
    <PosDialog
        :open="open"
        title="Take payment"
        size="lg"
        fill
        :busy="busy"
        body-class="space-y-3 px-4 py-4 sm:px-6"
        @close="emit('close')"
    >
        <!-- The one number that matters, as the header itself. -->
        <template #header>
            <div class="relative shrink-0 border-b bg-gradient-to-b from-primary/[0.06] to-transparent px-4 py-5 text-center sm:px-6">
                <button
                    type="button"
                    class="absolute right-3 top-3 grid size-9 place-items-center rounded-full text-muted-foreground transition-colors hover:bg-muted hover:text-foreground disabled:opacity-40"
                    aria-label="Close"
                    :disabled="busy"
                    @click="emit('close')"
                >
                    <X class="size-5" />
                </button>
                <p class="text-xs font-semibold uppercase tracking-widest text-muted-foreground">Total payable</p>
                <p class="mt-1.5 text-4xl font-bold tabular-nums tracking-tight text-foreground sm:text-5xl">{{ format(total) }}</p>
            </div>
        </template>

                    <!-- Cash: starts at zero, focused -->
                    <div class="rounded-xl border bg-background">
                        <div class="flex items-center gap-3 p-3">
                            <div class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-muted">
                                <Bike v-if="isCod" class="size-5" />
                                <Banknote v-else class="size-5" />
                            </div>
                            <div class="min-w-0 flex-1">
                                <span class="block font-medium">{{ isCod ? 'Cash on delivery' : 'Cash' }}</span>
                                <span v-if="isCod" class="block truncate text-xs text-muted-foreground">{{ codRider }} collects it at the door</span>
                            </div>
                            <div class="relative shrink-0">
                                <span :class="amountPrefixClass">Rs</span>
                                <NumberInput ref="cashInputRef" v-model="cashRs" min="0" step="0.01" placeholder="0.00" plain :class="amountInputClass" @focus="selectOnFocus" />
                            </div>
                        </div>

                        <!-- One tap for the common cases: the exact figure, or
                             the note the customer is most likely holding. -->
                        <div class="flex flex-wrap items-center gap-1.5 border-t px-3 py-2">
                            <button
                                v-for="q in quickTenders"
                                :key="q.label"
                                type="button"
                                class="rounded-md border border-input bg-background px-2.5 py-1 text-xs font-medium tabular-nums transition-colors hover:bg-muted"
                                :class="paisa(cashRs) === q.paisa ? '!border-primary bg-primary/5 text-primary' : 'text-foreground'"
                                @click="tender(q.paisa)"
                            >
                                {{ q.label }}
                            </button>
                            <span v-if="change > 0" class="ml-auto text-xs font-medium text-sky-600">Change {{ format(change) }}</span>
                        </div>
                    </div>

                    <!-- Add: reveals the e-payment section -->
                    <button
                        v-if="!showEpay && nonCashMethods.length"
                        type="button"
                        class="btn-outline w-full border-dashed text-muted-foreground hover:text-foreground"
                        @click="openEpay"
                    >
                        <Plus class="size-4" /> Add card / wallet
                    </button>

                    <!-- E-payment: hidden until Add is clicked -->
                    <div v-if="showEpay && nonCashMethods.length" class="space-y-3 rounded-xl border bg-background p-3">
                        <div class="flex items-center gap-3">
                            <div class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
                                <component :is="epayIcon" class="size-5" />
                            </div>
                            <SearchableSelect
                                v-model="epayMethodId"
                                :options="epayOptions"
                                :clearable="false"
                                :search-after="99"
                                class="min-w-0 flex-1"
                                placeholder="Select method"
                            />
                            <div class="relative shrink-0">
                                <span :class="amountPrefixClass">Rs</span>
                                <NumberInput ref="epayInputRef" v-model="epayRs" min="0" step="0.01" placeholder="0.00" plain :class="amountInputClass" @focus="selectOnFocus" />
                            </div>
                            <button
                                type="button"
                                class="btn-ghost !h-7 !w-7 shrink-0 !px-0 text-muted-foreground hover:text-destructive"
                                @click="closeEpay"
                            >
                                <X class="size-4" />
                            </button>
                        </div>

                        <input v-model="reference" type="text" class="input !h-9" placeholder="Reference / transaction ID (optional)" />

                        <p v-if="epayOverage > 0" class="text-xs text-amber-600 dark:text-amber-400">
                            {{ epayMethod?.name }} amount exceeds what's due — only {{ format(epayApplied) }} will be recorded (no change on e-payments).
                        </p>
                    </div>

                    <!-- Customer on credit: removable -->
                    <div v-if="customer" class="rounded-xl border p-3">
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex min-w-0 items-center gap-2">
                                <UserRound class="size-4 shrink-0 text-muted-foreground" />
                                <span class="truncate text-sm font-medium">{{ customer.name || customer.phone }}</span>
                            </div>
                            <button
                                type="button"
                                class="btn-ghost !h-7 !w-7 shrink-0 !px-0 text-muted-foreground hover:text-destructive"
                                title="Remove customer from this order"
                                @click="emit('remove-customer')"
                            >
                                <X class="size-4" />
                            </button>
                        </div>

                        <div class="mt-2 flex items-center justify-between text-sm">
                            <span class="text-muted-foreground">Balance</span>
                            <span class="font-semibold tabular-nums" :class="balanceOf(customer).cls">{{ balanceOf(customer).text }}</span>
                        </div>
                        <div class="mt-1 flex items-center justify-between text-sm">
                            <span class="text-muted-foreground">Credit limit</span>
                            <span class="font-semibold tabular-nums" :class="creditLimitInfo.cls">{{ creditLimitInfo.text }}</span>
                        </div>
                        <div v-if="creditHeadroom !== null" class="mt-1 flex items-center justify-between text-sm">
                            <span class="text-muted-foreground">Available</span>
                            <span class="font-semibold tabular-nums" :class="creditHeadroom > 0 ? 'text-emerald-600' : 'text-destructive'">{{ format(creditHeadroom) }}</span>
                        </div>
                        <p v-if="customer.phone && customer.name" class="mt-1 text-xs text-muted-foreground">{{ customer.phone }}</p>

                        <p v-if="!accountMethod" class="mt-2 text-xs text-muted-foreground">
                            No "On account" payment method is set up, so nothing can be put on credit for this customer.
                        </p>
                        <p v-else-if="creditOverLimit" class="mt-2 text-xs font-medium text-destructive">
                            <template v-if="creditHeadroom === 0">
                                {{ customerLabel }} is cash only — nothing more can go on this account.
                            </template>
                            <template v-else>
                                Only {{ format(creditHeadroom) }} of credit left on {{ customerLabel }}'s account — collect
                                {{ format(creditShortfall) }} more to keep the tab inside its limit.
                            </template>
                        </p>
                        <p v-else-if="creditOn && creditAmount > 0" class="mt-2 text-xs font-medium text-amber-600 dark:text-amber-400">
                            {{ format(creditAmount) }} will be added to {{ customerLabel }}'s balance.
                        </p>
                    </div>

                    <!-- No customer: live search -->
                    <div v-else class="space-y-3 rounded-xl border bg-background p-3">
                        <div class="relative">
                            <Search class="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                            <input
                                v-model="customerSearch"
                                type="text"
                                class="input !h-9 pl-8 pr-8"
                                placeholder="Search customer for credit"
                                autocomplete="off"
                            />
                            <Loader2 v-if="searching" class="pointer-events-none absolute right-2.5 top-1/2 size-4 -translate-y-1/2 animate-spin text-muted-foreground" />
                        </div>

                        <div v-if="searchResults.length" class="max-h-60 space-y-1 overflow-y-auto overscroll-contain pr-1">
                            <button
                                v-for="c in searchResults"
                                :key="c.id"
                                type="button"
                                class="flex w-full items-center justify-between gap-2 rounded-lg px-2 py-1.5 text-left text-sm transition-colors hover:bg-muted"
                                @click="selectCustomer(c)"
                            >
                                <span class="min-w-0">
                                    <span class="block truncate font-medium">{{ c.name || c.phone }}</span>
                                    <span v-if="c.name" class="block truncate text-xs text-muted-foreground">{{ c.phone }}</span>
                                </span>
                                <span class="shrink-0 text-xs tabular-nums" :class="balanceOf(c).cls">{{ balanceOf(c).text }}</span>
                            </button>
                            <p v-if="searchResults.length >= 8" class="px-2 pb-1 pt-1.5 text-center text-xs text-muted-foreground">
                                Showing first matches — keep typing to narrow.
                            </p>
                        </div>
                        <p v-else-if="searchError" class="text-xs text-destructive">Couldn't search customers. Check your connection and try again.</p>
                        <p v-else-if="!searching && customerSearch.trim().length >= 2" class="text-xs text-muted-foreground">No customers found.</p>
                    </div>

                    <p v-if="error" class="rounded-lg bg-destructive/10 px-3 py-2 text-sm font-medium text-destructive">{{ error }}</p>

        <template #footer>
                <div class="space-y-3">
                    <div class="flex items-center justify-between gap-2">
                        <span v-if="remaining > 0" class="rounded-full bg-destructive/10 px-3 py-1 text-sm font-medium text-destructive">
                            Remaining: {{ format(remaining) }}
                        </span>
                        <span v-else-if="creditOverLimit" class="rounded-full bg-destructive/10 px-3 py-1 text-sm font-medium text-destructive">
                            Over credit limit: {{ format(creditShortfall) }} short
                        </span>
                        <span v-else-if="creditAmount > 0" class="rounded-full bg-amber-500/10 px-3 py-1 text-sm font-medium text-amber-600">
                            On Credit: {{ format(creditAmount) }}
                        </span>
                        <span v-else-if="change > 0" class="rounded-full bg-sky-500/10 px-3 py-1 text-sm font-medium text-sky-600">
                            Expected change: {{ format(change) }}
                        </span>
                        <span v-else class="rounded-full bg-emerald-500/10 px-3 py-1 text-sm font-medium text-emerald-600">
                            Fully paid
                        </span>

                        <!-- Credit toggle, right of the status pill -->
                        <label v-if="canCredit" class="flex shrink-0 items-center gap-2 text-sm" :class="beforeCredit > 0 ? '' : 'text-muted-foreground'">
                            Credit
                            <ToggleSwitch
                                v-model="creditOn"
                                :disabled="beforeCredit <= 0 || (!creditOn && !creditFits)"
                                label="Put remaining on credit"
                            />
                        </label>
                    </div>

                    <div class="flex gap-2">
                        <label class="flex shrink-0 items-center gap-2 rounded-lg border bg-background px-3 text-sm text-muted-foreground">
                            <Printer class="size-4" /> Print
                            <ToggleSwitch v-model="printOn" label="Print receipt" />
                        </label>
                        <button type="button" class="btn-primary !h-10 flex-1 font-semibold" :disabled="!canComplete" @click="submit">
                            <Loader2 v-if="busy" class="size-4 animate-spin" />
                            <template v-else>Complete Payment (Enter)</template>
                        </button>
                    </div>
                </div>
        </template>
    </PosDialog>
</template>
