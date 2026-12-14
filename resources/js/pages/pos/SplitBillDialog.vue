<script setup>
import { useAuthStore } from '@/stores/auth';
import { ref, computed, watch } from 'vue';
import { TablesApi } from '@/lib/tables';
import { useMoney } from '@/composables/useMoney';
import { Users, ListChecks, Check, Loader2, Minus, Plus, Scissors, Trash2 } from 'lucide-vue-next';
import PosDialog from '@/components/PosDialog.vue';
import NumberInput from '@/components/NumberInput.vue';
import { autoHideRef } from '@/lib/autoHide';

const auth = useAuthStore();

const { format } = useMoney();
const canTakePayment = computed(() => auth.can('pos.payment.take'));

const props = defineProps({
    open: { type: Boolean, default: false },
    order: { type: Object, default: null },
});

const emit = defineEmits(['close', 'changed']);

const mode = ref('evenly');
const people = ref(2);
const busy = ref(false);
const error = autoHideRef('');
const plan = ref(null);

// Active lines are the only splittable ones — a voided line is nobody's bill.
const lines = computed(() => (props.order?.items || []).filter((i) => !i.is_voided));
const payable = computed(() =>
    Math.max(0, (props.order?.subtotal ?? 0) - (props.order?.discount_total ?? 0))
);

/* By-item: each line is assigned to a bill number, 1..billCount. */
const billCount = ref(2);
const assignment = ref({});

watch(
    () => props.open,
    (isOpen) => {
        if (!isOpen) return;
        error.value = '';
        plan.value = null;
        people.value = 2;
        billCount.value = 2;
        // Everything starts on bill 1 so the split is always complete.
        assignment.value = Object.fromEntries(lines.value.map((l) => [l.id, 1]));
        loadExisting();
    }
);

// Auto-reassign items if the user reduces the number of bills
watch(billCount, (newCount) => {
    for (const id in assignment.value) {
        if (assignment.value[id] > newCount) {
            assignment.value[id] = newCount;
        }
    }
});

async function loadExisting() {
    if (!props.order?.id) return;
    try {
        plan.value = await TablesApi.splits(props.order.id);
    } catch (_) {
        plan.value = null;
    }
}

const groups = computed(() => {
    const out = [];
    for (let bill = 1; bill <= billCount.value; bill++) {
        const ids = lines.value.filter((l) => Number(assignment.value[l.id]) === bill).map((l) => l.id);
        out.push({
            label: `Bill ${bill}`,
            order_item_ids: ids,
            total: lines.value
                .filter((l) => ids.includes(l.id))
                .reduce((sum, l) => sum + Number(l.line_total || 0), 0),
        });
    }
    return out;
});

// Every bill must have at least one line, or the server rejects the split.
const byItemValid = computed(() => groups.value.every((g) => g.order_item_ids.length > 0));

async function applyEvenly() {
    busy.value = true;
    error.value = '';
    try {
        plan.value = await TablesApi.splitEvenly(props.order.id, Number(people.value));
        emit('changed');
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not split that bill.';
    } finally {
        busy.value = false;
    }
}

async function applyByItem() {
    busy.value = true;
    error.value = '';
    try {
        plan.value = await TablesApi.splitByItem(
            props.order.id,
            groups.value.map((g) => ({ label: g.label, order_item_ids: g.order_item_ids }))
        );
        emit('changed');
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not split that bill.';
    } finally {
        busy.value = false;
    }
}

async function paySplit(split) {
    busy.value = true;
    error.value = '';
    try {
        plan.value = await TablesApi.paySplit(props.order.id, split.id);
        emit('changed');
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not settle that bill.';
    } finally {
        busy.value = false;
    }
}

