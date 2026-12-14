<script setup>
import { useAuthStore } from '@/stores/auth';
import { localToday } from '@/lib/dates';
import { ref, computed, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { PurchasingApi } from '@/lib/purchasing';
import { useMoney } from '@/composables/useMoney';
import FormSection from '@/components/FormSection.vue';
import NumberInput from '@/components/NumberInput.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import MoneyDisplay from '@/components/MoneyDisplay.vue';
import { ArrowLeft, Truck, PackageCheck } from 'lucide-vue-next';
import DatePicker from '@/components/DatePicker.vue';
import { toast } from 'vue-sonner';
import DataTable from '@/components/DataTable.vue';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Receive a delivery against a confirmed order.
 *
 * Quantity and the actual delivery cost are keyed: the PO cost is the default,
 * but the supplier's invoice may differ.
 * Each line is capped at what is still outstanding — the server enforces it
 * too, but the form should never let someone type a number it will reject.
 */

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const { format, toPaisa } = useMoney();

const orders = ref([]);
const order = ref(null);
const loading = ref(true);
const busy = ref(false);
const error = autoHideRef('');

const form = ref({
    purchase_order_id: '',
    received_at: localToday(),
    reference: '',
    notes: '',
});

// purchase_order_line_id => quantity being received now.
const quantities = ref({});
const unitPrices = ref({});
// The batch each line becomes: when it goes off, and what it sells for. Both
// default to what the order said, and what actually turned up wins.
const expiries = ref({});
const sellingPrices = ref({});

onMounted(async () => {
    if (auth.currentBranch === null) {
        toast.error('Select a specific branch before opening deliveries.', { id: 'error:specific-branch-required' });
        await router.replace({ name: 'dashboard' });
        return;
    }

    try {
        orders.value = await PurchasingApi.purchaseOrders({ open_only: 1 });

        // Arriving from "Receive delivery" on an order.
        const preset = route.query.purchase_order_id;
        if (preset) await selectOrder(Number(preset));
    } finally {
        loading.value = false;
    }
});

const orderOptions = computed(() => orders.value.map((o) => ({
    value: o.id,
    label: `${o.number} — ${o.supplier}`,
    hint: o.expected_at || '',
})));

async function selectOrder(id) {
    form.value.purchase_order_id = id || '';
    quantities.value = {};
    unitPrices.value = {};
    expiries.value = {};
    sellingPrices.value = {};
    order.value = null;

    if (!id) return;

    order.value = await PurchasingApi.purchaseOrder(id);

    // Default each line to everything still outstanding — a full delivery is
    // the common case, and a short one is a couple of edits from here.
    order.value.lines.forEach((l) => {
        quantities.value[l.id] = l.remaining > 0 ? l.remaining : 0;
        unitPrices.value[l.id] = l.unit_price / 100;
        expiries.value[l.id] = l.expiry_date || '';
        sellingPrices.value[l.id] = null;
    });
}

/** Lines with something still to come. A finished line is not shown. */
const openLines = computed(() => (order.value?.lines || []).filter((l) => !l.fully_received));

function clamp(line) {
    const value = Number(quantities.value[line.id]) || 0;

    if (value < 0) quantities.value[line.id] = 0;
    // The cap. Typing 25 against an order of 20 snaps back to 20 rather than
    // waiting for the server to say no.
    if (value > line.remaining) quantities.value[line.id] = line.remaining;
}

const lineUnitPrice = (line) => toPaisa(unitPrices.value[line.id]);
const lineNet = (line) => Math.round((Number(quantities.value[line.id]) || 0) * lineUnitPrice(line));
const lineTax = (line) => Math.round((lineNet(line) * (line.tax_rate || 0)) / 100);

const subtotal = computed(() => openLines.value.reduce((s, l) => s + lineNet(l), 0));
const taxTotal = computed(() => openLines.value.reduce((s, l) => s + lineTax(l), 0));
const total = computed(() => subtotal.value + taxTotal.value);

const receivingAnything = computed(() => openLines.value.some((l) => (Number(quantities.value[l.id]) || 0) > 0));

function receiveAll() {
    openLines.value.forEach((l) => {
        quantities.value[l.id] = l.remaining;
    });
}

function receiveNone() {
    openLines.value.forEach((l) => {
        quantities.value[l.id] = 0;
    });
}

async function save() {
    busy.value = true;
    error.value = '';
    try {
        await PurchasingApi.createGoodsReceipt({
            purchase_order_id: form.value.purchase_order_id,
            received_at: form.value.received_at,
            reference: form.value.reference || null,
            notes: form.value.notes || null,
            lines: openLines.value
                .filter((l) => (Number(quantities.value[l.id]) || 0) > 0)
                .map((l) => ({
                    purchase_order_line_id: l.id,
                    quantity: Number(quantities.value[l.id]),
                    unit_price: lineUnitPrice(l),
                    expiry_date: expiries.value[l.id] || null,
                    selling_price: sellingPrices.value[l.id]
                        ? Math.round(Number(sellingPrices.value[l.id]) * 100)
                        : null,
                })),
        });

        router.push({ name: 'purchasing.receipts' });
    } catch (e) {
        error.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not post this delivery.';
    } finally {
        busy.value = false;
    }
}
// Lines still to receive (shared DataTable).
const lineColumns = [
    { key: 'item', label: 'Item' },
    { key: 'ordered', label: 'Ordered', numeric: true, width: 'w-28' },
    { key: 'already_in', label: 'Already in', numeric: true, width: 'w-28' },
    { key: 'remaining', label: 'Outstanding', numeric: true, width: 'w-28' },
    { key: 'receiving', label: 'Receiving now', align: 'center', width: 'w-36' },
    { key: 'cost', label: 'Cost / unit', align: 'center', width: 'w-36' },
    { key: 'expiry', label: 'Expiry', width: 'w-40' },
    { key: 'sells_at', label: 'Sells at', align: 'left', width: 'w-32' },
    { key: 'value', label: 'Value', numeric: true, width: 'w-32' },
];

</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
            <div class="flex min-w-0 items-start gap-3">
                <button
                    class="btn-outline !w-9 shrink-0 !px-0 text-muted-foreground"
                    @click="router.push({ name: 'purchasing.receipts' })"
                >
                    <ArrowLeft class="size-4" />
                </button>

                <div class="min-w-0">
                    <h1 class="text-2xl font-semibold tracking-tight">Receive a delivery</h1>
                    <p v-if="order?.branch" class="mt-1 text-sm text-muted-foreground">Branch: <span class="font-medium text-foreground">{{ order.branch }}</span></p>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Moves stock, rolls each item's average cost forward and raises what the supplier
                        is owed. This cannot be undone — correct a mistake with a stock adjustment.
                    </p>
                </div>
            </div>
        </div>

        <p v-if="error" class="mb-4 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">
            {{ error }}
        </p>
        <p v-if="loading" class="text-muted-foreground">Loading…</p>

        <template v-else>
            <FormSection title="Against which order" description="Only confirmed orders with something still to come.">
                <div class="grid gap-3 sm:grid-cols-3">
                    <div>
                        <label class="label">Purchase order</label>
                        <SearchableSelect
                            :model-value="form.purchase_order_id"
                            :options="orderOptions"
                            :clearable="false"
                            placeholder="Choose an order…"
                            @update:model-value="selectOrder"
                        />
                    </div>
                    <div>
                        <label class="label">Received on</label>
                        <DatePicker v-model="form.received_at" />
                    </div>
                    <div>
                        <label class="label">Delivery note / invoice no.</label>
                        <input v-model="form.reference" class="input" placeholder="Their paperwork" />
                    </div>
                </div>

                <p v-if="!orderOptions.length" class="mt-3 text-sm text-muted-foreground">
                    Nothing to receive — every confirmed order has already arrived in full. Confirm an
                    order first, then come back here.
                </p>
            </FormSection>

            <FormSection
                v-if="order"
                title="What arrived"
                :description="`${order.supplier} · ${order.number}. Each line is capped at what is still outstanding.`"
            >
                <div class="mb-3 flex gap-2">
                    <button class="btn-outline h-8" @click="receiveAll"><PackageCheck class="size-4" /> Receive everything</button>
                    <button class="btn-ghost h-8" @click="receiveNone">Clear</button>
                </div>

                <DataTable :columns="lineColumns" :rows="openLines" :page-size="0" max-height="" item-label="lines" empty="Every line on this order has already been received in full.">
                    <template #cell-item="{ row: line }">
                        <div class="font-medium text-foreground">{{ line.item }}</div>
                        <div class="text-xs text-muted-foreground">
                            Per {{ line.unit }}
                            <span v-if="line.tax_rate"> · {{ line.tax_rate }}% tax</span>
                        </div>
                    </template>
                    <template #cell-ordered="{ row: line }"><span class="text-muted-foreground">{{ line.quantity }} {{ line.unit }}</span></template>
                    <template #cell-already_in="{ row: line }"><span class="text-muted-foreground">{{ (line.quantity - line.remaining).toFixed(2) }}</span></template>
                    <template #cell-remaining="{ row: line }"><span class="font-medium">{{ line.remaining }} {{ line.unit }}</span></template>
                    <template #cell-receiving="{ row: line }">
                        <NumberInput v-model="quantities[line.id]" step="0.0001" min="0" :max="line.remaining" class="h-8" align="center" @input="clamp(line)" @blur="clamp(line)" />
                    </template>
                    <template #cell-cost="{ row: line }">
                        <NumberInput v-model="unitPrices[line.id]" step="0.01" min="0" class="h-8" align="left" prefix="Rs" />
                    </template>
                    <template #cell-expiry="{ row: line }">
                        <!-- This delivery becomes its own batch, and
                             these two describe it. Both optional. -->
                        <DatePicker v-model="expiries[line.id]" placeholder="No date" />
                    </template>
                    <template #cell-sells_at="{ row: line }">
                        <NumberInput v-model="sellingPrices[line.id]" step="0.01" min="0" class="h-8" align="left" placeholder="—" />
                    </template>
                    <template #cell-value="{ row: line }"><MoneyDisplay :amount="lineNet(line) + lineTax(line)" /></template>
                </DataTable>

                <div v-if="openLines.length" class="mt-4 flex justify-end">
                    <dl class="w-full max-w-xs space-y-2 rounded-xl border bg-muted/30 p-4 text-sm">
                        <div class="flex items-center justify-between gap-6">
                            <dt class="text-muted-foreground">Net</dt>
                            <dd class="tabular-nums text-foreground"><MoneyDisplay :amount="subtotal" /></dd>
                        </div>
                        <div class="flex items-center justify-between gap-6">
                            <dt class="text-muted-foreground">Sales tax</dt>
                            <dd class="tabular-nums text-foreground"><MoneyDisplay :amount="taxTotal" /></dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-6 border-t pt-2">
                            <dt class="font-medium text-foreground">Owed for this delivery</dt>
                            <dd class="text-lg font-semibold tabular-nums text-foreground">
                                <MoneyDisplay :amount="total" />
                            </dd>
                        </div>
                        <p class="border-t pt-2 text-xs text-muted-foreground">
                            Added to {{ order.supplier }}'s balance on posting
                        </p>
                    </dl>
                </div>

                <div class="mt-4">
                    <label class="label">Notes</label>
                    <input v-model="form.notes" class="input" placeholder="Anything worth recording about this delivery" />
                </div>
            </FormSection>

            <div class="mt-6 flex flex-wrap justify-end gap-2">
                <button class="btn-ghost" @click="router.push({ name: 'purchasing.receipts' })">Cancel</button>
                <button class="btn-primary" :disabled="busy || !order || !receivingAnything" @click="save">
                    <Truck class="size-4" /> {{ busy ? 'Posting…' : 'Post delivery' }}
                </button>
            </div>
        </template>
    </div>
</template>
