<script setup>
import { ref, computed, watch } from 'vue';
import { Loader2, MapPin } from 'lucide-vue-next';
import PosDialog from '@/components/PosDialog.vue';

/**
 * Where a delivery is going, for a caller who is not a customer.
 *
 * Most deliveries are for a stranger who rang once. Making the cashier create
 * a customer record just to capture a street address filled the customer book
 * with one-off rows nobody looked at again, and it cost a lookup, a create and
 * an address save at the exact moment there is a rider waiting at the counter.
 *
 * These three fields live on the ORDER as free text. They reach the delivery
 * board, the rider's slip, the receipt and the reports, and they create
 * nothing — a regular who should be on the books is still attached with the
 * Customer button, and their saved address wins over anything typed here.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    orderNumber: { type: [String, Number], default: null },
    busy: { type: Boolean, default: false },
    error: { type: String, default: '' },
    // What the order already carries, so reopening this edits rather than retypes.
    initial: { type: Object, default: () => ({}) },
});

const emit = defineEmits(['save', 'close']);

const name = ref('');
const phone = ref('');
const address = ref('');

watch(
    () => props.open,
    (isOpen) => {
        if (!isOpen) return;
        name.value = props.initial?.customer_name || '';
        phone.value = props.initial?.customer_phone || '';
        address.value = props.initial?.delivery_address || '';
    },
    { immediate: true },
);

// A rider can find a door without a name, and can ring ahead without one — but
// not without somewhere to go.
const canSave = computed(() => !!address.value.trim());

function save() {
    if (!canSave.value || props.busy) return;

    emit('save', {
        customer_name: name.value.trim() || null,
        customer_phone: phone.value.trim() || null,
        delivery_address: address.value.trim(),
    });
}
</script>

<template>
    <PosDialog
        :open="open"
        title="Delivery details"
        :icon="MapPin"
        size="md"
        :busy="busy"
        @close="emit('close')"
    >
        <template #subtitle>
            Where <span v-if="orderNumber" class="font-medium text-foreground">#{{ orderNumber }}</span> is going · no customer is created
        </template>

        <div class="space-y-3">
            <div>
                <label class="label">Address <span class="text-destructive">*</span></label>
                <textarea
                    v-model="address"
                    rows="2"
                    class="input h-auto py-2"
                    placeholder="House 12, Street 4, Gulberg"
                    maxlength="500"
                ></textarea>
                <p class="mt-1 text-xs text-muted-foreground">Printed on the rider's slip and shown on the delivery board.</p>
            </div>

            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <label class="label">Name</label>
                    <input v-model="name" class="input" placeholder="Ayesha" maxlength="255" />
                </div>
                <div>
                    <label class="label">Phone</label>
                    <input v-model="phone" class="input" placeholder="0300 1234567" maxlength="64" />
                </div>
            </div>

            <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">
                {{ error }}
            </p>
        </div>

        <template #footer>
            <div class="flex justify-end gap-2">
                <button class="btn-ghost" :disabled="busy" @click="emit('close')">Cancel</button>
                <button class="btn-primary" :disabled="busy || !canSave" @click="save">
                    <Loader2 v-if="busy" class="size-4 animate-spin" /> Save details
                </button>
            </div>
        </template>
    </PosDialog>
</template>
