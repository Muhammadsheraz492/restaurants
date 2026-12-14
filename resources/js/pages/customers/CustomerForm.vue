<script setup>
import { ref, computed, onMounted } from 'vue';
import { CustomersApi } from '@/lib/customers';
import { useAuthStore } from '@/stores/auth';
import { useMoney } from '@/composables/useMoney';
import DatePicker from '@/components/DatePicker.vue';
import NumberInput from '@/components/NumberInput.vue';
import { Building2 } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Create or edit a customer.
 *
 * A customer here is two things at once: a phone number the till looks up, and
 * an ACCOUNT the back office runs a tab on. The tabs follow that split — the
 * cashier only ever fills in the first one, the terms are set by whoever agreed
 * the credit.
 *
 * Money crosses the wire as integer paisa; the inputs are in rupees.
 */
const props = defineProps({
    // Null to create. Passing a summary row is enough — the full record is
    // fetched on open so the notes and tax number are populated.
    customer: { type: Object, default: null },
    // Groups already in use, for the datalist. Free text either way.
    groups: { type: Array, default: () => [] },
});

const emit = defineEmits(['saved', 'close']);

const { toPaisa, toRupees, format } = useMoney();
const auth = useAuthStore();
const currentBranchId = computed(() => auth.currentBranch?.id ?? null);
const branchOptions = computed(() => auth.branches || []);

const blank = () => ({
    name: '', phone: '', email: '',
    customer_group: '', tax_number: '', payment_terms_days: 0,
    credit_limit: '', opening_balance: '', opening_balance_date: '',
    notes: '', is_active: true, branch_ids: [],
});

/**
 * The delivery address, captured here rather than only on the customer's own
 * page — a customer added because they are ordering delivery has nowhere to be
 * delivered to until one exists, which meant saving, reopening and adding it.
 *
 * Only the street line and the city are asked for. The rest of the address
 * record — label, second line, area, rider directions, zone — is still carried
 * in this object and sent back untouched, so opening this dialog never wipes
 * detail that was filled in on the customer's own page, which keeps the full
 * form. `id` is the row being edited: their default address, if they have one.
 */
const blankAddress = () => ({
    id: null, label: null, line1: '', line2: null, area: null,
    city: '', directions: null, delivery_zone_id: null,
});

const data = ref(blank());
const address = ref(blankAddress());
const otherAddresses = ref(0);
// Nothing typed in either box means "no address", not an incomplete one.
const addressTouched = computed(
    () => !!address.value.line1.trim() || !!String(address.value.city ?? '').trim(),
);
// A null credit limit means no ceiling at all, which no number in a box can say.
// Everything else, zero included, is just an amount.
const unlimitedCredit = ref(false);
const loading = ref(false);
const busy = ref(false);
const error = autoHideRef('');
// Server-side validation, keyed by field, so a bad phone is flagged next to
// the box it belongs to rather than as one line at the bottom.
const fieldErrors = ref({});

// Every field on the Contact tab; anything else surfaces in the footer.
const CONTACT_FIELDS = ['phone', 'name', 'email', 'customer_group', 'branch_ids'];
const ADDRESS_FIELDS = ['line1', 'line2', 'area', 'city', 'directions', 'delivery_zone_id', 'label'];

const isEdit = computed(() => !!props.customer?.id);
const tab = ref('contact');

/** Null is unlimited; anything else, zero included, is a real ceiling. */
const creditLimitPaisa = computed(() => (unlimitedCredit.value ? null : toPaisa(data.value.credit_limit || 0)));

/**
 * An opening balance is a tab the customer walks in already carrying, so it has
 * to fit under the same ceiling every later bill does — otherwise the account
 * starts over its limit and checkout refuses the next thing added to it.
 * Unlimited has no ceiling to breach, and money paid ahead is not a tab.
 */
const openingOverLimit = computed(() => {
    if (isEdit.value || unlimitedCredit.value) return false;
    const opening = toPaisa(data.value.opening_balance || 0);

    return opening > 0 && opening > creditLimitPaisa.value;
});

