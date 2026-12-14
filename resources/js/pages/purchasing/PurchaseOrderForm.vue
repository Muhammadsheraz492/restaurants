<script setup>
import { useAuthStore } from '@/stores/auth';
import { ref, computed, onMounted, nextTick } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { PurchasingApi, PO_STATUS_TONE } from '@/lib/purchasing';
import { askConfirm } from '@/lib/confirm';
import { CatalogueApi } from '@/lib/catalogue';
import { useMoney } from '@/composables/useMoney';
import FormSection from '@/components/FormSection.vue';
import NumberInput from '@/components/NumberInput.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import MoneyDisplay from '@/components/MoneyDisplay.vue';
import { toast } from 'vue-sonner';
import { ArrowLeft, Trash2, CheckCircle2 } from 'lucide-vue-next';
import DatePicker from '@/components/DatePicker.vue';
import DataTable from '@/components/DataTable.vue';
import { autoHideRef } from '@/lib/autoHide';

const auth = useAuthStore();

/**
 * Write a purchase order.
 *
 * Items are SEARCHED IN, the way a till adds products to a basket — type a few
 * letters, pick, and the line appears already filled with the item's unit and
 * last known cost. Adding blank rows and then hunting through a dropdown per
 * row is the slow way to key an order of thirty lines.
 *
 * A line is always ordered in the item's own unit, so the unit is taken from
 * the item rather than picked. The price starts from the item's cost and stays
 * editable, since what a supplier charges moves between orders. Prices are
 * typed in rupees and sent as paisa.
 */

const route = useRoute();
const router = useRouter();
const editing = computed(() => !!route.params.id);
const viewing = computed(() => route.name === 'purchasing.orders.show');
const { toPaisa, format } = useMoney();

const suppliers = ref([]);
const items = ref([]);
const loading = ref(true);
const busy = ref(false);
const error = autoHideRef('');

const po = ref({
    supplier_id: '',
    reference: '',
    expected_at: '',
    notes: '',
    status: 'draft',
    status_label: 'Draft',
    number: '',
    branch: null,
    is_editable: true,
    can_confirm: false,
    lines: [],
});

onMounted(async () => {
    if (!viewing.value && auth.currentBranch === null) {
        toast.error('Select a specific branch before opening purchase orders.', { id: 'error:specific-branch-required' });
        await router.replace({ name: 'dashboard' });
        return;
    }

    try {
        const [s, i] = await Promise.all([
            PurchasingApi.suppliers({ active_only: 1 }),
            CatalogueApi.inventoryItems(),
        ]);
        suppliers.value = s;
        items.value = i;

        if (editing.value) {
            const found = await PurchasingApi.purchaseOrder(route.params.id);
            po.value = {
                ...found,
                // Read-only for a role that may look but not change it.
                is_editable: !viewing.value && found.is_editable && auth.can('purchasing.orders.edit'),
                reference: found.reference || '',
                expected_at: found.expected_at || '',
                notes: found.notes || '',
                lines: found.lines.map((l) => ({
                    inventory_item_id: l.inventory_item_id,
                    item: l.item,
                    unit_id: l.unit_id,
                    unit: l.unit,
                    quantity: l.quantity,
                    expiry_date: l.expiry_date || '',
                    unit_price_rs: l.unit_price / 100,
                    tax_rate: l.tax_rate,
                    received_quantity_base: l.received_quantity_base,
                })),
            };
        }
    } finally {
        loading.value = false;
    }
});

/* ---- Adding items -------------------------------------------------------- */

const picker = ref('');

/** Items not already on the order — picking the same thing twice is a mistake. */
const itemOptions = computed(() => {
    const taken = new Set(po.value.lines.map((l) => l.inventory_item_id));

    return items.value
        .filter((i) => !taken.has(i.id))
        .map((i) => ({
            value: i.id,
            label: i.name,
            hint: i.sku || i.base_unit || '',
        }));
});

async function addItem(itemId) {
    if (!itemId) return;

    const item = items.value.find((i) => i.id === Number(itemId));
    if (!item) return;

    po.value.lines.push({
        inventory_item_id: item.id,
        item: item.name,
        // Ordered in the item's own unit — the one the product is set up in.
        unit_id: item.base_unit_id,
        unit: item.base_unit,
        quantity: 1,
        // Short-dated goods are ordered to a date; the delivery may arrive
        // with a different one and that will win.
        expiry_date: '',
        unit_price_rs: (item.cost_per_base_unit || 0) / 100,
        tax_rate: 0,
        received_quantity_base: 0,
    });

    // Clear the picker so the next search starts empty, and put the cursor on
    // the quantity that was just added — the number you always want to change.
    picker.value = '';
    await nextTick();
    document.querySelector(`[data-qty="${item.id}"]`)?.focus();
}

function removeLine(index) {
    po.value.lines.splice(index, 1);
}

