<script setup>
import { useAuthStore } from '@/stores/auth';
import { localToday } from '@/lib/dates';
import { ref, computed, onMounted, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { PurchasingApi, RETURN_REASONS } from '@/lib/purchasing';
import { useMoney } from '@/composables/useMoney';
import FormSection from '@/components/FormSection.vue';
import NumberInput from '@/components/NumberInput.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import MoneyDisplay from '@/components/MoneyDisplay.vue';
import { ArrowLeft, Plus, Undo2, PackageX, Search, Trash2, ShoppingCart, Loader2 } from 'lucide-vue-next';
import DatePicker from '@/components/DatePicker.vue';
import { toast } from 'vue-sonner';
import DataTable from '@/components/DataTable.vue';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Send goods back to a supplier — the mirror of receiving.
 *
 * A return belongs to the SUPPLIER, not to one delivery. Pick the supplier and
 * the screen lists only what they delivered that is still on the shelf, each
 * with the quantity that can physically go back. The price, tax and cost come
 * from the supplier's own deliveries (oldest first), so this screen never asks
 * for a price — keying one would let someone credit the business at a figure
 * the supplier never charged.
 *
 * Saving holds a DRAFT: nothing has moved. Confirming the draft (from the
 * list) is what reverses stock and credits the supplier.
 */

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const { format } = useMoney();

const editing = computed(() => !!route.query.id);

const suppliers = ref([]);
const supplierOptions = computed(() =>
    suppliers.value.map((s) => ({ value: s.id, label: s.name, hint: s.code || '' })),
);

const loading = ref(true);
const busy = ref(false);
const error = autoHideRef('');

const form = ref({
    supplier_id: route.query.supplier_id ? Number(route.query.supplier_id) : '',
    returned_at: localToday(),
    reason: 'damaged',
    notes: '',
});

const reasonOptions = Object.entries(RETURN_REASONS).map(([value, label]) => ({ value, label }));

/** The picker's offerings, one row per returnable item (server-side unit). */
const offerings = ref([]);
const offeringsReady = ref(false);
const pickerLoading = ref(false);
const search = ref('');
let searchTimer = null;

/** Cart lines: item + unit + quantity the operator wants to send back. */
const cart = ref([]);

const keyOf = (itemId, unitId) => `${itemId}:${unitId}`;

const inCart = (itemId, unitId) => cart.value.some((l) => keyOf(l.inventory_item_id, l.unit_id) === keyOf(itemId, unitId));

// What the picker shows: items not already in the cart. Removing a line brings
// its item straight back, exactly like the deliveries reference screen.
const visibleOfferings = computed(() =>
    offerings.value.filter((o) => !inCart(o.inventory_item_id, o.unit_id)),
);

/** A line's own ceiling: what the supplier can take back minus what other
 * lines of the same item (in the same unit) already claim. */
function remainingFor(line) {
    const offering = offerings.value.find(
        (o) => keyOf(o.inventory_item_id, o.unit_id) === keyOf(line.inventory_item_id, line.unit_id),
    );
    if (!offering) return null;

    const available = offering.available;
    const others = cart.value
        .filter((l) => l !== line && l.inventory_item_id === line.inventory_item_id && l.unit_id === line.unit_id)
        .reduce((sum, l) => sum + (Number(l.quantity) || 0), 0);

    return Math.max(0, (available ?? 0) - others);
}

const lineEstimate = (line) =>
    Math.round((Number(line.quantity) || 0) * line.est_unit_price);

const estimatedTotal = computed(() => cart.value.reduce((sum, l) => sum + lineEstimate(l), 0));

const returningAnything = computed(() => cart.value.some((l) => (Number(l.quantity) || 0) > 0));

function addToCart(offering) {
    cart.value.push({
        inventory_item_id: offering.inventory_item_id,
        unit_id: offering.unit_id,
        unit: offering.unit,
        name: offering.name,
        est_unit_price: offering.est_unit_price,
        quantity: Math.min(1, offering.available),
    });
}

function removeFromCart(index) {
    cart.value.splice(index, 1);
}

function clampCart() {
    if (!offeringsReady.value) return;

    cart.value.forEach((l) => {
        const remaining = remainingFor(l);
        if (remaining === null) return;

        if (Number(l.quantity) < 0) l.quantity = 0;
        if (Number(l.quantity) > remaining) l.quantity = remaining;
    });
}

watch(cart, clampCart, { deep: true });

onMounted(async () => {
    if (auth.currentBranch === null) {
        toast.error('Select a specific branch before opening purchase returns.', { id: 'error:specific-branch-required' });
        await router.replace({ name: 'dashboard' });
        return;
    }

    try {
        suppliers.value = await PurchasingApi.suppliers({ active_only: 1 });

        if (editing.value) {
            const draft = await PurchasingApi.purchaseReturn(route.query.id);
            form.value.supplier_id = draft.supplier_id;
            form.value.returned_at = draft.returned_at;
            form.value.reason = draft.reason;
            form.value.notes = draft.notes || '';

            // Rebuild the cart from the draft's slices, one line per slice.
            (draft.lines || []).forEach((l) => {
                const key = keyOf(l.inventory_item_id, l.unit_id);
                const existing = cart.value.find((c) => keyOf(c.inventory_item_id, c.unit_id) === key);

                if (existing) {
                    existing.quantity = (Number(existing.quantity) || 0) + (Number(l.quantity) || 0);
                } else {
                    cart.value.push({
                        inventory_item_id: l.inventory_item_id,
                        unit_id: l.unit_id,
                        unit: l.unit,
                        name: l.item,
                        est_unit_price: Math.round(((Number(l.line_total) || 0) / (Number(l.quantity) || 1)) || 0),
                        quantity: Number(l.quantity) || 0,
                    });
                }
            });
        }

        if (form.value.supplier_id) await loadOfferings();
    } finally {
        loading.value = false;
    }
});

async function loadOfferings() {
    if (!form.value.supplier_id) {
        offerings.value = [];
        offeringsReady.value = true;
        return;
    }

    offeringsReady.value = false;
    pickerLoading.value = true;
    try {
        offerings.value = await PurchasingApi.returnableItems(form.value.supplier_id, search.value);
    } finally {
        pickerLoading.value = false;
        offeringsReady.value = true;
        clampCart();
    }
}

function onSearchInput() {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(loadOfferings, 350);
}

function selectSupplier(id) {
    form.value.supplier_id = id || '';
    cart.value = [];
    offerings.value = [];
    offeringsReady.value = false;
    loadOfferings();
}

async function save() {
    busy.value = true;
    error.value = '';
    try {
        const payload = {
            supplier_id: form.value.supplier_id,
            returned_at: form.value.returned_at,
            reason: form.value.reason,
            notes: form.value.notes || null,
            lines: cart.value
                .filter((l) => (Number(l.quantity) || 0) > 0)
                .map((l) => ({
                    inventory_item_id: l.inventory_item_id,
                    unit_id: l.unit_id,
                    quantity: Number(l.quantity),
                })),
        };

        if (editing.value) {
            await PurchasingApi.updatePurchaseReturn(route.query.id, payload);
        } else {
            await PurchasingApi.createPurchaseReturn(payload);
        }

        router.push({ name: 'purchasing.returns' });
    } catch (e) {
        error.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not save this return.';
    } finally {
        busy.value = false;
    }
}

const qty = (n) => Number(n).toLocaleString(undefined, { maximumFractionDigits: 4 });
// Returnable items and the lines being returned (shared DataTable).
const offeringColumns = [
    { key: 'name', label: 'Item' },
    { key: 'unit', label: 'Unit', align: 'right', width: 'w-24' },
    { key: 'available', label: 'Available', numeric: true, width: 'w-32' },
    { key: 'est_unit_price', label: 'Est. price', numeric: true, width: 'w-36' },
];
const cartColumns = [
    { key: 'name', label: 'Item' },
    { key: 'quantity', label: 'Qty', align: 'center', width: 'w-32' },
    { key: 'estimate', label: 'Est. credit', numeric: true, width: 'w-32' },
];

</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
            <div class="flex min-w-0 items-start gap-3">
                <button
                    class="btn-outline !w-9 shrink-0 !px-0 text-muted-foreground"
                    @click="router.push({ name: 'purchasing.returns' })"
                >
                    <ArrowLeft class="size-4" />
                </button>

                <div class="min-w-0">
                    <h1 class="text-2xl font-semibold tracking-tight">
                        {{ editing ? 'Edit return' : 'Return goods' }}
                    </h1>
                    <p class="mt-1 text-sm text-muted-foreground">Branch: <span class="font-medium text-foreground">{{ auth.currentBranch?.name || '—' }}</span></p>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Saves as a draft — nothing moves until you confirm it, and confirming reverses the
                        stock at the cost it came in at and credits the supplier's balance
                    </p>
                </div>
            </div>
        </div>

        <p v-if="error" class="mb-4 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">
            {{ error }}
        </p>
        <p v-if="loading" class="text-muted-foreground">Loading…</p>

        <template v-else>
            <FormSection title="Returning to" description="A return is raised against a supplier, not a single delivery.">
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <label class="label">Supplier</label>
                        <SearchableSelect
                            :model-value="form.supplier_id"
                            :options="supplierOptions"
                            :clearable="false"
                            placeholder="Choose a supplier…"
                            @update:model-value="selectSupplier"
                        />
                    </div>
                    <div>
                        <label class="label">Returned on</label>
                        <DatePicker v-model="form.returned_at" />
                    </div>
                    <div>
                        <label class="label">Reason</label>
                        <SearchableSelect v-model="form.reason" :options="reasonOptions" :clearable="false" />
                    </div>
                    <div>
                        <label class="label">Notes</label>
                        <input v-model="form.notes" class="input" placeholder="Optional" />
                    </div>
                </div>
            </FormSection>

            <template v-if="form.supplier_id">
                <FormSection
                    title="What they can take back"
                    description="Only goods this supplier delivered that are still on the shelf — nothing more than you physically hold."
                >
                    <div class="relative mb-3 max-w-sm">
                        <Search class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                        <input
                            v-model="search"
                            type="search"
                            class="input pl-9"
                            placeholder="Search items…"
                            @input="onSearchInput"
                        />
                    </div>

                    <DataTable
                        :columns="offeringColumns"
                        :rows="visibleOfferings"
                        :row-key="(o) => keyOf(o.inventory_item_id, o.unit_id)"
                        :loading="pickerLoading"
                        :page-size="0"
                        max-height=""
                        actions
                        item-label="items"
                        :empty="offerings.length
                            ? 'Every returnable item is already in the return.'
                            : 'Nothing from this supplier can go back — every delivery has been fully returned or sold.'"
                    >
                        <template #cell-name="{ row: o }"><span class="font-medium text-foreground">{{ o.name }}</span></template>
                        <template #cell-unit="{ row: o }"><span class="text-muted-foreground">{{ o.unit }}</span></template>
                        <template #cell-available="{ row: o }">
                            <span v-if="!o.is_out_of_stock" class="font-medium text-foreground">{{ qty(o.available) }} {{ o.unit }}</span>
                            <span v-else class="badge-danger">Out of stock</span>
                        </template>
                        <template #cell-est_unit_price="{ row: o }">
                            <span class="text-muted-foreground"><MoneyDisplay :amount="o.est_unit_price" /> / {{ o.unit }}</span>
                        </template>
                        <template #actions="{ row: o }">
                            <button class="btn-outline h-8" :disabled="o.is_out_of_stock" @click="addToCart(o)">
                                <Plus class="size-4" /> Add
                            </button>
                        </template>
                    </DataTable>
                </FormSection>

                <FormSection v-if="cart.length" title="Returning now" description="Quantities are capped at what is still returnable. Estimated values — the exact credit is worked out delivery-by-delivery when you confirm.">
                    <DataTable
                        :columns="cartColumns"
                        :rows="cart"
                        :row-key="(line) => keyOf(line.inventory_item_id, line.unit_id)"
                        :page-size="0"
                        max-height=""
                        actions
                        item-label="lines"
                    >
                        <template #cell-name="{ row: line }">
                            <div class="font-medium text-foreground">{{ line.name }}</div>
                            <div class="text-xs text-muted-foreground"><MoneyDisplay :amount="line.est_unit_price" /> / {{ line.unit }}</div>
                        </template>
                        <template #cell-quantity="{ row: line }">
                            <NumberInput v-model="line.quantity" step="any" min="0" class="h-8" align="center" />
                            <div class="mt-0.5 text-center text-xs text-muted-foreground">
                                max {{ remainingFor(line) === null ? '—' : qty(remainingFor(line)) }} {{ line.unit }}
                            </div>
                        </template>
                        <template #cell-estimate="{ row: line }"><MoneyDisplay :amount="lineEstimate(line)" /></template>
                        <template #actions="{ row: line }">
                            <button class="btn-ghost h-8 !px-2 text-destructive" @click="removeFromCart(cart.indexOf(line))">
                                <Trash2 class="size-4" />
                            </button>
                        </template>
                    </DataTable>

                    <div class="mt-4 flex justify-end">
                        <dl class="w-full max-w-xs space-y-2 rounded-xl border bg-muted/30 p-4 text-sm">
                            <div class="flex items-center justify-between gap-6 border-t pt-2">
                                <dt class="font-medium text-foreground">Estimated credit</dt>
                                <dd class="text-lg font-semibold tabular-nums text-emerald-600">
                                    <MoneyDisplay :amount="estimatedTotal" />
                                </dd>
                            </div>
                            <p class="border-t pt-2 text-xs text-muted-foreground">
                                The exact credit is settled from the deliveries (oldest first) when this
                                draft is confirmed.
                            </p>
                        </dl>
                    </div>
                </FormSection>
            </template>

            <div class="mt-6 flex flex-wrap justify-end gap-2">
                <button class="btn-ghost" @click="router.push({ name: 'purchasing.returns' })">Cancel</button>
                <button
                    class="btn-primary"
                    :disabled="busy || !form.supplier_id || !returningAnything"
                    @click="save"
                >
                    <Undo2 class="size-4" />
                    {{ busy ? 'Saving…' : editing ? 'Save changes' : 'Save draft' }}
                </button>
            </div>
        </template>
    </div>
</template>
