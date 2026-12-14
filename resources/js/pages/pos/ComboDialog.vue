<script setup>
import { ref, computed, watch } from 'vue';
import { useMoney } from '@/composables/useMoney';
import PosDialog from '@/components/PosDialog.vue';
import { Loader2, ArrowLeft, Layers, Minus, Plus } from 'lucide-vue-next';

const { format } = useMoney();

const props = defineProps({
    open: { type: Boolean, default: false },
    combos: { type: Array, default: () => [] },
    busy: { type: Boolean, default: false },
    error: { type: String, default: '' },
    initial: { type: Object, default: null },
});

const emit = defineEmits(['add', 'close']);

const combo = ref(null);
const picks = ref({});
const qty = ref(1);
const MAX_QTY = 99;
const bump = (d) => { qty.value = Math.min(MAX_QTY, Math.max(1, qty.value + d)); };

watch(
    () => props.open,
    (isOpen) => {
        if (!isOpen) return;
        combo.value = null;
        picks.value = {};
        qty.value = 1;
        if (props.initial) chooseCombo(props.initial);
    }
);

function chooseCombo(c) {
    combo.value = c;
    qty.value = 1;
    // Preselect the first option of every single-choice slot so a simple combo
    // is one tap away (only if it's strictly required or max is 1).
    picks.value = Object.fromEntries(
        (c.slots || []).map((s) => [
            s.id, 
            s.max_choices === 1 && s.options.length ? [s.options[0].menu_item_variant_id] : []
        ])
    );
}

function toggle(slot, variantId) {
    const chosen = picks.value[slot.id] || [];
    const i = chosen.indexOf(variantId);

    if (i !== -1) {
        chosen.splice(i, 1);
    } else if (slot.max_choices === 1) {
        // Single-choice slot behaves like a radio.
        picks.value[slot.id] = [variantId];
        return;
    } else if (chosen.length < slot.max_choices) {
        chosen.push(variantId);
    }

    picks.value[slot.id] = [...chosen];
}

const isChosen = (slot, variantId) => (picks.value[slot.id] || []).includes(variantId);

const isSlotValid = (slot) => {
    const n = (picks.value[slot.id] || []).length;
    return n >= slot.min_choices && n <= slot.max_choices;
};

// Upgrades are charged on top of the fixed combo price.
const upgrades = computed(() => {
    if (!combo.value) return 0;
    return (combo.value.slots || []).reduce((sum, s) => {
        return (
            sum +
            (picks.value[s.id] || []).reduce((inner, vid) => {
                const opt = s.options.find((o) => o.menu_item_variant_id === vid);
                return inner + (opt?.price_delta ?? 0);
            }, 0)
        );
    }, 0);
});

// What the picked items cost bought separately (their own menu prices).
const itemsTotal = computed(() => {
    if (!combo.value) return 0;
    return (combo.value.slots || []).reduce((sum, s) => {
        const chosen = (picks.value[s.id] || [])
            .map((vid) => s.options.find((o) => o.menu_item_variant_id === vid))
            .filter(Boolean);
        return sum + chosen.reduce((inner, o) => inner + (o.price ?? 0), 0) * (s.quantity ?? 1);
    }, 0);
});
const saving = computed(() => (combo.value ? itemsTotal.value - total.value : 0));
// A slot with a single option is a fixed item; only older combos still have real choices.
const isFixed = (slot) => (slot.options || []).length === 1;

const total = computed(() => (combo.value ? combo.value.price + upgrades.value : 0));

const valid = computed(() => {
    if (!combo.value) return false;
    return (combo.value.slots || []).every((s) => isSlotValid(s));
});

function add() {
    if (!valid.value) return;
    const choices = [];
    for (const slot of combo.value.slots) {
        for (const vid of picks.value[slot.id] || []) {
            choices.push({ combo_slot_id: slot.id, menu_item_variant_id: vid });
        }
    }
    emit('add', { combo_id: combo.value.id, choices, quantity: qty.value });
}
</script>