/* ---- Totals --------------------------------------------------------------- */

const lineNet = (l) => Math.round((Number(l.quantity) || 0) * toPaisa(l.unit_price_rs));
const lineTax = (l) => Math.round((lineNet(l) * (Number(l.tax_rate) || 0)) / 100);

const subtotal = computed(() => po.value.lines.reduce((sum, l) => sum + lineNet(l), 0));
const taxTotal = computed(() => po.value.lines.reduce((sum, l) => sum + lineTax(l), 0));
const total = computed(() => subtotal.value + taxTotal.value);

const canSave = computed(() => po.value.supplier_id && po.value.lines.length > 0 && !busy.value);

/* ---- Saving --------------------------------------------------------------- */

function payload() {
    return {
        supplier_id: po.value.supplier_id,
        reference: po.value.reference || null,
        expected_at: po.value.expected_at || null,
        notes: po.value.notes || null,
        lines: po.value.lines.map((l) => ({
            inventory_item_id: l.inventory_item_id,
            unit_id: l.unit_id,
            quantity: Number(l.quantity) || 0,
            expiry_date: l.expiry_date || null,
            unit_price: toPaisa(l.unit_price_rs),
            tax_rate: Number(l.tax_rate) || 0,
        })),
    };
}

async function save({ thenConfirm = false } = {}) {
    if (thenConfirm) {
        const supplier = suppliers.value.find((s) => String(s.id) === String(po.value.supplier_id))?.name || 'the supplier';
        const ok = await askConfirm({
            title: 'Save and confirm this order?',
            message: `${format(total.value)} to ${supplier}, as final. Take it back to draft to change it.`,
            confirmLabel: 'Confirm order',
        });
        if (!ok) return;
    }
    busy.value = true;
    error.value = '';
    try {
        const saved = editing.value
            ? await PurchasingApi.updatePurchaseOrder(route.params.id, payload())
            : await PurchasingApi.createPurchaseOrder(payload());

        if (thenConfirm) {
            await PurchasingApi.confirmPurchaseOrder(saved.id);
        }

        router.push({ name: 'purchasing.orders' });
    } catch (e) {
        error.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not save this order.';
    } finally {
        busy.value = false;
    }
}

const supplierOptions = computed(() => suppliers.value.map((s) => ({
    value: s.id,
    label: s.name,
    hint: s.payment_terms_days ? `${s.payment_terms_days}d terms` : '',
})));
// Order lines (shared DataTable).
const lineColumns = [
    { key: 'item', label: 'Item' },
    { key: 'quantity', label: 'Qty', align: 'center', width: 'w-32' },
    { key: 'unit', label: 'Unit', width: 'w-16' },
    { key: 'expiry_date', label: 'Expiry', width: 'w-40' },
    { key: 'unit_price_rs', label: 'Cost', align: 'center', width: 'w-36' },
    { key: 'tax_rate', label: 'Tax %', align: 'center', width: 'w-24' },
    { key: 'net', label: 'Net', numeric: true, width: 'w-32' },
    { key: 'total', label: 'Total', numeric: true, width: 'w-32' },
];

