<script setup>
import { computed } from 'vue';
import { useMoney } from '@/composables/useMoney';

const props = defineProps({
    // Amount in integer paisa.
    amount: { type: [Number, String], default: 0 },
    symbol: { type: String, default: 'Rs' },
    // Visually mute the symbol.
    muted: { type: Boolean, default: false },
});

const { format } = useMoney(props.symbol);
const formatted = computed(() => format(props.amount));
</script>

<template>
    <span class="tabular-nums" :class="{ 'text-slate-500': muted }">{{ formatted }}</span>
</template>
