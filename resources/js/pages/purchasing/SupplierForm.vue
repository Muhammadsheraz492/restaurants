<script setup>
import { ref, computed, onMounted } from 'vue';
import { PurchasingApi } from '@/lib/purchasing';
import { useMoney } from '@/composables/useMoney';
import DatePicker from '@/components/DatePicker.vue';
import NumberInput from '@/components/NumberInput.vue';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Create or edit a supplier.
 *
 * Grouped into contact / trading terms / bank rather than one long column,
 * because the three are filled in by different people at different times — the
 * bank block in particular is usually added the first time someone pays them.
 *
 * Money crosses the wire as integer paisa; the inputs are in rupees.
 */
const props = defineProps({
    // Null to create. Passing a summary row is enough — the full record is
    // fetched on open so the bank and address fields are populated.
    supplier: { type: Object, default: null },
});

const emit = defineEmits(['saved', 'close']);

const { toPaisa, toRupees } = useMoney();

const blank = () => ({
    name: '',
    contact_name: '', phone: '', mobile: '', email: '', website: '',
    address: '', city: '', state: '', postal_code: '', country: '',
    tax_number: '', opening_balance: '', opening_balance_date: '',
    bank_name: '', bank_branch: '', bank_account_title: '', bank_account_number: '', bank_iban: '',
    notes: '', is_active: true,
});

const data = ref(blank());
const loading = ref(false);
const busy = ref(false);
const error = autoHideRef('');

const isEdit = computed(() => !!props.supplier?.id);
const tab = ref('contact');

onMounted(async () => {
    if (!isEdit.value) return;

    loading.value = true;
    try {
        const full = await PurchasingApi.supplier(props.supplier.id);
        data.value = {
            ...blank(),
            ...full,
            // Paisa on the wire, rupees in the box.
            opening_balance: full.opening_balance ? toRupees(full.opening_balance) : '',
        };
    } finally {
        loading.value = false;
    }
});

async function save() {
    busy.value = true;
    error.value = '';

    try {
        const payload = { ...data.value };
        delete payload.code;

        // The opening balance is captured once, on create, and posted straight
        // to the books. The server ignores it on update, but there is no reason
        // to put an already-journalled figure back on the wire.
        if (isEdit.value) {
            delete payload.opening_balance;
            delete payload.opening_balance_date;
        } else {
            payload.opening_balance = data.value.opening_balance === '' ? 0 : toPaisa(data.value.opening_balance);
            payload.opening_balance_date = data.value.opening_balance_date || null;
        }

        if (isEdit.value) await PurchasingApi.updateSupplier(props.supplier.id, payload);
        else await PurchasingApi.createSupplier(payload);

        emit('saved');
    } catch (e) {
        error.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Failed to save the supplier.';
    } finally {
        busy.value = false;
    }
}

const TABS = [
    { key: 'contact', label: 'Contact' },
    { key: 'terms', label: 'Terms & balance' },
    { key: 'bank', label: 'Bank details' },
];
</script>