onMounted(async () => {
    if (!isEdit.value) {
        if (currentBranchId.value !== null) data.value.branch_ids = [currentBranchId.value];
        return;
    }

    loading.value = true;
    try {
        const full = await CustomersApi.show(props.customer.id);

        data.value = {
            ...blank(),
            ...full,
            branch_ids: full.branch_ids?.length ? [...full.branch_ids] : (full.branch_id ? [full.branch_id] : []),
            // Paisa on the wire, rupees in the box.
            credit_limit: full.credit_limit ? toRupees(full.credit_limit) : '',
            opening_balance: full.opening_balance ? toRupees(full.opening_balance) : '',
        };
        unlimitedCredit.value = full.credit_limit === null;

        // The one the till would deliver to. Any others stay on the customer's
        // own page, which is the screen built to manage a list of them.
        const existing = (full.addresses || []).find((a) => a.is_default) || (full.addresses || [])[0];
        if (existing) {
            address.value = {
                id: existing.id,
                line1: existing.line1 || '',
                city: existing.city || '',
                // Carried, not shown — see blankAddress().
                label: existing.label,
                line2: existing.line2,
                area: existing.area,
                directions: existing.directions,
                delivery_zone_id: existing.delivery_zone_id,
            };
        }
        otherAddresses.value = Math.max(0, (full.addresses || []).length - (existing ? 1 : 0));
    } finally {
        loading.value = false;
    }
});

function branchSelected(id) {
    return data.value.branch_ids.some((branchId) => String(branchId) === String(id));
}

function toggleBranch(id) {
    if (String(id) === String(currentBranchId.value)) return;

    if (branchSelected(id)) {
        data.value.branch_ids = data.value.branch_ids.filter((branchId) => String(branchId) !== String(id));
    } else {
        data.value.branch_ids = [...data.value.branch_ids, id];
    }
}

async function save() {
    if (openingOverLimit.value) {
        error.value = 'The opening balance is more than the credit limit allows. Raise the limit, or tick unlimited.';

        return;
    }

    if (!data.value.name.trim()) {
        tab.value = 'contact';
        error.value = 'Give the customer a name.';

        return;
    }

    if (addressIncomplete.value) {
        tab.value = 'address';
        error.value = 'An address needs a street line.';

        return;
    }

    busy.value = true;
    error.value = '';
    fieldErrors.value = {};

    try {
        // Built key by key rather than spread: opening the form on an
        // existing customer fetches the whole account — kpis, ageing, loyalty,
        // addresses — and none of that belongs on a PUT.
        const payload = {
            phone: data.value.phone,
            name: data.value.name.trim(),
            email: data.value.email || null,
            customer_group: data.value.customer_group || null,
            tax_number: data.value.tax_number || null,
            notes: data.value.notes || null,
            payment_terms_days: Number(data.value.payment_terms_days) || 0,
            is_active: !!data.value.is_active,
            branch_ids: data.value.branch_ids,

            // Null when unlimited, a hard zero when the box is left empty —
            // which is no tab at all rather than a surprise.
            credit_limit: creditLimitPaisa.value,
        };

        // The opening balance is captured once, on create, and posted straight
        // to the books. The server ignores it on update, and there is no reason
        // to put an already-journalled figure back on the wire.
        if (! isEdit.value) {
            payload.opening_balance = data.value.opening_balance === '' ? 0 : toPaisa(data.value.opening_balance);
            payload.opening_balance_date = data.value.opening_balance_date || null;
        }

        const saved = isEdit.value
            ? await CustomersApi.update(props.customer.id, payload)
            : await CustomersApi.create(payload);

        await saveAddress(props.customer?.id ?? saved?.id);

        emit('saved');
    } catch (e) {
        const errors = e.response?.data?.errors || {};
        fieldErrors.value = Object.fromEntries(Object.entries(errors).map(([k, v]) => [k, v[0]]));

        // Jump to the tab that has the problem so the message is on screen.
        const first = Object.keys(fieldErrors.value)[0];
        if (first && ADDRESS_FIELDS.includes(first)) tab.value = 'address';
        else if (first && CONTACT_FIELDS.includes(first)) tab.value = 'contact';
        else if (first === 'notes' || first === 'is_active') tab.value = 'notes';
        else if (first) tab.value = 'terms';

        error.value = first
            ? 'Please fix the highlighted field' + (Object.keys(fieldErrors.value).length > 1 ? 's' : '') + '.'
            : e.response?.data?.message || 'Failed to save the customer.';
    } finally {
        busy.value = false;
    }
}

