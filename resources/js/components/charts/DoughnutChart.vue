<script setup>
import { ref, watch, onMounted, onBeforeUnmount, nextTick } from 'vue';
import { Chart, DoughnutController, ArcElement, Tooltip } from 'chart.js';
import { chartPalette, seriesColors, useThemeVersion } from '@/lib/chartTheme';

Chart.register(DoughnutController, ArcElement, Tooltip);

/**
 * A ring for "how does the whole split up". Slices take the theme colours in
 * order unless a page names semantic ones (`colors: ['success', 'danger']`)
 * — revenue against expenses is always green against red, whatever the brand.
 */
const props = defineProps({
    labels: { type: Array, default: () => [] },
    values: { type: Array, default: () => [] },
    // Palette keys ('success', 'danger', 'primary'…) or raw colour strings,
    // one per slice; omitted slices take the next theme colour.
    colors: { type: Array, default: () => [] },
    format: { type: Function, default: (v) => String(v) },
    size: { type: Number, default: 180 },
});

const emit = defineEmits(['colors']);

const canvas = ref(null);
let chart = null;
const themeVersion = useThemeVersion();

const sliceColors = ref([]);

function resolveColors() {
    const palette = chartPalette();
    const series = seriesColors();

    return props.values.map((_, i) => {
        const named = props.colors[i];
        if (named && palette[named]) return palette[named];
        if (named) return named;

        return series[i % series.length];
    });
}

function build() {
    if (!canvas.value) return;
    const ctx = canvas.value.getContext('2d');
    if (!ctx) return;

    const palette = chartPalette();
    sliceColors.value = resolveColors();
    // The legend beside the ring paints its dots from the same list.
    emit('colors', sliceColors.value);

    chart?.destroy();
    chart = new Chart(ctx, {
        type: 'doughnut',
        data: {
            labels: props.labels,
            datasets: [{
                data: props.values,
                backgroundColor: sliceColors.value,
                borderWidth: 0,
                // Keep the ring inside its card; the tooltip provides the
                // detail without pushing a slice beyond the chart boundary.
                hoverOffset: 0,
            }],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '72%',
            interaction: { mode: 'nearest', intersect: true },
            plugins: {
                legend: { display: false },
                tooltip: {
                    backgroundColor: palette.foreground,
                    titleColor: palette.card,
                    bodyColor: palette.card,
                    displayColors: false,
                    position: 'average',
                    xAlign: 'center',
                    // Keep the tooltip above the ring's centre so it never
                    // covers the total or margin value in the doughnut hole.
                    yAlign: 'bottom',
                    caretSize: 0,
                    caretPadding: 4,
                    padding: { top: 8, right: 10, bottom: 8, left: 10 },
                    cornerRadius: 8,
                    callbacks: {
                        // Do not repeat the slice name in both title and body.
                        title: () => '',
                        label: (item) => `${item.label}: ${props.format(Number(item.raw))}`,
                    },
                },
            },
        },
    });
}

onMounted(async () => {
    await nextTick();
    build();
});

watch(() => [props.labels, props.values, props.colors, themeVersion.value], async () => {
    await nextTick();
    build();
}, { deep: true });

onBeforeUnmount(() => chart?.destroy());

</script>

<template>
    <div class="relative shrink-0 overflow-hidden" :style="{ width: size + 'px', height: size + 'px' }">
        <canvas ref="canvas" />
        <!-- Whatever sits in the hole: a total, a percentage. -->
        <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center text-center">
            <slot />
        </div>
    </div>
</template>
