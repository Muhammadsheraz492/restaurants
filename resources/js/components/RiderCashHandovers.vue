<script setup>
import { computed } from 'vue';
import { useMoney } from '@/composables/useMoney';
import { ArrowDownLeft, ArrowUpRight } from 'lucide-vue-next';

/**
 * Rider cash that crossed drawers (DLV-004).
 *
 * A COD sale counts in the drawer of the cashier who sent the order. When
 * somebody else receives the rider's cash, it sits in THEIR drawer — so before
 * either drawer is counted, this says who owes whom: "collect Rs 854 from
 * Ahmed" on one side, "hand Rs 854 to Ali" on the other.
 */
const props = defineProps({
    // { collect: [], hand_over: [], collect_total, hand_over_total }
    handovers: { type: Object, default: null },
});

const { format } = useMoney();

const collect = computed(() => props.handovers?.collect ?? []);
const handOver = computed(() => props.handovers?.hand_over ?? []);
const drawer = (id) => (id ? ` (drawer #${id})` : '');
</script>

<template>
    <div v-if="collect.length || handOver.length" class="space-y-3">
        <div v-if="collect.length" class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
            <p class="flex items-center gap-1.5 font-semibold">
                <ArrowDownLeft class="size-4 shrink-0" />
                Collect {{ format(handovers.collect_total) }} before counting
            </p>
            <p class="mt-0.5 text-xs">Rider cash for this drawer's orders was received by someone else.</p>
            <ul class="mt-2 divide-y divide-amber-200">
                <li v-for="h in collect" :key="h.delivery_id" class="flex items-start justify-between gap-3 py-1.5">
                    <span>
                        Order <strong>#{{ h.order_number }}</strong> — received by
                        <strong>{{ h.person || 'another cashier' }}</strong>{{ drawer(h.drawer_id) }}.
                        Collect from {{ h.person || 'them' }}.
                    </span>
                    <span class="shrink-0 font-semibold tabular-nums">{{ format(h.amount) }}</span>
                </li>
            </ul>
        </div>

        <div v-if="handOver.length" class="rounded-lg border border-sky-200 bg-sky-50 p-3 text-sm text-sky-800">
            <p class="flex items-center gap-1.5 font-semibold">
                <ArrowUpRight class="size-4 shrink-0" />
                Hand over {{ format(handovers.hand_over_total) }} before counting
            </p>
            <p class="mt-0.5 text-xs">Rider cash you received belongs to another drawer's orders — it is not part of your count.</p>
            <ul class="mt-2 divide-y divide-sky-200">
                <li v-for="h in handOver" :key="h.delivery_id" class="flex items-start justify-between gap-3 py-1.5">
                    <span>
                        Order <strong>#{{ h.order_number }}</strong> — <strong>{{ h.person || 'another cashier' }}</strong>'s
                        order{{ drawer(h.drawer_id) }}. Hand over to {{ h.person || 'them' }}.
                    </span>
                    <span class="shrink-0 font-semibold tabular-nums">{{ format(h.amount) }}</span>
                </li>
            </ul>
        </div>
    </div>
</template>
