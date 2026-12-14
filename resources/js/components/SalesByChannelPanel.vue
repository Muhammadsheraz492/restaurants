<script setup>
import { computed, ref } from 'vue';
import { Inbox, PieChart } from 'lucide-vue-next';
import DoughnutChart from '@/components/charts/DoughnutChart.vue';

const props = defineProps({
    mix: { type: Array, default: () => [] },
    labels: { type: Array, default: () => [] },
    total: { type: Number, default: 0 },
    format: { type: Function, default: (value) => String(value) },
});

const colors = ref([]);
const orderTypes = {
    dine_in: 'Dine-in',
    takeaway: 'Takeaway',
    delivery: 'Delivery',
    self_order: 'Self-order',
    aggregator: 'Aggregator',
};

const mix = computed(() => (Array.isArray(props.mix) ? props.mix : []));
const labels = computed(() => (Array.isArray(props.labels) ? props.labels : []));
const values = computed(() => mix.value.map((item) => Number(item.net || 0)));
const total = computed(() => Number(props.total || 0));
const channelColors = ['#f97316', '#2563eb', '#10b981', '#8b5cf6', '#eab308'];

function setColors(nextColors) {
    colors.value = Array.isArray(nextColors) ? nextColors : [];
}

function short(value) {
    const amount = value / 100;
    if (Math.abs(amount) >= 1_000_000) return `${(amount / 1_000_000).toFixed(1)}M`;
    if (Math.abs(amount) >= 10_000) return `${Math.round(amount / 1000)}k`;
    if (Math.abs(amount) >= 1_000) return `${(amount / 1000).toFixed(1)}k`;

    return String(Math.round(amount));
}
</script>

<template>
    <div class="dashboard-list-card card min-w-0 !p-3 sm:!p-4">
        <div class="mb-4">
            <h2 class="flex items-center gap-2 font-semibold text-foreground">
                <PieChart class="size-4 text-muted-foreground" />
                Sales by channel
            </h2>
            <p class="text-sm text-muted-foreground">Where today’s orders came from</p>
        </div>

        <div v-if="total > 0" class="flex min-w-0 flex-col items-center gap-4 sm:flex-row">
            <DoughnutChart :labels="labels" :values="values" :colors="channelColors" :format="props.format" :size="140" @colors="setColors">
                <span class="text-[11px] uppercase tracking-wide text-muted-foreground">Total</span>
                <span class="text-base font-bold tabular-nums">{{ short(total) }}</span>
            </DoughnutChart>
            <ul class="flex w-full min-w-0 flex-1 flex-col gap-2 text-sm">
                <li v-for="(item, index) in mix" :key="item.type" class="flex min-w-0 items-start gap-2 rounded-lg bg-muted/40 px-2.5 py-2">
                    <span class="mt-1.5 size-2.5 shrink-0 rounded-full" :style="{ background: colors[index] }"></span>
                    <div class="min-w-0 flex-1">
                        <div class="flex min-w-0 items-start justify-between gap-2">
                            <span class="min-w-0 break-words text-sm leading-tight text-muted-foreground">
                                {{ orderTypes[item.type] || item.type }} <span class="text-xs">· {{ item.orders }}</span>
                            </span>
                            <span class="shrink-0 text-xs text-muted-foreground">{{ Math.round((item.net / total) * 100) }}%</span>
                        </div>
                        <span class="mt-1 block whitespace-nowrap text-sm font-semibold leading-tight tabular-nums text-foreground">{{ props.format(item.net) }}</span>
                    </div>
                </li>
            </ul>
        </div>
        <div v-else class="flex h-[170px] flex-col items-center justify-center gap-2 text-center">
            <Inbox class="size-9 text-muted-foreground/40" />
            <p class="text-sm font-medium">No completed orders yet today</p>
        </div>
    </div>
</template>