<template>
    <PosDialog
        :open="open"
        :title="combo ? combo.name : 'Deals & combos'"
        :subtitle="combo ? 'What is included' : 'Pick a deal to start'"
        :icon="combo ? null : Layers"
        size="2xl"
        :busy="busy"
        body-class="px-5 py-4"
        @close="emit('close')"
    >
        <template #leading>
            <button
                v-if="combo"
                type="button"
                class="grid size-9 shrink-0 place-items-center rounded-full text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                title="Back to deals"
                @click="combo = null"
            >
                <ArrowLeft class="size-5" />
            </button>
        </template>
                    
                    <!-- Pick a combo (Grid View) -->
                    <div v-if="!combo" class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
                        <button
                            v-for="c in combos" :key="c.id"
                            class="group flex flex-col overflow-hidden rounded-xl border-2 border-primary/30 bg-card text-left shadow-sm transition-all hover:-translate-y-0.5 hover:border-primary hover:shadow-md active:scale-[0.98]"
                            @click="chooseCombo(c)"
                        >
                            <span class="relative block aspect-square w-full overflow-hidden bg-muted">
                                <img v-if="c.image_url" :src="c.image_url" alt="" loading="lazy" class="size-full object-cover transition duration-300 group-hover:scale-110" />
                                <span v-else class="grid size-full place-items-center text-muted-foreground/30"><Layers class="size-10" /></span>
                                <span class="absolute left-2 top-2 rounded-md bg-primary/90 px-2 py-1 text-[10px] font-bold text-primary-foreground">Deal</span>
                            </span>
                            <span class="flex flex-1 flex-col justify-between gap-1 p-3">
                                <span class="line-clamp-2 text-sm font-semibold leading-tight">{{ c.name }}</span>
                                <div class="flex items-center justify-between">
                                    <span class="text-base font-bold text-primary">{{ format(c.price) }}</span>
                                    <span class="text-[11px] text-muted-foreground">{{ c.slots.length }} {{ c.slots.length === 1 ? 'item' : 'items' }}</span>
                                </div>
                            </span>
                        </button>
                        <div v-if="!combos.length" class="col-span-full py-16 text-center">
                            <Layers class="mx-auto size-12 text-muted-foreground/30 mb-3" />
                            <p class="text-muted-foreground">No combos are set up yet.</p>
                        </div>
                    </div>

                    <!-- Build the chosen combo (Builder View) -->
                    <div v-else class="space-y-6">
                        
                        <!-- Combo Summary Card -->
                        <div class="flex items-center gap-4 rounded-xl bg-primary/5 p-4 ring-1 ring-primary/10">
                            <div class="flex size-16 shrink-0 items-center justify-center rounded-lg bg-muted overflow-hidden">
                                <img v-if="combo.image_url" :src="combo.image_url" alt="" class="size-full object-cover" />
                                <Layers v-else class="size-8 text-muted-foreground/40" />
                            </div>
                            <div class="flex-1">
                                <h3 class="text-lg font-bold text-foreground">{{ combo.name }}</h3>
                                <p class="text-sm text-muted-foreground">Combo price: <span class="font-semibold text-foreground">{{ format(combo.price) }}</span></p>
                            </div>
                        </div>

                        <!-- Included items: fixed lines with quantity and price -->
                        <div v-if="combo.slots.some(isFixed)" class="overflow-hidden rounded-xl border bg-card shadow-sm">
                            <div class="grid grid-cols-[1fr_auto_auto] gap-x-4 bg-muted/50 px-4 py-2 text-[11px] font-bold uppercase tracking-wide text-muted-foreground">
                                <span>Included items</span><span class="text-right">Qty</span><span class="w-24 text-right">Price</span>
                            </div>
                            <div v-for="slot in combo.slots.filter(isFixed)" :key="slot.id"
                                class="grid grid-cols-[1fr_auto_auto] items-center gap-x-4 border-t px-4 py-2.5 text-sm">
                                <span class="min-w-0 truncate font-medium text-foreground">{{ slot.options[0].name }}</span>
                                <span class="text-right tabular-nums text-muted-foreground">×{{ slot.quantity ?? 1 }}</span>
                                <span class="w-24 text-right tabular-nums">{{ format((slot.options[0].price ?? 0) * (slot.quantity ?? 1)) }}</span>
                            </div>
                        </div>

                        <!-- Older combos that still offer a pick -->
                        <div v-for="slot in combo.slots.filter((s) => !isFixed(s))" :key="slot.id" class="rounded-xl border bg-card p-4 shadow-sm">
                            <div class="mb-3">
                                <h4 class="text-base font-bold text-foreground">
                                    {{ slot.name }}
                                    <span v-if="(slot.quantity ?? 1) > 1" class="text-primary">×{{ slot.quantity }}</span>
                                </h4>
                                <p class="text-xs text-muted-foreground">
                                    Choose {{ slot.min_choices === slot.max_choices ? slot.min_choices : `${slot.min_choices} to ${slot.max_choices}` }}
                                </p>
                            </div>
                            <div class="grid gap-2 sm:grid-cols-2">
                                <button
                                    v-for="o in slot.options" :key="o.id"
                                    class="flex items-center justify-between gap-2 rounded-lg border-2 p-3 text-left transition-all"
                                    :class="isChosen(slot, o.menu_item_variant_id) ? 'border-primary bg-primary/5 ring-1 ring-primary/20' : 'border-transparent bg-muted/50 hover:bg-muted'"
                                    @click="toggle(slot, o.menu_item_variant_id)"
                                >
                                    <div class="min-w-0 flex-1">
                                        <span class="block truncate text-sm font-medium text-foreground">{{ o.name }}</span>
                                        <span v-if="o.price_delta" class="text-xs font-semibold text-primary">+ {{ format(o.price_delta) }}</span>
                                        <span v-else class="text-xs text-muted-foreground">Included</span>
                                    </div>
                                    <div v-if="isChosen(slot, o.menu_item_variant_id)" class="flex size-5 shrink-0 items-center justify-center rounded-full bg-primary text-primary-foreground">
                                        <svg class="size-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                                    </div>
                                    <div v-else class="flex size-5 shrink-0 items-center justify-center rounded-full border border-muted-foreground/30"></div>
                                </button>
                            </div>
                            <p v-if="!isSlotValid(slot) && slot.min_choices > 0" class="mt-2 text-xs font-medium text-destructive">
                                Please select at least {{ slot.min_choices }} item(s) for this group.
                            </p>
                        </div>

                        <!-- Sum of the items against the deal price -->
                        <div class="space-y-1 rounded-xl bg-muted/40 px-4 py-3 text-sm">
                            <div class="flex justify-between text-muted-foreground"><span>Items bought separately</span><span class="tabular-nums">{{ format(itemsTotal * qty) }}</span></div>
                            <div v-if="saving > 0" class="flex justify-between font-medium text-emerald-600"><span>Deal saves</span><span class="tabular-nums">− {{ format(saving * qty) }}</span></div>
                            <div class="flex justify-between border-t pt-1 text-base font-bold text-foreground"><span>Combo price{{ qty > 1 ? ` × ${qty}` : '' }}</span><span class="tabular-nums">{{ format(total * qty) }}</span></div>
                        </div>
                    </div>

                    <p v-if="error" class="mt-4 rounded-lg bg-destructive/10 px-3 py-2 text-sm font-medium text-destructive">{{ error }}</p>

        <template v-if="combo" #footer>
            <div class="flex items-center gap-3">
                <div class="min-w-0 flex-1">
                    <p class="text-xl font-bold tabular-nums text-primary">{{ format(total * qty) }}</p>
                    <p v-if="upgrades > 0" class="truncate text-xs text-muted-foreground">
                        {{ format(combo.price) }} base + {{ format(upgrades) }} upgrades
                    </p>
                </div>
                <div class="flex shrink-0 items-center overflow-hidden rounded-lg border border-input bg-background">
                    <button type="button" class="grid size-12 place-items-center text-muted-foreground transition-colors hover:bg-muted disabled:opacity-40" :disabled="qty <= 1" aria-label="One fewer deal" @click="bump(-1)"><Minus class="size-4" /></button>
                    <span class="w-10 text-center text-base font-bold tabular-nums">{{ qty }}</span>
                    <button type="button" class="grid size-12 place-items-center text-muted-foreground transition-colors hover:bg-muted disabled:opacity-40" :disabled="qty >= MAX_QTY" aria-label="One more deal" @click="bump(1)"><Plus class="size-4" /></button>
                </div>
                <button class="btn-primary !h-12 shrink-0 px-6 text-base font-bold shadow-lg shadow-primary/20" :disabled="!valid || busy" @click="add">
                    <Loader2 v-if="busy" class="size-5 animate-spin" />
                    <template v-else>Add to order</template>
                </button>
            </div>
        </template>
    </PosDialog>
</template>