</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
            <div class="flex min-w-0 items-start gap-3">
                <button
                    class="btn-outline !w-9 shrink-0 !px-0 text-muted-foreground"
                    @click="router.push({ name: 'purchasing.orders' })"
                >
                    <ArrowLeft class="size-4" />
                </button>

                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <h1 class="text-2xl font-semibold tracking-tight">
                            {{ editing ? po.number : 'New purchase order' }}
                        </h1>
                        <span v-if="editing" class="badge" :class="PO_STATUS_TONE[po.status] || ''">
                            {{ po.status_label }}
                        </span>
                        <span v-if="editing && po.branch" class="badge-outline">{{ po.branch }}</span>
                    </div>
                    <p class="mt-1 text-sm text-muted-foreground">
                        <span v-if="editing && !po.is_editable">
                            This order is confirmed — its lines are what the supplier is working to.
                        </span>
                        <span v-else>Search for an item to add it to the order.</span>
                    </p>
                </div>
            </div>
        </div>

        <p v-if="error" class="mb-4 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">
            {{ error }}
        </p>
        <p v-if="loading" class="text-muted-foreground">Loading…</p>

        <template v-else>
            <FormSection title="Order" description="Who it is for, and when it is due.">
                <div class="grid gap-3 sm:grid-cols-3">
                    <div>
                        <label class="label">Supplier</label>
                        <SearchableSelect
                            v-model="po.supplier_id"
                            :options="supplierOptions"
                            :clearable="false"
                            :disabled="!po.is_editable"
                            placeholder="Choose a supplier…"
                        />
                    </div>
                    <div>
                        <label class="label">Expected delivery</label>
                        <DatePicker v-model="po.expected_at" :disabled="!po.is_editable" />
                    </div>
                    <div>
                        <label class="label">Their reference</label>
                        <input v-model="po.reference" class="input" :disabled="!po.is_editable" placeholder="Quote or order no." />
                    </div>
                    <div class="sm:col-span-3">
                        <label class="label">Notes</label>
                        <input v-model="po.notes" class="input" :disabled="!po.is_editable" />
                    </div>
                </div>
            </FormSection>

            <FormSection title="Items" description="What you are buying, and at what price.">
                <!-- The search-to-add box. -->
                <div v-if="po.is_editable" class="mb-4">
                    <label class="label">Add an item</label>
                    <div class="flex items-center gap-2">
                        <div class="relative flex-1 sm:max-w-md">
                            <SearchableSelect
                                v-model="picker"
                                :options="itemOptions"
                                :search-after="0"
                                any-label="Search for an item…"
                                placeholder="Search for an item…"
                                @update:model-value="addItem"
                            />
                        </div>
                        <span class="text-sm text-muted-foreground">
                            {{ itemOptions.length }} item{{ itemOptions.length === 1 ? '' : 's' }} available
                        </span>
                    </div>
                </div>

                <DataTable :columns="lineColumns" :rows="po.lines" row-key="inventory_item_id" :page-size="0" max-height="" actions item-label="lines">
                    <template #empty>
                        <span v-if="po.is_editable">Nothing on this order yet — search for an item above.</span>
                        <span v-else>This order has no lines.</span>
                    </template>
                    <template #cell-item="{ row: line }">
                        <span class="font-medium text-foreground">{{ line.item }}</span>
                        <div v-if="line.received_quantity_base > 0" class="text-xs text-muted-foreground">part received</div>
                    </template>
                    <template #cell-quantity="{ row: line }">
                        <NumberInput v-model="line.quantity" :data-qty="line.inventory_item_id" step="0.0001" min="0" class="h-8" align="center" :disabled="!po.is_editable" />
                    </template>
                    <template #cell-unit="{ row: line }"><span class="text-muted-foreground">{{ line.unit }}</span></template>
                    <template #cell-expiry_date="{ row: line }">
                        <!-- Optional: only short-dated goods carry
                             one, and the delivery can correct it. -->
                        <DatePicker v-model="line.expiry_date" placeholder="No date" :disabled="!po.is_editable" />
                    </template>
                    <template #cell-unit_price_rs="{ row: line }">
                        <NumberInput v-model="line.unit_price_rs" step="0.01" min="0" class="h-8" align="center" :disabled="!po.is_editable" />
                    </template>
                    <template #cell-tax_rate="{ row: line }">
                        <NumberInput v-model="line.tax_rate" step="0.01" min="0" max="100" class="h-8" align="center" :disabled="!po.is_editable" />
                    </template>
                    <template #cell-net="{ row: line }"><MoneyDisplay :amount="lineNet(line)" muted /></template>
                    <template #cell-total="{ row: line }"><span class="font-medium"><MoneyDisplay :amount="lineNet(line) + lineTax(line)" /></span></template>
                    <template #actions="{ row: line }">
                        <button
                            v-if="po.is_editable"
                            class="btn-ghost h-7 w-7 !px-0 text-muted-foreground hover:text-destructive"
                            @click="removeLine(po.lines.indexOf(line))"
                        >
                            <Trash2 class="size-4" />
                        </button>
                    </template>
                </DataTable>

                <!-- Totals sit in their own panel rather than as colspan rows
                     under the inputs: the line table is mostly form controls,
                     and a right-aligned money column crammed into it lines up
                     with nothing and reads as another editable field. -->
                <div v-if="po.lines.length" class="mt-4 flex justify-end">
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
                            <dt class="font-medium text-foreground">Order total</dt>
                            <dd class="text-lg font-semibold tabular-nums text-foreground">
                                <MoneyDisplay :amount="total" />
                            </dd>
                        </div>
                        <p class="border-t pt-2 text-xs text-muted-foreground">
                            {{ po.lines.length }} line{{ po.lines.length === 1 ? '' : 's' }} · owed to the
                            supplier as each delivery arrives
                        </p>
                    </dl>
                </div>
            </FormSection>

            <div class="mt-6 flex flex-wrap justify-end gap-2">
                <button class="btn-ghost" @click="router.push({ name: 'purchasing.orders' })">Cancel</button>
                <template v-if="po.is_editable">
                    <button class="btn-outline" :disabled="!canSave" @click="save()">
                        {{ busy ? 'Saving…' : 'Save draft' }}
                    </button>
                    <!-- The common path: write it and commit it in one go. -->
                    <button v-if="auth.can('purchasing.orders.confirm')" class="btn-primary" :disabled="!canSave" @click="save({ thenConfirm: true })">
                        <CheckCircle2 class="size-4" /> Save &amp; confirm
                    </button>
                </template>
            </div>
        </template>
    </div>
</template>