<template>
    <teleport to="body">
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
            <div class="fixed inset-0 bg-black/50" @click="emit('close')"></div>

            <div class="card relative z-10 flex max-h-[calc(100svh-2rem)] sm:max-h-[90vh] w-full max-w-2xl flex-col">
                <h2 class="text-lg font-semibold text-foreground">
                    {{ isEdit ? `Edit ${supplier.name}` : 'New supplier' }}
                </h2>
                <p class="mt-0.5 text-xs text-muted-foreground">
                    <template v-if="isEdit && data.code">Supplier code {{ data.code }}</template>
                    <template v-else>A supplier code is generated when this is saved.</template>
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

                <div v-else class="mt-4 pl-2 flex-1 overflow-y-auto pr-1">
                    <!-- Contact ------------------------------------------------->
                    <div v-show="tab === 'contact'" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <label class="label">Name</label>
                            <input v-model="data.name" class="input" placeholder="Metro Cash &amp; Carry" />
                        </div>
                        <div>
                            <label class="label">Contact person</label>
                            <input v-model="data.contact_name" class="input" />
                        </div>
                        <div>
                            <label class="label">Phone</label>
                            <input v-model="data.phone" class="input" type="tel" placeholder="042 3571 1234" />
                        </div>
                        <div>
                            <label class="label">Mobile</label>
                            <input v-model="data.mobile" class="input" type="tel" placeholder="0300 1234567" />
                        </div>
                        <div>
                            <label class="label">Email</label>
                            <input v-model="data.email" type="email" class="input" />
                        </div>
                        <div>
                            <label class="label">Website</label>
                            <input v-model="data.website" class="input" />
                        </div>
                        <div class="sm:col-span-2">
                            <label class="label">Address</label>
                            <input v-model="data.address" class="input" />
                        </div>
                        <div>
                            <label class="label">City</label>
                            <input v-model="data.city" class="input" />
                        </div>
                        <div>
                            <label class="label">Province / state</label>
                            <input v-model="data.state" class="input" />
                        </div>
                        <div>
                            <label class="label">Postal code</label>
                            <input v-model="data.postal_code" class="input" />
                        </div>
                        <div>
                            <label class="label">Country</label>
                            <input v-model="data.country" class="input" />
                        </div>
                    </div>

                    <!-- Terms --------------------------------------------------->
                    <div v-show="tab === 'terms'" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <label class="label">NTN / tax number</label>
                            <input v-model="data.tax_number" class="input" placeholder="1234567-8" />
                        </div>

                        <!-- Captured once, when the supplier is added. It posts
                             straight to the books, so editing it later would
                             silently move a balance that is already journalled —
                             a correction is a payment or an adjustment. -->
                        <div class="sm:col-span-2 mt-2 rounded-lg border border-input bg-muted/30 p-3">
                            <p class="text-sm font-medium text-foreground">Opening balance</p>

                            <template v-if="isEdit">
                                <p class="mt-1 text-sm text-muted-foreground">
                                    <template v-if="data.opening_balance">
                                        Rs {{ Number(data.opening_balance).toLocaleString('en-PK') }} was carried in
                                        {{ data.opening_balance_date ? `as at ${data.opening_balance_date}` : 'when this supplier was added' }}.
                                    </template>
                                    <template v-else>Nothing was carried in for this supplier.</template>
                                </p>
                                <p class="mt-1 text-xs text-muted-foreground">
                                    Set on creation only. It is already posted to the books — correct it with a
                                    payment or an adjustment rather than by editing it here.
                                </p>
                            </template>

                            <template v-else>
                                <p class="mt-1 text-xs text-muted-foreground">
                                    What this supplier was already owed the day they were added. Posted once
                                    against Opening Balance Equity, and not editable afterwards.
                                </p>
                                <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <div>
                                        <label class="label">Amount (Rs)</label>
                                        <NumberInput v-model="data.opening_balance" step="0.1" min="0" />
                                    </div>
                                    <div>
                                        <label class="label">As at</label>
                                        <DatePicker v-model="data.opening_balance_date" />
                                    </div>
                                </div>
                            </template>
                        </div>

                        <div class="sm:col-span-2">
                            <label class="label">Notes</label>
                            <textarea v-model="data.notes" rows="3" class="input h-auto py-2"></textarea>
                        </div>

                        <label class="sm:col-span-2 flex items-center gap-2 text-sm text-foreground">
                            <input v-model="data.is_active" type="checkbox" class="size-4 rounded border-input" />
                            Active
                        </label>
                    </div>

                    <!-- Bank ---------------------------------------------------->
                    <div v-show="tab === 'bank'" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label class="label">Bank</label>
                            <input v-model="data.bank_name" class="input" placeholder="Meezan Bank" />
                        </div>
                        <div>
                            <label class="label">Branch</label>
                            <input v-model="data.bank_branch" class="input" />
                        </div>
                        <div class="sm:col-span-2">
                            <label class="label">Account title</label>
                            <input v-model="data.bank_account_title" class="input" />
                        </div>
                        <div>
                            <label class="label">Account number</label>
                            <input v-model="data.bank_account_number" class="input" />
                        </div>
                        <div>
                            <label class="label">IBAN</label>
                            <input v-model="data.bank_iban" class="input" placeholder="PK00 MEZN 0000 0000 0000 0000" />
                        </div>
                        <p class="sm:col-span-2 text-xs text-muted-foreground">
                            Shown on the supplier page when someone is paying them, so nobody has to
                            go looking for a WhatsApp message with the account number in it.
                        </p>
                    </div>
                </div>

                <p v-if="error" class="mt-3 text-sm text-destructive">{{ error }}</p>

                <div class="mt-6 flex justify-end gap-2 border-t pt-4">
                    <button class="btn-ghost" @click="emit('close')">Cancel</button>
                    <button class="btn-primary" :disabled="busy || !data.name" @click="save">
                        {{ busy ? 'Saving…' : 'Save supplier' }}
                    </button>
                </div>
            </div>
        </div>
    </teleport>
</template>
