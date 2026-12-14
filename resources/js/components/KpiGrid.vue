<script setup>
import { computed } from 'vue';

/**
 * The responsive row a set of KpiCards sits in.
 *
 * Only exists so every KPI row in the app breaks at the same widths — the
 * hand-rolled ones had drifted into three different grid definitions, which is
 * why some pages went two-up on a tablet and others went four-up and squashed.
 */
const props = defineProps({
    // Cards per row on a large screen. Below that it steps down to 2 — a
    // phone included, so four cards do not push the list a screen down.
    cols: { type: [Number, String], default: 4 },
});

// Whole class strings — Tailwind cannot see an interpolated `lg:grid-cols-${n}`.
const COLS = {
    2: 'sm:grid-cols-2',
    3: 'sm:grid-cols-2 lg:grid-cols-3',
    4: 'sm:grid-cols-2 lg:grid-cols-4',
    5: 'sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5',
    6: 'sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6',
};

const columns = computed(() => COLS[Number(props.cols)] || COLS[4]);
</script>

<template>
    <div class="mb-4 grid grid-cols-2 gap-2 sm:gap-3" :class="columns">
        <slot />
    </div>
</template>
