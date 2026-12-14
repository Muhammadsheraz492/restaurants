<script setup>
import { ref, computed, watch } from 'vue';
import { useMoney } from '@/composables/useMoney';
import SearchableSelect from '@/components/SearchableSelect.vue';
import PosDialog from '@/components/PosDialog.vue';
import { Plus, Minus, UtensilsCrossed } from 'lucide-vue-next';

const props = defineProps({
    open: { type: Boolean, default: false },
    item: { type: Object, default: null },
    variantIndex: { type: Array, default: () => [] },
});
const emit = defineEmits(['add', 'close']);

const { format } = useMoney();

const variantId = ref(null);
const quantity = ref(1);
const MAX_LINE_QUANTITY = 999;
const selected = ref({});
const notes = ref('');
const half = ref(false);
const halfOtherId = ref(null);

// Map variantIndex for the SearchableSelect dropdown
const halfOptions = computed(() => 
    props.variantIndex.map(v => ({ value: v.id, label: `${v.label} · ${format(v.price)}` }))
);

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen && props.item) {
            const def = props.item.variants.find((v) => v.is_default) || props.item.variants[0];
            variantId.value = def?.id ?? null;
            quantity.value = 1;
            selected.value = {};
            notes.value = '';
            half.value = false;
            halfOtherId.value = null;
        }
    }
);

const currentVariant = computed(() => props.item?.variants.find((v) => v.id === variantId.value) || null);
const halfOther = computed(() => props.variantIndex.find((v) => v.id === halfOtherId.value) || null);

const qtyOf = (gid, mid) => selected.value[gid]?.[mid] ?? 0;
const isSelected = (gid, mid) => qtyOf(gid, mid) > 0;
// Min/max selections apply to the total number of units chosen in a group,
// not merely to the number of different options. For example, one add-on at
// quantity 10 satisfies a minimum of 10.
const pickedCount = (gid) => Object.values(selected.value[gid] || {})
    .reduce((total, qty) => total + (Number(qty) || 0), 0);

function setQty(group, modId, qty) {
    const next = { ...(selected.value[group.id] || {}) };
    if (qty > 0) next[modId] = Math.min(99, qty);
    else delete next[modId];
    selected.value = { ...selected.value, [group.id]: next };
}

function pick(group, modId) {
    if (isSelected(group.id, modId)) {
        if (group.selection_type !== 'single') setQty(group, modId, 0);
        return;
    }
    if (group.selection_type === 'single') {
        selected.value = { ...selected.value, [group.id]: { [modId]: 1 } };
        return;
    }
    if (group.max_selections && pickedCount(group.id) >= group.max_selections) return;
    setQty(group, modId, 1);
}

function step(group, modId, delta) {
    if (delta > 0 && group.max_selections && pickedCount(group.id) >= group.max_selections) return;
    setQty(group, modId, qtyOf(group.id, modId) + delta);
}

const modifierLines = computed(() =>
    Object.entries(selected.value).flatMap(([, mods]) =>
        Object.entries(mods).map(([id, qty]) => ({ modifier_id: Number(id), quantity: qty }))
    )
);

const unitPrice = computed(() => {
    if (half.value && currentVariant.value && halfOther.value) {
        return Math.round(currentVariant.value.price * 0.5) + Math.round(halfOther.value.price * 0.5);
    }
    return currentVariant.value?.price ?? 0;
});

const modifierTotal = computed(() => {
    let mods = 0;
    for (const g of props.item?.modifier_groups || []) {
        for (const m of g.modifiers) mods += m.price_delta * qtyOf(g.id, m.id);
    }
    return mods;
});

const lineTotal = computed(() => (unitPrice.value + modifierTotal.value) * quantity.value);

const unmetGroup = computed(
    () =>
        (props.item?.modifier_groups || []).find(
            (g) => (g.is_required || g.min_selections > 0) && pickedCount(g.id) < Math.max(1, g.min_selections || 0)
        ) || null
);

const canAdd = computed(() => !!currentVariant.value && !unmetGroup.value && !(half.value && !halfOtherId.value));

function changeQuantity(delta) {
    quantity.value = Math.min(MAX_LINE_QUANTITY, Math.max(1, quantity.value + delta));
}

function submit() {
    if (!canAdd.value) return;
    const line = {
        quantity: quantity.value,
        modifiers: modifierLines.value,
        notes: notes.value || null,
    };
    if (half.value && halfOther.value) {
        line.halves = [
            { variant_id: currentVariant.value.id, multiplier: 0.5 },
            { variant_id: halfOther.value.id, multiplier: 0.5 },
        ];
    } else {
        line.variant_id = currentVariant.value.id;
    }
    emit('add', line);
    emit('close');
}
</script>

