<script setup>
import { ref, watch, onMounted, onBeforeUnmount, nextTick } from 'vue';
import { Chart, BarController, BarElement, LinearScale, CategoryScale, Tooltip, Legend } from 'chart.js';
import { chartPalette, seriesColors, useThemeVersion } from '@/lib/chartTheme';

Chart.register(BarController, BarElement, LinearScale, CategoryScale, Tooltip, Legend);

/**
 * Rounded bars, one group per label. The first series takes the theme's
 * primary colour; a series marked `muted` is drawn as a pale comparison
 * (yesterday behind today) rather than competing with it.
 *
 * datasets: [{ label, data: number[], muted?: boolean }]
 */
const props = defineProps({
    labels: { type: Array, default: () => [] },
    datasets: { type: Array, default: () => [] },
    format: { type: Function, default: (v) => String(v) },
    tickFormat: { type: Function, default: null },
    height: { type: Number, default: 220 },
    legend: { type: Boolean, default: false },
});

const canvas = ref(null);
let chart = null;
const themeVersion = useThemeVersion();

function build() {
    if (!canvas.value) return;
    const ctx = canvas.value.getContext('2d');
    if (!ctx) return;

    const palette = chartPalette();
    const colors = seriesColors();

    chart?.destroy();
    chart = new Chart(ctx, {
        type: 'bar',
        data: {
            labels: props.labels,
            datasets: props.datasets.map((d, i) => {
                const color = d.muted ? palette.grid : colors[i % colors.length];

                return {
                    label: d.label,
                    data: d.data,
                    backgroundColor: color,
                    hoverBackgroundColor: d.muted ? palette.muted : color,
                    borderRadius: 4,
                    borderSkipped: false,
                    maxBarThickness: 22,
                    categoryPercentage: 0.7,
                    barPercentage: 0.9,
                };
            }),
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { intersect: false, mode: 'index' },
            plugins: {
                legend: {
                    display: props.legend,
                    position: 'bottom',
                    labels: { color: palette.muted, boxWidth: 10, boxHeight: 10, usePointStyle: true, pointStyle: 'rectRounded', padding: 16 },
                },
                tooltip: {
                    backgroundColor: palette.foreground,
                    titleColor: palette.card,
                    bodyColor: palette.card,
                    padding: 10,
                    cornerRadius: 8,
                    displayColors: props.datasets.length > 1,
                    callbacks: {
                        label: (item) => `${props.datasets.length > 1 ? item.dataset.label + ': ' : ''}${props.format(Number(item.raw))}`,
                    },
                },
            },
            scales: {
                x: {
                    grid: { display: false },
                    border: { display: false },
                    ticks: { color: palette.muted, maxRotation: 0, autoSkip: true, maxTicksLimit: 12, font: { size: 11 } },
                },
                y: {
                    beginAtZero: true,
                    grid: { color: palette.grid },
                    border: { display: false },
                    ticks: { color: palette.muted, maxTicksLimit: 5, font: { size: 11 }, callback: (v) => (props.tickFormat || props.format)(Number(v)) },
                },
            },
        },
    });
}

onMounted(async () => {
    await nextTick();
    build();
});

watch(() => [props.labels, props.datasets, themeVersion.value], async () => {
    await nextTick();
    build();
}, { deep: true });

onBeforeUnmount(() => chart?.destroy());
</script>

<template>
    <div class="relative w-full min-w-0" :style="{ height: height + 'px' }">
        <canvas ref="canvas" />
    </div>
</template>