/**
 * The address is a second record, so it is saved after the customer — on
 * create there is no id to hang it on until then.
 *
 * Clearing the boxes on an existing address does NOT delete it: emptying a
 * field is too easy to do by accident for something a delivery depends on.
 * Removing an address is done on the customer's own page.
 */
async function saveAddress(customerId) {
    if (!customerId || !addressTouched.value) return;

    const payload = {
        line1: address.value.line1.trim(),
        city: String(address.value.city ?? '').trim() || null,
        // Sent back exactly as they came, so editing here never clears them.
        label: address.value.label || null,
        line2: address.value.line2 || null,
        area: address.value.area || null,
        directions: address.value.directions || null,
        delivery_zone_id: address.value.delivery_zone_id || null,
        is_default: true,
    };

    if (address.value.id) await CustomersApi.updateAddress(customerId, address.value.id, payload);
    else await CustomersApi.addAddress(customerId, payload);
}

const TABS = [
    { key: 'contact', label: 'Contact' },
    { key: 'address', label: 'Address' },
    { key: 'terms', label: 'Terms & credit' },
    { key: 'notes', label: 'Notes' },
];

// An address that has been started but has no street line cannot be saved, and
// the API would reject it — say so here rather than after a round trip.
const addressIncomplete = computed(() => addressTouched.value && !address.value.line1.trim());
const canSave = computed(() => !!data.value.name.trim() && !!data.value.phone.trim()
    && data.value.branch_ids.length > 0
    && !openingOverLimit.value && !addressIncomplete.value);
</script>