<template>
    <PosDialog
        :open="open && !!item"
        :title="item?.name || ''"
        subtitle="Choose the options, then add it to the order"
        :icon="UtensilsCrossed"
        size="lg"
        body-class="space-y-5 px-5 py-4"
        @close="emit('close')"
    >
        <template v-if="item">
                    
                    <!-- Quantity & Base Price -->
                    <div class="flex items-center justify-between rounded-xl bg-primary/5 p-4 ring-1 ring-primary/10">
                        <div>
                            <p class="text-xs font-medium text-muted-foreground">{{ item.variants.length > 1 ? 'Base Price' : 'Item Price' }}</p>
                            <p class="text-2xl font-bold text-primary">{{ format(unitPrice) }}</p>
                        </div>
                        <div class="flex items-center gap-3">
                            <button type="button" class="flex size-10 items-center justify-center rounded-full border border-primary/30 bg-card text-primary hover:bg-primary/10 transition-colors" @click="changeQuantity(-1)">
                                <Minus class="size-5" />
                            </button>
                            <span class="w-8 text-center text-xl font-bold tabular-nums text-foreground">{{ quantity }}</span>
                            <button type="button" class="flex size-10 items-center justify-center rounded-full bg-primary text-primary-foreground hover:bg-primary/90 transition-colors" @click="changeQuantity(1)">
                                <Plus class="size-5" />
                            </button>
                        </div>
                    </div>

                    <!-- Variants -->
                    <div v-if="item.variants.length > 1">
                        <p class="mb-2 text-sm font-bold text-foreground">Choose Variant</p>
                        <div class="grid gap-2 sm:grid-cols-2">
                            <button 
                                v-for="v in item.variants" :key="v.id"
                                type="button"
                                class="flex items-center justify-between gap-2 rounded-xl border-2 p-3 text-left transition-all"
                                :class="variantId === v.id ? 'border-primary bg-primary/5' : 'border-transparent bg-muted/50 hover:bg-muted'"
                                @click="variantId = v.id"
                            >
                                <div class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold text-foreground truncate">{{ v.name }}</span>
                                    <span class="text-xs text-muted-foreground">{{ format(v.price) }}</span>
                                </div>
                                <div v-if="variantId === v.id" class="flex size-5 items-center justify-center rounded-full bg-primary text-primary-foreground">
                                    <svg class="size-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                                </div>
                            </button>
                        </div>
                    </div>

                    <!-- Half & Half -->
                    <div v-if="item.allows_half_and_half" class="rounded-xl border bg-card p-4 shadow-sm">
                        <label class="flex items-center gap-3 cursor-pointer">
                            <input type="checkbox" v-model="half" class="size-5 rounded border-muted-foreground/30 text-primary focus:ring-primary focus:ring-offset-0" />
                            <div>
                                <span class="text-sm font-semibold text-foreground">Half & Half</span>
                                <p class="text-xs text-muted-foreground">Mix two variants for half the price each</p>
                            </div>
                        </label>
                        <div v-if="half" class="mt-3">
                            <p class="mb-1.5 text-xs font-medium text-muted-foreground">Select second half</p>
                            <SearchableSelect 
                                v-model="halfOtherId" 
                                :options="halfOptions" 
                                placeholder="Choose the other half..." 
                                class="w-full"
                            />
                        </div>
                    </div>

                    <!-- Modifier Groups -->
                    <div v-for="g in item.modifier_groups" :key="g.id">
                        <div class="mb-2 flex items-center justify-between">
                            <p class="text-sm font-bold text-foreground">{{ g.name }}</p>
                            <span class="text-[10px] font-bold uppercase tracking-wide px-2 py-0.5 rounded-full"
                                :class="(g.is_required || g.min_selections) ? 'bg-destructive/10 text-destructive' : 'bg-muted text-muted-foreground'">
                                {{ (g.is_required || g.min_selections) ? 'Required' : 'Optional' }}
                            </span>
                        </div>
                        <p class="mb-3 text-xs text-muted-foreground">
                            {{ g.selection_type === 'single' ? 'Choose one' : 'Choose up to ' + (g.max_selections || 'any') }}
                        </p>
                        
                        <div class="grid gap-2 sm:grid-cols-2">
                            <div
                                v-for="m in g.modifiers" :key="m.id"
                                class="flex items-center justify-between gap-2 rounded-xl border p-3 transition-all"
                                :class="isSelected(g.id, m.id) ? 'border-primary bg-primary/5 ring-1 ring-primary/20' : 'border-border bg-card hover:border-muted-foreground/20'"
                            >
                                <button type="button" class="min-w-0 flex-1 text-left" @click="pick(g, m.id)">
                                    <span class="block text-sm font-medium text-foreground truncate">{{ m.name }}</span>
                                    <span v-if="m.price_delta" class="text-xs text-primary font-semibold">+ {{ format(m.price_delta) }}</span>
                                </button>

                                <div v-if="isSelected(g.id, m.id)" class="flex shrink-0 items-center gap-2">
                                    <button
                                        type="button"
                                        class="flex size-7 items-center justify-center rounded-md border border-primary/30 text-primary hover:bg-primary/10"
                                        @click="step(g, m.id, -1)">
                                        <Minus class="size-3.5" />
                                    </button>
                                    <span class="w-5 text-center text-sm font-bold tabular-nums text-foreground">{{ qtyOf(g.id, m.id) }}</span>
                                    <button
                                        type="button"
                                        class="flex size-7 items-center justify-center rounded-md bg-primary text-primary-foreground hover:bg-primary/90"
                                        @click="step(g, m.id, 1)">
                                        <Plus class="size-3.5" />
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Notes -->
                    <div>
                        <p class="mb-2 text-sm font-bold text-foreground">Special Instructions</p>
                        <textarea 
                            v-model="notes" 
                            rows="2" 
                            class="input w-full resize-none" 
                            placeholder="e.g., No onions, extra sauce, allergy info..."
                        ></textarea>
                    </div>
        </template>

        <template #footer>
            <p v-if="unmetGroup" class="mb-2 text-center text-xs font-medium text-destructive">
                Pick at least {{ unmetGroup.min_selections || 1 }} for {{ unmetGroup.name }}
            </p>
            <button class="btn-primary flex w-full items-center justify-center gap-2 !h-12 text-base font-bold shadow-lg shadow-primary/20" :disabled="!canAdd" @click="submit">
                <span>Add to order</span>
                <span class="rounded-full bg-white/20 px-2.5 py-0.5 text-sm tabular-nums">{{ format(lineTotal) }}</span>
            </button>
        </template>
    </PosDialog>
</template>
