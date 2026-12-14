<script setup>
import { ref, computed, watch } from 'vue';
import { CustomersApi } from '@/lib/customers';
import { useMoney } from '@/composables/useMoney';
import { Search, UserPlus, X, MapPin, Loader2, Users } from 'lucide-vue-next';
import PosDialog from '@/components/PosDialog.vue';
import { autoHideRef } from '@/lib/autoHide';

const { format } = useMoney();

const props = defineProps({
    open: { type: Boolean, default: false },
    orderId: { type: [String, Number], default: null },
    orderType: { type: String, default: 'dine_in' },
});

const emit = defineEmits(['attach', 'close']);

const term = ref('');
const results = ref([]);
const searching = ref(false);
const searched = ref(false);
const customer = ref(null);
const error = autoHideRef('');
const newName = ref('');
const newPhone = ref('');
const selectedAddress = ref(null);
const quickLine = ref('');
const savingAddress = ref(false);

// State for default/recent customers
const recentCustomers = ref([]);
const loadingRecent = ref(false);

const isDelivery = computed(() => props.orderType === 'delivery');

watch(
    () => props.open,
    async (isOpen) => {
        if (!isOpen) return;
        term.value = '';
        results.value = [];
        customer.value = null;
        searched.value = false;
        error.value = '';
        newName.value = '';
        newPhone.value = '';
        selectedAddress.value = null;
        quickLine.value = '';
        
        // Fetch recent/repeated customers by default (Limited to 3)
        loadingRecent.value = true;
        try {
            // Try fetching by last used/recent. Fallback to standard limit if API doesn't support sort.
            const rows = await CustomersApi.list({ limit: 3, active_only: 1, sort: 'last_used' });
            recentCustomers.value = rows;
        } catch (e) {
            try {
                const rows = await CustomersApi.list({ limit: 3, active_only: 1 });
                recentCustomers.value = rows;
            } catch (err) {
                recentCustomers.value = [];
            }
        } finally {
            loadingRecent.value = false;
        }
    }
);

const looksLikePhone = computed(() => /^[\d\s()+-]{4,}$/.test(term.value.trim()));

function defaultAddressOf(c) {
    return c.addresses.find((a) => a.is_default) ?? c.addresses[0] ?? null;
}

function balanceWord(c) {
    const b = Number(c.current_balance) || 0;
    if (b > 0) return { text: `Owes ${format(b)}`, cls: 'text-destructive font-semibold' };
    if (b < 0) return { text: `${format(-b)} credit`, cls: 'text-emerald-600 font-semibold' };
    return { text: 'Settled', cls: 'text-muted-foreground' };
}

function creditWord(c) {
    if (c.credit_limit === null) return { text: 'Unlimited', cls: 'badge-success' };
    if (Number(c.credit_limit) === 0) return { text: 'No limit', cls: 'badge-outline' };
    return { text: `Limit ${format(c.credit_limit)}`, cls: 'badge-warning' };
}

let debounce = null;
let searchSeq = 0;

watch(term, () => {
    clearTimeout(debounce);
    error.value = '';

    if (term.value.trim().length < 2) {
        results.value = [];
        searched.value = false;
        searching.value = false;
        return;
    }

    searching.value = true;
    debounce = setTimeout(search, 250);
});

async function search() {
    const seq = ++searchSeq;
    try {
        const rows = await CustomersApi.list({ q: term.value.trim(), active_only: 1 });
        if (seq !== searchSeq) return;

        results.value = rows.slice(0, 8);
        searched.value = true;

        if (results.value.length === 1) {
            await pick(results.value[0]);
        } else {
            customer.value = null;
        }

        if (results.value.length === 0) {
            if (looksLikePhone.value) newPhone.value = term.value.trim();
            else newName.value = term.value.trim();
        }
    } catch (e) {
        if (seq !== searchSeq) return;
        error.value = e.response?.data?.message || 'Search failed.';
    } finally {
        if (seq === searchSeq) searching.value = false;
    }
}

async function pick(row) {
    searching.value = true;
    error.value = '';
    try {
        const c = await CustomersApi.show(row.id);

        if (!isDelivery.value) {
            emit('attach', { customer: c, address: defaultAddressOf(c) });
            emit('close');
            return;
        }

        customer.value = c;
        selectedAddress.value = defaultAddressOf(c);
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not open that customer.';
    } finally {
        searching.value = false;
    }
}