<template>
    <teleport to="body">
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
            <div class="fixed inset-0 bg-black/50" @click="emit('close')"></div>

            <div class="card relative z-10 flex max-h-[calc(100svh-2rem)] sm:max-h-[90vh] w-full max-w-2xl flex-col">
                <h2 class="text-lg font-semibold text-foreground">
                    {{ isEdit ? `Edit ${customer.name || customer.phone}` : 'New customer' }}
                </h2>
                <!-- The code is generated on save and never typed, so it is
                     shown here rather than offered as a box to fill in. -->
                <p class="mt-0.5 text-xs text-muted-foreground">
                    <template v-if="isEdit && data.code">Customer code {{ data.code }}</template>
                    <template v-else>A customer code is generated when this is saved.</template>
                </p>

                <div class="mt-4 flex flex-wrap gap-1 border-b pb-2">
                    <button
                        v-for="t in TABS"
                        :key="t.key"
                        class="tab"
                        :class="tab === t.key ? 'tab-active' : ''"
                        @click="tab = t.key"
                    >
                        {{ t.label }}
                    </button>
                </div>

                <p v-if="loading" class="py-8 text-center text-muted-foreground">Loading…</p>

                <div v-else class="mt-4 flex-1 overflow-y-auto pr-1 pl-2">
                    <!-- Contact ------------------------------------------------->
                    <div v-show="tab === 'contact'" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label class="label">Name <span class="text-destructive">*</span></label>
                            <input v-model="data.name" class="input" :class="{ 'border-destructive': fieldErrors.name }" placeholder="Ayesha Khan" required />
                            <p v-if="fieldErrors.name" class="mt-1 text-xs text-destructive">{{ fieldErrors.name }}</p>
                            <p v-else class="mt-1 text-xs text-muted-foreground">Who the bill and the statement are addressed to.</p>
                        </div>
                        <div>
                            <label class="label">Phone <span class="text-destructive">*</span></label>
                            <input v-model="data.phone" class="input" :class="{ 'border-destructive': fieldErrors.phone }" placeholder="0300 1234567" required />
                            <p v-if="fieldErrors.phone" class="mt-1 text-xs text-destructive">{{ fieldErrors.phone }}</p>
                            <p v-else class="mt-1 text-xs text-muted-foreground">The key the till looks them up by.</p>
                        </div>
                        <div>
                            <label class="label">Email</label>
                            <input v-model="data.email" type="email" class="input" :class="{ 'border-destructive': fieldErrors.email }" />
                            <p v-if="fieldErrors.email" class="mt-1 text-xs text-destructive">{{ fieldErrors.email }}</p>
                        </div>
                        <div>
                            <label class="label">Group</label>
                            <input v-model="data.customer_group" class="input" list="customer-groups" placeholder="Regulars, Corporate, Staff…" />
                            <datalist id="customer-groups">
                                <option v-for="g in groups" :key="g" :value="g"></option>
                            </datalist>
                        </div>
                    </div>

                    <div v-show="tab === 'contact'" class="mt-4 space-y-2 sm:col-span-2">
                        <label class="label">Branch access <span class="text-destructive">*</span></label>
                        <div class="space-y-1 rounded-lg border p-2">
                            <label
                                v-for="branch in branchOptions"
                                :key="branch.id"
                                class="flex cursor-pointer items-center gap-2 rounded-md px-2 py-1.5 text-sm transition-colors hover:bg-muted/60"
                            >
                                <input
                                    type="checkbox"
                                    class="size-4 rounded border-input accent-primary"
                                    :checked="branchSelected(branch.id)"
                                    :disabled="String(branch.id) === String(currentBranchId)"
                                    @change="toggleBranch(branch.id)"
                                />
                                <Building2 class="size-4 shrink-0 text-muted-foreground" />
                                <span class="min-w-0 flex-1 truncate text-foreground" :class="String(branch.id) === String(currentBranchId) ? 'opacity-60' : ''">{{ branch.name }}</span>
                                <span v-if="String(branch.id) === String(currentBranchId)" class="text-xs text-muted-foreground">Current</span>
                            </label>
                            <p v-if="!branchOptions.length" class="px-2 py-2 text-xs text-muted-foreground">No active branches available.</p>
                        </div>
                        <p v-if="!data.branch_ids.length" class="field-error">Select at least one branch.</p>
                        <p v-else class="field-hint">The current branch is assigned automatically. The same customer profile can be used by multiple branches.</p>
                    </div>

                    <!-- Address ----------------------------------------------->
                    <div v-show="tab === 'address'" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <p class="text-xs text-muted-foreground">
                                Where a delivery goes. Optional — dine-in and takeaway never need one.
                                <template v-if="otherAddresses">
                                    This customer has {{ otherAddresses }} more on their own page; this edits the default.
                                </template>
                            </p>
                        </div>
                        <div class="sm:col-span-2">
                            <label class="label">Address <span v-if="addressTouched" class="text-destructive">*</span></label>
                            <input v-model="address.line1" class="input" :class="{ 'border-destructive': fieldErrors.line1 || addressIncomplete }" placeholder="House 12, Street 4, Gulberg" />
                            <p v-if="fieldErrors.line1" class="mt-1 text-xs text-destructive">{{ fieldErrors.line1 }}</p>
                            <p v-else-if="addressIncomplete" class="mt-1 text-xs text-destructive">An address needs a street line.</p>
                        </div>
                        <div class="sm:col-span-2">
                            <label class="label">City</label>
                            <input v-model="address.city" class="input" :class="{ 'border-destructive': fieldErrors.city }" placeholder="Lahore" />
                            <p v-if="fieldErrors.city" class="mt-1 text-xs text-destructive">{{ fieldErrors.city }}</p>
                        </div>
                    </div>

                    <!-- Terms & credit ---------------------------------------->
                    <div v-show="tab === 'terms'" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label class="label">NTN / tax number</label>
                            <input v-model="data.tax_number" class="input" />
                        </div>
                        <div>
                            <label class="label">Payment terms (days)</label>
                            <NumberInput v-model="data.payment_terms_days" min="0" max="365" step="1" :class="{ 'border-destructive': fieldErrors.payment_terms_days }" />
                            <p v-if="fieldErrors.payment_terms_days" class="mt-1 text-xs text-destructive">{{ fieldErrors.payment_terms_days }}</p>
                            <p v-else class="mt-1 text-xs text-muted-foreground">How long after a bill goes on the tab the money is expected.</p>
                        </div>

                        <!-- Zero is a real answer — no tab at all — so the box
                             stays a plain amount, and the one thing a number
                             cannot say gets a checkbox of its own. -->
                        <div class="sm:col-span-2 mt-2 rounded-lg border border-input bg-muted/30 p-3">
                            <p class="text-sm font-medium text-foreground">Credit</p>

                            <label class="mt-3 flex items-center gap-2 text-sm text-foreground">
                                <input v-model="unlimitedCredit" type="checkbox" class="size-4 rounded border-input" />
                                Unlimited credit limit
                            </label>

                            <div v-if="!unlimitedCredit" class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div>
                                    <label class="label">Credit limit (Rs)</label>
                                    <NumberInput v-model="data.credit_limit" step="0.01" min="0" placeholder="0.00" />
                                </div>
                            </div>

                            <p class="mt-2 text-xs text-muted-foreground">
                                <template v-if="unlimitedCredit">No ceiling — for the owner's own account, not a customer's.</template>
                                <template v-else-if="creditLimitPaisa > 0">Checkout refuses a bill that would take the tab past this.</template>
                                <template v-else>Zero is no tab at all: every bill has to be settled at the till. This is where a walk-in starts.</template>
                            </p>
                        </div>

                        <!-- Captured once, when the customer is added. It posts
                             straight to the books, so editing it later would
                             silently move a balance that is already journalled —
                             a correction is a receipt or an adjustment. -->
                        <div class="sm:col-span-2 rounded-lg border border-input bg-muted/30 p-3">
                            <p class="text-sm font-medium text-foreground">Opening balance</p>

                            <template v-if="isEdit">
                                <p class="mt-1 text-sm text-muted-foreground">
                                    <template v-if="data.opening_balance">
                                        Rs {{ Number(data.opening_balance).toLocaleString('en-PK') }} was carried in
                                        {{ data.opening_balance_date ? `as at ${data.opening_balance_date}` : 'when this customer was added' }}.
                                    </template>
                                    <template v-else>Nothing was carried in for this customer.</template>
                                </p>
                                <p class="mt-1 text-xs text-muted-foreground">
                                    Set on creation only. It is already posted to the books — correct it with a
                                    receipt or an adjustment rather than by editing it here.
                                </p>
                            </template>

                            <template v-else>
                                <p class="mt-1 text-xs text-muted-foreground">
                                    What this customer already owed the day they were added. Posted once against
                                    Opening Balance Equity, and not editable afterwards. Use a negative figure if
                                    they had already paid ahead.
                                </p>
                                <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <div>
                                        <label class="label">Amount (Rs)</label>
                                        <NumberInput v-model="data.opening_balance" step="0.01" :class="{ 'border-destructive': fieldErrors.opening_balance }" />
                                        <p v-if="fieldErrors.opening_balance" class="mt-1 text-xs text-destructive">{{ fieldErrors.opening_balance }}</p>
                                    </div>
                                    <div>
                                        <label class="label">As at</label>
                                        <DatePicker v-model="data.opening_balance_date" />
                                    </div>

                                    <p
                                        v-if="openingOverLimit"
                                        class="sm:col-span-2 rounded-md border border-destructive/30 bg-destructive/5 px-3 py-2 text-xs text-destructive"
                                    >
                                        {{ format(toPaisa(data.opening_balance || 0)) }} is more than
                                        <template v-if="creditLimitPaisa">the {{ format(creditLimitPaisa) }} credit limit</template>
                                        <template v-else>a zero credit limit allows</template>. Raise the limit above, or
                                        tick unlimited — an account that starts over its ceiling would have the next bill
                                        refused at the till.
                                    </p>
                                </div>
                            </template>
                        </div>
                    </div>

                    <!-- Notes ------------------------------------------------->
                    <div v-show="tab === 'notes'" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <label class="label">Notes</label>
                            <textarea v-model="data.notes" rows="5" class="input h-auto py-2" placeholder="Always asks for the corner table. Invoices go to accounts@…"></textarea>
                        </div>

                        <label class="sm:col-span-2 flex items-center gap-2 text-sm text-foreground">
                            <input v-model="data.is_active" type="checkbox" class="size-4 rounded border-input" />
                            Active
                        </label>
                        <p class="sm:col-span-2 text-xs text-muted-foreground">
                            A closed account cannot be charged at the till, but its statement and history stay.
                        </p>
                    </div>
                </div>

                <p v-if="error" class="mt-3 text-sm text-destructive">{{ error }}</p>

                <div class="mt-6 flex justify-end gap-2 border-t pt-4">
                    <button class="btn-ghost" @click="emit('close')">Cancel</button>
                    <button class="btn-primary" :disabled="busy || !canSave" @click="save">
                        {{ busy ? 'Saving…' : 'Save customer' }}
                    </button>
                </div>
            </div>
        </div>
    </teleport>
</template>