async function clearSplit() {
    busy.value = true;
    error.value = '';
    try {
        await TablesApi.clearSplits(props.order.id);
        plan.value = null;
        emit('changed');
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not clear the split.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <PosDialog
        :open="open"
        title="Split the bill"
        :icon="Scissors"
        size="xl"
        :busy="busy"
        body-class=""
        @close="emit('close')"
    >
        <template #subtitle>
            Order #{{ order?.order_number }} · <span class="font-semibold text-foreground">{{ format(payable) }}</span> to divide
        </template>

                <!-- Tabs -->
                <div class="px-6 pt-4">
                    <div class="inline-flex w-full rounded-lg bg-muted p-1">
                        <button 
                            class="flex-1 flex items-center justify-center gap-2 rounded-md px-4 py-2 text-sm font-medium transition-all"
                            :class="mode === 'evenly' ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground'"
                            @click="mode = 'evenly'"
                        >
                            <Users class="size-4" /> Split Evenly
                        </button>
                        <button 
                            class="flex-1 flex items-center justify-center gap-2 rounded-md px-4 py-2 text-sm font-medium transition-all"
                            :class="mode === 'by_item' ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground'"
                            @click="mode = 'by_item'"
                        >
                            <ListChecks class="size-4" /> Split by Item
                        </button>
                    </div>
                </div>

                <!-- Scrollable Body -->
                <div class="flex-1 overflow-y-auto px-6 py-5 space-y-6">
                    
                    <!-- Evenly Mode -->
                    <div v-if="mode === 'evenly'" class="space-y-5">
                        <div class="rounded-xl bg-primary/5 p-4 ring-1 ring-primary/10 text-center">
                            <p class="text-sm text-muted-foreground">Total to divide</p>
                            <p class="text-3xl font-bold text-primary">{{ format(payable) }}</p>
                        </div>

                        <div class="flex items-center justify-between rounded-xl border bg-card p-4 shadow-sm">
                            <div>
                                <p class="text-sm font-semibold text-foreground">Number of Guests</p>
                                <p class="text-xs text-muted-foreground">How many ways to split?</p>
                            </div>
                            <div class="flex items-center gap-3">
                                <button type="button" class="flex size-9 items-center justify-center rounded-full border border-muted-foreground/20 text-foreground hover:bg-muted" @click="people = Math.max(2, people - 1)">
                                    <Minus class="size-4" />
                                </button>
                                <NumberInput v-model="people" min="2" max="50" class="!h-10 w-16 text-lg font-bold" align="center" />
                                <button type="button" class="flex size-9 items-center justify-center rounded-full bg-primary text-primary-foreground hover:bg-primary/90" @click="people = Math.min(50, people + 1)">
                                    <Plus class="size-4" />
                                </button>
                            </div>
                        </div>

                        <div class="rounded-xl border-2 border-dashed border-primary/30 bg-primary/5 p-6 text-center">
                            <p class="text-sm text-muted-foreground mb-1">Each guest pays approx</p>
                            <p class="text-4xl font-bold text-primary">{{ format(Math.floor(payable / Math.max(2, people))) }}</p>
                            <p class="text-xs text-muted-foreground mt-2">Odd paisa are spread across the first bills to match the exact total.</p>
                        </div>

                        <button class="btn-primary w-full !h-12 text-base font-bold shadow-lg shadow-primary/20" :disabled="busy || people < 2" @click="applyEvenly">
                            <Loader2 v-if="busy" class="size-5 animate-spin" />
                            <template v-else>Apply Even Split</template>
                        </button>
                    </div>

                    <!-- By Item Mode -->
                    <div v-else class="space-y-5">
                        <div class="flex items-center justify-between rounded-xl border bg-card p-4 shadow-sm">
                            <div>
                                <p class="text-sm font-semibold text-foreground">Number of Bills</p>
                                <p class="text-xs text-muted-foreground">Create separate bills for items</p>
                            </div>
                            <div class="flex items-center gap-3">
                                <button type="button" class="flex size-9 items-center justify-center rounded-full border border-muted-foreground/20 text-foreground hover:bg-muted" @click="billCount = Math.max(2, billCount - 1)">
                                    <Minus class="size-4" />
                                </button>
                                <NumberInput v-model="billCount" min="2" max="10" class="!h-10 w-16 text-lg font-bold" align="center" />
                                <button type="button" class="flex size-9 items-center justify-center rounded-full bg-primary text-primary-foreground hover:bg-primary/90" @click="billCount = Math.min(10, billCount + 1)">
                                    <Plus class="size-4" />
                                </button>
                            </div>
                        </div>

                        <div class="space-y-2">
                            <p class="text-xs font-bold uppercase tracking-wide text-muted-foreground">Assign Items</p>
                            <div v-for="l in lines" :key="l.id" class="rounded-xl border bg-card p-3 shadow-sm">
                                <div class="flex items-center justify-between mb-3">
                                    <div class="min-w-0 flex-1">
                                        <p class="text-sm font-semibold text-foreground truncate">{{ l.name }} <span class="text-muted-foreground font-normal">× {{ l.quantity }}</span></p>
                                        <p class="text-xs text-muted-foreground">{{ format(l.line_total) }}</p>
                                    </div>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    <button 
                                        v-for="n in billCount" :key="n"
                                        class="px-3 py-1.5 rounded-lg text-xs font-semibold transition-all border"
                                        :class="assignment[l.id] === n ? 'bg-primary text-primary-foreground border-primary shadow-sm' : 'bg-muted/50 text-muted-foreground border-transparent hover:bg-muted'"
                                        @click="assignment[l.id] = n"
                                    >
                                        Bill {{ n }}
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Summary -->
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div v-for="(g, i) in groups" :key="i" class="rounded-lg border bg-muted/30 p-3">
                                <div class="flex items-center justify-between mb-1">
                                    <span class="text-xs font-bold uppercase tracking-wide text-muted-foreground">{{ g.label }}</span>
                                    <span class="text-[10px] font-medium text-muted-foreground">{{ g.order_item_ids.length }} items</span>
                                </div>
                                <p class="text-lg font-bold text-foreground">{{ format(g.total) }}</p>
                            </div>
                        </div>

                        <button class="btn-primary w-full !h-12 text-base font-bold shadow-lg shadow-primary/20" :disabled="busy || !byItemValid" @click="applyByItem">
                            <Loader2 v-if="busy" class="size-5 animate-spin" />
                            <template v-else>Apply Item Split</template>
                        </button>
                        <p v-if="!byItemValid" class="text-center text-xs text-destructive font-medium">Every bill needs at least one item assigned.</p>
                    </div>

                    <!-- Current Plan -->
                    <div v-if="plan?.splits?.length" class="pt-4 border-t">
                        <div class="flex items-center justify-between mb-4">
                            <h3 class="text-base font-bold text-foreground">Current Split Plan</h3>
                            <button class="btn-ghost !h-8 !text-xs text-destructive hover:bg-destructive/10" :disabled="busy" @click="clearSplit">
                                <Trash2 class="size-3.5 mr-1" /> Clear Split
                            </button>
                        </div>
                        
                        <div class="space-y-3">
                            <div v-for="s in plan.splits" :key="s.id" class="rounded-xl border bg-card p-4 shadow-sm">
                                <div class="flex items-center justify-between mb-3">
                                    <div class="flex items-center gap-2">
                                        <span class="text-base font-bold text-foreground">{{ s.label }}</span>
                                        <span class="text-[10px] font-bold uppercase tracking-wide px-2 py-0.5 rounded-full"
                                            :class="s.status === 'paid' ? 'bg-emerald-500/10 text-emerald-600' : 'bg-amber-500/10 text-amber-600'">
                                            {{ s.status === 'paid' ? 'Paid' : 'Unpaid' }}
                                        </span>
                                    </div>
                                    <button 
                                        v-if="s.outstanding > 0 && canTakePayment" 
                                        class="btn-outline !h-8 !text-xs" 
                                        :disabled="busy" 
                                        @click="paySplit(s)"
                                    >
                                        <Check class="size-3.5 mr-1" /> Settle
                                    </button>
                                </div>
                                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 text-sm">
                                    <div>
                                        <p class="text-xs text-muted-foreground">Total Amount</p>
                                        <p class="font-semibold text-foreground">{{ format(s.amount) }}</p>
                                    </div>
                                    <div>
                                        <p class="text-xs text-muted-foreground">Outstanding</p>
                                        <p class="font-semibold" :class="s.outstanding > 0 ? 'text-amber-600' : 'text-emerald-600'">{{ format(s.outstanding) }}</p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="mt-4 rounded-lg bg-muted/40 p-3 text-xs text-muted-foreground text-center">
                            Allocated <span class="font-semibold text-foreground">{{ format(plan.meta.allocated) }}</span> of {{ format(plan.payable) }} · Paid <span class="font-semibold text-emerald-600">{{ format(plan.meta.paid) }}</span>
                        </div>
                    </div>

                    <div v-if="error" class="rounded-lg bg-destructive/10 px-3 py-2 text-sm font-medium text-destructive text-center">
                        {{ error }}
                    </div>
                </div>
    </PosDialog>
</template>