async function create() {
    if (!newPhone.value) return;
    searching.value = true;
    error.value = '';
    try {
        const res = await CustomersApi.lookup({
            phone: newPhone.value,
            create: true,
            name: newName.value || null,
        });
        const c = res.data;
        results.value = [];

        if (!isDelivery.value || !(c.addresses?.length)) {
            if (isDelivery.value) {
                customer.value = c;
                selectedAddress.value = null;
            } else {
                emit('attach', { customer: c, address: null });
                emit('close');
            }
            return;
        }

        customer.value = c;
        selectedAddress.value = defaultAddressOf(c);
    } catch (e) {
        error.value =
            e.response?.data?.errors?.phone?.[0] ||
            e.response?.data?.message ||
            'Could not create that customer.';
    } finally {
        searching.value = false;
    }
}

async function saveQuickAddress() {
    if (!quickLine.value.trim() || !customer.value) return;
    savingAddress.value = true;
    error.value = '';
    try {
        const c = await CustomersApi.addAddress(customer.value.id, {
            line1: quickLine.value.trim(),
            is_default: !customer.value.addresses.length,
        });
        customer.value = c;
        selectedAddress.value = c.addresses.find((a) => a.is_default) ?? c.addresses.at(-1) ?? null;
        quickLine.value = '';
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not save that address.';
    } finally {
        savingAddress.value = false;
    }
}

function attach() {
    emit('attach', { customer: customer.value, address: selectedAddress.value });
    emit('close');
}
</script>

<template>
    <PosDialog
        :open="open"
        title="Customer"
        :subtitle="orderType === 'delivery' ? 'Find them by phone, or add them — then pick an address' : 'Find them by name or phone, or add them'"
        :icon="Users"
        size="lg"
        body-class="flex flex-col px-5 py-4"
        @close="emit('close')"
    >
                <!-- Search Input -->
                <div>
                    <div class="relative">
                        <Search class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                        <input v-model="term" class="input !h-11 pl-10 pr-10 text-base" placeholder="Search name or phone..." autofocus />
                        <Loader2 v-if="searching" class="pointer-events-none absolute right-3 top-1/2 size-4 -translate-y-1/2 animate-spin text-muted-foreground" />
                        <button v-else-if="term" class="absolute right-2 top-1/2 -translate-y-1/2 rounded-full p-1.5 hover:bg-muted transition-colors" @click="term = ''">
                            <X class="size-4 text-muted-foreground" />
                        </button>
                    </div>
                </div>

                <p v-if="error" class="mt-2 text-sm font-medium text-destructive">{{ error }}</p>

                <!-- Content Area -->
                <div class="mt-4 flex-1 overflow-y-auto pr-1">
                    
                    <!-- DEFAULT VIEW: Recent Customers (Limited to 3) -->
                    <div v-if="!term && !customer">
                        <p class="mb-2 text-xs font-bold uppercase tracking-wide text-muted-foreground">Recent Customers</p>
                        <div v-if="loadingRecent" class="py-8 text-center text-muted-foreground">Loading...</div>
                        <div v-else-if="recentCustomers.length" class="space-y-2">
                            <button 
                                v-for="r in recentCustomers" :key="r.id"
                                class="flex w-full items-center gap-3 rounded-lg border p-3 text-left transition hover:border-primary hover:bg-primary/5"
                                @click="pick(r)"
                            >
                                <div class="flex size-10 shrink-0 items-center justify-center rounded-full bg-primary/10 text-primary font-bold text-lg">
                                    {{ (r.name || '?').charAt(0).toUpperCase() }}
                                </div>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm font-semibold text-foreground">{{ r.name || 'Unnamed' }}</p>
                                    <p class="truncate text-xs text-muted-foreground">{{ r.phone }}</p>
                                </div>
                                <span class="shrink-0 text-right text-xs font-medium" :class="balanceWord(r).cls">
                                    {{ balanceWord(r).text }}
                                </span>
                            </button>
                        </div>
                        <div v-else class="py-8 text-center text-sm text-muted-foreground">
                            No recent customers found.
                        </div>
                    </div>

                    <!-- SEARCH VIEW: Results -->
                    <div v-if="term && !customer">
                        <!-- Multiple matches -->
                        <div v-if="results.length > 1" class="space-y-2">
                            <button 
                                v-for="r in results" :key="r.id"
                                class="flex w-full items-center gap-3 rounded-lg border p-3 text-left transition hover:border-primary hover:bg-primary/5"
                                @click="pick(r)"
                            >
                                <div class="flex size-10 shrink-0 items-center justify-center rounded-full bg-muted text-foreground font-bold text-lg">
                                    {{ (r.name || '?').charAt(0).toUpperCase() }}
                                </div>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm font-semibold text-foreground">{{ r.name || 'Unnamed' }}</p>
                                    <p class="truncate text-xs text-muted-foreground">{{ r.phone }}</p>
                                </div>
                                <span class="shrink-0 text-right text-xs font-medium" :class="balanceWord(r).cls">
                                    {{ balanceWord(r).text }}
                                </span>
                            </button>
                        </div>

                        <!-- No matches -->
                        <div v-else-if="searched && !results.length" class="rounded-lg border border-dashed p-4 text-center">
                            <p class="text-sm text-muted-foreground">No customer matches "<span class="font-semibold text-foreground">{{ term }}</span>".</p>
                            <p class="mt-1 text-xs text-muted-foreground">You can add them as a new customer below.</p>
                        </div>
                    </div>

                    <!-- CREATE NEW VIEW (when no match) -->
                    <div v-if="term && searched && !results.length && !customer" class="mt-4 rounded-lg border bg-muted/30 p-4">
                        <p class="mb-3 text-sm font-semibold text-foreground">Create New Customer</p>
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <label class="label mb-1">Phone</label>
                                <input v-model="newPhone" class="input" placeholder="03xx-xxxxxxx" @keyup.enter="create" />
                            </div>
                            <div>
                                <label class="label mb-1">Name</label>
                                <input v-model="newName" class="input" placeholder="Optional" @keyup.enter="create" />
                            </div>
                        </div>
                        <button class="btn-primary mt-4 w-full !h-11 font-semibold" :disabled="searching || !newPhone" @click="create">
                            <UserPlus class="size-4" /> Create & Attach
                        </button>
                    </div>

                    <!-- DELIVERY ADDRESS VIEW -->
                    <div v-if="customer && isDelivery" class="space-y-4">
                        <div class="rounded-lg border bg-primary/5 p-3">
                            <div class="flex items-center gap-3">
                                <div class="flex size-10 shrink-0 items-center justify-center rounded-full bg-primary/20 text-primary font-bold text-lg">
                                    {{ (customer.name || '?').charAt(0).toUpperCase() }}
                                </div>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm font-bold text-foreground">{{ customer.name || 'Unnamed' }}</p>
                                    <p class="truncate text-xs text-muted-foreground">{{ customer.phone }}</p>
                                </div>
                            </div>
                        </div>

                        <div>
                            <p class="mb-2 text-xs font-bold uppercase tracking-wide text-muted-foreground flex items-center gap-1.5">
                                <MapPin class="size-3.5" /> Delivery Address
                            </p>
                            <div v-if="customer.addresses.length" class="space-y-2">
                                <button
                                    v-for="a in customer.addresses" :key="a.id"
                                    class="w-full rounded-lg border p-3 text-left transition"
                                    :class="selectedAddress?.id === a.id ? 'border-primary bg-primary/10 ring-1 ring-primary/20' : 'hover:bg-muted'"
                                    @click="selectedAddress = a"
                                >
                                    <div class="flex items-center justify-between">
                                        <span class="text-sm font-semibold">{{ a.label || 'Address' }}</span>
                                        <span v-if="a.zone" class="badge">{{ a.zone }}</span>
                                    </div>
                                    <p class="mt-1 text-xs text-muted-foreground">{{ a.one_line }}</p>
                                    <p v-if="a.delivery_fee" class="mt-1 text-xs font-medium text-primary">Delivery fee: {{ format(a.delivery_fee) }}</p>
                                </button>
                            </div>

                            <div v-else class="rounded-lg border border-dashed p-3">
                                <label class="label mb-1">Add Delivery Address</label>
                                <div class="flex gap-2">
                                    <input v-model="quickLine" class="input flex-1" placeholder="Street, area, landmark…" @keyup.enter="saveQuickAddress" />
                                    <button class="btn-primary shrink-0" :disabled="savingAddress || !quickLine.trim()" @click="saveQuickAddress">
                                        <Loader2 v-if="savingAddress" class="size-4 animate-spin" /><span v-else>Save</span>
                                    </button>
                                </div>
                            </div>
                        </div>

                        <div class="flex justify-end gap-2 border-t pt-4">
                            <button class="btn-ghost !h-11 px-6" @click="emit('close')">Cancel</button>
                            <button class="btn-primary !h-11 px-6 font-semibold" :disabled="!selectedAddress && !customer.addresses.length" @click="attach">
                                Confirm & Attach
                            </button>
                        </div>
                    </div>
                </div>
    </PosDialog>
</template>